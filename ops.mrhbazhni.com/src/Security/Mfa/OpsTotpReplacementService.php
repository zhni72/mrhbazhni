<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use App\Security\Identity\{OpsUser, OpsUserRepository, OpsUserStatus};
use App\Security\Audit\{OpsAuthenticationAudit, OpsAuditEventCode};
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

final class OpsTotpReplacementService
{
    public function __construct(
        #[Autowire(service: 'doctrine.dbal.default_connection')] private readonly Connection $db,
        private readonly OpsRecoveryRequirement $recovery,
        private readonly OpsRecoverySessionState $recoveryState,
        private readonly OpsMfaFlowGuard $guard,
        private readonly OpsMfaSessionState $primary,
        private readonly OpsTotpReplacementSessionState $sessions,
        private readonly OpsTotpReplacementRepository $replacements,
        private readonly OpsRecoveryBatchRepository $batches,
        private readonly OpsTotpRepository $factors,
        private readonly OpsUserRepository $users,
        private readonly TokenStorageInterface $tokens,
        private readonly OpsMfaSecretCipher $cipher,
        private readonly TotpAuthenticatorInterface $authenticator,
        private readonly OpsTotpCodeInput $input,
        private readonly ClockInterface $clock,
        #[Autowire(service: 'limiter.ops_replacement_identity')] private readonly RateLimiterFactoryInterface $identityLimit,
        #[Autowire(service: 'limiter.ops_replacement_ip')] private readonly RateLimiterFactoryInterface $ipLimit,
        private readonly OpsAuthenticationAudit $audit,
    ) {}

    public function start(Request $request): void
    {
        if (!$this->recovery->isSatisfied($request)) throw self::unavailable();
        $user = $this->guard->current($request);
        [$id, $now] = $this->transaction(function () use ($request, $user): array {
            $this->lockOwner($user);
            $latest = $this->replacements->latestForUpdate($user->id);
            $old = $this->factors->findByUserId($user->id, true);
            if (!$this->recovery->isSatisfied($request)) throw self::unavailable();
            $now = $this->clock->now();
            $at = OpsTotpReplacementRepository::utc($now);
            if ($old === null || $old->confirmedAt === null) throw self::unavailable();
            if ($old->status === OpsTotpStatus::ACTIVE) {
                if ($latest !== null && $latest['status'] !== 'COMPLETED') throw self::unavailable();
                if (!$this->factors->revoke($user->id, $now)) throw self::unavailable();
                $quarantinedAt = $at;
            } else {
                if (!$this->matchesQuarantine($old, $latest)) throw self::unavailable();
                if ($latest['status'] === 'PENDING') {
                    if ($latest['expires_at'] >= $at) throw self::unavailable();
                    $this->replacements->expire($user->id, (string) $latest['id'], $now);
                }
                $quarantinedAt = $latest['quarantined_at'];
            }
            $secret = $this->authenticator->generateSecret();
            try { $encrypted = $this->cipher->encrypt($user->id, $secret); }
            finally { sodium_memzero($secret); }
            $id = $this->replacements->insert($user->id, $old, $quarantinedAt, $user->securityVersion + 1, $encrypted, $now);
            $this->batches->incrementSecurityVersion($user->id, $user->securityVersion, $now);
            $this->audit->critical(OpsAuditEventCode::TOTP_REPLACEMENT_STARTED, $user->id,
                $user->securityVersion, $user->securityVersion + 1);
            $this->guard->assertSessionFor($request, $user);
            $session = $request->getSession();
            if ($this->tokens->getToken() instanceof TwoFactorTokenInterface || $session->has('_ops_mfa')
                || !$this->recoveryState->matches($session, $user, $this->clock->now())) throw self::unavailable();
            return [$id, $now];
        });

        // Only the caller with a confirmed commit may establish the replacement session.
        $fresh = $this->users->findById($user->id);
        if ($fresh === null || $fresh->status !== OpsUserStatus::ACTIVE || $fresh->securityVersion !== $user->securityVersion + 1
            || $fresh->credentialsChangedAt != $user->credentialsChangedAt) throw self::unavailable();
        $this->guard->assertSessionFor($request, $user);
        $session = $request->getSession();
        if (!$session->migrate(true)) throw self::unavailable();
        $session->remove(OpsRecoverySessionState::KEY);
        $this->primary->beginPrimary($session, $fresh);
        $this->tokens->setToken(new PostAuthenticationToken($fresh, 'main', $fresh->getRoles()));
        $this->sessions->begin($session, $fresh, $id, $now);
    }

    public function withPendingIdentity(Request $request, callable $render): mixed
    {
        $user = $this->guard->current($request);
        [$result, $workflow] = $this->transaction(function () use ($request, $user, $render): array {
            [$pending, , , , $workflow] = $this->pendingUnderLock($request, $user);
            return [$render(new OpsTotpVerificationIdentity($user, $pending, $this->cipher)), $workflow];
        });
        $this->guard->assertSessionFor($request, $user);
        $this->requirePendingWorkflow($request, $user, $workflow);
        return $result;
    }

