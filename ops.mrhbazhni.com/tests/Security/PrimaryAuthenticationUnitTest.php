<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\Authentication\{OpsLoginAuthenticator, OpsPasswordCostEqualizer};
use App\Security\Identity\{OpsEmailCanonicalizer, OpsUser, OpsUserProvider, OpsUserRepository, OpsUserStatus};
use App\Security\Password\{LocalOpsPasswordBlocklist, OpsPasswordPolicy};
use App\Security\Session\{OpsSessionEnforcementSubscriber, OpsSessionLifetimeGuard};
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\{Request, Session\Session, Session\Storage\MockArraySessionStorage};
use Symfony\Component\HttpKernel\{Event\RequestEvent, HttpKernelInterface};
use Symfony\Component\PasswordHasher\{Hasher\PasswordHasherFactoryInterface, PasswordHasherInterface};
use Symfony\Component\Security\Core\Authentication\Token\{Storage\TokenStorage, UsernamePasswordToken};
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;
use Symfony\Component\Validator\Validation;

final class PrimaryAuthenticationUnitTest extends TestCase
{
    #[DataProvider('unavailableAccounts')]
    public function testUnavailableAccountsExerciseCurrentHasher(?OpsUserStatus $status): void
    {
        $repository = $this->createMock(OpsUserRepository::class);
        $repository->expects(self::once())->method('findByCanonicalEmail')->with('unknown@example.invalid')
            ->willReturn($status === null ? null : IdentityFixture::user(['status' => $status]));
        $hasher = $this->createMock(PasswordHasherInterface::class);
        $hasher->expects(self::once())->method('hash')
            ->with(self::callback(static fn(string $value): bool => strlen($value) === 64))
            ->willReturn('discarded-synthetic-hash');
        $factory = $this->createMock(PasswordHasherFactoryInterface::class);
        $factory->expects(self::once())->method('getPasswordHasher')->with(OpsUser::class)->willReturn($hasher);
        $clock = new MockClock();
        $canonicalizer = new OpsEmailCanonicalizer(Validation::createValidator());
        $authenticator = new OpsLoginAuthenticator(
            new OpsUserProvider($repository, $canonicalizer, $clock), $canonicalizer,
            new OpsPasswordPolicy(new LocalOpsPasswordBlocklist()), new OpsPasswordCostEqualizer($factory),
            new OpsSessionLifetimeGuard($clock), $this->createStub(AuthenticationSuccessHandlerInterface::class), new NullLogger(),
        );
        $request = Request::create('/login', 'POST', [
            'email' => 'Unknown@Example.invalid', 'password' => 'Synthetic long password',
            '_csrf_token' => 'not-validated-by-this-unit-test',
        ]);
        $passport = $authenticator->authenticate($request);
        if ($status === null) {
            $this->expectException(BadCredentialsException::class);
        }
        $passport->getUser();
    }

    public static function unavailableAccounts(): iterable
    {
        yield 'unknown' => [null];
        yield 'suspended' => [OpsUserStatus::SUSPENDED];
        yield 'disabled' => [OpsUserStatus::DISABLED];
    }

    public function testBackgroundAttributeDoesNotRefreshHumanActivityAndExpiryClearsToken(): void
    {
        $clock = new MockClock('2026-11-05T12:00:00Z');
        $session = new Session(new MockArraySessionStorage());
        $guard = new OpsSessionLifetimeGuard($clock);
        $guard->beginAuthenticatedSession($session);
        $storage = new TokenStorage();
        $user = IdentityFixture::user();
        $storage->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        $handler = new TestHandler();
        $subscriber = new OpsSessionEnforcementSubscriber($storage, $guard, new Logger('ops_security', [$handler]));
        $request = Request::create('https://ops.example.invalid/auth/primary');
        $request->setSession($session);
        $request->attributes->set('_ops_human_activity', false);
        $initial = $session->all();
        $clock->modify('+899 seconds');
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
        $subscriber->onRequest($event);
        self::assertFalse($event->hasResponse());
        self::assertSame($initial, $session->all());
        $clock->modify('+1 second');
        $subscriber->onRequest($event);
        self::assertSame('/login', $event->getResponse()->headers->get('Location'));
        self::assertNull($storage->getToken());
        self::assertSame([], $session->all());
        self::assertSame('ops.primary_session_expired', $handler->getRecords()[0]->message);
        self::assertSame([], $handler->getRecords()[0]->context);
    }
}
