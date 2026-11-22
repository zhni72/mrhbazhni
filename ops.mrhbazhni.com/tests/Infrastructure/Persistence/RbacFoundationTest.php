<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Persistence;

use App\Security\Identity\{OpsUser, OpsUserRepository};
use App\Security\Mfa\{OpsMfaFlowGuard, OpsMfaRequirement, OpsMfaSessionState, OpsRecoverySessionState, OpsTotpReplacementSessionState};
use App\Security\Rbac\{OpsAuthorizationVoter, OpsPermission, OpsRbacRepository};
use App\Security\Session\OpsSessionLifetimeGuard;
use App\Tests\Fixtures\RecoveryBatchFixture;
use Doctrine\DBAL\{Connection, Exception\DriverException};
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorToken;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\{Request, RequestStack};
use Symfony\Component\HttpFoundation\Session\{Session, Storage\MockArraySessionStorage};
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

final class RbacFoundationTest extends KernelTestCase
{
    private const AT = '2026-11-10 12:00:00.123456';
    private const MATRIX = [
        'SECURITY_ADMIN' => ['DASHBOARD_VIEW', 'IDENTITIES_VIEW', 'IDENTITIES_MANAGE', 'ROLE_ASSIGN'],
        'OPERATIONS_MANAGER' => ['DASHBOARD_VIEW', 'TOURS_VIEW', 'TOURS_MANAGE', 'ORGANIZED_TRIPS_VIEW', 'ORGANIZED_TRIPS_MANAGE', 'RESERVATIONS_VIEW', 'DEPARTURE_TEAM_VIEW'],
        'RESERVATIONS_MANAGER' => ['DASHBOARD_VIEW', 'RESERVATIONS_VIEW', 'RESERVATIONS_MANAGE'],
        'TEAM_MANAGER' => ['DASHBOARD_VIEW', 'ORGANIZED_TRIPS_VIEW', 'GUIDES_VIEW', 'GUIDES_MANAGE', 'OPERATIONAL_STAFF_VIEW', 'OPERATIONAL_STAFF_MANAGE', 'DEPARTURE_TEAM_VIEW', 'DEPARTURE_TEAM_MANAGE'],
        'AUDITOR' => ['DASHBOARD_VIEW', 'TOURS_VIEW', 'ORGANIZED_TRIPS_VIEW', 'RESERVATIONS_VIEW', 'GUIDES_VIEW', 'OPERATIONAL_STAFF_VIEW', 'DEPARTURE_TEAM_VIEW'],
    ];

