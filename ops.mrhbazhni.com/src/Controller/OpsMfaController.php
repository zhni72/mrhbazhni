<?php

declare(strict_types=1);

namespace App\Controller;

use App\Security\Identity\OpsUser;
use App\Security\Mfa\{OpsMfaEnrollmentService, OpsMfaFlowGuard, OpsMfaPage, OpsMfaRequirement, OpsMfaSecretCipher, OpsMfaSessionState, OpsTotpRepository, OpsTotpStatus, OpsTotpVerificationIdentity};
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\SvgWriter;
use Scheb\TwoFactorBundle\Controller\FormController;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;
use Symfony\Component\HttpFoundation\{RedirectResponse, Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\{CsrfToken, CsrfTokenManagerInterface};

final class OpsMfaController extends AbstractController
{
    public function __construct(
        private readonly OpsMfaFlowGuard $guard,
        private readonly OpsMfaSessionState $state,
        private readonly OpsMfaRequirement $requirement,
        private readonly TokenStorageInterface $tokens,
        private readonly OpsTotpRepository $totp,
        private readonly OpsMfaEnrollmentService $enrollment,
        private readonly OpsMfaSecretCipher $cipher,
        private readonly TotpAuthenticatorInterface $authenticator,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly OpsMfaPage $page,
        #[Autowire(service: 'scheb_two_factor.form_controller')] private readonly FormController $form,
    ) {}

    #[Route('/mfa/enroll', name: 'ops_mfa_enroll', methods: ['GET', 'POST'])]
    public function enroll(Request $request): Response
    {
        $user = $this->enrollmentUser($request);
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request);
            try { $this->enrollment->start($user); }
            catch (\Throwable) { return $this->page->render('security/mfa_unavailable.html.twig', [], 503); }
            return new RedirectResponse('/mfa/enroll');
        }
        $row = $this->totp->findByUserId($user->id);
        $secret = $qr = null;
        if ($row?->status === OpsTotpStatus::PENDING) {
            try {
                $identity = new OpsTotpVerificationIdentity($user, $row, $this->cipher);
                $secret = $identity->getTotpAuthenticationConfiguration()->getSecret();
                $content = $this->authenticator->getQRContent($identity);
                $qr = (new SvgWriter())->write(new QrCode(data: $content, size: 256, margin: 12))->getDataUri();
            } catch (\Throwable) { return $this->page->render('security/mfa_unavailable.html.twig', [], 503); }
        }
        return $this->page->render('security/mfa_enroll.html.twig', ['secret' => $secret, 'qr' => $qr, 'failed' => false]);
    }

    #[Route('/mfa/enroll/confirm', name: 'ops_mfa_enroll_confirm', methods: ['POST'])]
    public function confirm(Request $request): Response
    {
        $user = $this->enrollmentUser($request);
        $this->checkCsrf($request);
        $fields = $request->request->all();
        try {
            if (!is_string($fields['_auth_code'] ?? null) || !$this->enrollment->confirm($user, $fields['_auth_code'])) {
                return $this->page->render('security/mfa_unavailable.html.twig', [], 400);
            }
        } catch (\Throwable) { return $this->page->render('security/mfa_unavailable.html.twig', [], 400); }
        $this->guard->revoke($request);
        return new RedirectResponse('/login');
    }

    #[Route('/mfa/challenge', name: 'ops_mfa_challenge', methods: ['GET'])]
    public function challenge(Request $request): Response
    {
        return $this->form->form($request);
    }

    #[Route('/mfa/check', name: 'ops_mfa_check', methods: ['POST'])]
    public function check(): never
    {
        throw new AccessDeniedException('The Scheb firewall must handle this route.');
    }

    #[Route('/auth/mfa-complete', name: 'ops_mfa_complete', methods: ['GET'], defaults: ['_ops_human_activity' => true])]
    public function complete(): Response
    {
        if (!$this->requirement->isSatisfied()) throw new AccessDeniedException('Authentication unavailable.');
        return $this->page->render('security/mfa_complete.html.twig');
    }

    private function enrollmentUser(Request $request): OpsUser
    {
        $user = $this->guard->current($request);
        if ($this->tokens->getToken() instanceof TwoFactorTokenInterface
            || $this->state->isComplete($request->getSession(), $user)) throw new AccessDeniedException('Enrollment unavailable.');
        $row = $this->totp->findByUserId($user->id);
        if ($row !== null && $row->status !== OpsTotpStatus::PENDING) throw new AccessDeniedException('Enrollment unavailable.');
        return $user;
    }

    private function checkCsrf(Request $request): void
    {
        $fields = $request->request->all();
        if (!is_string($fields['_csrf_token'] ?? null)
            || !$this->csrf->isTokenValid(new CsrfToken('ops_enroll', $fields['_csrf_token']))) {
            throw new AccessDeniedException('Invalid request.');
        }
    }
}
