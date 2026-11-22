<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\Identity\{OpsUser, OpsUserRepository, OpsUserStatus};
use App\Security\Mfa\{OpsMfaFlowGuard, OpsMfaSecretCipher, OpsMfaSessionState, OpsRecoveryBatchRepository, OpsRecoveryRequirement, OpsRecoverySessionState, OpsTotpCodeInput, OpsTotpEnrollment, OpsTotpReplayFingerprinter, OpsTotpReplayRepository, OpsTotpReplaySubscriber, OpsTotpReplacementRepository, OpsTotpReplacementService, OpsTotpReplacementSessionState, OpsTotpRepository, OpsTotpStatus, OpsTotpVerificationIdentity};
use App\Security\Session\OpsSessionLifetimeGuard;
use Doctrine\DBAL\{Connection, Driver\PDO\MySQL\Driver};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\{TotpAuthenticator, TotpFactory};
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\{Session, Storage\MockArraySessionStorage};
use Symfony\Component\RateLimiter\{RateLimiterFactory, Storage\InMemoryStorage};
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

final class TotpReplacementLifetimeTest extends TestCase
{
    private const SEED = 'KRUGS4ZANFZSAYJA';

    public static function boundaries(): iterable
    {
        foreach (['idle', 'absolute'] as $limit) {
            foreach ([-1, 0, 1] as $offset) {
                yield "$limit at $offset microsecond" => [$limit, $offset];
            }
        }
    }

    #[DataProvider('boundaries')]
    public function testQrRechecksAfterFactorLock(string $limit, int $offset): void
    {
        [$service, $db, $request, $clock] = self::fixture($limit);
        $session = $request->getSession();
        $before = $session->all();
        $decrypts = 0;
        $db->onFactorLock = static fn () => $clock->modify('+'.($offset + 1).' microseconds');
        $read = static function () use ($service, $request, &$decrypts): string {
            return $service->withPendingIdentity($request, static function ($identity) use (&$decrypts): string {
                ++$decrypts;
                return $identity->getTotpAuthenticationConfiguration()->getSecret();
            });
        };
        if ($offset < 0) {
            self::assertSame(self::SEED, $read());
            self::assertSame(1, $decrypts);
            self::assertSame($before, $session->all());
        } else {
            self::assertUnavailable($read);
            self::assertSame(0, $decrypts);
            self::assertSame([], $session->all());
        }
        self::assertSame([], $db->committed);
        self::assertSame(0, $db->replayClaims);
    }

    #[DataProvider('boundaries')]
    public function testNativeTotpAndReplayDoNotBypassFinalBatchLock(string $limit, int $offset): void
    {
        [$service, $db, $request, $clock, $code] = self::fixture($limit);
        $before = $request->getSession()->all();
        $db->onBatchLock = static fn () => $clock->modify('+'.($offset + 1).' microseconds');

        if ($offset < 0) {
            self::assertTrue($service->confirm($request, $code));
            self::assertSame(['promote', 'complete', 'remove-pointer', 'revoke-batch', 'version'], $db->committed);
            self::assertSame($before, $request->getSession()->all());
        } else {
            self::assertUnavailable(fn () => $service->confirm($request, $code));
            self::assertSame([], $db->attempted);
            self::assertSame([], $db->committed);
            self::assertSame('REVOKED', $db->old['status']);
            self::assertSame('PENDING', $db->workflow['status']);
            self::assertSame([], $request->getSession()->all());
        }
        self::assertSame(1, $db->replayClaims);
        self::assertSame(1, $db->batchLocks);
    }

    public function testStartRejectsExpiryAfterFactorLockWithoutWriting(): void
    {
        [$service, $db, $request, $clock] = self::fixture('idle', start: true);
        $db->onFactorLock = static fn () => $clock->modify('+2 microseconds');
        self::assertUnavailable(fn () => $service->start($request));
        self::assertSame([], $db->attempted);
        self::assertSame([], $db->committed);
        self::assertSame([], $request->getSession()->all());
    }

