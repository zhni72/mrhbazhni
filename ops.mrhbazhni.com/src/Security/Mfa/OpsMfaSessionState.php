<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use App\Security\Identity\{OpsUser, OpsUserStatus};
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final class OpsMfaSessionState
{
    private const KEY = '_ops_mfa';
    private const PRIMARY_KEY = '_ops_primary_mfa';

    public function clear(SessionInterface $session): void
    {
        $session->remove(self::KEY);
        $session->remove(self::PRIMARY_KEY);
    }

    public function beginPrimary(SessionInterface $session, OpsUser $user): void
    {
        $this->clear($session);
        $session->set(self::PRIMARY_KEY, $this->primaryIdentity($user));
    }

    public function matchesPrimary(SessionInterface $session, OpsUser $user): bool
    {
        return $session->get(self::PRIMARY_KEY) === $this->primaryIdentity($user);
    }

    private function primaryIdentity(OpsUser $user): array
    {
        return ['user_id' => $user->id, 'security_version' => $user->securityVersion,
            'credentials_changed_at' => $user->credentialsChangedAt?->format('Y-m-d H:i:s.u')];
    }

    public function complete(SessionInterface $session, OpsUser $user, \DateTimeImmutable $at): void
    {
        if ($user->status !== OpsUserStatus::ACTIVE) throw new \LogicException('Inactive MFA identity.');
        $session->set(self::KEY, [
            'user_id' => $user->id, 'security_version' => $user->securityVersion,
            'mfa_completed_at' => $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
            'method' => 'totp',
        ]);
    }

    public function isComplete(SessionInterface $session, OpsUser $user): bool
    {
        $state = $session->get(self::KEY);
        return $user->status === OpsUserStatus::ACTIVE && is_array($state)
            && ($state['user_id'] ?? null) === $user->id
            && ($state['security_version'] ?? null) === $user->securityVersion
            && ($state['method'] ?? null) === 'totp'
            && is_string($state['mfa_completed_at'] ?? null)
            && preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}\z/D', $state['mfa_completed_at']) === 1;
    }
}
