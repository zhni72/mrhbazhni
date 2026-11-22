<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use App\Security\Identity\OpsUser;
use App\Security\Audit\{OpsAuthenticationAudit, OpsAuditEventCode};
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Clock\ClockInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;

final class OpsMfaEnrollmentService
{
    public function __construct(
        private readonly OpsTotpRepository $repository,
        private readonly OpsMfaSecretCipher $cipher,
        private readonly TotpAuthenticatorInterface $authenticator,
        private readonly OpsTotpCodeInput $input,
        private readonly OpsSchebPersister $persister,
        private readonly OpsMfaFlowGuard $guard,
        private readonly ClockInterface $clock,
        #[Autowire(service: 'doctrine.dbal.default_connection')] private readonly Connection $db,
        private readonly OpsAuthenticationAudit $audit,
    ) {}

    public function start(OpsUser $user): void
    {
        $user = $this->guard->fresh($user);
        $row = $this->repository->findByUserId($user->id);
        if ($row !== null) {
            if ($row->status !== OpsTotpStatus::PENDING) throw new \RuntimeException('Enrollment unavailable.');
            return;
        }
        $secret = $this->authenticator->generateSecret();
        try {
            $encrypted = $this->cipher->encrypt($user->id, $secret);
            $inserted = false;
            try {
                $this->db->transactional(function () use ($user, $encrypted, &$inserted): void {
                    $this->repository->savePending($user->id, $encrypted, $this->clock->now());
                    $inserted = true;
                    $this->audit->critical(OpsAuditEventCode::TOTP_ENROLLMENT_STARTED, $user->id,
                        $user->securityVersion, $user->securityVersion);
                });
            } catch (UniqueConstraintViolationException) {
                if ($inserted) throw new \RuntimeException('Enrollment unavailable.');
                // Concurrent initial POSTs converge on the unique pending factor, never replace it.
                if ($this->repository->findByUserId($user->id)?->status !== OpsTotpStatus::PENDING) {
                    throw new \RuntimeException('Enrollment unavailable.');
                }
            }
        } finally {
            sodium_memzero($secret);
        }
    }

    public function confirm(OpsUser $user, #[\SensitiveParameter] string $code): bool
    {
        $code = $this->input->requireCanonical($code);
        $user = $this->guard->fresh($user);
        $row = $this->repository->findByUserId($user->id);
        if ($row?->status !== OpsTotpStatus::PENDING) return false;
        $identity = new OpsTotpVerificationIdentity($user, $row, $this->cipher);
        // No outer transaction: the replay claim must be durable before activation.
        if (!$this->authenticator->checkCode($identity, $code)) return false;
        $this->guard->fresh($user);
        $identity->stageActivationAfterVerification();
        $this->persister->persist($identity);
        return true;
    }
}