    public function testStartRollsBackIfPrimaryExpiresDuringQuarantineWrites(): void
    {
        [$service, $db, $request, $clock] = self::fixture('absolute', start: true);
        $db->onVersionWrite = static fn () => $clock->modify('+1 microsecond');
        self::assertUnavailable(fn () => $service->start($request));
        self::assertSame(['quarantine', 'insert-pending', 'version'], $db->attempted);
        self::assertSame([], $db->committed);
        self::assertSame([], $request->getSession()->all());
    }

    public static function workflowOffsets(): iterable
    {
        foreach ([-1, 0, 1] as $offset) yield "$offset microsecond" => [$offset];
    }

    #[DataProvider('boundaries')]
    public function testQrRechecksAfterIdentityReload(string $limit, int $offset): void
    {
        [$service, $db, $request, $clock] = self::fixture($limit);
        $db->onIdentityRead = static function (int $read) use ($clock, $offset): void {
            if ($read === 2) $clock->modify('+'.($offset + 1).' microseconds');
        };
        $decrypts = 0;
        $read = static function () use ($service, $request, &$decrypts): string {
            return $service->withPendingIdentity($request, static function ($identity) use (&$decrypts): string {
                ++$decrypts;
                return $identity->getTotpAuthenticationConfiguration()->getSecret();
            });
        };
        if ($offset < 0) self::assertSame(self::SEED, $read());
        else self::assertUnavailable($read);
        self::assertSame(2, $db->identityReads);
        self::assertSame($offset < 0 ? 1 : 0, $decrypts);
    }

    #[DataProvider('boundaries')]
    public function testConfirmationRechecksAfterFinalIdentityReload(string $limit, int $offset): void
    {
        [$service, $db, $request, $clock, $code] = self::fixture($limit);
        $db->onIdentityRead = static function (int $read) use ($clock, $offset): void {
            if ($read === 4) $clock->modify('+'.($offset + 1).' microseconds');
        };
        if ($offset < 0) self::assertTrue($service->confirm($request, $code));
        else self::assertUnavailable(fn () => $service->confirm($request, $code));
        self::assertSame(4, $db->identityReads);
        self::assertSame(1, $db->replayClaims);
        $expected = $offset < 0 ? ['promote', 'complete', 'remove-pointer', 'revoke-batch', 'version'] : [];
        self::assertSame($expected, $db->attempted);
        self::assertSame($expected, $db->committed);
    }

    public function testQrWithholdsRenderedSecretWhenReadTransactionFinishesAfterExpiry(): void
    {
        [$service, $db, $request, $clock] = self::fixture('idle');
        $db->onCommit = static fn () => $clock->modify('+1 microsecond');
        $renders = 0;
        self::assertUnavailable(static function () use ($service, $request, &$renders): void {
            $service->withPendingIdentity($request, static function ($identity) use (&$renders): string {
                ++$renders;
                return $identity->getTotpAuthenticationConfiguration()->getSecret();
            });
        });
        self::assertSame(1, $renders);
        self::assertSame(2, $db->identityReads);
        self::assertSame([], $request->getSession()->all());
    }

    #[DataProvider('workflowOffsets')]
    public function testRecoveryBoundaryImmediatelyBeforeQuarantineCommit(int $offset): void
    {
        [$service, $db, $request, $clock] = self::fixture('idle', start: true, workflowBoundary: true);
        $session = $request->getSession();
        $lifetime = $session->get('_ops_lifetime');
        $db->onVersionWrite = static fn () => $clock->modify('+'.($offset + 1).' microseconds');
        $writes = ['quarantine', 'insert-pending', 'version'];
        if ($offset <= 0) {
            $service->start($request);
            self::assertSame($writes, $db->committed);
            self::assertSame(3, $session->get(OpsTotpReplacementSessionState::KEY)['security_version']);
        } else {
            self::assertUnavailable(fn () => $service->start($request));
            self::assertSame([], $db->committed);
            self::assertFalse($session->has(OpsTotpReplacementSessionState::KEY));
        }
        self::assertSame($lifetime, $session->get('_ops_lifetime'));
        self::assertSame($writes, $db->attempted);
    }

