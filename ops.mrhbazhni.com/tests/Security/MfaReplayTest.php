<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\Mfa\{OpsTotpCodeInput, OpsTotpReplayClaim, OpsTotpReplayFingerprinter, OpsTotpReplayRepository, OpsTotpReplaySubscriber};
use Doctrine\DBAL\{Connection, Driver\Exception as DriverException, Exception\UniqueConstraintViolationException};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Scheb\TwoFactorBundle\Security\Authentication\Exception\InvalidTwoFactorCodeException;
use Scheb\TwoFactorBundle\Security\Http\EventListener\{CheckTwoFactorCodeListener, CheckTwoFactorCodeReuseListener};
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\{TotpCodeEvents, TwoFactorAuthenticationEvents};
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\{PreparationRecorderInterface, TwoFactorFormRendererInterface, TwoFactorProviderRegistry};
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\{TotpAuthenticator, TotpAuthenticatorTwoFactorProvider, TotpFactory};
use Symfony\Component\Cache\Adapter\AbstractAdapter;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;
use Symfony\Component\Yaml\Yaml;

final class MfaReplayTest extends TestCase
{
    public function testCanonicalSixAsciiDigitsAreNotTransformed(): void
    {
        $input = new OpsTotpCodeInput();
        self::assertSame('000001', $input->requireCanonical('000001'));
        self::assertSame('123456', $input->requireCanonical('123456'));
    }

    #[DataProvider('nonCanonicalCodes')]
    public function testR1SpacedCodeBypassRejectsBeforeTotpValidation(string $code): void
    {
        $db = $this->database();
        $db->expects(self::never())->method('executeStatement');
        $p = MfaReplayFixture::pipeline(new OpsTotpReplayRepository($db));
        $factory = $this->createMock(TotpFactory::class);
        $factory->expects(self::never())->method('createTotpForUser');
        $auth = new TotpAuthenticator($factory, $p['events'], 0);
        $this->expectException(InvalidTwoFactorCodeException::class);
        $auth->checkCode(MfaReplayFixture::identity(), $code);
    }

    public static function nonCanonicalCodes(): iterable
    {
        foreach (['123 456', ' 123456', '123456 ', "\xEF\xBC\x91\xEF\xBC\x92\xEF\xBC\x93\xEF\xBC\x94\xEF\xBC\x95\xEF\xBC\x96",
            "123\t456", "123456\n", "\n123456", "123456\r\n", '12345', '1234567', '', "123\000456"] as $code) yield [$code];
    }

    #[DataProvider('invalidReplayKeys')]
    public function testReplayKeyFormatIsStrictAndMissingKeyHasNoFallback(?string $key): void
    {
        $service = new OpsTotpReplayFingerprinter($key, new OpsTotpCodeInput());
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('MFA replay protection is not configured.');
        $service->fingerprint('1', '123456');
    }

    public static function invalidReplayKeys(): iterable
    {
        foreach ([null, '', 'invalid!', base64_encode(str_repeat('x', 31)), base64_encode(str_repeat('x', 33)),
            base64_encode(str_repeat('x', 32))."\n", rtrim(base64_encode(str_repeat('x', 32)), '=')] as $key) yield [$key];
    }

    public function testFingerprintIsStableUserScopedOpaqueAndNotSerializable(): void
    {
        $key = base64_encode(random_bytes(32));
        $service = new OpsTotpReplayFingerprinter($key, new OpsTotpCodeInput());
        $one = $service->fingerprint('1', '123456');
        self::assertTrue(hash_equals($one->bytes(), $service->fingerprint('1', '123456')->bytes()));
        self::assertFalse(hash_equals($one->bytes(), $service->fingerprint('2', '123456')->bytes()));
        self::assertFalse(hash_equals($one->bytes(), $service->fingerprint('1', '123457')->bytes()));
        self::assertSame(32, strlen($one->bytes()));
        self::assertSame(1, $one->keyVersion);
        foreach ([$service, $one] as $object) {
            $dump = print_r($object, true).var_export($object, true).json_encode($object);
            self::assertFalse(str_contains($dump, $key));
            self::assertFalse(str_contains($dump, '123456'));
            self::assertFalse(str_contains($dump, $one->bytes()));
            try { serialize($object); self::fail('No replay service/material in sessions.'); }
            catch (\LogicException) { self::assertTrue(true); }
        }
    }

