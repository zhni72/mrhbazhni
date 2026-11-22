<?php

declare(strict_types=1);

namespace App\Security\Mfa;

use App\Security\Identity\OpsUser;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class OpsRecentMfaRequirement
{
    public function __construct(
        private readonly OpsMfaRequirement $mfa,
        private readonly OpsMfaFlowGuard $guard,
        private readonly RequestStack $requests,
        private readonly ClockInterface $clock,
    ) {}

    public function isSatisfied(): bool
    {
        if (!$this->mfa->isSatisfied()) return false;
        try {
            $marker = $this->requests->getMainRequest()?->getSession()->get('_ops_mfa');
            $raw = is_array($marker) ? ($marker['mfa_completed_at'] ?? null) : null;
            if (!is_string($raw)) return false;
            $at = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $raw, new \DateTimeZone('UTC'));
            if ($at === false || $at->format('Y-m-d H:i:s.u') !== $raw) return false;
            $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
            return $at <= $now && $at >= $now->modify('-300 seconds');
        } catch (\Throwable) { return false; }
    }

    public function requireUser(): OpsUser
    {
        if (!$this->isSatisfied()) throw new AccessDeniedException('Recent MFA required.');
        return $this->guard->current($this->requests->getMainRequest());
    }
}
