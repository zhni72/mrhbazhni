<?php

declare(strict_types=1);

namespace App\Security\Audit;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class OpsSecurityAuditWriter
{
    public function __construct(
        #[Autowire(service: 'doctrine.dbal.default_connection')] private readonly Connection $db,
        private readonly ClockInterface $clock,
    ) {}

    public function write(OpsSecurityAuditEvent $event): OpsAuditId
    {
        $event->validate();
        $id = OpsAuditId::generate();
        $at = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
        $affected = $this->db->executeStatement(
            'INSERT INTO ops_security_audit_events
             (event_id, operation_id, occurred_at, event_code, outcome, source_channel, source_component,
              actor_user_id, target_user_id, role_code, reason_code, security_version_before, security_version_after)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$id->bytes(), $event->operationId->bytes(), $at, $event->code->value, $event->outcome->value,
                $event->channel->value, $event->component->value, $event->actorUserId, $event->targetUserId,
                $event->role?->value, $event->reason?->value, $event->securityVersionBefore, $event->securityVersionAfter],
        );
        if ($affected !== 1 && $affected !== '1') throw new \RuntimeException('Security audit insertion failed.');
        return $id;
    }
}