    #[DataProvider('workflowOffsets')]
    public function testReplacementBoundaryImmediatelyBeforeActivationCommit(int $offset): void
    {
        [$service, $db, $request, $clock, $code] = self::fixture('idle', workflowBoundary: true);
        $before = $request->getSession()->all();
        $db->onVersionWrite = static fn () => $clock->modify('+'.($offset + 1).' microseconds');
        $writes = ['promote', 'complete', 'remove-pointer', 'revoke-batch', 'version'];
        if ($offset <= 0) self::assertTrue($service->confirm($request, $code));
        else self::assertUnavailable(fn () => $service->confirm($request, $code));
        self::assertSame(1, $db->replayClaims);
        self::assertSame($writes, $db->attempted);
        self::assertSame($offset <= 0 ? $writes : [], $db->committed);
        self::assertSame($before, $request->getSession()->all());
    }

    public function testActivationRollsBackIfPrimaryExpiresDuringWrites(): void
    {
        [$service, $db, $request, $clock, $code] = self::fixture('absolute');
        $db->onVersionWrite = static fn () => $clock->modify('+1 microsecond');
        self::assertUnavailable(fn () => $service->confirm($request, $code));
        self::assertSame(['promote', 'complete', 'remove-pointer', 'revoke-batch', 'version'], $db->attempted);
        self::assertSame([], $db->committed);
        self::assertSame([], $request->getSession()->all());
    }

    #[DataProvider('workflowOffsets')]
    public function testAuditIoIsCoveredByFinalRecoveryAuthorization(int $offset): void
    {
        [$service, $db, $request, $clock] = self::fixture('idle', start: true, workflowBoundary: true);
        $before = $request->getSession()->get('_ops_lifetime');
        $db->onAuditWrite = static fn () => $clock->modify('+'.($offset + 1).' microseconds');
        if ($offset <= 0) $service->start($request);
        else self::assertUnavailable(fn () => $service->start($request));
        self::assertSame($offset <= 0 ? 1 : 0, $db->committedAudits);
        self::assertSame($before, $request->getSession()->get('_ops_lifetime'));
    }

    #[DataProvider('workflowOffsets')]
    public function testAuditIoIsCoveredByFinalReplacementLifetime(int $offset): void
    {
        [$service, $db, $request, $clock, $code] = self::fixture('idle', workflowBoundary: true);
        $before = $request->getSession()->all();
        $db->onAuditWrite = static fn () => $clock->modify('+'.($offset + 1).' microseconds');
        if ($offset <= 0) self::assertTrue($service->confirm($request, $code));
        else self::assertUnavailable(fn () => $service->confirm($request, $code));
        self::assertSame($offset <= 0 ? 1 : 0, $db->committedAudits);
        self::assertSame($before, $request->getSession()->all());
    }

    public function testPrimaryExpiryDuringAuditCannotCommitQuarantineOrActivation(): void
    {
        foreach ([true, false] as $start) {
            [$service, $db, $request, $clock, $code] = self::fixture('absolute', start: $start);
            $db->onAuditWrite = static fn () => $clock->modify('+1 microsecond');
            self::assertUnavailable(fn () => $start ? $service->start($request) : $service->confirm($request, $code));
            self::assertSame(0, $db->committedAudits);
            self::assertSame([], $db->committed);
        }
    }

    private static function assertUnavailable(callable $call): void
    {
        try {
            $call();
            self::fail('An expired primary session was allowed.');
        } catch (\RuntimeException $exception) {
            self::assertContains($exception->getMessage(), ['Replacement unavailable.', 'Authentication unavailable.']);
        }
    }

