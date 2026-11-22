<?php

declare(strict_types=1);

namespace App\Security\Rbac;

use App\Security\Identity\{OpsUser, OpsUserStatus};
use App\Security\Mfa\{OpsMfaRequirement, OpsRecoverySessionState, OpsTotpReplacementSessionState};
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\{Storage\TokenStorageInterface, TokenInterface};
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

final class OpsAuthorizationVoter extends Voter
{
    public function __construct(
        private readonly RequestStack $requests,
        private readonly TokenStorageInterface $tokens,
        private readonly OpsMfaRequirement $mfa,
        private readonly OpsRbacRepository $roles,
    ) {}

    public function supportsAttribute(string $attribute): bool
    {
        return str_starts_with($attribute, OpsPermission::ATTRIBUTE_PREFIX);
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $this->supportsAttribute($attribute);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token): bool
    {
        try {
            $permission = OpsPermission::tryFrom(substr($attribute, strlen(OpsPermission::ATTRIBUTE_PREFIX)));
            $user = $token->getUser();
            $request = $this->requests->getMainRequest();
            if ($permission === null || $subject !== null || !$token instanceof PostAuthenticationToken
                || $token !== $this->tokens->getToken() || !$user instanceof OpsUser
                || $user->status !== OpsUserStatus::ACTIVE || $request === null || !$request->hasSession()) {
                return false;
            }

            $session = $request->getSession();
            return !$session->has(OpsRecoverySessionState::KEY)
                && !$session->has(OpsTotpReplacementSessionState::KEY)
                && $this->roles->grants($user, $permission)
                && $this->mfa->isSatisfied();
        } catch (\Throwable) {
            return false;
        }
    }
}
