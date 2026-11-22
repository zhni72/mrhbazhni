<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use App\Security\Identity\{OpsUser, OpsUserRepository, OpsUserStatus};
use App\Security\Session\OpsSessionLifetimeGuard;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class OpsMfaFlowGuard
{
    public function __construct(
        private readonly OpsUserRepository $users,
        private readonly OpsSessionLifetimeGuard $lifetime,
        private readonly TokenStorageInterface $tokens,
        private readonly OpsMfaSessionState $state,
    ) {}

    public function fresh(OpsUser $snapshot): OpsUser
    {
        $user = $this->users->findById($snapshot->id);
        if ($user === null || $user->status !== OpsUserStatus::ACTIVE || !$snapshot->isEqualTo($user)) {
            throw new AccessDeniedException('Authentication unavailable.');
        }
        return $user;
    }

    public function current(Request $request): OpsUser
    {
        try {
            $snapshot = $this->tokens->getToken()?->getUser();
            if (!$snapshot instanceof OpsUser || !$request->hasSession()) {
                throw new AccessDeniedException('Authentication unavailable.');
            }
            $user = $this->fresh($snapshot);
        } catch (\Throwable) {
            $this->revoke($request);
            throw new AccessDeniedException('Authentication unavailable.');
        }
        $this->assertSessionFor($request, $user);
        return $user;
    }

    // For an already validated identity: no identity reload, including after an intentional version write.
    public function assertSessionFor(Request $request, OpsUser $user): void
    {
        try {
            $snapshot = $this->tokens->getToken()?->getUser();
            if (!$snapshot instanceof OpsUser || !$snapshot->isEqualTo($user) || !$request->hasSession()
                || !$this->state->matchesPrimary($request->getSession(), $user)
                || !$this->lifetime->check($request->getSession(), false)) {
                throw new AccessDeniedException('Authentication unavailable.');
            }
        } catch (\Throwable) {
            $this->revoke($request);
            throw new AccessDeniedException('Authentication unavailable.');
        }
    }

    public function revoke(Request $request): void
    {
        $this->tokens->setToken(null);
        if ($request->hasSession()) $request->getSession()->invalidate();
    }
}
