<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\Identity\{OpsUser, OpsUserStatus};
use App\Security\Mfa\OpsTotpReplacementSessionState;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\{Session, Storage\MockArraySessionStorage};

final class TotpReplacementStateTest extends TestCase
{
    public function testMarkerDoesNotSlideAndHasAnExactMicrosecondBoundary(): void
    {
        $at = new \DateTimeImmutable('2026-11-08 12:00:00.123456', new \DateTimeZone('UTC'));
        $session = new Session(new MockArraySessionStorage());
        $state = new OpsTotpReplacementSessionState();
        $user = $this->user($at);
        $state->begin($session, $user, '42', $at);
        $marker = ['user_id' => '1', 'security_version' => 2, 'workflow_id' => '42',
            'started_at' => '2026-11-08 12:00:00.123456', 'method' => 'lost_device'];
        self::assertSame($marker, $state->current($session, $user, $at->modify('+600 seconds')));
        self::assertNull($state->current($session, $user, $at->modify('+600 seconds +1 microsecond')));
        self::assertNull($state->current($session, $user, $at->modify('-1 microsecond')));
        self::assertSame($marker, $session->get(OpsTotpReplacementSessionState::KEY));
    }

    public function testIdentityVersionAndMalformedMarkersFailClosed(): void
    {
        $at = new \DateTimeImmutable('2026-11-08 12:00:00.123456', new \DateTimeZone('UTC'));
        $session = new Session(new MockArraySessionStorage());
        $state = new OpsTotpReplacementSessionState();
        $user = $this->user($at);
        $state->begin($session, $user, '42', $at);
        self::assertNull($state->current($session, $this->user($at, '2'), $at));
        self::assertNull($state->current($session, $this->user($at, '1', 3), $at));
        self::assertNull($state->current($session, $this->user($at, '1', 2, OpsUserStatus::SUSPENDED), $at));
        $original = $session->get(OpsTotpReplacementSessionState::KEY);
        foreach ([
            ['workflow_id' => '00'],
            ['started_at' => "2026-11-08 12:00:00.123456\0"],
            ['started_at' => '2026-10-39 12:00:00.123456'],
        ] as $bad) {
            $session->set(OpsTotpReplacementSessionState::KEY, array_replace($original, $bad));
            self::assertNull($state->current($session, $user, $at));
        }
    }

    private function user(\DateTimeImmutable $at, string $id = '1', int $version = 2,
        OpsUserStatus $status = OpsUserStatus::ACTIVE): OpsUser
    {
        return new OpsUser($id, 'qa@example.invalid', 'qa@example.invalid', 'synthetic', $status, 'QA', $version, $at, $at, null, null);
    }
}
