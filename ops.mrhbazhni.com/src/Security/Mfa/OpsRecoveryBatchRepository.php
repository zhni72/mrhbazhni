<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use App\Security\Identity\OpsUser;
use Doctrine\DBAL\Connection;

final class OpsRecoveryBatchRepository
{
    public function __construct(private readonly Connection $connection) {}

    public function lockOwner(string $userId): array
    {
        $this->requireTransaction(); OpsUser::assertId($userId);
        return $this->connection->fetchAssociative(
            'SELECT id, status, security_version, credentials_changed_at FROM ops_users WHERE id = ? FOR UPDATE', [$userId],
        ) ?: throw new \RuntimeException('Recovery owner unavailable.');
    }

    public function currentForUpdate(string $userId): ?array
    {
        $this->requireTransaction(); OpsUser::assertId($userId);
        $row = $this->connection->fetchAssociative(
            'SELECT b.batch_id, b.ops_user_id, b.status, b.created_at, b.revoked_at, b.exhausted_at, b.revocation_reason
             FROM ops_mfa_recovery_active_batches p
             INNER JOIN ops_mfa_recovery_batches b ON b.batch_id = p.batch_id AND b.ops_user_id = p.ops_user_id
             WHERE p.ops_user_id = ? FOR UPDATE', [$userId],
        );
        if ($row !== false) {
            if ($row['status'] !== 'ACTIVE') throw new \RuntimeException('Recovery pointer unavailable.');
            return $row;
        }
        if ((int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM ops_mfa_recovery_batches WHERE ops_user_id = ? AND status = 'ACTIVE'", [$userId],
        ) !== 0) throw new \RuntimeException('Recovery pointer unavailable.');
        return null;
    }

    public function summary(string $userId): ?array
    {
        OpsUser::assertId($userId);
        $row = $this->connection->fetchAssociative(
            'SELECT b.batch_id, b.status, b.created_at,
                (SELECT COUNT(*) FROM ops_mfa_recovery_codes c
                 WHERE c.ops_user_id = p.ops_user_id AND c.batch_id = p.batch_id AND c.used_at IS NULL) AS remaining
             FROM ops_mfa_recovery_active_batches p
             INNER JOIN ops_mfa_recovery_batches b ON b.batch_id = p.batch_id AND b.ops_user_id = p.ops_user_id
             WHERE p.ops_user_id = ?', [$userId],
        );
        if ($row === false) {
            if ((int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM ops_mfa_recovery_batches WHERE ops_user_id = ? AND status = 'ACTIVE'", [$userId],
            ) !== 0) throw new \RuntimeException('Recovery pointer unavailable.');
            return null;
        }
        if ($row['status'] !== 'ACTIVE') throw new \RuntimeException('Recovery pointer unavailable.');
        $row['remaining'] = (int) $row['remaining'];
        return $row;
    }

    public function insertActive(string $userId, string $batchId, \DateTimeImmutable $at): void
    {
        $this->requireTransaction(); OpsUser::assertId($userId); self::assertBatchId($batchId);
        $this->expectOne($this->connection->executeStatement(
            "INSERT INTO ops_mfa_recovery_batches (batch_id, ops_user_id, status, created_at) VALUES (?, ?, 'ACTIVE', ?)",
            [$batchId, $userId, $this->utc($at)],
        ));
    }

    public function insertPointer(string $userId, string $batchId): void
    {
        $this->requireTransaction(); OpsUser::assertId($userId); self::assertBatchId($batchId);
        $this->expectOne($this->connection->executeStatement(
            "INSERT INTO ops_mfa_recovery_active_batches (ops_user_id, batch_id, batch_status) VALUES (?, ?, 'ACTIVE')",
            [$userId, $batchId],
        ));
    }

    public function revokeActive(string $userId, string $batchId, \DateTimeImmutable $at, string $reason): void
    {
        if (!preg_match('/\A[a-z][a-z0-9_]{0,63}\z/D', $reason)) throw new \InvalidArgumentException('Invalid revocation reason.');
        $this->removePointer($userId, $batchId);
        $this->expectOne($this->connection->executeStatement(
            "UPDATE ops_mfa_recovery_batches SET status = 'REVOKED', revoked_at = ?, revocation_reason = ?
             WHERE batch_id = ? AND ops_user_id = ? AND status = 'ACTIVE'",
            [$this->utc($at), $reason, $batchId, $userId],
        ));
    }

    public function exhaustActive(string $userId, string $batchId, \DateTimeImmutable $at): void
    {
        $this->requireTransaction(); OpsUser::assertId($userId); self::assertBatchId($batchId);
        if ((int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM ops_mfa_recovery_codes WHERE ops_user_id = ? AND batch_id = ? AND used_at IS NULL',
            [$userId, $batchId],
        ) !== 0) throw new \LogicException('Recovery batch is not exhausted.');
        $this->removePointer($userId, $batchId);
        $this->expectOne($this->connection->executeStatement(
            "UPDATE ops_mfa_recovery_batches SET status = 'EXHAUSTED', exhausted_at = ?
             WHERE batch_id = ? AND ops_user_id = ? AND status = 'ACTIVE'",
            [$this->utc($at), $batchId, $userId],
        ));
    }

    public function incrementSecurityVersion(string $userId, int $expectedVersion, \DateTimeImmutable $at): void
    {
        $this->requireTransaction(); OpsUser::assertId($userId);
        $this->expectOne($this->connection->executeStatement(
            "UPDATE ops_users SET security_version = security_version + 1, updated_at = ?
             WHERE id = ? AND security_version = ? AND status = 'ACTIVE'",
            [$this->utc($at), $userId, $expectedVersion],
        ));
    }

    public static function assertBatchId(string $batchId): void
    {
        if (!preg_match('/\A[0-9a-f]{32}\z/D', $batchId)) throw new \InvalidArgumentException('Invalid recovery batch.');
    }

    private function removePointer(string $userId, string $batchId): void
    {
        $this->requireTransaction(); OpsUser::assertId($userId); self::assertBatchId($batchId);
        $this->expectOne($this->connection->executeStatement(
            'DELETE FROM ops_mfa_recovery_active_batches WHERE ops_user_id = ? AND batch_id = ?', [$userId, $batchId],
        ));
    }
    private function requireTransaction(): void
    {
        if (!$this->connection->isTransactionActive()) throw new \LogicException('Recovery mutation requires a transaction.');
    }
    private function expectOne(int|string $written): void
    {
        if ($written !== 1) throw new \RuntimeException('Recovery state changed.');
    }
    private function utc(\DateTimeImmutable $at): string { return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'); }
}
