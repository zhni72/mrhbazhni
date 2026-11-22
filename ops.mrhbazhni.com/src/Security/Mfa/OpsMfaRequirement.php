<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final class OpsMfaRequirement
{
    public function __construct(
        private readonly RequestStack $requests,
        private readonly TokenStorageInterface $tokens,
        private readonly OpsMfaFlowGuard $guard,
        private readonly OpsMfaSessionState $state,
    ) {}

    public function isSatisfied(): bool
    {
        $request = $this->requests->getMainRequest();
        if ($request === null || $this->tokens->getToken() instanceof TwoFactorTokenInterface) return false;
        try {
            $user = $this->guard->current($request);
            return $this->state->isComplete($request->getSession(), $user);
        } catch (\Throwable) {
            return false;
        }
    }
}
