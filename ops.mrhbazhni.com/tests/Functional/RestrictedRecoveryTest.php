<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Security\Identity\OpsUserRepository;
use App\Security\Mfa\{OpsMfaRequirement, OpsRecoveryBatchRepository, OpsRecoveryCodeFormat, OpsRecoveryProof, OpsRecoverySessionState};
use App\Tests\Fixtures\{RecoveryBatchFixture, RecoveryHttpFixture, RecoveryQaConnection, RecoveryWorkCounter};
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\{BackupCodeEvents, TwoFactorAuthenticationEvents, TwoFactorAuthenticationEvent, TwoFactorCodeEvent};
use Symfony\Bundle\FrameworkBundle\{KernelBrowser, Test\WebTestCase};
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Session\{Session, Storage\MockFileSessionStorage};

final class RestrictedRecoveryTest extends WebTestCase
{
    private const CODE = '0123456789ABCDEF0123456789ABCDEF';
    private const OTHER = 'FEDCBA9876543210FEDCBA9876543210';
    private const WRONG = 'BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB';
    private const FRESH = 'CCCCCCCCCCCCCCCCCCCCCCCCCCCCCCCC';
    private const IP = '127.0.0.1';
    private ?Connection $db = null;
    private KernelBrowser $client;
    private MockClock $clock;
    private string $id;
    private string $email;
    private array $previousKeys = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('OPS_DB_QA_ENABLED') !== '1') self::markTestSkipped('Isolated recovery QA only.');
        RecoveryBatchFixture::assertIsolated();
        foreach (['OPS_MFA_ENCRYPTION_KEY', 'OPS_MFA_REPLAY_KEY', 'OPS_RECOVERY_LOOKUP_KEY'] as $name) {
            $this->previousKeys[$name] = [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];
            $key = base64_encode(random_bytes(32));
            putenv($name.'='.$key); $_ENV[$name] = $_SERVER[$name] = $key;
        }
        $this->client = static::createClient([], ['HTTPS' => 'on', 'HTTP_HOST' => 'ops.example.invalid', 'REMOTE_ADDR' => self::IP]);
        $this->client->disableReboot();
        $this->clock = new MockClock(RecoveryHttpFixture::NOW);
        static::getContainer()->set('clock', $this->clock);
        static::getContainer()->get('cache.rate_limiter')->clear();
        static::getContainer()->get('cache.ops_recovery_limiter')->clear();
        $this->db = static::getContainer()->get('doctrine.dbal.default_connection');
        $this->email = 'restricted-'.bin2hex(random_bytes(8)).'@example.invalid';
        $this->db->insert('ops_users', [
            'email' => $this->email, 'email_canonical' => $this->email,
            'password_hash' => password_hash(RecoveryHttpFixture::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]),
            'status' => 'ACTIVE', 'display_name' => 'Disposable recovery QA',
            'created_at' => '2026-11-06 12:00:00.123456', 'updated_at' => '2026-11-06 12:00:00.123456',
        ]);
        $this->id = $this->db->lastInsertId();
    }

    protected function tearDown(): void
    {
        if ($this->db !== null) {
            while ($this->db->isTransactionActive()) $this->db->rollBack();
            \App\Tests\Fixtures\AuthAuditFixture::cleanup();
            if (isset($this->id)) {
                foreach (['ops_mfa_recovery_codes', 'ops_mfa_recovery_active_batches', 'ops_mfa_recovery_batches', 'ops_mfa_totp_replays', 'ops_mfa_totp'] as $table) {
                    $this->db->executeStatement('DELETE FROM '.$table.' WHERE ops_user_id = ?', [$this->id]);
                }
                $this->db->delete('ops_users', ['id' => $this->id]);
            }
            $this->db->close();
        }
        parent::tearDown();
        foreach ($this->previousKeys as $name => [$process, $env, $server]) {
            putenv($process === false ? $name : $name.'='.$process);
            if ($env === null) unset($_ENV[$name]); else $_ENV[$name] = $env;
            if ($server === null) unset($_SERVER[$name]); else $_SERVER[$name] = $server;
        }
    }

    public function testInstalledSchebChainCommitsBeforeRestrictedComplete(): void
    {
        $this->activateTotp();
        $batch = $this->seed([self::CODE, self::OTHER]);
        $csrf = RecoveryHttpFixture::prepare($this->client, $this->email);
        $oldId = $this->sessionId();
        $old = $this->session()->all();
        $container = static::getContainer();
        $events = $container->get('event_dispatcher');
        $steps = [];
        $events->addListener(BackupCodeEvents::CHECK, function () use (&$steps): void {
            $steps[] = 'CHECK'; self::assertSame(0, $this->used());
        });
        $events->addListener(BackupCodeEvents::VALID, function (TwoFactorCodeEvent $event) use (&$steps, $batch, $container): void {
            $steps[] = 'VALID';
            $request = $container->get('request_stack')->getMainRequest();
            self::assertSame($batch, $container->get(OpsRecoveryProof::class)->expectedMatch($request, $event->getUser())['batch'] ?? null);
            self::assertSame(0, $this->used());
            self::assertFalse($request->getSession()->has(OpsRecoverySessionState::KEY));
        });
        $events->addListener(TwoFactorAuthenticationEvents::COMPLETE, function (TwoFactorAuthenticationEvent $event) use (&$steps): void {
            $steps[] = 'COMPLETE';
            self::assertSame(1, $this->used());
            self::assertFalse($this->db->isTransactionActive());
            self::assertFalse($event->getRequest()->getSession()->has(OpsRecoverySessionState::KEY));
        }, 2048);
        $events->addListener(TwoFactorAuthenticationEvents::COMPLETE, function (TwoFactorAuthenticationEvent $event) use (&$steps, $container): void {
            $steps[] = 'RESTRICTED';
            self::assertTrue($event->getRequest()->getSession()->has(OpsRecoverySessionState::KEY));
            self::assertFalse($container->get(OpsMfaRequirement::class)->isSatisfied());
        }, 0);

        RecoveryHttpFixture::submit($this->client, OpsRecoveryCodeFormat::display(self::CODE), $csrf);
        self::assertResponseRedirects('/auth/recovery');
        self::assertSame(['CHECK', 'VALID', 'COMPLETE', 'RESTRICTED'], $steps);
        self::assertNotSame($oldId, $this->sessionId());
        self::assertArrayNotHasKey('_security_main', $this->session($oldId)->all());
        $session = $this->session()->all();
        self::assertSame(['user_id' => $this->id, 'security_version' => 1, 'recovery_authenticated_at' => '2026-11-06 12:00:00.123456', 'method' => 'recovery'], $session[OpsRecoverySessionState::KEY]);
        self::assertSame($old['_ops_lifetime'], $session['_ops_lifetime']);
        self::assertArrayNotHasKey('_ops_mfa', $session);
        self::assertStringNotContainsString(self::CODE, serialize($session));
        self::assertSame('ACTIVE', $this->batchStatus($batch));
        self::assertSame($batch, $this->db->fetchOne('SELECT batch_id FROM ops_mfa_recovery_active_batches WHERE ops_user_id = ?', [$this->id]));
        $this->assertNoNormalLogin();
        $this->client->request('GET', '/auth/recovery');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Mode de récupération sécurisé actif.');
        self::assertStringNotContainsString(self::CODE, $this->client->getResponse()->getContent());
        self::assertStringContainsString('no-store', $this->client->getResponse()->headers->get('Cache-Control'));
        foreach (['/auth/primary', '/auth/mfa-complete', '/mfa/recovery-codes', '/mfa/enroll', '/_qa/denied'] as $path) {
            $this->client->request('GET', $path); self::assertResponseStatusCodeSame(403);
        }
        foreach (['/mfa/recovery-codes/generate', '/mfa/recovery-codes/regenerate', '/mfa/enroll/confirm'] as $path) {
            $this->client->request('POST', $path); self::assertResponseStatusCodeSame(403);
        }
    }

    public function testFinalCodeExhaustsBatchAndDoesNotGenerateAnother(): void
    {
        $this->activateTotp(); $batch = $this->seed([self::CODE]);
        $this->recover();
        self::assertSame(1, $this->used());
        self::assertSame('EXHAUSTED', $this->batchStatus($batch));
        self::assertFalse($this->db->fetchOne('SELECT batch_id FROM ops_mfa_recovery_active_batches WHERE ops_user_id = ?', [$this->id]));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_mfa_recovery_batches WHERE ops_user_id = ?', [$this->id]));
        $this->assertNoNormalLogin();
    }

    #[DataProvider('badAttempts')]
    public function testGenericRejectionsDoNotConsume(string $kind): void
    {
        $this->activateTotp(); $batch = $this->seed([self::CODE, self::OTHER]);
        $code = match ($kind) {
            'wrong' => self::WRONG,
            'lowercase' => strtolower(self::CODE),
            'space' => self::CODE.' ',
            'unicode' => '０'.substr(self::CODE, 1),
            'separator' => str_replace('-', '.', OpsRecoveryCodeFormat::display(self::CODE)),
            'valid-totp' => $this->totpCode(),
            default => self::CODE,
        };
        $expectedUsed = 0;
        if ($kind === 'consumed') {
            self::assertTrue(static::getContainer()->get('test.ops_recovery_repository')->verifyAndConsume($this->id, self::CODE, $this->clock->now()));
            $expectedUsed = 1;
        }
        if ($kind === 'revoked') {
            $this->revokeBatch($batch);
            $this->seed([self::FRESH]);
        }
        if ($kind === 'historical') {
            self::assertTrue(static::getContainer()->get('test.ops_recovery_repository')->verifyAndConsume($this->id, self::CODE, $this->clock->now()));
            self::assertTrue(static::getContainer()->get('test.ops_recovery_repository')->verifyAndConsume($this->id, self::OTHER, $this->clock->now()));
            $this->seed([self::FRESH]); $expectedUsed = 2;
        }
        $csrf = RecoveryHttpFixture::prepare($this->client, $this->email);
        if ($kind === 'missing-intent') {
            $this->client->request('POST', '/mfa/check', ['_auth_code' => $code, '_csrf_token' => $csrf, '_ops_recovery' => ['method' => 'recovery']]);
        } else {
            $path = $kind === 'query' ? '/mfa/check?_auth_code=not-a-body-field' : '/mfa/check';
            RecoveryHttpFixture::submit($this->client, $code, match ($kind) {
                'bad-csrf' => 'not-valid', 'missing-csrf' => null, default => $csrf,
            }, [], $path);
        }
        $this->assertRejected();
        self::assertSame($expectedUsed, $this->used());
    }

    public static function badAttempts(): iterable
    {
        foreach (['wrong', 'lowercase', 'space', 'unicode', 'separator', 'valid-totp', 'consumed', 'revoked',
            'historical', 'missing-intent', 'bad-csrf', 'missing-csrf', 'query'] as $kind) yield $kind => [$kind];
    }

    public function testStorageFailureAfterSchebValidCannotComplete(): void
    {
        $this->activateTotp(); $this->seed([self::CODE]); $csrf = RecoveryHttpFixture::prepare($this->client, $this->email);
        $events = static::getContainer()->get('event_dispatcher');
        $validated = $completed = 0;
        $events->addListener(BackupCodeEvents::VALID, static function () use (&$validated): void { ++$validated; });
        $events->addListener(TwoFactorAuthenticationEvents::COMPLETE, static function () use (&$completed): void { ++$completed; });
        $migrator = parse_url((string) getenv('OPS_MIGRATIONS_DATABASE_URL'));
        if (($migrator['host'] ?? null) !== getenv('OPS_DB_QA_HOST') || ($migrator['path'] ?? null) !== '/mrhbazhni_ops_c4b_test'
            || ($migrator['user'] ?? null) !== 'ops_migrator') throw new \LogicException('Unsafe QA trigger target.');
        $ddl = static::getContainer()->get('doctrine.dbal.migrations_connection');
        $ddl->executeStatement("CREATE TRIGGER c2a_qa_fail_consume BEFORE UPDATE ON ops_mfa_recovery_codes
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Synthetic C2A storage failure'");
        try {
            RecoveryHttpFixture::submit($this->client, self::CODE, $csrf);
            $this->assertRejected();
            self::assertSame(1, $validated); self::assertSame(0, $completed);
            self::assertSame(0, $this->used());
            $this->client->request('GET', '/_qa/denied');
            self::assertNotSame(200, $this->client->getResponse()->getStatusCode());
        } finally {
            $ddl->executeStatement('DROP TRIGGER c2a_qa_fail_consume');
            $ddl->close();
        }
    }

    public function testVerifiedBatchCannotBeReplacedBetweenValidAndConsume(): void
    {
        $this->activateTotp(); $batch = $this->seed([self::CODE]);
        $csrf = RecoveryHttpFixture::prepare($this->client, $this->email);
        static::getContainer()->get('event_dispatcher')->addListener(BackupCodeEvents::VALID, function () use ($batch): void {
            $this->revokeBatch($batch);
            $this->seed([self::OTHER]);
        });
        RecoveryHttpFixture::submit($this->client, self::CODE, $csrf);
        $this->assertRejected(); self::assertSame(0, $this->used());
        self::assertSame('REVOKED', $this->batchStatus($batch));
    }

    public function testLostCommitAcknowledgementFailsWithoutGrantingRecovery(): void
    {
        $this->activateTotp(); $this->seed([self::CODE]);
        $csrf = RecoveryHttpFixture::prepare($this->client, $this->email);
        $container = static::getContainer();
        $events = $container->get('event_dispatcher');
        $request = $user = null;
        $completed = 0;
        $events->addListener(BackupCodeEvents::VALID, function (TwoFactorCodeEvent $event) use ($container, &$request, &$user): void {
            $request = $container->get('request_stack')->getMainRequest();
            $user = $event->getUser();
            self::assertInstanceOf(RecoveryQaConnection::class, $this->db);
            $this->db->loseNextCommitAck = true;
        });
        $events->addListener(TwoFactorAuthenticationEvents::COMPLETE, static function () use (&$completed): void { ++$completed; });
        RecoveryHttpFixture::submit($this->client, self::CODE, $csrf);
        self::assertNotNull($request);
        self::assertSame(0, $completed);
        self::assertSame(1, $this->used());
        $proof = $container->get(OpsRecoveryProof::class);
        try {
            $present = $proof->take($request, $user);
        } catch (\LogicException) {
            $present = false;
        }
        self::assertFalse($present);
        $this->assertRejected();
    }

    #[DataProvider('lookupShapes')]
    public function testDiscoveryUsesOneHmacAndOneIndexedQuery(string $shape, int $size, int $used): void
    {
        $this->activateTotp();
        $candidate = self::WRONG;
        $legacy = str_starts_with($shape, 'legacy');
        $batch = null;
        if ($size > 0) {
            $codes = array_map(static fn (int $n): string => sprintf('%032X', $n), range(1, $size));
            $batch = $this->seed($codes, $legacy);
            if ($shape === 'first' || $legacy || $shape === 'historical' || $shape === 'revoked') $candidate = $codes[0];
            if ($shape === 'last') $candidate = $codes[$size - 1];
            if ($shape === 'revoked') $this->revokeBatch($batch);
            for ($i = 0; $i < $used; ++$i) {
                self::assertTrue(static::getContainer()->get('test.ops_recovery_repository')->verifyAndConsume($this->id, $codes[$i], $this->clock->now()));
            }
            if (in_array($shape, ['revoked', 'historical'], true)) $this->seed([self::FRESH]);
        }
        $legacyRows = $legacy ? $this->legacyRows($batch) : [];
        $csrf = RecoveryHttpFixture::prepare($this->client, $this->email);
        $events = static::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(RecoveryQaConnection::class, $this->db);
        $calls = $duration = null;
        $started = 0;
        $events->addListener(BackupCodeEvents::CHECK, function () use (&$started): void {
            $this->db->trackDiscovery = true;
            RecoveryWorkCounter::$hmacCalls = 0;
            $started = hrtime(true);
        }, 2048);
        $finish = function () use (&$calls, &$duration, &$started): void {
            $duration = (hrtime(true) - $started) / 1e6;
            $this->db->trackDiscovery = false;
            $calls = RecoveryWorkCounter::$hmacCalls;
            RecoveryWorkCounter::$hmacCalls = null;
        };
        $events->addListener(BackupCodeEvents::VALID, $finish, 2048);
        $events->addListener(BackupCodeEvents::INVALID, $finish, 2048);
        try {
            RecoveryHttpFixture::submit($this->client, $candidate, $csrf);
        } finally {
            $this->db->trackDiscovery = false;
            RecoveryWorkCounter::$hmacCalls = null;
        }
        self::assertSame(1, $calls);
        self::assertCount(1, $this->db->discoveryQueries);
        self::assertStringContainsString('FORCE INDEX (uniq_ops_recovery_lookup)', $this->db->discoveryQueries[0]);
        self::assertStringNotContainsString('code_hash', $this->db->discoveryQueries[0]);
        if ($shape === 'first' || $shape === 'last') {
            self::assertResponseRedirects('/auth/recovery');
        } else {
            $this->assertRejected();
            self::assertSame($used, $this->used());
        }
        if ($legacy) {
            self::assertCount($size, $legacyRows);
            self::assertSame($legacyRows, $this->legacyRows($batch));
            self::assertSame('ACTIVE', $this->batchStatus($batch));
        }
        if (getenv('OPS_RECOVERY_QA_TIMING') === '1') {
            fwrite(STDERR, sprintf("\nDISCOVERY_MS %s %.3f\n", $shape, $duration));
        }
    }

    public static function lookupShapes(): iterable
    {
        yield 'no active' => ['none', 0, 0];
        yield 'legacy 2' => ['legacy2', 2, 0];
        yield 'legacy >10' => ['legacy12', 12, 0];
        yield 'one left' => ['one', 10, 9];
        yield 'four left' => ['four', 10, 6];
        yield 'full wrong' => ['full', 10, 0];
        yield 'match first' => ['first', 10, 0];
        yield 'match last' => ['last', 10, 0];
        yield 'revoked' => ['revoked', 1, 0];
        yield 'historical' => ['historical', 1, 1];
    }

    private function legacyRows(string $batch): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT code_hash, used_at, lookup_fingerprint, lookup_key_version FROM ops_mfa_recovery_codes WHERE batch_id = ? ORDER BY id', [$batch],
        );
        foreach ($rows as $row) {
            self::assertNull($row['lookup_fingerprint']);
            self::assertNull($row['lookup_key_version']);
        }
        return $rows;
    }

    public function testRecoveryLimitIsIndependentOfNativeLoginAndHasAnIpBound(): void
    {
        $this->activateTotp(); $this->seed([self::CODE]); $csrf = RecoveryHttpFixture::prepare($this->client, $this->email);
        for ($i = 0; $i < 5; ++$i) {
            RecoveryHttpFixture::submit($this->client, self::WRONG, $csrf);
            self::assertResponseRedirects('/mfa/challenge');
        }
        $container = static::getContainer();
        $identity = $container->get('limiter.ops_recovery_identity')->create(hash('sha256', $this->email."\0".self::IP));
        self::assertSame(0, $identity->consume(0)->getRemainingTokens());
        $container->get('cache.rate_limiter')->clear();
        RecoveryHttpFixture::submit($this->client, self::CODE, $csrf);
        $this->assertRejected(); self::assertSame(0, $this->used());
        $identity->reset(); $container->get('cache.rate_limiter')->clear();
        $ip = $container->get('limiter.ops_recovery_ip')->create(hash('sha256', self::IP));
        self::assertTrue($ip->consume(0)->isAccepted());
        $ip->reset(); self::assertTrue($ip->consume(25)->isAccepted());
        RecoveryHttpFixture::submit($this->client, self::CODE, $csrf);
        $this->assertRejected(); self::assertSame(0, $this->used());
    }

    public function testHardAgeBoundaryHasNoRefresh(): void
    {
        $this->activateTotp(); $this->seed([self::CODE]); $this->recover();
        $state = $this->session()->get(OpsRecoverySessionState::KEY);
        $this->clock->modify('+600 seconds');
        $this->client->request('GET', '/auth/recovery'); self::assertResponseIsSuccessful();
        self::assertSame($state, $this->session()->get(OpsRecoverySessionState::KEY));
        $this->clock->modify('+1 microsecond');
        $this->client->request('GET', '/auth/recovery'); self::assertResponseStatusCodeSame(403);
        self::assertSelectorTextContains('[role="alert"]', 'Code incorrect ou vérification indisponible.');
        self::assertArrayNotHasKey('_security_main', $this->session()->all());
    }

    #[DataProvider('revocations')]
    public function testRestrictedSessionRevocation(string $kind): void
    {
        $this->activateTotp(); $this->seed([self::CODE]); $this->recover();
        if ($kind === 'wrong-user' || $kind === 'wrong-version' || $kind === 'normal-marker') {
            $session = $this->session(); $state = $session->get(OpsRecoverySessionState::KEY);
            if ($kind === 'wrong-user') $state['user_id'] = '9999999';
            if ($kind === 'wrong-version') $state['security_version'] = 0;
            if ($kind === 'normal-marker') $session->set('_ops_mfa', ['method' => 'totp']);
            $session->set(OpsRecoverySessionState::KEY, $state); $session->save();
        } elseif ($kind === 'version') {
            $this->db->update('ops_users', ['security_version' => 2], ['id' => $this->id]);
        } else {
            $this->db->update('ops_users', ['status' => $kind], ['id' => $this->id]);
        }
        $this->client->request('GET', '/auth/recovery');
        self::assertContains($this->client->getResponse()->getStatusCode(), [302, 403]);
        self::assertArrayNotHasKey(OpsRecoverySessionState::KEY, $this->session()->all());
    }

    public static function revocations(): iterable
    {
        foreach (['SUSPENDED', 'DISABLED', 'version', 'wrong-user', 'wrong-version', 'normal-marker'] as $kind) yield [$kind];
    }

    public function testAnonymousPrimaryAndNormalTotpCannotUseRecoveryCheckpoint(): void
    {
        $this->client->request('GET', '/auth/recovery'); self::assertResponseRedirects('/login');
        RecoveryHttpFixture::login($this->client, $this->email); self::assertResponseRedirects('/mfa/enroll');
        $this->client->request('GET', '/auth/recovery'); self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/_qa/denied'); self::assertResponseStatusCodeSame(403);
        RecoveryHttpFixture::submit($this->client, self::CODE, 'not-valid');
        self::assertNotSame('/auth/recovery', RecoveryHttpFixture::location($this->client));
        $this->activateTotp(); $csrf = RecoveryHttpFixture::prepare($this->client, $this->email);
        $this->client->request('GET', '/auth/recovery'); self::assertResponseRedirects('/mfa/challenge');
        $this->client->request('POST', '/mfa/check', ['_auth_code' => $this->totpCode(), '_csrf_token' => $csrf]);
        self::assertResponseRedirects('/auth/mfa-complete');
        self::assertSame('totp', $this->session()->get('_ops_mfa')['method']);
        self::assertSame(1, $this->replays());
        $this->client->request('GET', '/auth/recovery'); self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/_qa/denied'); self::assertResponseStatusCodeSame(403);
    }

    public function testLogoutFromIntermediateAndRestrictedStates(): void
    {
        $this->activateTotp(); $this->seed([self::CODE]);
        RecoveryHttpFixture::prepare($this->client, $this->email);
        $this->logout();
        $this->recover();
        $this->client->request('GET', '/auth/recovery'); self::assertResponseIsSuccessful();
        $this->logout();
    }

    public function testTwoRealSchebRequestsCanCompleteRecoveryOnlyOnce(): void
    {
        $this->activateTotp(); $batch = $this->seed([self::CODE]);
        $workers = []; $results = [];
        try {
            foreach (['127.0.0.11', '127.0.0.12'] as $ip) {
                $proc = proc_open([PHP_BINARY, 'tests/Fixtures/recovery_auth_worker.php'], [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
                self::assertIsResource($proc);
                $workers[] = [$proc, $pipes];
                stream_set_timeout($pipes[1], 60);
                fwrite($pipes[0], json_encode(['ip' => $ip, 'email' => $this->email, 'code' => self::CODE], JSON_THROW_ON_ERROR)."\n");
                fflush($pipes[0]);
            }
            foreach ($workers as [, $pipes]) self::assertSame("READY\n", fgets($pipes[1]), 'Both requests must reach Scheb VALID before consumption.');
            foreach ($workers as [, $pipes]) { fwrite($pipes[0], "GO\n"); fflush($pipes[0]); }
            foreach ($workers as [$proc, $pipes]) {
                $results[] = trim((string) fgets($pipes[1]));
                foreach ($pipes as $pipe) fclose($pipe);
                self::assertSame(0, proc_close($proc));
            }
        } finally {
            foreach ($workers as [$proc, $pipes]) {
                if (is_resource($proc)) {
                    proc_terminate($proc);
                    foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
                    proc_close($proc);
                }
            }
        }
        sort($results); self::assertSame(['RECOVERY', 'REJECTED'], $results);
        self::assertSame(1, $this->used()); self::assertSame('EXHAUSTED', $this->batchStatus($batch));
        $this->assertNoNormalLogin();
    }

    private function logout(): void
    {
        $csrf = $this->client->getCrawler()->filter('form[action="/logout"] input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', '/logout', ['_csrf_token' => 'not-valid']); self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/logout', ['_csrf_token' => $csrf]); self::assertResponseRedirects('/login');
        foreach (['_ops_primary_mfa', '_ops_mfa', '_security_main', OpsRecoverySessionState::KEY] as $key) {
            self::assertArrayNotHasKey($key, $this->session()->all());
        }
    }
    private function recover(): void
    {
        $csrf = RecoveryHttpFixture::prepare($this->client, $this->email);
        RecoveryHttpFixture::submit($this->client, self::CODE, $csrf);
        self::assertResponseRedirects('/auth/recovery');
    }
    private function assertRejected(): void
    {
        self::assertResponseRedirects('/mfa/challenge');
        $this->client->followRedirect(); self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[role="alert"]', 'Code incorrect ou vérification indisponible.');
        self::assertArrayNotHasKey(OpsRecoverySessionState::KEY, $this->session()->all());
        self::assertArrayNotHasKey('_ops_mfa', $this->session()->all());
        $this->assertNoNormalLogin();
    }
    private function assertNoNormalLogin(): void
    {
        self::assertNull($this->db->fetchOne('SELECT last_login_at FROM ops_users WHERE id = ?', [$this->id]));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT security_version FROM ops_users WHERE id = ?', [$this->id]));
        self::assertSame(0, $this->replays());
        self::assertSame('ACTIVE', $this->db->fetchOne('SELECT status FROM ops_mfa_totp WHERE ops_user_id = ?', [$this->id]));
    }
    private function replays(): int
    {
        return (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_mfa_totp_replays WHERE ops_user_id = ?', [$this->id]);
    }
    private function activateTotp(): void
    {
        $container = static::getContainer();
        $repo = $container->get('test.ops_totp_repository');
        $sealed = $container->get('test.ops_mfa_cipher')->encrypt($this->id, 'JBSWY3DPEHPK3PXP');
        $repo->savePending($this->id, $sealed, $this->clock->now());
        self::assertTrue($repo->activateVerified($this->id, $sealed, $this->clock->now()));
    }
    private function totpCode(): string
    {
        $container = static::getContainer();
        $user = $container->get(OpsUserRepository::class)->findById($this->id);
        $identity = $container->get('test.ops_totp_factory')->forVerification($user);
        return $container->get('scheb_two_factor.security.totp_factory')->createTotpForUser($identity)->now();
    }
    private function seed(array $codes, bool $legacy = false): string
    {
        $container = static::getContainer();
        $batch = bin2hex(random_bytes(16));
        $lookup = $container->get('test.ops_recovery_lookup');
        $container->get('test.ops_recovery_repository')->saveHashes($this->id, $batch,
            array_map($container->get('test.ops_recovery_hasher')->hash(...), $codes), $this->clock->now(),
            $legacy ? null : array_map(fn (string $code): string => $lookup->fingerprint($this->id, $code), $codes));
        return $batch;
    }
    private function revokeBatch(string $batch): void
    {
        $repo = static::getContainer()->get(OpsRecoveryBatchRepository::class);
        $this->db->transactional(function () use ($repo, $batch): void {
            $repo->lockOwner($this->id);
            $repo->revokeActive($this->id, $batch, $this->clock->now(), 'qa_revocation');
        });
    }
    private function batchStatus(string $batch): string
    {
        return $this->db->fetchOne('SELECT status FROM ops_mfa_recovery_batches WHERE batch_id = ?', [$batch]);
    }
    private function used(): int
    {
        return (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_mfa_recovery_codes WHERE ops_user_id = ? AND used_at IS NOT NULL', [$this->id]);
    }
    private function sessionId(): ?string
    {
        return $this->client->getCookieJar()->get('MOCKSESSID')?->getValue();
    }
    private function session(?string $id = null): Session
    {
        $session = new Session(new MockFileSessionStorage(self::$kernel->getCacheDir().'/sessions', 'MOCKSESSID'));
        $id ??= $this->sessionId();
        if ($id !== null) $session->setId($id);
        $session->start(); $session->save();
        return $session;
    }
}
