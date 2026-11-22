<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\Mfa\{OpsMfaSecretCipher, OpsTotpCodeInput, OpsTotpEnrollment, OpsTotpReplayFingerprinter, OpsTotpReplayRepository, OpsTotpReplaySubscriber, OpsTotpStatus, OpsTotpVerificationIdentity};
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorToken;
use Scheb\TwoFactorBundle\Security\Http\Authenticator\Passport\Credentials\TwoFactorCodeCredentials;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\{TotpAuthenticator, TotpFactory};
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Security\Http\Authenticator\Passport\{Badge\UserBadge, Passport};
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

final class MfaReplayFixture
{
    public static function identity(string $id = '1'): OpsTotpVerificationIdentity
    {
        $at = new \DateTimeImmutable('2026-11-06T12:00:00.123456Z');
        $cipher = new OpsMfaSecretCipher(base64_encode(random_bytes(32)));
        $row = new OpsTotpEnrollment('1', $id, OpsTotpStatus::ACTIVE,
            $cipher->encrypt($id, 'JBSWY3DPEHPK3PXP'), $at, $at, $at);
        return new OpsTotpVerificationIdentity(IdentityFixture::user(['id' => $id]), $row, $cipher);
    }

    public static function pipeline(OpsTotpReplayRepository $repository, ?OpsTotpReplayFingerprinter $fingerprinter = null): array
    {
        $events = new EventDispatcher();
        $clock = new MockClock('2026-11-06T12:00:00.123456Z');
        $input = new OpsTotpCodeInput();
        $fingerprinter ??= new OpsTotpReplayFingerprinter(base64_encode(random_bytes(32)), $input);
        $events->addSubscriber(new OpsTotpReplaySubscriber($input, $fingerprinter, $repository, $clock,
            \App\Tests\Fixtures\AuthAuditFixture::memoryDiagnostic()));
        $factory = new TotpFactory('OPS QA', 'OPS QA', [], $clock);
        return ['events' => $events, 'clock' => $clock, 'fingerprinter' => $fingerprinter, 'factory' => $factory,
            'authenticator' => new TotpAuthenticator($factory, $events, 0)];
    }

    public static function passport(OpsTotpVerificationIdentity $user, string $code): array
    {
        $primary = new PostAuthenticationToken($user, 'main', ['ROLE_OPS_USER']);
        $token = new TwoFactorToken($primary, null, 'main', ['totp']);
        $credentials = new TwoFactorCodeCredentials($token, $code);
        return [new Passport(new UserBadge($user->getUserIdentifier(), static fn() => $user), $credentials), $credentials];
    }
}
