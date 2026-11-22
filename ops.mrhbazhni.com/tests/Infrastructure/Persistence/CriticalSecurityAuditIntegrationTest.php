<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Persistence;

use App\Security\Audit\OpsSecurityAuditWriter;
use App\Security\Identity\{OpsEmailCanonicalizer, OpsIdentityBootstrapService, OpsUser, OpsUserRepository};
use App\Security\Password\{LocalOpsPasswordBlocklist, OpsPasswordPolicy, OpsPasswordService};
use App\Tests\Fixtures\{CriticalAuditQaConnection, RbacMutationFixture as Fixture, RecoveryBatchFixture, SecurityAuditFixture};
use Doctrine\DBAL\{Connection, DriverManager, Tools\DsnParser};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;
use Symfony\Component\Validator\Validation;

final class CriticalSecurityAuditIntegrationTest extends TestCase
{
    private CriticalAuditQaConnection $db;
    private Connection $admin;
    private bool $owned = false;
    private const SECRET = 'QA secret canary A7z! recovery session totp';

    protected function setUp(): void
    {
        if (getenv('OPS_DB_QA_ENABLED') !== '1') self::markTestSkipped('Isolated local QA only.');
        RecoveryBatchFixture::assertIsolated();
        $params = (new DsnParser(['mysql' => 'pdo_mysql']))->parse((string) getenv('OPS_DATABASE_URL'));
        $params['wrapperClass'] = CriticalAuditQaConnection::class;
        $this->db = DriverManager::getConnection($params);
        $this->admin = SecurityAuditFixture::admin();
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_users'));
        self::assertSame([], $this->events());
        self::assertNull($this->db->fetchOne('SELECT consumed_at FROM ops_identity_bootstrap'));
        self::assertNull($this->db->fetchOne('SELECT consumed_at FROM ops_rbac_bootstrap'));
        $this->owned = true;
    }

    protected function tearDown(): void
    {
        if (!$this->owned) return;
        if ($this->db->isTransactionActive()) $this->db->rollBack();
        $this->admin->executeStatement('DELETE FROM ops_security_audit_events');
        $this->db->executeStatement('DELETE FROM ops_user_roles');
        $this->db->executeStatement('DELETE FROM ops_users');
        foreach (['ops_identity_bootstrap', 'ops_rbac_bootstrap'] as $table) {
            $this->db->executeStatement("UPDATE $table SET consumed_at = NULL, consumed_user_id = NULL");
        }
        $this->db->close();
        $this->admin->close();
    }

    private function identityService(): OpsIdentityBootstrapService
    {
        $clock = new MockClock();
        return new OpsIdentityBootstrapService($this->db, new OpsEmailCanonicalizer(Validation::createValidator()),
            new OpsPasswordService(new PasswordHasherFactory([OpsUser::class => ['algorithm' => 'bcrypt', 'cost' => 4]]),
                new OpsPasswordPolicy(new LocalOpsPasswordBlocklist())), $clock, new OpsSecurityAuditWriter($this->db, $clock));
    }

