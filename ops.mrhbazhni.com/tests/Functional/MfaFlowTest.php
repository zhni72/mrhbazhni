<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Security\Identity\OpsUserRepository;
use App\Security\Mfa\{OpsSchebPersister, OpsTotpRepository, OpsTotpReplayRepository};
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Bundle\FrameworkBundle\{KernelBrowser, Test\WebTestCase};
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Session\{Session, Storage\MockFileSessionStorage};

final class MfaFlowTest extends WebTestCase
{
    private ?Connection $db = null;
    private KernelBrowser $client;
    private MockClock $clock;
    private string $id;
    private string $email;
    private array $previousKeys = [];
    private const PASSWORD = 'Synthetic MFA local passphrase only';

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('OPS_DB_QA_ENABLED') !== '1') self::markTestSkipped('Isolated local database opt-in only.');
        $host = getenv('OPS_DB_QA_HOST'); $url = parse_url((string) getenv('OPS_DATABASE_URL'));
        if (!is_string($host) || !preg_match('/^mrhbazhni-c4b-c1-(mysql|mariadb)-[a-f0-9]+$/D', $host)
            || ($url['host'] ?? '') !== $host || ($url['path'] ?? '') !== '/mrhbazhni_ops_c4b_test'
            || ($url['user'] ?? '') !== 'ops_runtime') throw new \LogicException('Refusing unsafe MFA QA target.');
        foreach (['OPS_MFA_ENCRYPTION_KEY', 'OPS_MFA_REPLAY_KEY'] as $name) {
            $this->previousKeys[$name] = [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];
            $key = base64_encode(random_bytes(32));
            putenv($name.'='.$key); $_ENV[$name] = $_SERVER[$name] = $key;
        }
        $this->client = static::createClient([], ['HTTPS' => 'on', 'HTTP_HOST' => 'ops.example.invalid']);
        $this->client->disableReboot();
        $this->clock = new MockClock('2026-11-06T12:00:00.123456Z');
        static::getContainer()->set('clock', $this->clock);
        static::getContainer()->get('cache.rate_limiter')->clear();
        $this->db = static::getContainer()->get('doctrine.dbal.default_connection');
        self::assertFalse($this->db->isTransactionActive());
        $this->email = 'mfa-'.bin2hex(random_bytes(5)).'@example.invalid';
        $this->db->insert('ops_users', [
            'email' => $this->email, 'email_canonical' => $this->email,
            'password_hash' => password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]),
            'status' => 'ACTIVE', 'display_name' => 'Ephemeral MFA fixture',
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
                foreach (['ops_mfa_recovery_codes', 'ops_mfa_totp_replays', 'ops_mfa_totp'] as $table) {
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

    public function testNaturalEnrollmentAndFreshMfaLogin(): void
    {
        $this->login(); $this->redirect('/mfa/enroll');
        $this->client->request('GET', '/auth/mfa-complete'); self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/_qa/denied'); self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/mfa/enroll'); self::assertResponseIsSuccessful();
        self::assertSame(0, $this->factorCount());
        $this->startPending();
        $row = $this->factor();
        self::assertSame('PENDING', $row['status']);
        $this->client->request('GET', '/mfa/enroll');
        $html = $this->client->getResponse()->getContent();
        $secret = $this->client->getCrawler()->filter('code')->text();
        self::assertStringNotContainsString($secret, $row['secret_ciphertext']);
        self::assertStringContainsString('data:image/svg+xml;base64,', $html);
        self::assertStringNotContainsString('otpauth://', $html);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('<link', $html);
        self::assertSame('no-referrer', $this->client->getResponse()->headers->get('Referrer-Policy'));
        self::assertStringContainsString('no-store', $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertSame($row, $this->factor());
        $this->client->request('GET', '/mfa/enroll'); self::assertSame($row, $this->factor());
        $this->startPending(); self::assertSame($row, $this->factor());
        $csrf = $this->enrollCsrf();
        $this->client->request('POST', '/mfa/enroll/confirm', ['_auth_code' => 'invalid', '_csrf_token' => $csrf]);
        self::assertResponseStatusCodeSame(400); self::assertSame('PENDING', $this->factor()['status']);
        $code = $this->code(); $old = $this->sessionId();
        $this->client->request('POST', '/mfa/enroll/confirm', ['_auth_code' => $code, '_csrf_token' => $csrf]);
        $this->redirect('/login');
        self::assertSame('ACTIVE', $this->factor()['status']);
        self::assertSame('2026-11-06 12:00:00.123456', $this->factor()['confirmed_at']);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_mfa_totp_replays WHERE ops_user_id = ?', [$this->id]));
        self::assertArrayNotHasKey('_ops_mfa', $this->session());
        self::assertArrayNotHasKey('_security_main', $this->session($old));
        self::assertNull($this->lastLogin());
        $this->login(); $this->redirect('/mfa/challenge');
        $csrf = $this->challengeCsrf();
        self::assertInstanceOf(TwoFactorTokenInterface::class, static::getContainer()->get('security.token_storage')->getToken());
        self::assertArrayNotHasKey('_ops_mfa', $this->session());
        $this->check($code, $csrf); $this->redirect('/mfa/challenge');
        self::assertNull($this->lastLogin());
        $this->clock->modify('+30 seconds');
        $old = $this->sessionId(); $lifetime = $this->session()['_ops_lifetime'];
        $this->check($this->code(), $this->challengeCsrf(), ['_target_path' => 'https://attacker.example.invalid/']);
        $this->redirect('/auth/mfa-complete');
        self::assertNotSame($old, $this->sessionId());
        self::assertSame($lifetime['authenticated_at'], $this->session()['_ops_lifetime']['authenticated_at']);
        self::assertSame('2026-11-06 12:00:30.123456', $this->lastLogin());
        self::assertSame(['user_id', 'security_version', 'mfa_completed_at', 'method'], array_keys($this->session()['_ops_mfa']));
        self::assertStringNotContainsString($secret, serialize($this->session()));
        $this->client->followRedirect(); self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main p:not(.brand)', 'Authentification renforcée réussie.');
        $this->client->request('GET', '/_qa/denied'); self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/mfa/enroll'); self::assertResponseStatusCodeSame(403);
        // A fresh primary login must erase the complete marker and consume no OTP.
        $this->login(); $this->redirect('/mfa/challenge');
        self::assertArrayNotHasKey('_ops_mfa', $this->session());
        $this->check($this->code(), $this->challengeCsrf()); $this->redirect('/mfa/challenge');
        self::assertArrayNotHasKey('_ops_mfa', $this->session());
    }

    #[DataProvider('csrfCases')]
    public function testEnrollmentCsrf(?string $csrf, string $path): void
    {
        $this->login(); $this->client->request('GET', '/mfa/enroll');
        $this->client->request('POST', $path, array_filter(['_csrf_token' => $csrf, '_auth_code' => '123456'], static fn($v) => $v !== null));
        self::assertResponseStatusCodeSame(403); self::assertSame(0, $this->factorCount());
    }
    public static function csrfCases(): iterable
    {
        foreach (['/mfa/enroll', '/mfa/enroll/confirm'] as $path) foreach ([null, 'invalid'] as $csrf) yield [$csrf, $path];
    }

    #[DataProvider('challengeInputs')]
    public function testChallengeInvalidInputOrCsrf(string $code, ?string $csrf): void
    {
        $this->active(); $this->login(); $this->challengeCsrf();
        $this->check($code, $csrf === 'valid' ? $this->challengeCsrf() : $csrf);
        $this->redirect('/mfa/challenge');
        self::assertNull($this->lastLogin()); self::assertArrayNotHasKey('_ops_mfa', $this->session());
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_mfa_totp_replays WHERE ops_user_id = ?', [$this->id]));
    }
    public static function challengeInputs(): iterable
    {
        yield ['123456', null]; yield ['123456', 'invalid'];
        yield ['x', 'valid']; yield ['123 456', 'valid']; yield ["１２３４５６", 'valid'];
        yield ["123456\n", 'valid']; yield ["12345\0", 'valid'];
    }

    public function testNativeChallengeThrottlingBlocksTheSixthAttempt(): void
    {
        $this->active(); $this->login(); $csrf = $this->challengeCsrf();
        for ($i = 0; $i < 5; ++$i) { $this->check('invalid', $csrf); $this->redirect('/mfa/challenge'); }
        $this->check($this->code(), $csrf); $this->redirect('/mfa/challenge');
        self::assertNull($this->lastLogin()); self::assertArrayNotHasKey('_ops_mfa', $this->session());
        $this->client->followRedirect(); self::assertSelectorExists('[role="alert"]');
        static::getContainer()->get('cache.rate_limiter')->clear();
        $this->check($this->code(), $this->challengeCsrf()); $this->redirect('/auth/mfa-complete');
    }

    #[DataProvider('revocations')]
    public function testRevocationDuringChallenge(string $column, string|int $value): void
    {
        $this->active(); $this->login(); $csrf = $this->challengeCsrf(); $code = $this->code();
        $this->db->update('ops_users', [$column => $value], ['id' => $this->id]);
        $this->check($code, $csrf);
        self::assertNotSame('/auth/mfa-complete', $this->client->getResponse()->headers->get('Location'));
        self::assertNull($this->lastLogin()); self::assertArrayNotHasKey('_ops_mfa', $this->session());
    }
    public static function revocations(): iterable
    {
        yield ['security_version', 2]; yield ['status', 'SUSPENDED']; yield ['status', 'DISABLED'];
    }

    #[DataProvider('timeoutCases')]
    public function testLifetimeCannotBeExtendedByMfa(bool $active, int $seconds): void
    {
        if ($active) $this->active();
        $this->login(); $this->client->followRedirect();
        $path = $active ? '/mfa/challenge' : '/mfa/enroll';
        $initial = $this->session()['_ops_lifetime'];
        $this->clock->modify('+899 seconds');
        $this->client->request('HEAD', $path);
        self::assertSame($initial, $this->session()['_ops_lifetime']);
        $this->clock->modify('+'.($seconds - 899).' seconds');
        $this->client->request('GET', $path);
        $this->redirect('/login'); self::assertArrayNotHasKey('_ops_mfa', $this->session());
    }
    public static function timeoutCases(): iterable { yield [false, 900]; yield [true, 900]; yield [true, 28800]; }

    public function testLogoutDuringChallengeIsPostCsrfProtected(): void
    {
        $this->active(); $this->login(); $this->challengeCsrf();
        $this->client->request('GET', '/logout'); self::assertResponseStatusCodeSame(405);
        $this->client->request('POST', '/logout'); self::assertResponseStatusCodeSame(403);
        $this->challengeCsrf();
        $csrf = $this->client->getCrawler()->filter('form[action="/logout"] input')->attr('value');
        $this->client->request('POST', '/logout', ['_csrf_token' => $csrf]); $this->redirect('/login');
        self::assertArrayNotHasKey('_security_main', $this->session());
        self::assertArrayNotHasKey('_ops_lifetime', $this->session());
        self::assertArrayNotHasKey('_ops_mfa', $this->session());
    }

    public function testAnonymousMfaRoutesAndMethodsCannotGrantAccess(): void
    {
        foreach (['/mfa/challenge', '/mfa/enroll', '/auth/mfa-complete'] as $path) {
            $this->client->request('GET', $path); $this->redirect('/login');
        }
        $this->client->request('POST', '/mfa/check', ['_auth_code' => '123456']);
        self::assertContains($this->client->getResponse()->getStatusCode(), [302, 403]);
        $this->client->request('GET', '/mfa/check'); self::assertResponseStatusCodeSame(405);
        self::assertSame(0, $this->factorCount());
    }

    public function testReplayInfrastructureFailureThroughHttpFailsClosed(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('isAutoCommit')->willReturn(true);
        $connection->expects(self::once())->method('executeStatement')->willThrowException(new \RuntimeException('synthetic storage unavailable'));
        static::getContainer()->set(OpsTotpReplayRepository::class, new OpsTotpReplayRepository($connection));
        $this->active(); $this->login(); $csrf = $this->challengeCsrf();
        $this->check($this->code(), $csrf); $this->redirect('/mfa/challenge');
        self::assertNull($this->lastLogin()); self::assertArrayNotHasKey('_ops_mfa', $this->session());
    }

    public function testLastLoginWriteFailureRevokesTheCompleteSession(): void
    {
        $repository = new class($this->db) extends OpsUserRepository {
            public function recordLastLogin(string $id, int $expectedSecurityVersion, \DateTimeImmutable $at): bool { return false; }
        };
        static::getContainer()->set(OpsUserRepository::class, $repository);
        $this->active(); $this->login(); $csrf = $this->challengeCsrf();
        $this->check($this->code(), $csrf);
        self::assertNotSame('/auth/mfa-complete', $this->client->getResponse()->headers->get('Location'));
        self::assertNull($this->lastLogin());
        self::assertArrayNotHasKey('_ops_mfa', $this->session());
        self::assertArrayNotHasKey('_security_main', $this->session());
    }

    public function testActivationFailureConsumesOtpButNeverActivatesOrGrantsMfa(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('executeStatement')->willReturn(0);
        $connection->method('transactional')->willReturnCallback(static fn ($operation) => $operation());
        static::getContainer()->set(OpsSchebPersister::class, new OpsSchebPersister(new OpsTotpRepository($connection), $this->clock,
            $connection, \App\Tests\Fixtures\AuthAuditFixture::service($connection, $this->clock)));
        $this->login(); $this->startPending();
        $code = $this->code();
        $this->client->request('POST', '/mfa/enroll/confirm', ['_auth_code' => $code, '_csrf_token' => $this->enrollCsrf()]);
        self::assertResponseStatusCodeSame(400);
        self::assertSame('PENDING', $this->factor()['status']);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_mfa_totp_replays WHERE ops_user_id = ?', [$this->id]));
        self::assertNull($this->lastLogin()); self::assertArrayNotHasKey('_ops_mfa', $this->session());
        $this->client->request('POST', '/mfa/enroll/confirm', ['_auth_code' => $code, '_csrf_token' => $this->enrollCsrf()]);
        self::assertResponseStatusCodeSame(400); self::assertSame('PENDING', $this->factor()['status']);
    }

    public function testWrongCanonicalCodeDoesNotReachReplayClaim(): void
    {
        $this->active(); $this->login();
        $wrong = $this->code() === '000000' ? '000001' : '000000';
        $this->check($wrong, $this->challengeCsrf()); $this->redirect('/mfa/challenge');
        self::assertNull($this->lastLogin()); self::assertArrayNotHasKey('_ops_mfa', $this->session());
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_mfa_totp_replays WHERE ops_user_id = ?', [$this->id]));
    }

    public function testPrimaryOnlyCannotSubmitChallengeAndActiveFactorCannotBeReplaced(): void
    {
        $this->login();
        $this->client->request('POST', '/mfa/check', ['_auth_code' => '123456']);
        self::assertContains($this->client->getResponse()->getStatusCode(), [302, 403]);
        self::assertArrayNotHasKey('_ops_mfa', $this->session());
        $this->active(); $row = $this->factor();
        $this->client->request('POST', '/mfa/enroll', ['_csrf_token' => 'invalid']);
        self::assertResponseStatusCodeSame(403); self::assertSame($row, $this->factor());
    }

    public function testChallengeDeniesBusinessAndCarriesNoProvisioningMaterial(): void
    {
        $this->active(); $this->login(); $this->redirect('/mfa/challenge');
        $this->challengeCsrf(); $html = $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('JBSWY3DPEHPK3PXP', $html);
        self::assertStringNotContainsString('data:image', $html);
        self::assertStringNotContainsString('otpauth', $html);
        self::assertStringNotContainsString('_trusted', $html);
        self::assertStringNotContainsString('recovery', $html);
        $this->client->request('GET', '/_qa/denied'); $this->redirect('/mfa/challenge');
        self::assertNull($this->lastLogin());
    }

    #[DataProvider('revocations')]
    public function testCompletedSessionMarkerIsRemovedAfterRevocation(string $column, string|int $value): void
    {
        $this->active(); $this->login();
        $this->check($this->code(), $this->challengeCsrf()); $this->redirect('/auth/mfa-complete');
        self::assertArrayHasKey('_ops_mfa', $this->session());
        $this->db->update('ops_users', [$column => $value], ['id' => $this->id]);
        $this->client->request('GET', '/auth/mfa-complete'); $this->redirect('/login');
        self::assertArrayNotHasKey('_ops_mfa', $this->session());
        self::assertArrayNotHasKey('_ops_primary_mfa', $this->session());
    }

    public function testCompletedSessionLogoutClearsAllMfaMetadata(): void
    {
        $this->active(); $this->login();
        $this->check($this->code(), $this->challengeCsrf()); $this->redirect('/auth/mfa-complete');
        $this->client->request('GET', '/auth/primary');
        $csrf = $this->client->getCrawler()->filter('form[action="/logout"] input')->attr('value');
        $this->client->request('POST', '/logout', ['_csrf_token' => $csrf]); $this->redirect('/login');
        self::assertArrayNotHasKey('_ops_mfa', $this->session());
        self::assertArrayNotHasKey('_ops_primary_mfa', $this->session());
    }

    private function startPending(): void
    {
        $this->client->request('POST', '/mfa/enroll', ['_csrf_token' => $this->enrollCsrf()]);
        $this->redirect('/mfa/enroll');
    }
    private function active(): void
    {
        // Synthetic fixture setup only, not an application activation bypass.
        $repo = static::getContainer()->get('test.ops_totp_repository');
        $cipher = static::getContainer()->get('test.ops_mfa_cipher');
        $encrypted = $cipher->encrypt($this->id, 'JBSWY3DPEHPK3PXP');
        $repo->savePending($this->id, $encrypted, $this->clock->now());
        self::assertTrue($repo->activateVerified($this->id, $encrypted, $this->clock->now()));
    }
    private function code(): string
    {
        $user = static::getContainer()->get(OpsUserRepository::class)->findById($this->id);
        $identity = static::getContainer()->get('test.ops_totp_factory')->forVerification($user);
        return static::getContainer()->get('scheb_two_factor.security.totp_factory')->createTotpForUser($identity)->now();
    }
    private function login(): void
    {
        $this->client->request('GET', '/login');
        $csrf = $this->client->getCrawler()->filter('input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', '/login', ['email' => $this->email, 'password' => self::PASSWORD, '_csrf_token' => $csrf]);
    }
    private function enrollCsrf(): string
    {
        $this->client->request('GET', '/mfa/enroll');
        return $this->client->getCrawler()->filter('form:not([action="/logout"]) input[name="_csrf_token"]')->attr('value');
    }
    private function challengeCsrf(): string
    {
        $this->client->request('GET', '/mfa/challenge'); self::assertResponseIsSuccessful();
        return $this->client->getCrawler()->filter('form[action="/mfa/check"] input[name="_csrf_token"]')->attr('value');
    }
    private function check(string $code, ?string $csrf, array $extra = []): void
    {
        $fields = ['_auth_code' => $code] + $extra;
        if ($csrf !== null) $fields['_csrf_token'] = $csrf;
        $this->client->request('POST', '/mfa/check', $fields);
    }
    private function redirect(string $path): void
    {
        self::assertResponseStatusCodeSame(302);
        self::assertSame($path, parse_url($this->client->getResponse()->headers->get('Location'), PHP_URL_PATH));
    }
    private function factorCount(): int { return (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_mfa_totp WHERE ops_user_id = ?', [$this->id]); }
    private function factor(): array { return $this->db->fetchAssociative('SELECT * FROM ops_mfa_totp WHERE ops_user_id = ?', [$this->id]); }
    private function lastLogin(): mixed { return $this->db->fetchOne('SELECT last_login_at FROM ops_users WHERE id = ?', [$this->id]); }
    private function sessionId(): ?string { return $this->client->getCookieJar()->get('MOCKSESSID')?->getValue(); }
    private function session(?string $id = null): array
    {
        $id ??= $this->sessionId(); if ($id === null) return [];
        $session = new Session(new MockFileSessionStorage(self::$kernel->getCacheDir().'/sessions', 'MOCKSESSID'));
        $session->setId($id); $session->start(); $data = $session->all(); $session->save(); return $data;
    }
}
