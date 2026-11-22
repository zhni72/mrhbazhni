<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Persistence;

use App\Security\Mfa\{OpsRecoveryBatchConflict, OpsRecoveryBatchRepository, OpsRecoveryCodeRepository};
use App\Tests\Fixtures\RecoveryBatchFixture;
use Doctrine\DBAL\{Connection, Exception\DriverException};
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261106000300;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class RecoveryBatchPersistenceTest extends KernelTestCase
{
    private ?Connection $db = null;
    private ?Connection $ddl = null;
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('OPS_DB_QA_ENABLED') !== '1') self::markTestSkipped('Isolated local recovery QA only.');
        RecoveryBatchFixture::assertIsolated(); self::bootKernel();
        $this->db = self::getContainer()->get('doctrine.dbal.default_connection');
        $this->ddl = self::getContainer()->get('doctrine.dbal.migrations_connection');
    }

    protected function tearDown(): void
    {
        if ($this->db !== null) {
            while ($this->db->isTransactionActive()) $this->db->rollBack();
            \App\Tests\Fixtures\AuthAuditFixture::cleanup();
            $this->ddl?->executeStatement('DROP TRIGGER IF EXISTS c1_recovery_fault');
            foreach ($this->ids as $id) {
                foreach (['ops_mfa_recovery_codes', 'ops_mfa_recovery_active_batches', 'ops_mfa_recovery_batches'] as $table) {
                    $this->db->executeStatement('DELETE FROM '.$table.' WHERE ops_user_id = ?', [$id]);
                }
                $this->db->delete('ops_users', ['id' => $id]);
            }
            $this->db->close(); $this->ddl?->close();
        }
        parent::tearDown();
    }

    public function testInitialRegenerationRetainsHistoryAndCannotReactivate(): void
    {
        $id = $this->user(); $service = RecoveryBatchFixture::service($this->db, $id);
        $oldCodes = $service->issueInitial()->takeDisplayCodes(); $old = $this->current($id);
        self::assertSame(1, $this->version($id)); self::assertCount(10, $oldCodes);
        try { $service->issueInitial(); self::fail('Second initial issuance prohibited.'); }
        catch (OpsRecoveryBatchConflict $e) { self::assertSame('active_batch_exists', $e->getMessage()); }
        $before = $this->db->fetchAllAssociative('SELECT code_hash, used_at FROM ops_mfa_recovery_codes WHERE ops_user_id = ? ORDER BY id', [$id]);
        $newCodes = $service->regenerate($old)->takeDisplayCodes(); $new = $this->current($id);
        self::assertNotSame($old, $new); self::assertNotSame($oldCodes, $newCodes); self::assertSame(2, $this->version($id));
        self::assertSame('REVOKED', $this->db->fetchOne('SELECT status FROM ops_mfa_recovery_batches WHERE batch_id = ?', [$old]));
        self::assertSame($before, $this->db->fetchAllAssociative('SELECT code_hash, used_at FROM ops_mfa_recovery_codes WHERE batch_id = ? ORDER BY id', [$old]));
        $repo = new OpsRecoveryCodeRepository($this->db, RecoveryBatchFixture::hasher());
        self::assertFalse($repo->verifyAndConsume($id, str_replace('-', '', $oldCodes[0]), new \DateTimeImmutable('2026-11-06T12:00:01Z')));
        self::assertSame(1, (int) $this->db->fetchOne("SELECT COUNT(*) FROM ops_mfa_recovery_batches WHERE ops_user_id = ? AND status = 'ACTIVE'", [$id]));
        $batches = new OpsRecoveryBatchRepository($this->db);
        $this->db->beginTransaction();
        try { $batches->revokeActive($id, $old, new \DateTimeImmutable('2026-11-06T12:00:01Z'), 'regenerated'); self::fail('Terminal batch cannot transition.'); }
        catch (\RuntimeException) { self::assertTrue(true); }
        finally { $this->db->rollBack(); }
        try { RecoveryBatchFixture::service($this->db, $id)->regenerate($old); self::fail('Stale intent cannot replace a new lot.'); }
        catch (OpsRecoveryBatchConflict) { self::assertSame($new, $this->current($id)); }
    }

    public function testDatabaseEnforcesOneActiveBatchOwnerAndActiveOnlyPointer(): void
    {
        $id = $this->user(); $other = $this->user();
        RecoveryBatchFixture::service($this->db, $id)->issueInitial(); $batch = $this->current($id);
        $sql = [
            ["INSERT INTO ops_mfa_recovery_batches (batch_id, ops_user_id, status, created_at) VALUES (?, ?, 'ACTIVE', ?)", [str_repeat('f', 32), $id, '2026-11-06 12:00:00.123456']],
            ['INSERT INTO ops_mfa_recovery_active_batches (ops_user_id, batch_id) VALUES (?, ?)', [$other, $batch]],
            ["UPDATE ops_mfa_recovery_batches SET status = 'REVOKED', revoked_at = created_at, revocation_reason = 'test' WHERE batch_id = ?", [$batch]],
            ["UPDATE ops_mfa_recovery_batches SET status = 'ACTIVE ' WHERE batch_id = ?", [$batch]],
        ];
        foreach ($sql as [$query, $params]) {
            try { $this->db->executeStatement($query, $params); self::fail('DB invariant must reject this state.'); }
            catch (DriverException) { self::assertTrue(true); }
        }
        self::assertSame($batch, $this->current($id));
    }

    public function testExhaustionRemovesPointerAndNeverReusesConsumedCodes(): void
    {
        $id = $this->user(); $hasher = RecoveryBatchFixture::hasher(); $repo = new OpsRecoveryCodeRepository($this->db, $hasher);
        $at = new \DateTimeImmutable('2026-11-06T12:00:00.123456Z');
        $repo->saveHashes($id, str_repeat('e', 32), [$hasher->hash('SYNTHETIC-ONLY')], $at);
        self::assertTrue($repo->verifyAndConsume($id, 'SYNTHETIC-ONLY', $at));
        self::assertFalse($repo->verifyAndConsume($id, 'SYNTHETIC-ONLY', $at));
        self::assertNull((new OpsRecoveryBatchRepository($this->db))->summary($id));
        self::assertSame('EXHAUSTED', $this->db->fetchOne('SELECT status FROM ops_mfa_recovery_batches WHERE ops_user_id = ?', [$id]));
        RecoveryBatchFixture::service($this->db, $id)->issueInitial();
        self::assertSame(1, $this->version($id)); self::assertSame(2, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_mfa_recovery_batches WHERE ops_user_id = ?', [$id]));
    }

    #[DataProvider('faults')]
    public function testEveryPersistenceFailureRollsBackWithoutPlaintext(string $stage, bool $regenerate): void
    {
        $id = $this->user(); $service = RecoveryBatchFixture::service($this->db, $id);
        if ($regenerate) $service->issueInitial();
        $before = $this->snapshot($id); $batch = $regenerate ? $this->current($id) : null;
        $target = match ($stage) {
            'batch' => 'BEFORE INSERT ON ops_mfa_recovery_batches',
            'code' => 'BEFORE INSERT ON ops_mfa_recovery_codes',
            'pointer' => 'BEFORE INSERT ON ops_mfa_recovery_active_batches',
            'revoke' => 'BEFORE UPDATE ON ops_mfa_recovery_batches',
            'version' => 'BEFORE UPDATE ON ops_users',
        };
        $this->ddl->executeStatement("CREATE TRIGGER c1_recovery_fault ".$target." FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic C1 rollback'");
        $returned = false;
        try {
            $regenerate ? $service->regenerate($batch) : $service->issueInitial();
            $returned = true;
        } catch (\RuntimeException $e) {
            self::assertSame('Recovery issuance unavailable.', $e->getMessage());
            self::assertNull($e->getPrevious());
        } finally { $this->ddl->executeStatement('DROP TRIGGER c1_recovery_fault'); }
        self::assertFalse($returned); self::assertFalse($this->db->isTransactionActive()); self::assertSame($before, $this->snapshot($id));
    }

    public static function faults(): iterable
    {
        foreach (['batch', 'code', 'pointer'] as $stage) foreach ([false, true] as $regen) yield [$stage, $regen];
        yield ['revoke', true]; yield ['version', true];
    }

    #[DataProvider('races')]
    public function testSynchronizedRealWorkers(string $first, string $second, bool $active): void
    {
        $id = $this->user();
        if ($active) RecoveryBatchFixture::service($this->db, $id)->issueInitial();
        $batch = $active ? $this->current($id) : null; $workers = [];
        try {
            foreach ([$first, $second] as $mode) {
                $process = proc_open([PHP_BINARY, 'tests/Fixtures/recovery_batch_worker.php'],
                    [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
                if (!is_resource($process)) throw new \RuntimeException('QA worker unavailable.');
                foreach ([1, 2] as $p) stream_set_timeout($pipes[$p], 30);
                fwrite($pipes[0], json_encode(['id' => $id, 'mode' => $mode, 'batch' => $batch], JSON_THROW_ON_ERROR)."\n");
                $workers[] = [$process, $pipes];
            }
            foreach ($workers as [$process, $pipes]) self::assertSame("READY\n", fgets($pipes[1]));
            foreach ($workers as [$process, $pipes]) { fwrite($pipes[0], "GO\n"); fclose($pipes[0]); }
            $results = [];
            foreach ($workers as [$process, $pipes]) {
                $results[] = trim(stream_get_contents($pipes[1])); $error = stream_get_contents($pipes[2]);
                fclose($pipes[1]); fclose($pipes[2]); self::assertSame(0, proc_close($process), $error);
            }
            $workers = []; sort($results); self::assertSame(['REJECTED', 'SUCCESS'], $results);
            self::assertSame($active ? 2 : 1, $this->version($id));
            self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_mfa_recovery_active_batches WHERE ops_user_id = ?', [$id]));
            self::assertSame(1, (int) $this->db->fetchOne("SELECT COUNT(*) FROM ops_mfa_recovery_batches WHERE ops_user_id = ? AND status = 'ACTIVE'", [$id]));
            self::assertSame($active ? 20 : 10, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_mfa_recovery_codes WHERE ops_user_id = ?', [$id]));
        } finally {
            foreach ($workers as [$process, $pipes]) if (is_resource($process)) { proc_terminate($process); proc_close($process); }
        }
    }

    public static function races(): iterable
    {
        yield ['generate', 'generate', false]; yield ['regenerate', 'regenerate', true]; yield ['generate', 'regenerate', true];
    }

    public function testMigrationRoundTripAndLegacyBackfillPreserveFrozenSchema(): void
    {
        require_once dirname(__DIR__, 3).'/migrations/Version20261106000300.php';
        $frozen = $this->schema(['ops_users', 'ops_mfa_totp', 'ops_mfa_totp_replays']);
        $withBatch = $this->schema(['ops_mfa_recovery_codes']);
        $this->migrate('down');
        $old = $this->schema(['ops_mfa_recovery_codes']);
        self::assertStringNotContainsString('fk_ops_recovery_code_batch', $old['ops_mfa_recovery_codes']);
        $id = $this->user(); $hash = RecoveryBatchFixture::hasher()->hash('SYNTHETIC-LEGACY');
        $this->db->insert('ops_mfa_recovery_codes', ['ops_user_id' => $id, 'batch_id' => str_repeat('d', 32),
            'code_hash' => $hash, 'created_at' => '2026-11-06 12:00:00.123456']);
        $this->migrate('up');
        self::assertSame($hash, $this->db->fetchOne('SELECT code_hash FROM ops_mfa_recovery_codes WHERE ops_user_id = ?', [$id]));
        self::assertSame(str_repeat('d', 32), $this->current($id));
        self::assertSame($withBatch, $this->schema(['ops_mfa_recovery_codes']));
        self::assertSame($frozen, $this->schema(array_keys($frozen)));
        // No revoked history is lost by this supported downgrade.
        $this->migrate('down'); self::assertSame($old, $this->schema(['ops_mfa_recovery_codes']));
        $this->migrate('up'); self::assertSame($frozen, $this->schema(array_keys($frozen)));
    }

    public function testMigrationRefusesUnsafeDowngradeBeforeDDL(): void
    {
        require_once dirname(__DIR__, 3).'/migrations/Version20261106000300.php';
        $id = $this->user(); $service = RecoveryBatchFixture::service($this->db, $id);
        $service->issueInitial(); $service->regenerate($this->current($id));
        $before = $this->snapshot($id);
        try { $this->migrate('down'); self::fail('Revoked unused hashes must not be resurrected.'); }
        catch (\Doctrine\Migrations\Exception\AbortMigration) { self::assertSame($before, $this->snapshot($id)); }
    }

    private function migrate(string $direction): void
    {
        $migration = new Version20261106000300($this->ddl, new NullLogger());
        $migration->$direction(new Schema());
        foreach ($migration->getSql() as $query) $this->ddl->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
    }
    private function schema(array $tables): array
    {
        $result = [];
        foreach ($tables as $table) $result[$table] = preg_replace('/ AUTO_INCREMENT=\d+/', '', $this->ddl->fetchAssociative('SHOW CREATE TABLE '.$table)['Create Table']);
        return $result;
    }
    private function snapshot(string $id): array
    {
        return [
            $this->version($id),
            $this->db->fetchAllAssociative('SELECT batch_id, status, revoked_at, exhausted_at FROM ops_mfa_recovery_batches WHERE ops_user_id = ? ORDER BY batch_id', [$id]),
            $this->db->fetchAllAssociative('SELECT batch_id, batch_status FROM ops_mfa_recovery_active_batches WHERE ops_user_id = ?', [$id]),
            $this->db->fetchAllAssociative('SELECT batch_id, code_hash, used_at FROM ops_mfa_recovery_codes WHERE ops_user_id = ? ORDER BY id', [$id]),
        ];
    }
    private function user(): string
    {
        $email = 'recovery-c1-'.bin2hex(random_bytes(8)).'@example.invalid';
        $this->db->insert('ops_users', ['email' => $email, 'email_canonical' => $email,
            'password_hash' => password_hash('synthetic local only', PASSWORD_BCRYPT, ['cost' => 4]),
            'status' => 'ACTIVE', 'display_name' => 'Ephemeral recovery QA',
            'created_at' => '2026-11-06 12:00:00.123456', 'updated_at' => '2026-11-06 12:00:00.123456']);
        return $this->ids[] = $this->db->lastInsertId();
    }
    private function current(string $id): string { return (new OpsRecoveryBatchRepository($this->db))->summary($id)['batch_id']; }
    private function version(string $id): int { return (int) $this->db->fetchOne('SELECT security_version FROM ops_users WHERE id = ?', [$id]); }
}
