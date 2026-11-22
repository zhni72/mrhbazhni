<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Persistence;

use App\Security\Audit\{OpsAuditEventCode as Code, OpsAuditId, OpsSecurityAuditWriter};
use App\Tests\Fixtures\{RecoveryBatchFixture, RbacMutationFixture, SecurityAuditFixture as Fixture};
use Doctrine\DBAL\{Connection, Exception\DriverException, Exception\UniqueConstraintViolationException, Schema\Schema};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

final class SecurityAuditPersistenceTest extends TestCase
{
    private Connection $runtime;
    private Connection $admin;
    private OpsSecurityAuditWriter $writer;

    protected function setUp(): void
    {
        if (getenv('OPS_DB_QA_ENABLED') !== '1') self::markTestSkipped('Isolated local audit QA only.');
        RecoveryBatchFixture::assertIsolated();
        $this->runtime = RbacMutationFixture::db();
        $this->admin = Fixture::admin();
        self::assertSame(0, $this->auditCount());
        $this->writer = new OpsSecurityAuditWriter($this->runtime, new MockClock('2026-11-20T14:34:56.123456+02:00'));
    }

    protected function tearDown(): void
    {
        if (!isset($this->runtime)) return;
        while ($this->runtime->isTransactionActive()) $this->runtime->rollBack();
        // Migrator cleanup of owned QA data is not a runtime purge API.
        $this->admin->executeStatement('DELETE FROM ops_security_audit_events');
        $this->runtime->close();
        $this->admin->close();
    }

    public static function eventCodes(): iterable
    {
        foreach (Code::cases() as $code) yield $code->value => [$code];
    }

    #[DataProvider('eventCodes')]
    public function testEveryValidEventAndUtcRoundTrip(Code $code): void
    {
        $event = Fixture::event($code);
        $id = $this->writer->write($event);
        $row = $this->admin->fetchAssociative('SELECT * FROM ops_security_audit_events WHERE event_id = ?', [$id->bytes()]);
        self::assertIsArray($row);
        self::assertSame($code->value, $row['event_code']);
        self::assertSame($event->operationId->bytes(), $row['operation_id']);
        self::assertSame($event->outcome->value, $row['outcome']);
        self::assertSame('2026-11-20 12:34:56.123456', $row['occurred_at']);
        self::assertSame($event->role?->value, $row['role_code']);
        self::assertSame($event->reason?->value, $row['reason_code']);
        foreach (['Canary-password-!892', '654321', 'RECOVERY-CANARY-ABCD', 'session=canary-secret'] as $canary) {
            foreach ($row as $value) self::assertFalse(is_string($value) && str_contains($value, $canary));
        }
    }

    public function testCallerCommitAndRollbackControlDurability(): void
    {
        $this->runtime->beginTransaction();
        $this->writer->write(Fixture::event(Code::ROLE_ASSIGNED));
        self::assertTrue($this->runtime->isTransactionActive());
        self::assertSame(0, $this->auditCount());
        $this->runtime->rollBack();
        self::assertSame(0, $this->auditCount());
        $this->runtime->beginTransaction();
        $this->writer->write(Fixture::event(Code::ROLE_REVOKED));
        self::assertTrue($this->runtime->isTransactionActive());
        $this->runtime->commit();
        self::assertSame(1, $this->auditCount());
    }

    public function testDuplicateIsPropagatedAndDoesNotRetry(): void
    {
        $event = Fixture::event(Code::ROLE_ASSIGNED);
        $this->writer->write($event);
        try {
            $this->writer->write($event);
            self::fail('Duplicate operation silently accepted.');
        } catch (UniqueConstraintViolationException) {
            self::assertSame(1, $this->auditCount());
        }
    }

    public static function prohibitedRuntimeSql(): iterable
    {
        yield 'SELECT' => ['SELECT * FROM ops_security_audit_events'];
        yield 'UPDATE' => ["UPDATE ops_security_audit_events SET outcome = 'FAILED'"];
        yield 'DELETE' => ['DELETE FROM ops_security_audit_events'];
        yield 'ALTER' => ['ALTER TABLE ops_security_audit_events ADD COLUMN qa_forbidden INT'];
        yield 'DROP' => ['DROP TABLE ops_security_audit_events'];
        yield 'CREATE' => ['CREATE TABLE ops_audit_qa_forbidden (id INT PRIMARY KEY)'];
        yield 'TRIGGER' => ["CREATE TRIGGER qa_audit_forbidden BEFORE INSERT ON ops_security_audit_events FOR EACH ROW SET NEW.outcome = 'FAILED'"];
        yield 'GRANT' => ["GRANT SELECT ON mrhbazhni_ops_c4b_test.ops_security_audit_events TO 'ops_runtime'@'%'"];
    }

