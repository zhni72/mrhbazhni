<?php

declare(strict_types=1);

namespace App\Security\Rbac;

use App\Security\Identity\{OpsUser, OpsUserStatus};
use App\Security\Audit\OpsAuditReason;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class OpsRbacTransaction
{
    public const KEY = 'initial_ops_rbac';
    private bool $locked = false;

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.default_connection')] private readonly Connection $db,
    ) {}

    /**
     * All RBAC writers, including future identity status changes, must enter here
     * before taking user or assignment locks.
     */
    public function run(\Closure $operation): mixed
    {
        try {
            if ($this->locked || $this->db->isTransactionActive() || !$this->db->isAutoCommit()) {
                throw self::refused();
            }
            $this->db->beginTransaction();
        } catch (\Throwable) {
            throw self::refused();
        }

        try {
            try {
                $rows = $this->db->fetchAllAssociative(
                    'SELECT bootstrap_key, created_at, consumed_at, consumed_user_id FROM ops_rbac_bootstrap FOR UPDATE',
                );
                if (count($rows) !== 1 || $rows[0]['bootstrap_key'] !== self::KEY) throw self::refused();
                $state = $rows[0];
                if (!self::isUtcTimestamp($state['created_at'])
                    || ($state['consumed_at'] === null) !== ($state['consumed_user_id'] === null)) {
                    throw self::refused();
                }
                if ($state['consumed_at'] !== null) {
                    OpsUser::assertId((string) $state['consumed_user_id']);
                    if (!self::isUtcTimestamp($state['consumed_at']) || $state['consumed_at'] < $state['created_at']) {
                        throw self::refused();
                    }
                }
                $this->locked = true;
                $result = $operation($state);
            } catch (\Throwable $failure) {
                try {
                    if (!$this->db->isTransactionActive()) throw self::refused();
                    $this->db->rollBack();
                    if ($this->db->isTransactionActive()) throw self::refused();
                } catch (\Throwable) {
                    $this->db->close();
                    throw self::refused();
                }
                if ($failure instanceof OpsRbacMutationDenied) throw $failure;
                throw self::refused();
            }

            try {
                $this->db->commit();
            } catch (\Throwable) {
                // An unknown commit outcome is never retried or resolved as success.
                $this->db->close();
                throw self::refused();
            }
            return $result;
        } finally {
            $this->locked = false;
        }
    }

    /** Call under run() before revoking or deactivating an effective admin. */
    public function requireAnotherEffectiveAdmin(string $excludedUserId): void
    {
        if (!$this->locked || !$this->db->isTransactionActive()) throw self::refused();
        OpsUser::assertId($excludedUserId);
        $other = $this->db->fetchOne(
            'SELECT u.id FROM ops_user_roles ur JOIN ops_users u ON u.id = ur.user_id
             WHERE ur.role_code = ? AND ur.revoked_at IS NULL AND u.status = ? AND u.id <> ?
               AND CAST(ur.role_code AS BINARY) = CAST(? AS BINARY)
               AND CAST(u.status AS BINARY) = CAST(? AS BINARY)
             ORDER BY u.id LIMIT 1 FOR UPDATE',
            ['SECURITY_ADMIN', OpsUserStatus::ACTIVE->value, $excludedUserId, 'SECURITY_ADMIN', OpsUserStatus::ACTIVE->value],
        );
        if ($other === false) throw new OpsRbacMutationDenied(OpsAuditReason::LAST_SECURITY_ADMIN);
    }

    public static function isUtcTimestamp(mixed $value): bool
    {
        if (!is_string($value) || str_starts_with($value, '0000-')) return false;
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $value, new \DateTimeZone('UTC'));
        return $date !== false && $date->format('Y-m-d H:i:s.u') === $value;
    }

    public static function refused(): \RuntimeException
    {
        return new \RuntimeException('RBAC operation refused.');
    }
}