    private static function fixture(string $limit, bool $start = false, bool $workflowBoundary = false): array
    {
        $clock = new MockClock('2026-11-08 12:00:00.000000 UTC');
        $at = $clock->now();
        $lifetime = new OpsSessionLifetimeGuard($clock);
        $session = new Session(new MockArraySessionStorage());
        $lifetime->beginAuthenticatedSession($session);
        if ($limit === 'absolute') {
            $clock->modify('+28750 seconds');
            $session->set('_ops_lifetime', [
                'authenticated_at' => $at->getTimestamp(),
                'last_human_activity_at' => $clock->now()->getTimestamp(),
            ]);
        } else {
            $clock->modify('+850 seconds');
        }
        $markerAt = $clock->now();
        $user = new OpsUser('1', 'qa@example.invalid', 'qa@example.invalid', 'synthetic', OpsUserStatus::ACTIVE, 'QA', 2, $at, $at, null, null);
        $tokens = new TokenStorage();
        $tokens->setToken(new PostAuthenticationToken($user, 'main', $user->getRoles()));
        $primary = new OpsMfaSessionState();
        $primary->beginPrimary($session, $user);
        $replacement = new OpsTotpReplacementSessionState();
        $recoveryState = new OpsRecoverySessionState();
        if ($start) $recoveryState->complete($session, $user, $markerAt);
        else $replacement->begin($session, $user, '17', $markerAt);
        $request = Request::create('/auth/recovery/totp-replacement', 'POST', server: ['REMOTE_ADDR' => '192.0.2.10']);
        $request->setSession($session);
        $cipher = new OpsMfaSecretCipher(base64_encode(str_repeat("\x15", 32)));
        $pending = $cipher->encrypt('1', self::SEED);
        $old = $cipher->encrypt('1', 'JBSWY3DPEHPK3PXP');
        $db = new TotpReplacementLifetimeConnection(
            $start ? false : ['id' => '17', 'old_totp_id' => '5', 'old_confirmed_at' => OpsTotpReplacementRepository::utc($at),
                'status' => 'PENDING', 'secret_ciphertext' => $pending->ciphertext, 'secret_nonce' => $pending->nonce,
                'secret_key_version' => 1, 'security_version' => 2, 'started_at' => OpsTotpReplacementRepository::utc($markerAt),
                'expires_at' => OpsTotpReplacementRepository::utc($markerAt->modify('+600 seconds'))],
            ['id' => '5', 'ops_user_id' => '1', 'status' => $start ? 'ACTIVE' : 'REVOKED',
                'secret_ciphertext' => $old->ciphertext, 'secret_nonce' => $old->nonce, 'secret_key_version' => 1,
                'created_at' => OpsTotpReplacementRepository::utc($at), 'updated_at' => OpsTotpReplacementRepository::utc($markerAt),
                'confirmed_at' => OpsTotpReplacementRepository::utc($at)],
        );
        $users = new class($db, $user) extends OpsUserRepository {
            public function __construct(private readonly TotpReplacementLifetimeConnection $db, private readonly OpsUser $user) { parent::__construct($db); }
            public function findById(string $id): ?OpsUser
            {
                ++$this->db->identityReads;
                ($this->db->onIdentityRead ?? static fn () => null)($this->db->identityReads);
                if ($id !== $this->user->id) return null;
                if (!in_array('version', $this->db->committed, true)) return $this->user;
                $u = $this->user;
                return new OpsUser($id, $u->email, $u->emailCanonical, 'synthetic', $u->status, 'QA', 3, $u->createdAt, $u->createdAt, null, null);
            }
        };
        $guard = new OpsMfaFlowGuard($users, $lifetime, $tokens, $primary);
        $recovery = new OpsRecoveryRequirement($guard, $recoveryState, $tokens, $clock);
        $input = new OpsTotpCodeInput();
        $events = new EventDispatcher();
        $audit = \App\Tests\Fixtures\AuthAuditFixture::service($db, $clock);
        $events->addSubscriber(new OpsTotpReplaySubscriber($input,
            new OpsTotpReplayFingerprinter(base64_encode(str_repeat("\x27", 32)), $input), new OpsTotpReplayRepository($db), $clock, $audit));
        $factory = new TotpFactory('OPS QA', 'OPS QA', [], $clock);
        $limiter = new RateLimiterFactory(['id' => 'replacement-lifetime', 'policy' => 'fixed_window', 'limit' => 25, 'interval' => '15 minutes'], new InMemoryStorage());
        $service = new OpsTotpReplacementService($db, $recovery, $recoveryState, $guard, $primary, $replacement,
            new OpsTotpReplacementRepository($db), new OpsRecoveryBatchRepository($db), new OpsTotpRepository($db),
            $users, $tokens, $cipher, new TotpAuthenticator($factory, $events, 0), $input, $clock, $limiter, $limiter, $audit);
        $identity = new OpsTotpVerificationIdentity($user,
            new OpsTotpEnrollment('17', '1', OpsTotpStatus::PENDING, $pending, $markerAt, $markerAt, null), $cipher);
        $clock->modify($workflowBoundary ? '+599 seconds 999999 microseconds' : '+49 seconds 999999 microseconds');
        if ($workflowBoundary) $lifetime->beginAuthenticatedSession($session);
        return [$service, $db, $request, $clock, $factory->createTotpForUser($identity)->at($clock->now()->getTimestamp())];
    }
}