    #[DataProvider('prohibitedRuntimeSql')]
    public function testRealRuntimeIdentityCannotReadModifyOrAdministerAudit(string $sql): void
    {
        $this->writer->write(Fixture::event(Code::ROLE_ASSIGNED));
        try {
            if (str_starts_with($sql, 'SELECT')) $this->runtime->executeQuery($sql);
            else $this->runtime->executeStatement($sql);
            self::fail('Runtime SQL privilege unexpectedly allowed.');
        } catch (DriverException $error) {
            self::assertSame('42000', $error->getSQLState());
            self::assertContains((int) $error->getPrevious()?->getCode(), [1044, 1142, 1143, 1227]);
        }
        self::assertSame(1, $this->auditCount());
        self::assertSame('SUCCESS', $this->admin->fetchOne('SELECT outcome FROM ops_security_audit_events'));
    }

    public function testEffectivePrivilegesHaveNoBroadGrantOrInheritedRole(): void
    {
        $grants = $this->runtime->fetchFirstColumn('SHOW GRANTS');
        self::assertCount(15, $grants);
        $audit = [];
        foreach ($grants as $grant) {
            self::assertStringNotContainsString('WITH GRANT OPTION', $grant);
            if (str_contains($grant, 'ON *.*')) self::assertStringStartsWith('GRANT USAGE ON *.* TO ', $grant);
            else self::assertMatchesRegularExpression('/\AGRANT (?:SELECT, INSERT, UPDATE, DELETE|INSERT) ON \x60mrhbazhni_ops_c4b_test\x60\.\x60[a-z_]+\x60 TO /', $grant);
            if (str_contains($grant, 'ops_security_audit_events')) $audit[] = $grant;
        }
        self::assertCount(1, $audit);
        self::assertStringStartsWith('GRANT INSERT ON ', $audit[0]);
    }

    public function testMigrationUpDownUpLeavesExistingTablesUnchanged(): void
    {
        $snapshot = $this->frozenSchema();
        $first = $this->ddl();
        $this->migration('down');
        self::assertFalse($this->admin->createSchemaManager()->tablesExist(['ops_security_audit_events']));
        $this->migration('up');
        \App\Tests\Fixtures\AuthAuditFixture::migrate($this->admin, 'up');
        self::assertSame($first, $this->ddl());
        self::assertSame($snapshot, $this->frozenSchema());
        self::assertSame(0, (int) $this->admin->fetchOne("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ops_security_audit_events' AND REFERENCED_TABLE_NAME IS NOT NULL"));
        $indexes = $this->admin->createSchemaManager()->listTableIndexes('ops_security_audit_events');
        self::assertCount(7, $indexes);
        self::assertSame(['operation_id', 'event_code'], $indexes['uniq_ops_audit_operation_event']->getColumns());
        self::assertTrue($indexes['uniq_ops_audit_operation_event']->isUnique());
        $this->writer->write(Fixture::event(Code::ROLE_ASSIGNED));
        self::assertSame(1, $this->auditCount());
        try {
            $this->migration('down');
            self::fail('Nonempty audit history was dropped.');
        } catch (\Doctrine\Migrations\Exception\AbortMigration) {
            self::assertSame(1, $this->auditCount());
        }
    }