    private ?Connection $db = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('OPS_DB_QA_ENABLED') !== '1') self::markTestSkipped('Isolated local QA only.');
        RecoveryBatchFixture::assertIsolated();
        self::bootKernel();
        $this->db = self::getContainer()->get('doctrine.dbal.default_connection');
        $this->db->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->db !== null) {
            while ($this->db->isTransactionActive()) $this->db->rollBack();
            $this->db->close();
        }
        parent::tearDown();
    }

    public function testCatalogAndEveryRolePermissionDecision(): void
    {
        $roles = array_keys(self::MATRIX);
        sort($roles, SORT_STRING);
        $permissions = array_values(array_unique(array_merge(...array_values(self::MATRIX))));
        $permissions[] = 'AUDIT_VIEW';
        sort($permissions, SORT_STRING);
        self::assertSame($roles, $this->db->fetchFirstColumn('SELECT code FROM ops_roles ORDER BY code'));
        self::assertSame($permissions, $this->db->fetchFirstColumn('SELECT code FROM ops_permissions ORDER BY code'));
        self::assertSame(29, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_role_permissions'));
        self::assertSame(['initial_ops_rbac'], $this->db->fetchFirstColumn('SELECT bootstrap_key FROM ops_rbac_bootstrap WHERE consumed_at IS NULL AND consumed_user_id IS NULL'));

        foreach (self::MATRIX as $role => $expected) {
            $user = $this->user();
            $this->assign($user, $role);
            [$voter, $token] = $this->context($user);
            foreach ($permissions as $code) {
                $decision = in_array($code, $expected, true) ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED;
                self::assertSame($decision, $voter->vote($token, null, [OpsPermission::from($code)->attribute()]), "$role / $code");
            }
        }
    }

    public function testMfaStateMatrixAndCurrentTokenBinding(): void
    {
        $user = $this->user();
        $this->assign($user, 'AUDITOR');
        foreach (['primary', 'enrollment', 'challenge', 'recovery', 'replacement', 'normal'] as $mode) {
            [$voter, $token, $session, $state, $clock, $tokens] = $this->context($user);
            if ($mode !== 'normal') $state->beginPrimary($session, $user);
            if ($mode === 'enrollment') $session->set('_rbac_qa_enrollment', true);
            if ($mode === 'challenge') {
                $token = new TwoFactorToken($token, null, 'main', ['totp']);
                $tokens->setToken($token);
            }
            if ($mode === 'recovery' || $mode === 'replacement') {
                // A stale normal marker must never override a restricted state.
                $state->complete($session, $user, $clock->now());
                $session->set($mode === 'recovery' ? OpsRecoverySessionState::KEY : OpsTotpReplacementSessionState::KEY, []);
            }
            self::assertSame($mode === 'normal' ? 1 : -1, $voter->vote($token, null, [OpsPermission::DASHBOARD_VIEW->attribute()]), $mode);
        }
        [$voter, $token] = $this->context($user);
        self::assertSame(-1, $voter->vote(clone $token, null, [OpsPermission::DASHBOARD_VIEW->attribute()]));
        self::assertSame(0, $voter->vote($token, null, ['ROLE_OPS_USER']));
        self::assertSame(-1, $voter->vote($token, null, ['OPS_PERMISSION_UNDEFINED']));
        self::assertSame(-1, $voter->vote($token, new \stdClass(), [OpsPermission::DASHBOARD_VIEW->attribute()]));
    }

    public function testNoRoleRevokedAndInactiveUsersAreDenied(): void
    {
        $noRole = $this->user();
        $revoked = $this->user();
        $this->assign($revoked, 'SECURITY_ADMIN', self::AT);
        $suspended = $this->user('SUSPENDED');
        $this->assign($suspended, 'OPERATIONS_MANAGER');
        $disabled = $this->user('DISABLED');
        $this->assign($disabled, 'SECURITY_ADMIN');
        foreach ([$noRole, $revoked, $suspended, $disabled] as $user) {
            [$voter, $token] = $this->context($user);
            foreach (OpsPermission::cases() as $permission) {
                self::assertSame(-1, $voter->vote($token, null, [$permission->attribute()]));
            }
        }

        $active = $this->user();
        $this->assign($active, 'AUDITOR');
        [$voter, $token] = $this->context($active);
        $this->db->update('ops_users', ['status' => 'SUSPENDED'], ['id' => $active->id]);
        self::assertSame(-1, $voter->vote($token, null, [OpsPermission::DASHBOARD_VIEW->attribute()]));
    }

    public function testStorageFailureAndInconsistentDefinitionsFailClosed(): void
    {
        $user = $this->user();
        $this->assign($user, 'SECURITY_ADMIN');
        $broken = $this->createMock(Connection::class);
        $broken->expects(self::once())->method('fetchAllAssociative')->willThrowException(new \RuntimeException());
        [$voter, $token] = $this->context($user, new OpsRbacRepository($broken));
        self::assertSame(-1, $voter->vote($token, null, [OpsPermission::DASHBOARD_VIEW->attribute()]));

        [$voter, $token] = $this->context($user);
        $dashboard = [OpsPermission::DASHBOARD_VIEW->attribute()];
        $this->db->insert('ops_roles', ['code' => 'UNEXPECTED_ROLE']);
        $this->assign($user, 'UNEXPECTED_ROLE');
        self::assertSame(-1, $voter->vote($token, null, $dashboard));
        $this->db->delete('ops_user_roles', ['user_id' => $user->id, 'role_code' => 'UNEXPECTED_ROLE']);

        $this->db->insert('ops_permissions', ['code' => 'UNEXPECTED_PERMISSION']);
        $this->db->insert('ops_role_permissions', ['role_code' => 'SECURITY_ADMIN', 'permission_code' => 'UNEXPECTED_PERMISSION']);
        self::assertSame(-1, $voter->vote($token, null, $dashboard));
        $this->db->delete('ops_role_permissions', ['role_code' => 'SECURITY_ADMIN', 'permission_code' => 'UNEXPECTED_PERMISSION']);

        $this->db->insert('ops_role_permissions', ['role_code' => 'SECURITY_ADMIN', 'permission_code' => 'TOURS_MANAGE']);
        self::assertSame(-1, $voter->vote($token, null, [OpsPermission::TOURS_MANAGE->attribute()]));
        self::assertSame(-1, $voter->vote($token, null, $dashboard));
        $this->db->delete('ops_role_permissions', ['role_code' => 'SECURITY_ADMIN', 'permission_code' => 'TOURS_MANAGE']);
        $this->db->delete('ops_role_permissions', ['role_code' => 'SECURITY_ADMIN', 'permission_code' => 'ROLE_ASSIGN']);
        self::assertSame(-1, $voter->vote($token, null, $dashboard));
    }

    public function testDatabaseRejectsInvalidAssignmentAndDuplicateKeys(): void
    {
        $user = $this->user();
        $this->assign($user, 'AUDITOR');
        foreach ([
            fn () => $this->assign($user, 'AUDITOR'),
            fn () => $this->assign($user, 'NOT_IN_CATALOG'),
            fn () => $this->db->insert('ops_role_permissions', ['role_code' => 'AUDITOR', 'permission_code' => 'DASHBOARD_VIEW']),
            fn () => $this->db->insert('ops_roles', ['code' => 'AUDITOR']),
            fn () => $this->db->insert('ops_permissions', ['code' => 'DASHBOARD_VIEW']),
            fn () => $this->db->insert('ops_rbac_bootstrap', ['bootstrap_key' => 'initial_ops_rbac', 'created_at' => self::AT]),
            fn () => $this->db->insert('ops_rbac_bootstrap', ['bootstrap_key' => 'different_key', 'created_at' => self::AT]),
            fn () => $this->db->update('ops_user_roles', ['revoked_by' => $user->id], ['user_id' => $user->id, 'role_code' => 'AUDITOR']),
        ] as $write) {
            try {
                $write();
                self::fail('Expected database constraint violation.');
            } catch (DriverException) {
                self::addToAssertionCount(1);
            }
        }
    }

    private function user(string $status = 'ACTIVE'): OpsUser
    {
        $email = bin2hex(random_bytes(12)).'@example.invalid';
        $this->db->insert('ops_users', [
            'email' => $email, 'email_canonical' => $email, 'display_name' => 'RBAC QA',
            'password_hash' => 'not-a-login-fixture', 'status' => $status, 'security_version' => 1,
            'created_at' => self::AT, 'updated_at' => self::AT,
        ]);
        return (new OpsUserRepository($this->db))->findById((string) $this->db->lastInsertId());
    }

    private function assign(OpsUser $user, string $role, ?string $revokedAt = null): void
    {
        $this->db->insert('ops_user_roles', [
            'user_id' => $user->id, 'role_code' => $role, 'assigned_at' => self::AT, 'revoked_at' => $revokedAt,
        ]);
    }

    private function context(OpsUser $user, ?OpsRbacRepository $roles = null): array
    {
        $clock = new MockClock('2026-11-10T12:00:00.123456Z');
        $session = new Session(new MockArraySessionStorage());
        $request = Request::create('/mfa/enroll');
        $request->setSession($session);
        $stack = new RequestStack();
        $stack->push($request);
        $state = new OpsMfaSessionState();
        $state->beginPrimary($session, $user);
        if ($user->status->value === 'ACTIVE') $state->complete($session, $user, $clock->now());
        $lifetime = new OpsSessionLifetimeGuard($clock);
        $lifetime->beginAuthenticatedSession($session);
        $token = new PostAuthenticationToken($user, 'main', $user->getRoles());
        $tokens = new TokenStorage();
        $tokens->setToken($token);
        $guard = new OpsMfaFlowGuard(new OpsUserRepository($this->db), $lifetime, $tokens, $state);
        $mfa = new OpsMfaRequirement($stack, $tokens, $guard, $state);
        return [new OpsAuthorizationVoter($stack, $tokens, $mfa, $roles ?? new OpsRbacRepository($this->db)), $token, $session, $state, $clock, $tokens];
    }
}
