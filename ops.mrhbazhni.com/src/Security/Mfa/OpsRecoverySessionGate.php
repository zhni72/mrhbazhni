<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use App\Security\Authentication\OpsLoginAuthenticator;
use App\Security\Identity\OpsUser;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\{RequestEvent, ResponseEvent};
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

final class OpsRecoverySessionGate implements EventSubscriberInterface
{
    public function __construct(
        private readonly OpsMfaPage $page,
        private readonly TokenStorageInterface $tokens,
    ) {}

    public function restrict(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) return;
        $request = $event->getRequest();
        if (!$request->hasPreviousSession()) return;
        $session = $request->getSession();
        $allowed = match (true) {
            $session->has(OpsTotpReplacementSessionState::KEY) => ['ops_replacement_view', 'ops_replacement_confirm', 'ops_logout', 'ops_login'],
            $session->has(OpsRecoverySessionState::KEY) => ['ops_recovery_checkpoint', 'ops_replacement_start', 'ops_logout', 'ops_login'],
            default => null,
        };
        if ($allowed === null || in_array($request->attributes->get('_route'), $allowed, true)) return;
        $event->setResponse($this->page->render('security/recovery_checkpoint.html.twig', ['active' => false], 403));
    }

    public function onPrimaryLogin(LoginSuccessEvent $event): void
    {
        if ($event->getAuthenticator() instanceof OpsLoginAuthenticator) {
            $event->getRequest()->getSession()->remove(OpsRecoverySessionState::KEY);
            $event->getRequest()->getSession()->remove(OpsTotpReplacementSessionState::KEY);
        }
    }

    public function clearUnauthenticated(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) return;
        $request = $event->getRequest();
        if ($request->hasSession() && !$request->getSession()->has('_security_main')
            && !$this->tokens->getToken()?->getUser() instanceof OpsUser) {
            $request->getSession()->remove(OpsRecoverySessionState::KEY);
            $request->getSession()->remove(OpsTotpReplacementSessionState::KEY);
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['restrict', 6],
            KernelEvents::RESPONSE => ['clearUnauthenticated', -16],
        ];
    }
}