    public function testDatabaseChecksRejectNoncanonicalGenericDimensions(): void
    {
        $id = $this->writer->write(Fixture::event(Code::ROLE_ASSIGNED));
        $row = $this->admin->fetchAssociative('SELECT * FROM ops_security_audit_events WHERE event_id = ?', [$id->bytes()]);
        unset($row['id']);
        foreach (['outcome' => 'NOOP', 'event_code' => 'UNRECOGNIZED', 'source_channel' => 'CLI ', 'source_component' => 'free text',
            'role_code' => 'SUPER_ADMIN', 'reason_code' => 'session=canary-secret', 'actor_user_id' => 0, 'security_version_before' => 0] as $field => $bad) {
            $invalid = $row;
            $invalid['event_id'] = OpsAuditId::generate()->bytes();
            $invalid['operation_id'] = OpsAuditId::generate()->bytes();
            $invalid[$field] = $bad;
            try {
                $this->admin->insert('ops_security_audit_events', $invalid);
                self::fail('Noncanonical database dimension accepted.');
            } catch (DriverException) {
                self::assertSame(1, $this->auditCount());
            }
        }
    }

    public static function races(): iterable
    {
        yield 'distinct operations' => [false];
        yield 'duplicate operation' => [true];
    }

    #[DataProvider('races')]
    public function testConcurrentInsertsPreserveUniqueness(bool $duplicate): void
    {
        $operation = OpsAuditId::generate();
        $workers = [];
        try {
            $this->admin->executeStatement('LOCK TABLES ops_security_audit_events WRITE');
            foreach ([$operation, $duplicate ? $operation : OpsAuditId::generate()] as $op) {
                $process = proc_open([PHP_BINARY, dirname(__DIR__, 2).'/Fixtures/security_audit_worker.php', bin2hex($op->bytes())],
                    [['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes);
                if (!is_resource($process)) self::fail('Worker launch failed.');
                stream_set_timeout($pipes[1], 20);
                $ready = trim((string) fgets($pipes[1]));
                self::assertMatchesRegularExpression('/\AREADY [1-9][0-9]*\z/', $ready);
                $workers[] = [$process, $pipes];
            }
            foreach ($workers as [, $pipes]) { fwrite($pipes[0], "GO\n"); fclose($pipes[0]); }
            $observer = Fixture::observer();
            try {
                $deadline = hrtime(true) + 10_000_000_000;
                do {
                    $waiting = (int) $observer->fetchOne("SELECT COUNT(*) FROM information_schema.PROCESSLIST
                        WHERE DB=DATABASE() AND INFO LIKE 'INSERT INTO ops_security_audit_events%'");
                    if ($waiting === 2) break;
                    usleep(20_000);
                } while (hrtime(true) < $deadline);
                self::assertSame(2, $waiting);
            } finally { $observer->close(); }
            $this->admin->executeStatement('UNLOCK TABLES');
            $results = [];
            foreach ($workers as [$process, $pipes]) {
                $results[] = trim((string) stream_get_contents($pipes[1]));
                self::assertFalse(stream_get_meta_data($pipes[1])['timed_out']);
                fclose($pipes[1]);
                self::assertSame(0, proc_close($process));
            }
            sort($results);
            self::assertSame($duplicate ? ['DUPLICATE', 'INSERTED'] : ['INSERTED', 'INSERTED'], $results);
            self::assertSame($duplicate ? 1 : 2, $this->auditCount());
        } finally {
            $this->admin->executeStatement('UNLOCK TABLES');
            foreach ($workers as [$process, $pipes]) {
                foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
                if (is_resource($process)) { proc_terminate($process); proc_close($process); }
            }
        }
    }

    private function migration(string $direction): void
    {
        require_once dirname(__DIR__, 3).'/migrations/Version20261120000100.php';
        $migration = new \DoctrineMigrations\Version20261120000100($this->admin, new NullLogger());
        $migration->$direction(new Schema());
        foreach ($migration->getSql() as $query) $this->admin->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
    }

    private function frozenSchema(): array
    {
        $snapshot = [];
        foreach ($this->admin->fetchFirstColumn('SHOW TABLES') as $table) {
            if ($table === 'ops_security_audit_events') continue;
            if (!preg_match('/\Aops_[a-z_]+\z/D', $table)) throw new \LogicException('Unexpected QA table.');
            $snapshot[$table] = $this->admin->fetchAssociative('SHOW CREATE TABLE '.$table)['Create Table'];
        }
        return $snapshot;
    }

    private function ddl(): string { return preg_replace('/ AUTO_INCREMENT=\d+/', '', $this->admin->fetchAssociative('SHOW CREATE TABLE ops_security_audit_events')['Create Table']); }
    private function auditCount(): int { return (int) $this->admin->fetchOne('SELECT COUNT(*) FROM ops_security_audit_events'); }
}
