<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\Identity\{OpsEmailCanonicalizer, OpsUser, OpsUserChecker, OpsUserProvider, OpsUserRepository, OpsUserStatus};
use App\Security\Password\{LocalOpsPasswordBlocklist, OpsPasswordPolicy, OpsPasswordService};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\HttpFoundation\{Request, Session\Session, Session\Storage\MockArraySessionStorage};
use Symfony\Component\HttpKernel\{HttpKernelInterface, Event\RequestEvent};
use Symfony\Component\Security\Http\Firewall\ContextListener;
use Symfony\Component\Validator\Validation;

final class IdentityFoundationTest extends TestCase
{
    public function testOpaqueIdImmutableIdentityAndSafeSerialization(): void
    {
        $user = IdentityFixture::user();
        self::assertSame('18446744073709551615', $user->id);
        self::assertSame(['ROLE_OPS_USER'], $user->getRoles());
        self::assertTrue((new \ReflectionProperty($user, 'id'))->isReadOnly());
        self::assertTrue((new \ReflectionProperty($user, 'securityVersion'))->isReadOnly());
        $serialized = serialize($user);
        self::assertStringNotContainsString($user->getPassword(), $serialized);
        self::assertStringNotContainsString($user->getPassword(), print_r($user, true));
        $snapshot = unserialize($serialized);
        self::assertTrue($snapshot->isEqualTo($user));
        self::assertTrue($snapshot->isSessionSnapshot());
        self::assertSame(hash('crc32c', $user->getPassword()), $snapshot->getPassword());
        self::assertTrue(unserialize(serialize($snapshot))->isEqualTo($user));
        $this->expectException(\LogicException::class);
        $snapshot->applyPasswordUpgrade('unused', $user->createdAt);
    }

    #[DataProvider('invalidIds')]
    public function testInvalidIdsRejected(string $id): void
    {
        $this->expectException(\InvalidArgumentException::class);
        IdentityFixture::user(['id' => $id]);
    }

    public static function invalidIds(): iterable
    {
        foreach (['0', '-1', '01', '1.0', '1e3', '18446744073709551616'] as $id) yield [$id];
    }

