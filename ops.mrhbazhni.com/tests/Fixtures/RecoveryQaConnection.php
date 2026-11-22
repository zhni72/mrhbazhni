<?php

declare(strict_types=1);

namespace App\Tests\Fixtures;

use Doctrine\DBAL\Connection;

final class RecoveryQaConnection extends Connection
{
    public bool $loseNextCommitAck = false;
    public bool $trackDiscovery = false;
    public array $discoveryQueries = [];
    public ?\Closure $afterReplacementIo = null;

    public function commit(): void
    {
        parent::commit();
        if ($this->loseNextCommitAck && !$this->isTransactionActive()) {
            $this->loseNextCommitAck = false;
            $this->close();
            $driverError = new class extends \RuntimeException implements \Doctrine\DBAL\Driver\Exception {
                public function getSQLState(): ?string { return '08S01'; }
            };
            throw new \Doctrine\DBAL\Exception\ConnectionLost($driverError, null);
        }
    }

    public function executeQuery(string $sql, array $params = [], array $types = [], ?\Doctrine\DBAL\Cache\QueryCacheProfile $qcp = null): \Doctrine\DBAL\Result
    {
        if ($this->trackDiscovery && str_contains($sql, 'ops_mfa_recovery_')) $this->discoveryQueries[] = $sql;
        $result = parent::executeQuery($sql, $params, $types, $qcp);
        ($this->afterReplacementIo)?->__invoke($sql);
        return $result;
    }

    public function executeStatement(string $sql, array $params = [], array $types = []): int|string
    {
        $written = parent::executeStatement($sql, $params, $types);
        ($this->afterReplacementIo)?->__invoke($sql);
        return $written;
    }
}
