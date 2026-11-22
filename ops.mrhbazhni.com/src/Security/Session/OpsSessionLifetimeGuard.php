<?php

declare(strict_types=1);

namespace App\Security\Session;

use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final class OpsSessionLifetimeGuard
{
    public const IDLE_SECONDS = 900;
    public const ABSOLUTE_SECONDS = 28800;
    private const KEY = '_ops_lifetime';

    public function __construct(private readonly ClockInterface $clock) {}

    // Future caller: only after full authentication, including required MFA.
    public function beginAuthenticatedSession(SessionInterface $session): void
    {
        $now = $this->clock->now()->getTimestamp();
        $session->set(self::KEY, ['authenticated_at' => $now, 'last_human_activity_at' => $now]);
    }

    // Future authenticated routes must call this explicitly. Polling uses false.
    public function check(SessionInterface $session, bool $humanInteraction = false): bool
    {
        $state = $session->get(self::KEY);
        $now = $this->clock->now()->getTimestamp();
        $started = is_array($state) ? ($state['authenticated_at'] ?? null) : null;
        $human = is_array($state) ? ($state['last_human_activity_at'] ?? null) : null;
        if (!is_int($started) || !is_int($human) || $started > $human || $human > $now
            || $now - $human >= self::IDLE_SECONDS || $now - $started >= self::ABSOLUTE_SECONDS) {
            $session->invalidate();

            return false;
        }
        if ($humanInteraction) {
            $session->set(self::KEY, ['authenticated_at' => $started, 'last_human_activity_at' => $now]);
        }

        return true;
    }
}