    public function testEmailCanonicalizationPreservesProviderSignificantParts(): void
    {
        $canonicalizer = new OpsEmailCanonicalizer(Validation::createValidator());
        self::assertSame('qa.first+ops@example.invalid', $canonicalizer->canonicalize('QA.First+OPS@EXAMPLE.invalid'));
        self::assertSame($canonicalizer->canonicalize('QA@EXAMPLE.invalid'), $canonicalizer->canonicalize('qa@example.invalid'));
        $max = str_repeat('a', 64).'@'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 61);
        self::assertSame(254, strlen($max));
        self::assertSame($max, $canonicalizer->canonicalize($max));
    }

    #[DataProvider('invalidEmails')]
    public function testInvalidEmailPolicy(string $email): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new OpsEmailCanonicalizer(Validation::createValidator()))->canonicalize($email);
    }

    public static function invalidEmails(): iterable
    {
        foreach ([' qa@example.invalid', 'qa@example.invalid ', "qa@example.invalid\n", 'not-email', '',
            'qa@@example.invalid', str_repeat('a', 255).'@example.invalid',
            "caf\u{e9}@example.invalid", "cafe\u{301}@example.invalid", "qa\u{ff20}example.invalid", "\xff"] as $email) yield [$email];
    }

    public function testPasswordNfcLengthWhitespaceAndBlocklist(): void
    {
        $policy = new OpsPasswordPolicy(new LocalOpsPasswordBlocklist());
        self::assertSame("caf\u{e9} ".str_repeat('x', 12), $policy->normalize("cafe\u{301} ".str_repeat('x', 12)));
        $spaces = '  A long passphrase  with spaces  ';
        self::assertSame($spaces, $policy->validateForNewPassword($spaces));
        self::assertSame(str_repeat("\u{1f600}", 128), $policy->normalize(str_repeat("\u{1f600}", 128)));
        self::assertSame(str_repeat('a', 15), $policy->normalize(str_repeat('a', 15)));
        $this->expectException(\InvalidArgumentException::class);
        $policy->validateForNewPassword('passwordpassword');
    }

    #[DataProvider('invalidPasswords')]
    public function testInvalidPasswords(string $password): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new OpsPasswordPolicy(new LocalOpsPasswordBlocklist()))->normalize($password);
    }

    public static function invalidPasswords(): iterable
    {
        yield [str_repeat('x', 14)];
        yield [str_repeat('x', 129)];
        yield ["bad\xff".str_repeat('x', 20)];
    }

    public function testHasherNormalizesVerificationAndDetectsRehash(): void
    {
        $factory = new PasswordHasherFactory([OpsUser::class => ['algorithm' => 'auto', 'cost' => 4, 'time_cost' => 3, 'memory_cost' => 10]]);
        $service = new OpsPasswordService($factory, new OpsPasswordPolicy(new LocalOpsPasswordBlocklist()));
        $password = "caf\u{e9} ".str_repeat('X', 20);
        $hash = $service->hash($password);
        $user = IdentityFixture::user(['passwordHash' => $hash]);
        self::assertTrue($service->verify($user, "cafe\u{301} ".str_repeat('X', 20)));
        self::assertFalse($service->verify($user, ' '.$password));
        self::assertFalse($service->verify($user, strtolower($password)));
        self::assertFalse($service->verify($user, 'short'));
        self::assertFalse($service->verify(unserialize(serialize($user)), $password));
        self::assertFalse($service->needsRehash($user));
        $longPassword = str_repeat("\u{1f600}", 128);
        $longUser = IdentityFixture::user(['passwordHash' => $service->hash($longPassword)]);
        self::assertTrue($service->verify($longUser, $longPassword));
        $old = IdentityFixture::user(['passwordHash' => password_hash($password, PASSWORD_BCRYPT, ['cost' => 5])]);
        self::assertTrue($service->needsRehash($old));
    }

    #[DataProvider('statusCases')]
    public function testStatusChecker(OpsUserStatus $status, bool $eligible): void
    {
        $checker = new OpsUserChecker();
        $user = IdentityFixture::user(['status' => $status]);
        if ($eligible) {
            $checker->checkPreAuth($user);
            $checker->checkPostAuth($user);
            self::assertTrue($user->isEqualTo($user));
            return;
        }
        foreach (['checkPreAuth', 'checkPostAuth'] as $method) {
            try {
                $checker->$method($user);
                self::fail('Ineligible account accepted.');
            } catch (CustomUserMessageAccountStatusException $exception) {
                self::assertSame('Unable to authenticate.', $exception->getMessageKey());
            }
        }
        self::assertFalse($user->isEqualTo($user));
    }

    public static function statusCases(): iterable
    {
        yield [OpsUserStatus::ACTIVE, true];
        yield [OpsUserStatus::SUSPENDED, false];
        yield [OpsUserStatus::DISABLED, false];
    }

    #[DataProvider('refreshCases')]
    public function testActualSymfonyContextRefresh(array $changes, bool $expected): void
    {
        $old = IdentityFixture::user();
        $fresh = IdentityFixture::user($changes);
        $repository = $this->createMock(OpsUserRepository::class);
        $repository->expects(self::once())->method('findById')->with($old->id)->willReturn($fresh);
        $provider = new OpsUserProvider($repository, new OpsEmailCanonicalizer(Validation::createValidator()), new MockClock());
        $storage = new TokenStorage();
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $session->set('_security_main', serialize(new UsernamePasswordToken($old, 'main', $old->getRoles())));
        $request = Request::create('https://ops.example.invalid/');
        $request->setSession($session);
        $request->cookies->set($session->getName(), $session->getId());
        (new ContextListener($storage, [$provider], 'main'))->authenticate(
            new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST),
        );
        self::assertSame($expected, $storage->getToken() !== null);
        if ($expected) self::assertSame($fresh, $storage->getToken()->getUser());
    }

    public static function refreshCases(): iterable
    {
        yield 'same' => [[], true];
        yield 'display only' => [['displayName' => 'Updated label'], true];
        yield 'version' => [['securityVersion' => 2], false];
        yield 'suspended' => [['status' => OpsUserStatus::SUSPENDED], false];
        yield 'disabled' => [['status' => OpsUserStatus::DISABLED], false];
        yield 'password' => [['passwordHash' => 'changed-hash'], false];
        yield 'identifier' => [['emailCanonical' => 'other@example.invalid'], false];
        yield 'credentials' => [['credentialsChangedAt' => new \DateTimeImmutable('2026-11-05', new \DateTimeZone('UTC'))], false];
        yield 'identity' => [['id' => '2'], false];
    }

    public function testProviderCanonicalizesAndRehashSynchronizesOnlyOnSuccess(): void
    {
        $user = IdentityFixture::user();
        $repository = $this->createMock(OpsUserRepository::class);
        $repository->expects(self::once())->method('findByCanonicalEmail')->with('qa+ops@example.invalid')->willReturn($user);
        $repository->expects(self::exactly(2))->method('upgradePasswordHash')->willReturnOnConsecutiveCalls(true, false);
        $provider = new OpsUserProvider($repository, new OpsEmailCanonicalizer(Validation::createValidator()), new MockClock('2026-11-05T13:00:00.456789Z'));
        self::assertSame($user, $provider->loadUserByIdentifier('QA+OPS@EXAMPLE.invalid'));
        self::assertTrue($provider->supportsClass(OpsUser::class));
        self::assertFalse($provider->supportsClass(\stdClass::class));
        $provider->upgradePassword($user, 'synthetic-upgraded-hash');
        self::assertSame('synthetic-upgraded-hash', $user->getPassword());
        self::assertSame('13:00:00.456789', $user->getUpdatedAt()->format('H:i:s.u'));
        self::assertSame(1, $user->securityVersion);
        self::assertNull($user->credentialsChangedAt);
        $provider->upgradePassword($user, 'must-not-win');
        self::assertSame('synthetic-upgraded-hash', $user->getPassword());
    }

    public function testProviderMissingAndInvalidIdentifiersFailGenerically(): void
    {
        $repository = $this->createMock(OpsUserRepository::class);
        $repository->expects(self::once())->method('findByCanonicalEmail')->willReturn(null);
        $provider = new OpsUserProvider($repository, new OpsEmailCanonicalizer(Validation::createValidator()), new MockClock());
        foreach (['bad', 'unknown@example.invalid'] as $identifier) {
            try {
                $provider->loadUserByIdentifier($identifier);
                self::fail('Unknown identity loaded.');
            } catch (UserNotFoundException $exception) {
                self::assertSame('Unable to authenticate.', $exception->getMessage());
            }
        }
    }
}
