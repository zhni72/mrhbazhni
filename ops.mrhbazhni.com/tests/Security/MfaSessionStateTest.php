<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\Identity\OpsUserStatus;
use App\Security\Mfa\OpsMfaSessionState;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\{Session, Storage\MockArraySessionStorage};

final class MfaSessionStateTest extends TestCase
{
    public function testMarkerIsBoundToActiveIdentityAndVersionWithoutSecrets(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $state = new OpsMfaSessionState();
        $user = IdentityFixture::user();
        self::assertFalse($state->isComplete($session, $user));
        $state->complete($session, $user, new \DateTimeImmutable('2026-11-06T14:00:00.123456+02:00'));
        self::assertTrue($state->isComplete($session, $user));
        self::assertSame(['user_id', 'security_version', 'mfa_completed_at', 'method'], array_keys($session->get('_ops_mfa')));
        self::assertSame('2026-11-06 12:00:00.123456', $session->get('_ops_mfa')['mfa_completed_at']);
        foreach ([['id' => '2'], ['securityVersion' => 2], ['status' => OpsUserStatus::SUSPENDED], ['status' => OpsUserStatus::DISABLED]] as $change) {
            self::assertFalse($state->isComplete($session, IdentityFixture::user($change)));
        }
        $state->clear($session);
        self::assertFalse($state->isComplete($session, $user));
        $state->complete($session, $user, new \DateTimeImmutable('2026-11-06T12:00:00Z'));
        $session->invalidate();
        self::assertFalse($state->isComplete($session, $user));
    }
}
