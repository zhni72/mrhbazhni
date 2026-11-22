<?php

declare(strict_types=1);

namespace App\Security\Audit;

use App\Security\Authentication\OpsLoginAuthenticator;
use App\Security\Identity\OpsUser;
use App\Security\Mfa\{OpsMfaSessionState, OpsRecoverySessionState, OpsTotpReplacementSessionState};
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\{TwoFactorAuthenticationEvent, TwoFactorAuthenticationEvents};
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\Event\{LoginFailureEvent, LoginSuccessEvent, LogoutEvent};

final class OpsAuthenticationAuditSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly OpsAuthenticationAudit $audit, private readonly OpsMfaSessionState $mfa) {}

    public function onPrimary(LoginSuccessEvent $event): void
    {
        $user = $event->getAuthenticatedToken()->getUser();
        if ($event->getAuthenticator() instanceof OpsLoginAuthenticator && $user instanceof OpsUser
            && $event->getRequest()->getSession()->has('_ops_primary_mfa')) {
            $this->audit->diagnostic(OpsAuditEventCode::LOGIN_PRIMARY_SUCCEEDED, $user->id);
        }
    }

    public function onLoginFailure(LoginFailureEvent $event): void
    {
        if (!$event->getAuthenticator() instanceof OpsLoginAuthenticator) return;
        $this->audit->diagnostic(OpsAuditEventCode::LOGIN_FAILED, reason:
            $event->getException() instanceof TooManyLoginAttemptsAuthenticationException
                ? OpsAuditReason::RATE_LIMITED : OpsAuditReason::INVALID_CREDENTIALS);
    }

    public function onLogout(LogoutEvent $event): void
    {
        $user = $event->getToken()?->getUser();
        if ($user instanceof OpsUser && $event->getRequest()->isMethod('POST')
            && $event->getRequest()->attributes->get('_route') === 'ops_logout') {
            $this->audit->diagnostic(OpsAuditEventCode::LOGOUT, $user->id);
        }
    }

    public function onComplete(TwoFactorAuthenticationEvent $event): void
    {
        $user = $event->getToken()->getUser();
        $request = $event->getRequest();
        if (!$user instanceof OpsUser || !$request->hasSession()) return;
        $session = $request->getSession();
        if ($session->has(OpsRecoverySessionState::KEY) && !$session->has('_ops_mfa')) {
            $this->audit->diagnostic(OpsAuditEventCode::RECOVERY_AUTH_SUCCEEDED, $user->id);
        } elseif (!$session->has(OpsTotpReplacementSessionState::KEY) && $this->mfa->isComplete($session, $user)) {
            $this->audit->diagnostic(OpsAuditEventCode::MFA_SUCCEEDED, $user->id);
        }
    }

    public function onFailure(TwoFactorAuthenticationEvent $event): void
    {
        $request = $event->getRequest();
        if ($this->audit->replayDelivered($request)) return;
        $user = $event->getToken()->getUser();
        $id = $user instanceof OpsUser ? $user->id : null;
        $recovery = $request->request->has('_ops_factor');
        $this->audit->diagnostic(
            $recovery ? OpsAuditEventCode::RECOVERY_AUTH_FAILED : OpsAuditEventCode::MFA_FAILED, $id,
            $recovery ? ($this->audit->recoveryRateLimited($request) ? OpsAuditReason::RATE_LIMITED : OpsAuditReason::RECOVERY_INVALID)
                : OpsAuditReason::MFA_INVALID,
        );
    }

    public static function getSubscribedEvents(): array
    {
        return [TwoFactorAuthenticationEvents::COMPLETE => ['onComplete', -1024],
            TwoFactorAuthenticationEvents::FAILURE => ['onFailure', -1024]];
    }
}
