<?php

declare(strict_types=1);

namespace App\Controller;

use App\Security\Mfa\{OpsMfaFlowGuard, OpsMfaPage, OpsTotpReplacementService, OpsTotpVerificationIdentity};
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\SvgWriter;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;
use Symfony\Component\HttpFoundation\{RedirectResponse, Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\{CsrfToken, CsrfTokenManagerInterface};

final class OpsTotpReplacementController
{
    public function __construct(
        private readonly OpsTotpReplacementService $service,
        private readonly OpsMfaFlowGuard $guard,
        private readonly OpsMfaPage $page,
        private readonly TotpAuthenticatorInterface $authenticator,
        private readonly CsrfTokenManagerInterface $csrf,
    ) {}

    #[Route('/auth/recovery/totp-replacement/start', name: 'ops_replacement_start', methods: ['POST'])]
    public function start(Request $request): Response
    {
        $fields = $request->request->all();
        if (($fields['_device_lost'] ?? null) !== '1' || !$this->validCsrf($fields, 'ops_replacement_start')) {
            return $this->unavailable(403);
        }
        try { $this->service->start($request); }
        catch (\Throwable) { return $this->endSession($request); }
        return $this->redirect('/auth/recovery/totp-replacement');
    }

    #[Route('/auth/recovery/totp-replacement', name: 'ops_replacement_view', methods: ['GET'])]
    public function view(Request $request): Response
    {
        try {
            return $this->service->withPendingIdentity($request, function (OpsTotpVerificationIdentity $identity): Response {
                $secret = $identity->getTotpAuthenticationConfiguration()->getSecret();
                try {
                    $content = $this->authenticator->getQRContent($identity);
                    $qr = (new SvgWriter())->write(new QrCode(data: $content, size: 256, margin: 12))->getDataUri();
                    return $this->page->render('security/totp_replacement.html.twig', ['qr' => $qr, 'secret' => $secret]);
                } finally {
                    sodium_memzero($secret);
                    if (isset($content)) sodium_memzero($content);
                }
            });
        } catch (\Throwable) {
            return $this->unavailable(403);
        }
    }

    #[Route('/auth/recovery/totp-replacement/confirm', name: 'ops_replacement_confirm', methods: ['POST'])]
    public function confirm(Request $request): Response
    {
        $fields = $request->request->all();
        if (!$this->validCsrf($fields, 'ops_replacement_confirm') || !is_string($fields['_auth_code'] ?? null)) {
            return $this->unavailable(403);
        }
        try {
            if (!$this->service->confirm($request, $fields['_auth_code'])) return $this->unavailable(400);
        } catch (\Throwable) {
            // An unknown commit outcome does not grant or announce authentication.
            return $this->endSession($request);
        }
        return $this->endSession($request);
    }

    private function validCsrf(#[\SensitiveParameter] array $fields, string $id): bool
    {
        return is_string($fields['_csrf_token'] ?? null)
            && $this->csrf->isTokenValid(new CsrfToken($id, $fields['_csrf_token']));
    }

    private function endSession(Request $request): RedirectResponse
    {
        $this->guard->revoke($request);
        return $this->redirect('/login');
    }

    private function redirect(string $target): RedirectResponse
    {
        return new RedirectResponse($target, 303, ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    private function unavailable(int $status): Response
    {
        return $this->page->render('security/totp_replacement_unavailable.html.twig', [], $status);
    }
}
