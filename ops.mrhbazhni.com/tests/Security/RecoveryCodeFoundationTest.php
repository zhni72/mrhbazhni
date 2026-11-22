<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\Identity\OpsUserRepository;
use App\Security\Mfa\{OpsMfaFlowGuard, OpsMfaRequirement, OpsMfaSessionState, OpsRecentMfaRequirement, OpsRecoveryCodeFormat, OpsRecoveryCodeGenerator, OpsRecoveryCodeIssue};
use App\Security\Session\OpsSessionLifetimeGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\{Request, RequestStack};
use Symfony\Component\HttpFoundation\Session\{Session, Storage\MockArraySessionStorage};
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

final class RecoveryCodeFoundationTest extends TestCase
{
    #[DataProvider('formats')]
    public function testStrictFormat(string $input, string $expected): void
    {
        self::assertSame($expected, OpsRecoveryCodeFormat::canonicalize($input));
    }

    public static function formats(): iterable
    {
        $code = '0123456789ABCDEF0123456789ABCDEF';
        yield [$code, $code]; yield ['01234567-89ABCDEF-01234567-89ABCDEF', $code];
        foreach (['', strtolower($code), ' '.$code, $code.' ', $code."\n", $code."\0",
            '01234567–89ABCDEF-01234567-89ABCDEF', '０'.substr($code, 1),
            substr($code, 1), $code.'0', '01234567 89ABCDEF 01234567 89ABCDEF', str_repeat('G', 32)] as $bad) yield [$bad, ''];
    }

    public function testGeneratorRetriesDuplicatePlaintextBeforeHashing(): void
    {
        $calls = 0;
        $generator = new OpsRecoveryCodeGenerator(static function (int $length) use (&$calls): string {
            self::assertSame(16, $length);
            ++$calls;
            return str_repeat(chr($calls === 2 ? 1 : $calls), 16);
        });
        $codes = $generator->generate();
        self::assertCount(10, $codes); self::assertCount(10, array_unique($codes)); self::assertSame(11, $calls);
        foreach ($codes as $code) { self::assertSame(32, strlen($code)); self::assertSame($code, OpsRecoveryCodeFormat::canonicalize($code)); }
        $native = (new OpsRecoveryCodeGenerator())->generate();
        self::assertCount(10, array_unique($native));
        foreach ($native as $code) self::assertMatchesRegularExpression('/\A[0-9A-F]{32}\z/D', $code);
    }

    public function testFaultyRandomnessFailsClosed(): void
    {
        foreach ([static fn() => str_repeat('x', 15), static fn() => str_repeat('x', 16)] as $rng) {
            try { (new OpsRecoveryCodeGenerator($rng))->generate(); self::fail('Faulty RNG must fail.'); }
            catch (\RuntimeException) { self::assertTrue(true); }
        }
    }

    public function testSecretResultIsOneTimeNonSerializableAndDebugSafe(): void
    {
        $codes = (new OpsRecoveryCodeGenerator())->generate();
        $issue = new OpsRecoveryCodeIssue($codes, true);
        ob_start(); var_dump($issue); $debug = ob_get_clean();
        foreach ($codes as $code) {
            self::assertStringNotContainsString($code, $debug);
            self::assertStringNotContainsString($code, json_encode($issue, JSON_THROW_ON_ERROR));
        }
        try { serialize($issue); self::fail('Secret result cannot be serialized.'); }
        catch (\LogicException) { self::assertTrue(true); }
        self::assertSame(array_map(OpsRecoveryCodeFormat::display(...), $codes), $issue->takeDisplayCodes());
        $this->expectException(\LogicException::class); $issue->takeDisplayCodes();
    }

    #[DataProvider('ages')]
    public function testExactRecentMfaBoundary(string $marker, bool $expected): void
    {
        $clock = new MockClock('2026-11-06T12:05:00.123456Z');
        $user = IdentityFixture::user();
        $users = $this->createStub(OpsUserRepository::class); $users->method('findById')->willReturn($user);
        $request = Request::create('/mfa/recovery-codes');
        $session = new Session(new MockArraySessionStorage()); $request->setSession($session);
        $stack = new RequestStack(); $stack->push($request);
        $tokens = new TokenStorage(); $tokens->setToken(new PostAuthenticationToken($user, 'main', $user->getRoles()));
        $state = new OpsMfaSessionState(); $state->beginPrimary($session, $user);
        $lifetime = new OpsSessionLifetimeGuard($clock); $lifetime->beginAuthenticatedSession($session);
        $state->complete($session, $user, $clock->now());
        $value = $session->get('_ops_mfa'); $value['mfa_completed_at'] = $marker; $session->set('_ops_mfa', $value);
        $guard = new OpsMfaFlowGuard($users, $lifetime, $tokens, $state);
        $recent = new OpsRecentMfaRequirement(new OpsMfaRequirement($stack, $tokens, $guard, $state), $guard, $stack, $clock);
        self::assertSame($expected, $recent->isSatisfied());
        self::assertSame($marker, $session->get('_ops_mfa')['mfa_completed_at']);
        $state->clear($session); self::assertFalse($recent->isSatisfied());
    }

    public static function ages(): iterable
    {
        yield ['2026-11-06 12:00:00.123456', true];
        yield ['2026-11-06 12:00:00.123455', false];
        yield ['2026-11-06 12:05:00.123456', true];
        yield ['2026-11-06 12:05:00.123457', false];
        foreach (['', '2026-11-06 12:00:00', '2026-11-31 12:00:00.123456', '2026-11-06 12:00:00.123456 '] as $bad) yield [$bad, false];
    }
}
