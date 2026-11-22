<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use Psr\Clock\ClockInterface;
use App\Security\Audit\{OpsAuthenticationAudit, OpsAuditEventCode};
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Scheb\TwoFactorBundle\Model\PersisterInterface;

final class OpsSchebPersister implements PersisterInterface
{
    public function __construct(
        private readonly OpsTotpRepository $repository, private readonly ClockInterface $clock,
        #[Autowire(service: 'doctrine.dbal.default_connection')] private readonly Connection $db,
        private readonly OpsAuthenticationAudit $audit,
    ) {}

    public function persist(object $user): void
    {
        if (!$user instanceof OpsTotpVerificationIdentity) throw new \InvalidArgumentException('Unsupported MFA persistence identity.');
        $pending = $user->stagedActivation();
        if ($pending === null) return;
        $this->db->transactional(function () use ($pending): void {
            if (!$this->repository->activateVerified($pending->userId, $pending->secret, $this->clock->now())) {
                throw new \RuntimeException('MFA enrollment changed before persistence.');
            }
            $this->audit->critical(OpsAuditEventCode::TOTP_ENROLLED, $pending->userId);
        });
        $user->acknowledgePersistence();
    }
}
