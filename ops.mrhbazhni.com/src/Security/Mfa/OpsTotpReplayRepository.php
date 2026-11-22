<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use App\Security\Identity\OpsUser;
use Doctrine\DBAL\{Connection, ParameterType};
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

final class OpsTotpReplayRepository
{
    public function __construct(private readonly Connection $connection) {}

    public function claim(string $userId, OpsTotpReplayFingerprint $fingerprint, \DateTimeImmutable $now, \DateTimeImmutable $expiresAt): OpsTotpReplayClaim
    {
        OpsUser::assertId($userId);
        if ($expiresAt <= $now) throw new \InvalidArgumentException('Invalid replay expiry.');
        try {
            // A successful claim must be committed before authentication can continue.
            if ($this->connection->isTransactionActive() || !$this->connection->isAutoCommit()) {
                return OpsTotpReplayClaim::INFRASTRUCTURE_FAILURE;
            }
            // Reclaim only this user's matching digest at or beyond its UTC expiry.
            $this->connection->executeStatement(
                'DELETE FROM ops_mfa_totp_replays WHERE ops_user_id = ? AND code_fingerprint = ? AND expires_at <= ?',
                [$userId, $fingerprint->bytes(), $this->utc($now)],
                [ParameterType::STRING, ParameterType::BINARY, ParameterType::STRING],
            );
            try {
                $written = $this->connection->executeStatement(
                    'INSERT INTO ops_mfa_totp_replays (ops_user_id, code_fingerprint, key_version, used_at, expires_at) VALUES (?, ?, ?, ?, ?)',
                    [$userId, $fingerprint->bytes(), $fingerprint->keyVersion, $this->utc($now), $this->utc($expiresAt)],
                    [ParameterType::STRING, ParameterType::BINARY, ParameterType::INTEGER, ParameterType::STRING, ParameterType::STRING],
                );
            } catch (UniqueConstraintViolationException) {
                return OpsTotpReplayClaim::REUSED;
            }
            return $written === 1 ? OpsTotpReplayClaim::SUCCESS : OpsTotpReplayClaim::INFRASTRUCTURE_FAILURE;
        } catch (\Throwable) {
            // Do not chain a driver exception that might contain bound security material.
            return OpsTotpReplayClaim::INFRASTRUCTURE_FAILURE;
        }
    }

    private function utc(\DateTimeImmutable $date): string { return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'); }
}
