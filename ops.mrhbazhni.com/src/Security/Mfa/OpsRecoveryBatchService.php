<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use App\Security\Audit\{OpsAuthenticationAudit, OpsAuditEventCode};
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class OpsRecoveryBatchService
{
    public function __construct(
        private readonly Connection $connection,
        private readonly OpsRecoveryBatchRepository $batches,
        private readonly OpsRecoveryCodeRepository $codes,
        private readonly OpsRecoveryCodeHasher $hasher,
        private readonly OpsRecoveryCodeGenerator $generator,
        private readonly OpsRecoveryLookupFingerprinter $lookup,
        private readonly OpsRecentMfaRequirement $recent,
        private readonly ClockInterface $clock,
        private readonly OpsAuthenticationAudit $audit,
    ) {}

    public function issueInitial(): OpsRecoveryCodeIssue { return $this->issue(null); }

    public function regenerate(string $expectedBatchId): OpsRecoveryCodeIssue
    {
        OpsRecoveryBatchRepository::assertBatchId($expectedBatchId);
        return $this->issue($expectedBatchId);
    }

    private function issue(?string $expectedBatchId): OpsRecoveryCodeIssue
    {
        $user = $this->recent->requireUser();
        // Never return plaintext while a caller-owned transaction can still roll back.
        if ($this->connection->isTransactionActive() || !$this->connection->isAutoCommit()) {
            throw new \LogicException('Recovery issuance requires an independent transaction.');
        }
        try {
            $plain = $this->connection->transactional(function () use ($user, $expectedBatchId): array {
                $owner = $this->batches->lockOwner($user->id);
                // A contended lock may have outlived the recent-MFA window.
                $this->recent->requireUser();
                $credentials = $user->credentialsChangedAt?->format('Y-m-d H:i:s.u');
                if ($owner['status'] !== 'ACTIVE' || (int) $owner['security_version'] !== $user->securityVersion
                    || $owner['credentials_changed_at'] !== $credentials) {
                    throw new AccessDeniedException('Authentication unavailable.');
                }
                $current = $this->batches->currentForUpdate($user->id);
                if ($expectedBatchId === null && $current !== null) throw new OpsRecoveryBatchConflict('active_batch_exists');
                if ($expectedBatchId !== null && ($current === null || !hash_equals($current['batch_id'], $expectedBatchId))) {
                    throw new OpsRecoveryBatchConflict('batch_changed');
                }
                $at = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
                $plain = $this->generator->generate();
                $hashes = array_map($this->hasher->hash(...), $plain);
                $fingerprints = array_map(fn (#[\SensitiveParameter] string $code): string => $this->lookup->fingerprint($user->id, $code), $plain);
                // Revoke first inside the transaction: the DB permits only one ACTIVE row.
                if ($current !== null) $this->batches->revokeActive($user->id, $current['batch_id'], $at, 'regenerated');
                $this->codes->saveHashes($user->id, bin2hex(random_bytes(16)), $hashes, $at, $fingerprints);
                if ($current !== null) $this->batches->incrementSecurityVersion($user->id, $user->securityVersion, $at);
                $this->audit->critical($current === null ? OpsAuditEventCode::RECOVERY_CODES_GENERATED
                    : OpsAuditEventCode::RECOVERY_CODES_REGENERATED, $user->id, $user->securityVersion,
                    $user->securityVersion + ($current === null ? 0 : 1));
                return $plain;
            });
            // The only public secret-bearing result is constructed after COMMIT.
            return new OpsRecoveryCodeIssue($plain, $expectedBatchId !== null);
        } catch (OpsRecoveryBatchConflict|AccessDeniedException $e) {
            throw $e;
        } catch (\Throwable) {
            // Do not propagate SQL/hash arguments in a previous-exception chain.
            throw new \RuntimeException('Recovery issuance unavailable.');
        }
    }
}