    public function testEffectiveTransitionsHaveOneCanonicalAtomicEventAndNoopHasNone(): void
    {
        $this->identityService()->bootstrap('audit@example.invalid', self::SECRET, self::SECRET.' 9Jk#');
        $actor = (string) $this->db->fetchOne('SELECT id FROM ops_users');
        [$bootstrap] = Fixture::context($this->db);
        $bootstrap->bootstrap();
        $target = $this->user();
        [$service] = Fixture::context($this->db, $this->identity($actor));
        self::assertTrue($service->assignRole($target, 'AUDITOR'));
        self::assertFalse($service->assignRole($target, 'AUDITOR'));
        self::assertCount(3, $this->events());
        self::assertTrue($service->revokeRole($target, 'AUDITOR'));
        self::assertFalse($service->revokeRole($target, 'AUDITOR'));
        self::assertFalse($service->revokeRole($target, 'TEAM_MANAGER'));
        self::assertCount(4, $this->events());
        self::assertTrue($service->assignRole($target, 'AUDITOR'));
        $events = $this->events();
        self::assertSame(['IDENTITY_BOOTSTRAP_SUCCEEDED', 'RBAC_BOOTSTRAP_SUCCEEDED', 'ROLE_ASSIGNED', 'ROLE_REVOKED', 'ROLE_ASSIGNED'],
            array_column($events, 'event_code'));
        self::assertSame(['CLI', 'CLI', 'SYSTEM', 'SYSTEM', 'SYSTEM'], array_column($events, 'source_channel'));
        self::assertSame(['IDENTITY_BOOTSTRAP', 'RBAC_BOOTSTRAP', 'RBAC_MUTATION', 'RBAC_MUTATION', 'RBAC_MUTATION'],
            array_column($events, 'source_component'));
        self::assertSame([true, true, true, true, true], $this->db->auditTransactions);
        self::assertCount(5, array_unique(array_column($events, 'operation_id')));
        self::assertCount(5, array_unique(array_column($events, 'event_id')));
        foreach ($events as $index => $event) {
            self::assertSame('SUCCESS', $event['outcome']);
            self::assertNull($event['reason_code']);
            self::assertSame($index < 2 ? $actor : $target, (string) $event['target_user_id']);
            self::assertSame($index < 2 ? null : $actor, $event['actor_user_id'] === null ? null : (string) $event['actor_user_id']);
            self::assertSame($index === 0 ? null : ($index === 1 ? 1 : $index - 1),
                $event['security_version_before'] === null ? null : (int) $event['security_version_before']);
            self::assertSame($index === 0 ? 1 : ($index === 1 ? 2 : $index), (int) $event['security_version_after']);
        }
        // Binary identifiers are encoded solely for this QA scan, never exported.
        foreach ($events as $event) foreach ($event as $key => $value) {
            if (in_array($key, ['event_id', 'operation_id'], true) || $value === null) continue;
            self::assertStringNotContainsString(self::SECRET, (string) $value);
            self::assertStringNotContainsString('audit@example.invalid', (string) $value);
            self::assertStringNotContainsString((string) $this->db->fetchOne('SELECT password_hash FROM ops_users WHERE id = ?', [$actor]), (string) $value);
        }
    }

    public static function criticalOperations(): iterable
    {
        foreach (['identity', 'bootstrap', 'assign', 'revoke'] as $operation) yield $operation => [$operation];
    }

    #[DataProvider('criticalOperations')]
    public function testAuditFailureRollsBackEveryCriticalMutationThenExplicitNewCallSucceeds(string $operation): void
    {
        [$call, $target, $version] = $this->prepareOperation($operation);
        $this->db->beforeAudit = function () use ($operation, $target, $version): void {
            self::assertTrue($this->db->isTransactionActive());
            self::assertSame($operation === 'identity' ? 1 : $version + 1, $this->version($target));
            if ($operation === 'bootstrap') self::assertNotNull($this->db->fetchOne('SELECT consumed_at FROM ops_rbac_bootstrap'));
            if ($operation === 'identity') self::assertNotNull($this->db->fetchOne('SELECT consumed_at FROM ops_identity_bootstrap'));
        };
        $this->db->failAudit = true;
        $this->refused($call, $operation === 'identity');
        self::assertFalse($this->db->isTransactionActive());
        self::assertSame([], $this->events());
        self::assertSame([true], $this->db->auditTransactions);
        if ($operation === 'identity') {
            self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_users'));
            self::assertNull($this->db->fetchOne('SELECT consumed_at FROM ops_identity_bootstrap'));
        } else {
            self::assertSame($version, $this->version($target));
            if ($operation === 'bootstrap') self::assertNull($this->db->fetchOne('SELECT consumed_at FROM ops_rbac_bootstrap'));
            self::assertSame($operation === 'revoke' ? 1 : 0, (int) $this->db->fetchOne(
                'SELECT COUNT(*) FROM ops_user_roles WHERE user_id = ? AND revoked_at IS NULL', [$target]));
        }
        $this->db->failAudit = false;
        $this->db->beforeAudit = null;
        $call();
        self::assertCount(1, $this->events());
        self::assertSame('SUCCESS', $this->events()[0]['outcome']);
        self::assertSame([true, true], $this->db->auditTransactions);
    }

