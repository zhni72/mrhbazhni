<?php

declare(strict_types=1);

namespace App\Tests\Fixtures;

use Doctrine\DBAL\Connection;

/** Faults are enabled only by isolated real-engine QA. Never a runtime service. */
final class CriticalAuditQaConnection extends Connection
{
    public bool $failAudit = false;
    public bool $loseNextCommitAck = false;
    public array $auditTransactions = [];
    public ?\Closure $beforeAudit = null;

    public function executeStatement(string $sql, array $params = [], array $types = []): int|string
    {
        if (str_starts_with($sql, 'INSERT INTO ops_security_audit_events')) {
            $this->auditTransactions[] = $this->isTransactionActive();
            ($this->beforeAudit)?->__invoke();
            if ($this->failAudit) throw new \RuntimeException('QA audit storage failure.');
        }
        return parent::executeStatement($sql, $params, $types);
    }

    public function commit(): void
    {
        parent::commit();
        if ($this->loseNextCommitAck && !$this->isTransactionActive()) {
            $this->loseNextCommitAck = false;
            $this->close();
            throw new \RuntimeException('QA lost commit acknowledgement.');
        }
    }
}
