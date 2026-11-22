<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use App\Security\Identity\OpsUser;
use App\Security\Audit\{OpsAuthenticationAudit, OpsAuditEventCode};
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Scheb\TwoFactorBundle\Security\Authentication\Exception\InvalidTwoFactorCodeException;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Backup\BackupCodeManagerInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\{BackupCodeEvents, TwoFactorAuthenticationEvent, TwoFactorAuthenticationEvents, TwoFactorCodeEvent};
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\{Request, RequestStack};
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final class OpsRecoveryBackupCodeManager implements BackupCodeManagerInterface, EventSubscriberInterface
{
    public function __construct(
        #[Autowire(service: 'doctrine.dbal.default_connection')] private readonly Connection $db,
        private readonly OpsRecoveryCodeRepository $codes,
        private readonly OpsRecoveryBatchRepository $batches,
        private readonly OpsRecoveryLookupFingerprinter $lookup,
        private readonly OpsRecoveryProof $proof,
        private readonly RequestStack $requests,
        private readonly TokenStorageInterface $tokens,
        private readonly ClockInterface $clock,
        #[Autowire(service: 'limiter.ops_recovery_identity')] private readonly RateLimiterFactoryInterface $identityLimit,
        #[Autowire(service: 'limiter.ops_recovery_ip')] private readonly RateLimiterFactoryInterface $ipLimit,
        private readonly OpsAuthenticationAudit $audit,
    ) {}

    public function checkInputShape(TwoFactorAuthenticationEvent $event): void
    {
        $request = $this->recoveryRequest();
        if ($request === null) return;
        $fields = $request->request->all();
        // Scheb's form reader checks query parameters before the body.
        if ($fields['_ops_factor'] !== 'saved-code' || !is_string($fields['_auth_code'] ?? '')
            || !is_string($fields['_csrf_token'] ?? '') || $request->query->has('_auth_code')
            || $request->query->has('_csrf_token')) {
            throw self::invalid();
        }
    }

    public function onCheck(TwoFactorCodeEvent $event): void
    {
        $request = $this->recoveryRequest();
        if ($request === null) return;
        try {
            $user = $this->intermediateUser($event->getUser());
            $ip = $request->getClientIp();
            if ($ip === null
                || !$this->ipLimit->create(hash('sha256', $ip))->consume()->isAccepted()
                || !$this->identityLimit->create(hash('sha256', $user->emailCanonical."\0".$ip))->consume()->isAccepted()) {
                $this->audit->markRecoveryRateLimited($request);
                throw self::invalid();
            }
        } catch (\Throwable) {
            throw self::invalid();
        }
    }

    public function onInvalid(): void
    {
        // An explicit recovery attempt never falls back to TOTP.
        if ($this->recoveryRequest() !== null) throw self::invalid();
    }

    public function isBackupCode(object $user, #[\SensitiveParameter] string $code): bool
    {
        $request = $this->recoveryRequest();
        if ($request === null) return false;
        try {
            $user = $this->intermediateUser($user);
            $canonical = $this->canonicalInput($request, $code);
            if ($canonical === '') return false;
            $match = $this->codes->findOnlineMatch($user->id, $this->lookup->fingerprint($user->id, $canonical));
            if ($match === null) return false;
            $this->proof->expect($request, $user, $match['batch'], $match['code']);
            return true;
        } catch (\Throwable) {
            throw self::invalid();
        }
    }

    public function invalidateBackupCode(object $user, #[\SensitiveParameter] string $code): void
    {
        try {
            $request = $this->recoveryRequest() ?? throw self::invalid();
            $user = $this->intermediateUser($user);
            $canonical = $this->canonicalInput($request, $code);
            $expected = $this->proof->expectedMatch($request, $user);
            if ($canonical === '' || $expected === null || $this->db->isTransactionActive() || !$this->db->isAutoCommit()) {
                throw self::invalid();
            }
            $this->db->transactional(function () use ($user, $expected): void {
                // Keep owner, batch and the exact preverified row pinned through COMMIT.
                $owner = $this->batches->lockOwner($user->id);
                if ($owner['status'] !== 'ACTIVE' || (int) $owner['security_version'] !== $user->securityVersion
                    || $owner['credentials_changed_at'] !== $user->credentialsChangedAt?->format('Y-m-d H:i:s.u')
                ) {
                    throw self::invalid();
                }
                $batch = $this->batches->currentForUpdate($user->id);
                if ($batch === null || !hash_equals($expected['batch'], $batch['batch_id'])
                    || !$this->codes->consumeOnlineMatch($user->id, $expected['batch'], $expected['code'], $this->clock->now())) {
                    throw self::invalid();
                }
                $this->audit->critical(OpsAuditEventCode::RECOVERY_CODE_CONSUMED, $user->id,
                    $user->securityVersion, $user->securityVersion);
            });
            // An unknown COMMIT outcome can burn the code but never authenticates the request.
            $this->proof->recordConsumption($request, $user);
        } catch (\Throwable) {
            // Never attach driver errors, bound secrets or credential values.
            throw self::invalid();
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [
            TwoFactorAuthenticationEvents::ATTEMPT => ['checkInputShape', 1024],
            BackupCodeEvents::CHECK => 'onCheck',
            BackupCodeEvents::INVALID => 'onInvalid',
        ];
    }

    private function recoveryRequest(): ?Request
    {
        $request = $this->requests->getMainRequest();
        return $request !== null && $request === $this->requests->getCurrentRequest() && $request->isMethod('POST')
            && $request->attributes->get('_route') === 'ops_mfa_check' && $request->request->has('_ops_factor') ? $request : null;
    }

    private function intermediateUser(object $user): OpsUser
    {
        $token = $this->tokens->getToken();
        if (!$user instanceof OpsUser || !$token instanceof TwoFactorTokenInterface || $token->getUser() !== $user) {
            throw self::invalid();
        }
        return $user;
    }

    private function canonicalInput(Request $request, #[\SensitiveParameter] string $code): string
    {
        $raw = $request->request->all()['_auth_code'] ?? null;
        return is_string($raw) && $raw === $code ? OpsRecoveryCodeFormat::canonicalize($raw) : '';
    }

    private static function invalid(): InvalidTwoFactorCodeException
    {
        return new InvalidTwoFactorCodeException(InvalidTwoFactorCodeException::MESSAGE);
    }
}
