<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Persistence;

use App\Security\Identity\{OpsUser, OpsUserRepository};
use App\Tests\Fixtures\{RbacMutationFixture as Fixture, RecoveryQaConnection};
use App\Tests\Fixtures\SecurityAuditFixture;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RbacMutationTest extends TestCase
{
    private Connection $db;
    private bool $ownsEmptyFixture = false;

    protected function setUp(): void
    {
        if (getenv('OPS_DB_QA_ENABLED') !== '1') self::markTestSkipped('Isolated local QA only.');
        $this->db = Fixture::db();
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_users'));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_user_roles'));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_rbac_bootstrap WHERE consumed_at IS NULL'));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_identity_bootstrap WHERE consumed_at IS NULL'));
        $this->ownsEmptyFixture = true;
        self::assertSame([], $this->auditRows());
    }

    protected function tearDown(): void
    {
        if (!isset($this->db)) return;
        if ($this->db->isTransactionActive()) $this->db->rollBack();
        if ($this->ownsEmptyFixture) {
            $admin = SecurityAuditFixture::admin();
            $admin->executeStatement('DELETE FROM ops_security_audit_events');
            $admin->close();
            $this->db->executeStatement('DELETE FROM ops_user_roles');
            $this->db->executeStatement('DELETE FROM ops_users');
            $this->db->executeStatement('UPDATE ops_rbac_bootstrap SET consumed_at = NULL, consumed_user_id = NULL');
            $this->db->executeStatement('UPDATE ops_identity_bootstrap SET consumed_at = NULL, consumed_user_id = NULL');
        }
        $this->db->close();
    }

    public function testBootstrapRequiresExactOwnershipActiveSoleUserAndNoHistory(): void
    {
        [$service] = Fixture::context($this->db);
        $this->refused($service->bootstrap(...));
        $id = $this->user('SUSPENDED');
        $this->refused($service->bootstrap(...));
        $this->consumeIdentity($id);
        $this->refused($service->bootstrap(...));
        $this->db->update('ops_users', ['status' => 'ACTIVE'], ['id' => $id]);
        $this->db->update('ops_identity_bootstrap', ['consumed_user_id' => '999999'], ['bootstrap_key' => 'initial_ops_identity']);
        $this->refused($service->bootstrap(...));
        $this->db->update('ops_identity_bootstrap', ['consumed_user_id' => $id], ['bootstrap_key' => 'initial_ops_identity']);
        $other = $this->user();
        $this->refused($service->bootstrap(...));
        $this->db->delete('ops_users', ['id' => $other]);
        $this->role($id, 'AUDITOR', Fixture::AT);
        $this->refused($service->bootstrap(...));
        self::assertSame(1, $this->version($id));
        self::assertFalse($this->assignment($id, 'SECURITY_ADMIN'));
        self::assertNull($this->db->fetchOne('SELECT consumed_at FROM ops_rbac_bootstrap'));
        $this->db->delete('ops_user_roles', ['user_id' => $id]);
        $singleton = $this->db->fetchAssociative('SELECT * FROM ops_rbac_bootstrap');
        $this->db->executeStatement('DELETE FROM ops_rbac_bootstrap');
        try {
            $this->refused($service->bootstrap(...));
            self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_rbac_bootstrap'));
        } finally {
            $this->db->insert('ops_rbac_bootstrap', $singleton);
        }
    }

    public function testBootstrapRollbackAndAmbiguousCommitAreNeverReportedAsSuccess(): void
    {
        $id = $this->user();
        $this->consumeIdentity($id);
        /** @var RecoveryQaConnection $faults */
        $faults = Fixture::db(true);
        [$service] = Fixture::context($faults);
        $faults->afterReplacementIo = static function (string $sql): void {
            if (str_starts_with($sql, 'UPDATE ops_rbac_bootstrap SET consumed_at')) throw new \RuntimeException('Injected rollback.');
        };
        $this->refused($service->bootstrap(...));
        self::assertSame(1, $this->version($id));
        self::assertFalse($this->assignment($id, 'SECURITY_ADMIN'));
        self::assertNull($this->db->fetchOne('SELECT consumed_at FROM ops_rbac_bootstrap'));

        $faults->afterReplacementIo = null;
        $faults->loseNextCommitAck = true;
        $this->refused($service->bootstrap(...));
        $this->assertBootstrapApplied($id);
        $this->refused($service->bootstrap(...));
        $this->db->update('ops_user_roles', ['revoked_at' => Fixture::AT], ['user_id' => $id, 'role_code' => 'SECURITY_ADMIN']);
        $this->refused($service->bootstrap(...));
        self::assertSame(2, $this->version($id));
        $faults->close();
    }

    public function testTwoConcurrentCliBootstrapsCommitExactlyOnce(): void
    {
        $id = $this->user();
        $this->consumeIdentity($id);
        $cli = [PHP_BINARY, 'bin/console', 'ops:rbac:bootstrap', '--env=test', '--no-debug', '--no-interaction', '--no-ansi'];
        $out = $this->race([$cli, $cli]);
        $codes = array_column($out, 0);
        sort($codes);
        self::assertSame([0, 1], $codes);
        self::assertSame(1, count(array_filter($out, static fn (array $result): bool => str_contains($result[1], 'Initial OPS SECURITY_ADMIN granted.'))));
        $this->assertBootstrapApplied($id);
    }

    public function testMutationLifecycleAuthorizationAndVersionInvalidation(): void
    {
        $actor = $this->user();
        $target = $this->user();
        $this->activateRbac($actor);
        $this->role($actor, 'SECURITY_ADMIN');
        [$service] = Fixture::context($this->db, $this->identity($actor));
        [, $targetMfa] = Fixture::context($this->db, $this->identity($target));
        self::assertTrue($targetMfa->isSatisfied());
        $this->refused(fn () => $service->assignRole($actor, 'AUDITOR'));
        $this->refused(fn () => $service->assignRole($target, 'SUPER_ADMIN'));
        $this->refused(fn () => $service->assignRole('999999', 'AUDITOR'));
        $this->refused(fn () => $service->revokeRole($actor, 'SECURITY_ADMIN'));

        foreach (['primary', 'recovery', 'replacement'] as $mode) {
            [$restricted] = Fixture::context($this->db, $this->identity($actor), $mode);
            $this->refused(fn () => $restricted->assignRole($target, 'AUDITOR'));
        }
        $this->role($target, 'TEAM_MANAGER');
        [$team] = Fixture::context($this->db, $this->identity($target));
        $this->refused(fn () => $team->assignRole($actor, 'AUDITOR'));
        self::assertTrue($service->assignRole($target, 'AUDITOR'));
        self::assertFalse($targetMfa->isSatisfied());
        self::assertSame(2, $this->version($target));
        $active = $this->assignment($target, 'AUDITOR');
        self::assertSame($actor, (string) $active['assigned_by']);
        self::assertNull($active['revoked_at']);
        self::assertFalse($service->assignRole($target, 'AUDITOR'));
        self::assertSame($active, $this->assignment($target, 'AUDITOR'));

        $this->db->update('ops_users', ['status' => 'SUSPENDED'], ['id' => $target]);
        $this->refused(fn () => $service->assignRole($target, 'GUIDES_MANAGE'));
        $this->refused(fn () => $service->assignRole($target, 'RESERVATIONS_MANAGER'));
        self::assertTrue($service->revokeRole($target, 'AUDITOR'));
        self::assertSame(3, $this->version($target));
        $revoked = $this->assignment($target, 'AUDITOR');
        self::assertSame($actor, (string) $revoked['revoked_by']);
        self::assertNotNull($revoked['revoked_at']);
        self::assertFalse($service->revokeRole($target, 'AUDITOR'));
        self::assertFalse($service->revokeRole($target, 'RESERVATIONS_MANAGER'));
        self::assertSame($revoked, $this->assignment($target, 'AUDITOR'));

        $this->db->update('ops_users', ['status' => 'ACTIVE'], ['id' => $target]);
        self::assertTrue($service->assignRole($target, 'AUDITOR'));
        $reactivated = $this->assignment($target, 'AUDITOR');
        self::assertNull($reactivated['revoked_by']);
        self::assertNull($reactivated['revoked_at']);
        self::assertSame(4, $this->version($target));
        self::assertSame(1, $this->version($actor));

        self::assertTrue($service->assignRole($target, 'SECURITY_ADMIN'));
        [, $actorMfa] = Fixture::context($this->db, $this->identity($actor));
        self::assertTrue($actorMfa->isSatisfied());
        self::assertTrue($service->revokeRole($actor, 'SECURITY_ADMIN'));
        self::assertSame(2, $this->version($actor));
        self::assertFalse($actorMfa->isSatisfied());
        self::assertSame(5, $this->version($target));
        self::assertSame(1, $this->effectiveAdmins());
    }

    public static function racingTransitions(): iterable
    {
        yield 'assign/assign' => ['assign', 'assign', false];
        yield 'revoke/revoke' => ['revoke', 'revoke', true];
        yield 'assign/revoke' => ['assign', 'revoke', false];
    }

    #[DataProvider('racingTransitions')]
    public function testConcurrentTransitionsMatchCommitOrder(string $first, string $second, bool $startsActive): void
    {
        $actor = $this->user();
        $target = $this->user();
        $this->activateRbac($actor);
        $this->role($actor, 'SECURITY_ADMIN');
        if ($startsActive) $this->role($target, 'AUDITOR');
        [$a, $b] = $this->workerResults($this->race([
            $this->worker($first, $actor, $target, 'AUDITOR'),
            $this->worker($second, $actor, $target, 'AUDITOR'),
        ]));
        $row = $this->assignment($target, 'AUDITOR');
        self::assertIsArray($row);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_user_roles WHERE user_id = ?', [$target]));
        self::assertSame($startsActive ? $target : $actor, (string) $row['assigned_by']);
        if ($first === $second) {
            $results = [$a, $b];
            sort($results);
            self::assertSame(['CHANGED', 'NOOP'], $results);
            self::assertSame(2, $this->version($target));
            self::assertSame($first === 'revoke', $row['revoked_at'] !== null);
        } else {
            self::assertSame('CHANGED', $a);
            self::assertContains($b, ['CHANGED', 'NOOP']);
            self::assertSame($b === 'CHANGED' ? 3 : 2, $this->version($target));
            self::assertSame($b === 'CHANGED', $row['revoked_at'] !== null);
        }
        self::assertSame($row['revoked_at'] === null ? null : $actor, $row['revoked_by'] === null ? null : (string) $row['revoked_by']);
        self::assertSame(1, $this->version($actor));
        $events = $this->auditRows();
        $changed = count(array_filter([$a, $b], static fn ($v) => $v === 'CHANGED'));
        self::assertCount($changed, $events);
        foreach ($events as $index => $event) {
            self::assertSame('SUCCESS', $event['outcome']);
            self::assertSame($actor, (string) $event['actor_user_id']);
            self::assertSame($target, (string) $event['target_user_id']);
            self::assertSame('SYSTEM', $event['source_channel']);
            self::assertSame('AUDITOR', $event['role_code']);
            self::assertSame($index + 1, (int) $event['security_version_before']);
            self::assertSame($index + 2, (int) $event['security_version_after']);
            self::assertSame($first === $second ? ($first === 'assign' ? 'ROLE_ASSIGNED' : 'ROLE_REVOKED')
                : ($index === 0 ? 'ROLE_ASSIGNED' : 'ROLE_REVOKED'), $event['event_code']);
        }
    }

    public function testCompetingLastAdminRevocationsNeverLeaveZeroAdmins(): void
    {
        $a = $this->user();
        $b = $this->user();
        $inactive = $this->user('DISABLED');
        $this->activateRbac($a);
        foreach ([$a, $b, $inactive] as $id) $this->role($id, 'SECURITY_ADMIN');
        $result = $this->workerResults($this->race([
            $this->worker('revoke', $a, $b, 'SECURITY_ADMIN'),
            $this->worker('revoke', $b, $a, 'SECURITY_ADMIN'),
        ]));
        sort($result);
        self::assertSame(['CHANGED', 'REFUSED'], $result);
        self::assertSame(1, $this->effectiveAdmins());
        self::assertSame(3, $this->version($a) + $this->version($b));
        $events = $this->auditRows();
        self::assertCount(2, $events);
        self::assertSame(['ROLE_REVOKED', 'LAST_SECURITY_ADMIN_PROTECTION_TRIGGERED'], array_column($events, 'event_code'));
        self::assertSame(['SUCCESS', 'DENIED'], array_column($events, 'outcome'));
        self::assertSame('LAST_SECURITY_ADMIN', $events[1]['reason_code']);
        self::assertNotSame($events[0]['operation_id'], $events[1]['operation_id']);
        $remaining = (string) $this->db->fetchOne("SELECT ur.user_id FROM ops_user_roles ur JOIN ops_users u ON u.id = ur.user_id
            WHERE ur.role_code = 'SECURITY_ADMIN' AND ur.revoked_at IS NULL AND u.status = 'ACTIVE'");
        [$service] = Fixture::context($this->db, $this->identity($remaining));
        $this->refused(fn () => $service->revokeRole($remaining, 'SECURITY_ADMIN'));
    }

    public function testLastAdminDoesNotCountNonCanonicalAssignment(): void
    {
        $actor = $this->user();
        $other = $this->user();
        $this->activateRbac($actor);
        $this->role($actor, 'SECURITY_ADMIN');
        $this->role($other, 'SECURITY_ADMIN ');
        [$service] = Fixture::context($this->db, $this->identity($actor));
        $this->refused(fn () => $service->revokeRole($actor, 'SECURITY_ADMIN'));
        self::assertNull($this->assignment($actor, 'SECURITY_ADMIN')['revoked_at']);
        self::assertSame(1, $this->version($actor));
    }


    public static function staleActorStates(): iterable
    {
        yield 'role removed' => ['role'];
        yield 'actor suspended' => ['status'];
        yield 'actor disabled' => ['disabled'];
        yield 'version changed' => ['version'];
        yield 'session expired' => ['expire'];
    }

    #[DataProvider('staleActorStates')]
    public function testActorLosesAuthorizationWhileWaitingForSharedLock(string $change): void
    {
        $actor = $this->user();
        $admin = $this->user();
        $target = $this->user();
        $this->activateRbac($admin);
        $this->role($admin, 'SECURITY_ADMIN');
        $this->role($actor, 'SECURITY_ADMIN');
        $commands = [$this->worker('assign', $actor, $target, 'AUDITOR', $change === 'expire' ? 'expire' : 'normal')];
        $results = $this->race($commands, function () use ($change, $actor, $admin): void {
            if ($change === 'role') {
                $this->db->update('ops_user_roles', ['revoked_at' => Fixture::AT, 'revoked_by' => $admin],
                    ['user_id' => $actor, 'role_code' => 'SECURITY_ADMIN']);
                // This fixture isolates the permission recheck from the independent version gate.
            } elseif ($change === 'status' || $change === 'disabled') {
                $this->db->update('ops_users', ['status' => $change === 'status' ? 'SUSPENDED' : 'DISABLED'], ['id' => $actor]);
            } elseif ($change === 'version') {
                $this->db->update('ops_users', ['security_version' => 2], ['id' => $actor]);
            }
        });
        self::assertSame(['REFUSED'], $this->workerResults($results));
        self::assertFalse($this->assignment($target, 'AUDITOR'));
        self::assertSame(1, $this->version($target));
        $events = $this->auditRows();
        self::assertCount(1, $events);
        self::assertSame('ROLE_ASSIGN_DENIED', $events[0]['event_code']);
        self::assertSame('ACTOR_NOT_AUTHORIZED', $events[0]['reason_code']);
    }

    private function user(string $status = 'ACTIVE'): string
    {
        $email = bin2hex(random_bytes(12)).'@example.invalid';
        $this->db->insert('ops_users', [
            'email' => $email, 'email_canonical' => $email, 'display_name' => 'RBAC Mutation QA',
            'password_hash' => 'not-a-login-fixture', 'status' => $status, 'security_version' => 1,
            'created_at' => Fixture::AT, 'updated_at' => Fixture::AT,
        ]);
        return (string) $this->db->lastInsertId();
    }

    private function identity(string $id): OpsUser
    {
        return (new OpsUserRepository($this->db))->findById($id);
    }

    private function consumeIdentity(string $id): void
    {
        $this->db->executeStatement('UPDATE ops_identity_bootstrap SET consumed_at = UTC_TIMESTAMP(6), consumed_user_id = ?', [$id]);
    }

    private function activateRbac(string $id): void
    {
        $this->consumeIdentity($id);
        $this->db->executeStatement('UPDATE ops_rbac_bootstrap SET consumed_at = UTC_TIMESTAMP(6), consumed_user_id = ?', [$id]);
    }

    private function role(string $id, string $role, ?string $revokedAt = null): void
    {
        $this->db->insert('ops_user_roles', ['user_id' => $id, 'role_code' => $role, 'assigned_at' => Fixture::AT,
            'assigned_by' => $id, 'revoked_at' => $revokedAt]);
    }

    private function version(string $id): int
    {
        return (int) $this->db->fetchOne('SELECT security_version FROM ops_users WHERE id = ?', [$id]);
    }

    private function assignment(string $id, string $role): array|false
    {
        return $this->db->fetchAssociative('SELECT * FROM ops_user_roles WHERE user_id = ? AND role_code = ?', [$id, $role]);
    }

    private function effectiveAdmins(): int
    {
        return (int) $this->db->fetchOne("SELECT COUNT(*) FROM ops_user_roles ur JOIN ops_users u ON u.id = ur.user_id
            WHERE ur.role_code = 'SECURITY_ADMIN' AND ur.revoked_at IS NULL AND u.status = 'ACTIVE'");
    }

    private function assertBootstrapApplied(string $id): void
    {
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_users'));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_user_roles'));
        self::assertSame(2, $this->version($id));
        $assignment = $this->assignment($id, 'SECURITY_ADMIN');
        self::assertIsArray($assignment);
        self::assertNull($assignment['assigned_by']);
        self::assertNull($assignment['revoked_at']);
        $state = $this->db->fetchAssociative('SELECT consumed_at, consumed_user_id FROM ops_rbac_bootstrap');
        self::assertSame($id, (string) $state['consumed_user_id']);
        self::assertSame($assignment['assigned_at'], $state['consumed_at']);
        $events = $this->auditRows();
        self::assertCount(1, $events);
        self::assertSame('RBAC_BOOTSTRAP_SUCCEEDED', $events[0]['event_code']);
        self::assertSame('CLI', $events[0]['source_channel']);
        self::assertSame($id, (string) $events[0]['target_user_id']);
        self::assertSame(1, (int) $events[0]['security_version_before']);
        self::assertSame(2, (int) $events[0]['security_version_after']);
    }

    private function auditRows(): array
    {
        $admin = SecurityAuditFixture::admin();
        try { return $admin->fetchAllAssociative('SELECT * FROM ops_security_audit_events ORDER BY id'); }
        finally { $admin->close(); }
    }

    private function refused(\Closure $call): void
    {
        try {
            $call();
            self::fail('Expected RBAC refusal.');
        } catch (\RuntimeException $error) {
            self::assertSame('RBAC operation refused.', $error->getMessage());
            self::assertNull($error->getPrevious());
        }
    }

    private function worker(string $operation, string $actor, string $target, string $role, string $mode = 'normal'): array
    {
        return [PHP_BINARY, dirname(__DIR__, 2).'/Fixtures/rbac_mutation_worker.php', $operation, $actor, $target, $role, $mode];
    }

    private function workerResults(array $results): array
    {
        foreach ($results as [$code, $out]) {
            self::assertSame(0, $code);
            self::assertContains($out, ['CHANGED', 'NOOP', 'REFUSED']);
        }
        return array_column($results, 1);
    }

    private function race(array $commands, ?\Closure $beforeRelease = null): array
    {
        $workers = [];
        $results = [];
        $this->db->beginTransaction();
        try {
            $this->db->fetchAllAssociative(Fixture::LOCK_SQL);
            foreach ($commands as $command) {
                $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes);
                if (!is_resource($process)) self::fail('Could not launch isolated QA worker.');
                fclose($pipes[0]);
                stream_set_timeout($pipes[1], 20);
                $workers[] = [$process, $pipes[1]];
            }
            // Same DB account can observe its own sessions. Require actual blocked
            // SQL, not just process creation or a timing guess.
            $deadline = hrtime(true) + 10_000_000_000;
            do {
                $waiting = (int) $this->db->fetchOne(
                    'SELECT COUNT(*) FROM information_schema.PROCESSLIST
                     WHERE DB = DATABASE() AND ID <> CONNECTION_ID() AND INFO = ?',
                    [Fixture::LOCK_SQL],
                );
                if ($waiting === count($workers)) break;
                usleep(20_000);
            } while (hrtime(true) < $deadline);
            self::assertSame(count($workers), $waiting, 'Workers did not wait on the shared RBAC SQL lock.');
            $beforeRelease?->__invoke();
            $this->db->commit();
            foreach ($workers as [$process, $output]) {
                $out = stream_get_contents($output);
                self::assertFalse(stream_get_meta_data($output)['timed_out']);
                fclose($output);
                $results[] = [proc_close($process), trim((string) $out)];
            }
            return $results;
        } finally {
            if ($this->db->isTransactionActive()) $this->db->rollBack();
            foreach ($workers as [$process, $output]) {
                if (is_resource($output)) fclose($output);
                if (is_resource($process)) {
                    proc_terminate($process);
                    proc_close($process);
                }
            }
        }
    }
}
