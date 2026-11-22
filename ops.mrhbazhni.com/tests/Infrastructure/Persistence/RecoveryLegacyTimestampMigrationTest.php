<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Persistence;

use App\Tests\Fixtures\RecoveryBatchFixture;
use Doctrine\DBAL\{Connection, Exception\DriverException};
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\AbortMigration;
use DoctrineMigrations\Version20261106000300;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class RecoveryLegacyTimestampMigrationTest extends KernelTestCase
{
    private ?Connection $db = null;
    private ?Connection $ddl = null;
    private bool $batchSchema = true;
    private array $ids = [];
    private string $sqlMode;
    private int $ddlExecuted = 0;
    private ?Version20261106000300 $lastMigration = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('OPS_DB_QA_ENABLED') !== '1') self::markTestSkipped('Owned disposable recovery QA only.');
        RecoveryBatchFixture::assertIsolated();
        require_once dirname(__DIR__, 3).'/migrations/Version20261106000300.php';
        self::bootKernel();
        $this->db = self::getContainer()->get('doctrine.dbal.default_connection');
        $this->ddl = self::getContainer()->get('doctrine.dbal.migrations_connection');
        $this->sqlMode = $this->db->fetchOne('SELECT @@SESSION.sql_mode');
        $this->migrate('down'); $this->ddlExecuted = 0;
    }

    protected function tearDown(): void
    {
        if ($this->db !== null) {
            while ($this->db->isTransactionActive()) $this->db->rollBack();
            if (isset($this->sqlMode)) $this->db->executeStatement('SET SESSION sql_mode = ?', [$this->sqlMode]);
            foreach ($this->ids as $id) {
                $this->db->executeStatement('DELETE FROM ops_mfa_recovery_codes WHERE ops_user_id = ?', [$id]);
                if ($this->batchSchema) {
                    $this->db->executeStatement('DELETE FROM ops_mfa_recovery_active_batches WHERE ops_user_id = ?', [$id]);
                    $this->db->executeStatement('DELETE FROM ops_mfa_recovery_batches WHERE ops_user_id = ?', [$id]);
                }
                $this->db->delete('ops_users', ['id' => $id]);
            }
            if (!$this->batchSchema) $this->migrate('up');
            $this->db->close(); $this->ddl?->close();
        }
        parent::tearDown();
    }

    #[DataProvider('invalidKinds')]
    public function testInvalidHistoryLeavesLegacySchemaAndRowsUnchanged(string $kind): void
    {
        $id = $this->user();
        if (in_array($kind, ['zero_created', 'zero_used', 'partial_created'], true)) {
            // This opt-in QA connection alone permits representable legacy zero dates.
            $this->db->executeStatement("SET SESSION sql_mode = ''");
        }
        $base = ['ops_user_id' => $id, 'batch_id' => str_repeat('a', 32),
            'created_at' => '2026-11-06 12:00:00.123456', 'used_at' => null];
        $rows = match ($kind) {
            'zero_created' => [array_replace($base, ['created_at' => '0000-00-00 00:00:00.000000'])],
            'zero_used' => [array_replace($base, ['used_at' => '0000-00-00 00:00:00.000000'])],
            'partial_created' => [array_replace($base, ['created_at' => '2026-00-06 12:00:00.000000'])],
            'antidated' => [array_replace($base, ['used_at' => '2026-11-06 12:00:00.123455'])],
            'mixed_hidden' => [$base,
                array_replace($base, ['used_at' => '2026-11-06 12:05:00.123456']),
                array_replace($base, ['created_at' => '2026-11-06 12:03:00.123456', 'used_at' => '2026-11-06 12:02:00.123456'])],
            'consumed_hidden' => [
                array_replace($base, ['used_at' => '2026-11-06 12:05:00.123456']),
                array_replace($base, ['created_at' => '2026-11-06 12:03:00.123456', 'used_at' => '2026-11-06 12:02:00.123456'])],
            'multiple_unused' => [$base, array_replace($base, ['batch_id' => str_repeat('b', 32)])],
            'cross_owner' => [$base, array_replace($base, ['ops_user_id' => $this->user()])],
            'invalid_identifier' => [array_replace($base, ['batch_id' => 'invalid'])],
        };
        foreach ($rows as $i => $row) $this->insertCode($row, $kind.'-'.$i);
        $this->db->executeStatement('SET SESSION sql_mode = ?', [$this->sqlMode]);
        $schema = $this->schema(); $before = $this->legacyRows();
        try { $this->migrate('up'); self::fail('Invalid history must fail before any DDL.'); }
        catch (AbortMigration $e) {
            self::assertSame([], $this->lastMigration->getSql());
            self::assertSame(0, $this->ddlExecuted);
            foreach (array_column($before, 'code_hash') as $hash) self::assertStringNotContainsString($hash, $e->getMessage());
        }
        self::assertSame($schema, $this->schema());
        self::assertSame($before, $this->legacyRows());
        self::assertSame(0, (int) $this->ddl->fetchOne(
            "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
             AND TABLE_NAME IN ('ops_mfa_recovery_batches', 'ops_mfa_recovery_active_batches')",
        ));
    }

    public static function invalidKinds(): iterable
    {
        foreach (['zero_created', 'zero_used', 'partial_created', 'antidated', 'mixed_hidden',
            'consumed_hidden', 'multiple_unused', 'cross_owner', 'invalid_identifier'] as $kind) yield $kind => [$kind];
    }

    #[DataProvider('validKinds')]
    public function testValidLegacyBackfillRoundTripPreservesHashesAndMicroseconds(string $kind, string $status): void
    {
        $id = $this->user(); $batch = str_repeat('c', 32);
        $base = ['ops_user_id' => $id, 'batch_id' => $batch, 'created_at' => '2026-11-06 12:00:00.000000', 'used_at' => null];
        $later = array_replace($base, ['created_at' => '2026-11-06 12:01:00.123456', 'used_at' => '2026-11-06 12:02:00.654321']);
        $rows = match ($kind) {
            'unused' => [$base, array_replace($base, ['created_at' => '2026-11-06 12:01:00.123456'])],
            'mixed' => [$base, $later],
            'consumed' => [array_replace($base, ['used_at' => '2026-11-06 12:00:00.000001']), $later],
            'equal' => [array_replace($base, ['used_at' => $base['created_at']]),
                array_replace($later, ['used_at' => $later['created_at']])],
        };
        foreach ($rows as $i => $row) $this->insertCode($row, $kind.'-'.$i);
        $before = $this->legacyRows(); $frozen = $this->schema();
        $this->migrate('up'); $new = $this->schema();
        $this->assertBatch($id, $batch, $status, $before);
        self::assertSame($before, $this->legacyRows());
        foreach (['ops_users', 'ops_mfa_totp', 'ops_mfa_totp_replays'] as $table) self::assertSame($frozen[$table], $new[$table]);
        $this->migrate('down'); self::assertSame($frozen, $this->schema()); self::assertSame($before, $this->legacyRows());
        $this->migrate('up'); self::assertSame($new, $this->schema()); self::assertSame($before, $this->legacyRows());
        $this->assertBatch($id, $batch, $status, $before);
        $foreign = $this->ddl->fetchFirstColumn(
            "SELECT CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME IN ('fk_ops_recovery_code_batch', 'fk_ops_recovery_pointer_state')",
        );
        self::assertCount(2, $foreign);
        // The owner half of the composite code FK rejects a mismatched owner.
        try {
            $this->db->executeStatement('UPDATE ops_mfa_recovery_codes SET ops_user_id = ? WHERE id = ?', [$this->user(), $before[0]['id']]);
            self::fail('Batch owner FK must remain restrictive.');
        } catch (DriverException) { self::assertSame($before, $this->legacyRows()); }
    }

    public static function validKinds(): iterable
    {
        yield 'unused' => ['unused', 'ACTIVE']; yield 'mixed' => ['mixed', 'ACTIVE'];
        yield 'consumed' => ['consumed', 'EXHAUSTED']; yield 'equal' => ['equal', 'EXHAUSTED'];
    }

    private function assertBatch(string $id, string $batch, string $status, array $rows): void
    {
        $metadata = $this->db->fetchAssociative('SELECT status, created_at, exhausted_at, revoked_at, revocation_reason
            FROM ops_mfa_recovery_batches WHERE batch_id = ? AND ops_user_id = ?', [$batch, $id]);
        self::assertSame($status, $metadata['status']); self::assertSame(min(array_column($rows, 'created_at')), $metadata['created_at']);
        self::assertSame($status === 'EXHAUSTED' ? max(array_column($rows, 'used_at')) : null, $metadata['exhausted_at']);
        self::assertNull($metadata['revoked_at']); self::assertNull($metadata['revocation_reason']);
        self::assertSame($status === 'ACTIVE' ? 1 : 0, (int) $this->db->fetchOne(
            "SELECT COUNT(*) FROM ops_mfa_recovery_active_batches WHERE ops_user_id = ? AND batch_id = ? AND batch_status = 'ACTIVE'", [$id, $batch],
        ));
    }

    private function migrate(string $direction): void
    {
        $this->lastMigration = new Version20261106000300($this->ddl, new NullLogger());
        $this->lastMigration->$direction(new Schema());
        foreach ($this->lastMigration->getSql() as $query) {
            if (preg_match('/\A\s*(CREATE|ALTER|DROP)\b/i', $query->getStatement())) ++$this->ddlExecuted;
            $this->ddl->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
        $this->batchSchema = $direction === 'up';
    }

    private function insertCode(array $row, string $seed): void
    {
        $row['code_hash'] = RecoveryBatchFixture::hasher()->hash('synthetic-legacy-'.$seed);
        $this->db->insert('ops_mfa_recovery_codes', $row);
    }
    private function user(): string
    {
        $email = 'r2-legacy-'.bin2hex(random_bytes(8)).'@example.invalid';
        $this->db->insert('ops_users', ['email' => $email, 'email_canonical' => $email,
            'password_hash' => password_hash('synthetic R2 QA only', PASSWORD_BCRYPT, ['cost' => 4]),
            'status' => 'ACTIVE', 'display_name' => 'Disposable timestamp QA',
            'created_at' => '2026-11-06 12:00:00.123456', 'updated_at' => '2026-11-06 12:00:00.123456']);
        return $this->ids[] = $this->db->lastInsertId();
    }
    private function legacyRows(): array
    {
        return $this->db->fetchAllAssociative('SELECT id, ops_user_id, batch_id, code_hash, created_at, used_at FROM ops_mfa_recovery_codes ORDER BY id');
    }
    private function schema(): array
    {
        $result = [];
        foreach (['ops_users', 'ops_mfa_totp', 'ops_mfa_totp_replays', 'ops_mfa_recovery_codes'] as $table) {
            $result[$table] = preg_replace('/ AUTO_INCREMENT=\d+/', '', $this->ddl->fetchAssociative('SHOW CREATE TABLE '.$table)['Create Table']);
        }
        return $result;
    }
}
