<?php

declare(strict_types=1);

namespace App\Security\Identity;

use App\Security\Password\OpsPasswordService;
use App\Security\Audit\{OpsAuditId, OpsAuditEventCode, OpsAuditOutcome, OpsAuditSourceChannel, OpsAuditSourceComponent, OpsSecurityAuditEvent, OpsSecurityAuditWriter};
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class OpsIdentityBootstrapService
{
    private const KEY = 'initial_ops_identity';

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.default_connection')] private readonly Connection $db,
        private readonly OpsEmailCanonicalizer $emails,
        private readonly OpsPasswordService $passwords,
        private readonly ClockInterface $clock,
        private readonly OpsSecurityAuditWriter $audit,
    ) {}

    public function bootstrap(string $email, string $displayName, #[\SensitiveParameter] string $password): void
    {
        try {
            $operationId = OpsAuditId::generate();
            if ($this->db->isTransactionActive() || !$this->db->isAutoCommit()) throw self::unavailable();

            $this->db->transactional(function () use ($email, $displayName, $password, $operationId): void {
                $rows = $this->db->fetchAllAssociative(
                    'SELECT bootstrap_key, created_at, consumed_at, consumed_user_id FROM ops_identity_bootstrap FOR UPDATE',
                );
                if (count($rows) !== 1 || $rows[0]['bootstrap_key'] !== self::KEY
                    || $rows[0]['consumed_at'] !== null || $rows[0]['consumed_user_id'] !== null
                    || !self::isUtcTimestamp($rows[0]['created_at'])) throw self::unavailable();

                if (!in_array($this->db->fetchOne('SELECT COUNT(*) FROM ops_users'), [0, '0'], true)) throw self::unavailable();

                $canonical = $this->emails->canonicalize($email);
                if (!mb_check_encoding($displayName, 'UTF-8') || mb_strlen($displayName, 'UTF-8') > 160
                    || preg_match('/[\p{Cc}\p{Cf}]/u', $displayName) !== 0
                    || preg_match('/[^\p{Z}\s]/u', $displayName) !== 1) throw self::unavailable();

                $hash = $this->passwords->hash($password);
                try {
                    $at = $this->utcNow();
                    if ($this->db->executeStatement(
                        "INSERT INTO ops_users (email, email_canonical, password_hash, status, display_name, security_version,
                         created_at, updated_at, last_login_at, credentials_changed_at)
                         VALUES (?, ?, ?, 'ACTIVE', ?, 1, ?, ?, NULL, NULL)",
                        [$email, $canonical, $hash, $displayName, $at, $at],
                    ) !== 1) throw self::unavailable();
                } finally {
                    sodium_memzero($hash);
                }
                $id = (string) $this->db->lastInsertId();
                OpsUser::assertId($id);
                if ($this->db->executeStatement(
                    'UPDATE ops_identity_bootstrap SET consumed_at = ?, consumed_user_id = ?
                     WHERE bootstrap_key = ? AND consumed_at IS NULL AND consumed_user_id IS NULL',
                    [$this->utcNow(), $id, self::KEY],
                ) !== 1) throw self::unavailable();
                $this->audit->write(new OpsSecurityAuditEvent(
                    $operationId, OpsAuditEventCode::IDENTITY_BOOTSTRAP_SUCCEEDED, OpsAuditOutcome::SUCCESS,
                    OpsAuditSourceChannel::CLI, OpsAuditSourceComponent::IDENTITY_BOOTSTRAP,
                    targetUserId: $id, securityVersionAfter: 1,
                ));
            });
        } catch (\Throwable) {
            // Do not expose a driver error, credentials, or a post-hoc commit decision.
            throw self::unavailable();
        }
    }

    private function utcNow(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    private static function isUtcTimestamp(mixed $value): bool
    {
        if (!is_string($value)) return false;
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $value, new \DateTimeZone('UTC'));
        return $date !== false && $date->format('Y-m-d H:i:s.u') === $value && !str_starts_with($value, '0000-');
    }

    private static function unavailable(): \RuntimeException
    {
        return new \RuntimeException('Initial OPS identity bootstrap unavailable.');
    }
}