final class TotpReplacementLifetimeConnection extends Connection
{
    private bool $active = false;
    private array $writes = [];
    public array $attempted = [];
    public array $committed = [];
    public int $replayClaims = 0;
    public int $batchLocks = 0;
    public int $identityReads = 0;
    public ?\Closure $onFactorLock = null;
    public ?\Closure $onBatchLock = null;
    public ?\Closure $onVersionWrite = null;
    public ?\Closure $onIdentityRead = null;
    public ?\Closure $onCommit = null;
    public ?\Closure $onAuditWrite = null;
    private int $pendingAudits = 0;
    public int $committedAudits = 0;

    public function __construct(public readonly array|false $workflow, public readonly array $old)
    {
        parent::__construct([], new Driver());
    }

    public function isTransactionActive(): bool { return $this->active; }
    public function beginTransaction(): void { $this->active = true; }
    public function rollBack(): void { $this->active = false; $this->writes = []; $this->pendingAudits = 0; }
    public function commit(): void
    {
        $this->active = false;
        $this->committed = [...$this->committed, ...$this->writes];
        $this->writes = [];
        $this->committedAudits += $this->pendingAudits;
        $this->pendingAudits = 0;
        ($this->onCommit ?? static fn () => null)();
    }
    public function lastInsertId(): int|string { return '17'; }

    public function fetchAssociative(string $query, array $params = [], array $types = []): array|false
    {
        if (str_contains($query, 'FROM ops_users')) return ['status' => 'ACTIVE', 'security_version' => 2, 'credentials_changed_at' => null];
        if (str_contains($query, 'FROM ops_mfa_totp_replacements')) return $this->workflow;
        if (str_contains($query, 'FROM ops_mfa_totp WHERE')) {
            ($this->onFactorLock ?? static fn () => null)();
            return $this->old;
        }
        if (str_contains($query, 'FROM ops_mfa_recovery_active_batches')) {
            ++$this->batchLocks;
            ($this->onBatchLock ?? static fn () => null)();
            return ['batch_id' => str_repeat('a', 32), 'status' => 'ACTIVE'];
        }
        throw new \LogicException('Unexpected query.');
    }

    public function executeStatement(string $sql, array $params = [], array $types = []): int|string
    {
        if (str_starts_with($sql, 'INSERT INTO ops_security_audit_events') && $this->active) {
            ++$this->pendingAudits;
            ($this->onAuditWrite)?->__invoke();
            return 1;
        }
        if (str_starts_with($sql, 'DELETE FROM ops_mfa_totp_replays') && !$this->active) return 0;
        if (str_starts_with($sql, 'INSERT INTO ops_mfa_totp_replays') && !$this->active) {
            ++$this->replayClaims;
            return 1;
        }
        if (!$this->active) throw new \LogicException('Unexpected non-transactional write.');
        $write = match (true) {
            str_starts_with($sql, "UPDATE ops_mfa_totp SET status = 'ACTIVE'") => 'promote',
            str_starts_with($sql, "UPDATE ops_mfa_totp SET status = 'REVOKED'") => 'quarantine',
            str_starts_with($sql, 'INSERT INTO ops_mfa_totp_replacements') => 'insert-pending',
            str_starts_with($sql, "UPDATE ops_mfa_totp_replacements SET status = 'COMPLETED'") => 'complete',
            str_starts_with($sql, 'DELETE FROM ops_mfa_recovery_active_batches') => 'remove-pointer',
            str_starts_with($sql, 'UPDATE ops_mfa_recovery_batches') => 'revoke-batch',
            str_starts_with($sql, 'UPDATE ops_users SET security_version') => 'version',
            default => throw new \LogicException('Unexpected write.'),
        };
        $this->attempted[] = $this->writes[] = $write;
        if ($write === 'version' && $this->onVersionWrite !== null) ($this->onVersionWrite)();
        return 1;
    }
}