    public function testExactReplayRejectedByAtomicInsertWithNoSelect(): void
    {
        $db = $this->database(); $calls = 0;
        $db->expects(self::never())->method('fetchOne');
        $db->expects(self::never())->method('fetchAssociative');
        $db->expects(self::exactly(4))->method('executeStatement')->willReturnCallback(function (string $sql, array $params) use (&$calls): int {
            if (str_starts_with($sql, 'DELETE')) {
                self::assertSame('DELETE FROM ops_mfa_totp_replays WHERE ops_user_id = ? AND code_fingerprint = ? AND expires_at <= ?', $sql);
                self::assertCount(3, $params);
                self::assertSame('2026-11-06 12:00:00.123456', $params[2]);
                return 0;
            }
            self::assertStringStartsWith('INSERT INTO ops_mfa_totp_replays', $sql);
            self::assertSame('1', $params[0]); self::assertSame(32, strlen($params[1]));
            if (++$calls === 2) throw $this->duplicate();
            return 1;
        });
        $p = MfaReplayFixture::pipeline(new OpsTotpReplayRepository($db)); $user = MfaReplayFixture::identity();
        $code = $p['factory']->createTotpForUser($user)->now();
        self::assertTrue($p['authenticator']->checkCode($user, $code));
        $this->expectException(InvalidTwoFactorCodeException::class);
        $p['authenticator']->checkCode($user, $code);
    }

    public function testClaimOccursAfterValidCodeAndBeforeNativePassportResolution(): void
    {
        $steps = []; $credentials = null;
        $db = $this->database();
        $db->expects(self::exactly(2))->method('executeStatement')->willReturnCallback(function (string $sql) use (&$steps, &$credentials): int {
            self::assertFalse($credentials->isResolved());
            if (str_starts_with($sql, 'DELETE')) {
                self::assertSame(['cryptographically_valid'], $steps);
                $steps[] = 'scoped_reclamation';
                return 0;
            }
            self::assertSame(['cryptographically_valid', 'scoped_reclamation'], $steps);
            $steps[] = 'claim_committed';
            return 1;
        });
        $p = MfaReplayFixture::pipeline(new OpsTotpReplayRepository($db));
        $p['events']->addListener(TotpCodeEvents::VALID, static function () use (&$steps): void { $steps[] = 'cryptographically_valid'; }, 2048);
        $p['events']->addListener(TwoFactorAuthenticationEvents::CODE_VALID, static function () use (&$steps): void { $steps[] = 'generic_code_valid'; });
        $user = MfaReplayFixture::identity(); $code = $p['factory']->createTotpForUser($user)->now();
        [$passport, $credentials] = MfaReplayFixture::passport($user, $code);
        $this->nativeListener($p)->checkPassport(new CheckPassportEvent($this->createStub(AuthenticatorInterface::class), $passport));
        self::assertTrue($credentials->isResolved());
        self::assertSame(['cryptographically_valid', 'scoped_reclamation', 'claim_committed', 'generic_code_valid'], $steps);
    }

    public function testDbFailureFailClosedAbortsNativePassportBeforeMfaCompletion(): void
    {
        $db = $this->database();
        $db->expects(self::exactly(2))->method('executeStatement')->willReturnCallback(static function (string $sql): int {
            if (str_starts_with($sql, 'DELETE')) return 0;
            throw new \RuntimeException('Synthetic INSERT storage failure');
        });
        $p = MfaReplayFixture::pipeline(new OpsTotpReplayRepository($db)); $genericSuccess = false;
        $p['events']->addListener(TwoFactorAuthenticationEvents::CODE_VALID, static function () use (&$genericSuccess): void { $genericSuccess = true; });
        $user = MfaReplayFixture::identity(); $code = $p['factory']->createTotpForUser($user)->now();
        [$passport, $credentials] = MfaReplayFixture::passport($user, $code);
        try {
            $this->nativeListener($p)->checkPassport(new CheckPassportEvent($this->createStub(AuthenticatorInterface::class), $passport));
            self::fail('Infrastructure failure must abort authentication.');
        } catch (InvalidTwoFactorCodeException $e) {
            self::assertSame('code_invalid', $e->getMessageKey());
            self::assertNull($e->getPrevious());
        }
        self::assertFalse($credentials->isResolved());
        self::assertFalse($genericSuccess);
        self::assertSame(['ROLE_OPS_USER'], $user->getRoles());
    }

