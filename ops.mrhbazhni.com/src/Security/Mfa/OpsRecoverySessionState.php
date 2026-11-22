<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use App\Security\Identity\{OpsUser, OpsUserStatus};
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final class OpsRecoverySessionState
{
    public const KEY = '_ops_recovery';
    public const MAX_AGE_SECONDS = 600;

    public function complete(SessionInterface $session, OpsUser $user, \DateTimeImmutable $at): void
    {
        $session->set(self::KEY, [
            'user_id' => $user->id,
            'security_version' => $user->securityVersion,
            'recovery_authenticated_at' => $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
            'method' => 'recovery',
        ]);
    }

    public function matches(SessionInterface $session, OpsUser $user, \DateTimeImmutable $now): bool
    {
        $state = $session->get(self::KEY);
        if ($user->status !== OpsUserStatus::ACTIVE || !is_array($state) || ($state['user_id'] ?? null) !== $user->id
            || ($state['security_version'] ?? null) !== $user->securityVersion || ($state['method'] ?? null) !== 'recovery') {
            return false;
        }
        $raw = $state['recovery_authenticated_at'] ?? null;
        if (!is_string($raw) || !preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\.[0-9]{6}\z/D', $raw)) {
            return false;
        }
        $utc = new \DateTimeZone('UTC');
        $at = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $raw, $utc);
        $now = $now->setTimezone($utc);
        return $at !== false && $at->format('Y-m-d H:i:s.u') === $raw
            && $at <= $now && $at >= $now->modify('-'.self::MAX_AGE_SECONDS.' seconds');
    }
}
