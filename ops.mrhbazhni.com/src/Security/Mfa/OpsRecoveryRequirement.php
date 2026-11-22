<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use Psr\Clock\ClockInterface;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final class OpsRecoveryRequirement
{
    public function __construct(
        private readonly OpsMfaFlowGuard $guard,
        private readonly OpsRecoverySessionState $state,
        private readonly TokenStorageInterface $tokens,
        private readonly ClockInterface $clock,
    ) {}

    public function isSatisfied(Request $request): bool
    {
        try {
            if (!$request->hasSession() || $this->tokens->getToken() instanceof TwoFactorTokenInterface) return false;
            $session = $request->getSession();
            if (!$session->has(OpsRecoverySessionState::KEY)) return false;
            $user = $this->guard->current($request);
            if ($session->has('_ops_mfa') || !$this->state->matches($session, $user, $this->clock->now())) {
                $this->guard->revoke($request);
                return false;
            }
            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