    public function testInvalidCryptographicCodeDoesNotClaim(): void
    {
        $db = $this->database(); $db->expects(self::never())->method('executeStatement');
        $p = MfaReplayFixture::pipeline(new OpsTotpReplayRepository($db)); $user = MfaReplayFixture::identity();
        $valid = $p['factory']->createTotpForUser($user)->now();
        $wrong = str_pad((string) (((int) $valid + 1) % 1000000), 6, '0', STR_PAD_LEFT);
        self::assertFalse($p['authenticator']->checkCode($user, $wrong));
    }

    #[DataProvider('cacheFailureModes')]
    public function testR1FailOpenCacheCannotOverrideDatabaseReplayGate(string $mode): void
    {
        $db = $this->database(); $calls = 0;
        $db->expects(self::exactly(4))->method('executeStatement')->willReturnCallback(function (string $sql) use (&$calls): int {
            if (str_starts_with($sql, 'DELETE')) return 0;
            if (++$calls === 2) throw $this->duplicate();
            return 1;
        });
        $p = MfaReplayFixture::pipeline(new OpsTotpReplayRepository($db));
        $cache = $mode === 'unavailable' ? null : new class($mode) extends AbstractAdapter {
            public function __construct(private readonly string $mode) { parent::__construct('qa'); $this->setLogger(new NullLogger()); }
            protected function doFetch(array $ids): iterable { if ($this->mode === 'read') throw new \RuntimeException('Synthetic cache read failure'); return []; }
            protected function doHave(string $id): bool { return false; }
            protected function doClear(string $namespace): bool { return true; }
            protected function doDelete(array $ids): bool { return true; }
            protected function doSave(array $values, int $lifetime): array|bool { return false; }
        };
        // Even an old, broken cache listener cannot bypass the independent TOTP gate.
        $p['events']->addSubscriber(new CheckTwoFactorCodeReuseListener($p['events'], $cache, 60, null));
        $user = MfaReplayFixture::identity(); $code = $p['factory']->createTotpForUser($user)->now();
        [$passport] = MfaReplayFixture::passport($user, $code);
        $native = $this->nativeListener($p);
        $native->checkPassport(new CheckPassportEvent($this->createStub(AuthenticatorInterface::class), $passport));
        [$replay, $badge] = MfaReplayFixture::passport($user, $code);
        try { $native->checkPassport(new CheckPassportEvent($this->createStub(AuthenticatorInterface::class), $replay)); self::fail('Replay must fail despite cache outage.'); }
        catch (InvalidTwoFactorCodeException) { self::assertFalse($badge->isResolved()); }
        self::assertSame(2, $calls);
    }

    public static function cacheFailureModes(): iterable { yield ['read']; yield ['write']; yield ['unavailable']; }

    public function testActiveCallerTransactionCannotRollBackASuccessfulClaim(): void
    {
        $db = $this->database(); $db->method('isTransactionActive')->willReturn(true);
        $db->expects(self::never())->method('executeStatement');
        $at = new \DateTimeImmutable('2026-11-06T12:00:00Z');
        $fp = (new OpsTotpReplayFingerprinter(base64_encode(random_bytes(32)), new OpsTotpCodeInput()))->fingerprint('1', '123456');
        self::assertSame(OpsTotpReplayClaim::INFRASTRUCTURE_FAILURE, (new OpsTotpReplayRepository($db))->claim('1', $fp, $at, $at->modify('+120 seconds')));
    }

    public function testConfigurationDisablesCacheGateAndPreservesNoMfaFlow(): void
    {
        $root = dirname(__DIR__, 2);
        $config = Yaml::parseFile($root.'/config/packages/scheb_two_factor.yaml');
        self::assertNull($config['scheb_two_factor']['code_reuse_cache']);
        self::assertTrue(Yaml::parseFile($root.'/config/packages/security.yaml')['security']['firewalls']['main']['two_factor']['enable_csrf']);
        self::assertSame([TotpCodeEvents::CHECK, TotpCodeEvents::VALID], array_keys(OpsTotpReplaySubscriber::getSubscribedEvents()));
        self::assertSame(120, OpsTotpReplaySubscriber::RETENTION_SECONDS);
    }

    public function testMissingReplayKeyRejectsValidTotpBeforeAnySql(): void
    {
        $db = $this->database(); $db->expects(self::never())->method('executeStatement');
        $p = MfaReplayFixture::pipeline(new OpsTotpReplayRepository($db), new OpsTotpReplayFingerprinter(null, new OpsTotpCodeInput()));
        $user = MfaReplayFixture::identity(); $code = $p['factory']->createTotpForUser($user)->now();
        $this->expectException(InvalidTwoFactorCodeException::class);
        $p['authenticator']->checkCode($user, $code);
    }