    #[DataProvider('criticalOperations')]
    public function testLostCommitAcknowledgementNeverReportsSuccessOrRetriesAudit(string $operation): void
    {
        [$call, $target, $version] = $this->prepareOperation($operation);
        $this->db->loseNextCommitAck = true;
        $this->refused($call, $operation === 'identity');
        self::assertCount(1, $this->events());
        self::assertSame([true], $this->db->auditTransactions);
        self::assertSame('SUCCESS', $this->events()[0]['outcome']);
        if ($operation === 'identity') {
            self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_users'));
            self::assertNotNull($this->db->fetchOne('SELECT consumed_at FROM ops_identity_bootstrap'));
        } else {
            self::assertSame($version + 1, $this->version($target));
            if ($operation === 'bootstrap') self::assertNotNull($this->db->fetchOne('SELECT consumed_at FROM ops_rbac_bootstrap'));
            self::assertSame($operation === 'revoke' ? 0 : 1, (int) $this->db->fetchOne(
                'SELECT COUNT(*) FROM ops_user_roles WHERE user_id = ? AND revoked_at IS NULL', [$target]));
        }
    }

    public static function deniedOperations(): iterable
    {
        foreach (['missing', 'invalid_id', 'inactive', 'self', 'unknown_assign', 'unknown_revoke', 'unauthorized_assign', 'unauthorized_revoke', 'last_admin'] as $case) {
            foreach ([false, true] as $failure) yield $case.($failure ? '/audit_failure' : '/persisted') => [$case, $failure];
        }
    }

    #[DataProvider('deniedOperations')]
    public function testDeniedAppendOccursOnceOutsideTransactionAndNeverChangesDenial(string $case, bool $failure): void
    {
        $actor = $this->user();
        $target = $this->user($case === 'inactive' ? 'DISABLED' : 'ACTIVE');
        $this->activate($actor);
        $this->role($actor, 'SECURITY_ADMIN');
        [$service] = Fixture::context($this->db, $this->identity($actor), str_starts_with($case, 'unauthorized') ? 'primary' : 'normal');
        $targetId = match ($case) { 'self', 'last_admin' => $actor, 'missing' => '999999', 'invalid_id' => self::SECRET, default => $target };
        $role = str_starts_with($case, 'unknown') ? self::SECRET : ($case === 'last_admin' ? 'SECURITY_ADMIN' : 'AUDITOR');
        $revoke = in_array($case, ['unknown_revoke', 'unauthorized_revoke', 'last_admin'], true);
        $expectedReason = match ($case) {
            'missing', 'invalid_id' => 'TARGET_NOT_FOUND', 'inactive' => 'TARGET_INACTIVE', 'self' => 'SELF_ASSIGNMENT',
            'unknown_assign', 'unknown_revoke' => 'UNKNOWN_ROLE', 'last_admin' => 'LAST_SECURITY_ADMIN', default => 'ACTOR_NOT_AUTHORIZED',
        };
        $this->db->failAudit = $failure;
        $this->db->beforeAudit = function (): void {
            self::assertFalse($this->db->isTransactionActive());
            self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_user_roles'));
        };
        $this->refused(fn () => $revoke ? $service->revokeRole($targetId, $role) : $service->assignRole($targetId, $role));
        self::assertSame([false], $this->db->auditTransactions);
        self::assertFalse($this->db->isTransactionActive());
        self::assertSame(1, $this->version($actor));
        self::assertSame(1, $this->version($target));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_user_roles WHERE revoked_at IS NULL'));
        $events = $this->events();
        self::assertCount($failure ? 0 : 1, $events);
        if (!$failure) {
            $event = $events[0];
            self::assertSame($case === 'last_admin' ? 'LAST_SECURITY_ADMIN_PROTECTION_TRIGGERED'
                : ($revoke ? 'ROLE_REVOKE_DENIED' : 'ROLE_ASSIGN_DENIED'), $event['event_code']);
            self::assertSame($expectedReason, $event['reason_code']);
            self::assertSame('DENIED', $event['outcome']);
            self::assertSame('SYSTEM', $event['source_channel']);
            self::assertSame('RBAC_MUTATION', $event['source_component']);
            self::assertSame($actor, (string) $event['actor_user_id']);
            self::assertSame($case === 'invalid_id' ? null : $targetId,
                $event['target_user_id'] === null ? null : (string) $event['target_user_id']);
            self::assertSame(str_starts_with($case, 'unknown') ? null : $role, $event['role_code']);
            self::assertNull($event['security_version_before']);
            self::assertNull($event['security_version_after']);
            foreach ($event as $key => $value) {
                if ($value !== null && !in_array($key, ['event_id', 'operation_id'], true)) {
                    self::assertStringNotContainsString(self::SECRET, (string) $value);
                }
            }
        }
    }

