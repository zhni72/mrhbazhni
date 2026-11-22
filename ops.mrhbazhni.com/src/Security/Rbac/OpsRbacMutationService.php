<?php

declare(strict_types=1);

namespace App\Security\Rbac;

use App\Security\Identity\{OpsUser, OpsUserStatus};
use App\Security\Audit\{OpsAuditId, OpsAuditEventCode, OpsAuditOutcome, OpsAuditSourceChannel, OpsAuditSourceComponent, OpsAuditRole, OpsAuditReason, OpsSecurityAuditEvent, OpsSecurityAuditWriter};
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;

final class OpsRbacMutationService
{
    private const ADMIN = 'SECURITY_ADMIN';
    private const ROLES = [self::ADMIN, 'OPERATIONS_MANAGER', 'RESERVATIONS_MANAGER', 'TEAM_MANAGER', 'AUDITOR'];

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.default_connection')] private readonly Connection $db,
        private readonly OpsRbacTransaction $transaction,
        private readonly TokenStorageInterface $tokens,
        private readonly AccessDecisionManagerInterface $decisions,
        private readonly ClockInterface $clock,
        private readonly OpsSecurityAuditWriter $audit,
    ) {}

    public function bootstrap(): void
    {
        if (\PHP_SAPI !== 'cli') throw OpsRbacTransaction::refused();
        $operationId = OpsAuditId::generate();

        $this->transaction->run(function (array $state) use ($operationId): void {
            if ($state['consumed_at'] !== null) throw OpsRbacTransaction::refused();

            // The C3 workflow locks this row before touching ops_users.
            $c3 = $this->db->fetchAllAssociative(
                'SELECT bootstrap_key, consumed_at, consumed_user_id FROM ops_identity_bootstrap FOR UPDATE',
            );
            $users = $this->db->fetchAllAssociative(
                'SELECT id, status, security_version FROM ops_users ORDER BY id LIMIT 2 FOR UPDATE',
            );
            if (count($c3) !== 1 || $c3[0]['bootstrap_key'] !== 'initial_ops_identity'
                || !OpsRbacTransaction::isUtcTimestamp($c3[0]['consumed_at'])
                || count($users) !== 1 || $users[0]['status'] !== OpsUserStatus::ACTIVE->value
                || (string) $c3[0]['consumed_user_id'] !== (string) $users[0]['id']
                || $this->db->fetchOne('SELECT user_id FROM ops_user_roles LIMIT 1 FOR UPDATE') !== false) {
                throw OpsRbacTransaction::refused();
            }

            $target = $users[0];
            $id = (string) $target['id'];
            OpsUser::assertId($id);
            $this->requireCatalogRole(self::ADMIN);
            $at = $this->utcNow();
            $this->insertRole($id, self::ADMIN, $at, null);
            $this->advanceVersion($target, $at);
            $this->requireOne($this->db->executeStatement(
                'UPDATE ops_rbac_bootstrap SET consumed_at = ?, consumed_user_id = ?
                 WHERE bootstrap_key = ? AND consumed_at IS NULL AND consumed_user_id IS NULL',
                [$at, $id, OpsRbacTransaction::KEY],
            ));
            $this->audit->write(new OpsSecurityAuditEvent(
                $operationId, OpsAuditEventCode::RBAC_BOOTSTRAP_SUCCEEDED, OpsAuditOutcome::SUCCESS,
                OpsAuditSourceChannel::CLI, OpsAuditSourceComponent::RBAC_BOOTSTRAP,
                targetUserId: $id, role: OpsAuditRole::SECURITY_ADMIN,
                securityVersionBefore: (int) $target['security_version'],
                securityVersionAfter: (int) $target['security_version'] + 1,
            ));
        });
    }

    /** The actor is derived from the current authenticated token, never caller supplied. */
    public function assignRole(string $targetId, string $role, OpsAuditSourceChannel $sourceChannel = OpsAuditSourceChannel::SYSTEM): bool
    {
        return $this->mutate($targetId, $role, true, $sourceChannel);
    }

    public function revokeRole(string $targetId, string $role, OpsAuditSourceChannel $sourceChannel = OpsAuditSourceChannel::SYSTEM): bool
    {
        return $this->mutate($targetId, $role, false, $sourceChannel);
    }

    private function mutate(string $targetId, string $role, bool $assign, OpsAuditSourceChannel $sourceChannel): bool
    {
        $operationId = OpsAuditId::generate();
        $actor = $this->tokens->getToken()?->getUser();
        try {
            return $this->performMutation($targetId, $role, $assign, $operationId, $sourceChannel);
        } catch (OpsRbacMutationDenied $denial) {
            // Never append inside an outstanding transaction or retry a failed audit.
            try {
                if (!$this->db->isTransactionActive() && $this->db->isAutoCommit()) {
                    $target = null;
                    try { OpsUser::assertId($targetId); $target = $targetId; } catch (\InvalidArgumentException) {}
                    $lastAdmin = $denial->reason === OpsAuditReason::LAST_SECURITY_ADMIN;
                    $this->audit->write(new OpsSecurityAuditEvent(
                        $operationId,
                        $lastAdmin ? OpsAuditEventCode::LAST_SECURITY_ADMIN_PROTECTION_TRIGGERED
                            : ($assign ? OpsAuditEventCode::ROLE_ASSIGN_DENIED : OpsAuditEventCode::ROLE_REVOKE_DENIED),
                        OpsAuditOutcome::DENIED, $sourceChannel, OpsAuditSourceComponent::RBAC_MUTATION,
                        actorUserId: $actor instanceof OpsUser ? $actor->id : null, targetUserId: $target,
                        role: $denial->reason === OpsAuditReason::UNKNOWN_ROLE ? null : OpsAuditRole::tryFrom($role),
                        reason: $denial->reason,
                    ));
                }
            } catch (\Throwable) {
                // The original DENY is final, even when its append is unavailable.
            }
            throw $sourceChannel === OpsAuditSourceChannel::HTTP ? $denial : OpsRbacTransaction::refused();
        }
    }

    private function performMutation(string $targetId, string $role, bool $assign, OpsAuditId $operationId, OpsAuditSourceChannel $sourceChannel): bool
    {
        if (!in_array($role, self::ROLES, true)) throw new OpsRbacMutationDenied(OpsAuditReason::UNKNOWN_ROLE);
        try {
            OpsUser::assertId($targetId);
        } catch (\InvalidArgumentException) {
            throw new OpsRbacMutationDenied(OpsAuditReason::TARGET_NOT_FOUND);
        }

        return $this->transaction->run(function (array $state) use ($targetId, $role, $assign, $operationId, $sourceChannel): bool {
            $token = $this->tokens->getToken();
            $actor = $token?->getUser();
            if ($state['consumed_at'] === null || !$actor instanceof OpsUser) throw new OpsRbacMutationDenied(OpsAuditReason::ACTOR_NOT_AUTHORIZED);

            $users = $this->db->fetchAllAssociative(
                'SELECT id, status, security_version FROM ops_users WHERE id IN (?, ?) ORDER BY id FOR UPDATE',
                [$actor->id, $targetId],
            );
            $users = array_column($users, null, 'id');
            $freshActor = $users[$actor->id] ?? null;
            $target = $users[$targetId] ?? null;
            if ($target === null) throw new OpsRbacMutationDenied(OpsAuditReason::TARGET_NOT_FOUND);
            if ($assign && $target['status'] !== OpsUserStatus::ACTIVE->value) throw new OpsRbacMutationDenied(OpsAuditReason::TARGET_INACTIVE);

            $this->requireCatalogRole($role);
            $row = $this->db->fetchAssociative(
                'SELECT role_code, revoked_at FROM ops_user_roles WHERE user_id = ? AND role_code = ? FOR UPDATE',
                [$targetId, $role],
            );
            if ($row !== false && $row['role_code'] !== $role) throw OpsRbacTransaction::refused();
            $active = $row !== false && $row['revoked_at'] === null;
            if ($assign && !$active && $actor->id === $targetId) throw new OpsRbacMutationDenied(OpsAuditReason::SELF_ASSIGNMENT);
            if (!$assign && $active && $role === self::ADMIN) {
                $this->transaction->requireAnotherEffectiveAdmin($targetId);
            }

            // Protection takes precedence for a competing final-admin revoke;
            // every successful operation still requires fresh actor authorization.
            if ($freshActor === null || $freshActor['status'] !== OpsUserStatus::ACTIVE->value
                || (int) $freshActor['security_version'] !== $actor->securityVersion) {
                throw new OpsRbacMutationDenied(OpsAuditReason::ACTOR_NOT_AUTHORIZED);
            }
            // Use the existing voter after the locking reads, including its fresh
            // identity, current token, restricted-state and session-lifetime checks.
            if (!$this->decisions->decide($token, [OpsPermission::ROLE_ASSIGN->attribute()])) {
                throw new OpsRbacMutationDenied(OpsAuditReason::ACTOR_NOT_AUTHORIZED);
            }
            if ($assign === $active) return false;

            $at = $this->utcNow();
            if ($assign && $row === false) {
                $this->insertRole($targetId, $role, $at, $actor->id);
            } elseif ($assign) {
                $this->requireOne($this->db->executeStatement(
                    'UPDATE ops_user_roles SET assigned_at = ?, assigned_by = ?, revoked_at = NULL, revoked_by = NULL
                     WHERE user_id = ? AND role_code = ? AND revoked_at IS NOT NULL',
                    [$at, $actor->id, $targetId, $role],
                ));
            } else {
                $this->requireOne($this->db->executeStatement(
                    'UPDATE ops_user_roles SET revoked_at = ?, revoked_by = ?
                     WHERE user_id = ? AND role_code = ? AND revoked_at IS NULL',
                    [$at, $actor->id, $targetId, $role],
                ));
            }
            $this->advanceVersion($target, $at);
            $this->audit->write(new OpsSecurityAuditEvent(
                $operationId, $assign ? OpsAuditEventCode::ROLE_ASSIGNED : OpsAuditEventCode::ROLE_REVOKED,
                OpsAuditOutcome::SUCCESS, $sourceChannel, OpsAuditSourceComponent::RBAC_MUTATION,
                actorUserId: $actor->id, targetUserId: $targetId, role: OpsAuditRole::from($role),
                securityVersionBefore: (int) $target['security_version'],
                securityVersionAfter: (int) $target['security_version'] + 1,
            ));
            return true;
        });
    }

    private function requireCatalogRole(string $role): void
    {
        if ($this->db->fetchOne('SELECT code FROM ops_roles WHERE code = ?', [$role]) !== $role) {
            throw OpsRbacTransaction::refused();
        }
    }

    private function insertRole(string $id, string $role, string $at, ?string $actorId): void
    {
        $this->requireOne($this->db->executeStatement(
            'INSERT INTO ops_user_roles (user_id, role_code, assigned_at, assigned_by) VALUES (?, ?, ?, ?)',
            [$id, $role, $at, $actorId],
        ));
    }

    private function advanceVersion(array $target, string $at): void
    {
        $this->requireOne($this->db->executeStatement(
            'UPDATE ops_users SET security_version = security_version + 1, updated_at = ? WHERE id = ? AND security_version = ?',
            [$at, (string) $target['id'], $target['security_version']],
        ));
    }

    private function requireOne(int|string $affected): void
    {
        if ($affected !== 1 && $affected !== '1') throw OpsRbacTransaction::refused();
    }

    private function utcNow(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
