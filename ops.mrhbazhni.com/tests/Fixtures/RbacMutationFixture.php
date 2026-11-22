<?php

declare(strict_types=1);

namespace App\Tests\Fixtures;

use App\Security\Identity\{OpsUser, OpsUserRepository};
use App\Security\Audit\OpsSecurityAuditWriter;
use App\Security\Mfa\{OpsMfaFlowGuard, OpsMfaRequirement, OpsMfaSessionState, OpsRecoverySessionState, OpsTotpReplacementSessionState};
use App\Security\Rbac\{OpsAuthorizationVoter, OpsRbacMutationService, OpsRbacRepository, OpsRbacTransaction};
use App\Security\Session\OpsSessionLifetimeGuard;
use Doctrine\DBAL\{Connection, DriverManager, Tools\DsnParser};
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\{Request, RequestStack};
use Symfony\Component\HttpFoundation\Session\{Session, Storage\MockArraySessionStorage};
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

final class RbacMutationFixture
{
    public const LOCK_SQL = 'SELECT bootstrap_key, created_at, consumed_at, consumed_user_id FROM ops_rbac_bootstrap FOR UPDATE';
    public const AT = '2030-01-01 12:00:00.123456';

    public static function db(bool $faults = false): Connection
    {
        RecoveryBatchFixture::assertIsolated();
        $parameters = (new DsnParser(['mysql' => 'pdo_mysql']))->parse((string) getenv('OPS_DATABASE_URL'));
        if ($faults) $parameters['wrapperClass'] = RecoveryQaConnection::class;
        return DriverManager::getConnection($parameters);
    }

    /** @return array{OpsRbacMutationService, OpsMfaRequirement, MockClock} */
    public static function context(Connection $db, ?OpsUser $actor = null, string $mode = 'normal'): array
    {
        $clock = $actor === null ? new MockClock() : new MockClock('2030-01-01T12:00:01.123456Z');
        $stack = new RequestStack();
        $tokens = new TokenStorage();
        $state = new OpsMfaSessionState();
        $lifetime = new OpsSessionLifetimeGuard($clock);
        if ($actor !== null) {
            $request = Request::create('/_qa/rbac-mutation', 'POST');
            $session = new Session(new MockArraySessionStorage());
            $request->setSession($session);
            $stack->push($request);
            $tokens->setToken(new PostAuthenticationToken($actor, 'main', $actor->getRoles()));
            $state->beginPrimary($session, $actor);
            $lifetime->beginAuthenticatedSession($session);
            if ($mode !== 'primary') $state->complete($session, $actor, $clock->now());
            if ($mode === 'recovery') $session->set(OpsRecoverySessionState::KEY, []);
            if ($mode === 'replacement') $session->set(OpsTotpReplacementSessionState::KEY, []);
        }
        $guard = new OpsMfaFlowGuard(new OpsUserRepository($db), $lifetime, $tokens, $state);
        $mfa = new OpsMfaRequirement($stack, $tokens, $guard, $state);
        $decisions = new AccessDecisionManager([new OpsAuthorizationVoter($stack, $tokens, $mfa, new OpsRbacRepository($db))]);

        return [new OpsRbacMutationService($db, new OpsRbacTransaction($db), $tokens, $decisions, $clock,
            new OpsSecurityAuditWriter($db, $clock)), $mfa, $clock];
    }
}
