<?php

declare(strict_types=1);

namespace App\Security\Identity;

use Doctrine\DBAL\Connection;

class OpsUserRepository
{
    private const COLUMNS = 'id, email, email_canonical, password_hash, status, display_name, security_version, created_at, updated_at, last_login_at, credentials_changed_at';

    public function __construct(private readonly Connection $connection) {}

    public function findByCanonicalEmail(string $emailCanonical): ?OpsUser
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM ops_users WHERE email_canonical = ?', [$emailCanonical]);

        return $row === false ? null : $this->hydrate($row);
    }

    public function findById(string $id): ?OpsUser
    {
        OpsUser::assertId($id);
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM ops_users WHERE id = ?', [$id]);

        return $row === false ? null : $this->hydrate($row);
    }

    public function upgradePasswordHash(OpsUser $user, #[\SensitiveParameter] string $newHash, \DateTimeImmutable $at): bool
    {
        if ($user->isSessionSnapshot() || $newHash === '' || strlen($newHash) > 255) {
            return false;
        }

        // Compare-and-swap: a concurrent credential/version/status change wins.
        return $this->connection->executeStatement(
            "UPDATE ops_users SET password_hash = ?, updated_at = ? WHERE id = ? AND security_version = ? AND password_hash = ? AND status = 'ACTIVE'",
            [$newHash, $this->formatUtc($at), $user->id, $user->securityVersion, $user->getPassword()],
        ) === 1;
    }

    public function recordLastLogin(string $id, int $expectedSecurityVersion, \DateTimeImmutable $at): bool
    {
        OpsUser::assertId($id);

        return $this->connection->executeStatement(
            "UPDATE ops_users SET last_login_at = ?, updated_at = ? WHERE id = ? AND security_version = ? AND status = 'ACTIVE'",
            [$this->formatUtc($at), $this->formatUtc($at), $id, $expectedSecurityVersion],
        ) === 1;
    }

    private function hydrate(array $row): OpsUser
    {
        return new OpsUser(
            (string) $row['id'], $row['email'], $row['email_canonical'], $row['password_hash'],
            OpsUserStatus::from($row['status']), $row['display_name'], (int) $row['security_version'],
            $this->parseUtc($row['created_at']), $this->parseUtc($row['updated_at']),
            $row['last_login_at'] === null ? null : $this->parseUtc($row['last_login_at']),
            $row['credentials_changed_at'] === null ? null : $this->parseUtc($row['credentials_changed_at']),
        );
    }

    private function parseUtc(string $value): \DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $value, new \DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d H:i:s.u') !== $value) {
            throw new \UnexpectedValueException('Invalid identity timestamp.');
        }

        return $date;
    }

    private function formatUtc(\DateTimeImmutable $value): string
    {
        return $value->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
