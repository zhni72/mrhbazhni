<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Security\Identity\OpsUserRepository;
use App\Security\Mfa\{OpsMfaSecretCipher, OpsRecoveryCodeRepository, OpsRecoveryLookupFingerprinter, OpsTotpRepository, OpsTotpVerificationIdentity, OpsTotpEnrollment, OpsTotpStatus};
use App\Tests\Fixtures\{RecoveryBatchFixture, SecurityAuditFixture, RecoveryQaConnection};
use Doctrine\DBAL\{Connection, DriverManager, Tools\DsnParser};
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\{KernelBrowser, Test\WebTestCase};
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Session\{Session, Storage\MockFileSessionStorage};

final class AuthenticationAuditTest extends WebTestCase
{
    private KernelBrowser $client;
    private Connection $db;
    private Connection $admin;
    private MockClock $clock;
    private string $id;
    private string $email;
    private array $keys = [];
    private array $canaries = [];
    private const PASSWORD = 'C4ED private password canary 8Y! only';
    private const SEED = 'JBSWY3DPEHPK3PXP';
    private const SAVED = '0123456789ABCDEF0123456789ABCDEF';
    private const OTHER = 'FEDCBA9876543210FEDCBA9876543210';

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('OPS_DB_QA_ENABLED') !== '1') self::markTestSkipped('Isolated local QA only.');
        RecoveryBatchFixture::assertIsolated();
        foreach (['OPS_MFA_ENCRYPTION_KEY', 'OPS_MFA_REPLAY_KEY', 'OPS_RECOVERY_LOOKUP_KEY'] as $name) {
            $this->keys[$name] = [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];
            $key = base64_encode(random_bytes(32));
            putenv($name.'='.$key); $_ENV[$name] = $_SERVER[$name] = $key;
            $this->canaries[] = $key;
        }
        $this->client = static::createClient(['debug' => false], ['HTTPS' => 'on', 'HTTP_HOST' => 'ops.example.invalid', 'REMOTE_ADDR' => '192.0.2.41']);
        $this->client->disableReboot();
        $this->clock = new MockClock('2026-11-06T12:00:00.123456Z');
        static::getContainer()->set('clock', $this->clock);
        foreach (['cache.rate_limiter', 'cache.ops_recovery_limiter', 'cache.ops_replacement_limiter'] as $pool) {
            if (static::getContainer()->has($pool)) static::getContainer()->get($pool)->clear();
        }
        $params = (new DsnParser(['mysql' => 'pdo_mysql']))->parse((string) getenv('OPS_DATABASE_URL'));
        $params['wrapperClass'] = RecoveryQaConnection::class;
        $this->db = DriverManager::getConnection($params);
        static::getContainer()->set('doctrine.dbal.default_connection', $this->db);
        $this->admin = SecurityAuditFixture::admin();
        self::assertSame([], $this->rows());
        $this->email = 'auth-audit-'.bin2hex(random_bytes(8)).'@example.invalid';
        $hash = password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]);
        $this->canaries = [...$this->canaries, self::PASSWORD, self::SEED, self::SAVED, self::OTHER, $this->email, $hash, 'C4ED storage exception canary'];
        $this->db->insert('ops_users', ['email' => $this->email, 'email_canonical' => $this->email, 'password_hash' => $hash,
            'status' => 'ACTIVE', 'display_name' => 'Disposable auth audit QA', 'security_version' => 1,
            'created_at' => '2026-11-06 12:00:00.123456', 'updated_at' => '2026-11-06 12:00:00.123456']);
        $this->id = (string) $this->db->lastInsertId();
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            while ($this->db->isTransactionActive()) $this->db->rollBack();
            $this->admin->executeStatement('DROP TRIGGER IF EXISTS qa_c4ed_audit_failure');
            $this->admin->executeStatement('DELETE FROM ops_security_audit_events');
            if (isset($this->id)) {
                foreach (['ops_mfa_totp_replacements', 'ops_mfa_recovery_codes', 'ops_mfa_recovery_active_batches',
                    'ops_mfa_recovery_batches', 'ops_mfa_totp_replays', 'ops_mfa_totp'] as $table) {
                    $this->db->executeStatement('DELETE FROM '.$table.' WHERE ops_user_id = ?', [$this->id]);
                }
                $this->db->delete('ops_users', ['id' => $this->id]);
            }
            $this->db->close(); $this->admin->close();
        }
        parent::tearDown();
        foreach ($this->keys as $name => [$process, $env, $server]) {
            putenv($process === false ? $name : $name.'='.$process);
            if ($env === null) unset($_ENV[$name]); else $_ENV[$name] = $env;
            if ($server === null) unset($_SERVER[$name]); else $_SERVER[$name] = $server;
        }
    }

    public function testNaturalEnrollmentPrimaryMfaReplayAndLogoutAreDistinctSecretFreeEvents(): void
    {
        $this->login();
        self::assertResponseRedirects('/mfa/enroll');
        self::assertSame(['LOGIN_PRIMARY_SUCCEEDED'], $this->codes());
        $this->startEnrollment();
        $this->startEnrollment(); // Existing PENDING is a qualified NOOP.
        self::assertSame(['LOGIN_PRIMARY_SUCCEEDED', 'TOTP_ENROLLMENT_STARTED'], $this->codes());
        $csrf = $this->csrf('/mfa/enroll', 'form:not([action="/logout"])');
        $this->client->request('POST', '/mfa/enroll/confirm', ['_csrf_token' => $csrf, '_auth_code' => $this->code()]);
        self::assertResponseRedirects('/login');
        self::assertSame('ACTIVE', $this->factor()['status']);
        self::assertSame(1, $this->countCode('TOTP_ENROLLED'));
        self::assertSame(0, $this->countCode('MFA_SUCCEEDED'));
        $this->clock->modify('+30 seconds');
        $this->login();
        $code = $this->code();
        $this->challenge($code);
        self::assertResponseRedirects('/auth/mfa-complete');
        self::assertSame(1, $this->countCode('MFA_SUCCEEDED'));
        $this->logout();
        self::assertSame(1, $this->countCode('LOGOUT'));
        self::assertArrayNotHasKey('_security_main', $this->session());
        $this->login();
        $this->challenge($code);
        self::assertResponseRedirects('/mfa/challenge');
        self::assertSame(1, $this->countCode('TOTP_REPLAY_REJECTED'));
        self::assertSame(0, $this->countCode('MFA_FAILED'));
        self::assertArrayNotHasKey('_ops_mfa', $this->session());
        $this->scan();
    }

    public function testUnknownAndWrongPasswordHaveTheSameCanonicalFailureAndRateLimitIsExplicit(): void
    {
        $this->login('Wrong password canary 9J!', 'unknown@example.invalid');
        $unknown = $this->rows()[0];
        $this->login('Wrong password canary 9J!');
        $wrong = $this->rows()[1];
        foreach ([$unknown, $wrong] as $row) {
            self::assertSame('LOGIN_FAILED', $row['event_code']);
            self::assertSame('INVALID_CREDENTIALS', $row['reason_code']);
            self::assertNull($row['actor_user_id']); self::assertNull($row['target_user_id']);
        }
        for ($i = 0; $i < 5; ++$i) $this->login('Wrong password canary 9J!');
        $rows = $this->rows();
        self::assertSame('RATE_LIMITED', end($rows)['reason_code']);
        self::assertArrayNotHasKey('_ops_mfa', $this->session());
        $this->scan();
    }

    public function testNormalMfaFailureAndRecoveryFailureUseSeparateCodes(): void
    {
        $this->active(); $this->seedRecovery(); $this->login();
        $wrong = sprintf('%06d', ((int) $this->code() + 1) % 1000000);
        $this->challenge($wrong);
        self::assertSame(1, $this->countCode('MFA_FAILED'));
        self::assertSame(0, $this->countCode('TOTP_REPLAY_REJECTED'));
        $this->recover('BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB');
        self::assertSame(1, $this->countCode('RECOVERY_AUTH_FAILED'));
        self::assertSame(0, $this->countCode('RECOVERY_CODE_CONSUMED'));
        self::assertArrayNotHasKey('_ops_mfa', $this->session());
        self::assertArrayNotHasKey('_ops_recovery', $this->session());
        $this->scan();
    }

    public function testRecoveryGenerationRegenerationAndVersionsAreAtomicAndSecretFree(): void
    {
        $this->normalLogin();
        $codes = $this->generate();
        self::assertCount(10, $codes);
        self::assertSame(1, $this->countCode('RECOVERY_CODES_GENERATED'));
        self::assertSame(1, $this->version());
        $csrf = $this->csrf('/mfa/recovery-codes', 'form');
        $batch = $this->currentBatch();
        $this->client->request('POST', '/mfa/recovery-codes/regenerate',
            ['_csrf_token' => $csrf, '_batch_id' => $batch, '_confirm_regenerate' => '1']);
        self::assertResponseIsSuccessful();
        self::assertSame(2, $this->version());
        self::assertSame('REVOKED', $this->db->fetchOne('SELECT status FROM ops_mfa_recovery_batches WHERE batch_id = ?', [$batch]));
        $row = $this->event('RECOVERY_CODES_REGENERATED');
        self::assertSame(1, (int) $row['security_version_before']);
        self::assertSame(2, (int) $row['security_version_after']);
        $this->canaries = [...$this->canaries, ...$this->client->getCrawler()->filter('code')->each(static fn ($n) => $n->text())];
        self::assertArrayNotHasKey('_security_main', $this->session());
        $this->scan();
    }

    public function testRecoveryConsumptionRestrictedAuthAndReplacementCompleteHaveDistinctAtomicEvents(): void
    {
        $this->restricted();
        self::assertSame(1, $this->countCode('RECOVERY_CODE_CONSUMED'));
        self::assertSame(1, $this->countCode('RECOVERY_AUTH_SUCCEEDED'));
        self::assertSame(0, $this->countCode('MFA_SUCCEEDED'));
        $this->client->request('GET', '/admin/security/rbac'); self::assertResponseStatusCodeSame(403);
        $this->startReplacement();
        self::assertSame('REVOKED', $this->factor()['status']);
        self::assertSame(2, $this->version());
        self::assertSame(1, $this->countCode('TOTP_REPLACEMENT_STARTED'));
        $csrf = $this->csrf('/auth/recovery/totp-replacement', 'form[action="/auth/recovery/totp-replacement/confirm"]');
        $pending = $this->pendingCode();
        $this->client->request('POST', '/auth/recovery/totp-replacement/confirm', ['_csrf_token' => $csrf, '_auth_code' => $pending]);
        self::assertResponseRedirects('/login', 303);
        self::assertSame('ACTIVE', $this->factor()['status']);
        self::assertSame(3, $this->version());
        self::assertSame('COMPLETED', $this->db->fetchOne('SELECT status FROM ops_mfa_totp_replacements WHERE ops_user_id = ?', [$this->id]));
        self::assertSame(0, (int) $this->db->fetchOne("SELECT COUNT(*) FROM ops_mfa_recovery_batches WHERE ops_user_id = ? AND status='ACTIVE'", [$this->id]));
        self::assertSame(1, $this->countCode('TOTP_REPLACED'));
        self::assertArrayNotHasKey('_security_main', $this->session());
        $row = $this->event('TOTP_REPLACED');
        self::assertSame(2, (int) $row['security_version_before']); self::assertSame(3, (int) $row['security_version_after']);
        $this->clock->modify('+30 seconds');
        $this->login(); $this->challenge($this->code());
        self::assertResponseRedirects('/auth/mfa-complete');
        $this->scan();
    }

    public static function criticalFailures(): iterable
    {
        foreach (['TOTP_ENROLLMENT_STARTED', 'TOTP_ENROLLED', 'RECOVERY_CODES_GENERATED', 'RECOVERY_CODES_REGENERATED',
            'RECOVERY_CODE_CONSUMED', 'TOTP_REPLACEMENT_STARTED', 'TOTP_REPLACED'] as $code) yield $code => [$code];
    }

    #[DataProvider('criticalFailures')]
    public function testEveryTierOneAuditFailureRollsBackItsSecurityMutation(string $event): void
    {
        if (str_starts_with($event, 'TOTP_ENROLL')) {
            $this->login();
            if ($event === 'TOTP_ENROLLED') $this->startEnrollment();
        } elseif ($event === 'RECOVERY_CODES_GENERATED' || $event === 'RECOVERY_CODES_REGENERATED') {
            $this->normalLogin();
            if ($event === 'RECOVERY_CODES_REGENERATED') $this->generate();
        } elseif ($event === 'RECOVERY_CODE_CONSUMED') {
            $this->active(); $this->seedRecovery(); $this->login();
        } else {
            $this->restricted();
            if ($event === 'TOTP_REPLACED') $this->startReplacement();
        }
        $version = $this->version();
        $batch = $this->currentBatch();
        $this->admin->executeStatement('DELETE FROM ops_security_audit_events');
        $this->failAudit($event);
        switch ($event) {
            case 'TOTP_ENROLLMENT_STARTED':
                $this->startEnrollment(false);
                self::assertResponseStatusCodeSame(503);
                self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_mfa_totp WHERE ops_user_id = ?', [$this->id]));
                break;
            case 'TOTP_ENROLLED':
                $csrf = $this->csrf('/mfa/enroll', 'form:not([action="/logout"])');
                $this->client->request('POST', '/mfa/enroll/confirm', ['_csrf_token' => $csrf, '_auth_code' => $this->code()]);
                self::assertResponseStatusCodeSame(400);
                self::assertSame('PENDING', $this->factor()['status']);
                self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_mfa_totp_replays WHERE ops_user_id = ?', [$this->id]));
                break;
            case 'RECOVERY_CODES_GENERATED':
                $this->generate(false);
                self::assertResponseStatusCodeSame(503);
                self::assertFalse($this->currentBatch());
                self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_mfa_recovery_codes WHERE ops_user_id = ?', [$this->id]));
                break;
            case 'RECOVERY_CODES_REGENERATED':
                $csrf = $this->csrf('/mfa/recovery-codes', 'form');
                $this->client->request('POST', '/mfa/recovery-codes/regenerate',
                    ['_csrf_token' => $csrf, '_batch_id' => $batch, '_confirm_regenerate' => '1']);
                self::assertResponseStatusCodeSame(503);
                self::assertSame($batch, $this->currentBatch());
                self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_mfa_recovery_batches WHERE ops_user_id = ?', [$this->id]));
                break;
            case 'RECOVERY_CODE_CONSUMED':
                $this->recover(self::SAVED);
                self::assertResponseRedirects('/mfa/challenge');
                self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_mfa_recovery_codes WHERE ops_user_id = ? AND used_at IS NOT NULL', [$this->id]));
                self::assertSame(0, $this->countCode('RECOVERY_AUTH_SUCCEEDED'));
                break;
            case 'TOTP_REPLACEMENT_STARTED':
                $this->startReplacement(false);
                self::assertResponseRedirects('/login', 303);
                self::assertSame('ACTIVE', $this->factor()['status']);
                self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_mfa_totp_replacements WHERE ops_user_id = ?', [$this->id]));
                break;
            case 'TOTP_REPLACED':
                $csrf = $this->csrf('/auth/recovery/totp-replacement', 'form[action="/auth/recovery/totp-replacement/confirm"]');
                $this->client->request('POST', '/auth/recovery/totp-replacement/confirm', ['_csrf_token' => $csrf, '_auth_code' => $this->pendingCode()]);
                self::assertResponseRedirects('/login', 303);
                self::assertSame('REVOKED', $this->factor()['status']);
                self::assertSame('PENDING', $this->db->fetchOne('SELECT status FROM ops_mfa_totp_replacements WHERE ops_user_id = ?', [$this->id]));
                self::assertSame($batch, $this->currentBatch());
                break;
        }
        self::assertSame($version, $this->version());
        self::assertSame(0, $this->countCode($event));
        self::assertFalse($this->db->isTransactionActive());
        $this->scan();
    }

    public static function diagnosticDenials(): iterable
    {
        foreach (['LOGIN_FAILED', 'MFA_FAILED', 'RECOVERY_AUTH_FAILED'] as $code) yield $code => [$code];
    }

    #[DataProvider('diagnosticDenials')]
    public function testTierTwoAuditFailureNeverChangesDenialAndHasSanitizedOperationalDiagnostic(string $code): void
    {
        if ($code !== 'LOGIN_FAILED') { $this->active(); $this->seedRecovery(); $this->login(); }
        $this->admin->executeStatement('DELETE FROM ops_security_audit_events');
        $this->failAudit($code);
        if ($code === 'LOGIN_FAILED') $this->login('Invalid diagnostic password 1J!');
        elseif ($code === 'MFA_FAILED') $this->challenge(sprintf('%06d', ((int) $this->code() + 1) % 1000000));
        else $this->recover('BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB');
        self::assertResponseRedirects($code === 'LOGIN_FAILED' ? '/login' : '/mfa/challenge');
        self::assertArrayNotHasKey('_ops_mfa', $this->session());
        self::assertArrayNotHasKey('_ops_recovery', $this->session());
        self::assertSame(0, $this->countCode($code));
        $this->assertDiagnostic($code);
        $this->scan();
    }

    public function testTierTwoPrimarySuccessAndLogoutAvailabilityAreNotCoupledToDiagnosticStorage(): void
    {
        $this->failAudit('LOGIN_PRIMARY_SUCCEEDED');
        $this->login();
        self::assertResponseRedirects('/mfa/enroll');
        self::assertArrayHasKey('_ops_primary_mfa', $this->session());
        self::assertArrayNotHasKey('_ops_mfa', $this->session());
        self::assertSame(0, $this->countCode('LOGIN_PRIMARY_SUCCEEDED'));
        $this->assertDiagnostic('LOGIN_PRIMARY_SUCCEEDED');
        $this->admin->executeStatement('DROP TRIGGER qa_c4ed_audit_failure');
        $this->failAudit('LOGOUT');
        $this->logout('/auth/primary');
        self::assertResponseRedirects('/login');
        self::assertArrayNotHasKey('_security_main', $this->session());
        self::assertSame(0, $this->countCode('LOGOUT'));
        $this->assertDiagnostic('LOGOUT');
    }

    public static function auditWaitBoundaries(): iterable
    {
        foreach ([true, false] as $start) foreach ([-1, 0, 1] as $offset) yield ($start ? 'quarantine/' : 'activation/').$offset => [$start, $offset];
    }

    #[DataProvider('auditWaitBoundaries')]
    public function testRealSqlAuditWaitCannotBypassFinalSixHundredSecondBoundary(bool $start, int $offset): void
    {
        $this->restricted();
        if (!$start) $this->startReplacement();
        $csrf = $start ? $this->csrf('/auth/recovery', 'form[action="/auth/recovery/totp-replacement/start"]')
            : $this->csrf('/auth/recovery/totp-replacement', 'form[action="/auth/recovery/totp-replacement/confirm"]');
        $this->clock->modify('+599 seconds 999999 microseconds');
        $version = $this->version();
        $this->admin->executeStatement('DELETE FROM ops_security_audit_events');
        $auditWaits = 0;
        $this->db->afterReplacementIo = function (string $sql) use ($offset, &$auditWaits): void {
            if (str_starts_with($sql, 'INSERT INTO ops_security_audit_events')) {
                ++$auditWaits;
                $this->clock->modify('+'.($offset + 1).' microseconds');
            }
        };
        if ($start) {
            $this->client->request('POST', '/auth/recovery/totp-replacement/start', ['_csrf_token' => $csrf, '_device_lost' => '1']);
        } else {
            $this->client->request('POST', '/auth/recovery/totp-replacement/confirm', ['_csrf_token' => $csrf, '_auth_code' => $this->pendingCode()]);
        }
        $this->db->afterReplacementIo = null;
        self::assertSame(1, $auditWaits);
        self::assertSame($version + ($offset <= 0 ? 1 : 0), $this->version());
        self::assertSame($offset <= 0 ? 1 : 0, $this->countCode($start ? 'TOTP_REPLACEMENT_STARTED' : 'TOTP_REPLACED'));
        self::assertSame($start ? ($offset <= 0 ? 'REVOKED' : 'ACTIVE') : ($offset <= 0 ? 'ACTIVE' : 'REVOKED'), $this->factor()['status']);
        if (!$start) self::assertSame($offset <= 0 ? 'COMPLETED' : 'PENDING',
            $this->db->fetchOne('SELECT status FROM ops_mfa_totp_replacements WHERE ops_user_id = ?', [$this->id]));
    }

    public static function replacementPhases(): iterable { yield 'start' => [true]; yield 'final' => [false]; }

    #[DataProvider('replacementPhases')]
    public function testRealSqlAuditWaitCannotOutlivePrimaryAbsoluteSession(bool $start): void
    {
        $this->restricted();
        if (!$start) $this->startReplacement();
        $csrf = $start ? $this->csrf('/auth/recovery', 'form[action="/auth/recovery/totp-replacement/start"]')
            : $this->csrf('/auth/recovery/totp-replacement', 'form[action="/auth/recovery/totp-replacement/confirm"]');
        // The primary lifetime uses integral epoch seconds; reach its boundary during audit, not before the request.
        $this->clock->modify('-'.$this->clock->now()->format('u').' microseconds');
        $session = new Session(new MockFileSessionStorage(self::$kernel->getCacheDir().'/sessions', 'MOCKSESSID'));
        $session->setId($this->client->getCookieJar()->get('MOCKSESSID')->getValue());
        $session->start();
        $session->set('_ops_lifetime', ['authenticated_at' => $this->clock->now()->getTimestamp() - 28750,
            'last_human_activity_at' => $this->clock->now()->getTimestamp()]);
        $session->save();
        $this->clock->modify('+49 seconds 999999 microseconds');
        $version = $this->version();
        $this->admin->executeStatement('DELETE FROM ops_security_audit_events');
        $auditWaits = 0;
        $this->db->afterReplacementIo = function (string $sql) use (&$auditWaits): void {
            if (str_starts_with($sql, 'INSERT INTO ops_security_audit_events')) {
                ++$auditWaits;
                $this->clock->modify('+1 microsecond');
            }
        };
        if ($start) $this->client->request('POST', '/auth/recovery/totp-replacement/start', ['_csrf_token' => $csrf, '_device_lost' => '1']);
        else $this->client->request('POST', '/auth/recovery/totp-replacement/confirm', ['_csrf_token' => $csrf, '_auth_code' => $this->pendingCode()]);
        $this->db->afterReplacementIo = null;
        self::assertSame(1, $auditWaits);
        self::assertResponseRedirects('/login', 303);
        self::assertSame($version, $this->version());
        self::assertSame([], $this->rows());
        self::assertSame($start ? 'ACTIVE' : 'REVOKED', $this->factor()['status']);
    }

    public static function successDiagnostics(): iterable { yield 'normal MFA' => [false]; yield 'restricted recovery' => [true]; }

    #[DataProvider('successDiagnostics')]
    public function testTierTwoCompletionAvailabilityPreservesOnlyTheActuallyVerifiedAuthenticationState(bool $recovery): void
    {
        $this->active(); $this->seedRecovery(); $this->login();
        $event = $recovery ? 'RECOVERY_AUTH_SUCCEEDED' : 'MFA_SUCCEEDED';
        $this->admin->executeStatement('DELETE FROM ops_security_audit_events');
        $this->failAudit($event);
        if ($recovery) $this->recover(self::SAVED);
        else $this->challenge($this->code());
        self::assertResponseRedirects($recovery ? '/auth/recovery' : '/auth/mfa-complete');
        self::assertSame(0, $this->countCode($event));
        $this->assertDiagnostic($event);
        self::assertSame(!$recovery, isset($this->session()['_ops_mfa']));
        if ($recovery) {
            self::assertSame(1, $this->countCode('RECOVERY_CODE_CONSUMED'));
            $this->client->request('GET', '/admin/security/rbac');
            self::assertResponseStatusCodeSame(403);
        }
    }

    private function failAudit(string $event): void
    {
        self::assertNotNull(\App\Security\Audit\OpsAuditEventCode::tryFrom($event));
        $this->admin->executeStatement("CREATE TRIGGER qa_c4ed_audit_failure BEFORE INSERT ON ops_security_audit_events
            FOR EACH ROW BEGIN IF NEW.event_code = '$event' THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='C4ED storage exception canary'; END IF; END");
    }

    private function assertDiagnostic(string $code): void
    {
        $handler = static::getContainer()->get('monolog.handler.ops_security');
        $records = array_filter($handler->getRecords(), static fn ($r) => $r->message === 'ops.durable_audit_unavailable'
            && $r->context === ['event_code' => $code]);
        self::assertCount(1, $records);
    }

    private function login(?string $password = null, ?string $email = null): void
    {
        $csrf = $this->csrf('/login', 'form');
        $this->canaries[] = $password ?? self::PASSWORD;
        $this->client->request('POST', '/login', ['email' => $email ?? $this->email, 'password' => $password ?? self::PASSWORD,
            '_csrf_token' => $csrf, 'source_channel' => 'SYSTEM', 'operation_id' => 'browser-operation-canary']);
    }

    private function csrf(string $path, string $form): string
    {
        if ($id = $this->client->getCookieJar()->get('MOCKSESSID')?->getValue()) $this->canaries[] = $id;
        $this->client->request('GET', $path);
        self::assertResponseIsSuccessful();
        $value = $this->client->getCrawler()->filter($form.' input[name="_csrf_token"]')->first()->attr('value');
        $this->canaries[] = $value;
        return $value;
    }

    private function startEnrollment(bool $success = true): void
    {
        $csrf = $this->csrf('/mfa/enroll', 'form:not([action="/logout"])');
        $this->client->request('POST', '/mfa/enroll', ['_csrf_token' => $csrf]);
        if ($success) self::assertResponseRedirects('/mfa/enroll');
    }

    private function active(): void
    {
        $repo = static::getContainer()->get('test.ops_totp_repository');
        $secret = static::getContainer()->get('test.ops_mfa_cipher')->encrypt($this->id, self::SEED);
        $repo->savePending($this->id, $secret, $this->clock->now());
        self::assertTrue($repo->activateVerified($this->id, $secret, $this->clock->now()));
    }

    private function code(): string
    {
        $user = static::getContainer()->get(OpsUserRepository::class)->findById($this->id);
        $identity = static::getContainer()->get('test.ops_totp_factory')->forVerification($user);
        $this->canaries[] = $identity->getTotpAuthenticationConfiguration()->getSecret();
        $code = static::getContainer()->get('scheb_two_factor.security.totp_factory')->createTotpForUser($identity)->now();
        $this->canaries[] = $code;
        return $code;
    }

    private function pendingCode(): string
    {
        $row = $this->db->fetchAssociative('SELECT * FROM ops_mfa_totp_replacements WHERE ops_user_id = ? ORDER BY id DESC LIMIT 1', [$this->id]);
        $user = static::getContainer()->get(OpsUserRepository::class)->findById($this->id);
        $sealed = new \App\Security\Mfa\OpsEncryptedMfaSecret($row['secret_ciphertext'], $row['secret_nonce'], (int) $row['secret_key_version']);
        $identity = new OpsTotpVerificationIdentity($user, new OpsTotpEnrollment((string) $row['id'], $this->id,
            OpsTotpStatus::PENDING, $sealed, $this->clock->now(), $this->clock->now(), null),
            static::getContainer()->get('test.ops_mfa_cipher'));
        $this->canaries[] = $identity->getTotpAuthenticationConfiguration()->getSecret();
        $code = static::getContainer()->get('scheb_two_factor.security.totp_factory')->createTotpForUser($identity)->now();
        $this->canaries[] = $code;
        return $code;
    }

    private function challenge(string $code): void
    {
        $csrf = $this->csrf('/mfa/challenge', 'form[action="/mfa/check"]:not(#saved-code-form)');
        $this->canaries[] = $code;
        $this->client->request('POST', '/mfa/check', ['_csrf_token' => $csrf, '_auth_code' => $code]);
    }

    private function normalLogin(): void { $this->active(); $this->login(); $this->challenge($this->code()); self::assertResponseRedirects('/auth/mfa-complete'); }

    private function logout(string $path = '/auth/primary'): void
    {
        $csrf = $this->csrf($path, 'form[action="/logout"]');
        $this->client->request('POST', '/logout', ['_csrf_token' => $csrf]);
    }

    private function seedRecovery(): void
    {
        $hasher = static::getContainer()->get('test.ops_recovery_hasher');
        $lookup = static::getContainer()->get('test.ops_recovery_lookup');
        static::getContainer()->get('test.ops_recovery_repository')->saveHashes($this->id, bin2hex(random_bytes(16)),
            [$hasher->hash(self::SAVED), $hasher->hash(self::OTHER)], $this->clock->now(),
            [$lookup->fingerprint($this->id, self::SAVED), $lookup->fingerprint($this->id, self::OTHER)]);
    }

    private function recover(string $code): void
    {
        $csrf = $this->csrf('/mfa/challenge', '#saved-code-form');
        $this->canaries[] = $code;
        $this->client->request('POST', '/mfa/check', ['_ops_factor' => 'saved-code', '_csrf_token' => $csrf, '_auth_code' => $code]);
    }

    private function restricted(): void { $this->active(); $this->seedRecovery(); $this->login(); $this->recover(self::SAVED); self::assertResponseRedirects('/auth/recovery'); }

    private function startReplacement(bool $success = true): void
    {
        $csrf = $this->csrf('/auth/recovery', 'form[action="/auth/recovery/totp-replacement/start"]');
        $this->client->request('POST', '/auth/recovery/totp-replacement/start', ['_csrf_token' => $csrf, '_device_lost' => '1']);
        if ($success) self::assertResponseRedirects('/auth/recovery/totp-replacement', 303);
    }

    private function generate(bool $success = true): array
    {
        $csrf = $this->csrf('/mfa/recovery-codes', 'form');
        $this->client->request('POST', '/mfa/recovery-codes/generate', ['_csrf_token' => $csrf]);
        if (!$success) return [];
        self::assertResponseIsSuccessful();
        $codes = $this->client->getCrawler()->filter('code')->each(static fn ($n) => $n->text());
        $this->canaries = [...$this->canaries, ...$codes];
        return $codes;
    }

    private function rows(): array { return $this->admin->fetchAllAssociative('SELECT * FROM ops_security_audit_events ORDER BY id'); }
    private function codes(): array { return array_column($this->rows(), 'event_code'); }
    private function countCode(string $code): int { return count(array_filter($this->codes(), static fn ($c) => $c === $code)); }
    private function event(string $code): array { $rows = array_values(array_filter($this->rows(), static fn ($r) => $r['event_code'] === $code)); self::assertCount(1, $rows); return $rows[0]; }
    private function version(): int { return (int) $this->db->fetchOne('SELECT security_version FROM ops_users WHERE id = ?', [$this->id]); }
    private function currentBatch(): string|false { return $this->db->fetchOne('SELECT batch_id FROM ops_mfa_recovery_active_batches WHERE ops_user_id = ?', [$this->id]); }
    private function factor(): array { return $this->db->fetchAssociative('SELECT * FROM ops_mfa_totp WHERE ops_user_id = ?', [$this->id]); }

    private function session(): array
    {
        $id = $this->client->getCookieJar()->get('MOCKSESSID')?->getValue();
        if ($id === null) return [];
        $session = new Session(new MockFileSessionStorage(self::$kernel->getCacheDir().'/sessions', 'MOCKSESSID'));
        $session->setId($id); $session->start(); $data = $session->all(); $session->save();
        $this->canaries[] = $id;
        return $data;
    }

    private function scan(): void
    {
        foreach ($this->rows() as $row) {
            self::assertSame('HTTP', $row['source_channel']);
            self::assertNull($row['role_code']);
            foreach ($row as $column => $value) {
                if ($value === null || in_array($column, ['id', 'event_id', 'operation_id'], true)) continue;
                foreach (array_unique($this->canaries) as $secret) if (is_string($secret) && $secret !== '') self::assertStringNotContainsString($secret, (string) $value);
            }
        }
    }
}
