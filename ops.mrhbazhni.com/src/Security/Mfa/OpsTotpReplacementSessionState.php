<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use App\Security\Identity\{OpsUser, OpsUserStatus};
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final class OpsTotpReplacementSessionState
{
    public const KEY = '_ops_totp_replacement';

    public function begin(SessionInterface $session, OpsUser $user, string $id, \DateTimeImmutable $now): void
    {
        $session->set(self::KEY, [
            'user_id' => $user->id, 'security_version' => $user->securityVersion, 'workflow_id' => $id,
            'started_at' => OpsTotpReplacementRepository::utc($now), 'method' => 'lost_device',
        ]);
    }

    public function current(SessionInterface $session, OpsUser $user, \DateTimeImmutable $now): ?array
    {
        $marker = $session->get(self::KEY);
        if ($user->status !== OpsUserStatus::ACTIVE || !is_array($marker) || ($marker['user_id'] ?? null) !== $user->id
            || ($marker['security_version'] ?? null) !== $user->securityVersion || ($marker['method'] ?? null) !== 'lost_device'
            || !is_string($marker['workflow_id'] ?? null) || !is_string($marker['started_at'] ?? null)) return null;
        try {
            OpsUser::assertId($marker['workflow_id']);
            $at = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $marker['started_at'], new \DateTimeZone('UTC'));
        } catch (\InvalidArgumentException|\ValueError) {
            return null;
        }
        return $at !== false && OpsTotpReplacementRepository::utc($at) === $marker['started_at']
            && $at <= $now && $now <= $at->modify('+600 seconds') ? $marker : null;
    }
}
