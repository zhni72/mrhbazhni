<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\HttpFoundation\{RedirectResponse, Request, Response};
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;

final class OpsRecoverySuccessHandler implements AuthenticationSuccessHandlerInterface
{
    public function __construct(#[AutowireDecorated] private readonly AuthenticationSuccessHandlerInterface $inner) {}

    public function onAuthenticationSuccess(Request $request, TokenInterface $token): ?Response
    {
        if ($request->hasSession() && $request->getSession()->has(OpsRecoverySessionState::KEY)) {
            return new RedirectResponse('/auth/recovery', 302, ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer']);
        }
        return $this->inner->onAuthenticationSuccess($request, $token);
    }
}
