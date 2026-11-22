<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use App\Security\Identity\OpsUser;
use Doctrine\DBAL\{Connection, ParameterType};

final class OpsTotpRepository
{
    private const COLUMNS = 'id, ops_user_id, status, secret_ciphertext, secret_nonce, secret_key_version, created_at, updated_at, confirmed_at';

    public function __construct(private readonly Connection $connection) {}

    public function findByUserId(string $userId, bool $forUpdate = false): ?OpsTotpEnrollment
    {
        OpsUser::assertId($userId);
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM ops_mfa_totp WHERE ops_user_id = ?'
            .($forUpdate ? ' FOR UPDATE' : ''), [$userId]);
        if ($row === false) return null;
        return new OpsTotpEnrollment((string) $row['id'], (string) $row['ops_user_id'], OpsTotpStatus::from($row['status']),
            new OpsEncryptedMfaSecret($row['secret_ciphertext'], $row['secret_nonce'], (int) $row['secret_key_version']),
            $this->date($row['created_at']), $this->date($row['updated_at']),
            $row['confirmed_at'] === null ? null : $this->date($row['confirmed_at']));
    }

    public function savePending(string $userId, OpsEncryptedMfaSecret $secret, \DateTimeImmutable $at): string
    {
        OpsUser::assertId($userId);
        // No implicit replacement of an existing ACTIVE, PENDING or REVOKED factor.
        $this->connection->executeStatement(
            "INSERT INTO ops_mfa_totp (ops_user_id, status, secret_ciphertext, secret_nonce, secret_key_version, created_at, updated_at)
             VALUES (?, 'PENDING', ?, ?, ?, ?, ?)",
            [$userId, $secret->ciphertext, $secret->nonce, $secret->keyVersion, $this->utc($at), $this->utc($at)],
            [ParameterType::STRING, ParameterType::BINARY, ParameterType::BINARY, ParameterType::INTEGER, ParameterType::STRING, ParameterType::STRING],
        );
        return $this->connection->lastInsertId();
    }

    public function activateVerified(string $userId, OpsEncryptedMfaSecret $verified, \DateTimeImmutable $at): bool
    {
        OpsUser::assertId($userId);
        // The caller verifies the code; CAS prevents activating a replaced secret.
        return $this->connection->executeStatement(
            "UPDATE ops_mfa_totp SET status = 'ACTIVE', confirmed_at = ?, updated_at = ?
             WHERE ops_user_id = ? AND status = 'PENDING' AND secret_ciphertext = ? AND secret_nonce = ? AND secret_key_version = ?",
            [$this->utc($at), $this->utc($at), $userId, $verified->ciphertext, $verified->nonce, $verified->keyVersion],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::BINARY, ParameterType::BINARY, ParameterType::INTEGER],
        ) === 1;
    }

    public function revoke(string $userId, \DateTimeImmutable $at): bool
    {
        OpsUser::assertId($userId);
        return $this->connection->executeStatement(
            "UPDATE ops_mfa_totp SET status = 'REVOKED', updated_at = ? WHERE ops_user_id = ? AND status IN ('PENDING', 'ACTIVE')",
            [$this->utc($at), $userId],
        ) === 1;
    }

    public function promoteReplacement(OpsTotpEnrollment $old, OpsEncryptedMfaSecret $secret, \DateTimeImmutable $at): bool
    {
        if (!$this->connection->isTransactionActive() || $old->status !== OpsTotpStatus::REVOKED) return false;
        $utc = $this->utc($at);
        return $this->connection->executeStatement(
            "UPDATE ops_mfa_totp SET status = 'ACTIVE', secret_ciphertext = ?, secret_nonce = ?, secret_key_version = ?,
             created_at = ?, updated_at = ?, confirmed_at = ?
             WHERE id = ? AND ops_user_id = ? AND status = 'REVOKED' AND confirmed_at = ?",
            [$secret->ciphertext, $secret->nonce, $secret->keyVersion, $utc, $utc, $utc,
                $old->id, $old->userId, $this->utc($old->confirmedAt)],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::INTEGER,
                ParameterType::STRING, ParameterType::STRING, ParameterType::STRING,
                ParameterType::STRING, ParameterType::STRING, ParameterType::STRING],
        ) === 1;
    }

    private function utc(\DateTimeImmutable $at): string { return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'); }
    private function date(string $value): \DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $value, new \DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d H:i:s.u') !== $value) throw new \UnexpectedValueException('Invalid MFA timestamp.');
        return $date;
    }
}