    public function confirm(Request $request, #[\SensitiveParameter] string $code): bool
    {
        $user = $this->guard->current($request);
        [$verified, , , , $workflow] = $this->transaction(fn (): array => $this->pendingUnderLock($request, $user));
        $ip = $request->getClientIp();
        if ($ip === null || !$this->ipLimit->create(hash('sha256', $ip))->consume()->isAccepted()
            || !$this->identityLimit->create(hash('sha256', $user->emailCanonical."\0".$ip))->consume()->isAccepted()) return false;
        $this->guard->current($request);
        $this->requirePendingWorkflow($request, $user, $workflow);
        try {
            $canonical = $this->input->requireCanonical($code);
            $identity = new OpsTotpVerificationIdentity($user, $verified, $this->cipher);
            // Native VALID claims the existing per-user replay ledger before activation begins.
            if (!$this->authenticator->checkCode($identity, $canonical)) return false;
        } catch (\Throwable) {
            return false;
        }

        $this->transaction(function () use ($request, $user, $verified): void {
            [$pending, $old, $now, $batch, $workflow] = $this->pendingUnderLock($request, $user, lockRecoveryBatch: true);
            if ($pending->id !== $verified->id || $pending->secret->keyVersion !== $verified->secret->keyVersion
                || !hash_equals($pending->secret->ciphertext, $verified->secret->ciphertext)
                || !hash_equals($pending->secret->nonce, $verified->secret->nonce)) throw self::unavailable();
            if (!$this->factors->promoteReplacement($old, $pending->secret, $now)) throw self::unavailable();
            $this->replacements->complete($user->id, $pending->id, $now);
            if ($batch !== null) $this->batches->revokeActive($user->id, $batch['batch_id'], $now, 'lost_device');
            $this->batches->incrementSecurityVersion($user->id, $user->securityVersion, $now);
            $this->audit->critical(OpsAuditEventCode::TOTP_REPLACED, $user->id,
                $user->securityVersion, $user->securityVersion + 1);
            $this->guard->assertSessionFor($request, $user);
            // complete() consumed the locked PENDING row in this transaction; recheck its original authorization.
            $this->requirePendingWorkflow($request, $user, $workflow);
        });
        return true;
    }

    private function pendingUnderLock(Request $request, OpsUser $user, bool $lockRecoveryBatch = false): array
    {
        $this->lockOwner($user);
        $latest = $this->replacements->latestForUpdate($user->id);
        $old = $this->factors->findByUserId($user->id, true);
        $batch = $lockRecoveryBatch ? $this->batches->currentForUpdate($user->id) : null;
        $this->guard->current($request);
        if (!$this->matchesQuarantine($old, $latest)) throw self::unavailable();
        $now = $this->requirePendingWorkflow($request, $user, $latest);
        $secret = new OpsEncryptedMfaSecret($latest['secret_ciphertext'], $latest['secret_nonce'], (int) $latest['secret_key_version']);
        return [new OpsTotpEnrollment((string) $latest['id'], $user->id, OpsTotpStatus::PENDING, $secret, $now, $now, null), $old, $now, $batch, $latest];
    }

    private function requirePendingWorkflow(Request $request, OpsUser $user, array $latest): \DateTimeImmutable
    {
        $now = $this->clock->now();
        $session = $request->getSession();
        $marker = $this->sessions->current($session, $user, $now);
        if ($marker === null || $this->tokens->getToken() instanceof TwoFactorTokenInterface
            || $session->has('_ops_mfa') || $session->has(OpsRecoverySessionState::KEY)
            || $latest['status'] !== 'PENDING'
            || (string) $latest['id'] !== $marker['workflow_id'] || (int) $latest['security_version'] !== $user->securityVersion
            || $latest['started_at'] !== $marker['started_at'] || $latest['expires_at'] < OpsTotpReplacementRepository::utc($now)) {
            throw self::unavailable();
        }
        return $now;
    }

    private function matchesQuarantine(?OpsTotpEnrollment $old, ?array $workflow): bool
    {
        return $old?->status === OpsTotpStatus::REVOKED && $old->confirmedAt !== null && $workflow !== null
            && in_array($workflow['status'], ['PENDING', 'EXPIRED'], true) && (string) $workflow['old_totp_id'] === $old->id
            && $workflow['old_confirmed_at'] === OpsTotpReplacementRepository::utc($old->confirmedAt);
    }

    private function lockOwner(OpsUser $user): void
    {
        $row = $this->batches->lockOwner($user->id);
        if ($row['status'] !== 'ACTIVE' || (int) $row['security_version'] !== $user->securityVersion
            || $row['credentials_changed_at'] !== $user->credentialsChangedAt?->format('Y-m-d H:i:s.u')) throw self::unavailable();
    }

    private function transaction(callable $action): mixed
    {
        if ($this->db->isTransactionActive() || !$this->db->isAutoCommit()) throw self::unavailable();
        try { return $this->db->transactional($action); }
        catch (\Throwable) { throw self::unavailable(); }
    }

    private static function unavailable(): \RuntimeException { return new \RuntimeException('Replacement unavailable.'); }
}
