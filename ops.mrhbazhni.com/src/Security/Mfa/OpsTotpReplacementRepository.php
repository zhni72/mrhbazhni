<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use Doctrine\DBAL\{Connection, ParameterType};
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class OpsTotpReplacementRepository
{
    public function __construct(#[Autowire(service: 'doctrine.dbal.default_connection')] private readonly Connection $connection) {}

    public function hasQuarantinedFactor(string $userId): bool
    {
        return $this->connection->fetchOne(
            "SELECT 1 FROM ops_mfa_totp t
             JOIN ops_mfa_totp_replacements w ON w.id = (
                SELECT id FROM ops_mfa_totp_replacements WHERE ops_user_id = t.ops_user_id ORDER BY id DESC LIMIT 1
             )
             WHERE t.ops_user_id = ? AND t.status = 'REVOKED' AND w.old_totp_id = t.id
               AND w.old_confirmed_at = t.confirmed_at AND w.status IN ('PENDING', 'EXPIRED')",
            [$userId],
        ) !== false;
    }

    public function latestForUpdate(string $userId): ?array
    {
        return $this->connection->fetchAssociative(
            'SELECT id, old_totp_id, old_confirmed_at, quarantined_at, status, secret_ciphertext, secret_nonce,
                    secret_key_version, security_version, started_at, expires_at
             FROM ops_mfa_totp_replacements WHERE ops_user_id = ? ORDER BY id DESC LIMIT 1 FOR UPDATE',
            [$userId],
        ) ?: null;
    }

    public function insert(string $userId, OpsTotpEnrollment $old, string $quarantinedAt, int $version,
        OpsEncryptedMfaSecret $pending, \DateTimeImmutable $now): string
    {
        $this->expectOne($this->connection->executeStatement(
            "INSERT INTO ops_mfa_totp_replacements
             (ops_user_id, old_totp_id, old_confirmed_at, quarantined_at, status, secret_ciphertext,
              secret_nonce, secret_key_version, security_version, started_at, expires_at)
             VALUES (?, ?, ?, ?, 'PENDING', ?, ?, ?, ?, ?, ?)",
            [$userId, $old->id, self::utc($old->confirmedAt), $quarantinedAt, $pending->ciphertext, $pending->nonce,
                $pending->keyVersion, $version, self::utc($now), self::utc($now->modify('+600 seconds'))],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING,
                ParameterType::BINARY, ParameterType::BINARY, ParameterType::INTEGER, ParameterType::INTEGER,
                ParameterType::STRING, ParameterType::STRING],
        ));
        return $this->connection->lastInsertId();
    }

    public function expire(string $userId, string $id, \DateTimeImmutable $now): void
    {
        $this->expectOne($this->connection->executeStatement(
            "UPDATE ops_mfa_totp_replacements
             SET status = 'EXPIRED', expired_at = ?, secret_ciphertext = NULL, secret_nonce = NULL, secret_key_version = NULL
             WHERE id = ? AND ops_user_id = ? AND status = 'PENDING' AND expires_at < ?",
            [self::utc($now), $id, $userId, self::utc($now)],
        ));
    }

    public function complete(string $userId, string $id, \DateTimeImmutable $now): void
    {
        $at = self::utc($now);
        $this->expectOne($this->connection->executeStatement(
            "UPDATE ops_mfa_totp_replacements SET status = 'COMPLETED', confirmed_at = ?, completed_at = ?, old_revoked_at = ?,
             secret_ciphertext = NULL, secret_nonce = NULL, secret_key_version = NULL
             WHERE id = ? AND ops_user_id = ? AND status = 'PENDING' AND expires_at >= ?",
            [$at, $at, $at, $id, $userId, $at],
        ));
    }

    public static function utc(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    private function expectOne(int|string $written): void
    {
        if ($written !== 1) throw new \RuntimeException('Replacement unavailable.');
    }
}