    #[DataProvider('uncommittedWrites')]
    public function testUncommittedOrUnwrittenClaimFailsClosed(bool $autoCommit): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('isAutoCommit')->willReturn($autoCommit);
        $db->expects($autoCommit ? self::exactly(2) : self::never())->method('executeStatement')->willReturn(0);
        $at = new \DateTimeImmutable('2026-11-06T12:00:00Z');
        $fp = (new OpsTotpReplayFingerprinter(base64_encode(random_bytes(32)), new OpsTotpCodeInput()))->fingerprint('1', '123456');
        self::assertSame(OpsTotpReplayClaim::INFRASTRUCTURE_FAILURE,
            (new OpsTotpReplayRepository($db))->claim('1', $fp, $at, $at->modify('+120 seconds')));
    }

    public static function uncommittedWrites(): iterable { yield [false]; yield [true]; }

    #[DataProvider('reclamationFailureKinds')]
    public function testReclamationDbFailureRejectsNativePassportAndNeverInserts(bool $uniqueFailure): void
    {
        $db = $this->database();
        $db->expects(self::once())->method('executeStatement')->willReturnCallback(function (string $sql) use ($uniqueFailure): int {
            self::assertStringStartsWith('DELETE FROM ops_mfa_totp_replays WHERE ops_user_id = ?', $sql);
            throw $uniqueFailure ? $this->duplicate() : new \RuntimeException('Synthetic DELETE storage failure');
        });
        $p = MfaReplayFixture::pipeline(new OpsTotpReplayRepository($db)); $success = false;
        $p['events']->addListener(TwoFactorAuthenticationEvents::CODE_VALID, static function () use (&$success): void { $success = true; });
        $user = MfaReplayFixture::identity(); $code = $p['factory']->createTotpForUser($user)->now();
        [$passport, $credentials] = MfaReplayFixture::passport($user, $code);
        try {
            $this->nativeListener($p)->checkPassport(new CheckPassportEvent($this->createStub(AuthenticatorInterface::class), $passport));
            self::fail('DELETE failure must abort before the INSERT and authentication success.');
        } catch (InvalidTwoFactorCodeException $e) {
            self::assertSame('code_invalid', $e->getMessageKey());
            self::assertNull($e->getPrevious());
        }
        self::assertFalse($credentials->isResolved());
        self::assertFalse($success);
    }

    #[DataProvider('reclamationFailureKinds')]
    public function testAllReclamationExceptionsAreInfrastructureFailure(bool $uniqueFailure): void
    {
        $db = $this->database();
        $db->expects(self::once())->method('executeStatement')->willThrowException(
            $uniqueFailure ? $this->duplicate() : new \RuntimeException('Synthetic DELETE storage failure'));
        $at = new \DateTimeImmutable('2026-11-06T12:00:00Z');
        $fp = (new OpsTotpReplayFingerprinter(base64_encode(random_bytes(32)), new OpsTotpCodeInput()))->fingerprint('1', '123456');
        self::assertSame(OpsTotpReplayClaim::INFRASTRUCTURE_FAILURE,
            (new OpsTotpReplayRepository($db))->claim('1', $fp, $at, $at->modify('+120 seconds')));
    }

    public static function reclamationFailureKinds(): iterable { yield 'storage' => [false]; yield 'unique-during-delete' => [true]; }

    private function database(): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('isAutoCommit')->willReturn(true);
        return $db;
    }

    private function duplicate(): UniqueConstraintViolationException
    {
        $driver = new class extends \RuntimeException implements DriverException { public function getSQLState(): ?string { return '23000'; } };
        return new UniqueConstraintViolationException($driver, null);
    }

    private function nativeListener(array $p): CheckTwoFactorCodeListener
    {
        $preparation = $this->createStub(PreparationRecorderInterface::class);
        $preparation->method('isTwoFactorProviderPrepared')->willReturn(true);
        $provider = new TotpAuthenticatorTwoFactorProvider($p['authenticator'], $this->createStub(TwoFactorFormRendererInterface::class));
        return new CheckTwoFactorCodeListener($preparation, new TwoFactorProviderRegistry(['totp' => $provider]), $p['events']);
    }
}
