<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\Mfa\{OpsEncryptedMfaSecret, OpsEncryptedTotpConfiguration, OpsMfaSecretCipher, OpsTotpEnrollment, OpsTotpStatus, OpsTotpVerificationIdentity};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Scheb\TwoFactorBundle\Security\Authentication\Exception\ReusedTwoFactorCodeException;
use Scheb\TwoFactorBundle\Security\Http\EventListener\{CheckTwoFactorCodeReuseListener, ThrowExceptionOnTwoFactorCodeReuseListener};
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\{TwoFactorAuthenticationEvents, TwoFactorCodeEvent};
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Yaml\Yaml;

final class MfaFoundationTest extends TestCase
{
    private const SEED = 'JBSWY3DPEHPK3PXP'; // Synthetic test material, never an enrollment.

    public function testNativeRoundTripNonceAndNarrowSchebBoundary(): void
    {
        $cipher = new OpsMfaSecretCipher(base64_encode(random_bytes(32)));
        $one = $cipher->encrypt('1', self::SEED);
        $two = $cipher->encrypt('1', self::SEED);
        self::assertTrue($cipher->decrypt('1', $one) === self::SEED);
        self::assertNotSame($one->nonce, $two->nonce);
        self::assertNotSame($one->ciphertext, $two->ciphertext);
        self::assertSame(24, strlen($one->nonce));
        self::assertSame(1, $one->keyVersion);
        self::assertFalse(str_contains($one->ciphertext, self::SEED));
        $config = new OpsEncryptedTotpConfiguration('1', $one, $cipher);
        self::assertTrue($config->getSecret() === self::SEED);
        self::assertSame(6, $config->getDigits());
        self::assertSame(30, $config->getPeriod());
        self::assertSame('sha1', $config->getAlgorithm());
    }

    #[DataProvider('invalidKeys')]
    public function testInvalidKeyFailsClosed(?string $key): void
    {
        $cipher = new OpsMfaSecretCipher($key);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('MFA cryptography is not configured.');
        $cipher->encrypt('1', self::SEED);
    }

    public static function invalidKeys(): iterable
    {
        yield [null]; yield ['']; yield ['not-base64!'];
        yield [base64_encode(str_repeat('x', 31))];
        yield [base64_encode(str_repeat('x', 33))];
        yield [base64_encode(str_repeat('x', 32))."\n"];
        yield [rtrim(base64_encode(str_repeat('x', 32)), '=')];
    }

    #[DataProvider('corruptions')]
    public function testAuthenticatedFailures(string $mode): void
    {
        $cipher = new OpsMfaSecretCipher(base64_encode(random_bytes(32)));
        $sealed = $cipher->encrypt('1', self::SEED);
        $ciphertext = $sealed->ciphertext;
        $nonce = $sealed->nonce;
        if ($mode === 'ciphertext') $ciphertext[0] = chr(ord($ciphertext[0]) ^ 1);
        if ($mode === 'nonce') $nonce[0] = chr(ord($nonce[0]) ^ 1);
        if ($mode === 'key') $cipher = new OpsMfaSecretCipher(base64_encode(random_bytes(32)));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('MFA secret could not be opened.');
        $cipher->decrypt($mode === 'owner' ? '2' : '1', new OpsEncryptedMfaSecret($ciphertext, $nonce, $mode === 'version' ? 2 : 1));
    }

    public static function corruptions(): iterable
    {
        foreach (['ciphertext', 'nonce', 'key', 'owner', 'version'] as $mode) yield [$mode];
    }

    public function testSecretFreeIdentityAndDumpSerializationBoundaries(): void
    {
        $key = base64_encode(random_bytes(32));
        $cipher = new OpsMfaSecretCipher($key);
        $at = new \DateTimeImmutable('2026-11-06T12:00:00Z');
        $user = IdentityFixture::user(['id' => '1']);
        $row = new OpsTotpEnrollment('1', '1', OpsTotpStatus::PENDING, $cipher->encrypt('1', self::SEED), $at, $at, null);
        $identity = new OpsTotpVerificationIdentity($user, $row, $cipher);
        self::assertFalse($identity->isTotpAuthenticationEnabled());
        self::assertSame(['ROLE_OPS_USER'], $identity->getRoles());
        self::assertFalse(str_contains(serialize($user), self::SEED));
        self::assertFalse(str_contains(serialize($user), $key));
        foreach ([$cipher, $identity, $identity->getTotpAuthenticationConfiguration()] as $object) {
            $dump = print_r($object, true).var_export($object, true).json_encode($object);
            self::assertFalse(str_contains($dump, self::SEED));
            self::assertFalse(str_contains($dump, $key));
            try { serialize($object); self::fail('Transient MFA objects must not serialize.'); }
            catch (\LogicException $exception) { self::assertFalse(str_contains($exception->getMessage(), self::SEED)); }
        }
    }

