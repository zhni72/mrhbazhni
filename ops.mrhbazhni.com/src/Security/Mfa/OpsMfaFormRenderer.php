<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\TwoFactorFormRendererInterface;
use Symfony\Component\HttpFoundation\{RedirectResponse, Request, Response};
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final class OpsMfaFormRenderer implements TwoFactorFormRendererInterface
{
    public function __construct(
        private readonly OpsMfaFlowGuard $guard,
        private readonly TokenStorageInterface $tokens,
        private readonly OpsMfaPage $page,
    ) {}

    public function renderForm(Request $request, array $templateVars): Response
    {
        try {
            $this->guard->current($request);
            if (!$this->tokens->getToken() instanceof TwoFactorTokenInterface) return new RedirectResponse('/login');
        } catch (\Throwable) {
            return new RedirectResponse('/login');
        }
        return $this->page->render('security/mfa_challenge.html.twig', ['failed' => !empty($templateVars['authenticationError'])]);
    }
}
