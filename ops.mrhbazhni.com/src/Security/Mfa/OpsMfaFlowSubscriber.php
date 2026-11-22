<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use App\Security\Authentication\OpsLoginAuthenticator;
use App\Security\Identity\{OpsUser, OpsUserRepository};
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\{TwoFactorAuthenticationEvent, TwoFactorAuthenticationEvents};
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

final class OpsMfaFlowSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly OpsMfaFlowGuard $guard,
        private readonly OpsMfaSessionState $state,
        private readonly OpsUserRepository $users,
        private readonly OpsTotpRepository $totp,
        private readonly TokenStorageInterface $tokens,
        private readonly ClockInterface $clock,
        private readonly OpsRecoveryProof $recoveryProof,
        private readonly OpsRecoverySessionState $recoveryState,
        private readonly OpsTotpReplacementRepository $replacements,
        private readonly OpsRecoveryBatchRepository $owners,
        #[Autowire(service: 'doctrine.dbal.default_connection')] private readonly Connection $db,
    ) {}

    public function onPrimaryLogin(LoginSuccessEvent $event): void
    {
        if (!$event->getAuthenticator() instanceof OpsLoginAuthenticator) return;
        $user = $event->getAuthenticatedToken()->getUser();
        if (!$user instanceof OpsUser) throw new AccessDeniedException('Authentication unavailable.');
        $this->state->beginPrimary($event->getRequest()->getSession(), $user);
        $event->setResponse(new RedirectResponse($event->getAuthenticatedToken() instanceof TwoFactorTokenInterface
            ? '/mfa/challenge' : '/mfa/enroll'));
    }

    public function onAttempt(TwoFactorAuthenticationEvent $event): void
    {
        $this->guard->current($event->getRequest());
    }

    public function clearUnauthenticated(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) return;
        $request = $event->getRequest();
        // Run after ContextListener persists/removes the security token. A routing
        // error can occur before firewall initialization and is not revocation.
        if ($request->hasSession() && !$request->getSession()->has('_security_main')
            && !$this->tokens->getToken()?->getUser() instanceof OpsUser) {
            $this->state->clear($request->getSession());
        }
    }

    public function onComplete(TwoFactorAuthenticationEvent $event): void
    {
        $request = $event->getRequest();
        try {
            $user = $this->guard->current($request);
            $this->db->transactional(function () use ($request, $event, $user): void {
                // COMPLETE and quarantine serialize on the same owner row.
                $owner = $this->owners->lockOwner($user->id);
                if ($owner['status'] !== 'ACTIVE' || (int) $owner['security_version'] !== $user->securityVersion
                    || $owner['credentials_changed_at'] !== $user->credentialsChangedAt?->format('Y-m-d H:i:s.u')
                    || $event->getToken() !== $this->tokens->getToken() || $event->getToken() instanceof TwoFactorTokenInterface) {
                    throw new \RuntimeException('MFA completion unavailable.');
                }
                $user = $this->guard->current($request);
                $active = $this->totp->findByUserId($user->id)?->status === OpsTotpStatus::ACTIVE;
                $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
                if ($this->recoveryProof->take($request, $user)) {
                    if (!$active && !$this->replacements->hasQuarantinedFactor($user->id)) {
                        throw new \RuntimeException('MFA completion unavailable.');
                    }
                    if (!$request->getSession()->migrate(true)) throw new \RuntimeException('Session migration failed.');
                    $this->state->beginPrimary($request->getSession(), $user);
                    $this->recoveryState->complete($request->getSession(), $user, $now);
                    return;
                }
                if (!$active || !$this->users->recordLastLogin($user->id, $user->securityVersion, $now)) {
                    throw new \RuntimeException('MFA completion unavailable.');
                }
                if (!$request->getSession()->migrate(true)) throw new \RuntimeException('Session migration failed.');
                $this->state->complete($request->getSession(), $user, $now);
            });
        } catch (\Throwable) {
            $this->guard->revoke($request);
            throw new AccessDeniedException('Authentication unavailable.');
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::RESPONSE => ['clearUnauthenticated', -16],
            TwoFactorAuthenticationEvents::ATTEMPT => ['onAttempt', 2048],
            TwoFactorAuthenticationEvents::COMPLETE => ['onComplete', 1024],
        ];
    }
}