    private function prepareOperation(string $operation): array
    {
        if ($operation === 'identity') return [
            fn () => $this->identityService()->bootstrap('atomic@example.invalid', 'Atomic QA', self::SECRET.' Q8!'),
            'new', 0,
        ];
        $actor = $this->user();
        if ($operation === 'bootstrap') {
            $this->db->executeStatement('UPDATE ops_identity_bootstrap SET consumed_at = UTC_TIMESTAMP(6), consumed_user_id = ?', [$actor]);
            [$service] = Fixture::context($this->db);
            return [$service->bootstrap(...), $actor, 1];
        }
        $target = $this->user();
        $this->activate($actor);
        $this->role($actor, 'SECURITY_ADMIN');
        if ($operation === 'revoke') $this->role($target, 'AUDITOR');
        [$service] = Fixture::context($this->db, $this->identity($actor));
        return [fn () => $operation === 'assign' ? $service->assignRole($target, 'AUDITOR') : $service->revokeRole($target, 'AUDITOR'), $target, 1];
    }

    private function events(): array
    {
        return $this->admin->fetchAllAssociative('SELECT * FROM ops_security_audit_events ORDER BY id');
    }

    private function identity(string $id): OpsUser
    {
        return (new OpsUserRepository($this->db))->findById($id);
    }

    private function version(string $id): int
    {
        return (int) ($id === 'new' ? $this->db->fetchOne('SELECT security_version FROM ops_users LIMIT 1')
            : $this->db->fetchOne('SELECT security_version FROM ops_users WHERE id = ?', [$id]));
    }

    private function user(string $status = 'ACTIVE'): string
    {
        $email = bin2hex(random_bytes(12)).'@example.invalid';
        $this->db->insert('ops_users', ['email' => $email, 'email_canonical' => $email, 'display_name' => self::SECRET,
            'password_hash' => self::SECRET, 'status' => $status, 'security_version' => 1,
            'created_at' => Fixture::AT, 'updated_at' => Fixture::AT]);
        return (string) $this->db->lastInsertId();
    }

    private function role(string $id, string $role): void
    {
        $this->db->insert('ops_user_roles', ['user_id' => $id, 'role_code' => $role, 'assigned_at' => Fixture::AT, 'assigned_by' => $id]);
    }

    private function activate(string $actor): void
    {
        foreach (['ops_identity_bootstrap', 'ops_rbac_bootstrap'] as $table) {
            $this->db->executeStatement("UPDATE $table SET consumed_at = UTC_TIMESTAMP(6), consumed_user_id = ?", [$actor]);
        }
    }

    private function refused(\Closure $call, bool $identity = false): void
    {
        try { $call(); self::fail('Expected generic security refusal.'); }
        catch (\RuntimeException $error) {
            self::assertSame($identity ? 'Initial OPS identity bootstrap unavailable.' : 'RBAC operation refused.', $error->getMessage());
            self::assertNull($error->getPrevious());
        }
    }
}
