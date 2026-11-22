<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use App\Security\Identity\OpsUser;
use Doctrine\DBAL\Connection;

final class OpsRecoveryCodeRepository
{
    private readonly OpsRecoveryBatchRepository $batches;

    public function __construct(
        private readonly Connection $connection,
        private readonly OpsRecoveryCodeHasher $hasher,
        ?OpsRecoveryBatchRepository $batches = null,
    ) {
        $this->batches = $batches ?? new OpsRecoveryBatchRepository($connection);
    }

    public function saveHashes(
        string $userId, string $batchId, #[\SensitiveParameter] array $hashes, \DateTimeImmutable $at,
        #[\SensitiveParameter] ?array $fingerprints = null,
    ): void
    {
        OpsUser::assertId($userId);
        if (!preg_match('/^[a-f0-9]{32}$/D', $batchId) || $hashes === []) {
            throw new \InvalidArgumentException('Invalid recovery batch.');
        }
        foreach ($hashes as $hash) {
            if (!is_string($hash) || !$this->hasher->isHash($hash)) throw new \InvalidArgumentException('Only recovery hashes may be persisted.');
        }
        if (count($hashes) !== count(array_unique($hashes))) throw new \InvalidArgumentException('Duplicate recovery hashes.');
        if ($fingerprints !== null) {
            if (array_keys($fingerprints) !== array_keys($hashes)) throw new \InvalidArgumentException('Recovery lookup set mismatch.');
            foreach ($fingerprints as $fingerprint) {
                if (!is_string($fingerprint) || strlen($fingerprint) !== 32) throw new \InvalidArgumentException('Invalid recovery lookup value.');
            }
        }
        $this->connection->transactional(function () use ($userId, $batchId, $hashes, $at, $fingerprints): void {
            $this->batches->lockOwner($userId);
            if ($this->batches->currentForUpdate($userId) !== null) {
                throw new \LogicException('An unused recovery batch already exists.');
            }
            $this->batches->insertActive($userId, $batchId, $at);
            foreach ($hashes as $index => $hash) {
                if ($fingerprints !== null) {
                    $this->connection->executeStatement(
                        'INSERT INTO ops_mfa_recovery_codes (ops_user_id, batch_id, code_hash, created_at, lookup_fingerprint, lookup_key_version)
                         VALUES (?, ?, ?, ?, UNHEX(?), ?)',
                        [$userId, $batchId, $hash, $this->utc($at), bin2hex($fingerprints[$index]), OpsRecoveryLookupFingerprinter::KEY_VERSION],
                    );
                    continue;
                }
                $this->connection->executeStatement(
                    'INSERT INTO ops_mfa_recovery_codes (ops_user_id, batch_id, code_hash, created_at) VALUES (?, ?, ?, ?)',
                    [$userId, $batchId, $hash, $this->utc($at)],
                );
            }
            $this->batches->insertPointer($userId, $batchId);
        });
    }

    /** @return array{batch: string, code: string}|null */
    public function findOnlineMatch(string $userId, #[\SensitiveParameter] string $fingerprint): ?array
    {
        OpsUser::assertId($userId);
        if (strlen($fingerprint) !== 32) throw new \InvalidArgumentException('Invalid recovery lookup value.');
        // Probe the unique lookup index before inspecting pointer state; never scan a batch.
        $rows = $this->connection->fetchAllAssociative(
            "SELECT c.id, c.batch_id FROM ops_mfa_recovery_codes c FORCE INDEX (uniq_ops_recovery_lookup)
             STRAIGHT_JOIN ops_mfa_recovery_active_batches p ON p.ops_user_id = c.ops_user_id AND p.batch_id = c.batch_id
             STRAIGHT_JOIN ops_mfa_recovery_batches b ON b.batch_id = p.batch_id AND b.ops_user_id = p.ops_user_id AND b.status = 'ACTIVE'
             WHERE c.ops_user_id = ? AND c.lookup_key_version = ? AND c.lookup_fingerprint = UNHEX(?) AND c.used_at IS NULL
             LIMIT 2",
            [$userId, OpsRecoveryLookupFingerprinter::KEY_VERSION, bin2hex($fingerprint)],
        );
        if ($rows === []) return null;
        if (count($rows) !== 1 || !is_string($rows[0]['batch_id'] ?? null)
            || (!is_int($rows[0]['id'] ?? null) && !is_string($rows[0]['id'] ?? null))) {
            throw new \RuntimeException('Recovery lookup unavailable.');
        }
        $id = (string) $rows[0]['id'];
        OpsUser::assertId($id);
        OpsRecoveryBatchRepository::assertBatchId($rows[0]['batch_id']);
        return ['batch' => $rows[0]['batch_id'], 'code' => $id];
    }

    /** Caller holds the owner and current batch locks in the outer transaction. */
    public function consumeOnlineMatch(string $userId, string $batchId, string $codeId, \DateTimeImmutable $at): bool
    {
        if (!$this->connection->isTransactionActive()) throw new \LogicException('Recovery mutation requires a transaction.');
        if ($this->connection->executeStatement(
            'UPDATE ops_mfa_recovery_codes SET used_at = ?
             WHERE id = ? AND ops_user_id = ? AND batch_id = ? AND used_at IS NULL
               AND lookup_key_version = ? AND lookup_fingerprint IS NOT NULL',
            [$this->utc($at), $codeId, $userId, $batchId, OpsRecoveryLookupFingerprinter::KEY_VERSION],
        ) !== 1) return false;
        if ($this->connection->fetchOne(
            'SELECT 1 FROM ops_mfa_recovery_codes WHERE ops_user_id = ? AND batch_id = ? AND used_at IS NULL LIMIT 1',
            [$userId, $batchId],
        ) === false) $this->batches->exhaustActive($userId, $batchId, $at);
        return true;
    }

    public function verifyAndConsume(string $userId, #[\SensitiveParameter] string $code, \DateTimeImmutable $at): bool
    {
        OpsUser::assertId($userId);
        return $this->connection->transactional(function () use ($userId, $code, $at): bool {
            $this->batches->lockOwner($userId);
            $batch = $this->batches->currentForUpdate($userId);
            if ($batch === null) return false;
            $rows = $this->connection->fetchAllAssociative(
                'SELECT id, code_hash FROM ops_mfa_recovery_codes
                 WHERE ops_user_id = ? AND batch_id = ? AND used_at IS NULL ORDER BY id',
                [$userId, $batch['batch_id']],
            );
            foreach ($rows as $row) {
                if (!$this->hasher->verify($code, $row['code_hash'])) continue;
                // A racing request sees zero changed rows after the winner commits.
                $consumed = $this->connection->executeStatement(
                    'UPDATE ops_mfa_recovery_codes SET used_at = ?
                     WHERE id = ? AND ops_user_id = ? AND batch_id = ? AND used_at IS NULL',
                    [$this->utc($at), (string) $row['id'], $userId, $batch['batch_id']],
                ) === 1;
                if ($consumed && (int) $this->connection->fetchOne(
                    'SELECT COUNT(*) FROM ops_mfa_recovery_codes WHERE ops_user_id = ? AND batch_id = ? AND used_at IS NULL',
                    [$userId, $batch['batch_id']],
                ) === 0) $this->batches->exhaustActive($userId, $batch['batch_id'], $at);
                return $consumed;
            }
            return false;
        });
    }

    private function utc(\DateTimeImmutable $at): string { return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'); }
}
