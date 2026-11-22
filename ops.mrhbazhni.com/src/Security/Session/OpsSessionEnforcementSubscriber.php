<?php

declare(strict_types=1);

namespace App\Security\Session;

use App\Security\Identity\OpsUser;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\{RedirectResponse, Request};
use Symfony\Component\HttpKernel\Event\{ExceptionEvent, RequestEvent};
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Event\LogoutEvent;

final class OpsSessionEnforcementSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly TokenStorageInterface $tokenStorage,
        private readonly OpsSessionLifetimeGuard $guard,
        #[Autowire(service: 'monolog.logger.ops_security')] private readonly LoggerInterface $logger,
    ) {}

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        $human = $request->attributes->get('_ops_human_activity') === true
            && !in_array($request->getMethod(), ['HEAD', 'OPTIONS'], true);
        if ($this->expireIfNecessary($request, $human)) {
            $event->setResponse(new RedirectResponse('/login'));
        }
    }

    public function onAccessDenied(ExceptionEvent $event): void
    {
        // A denied route can throw inside the firewall before onRequest runs.
        if ($event->isMainRequest() && $event->getThrowable() instanceof AccessDeniedException
            && $this->expireIfNecessary($event->getRequest(), false)) {
            $event->setResponse(new RedirectResponse('/login'));
        }
    }

    private function expireIfNecessary(Request $request, bool $human): bool
    {
        if (!$this->tokenStorage->getToken()?->getUser() instanceof OpsUser) {
            return false;
        }
        if (!$request->hasSession() || !$this->guard->check($request->getSession(), $human)) {
            $this->tokenStorage->setToken(null);
            $this->logger->info('ops.primary_session_expired');

            return true;
        }

        return false;
    }

    public function onLogout(LogoutEvent $event): void
    {
        $this->logger->info('ops.primary_session_logged_out');
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onRequest', 4],
            KernelEvents::EXCEPTION => ['onAccessDenied', 2],
        ];
    }
}
