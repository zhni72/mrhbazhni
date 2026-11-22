<?php

declare(strict_types=1);

namespace App\Tests\Fixtures;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\{AbstractPlatform, MySQL84Platform};
use Doctrine\DBAL\Schema\{AbstractSchemaManager, MySQLSchemaManager};

final class RecoveryMigrationMemoryConnection extends Connection
{
    public int $selects = 0;
    public int $statementExecutions = 0;
    public bool $rowsRead = false;

    public function __construct(private readonly array $rows) {}
    public function getDatabasePlatform(): AbstractPlatform { return new MySQL84Platform(); }
    public function createSchemaManager(): AbstractSchemaManager { return new MySQLSchemaManager($this, $this->getDatabasePlatform()); }

    public function iterateAssociative(string $query, array $params = [], array $types = []): \Traversable
    {
        if ($query !== 'SELECT id, ops_user_id, batch_id, created_at, used_at FROM ops_mfa_recovery_codes ORDER BY id') {
            throw new \LogicException('Unexpected row preflight query.');
        }
        ++$this->selects;
        foreach ($this->rows as $row) yield $row;
        $this->rowsRead = true;
    }

    public function fetchAllAssociative(string $query, array $params = [], array $types = []): array
    {
        if (!$this->rowsRead || !str_contains($query, 'GROUP BY batch_id, ops_user_id')) {
            throw new \LogicException('Aggregates used before row validation.');
        }
        ++$this->selects; $groups = [];
        foreach ($this->rows as $row) {
            $key = $row['batch_id'].':'.$row['ops_user_id'];
            if (!isset($groups[$key])) $groups[$key] = ['batch_id' => $row['batch_id'], 'ops_user_id' => $row['ops_user_id'],
                'first_created' => $row['created_at'], 'last_used' => null, 'remaining' => 0];
            $groups[$key]['first_created'] = min($groups[$key]['first_created'], $row['created_at']);
            if ($row['used_at'] === null) ++$groups[$key]['remaining'];
            else $groups[$key]['last_used'] = max($groups[$key]['last_used'] ?? $row['used_at'], $row['used_at']);
        }
        return array_values($groups);
    }

    public function executeStatement(string $sql, array $params = [], array $types = []): int|string
    {
        ++$this->statementExecutions;
        throw new \LogicException('Memory preflight must never execute statements.');
    }
}
