<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Kernel;
use App\Security\Session\OpsSessionLifetimeGuard;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Session\{Session, Storage\MockArraySessionStorage};

final class SessionFoundationTest extends TestCase
{
    public function testIdleExpiresDespitePolling(): void
    {
        $clock = new MockClock('2026-11-05T12:00:00Z');
        $guard = new OpsSessionLifetimeGuard($clock);
        $session = new Session(new MockArraySessionStorage());
        $guard->beginAuthenticatedSession($session);
        $initial = $session->all();
        $clock->modify('+899 seconds');
        self::assertTrue($guard->check($session));
        self::assertSame($initial, $session->all());
        $clock->modify('+1 second');
        self::assertFalse($guard->check($session, true));
        self::assertSame([], $session->all());
    }

    public function testHumanActivityNeverExtendsAbsoluteLifetime(): void
    {
        $clock = new MockClock('2026-11-05T12:00:00Z');
        $guard = new OpsSessionLifetimeGuard($clock);
        $session = new Session(new MockArraySessionStorage());
        $guard->beginAuthenticatedSession($session);
        for ($i = 0; $i < 32; ++$i) {
            $clock->modify('+899 seconds');
            self::assertTrue($guard->check($session, true));
        }
        $clock->modify('+32 seconds');
        self::assertFalse($guard->check($session, true));
    }

    public function testMissingMalformedAndFutureLifetimeFailClosed(): void
    {
        $clock = new MockClock('2026-11-05T12:00:00Z');
        $guard = new OpsSessionLifetimeGuard($clock);
        foreach ([null, [], ['authenticated_at' => '1', 'last_human_activity_at' => 1],
            ['authenticated_at' => $clock->now()->getTimestamp() + 1, 'last_human_activity_at' => $clock->now()->getTimestamp() + 1]] as $state) {
            $session = new Session(new MockArraySessionStorage());
            $session->set('_ops_lifetime', $state);
            self::assertFalse($guard->check($session));
        }
    }

    public function testEffectiveProdCookie(): void
    {
        $kernel = new Kernel('prod', false);
        try {
            $kernel->boot();
            $container = $kernel->getContainer();
            $options = $container->getParameter('session.storage.options');
            self::assertSame('__Host-OPSSESSION', $options['name']);
            self::assertTrue($options['cookie_secure']);
            self::assertTrue($options['cookie_httponly']);
            self::assertSame('strict', $options['cookie_samesite']);
            self::assertSame('/', $options['cookie_path']);
            self::assertEmpty($options['cookie_domain'] ?? null);
            self::assertSame(0, $options['cookie_lifetime']);
        } finally {
            $kernel->shutdown();
        }
    }
}
