<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Tests\Fixtures\RecoveryMigrationMemoryConnection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\AbortMigration;
use DoctrineMigrations\Version20261106000300;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class RecoveryMigrationPreflightTest extends TestCase
{
    #[DataProvider('invalidHistories')]
    public function testEveryInvalidHistoryAbortsBeforeAnyDdl(array $rows, string $category): void
    {
        require_once dirname(__DIR__, 2).'/migrations/Version20261106000300.php';
        $db = new RecoveryMigrationMemoryConnection($rows);
        $migration = new Version20261106000300($db, new NullLogger());
        try { $migration->up(new Schema()); self::fail('Invalid legacy history must abort.'); }
        catch (AbortMigration $e) {
            self::assertStringContainsString($category, $e->getMessage());
            self::assertStringNotContainsString('SECRET_HASH_CANARY', $e->getMessage());
            self::assertStringNotContainsString('SECRET_TIMESTAMP_CANARY', $e->getMessage());
        }
        self::assertSame([], $migration->getSql());
        self::assertSame(0, $db->statementExecutions);
        self::assertGreaterThanOrEqual(1, $db->selects); // Preflight SELECTs are real reads, not DDL.
    }

    public static function invalidHistories(): iterable
    {
        $row = self::row();
        foreach (['0000-00-00 00:00:00', '0000-00-00 00:00:00.000000', '2026-00-06 12:00:00.000000',
            '2026-11-00 12:00:00.000000', '2026-02-30 12:00:00.123456', '2026-13-06 12:00:00.000000',
            '2026-11-06 24:00:00.000000', '2026-11-06 12:60:00.000000', '2026-11-06 12:00:60.000000',
            '0001-01-01 00:00:00', '2026-11-06 12:00:00.12345', '2026-11-06 12:00:00.000000 ',
            'SECRET_TIMESTAMP_CANARY', '', null, 123, []] as $bad) {
            yield 'created-'.get_debug_type($bad).'-'.md5(serialize($bad)) => [[array_replace($row, ['created_at' => $bad])], 'invalid_created_at'];
            if ($bad !== null) yield 'used-'.get_debug_type($bad).'-'.md5(serialize($bad)) => [[array_replace($row, ['used_at' => $bad])], 'invalid_used_at'];
        }
        $missing = $row; unset($missing['created_at']); yield 'missing-created' => [[$missing], 'invalid_created_at'];
        $missing = $row; unset($missing['used_at']); yield 'missing-used' => [[$missing], 'missing_used_at'];
        yield 'one-microsecond-antidated' => [[array_replace($row, ['used_at' => '2026-11-06 12:00:00.123455'])], 'used_before_created'];
        $later = array_replace($row, ['id' => '2', 'used_at' => '2026-11-06 12:05:00.123456']);
        $antidated = array_replace($row, ['id' => '3', 'created_at' => '2026-11-06 12:03:00.123456', 'used_at' => '2026-11-06 12:02:00.123456']);
        yield 'mixed-hidden-antidated' => [[$row, $later, $antidated], 'used_before_created'];
        yield 'fully-consumed-hidden-antidated' => [[$later, $antidated], 'used_before_created'];
        yield 'multiple-unused-batches' => [[$row, array_replace($row, ['id' => '2', 'batch_id' => str_repeat('b', 32)])], 'Multiple unused'];
        yield 'cross-owner-batch' => [[$row, array_replace($row, ['id' => '2', 'ops_user_id' => '2'])], 'ownership'];
        yield 'invalid-batch-id' => [[array_replace($row, ['batch_id' => 'invalid'])], 'identifiers'];
    }

    #[DataProvider('validHistories')]
    public function testValidRawFormsFinishRowValidationBeforeAggregateAndDdl(array $rows): void
    {
        require_once dirname(__DIR__, 2).'/migrations/Version20261106000300.php';
        $db = new RecoveryMigrationMemoryConnection($rows);
        $migration = new Version20261106000300($db, new NullLogger()); $migration->up(new Schema());
        self::assertTrue($db->rowsRead); self::assertSame(2, $db->selects);
        self::assertCount(6, $migration->getSql()); self::assertSame(0, $db->statementExecutions);
    }

    public static function validHistories(): iterable
    {
        $row = self::row(); yield 'unused-microseconds' => [[$row]];
        yield 'equal-microseconds' => [[array_replace($row, ['used_at' => $row['created_at']])]];
        yield 'whole-seconds' => [[array_replace($row, ['created_at' => '2026-11-06 12:00:00', 'used_at' => '2026-11-06 12:00:00'])]];
        yield 'omitted-zero-fraction' => [[array_replace($row, ['created_at' => '2026-11-06 12:00:00', 'used_at' => '2026-11-06 12:00:00.000000'])]];
        yield 'explicit-zero-fraction' => [[array_replace($row, ['created_at' => '2026-11-06 12:00:00.000000', 'used_at' => '2026-11-06 12:00:00'])]];
        yield 'leap-day' => [[array_replace($row, ['created_at' => '2024-02-29 23:59:59.999999', 'used_at' => '2024-03-01 00:00:00.000000'])]];
        $used = array_replace($row, ['id' => '2', 'used_at' => '2026-11-06 12:00:00.123457']);
        yield 'valid-mixed' => [[$row, $used]];
        yield 'valid-fully-consumed' => [[$used, array_replace($used, ['id' => '3'])]];
        yield 'no-legacy-rows' => [[]];
    }

    private static function row(): array
    {
        return ['id' => '17', 'ops_user_id' => '1', 'batch_id' => str_repeat('a', 32),
            'created_at' => '2026-11-06 12:00:00.123456', 'used_at' => null, 'code_hash' => 'SECRET_HASH_CANARY'];
    }
}