    public function testNativeReplayListenerRejectsPreviouslyAcceptedCode(): void
    {
        $events = new EventDispatcher();
        $listener = new CheckTwoFactorCodeReuseListener($events, new ArrayAdapter(), 60, null);
        $events->addSubscriber($listener);
        $events->addSubscriber(new ThrowExceptionOnTwoFactorCodeReuseListener());
        $event = new TwoFactorCodeEvent(IdentityFixture::user(), '123456');
        $events->dispatch($event, TwoFactorAuthenticationEvents::CHECK);
        $events->dispatch($event, TwoFactorAuthenticationEvents::CODE_VALID);
        $this->expectException(ReusedTwoFactorCodeException::class);
        $events->dispatch($event, TwoFactorAuthenticationEvents::CHECK);
    }

    public function testFunctionalWiringPreservesFoundationSecurity(): void
    {
        $root = dirname(__DIR__, 2);
        $security = Yaml::parseFile($root.'/config/packages/security.yaml')['security'];
        self::assertTrue($security['firewalls']['main']['two_factor']['enable_csrf']);
        self::assertSame(5, $security['firewalls']['main']['login_throttling']['max_attempts']);
        self::assertSame('15 minutes', $security['firewalls']['main']['login_throttling']['interval']);
        self::assertSame('ROLE_OPS_MFA_COMPLETE', $security['access_control'][array_key_last($security['access_control'])]['roles']);
        $config = Yaml::parseFile($root.'/config/packages/scheb_two_factor.yaml');
        self::assertSame(0, $config['scheb_two_factor']['totp']['leeway']);
        self::assertNull($config['scheb_two_factor']['code_reuse_cache']);
        self::assertArrayNotHasKey('framework', $config);
        self::assertSame([
            'enabled' => true,
            'manager' => \App\Security\Mfa\OpsRecoveryBackupCodeManager::class,
        ], $config['scheb_two_factor']['backup_codes']);
        self::assertTrue($security['firewalls']['main']['two_factor']['post_only']);
        $native = file_get_contents($root.'/vendor/scheb/2fa-bundle/DependencyInjection/Factory/Security/TwoFactorFactory.php');
        foreach (array_keys($security['firewalls']['main']['two_factor']) as $option) {
            self::assertStringContainsString("'".$option."'", $native);
        }
        $lock = json_decode(file_get_contents($root.'/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
        $names = array_column($lock['packages'], 'name');
        foreach (['scheb/2fa-trusted-device', 'scheb/2fa-email', 'scheb/2fa-google-authenticator', 'doctrine/orm'] as $absent) {
            self::assertNotContains($absent, $names);
        }
    }

    public function testRepositoriesBindDataRatherThanInterpolatingSql(): void
    {
        $db = $this->createMock(\Doctrine\DBAL\Connection::class);
        $db->expects(self::once())->method('fetchAssociative')->with(
            self::callback(static fn(string $sql): bool => str_contains($sql, 'WHERE ops_user_id = ?') && !str_contains($sql, 'SELECT *')),
            ['123'],
        )->willReturn(false);
        self::assertNull((new \App\Security\Mfa\OpsTotpRepository($db))->findByUserId('123'));
        $root = dirname(__DIR__, 2).'/src/Security/Mfa/';
        foreach (['OpsTotpRepository.php', 'OpsRecoveryCodeRepository.php'] as $file) {
            $source = file_get_contents($root.$file);
            self::assertStringNotContainsString('SELECT *', $source);
            self::assertStringNotContainsString('->query(', $source);
            self::assertStringNotContainsString('->exec(', $source);
        }
    }
}
