<?php

declare(strict_types=1);

namespace App\Tests\Fixtures;

use App\Security\Identity\{OpsUser, OpsUserRepository};
use App\Security\Mfa\{OpsMfaFlowGuard, OpsMfaRequirement, OpsMfaSessionState, OpsRecentMfaRequirement, OpsRecoveryBatchRepository, OpsRecoveryBatchService, OpsRecoveryCodeGenerator, OpsRecoveryCodeHasher, OpsRecoveryCodeRepository, OpsRecoveryLookupFingerprinter};
use App\Security\Session\OpsSessionLifetimeGuard;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\{Request, RequestStack};
use Symfony\Component\HttpFoundation\Session\{Session, Storage\MockArraySessionStorage};
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

final class RecoveryBatchFixture
{
    public static function assertIsolated(): void
    {
        $host = getenv('OPS_DB_QA_HOST'); $url = parse_url((string) getenv('OPS_DATABASE_URL'));
        if (getenv('OPS_DB_QA_ENABLED') !== '1' || !is_string($host)
            || !preg_match('/\Amrhbazhni-c4b-c1-(mysql|mariadb)-[a-f0-9]+\z/D', $host)
            || ($url['host'] ?? '') !== $host || ($url['path'] ?? '') !== '/mrhbazhni_ops_c4b_test'
            || ($url['user'] ?? '') !== 'ops_runtime') throw new \LogicException('Isolated recovery QA only.');
    }

    public static function hasher(): OpsRecoveryCodeHasher
    {
        return new OpsRecoveryCodeHasher(new PasswordHasherFactory([OpsUser::class => ['algorithm' => 'auto', 'cost' => 4]]));
    }

    public static function service(Connection $db, string $id): OpsRecoveryBatchService
    {
        self::assertIsolated();
        $users = new OpsUserRepository($db); $user = $users->findById($id);
        $clock = new MockClock('2026-11-06T12:00:00.123456Z');
        $request = Request::create('/mfa/recovery-codes');
        $session = new Session(new MockArraySessionStorage()); $request->setSession($session);
        $stack = new RequestStack(); $stack->push($request);
        $tokens = new TokenStorage(); $tokens->setToken(new PostAuthenticationToken($user, 'main', $user->getRoles()));
        $state = new OpsMfaSessionState(); $state->beginPrimary($session, $user); $state->complete($session, $user, $clock->now());
        $lifetime = new OpsSessionLifetimeGuard($clock); $lifetime->beginAuthenticatedSession($session);
        $guard = new OpsMfaFlowGuard($users, $lifetime, $tokens, $state);
        $recent = new OpsRecentMfaRequirement(new OpsMfaRequirement($stack, $tokens, $guard, $state), $guard, $stack, $clock);
        $batches = new OpsRecoveryBatchRepository($db); $hasher = self::hasher();
        return new OpsRecoveryBatchService($db, $batches, new OpsRecoveryCodeRepository($db, $hasher, $batches),
            $hasher, new OpsRecoveryCodeGenerator(), new OpsRecoveryLookupFingerprinter(base64_encode(random_bytes(32))), $recent, $clock,
            AuthAuditFixture::service($db, $clock, $stack));
    }
}
