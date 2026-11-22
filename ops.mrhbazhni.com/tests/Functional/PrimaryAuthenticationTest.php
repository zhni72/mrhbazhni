<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Security\Authentication\OpsLoginAuthenticator;
use Doctrine\DBAL\Connection;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\{KernelBrowser, Test\WebTestCase};
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Session\{Session, Storage\MockFileSessionStorage};

final class PrimaryAuthenticationTest extends WebTestCase
{
    private ?Connection $connection = null;
    private KernelBrowser $client;
    private MockClock $clock;
    private string $userId;
    private const EMAIL = 'primary-qa@example.invalid';
    private const PASSWORD = "Caf\u{e9} synthetic primary passphrase";

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('OPS_DB_QA_ENABLED') !== '1') {
            self::markTestSkipped('Explicit isolated local database opt-in only.');
        }
        $host = getenv('OPS_DB_QA_HOST');
        $url = parse_url((string) getenv('OPS_DATABASE_URL'));
        // Reuse the frozen C4C1 local-only target contract for the full suite.
        if (!is_string($host) || !preg_match('/^mrhbazhni-c4b-c1-(mysql|mariadb)-[a-f0-9]+$/D', $host)
            || ($url['host'] ?? '') !== $host || ($url['path'] ?? '') !== '/mrhbazhni_ops_c4b_test'
            || ($url['user'] ?? '') !== 'ops_runtime') {
            throw new \LogicException('Refusing non-isolated authentication QA target.');
        }
        $this->client = static::createClient([], ['HTTPS' => 'on', 'HTTP_HOST' => 'ops.example.invalid']);
        $this->client->disableReboot();
        $container = static::getContainer();
        $this->clock = new MockClock('2026-11-05T12:00:00.123456Z');
        $container->set('clock', $this->clock);
        $container->get('cache.rate_limiter')->clear();
        $this->connection = $container->get('doctrine.dbal.default_connection');
        $this->connection->beginTransaction();
        $this->connection->insert('ops_users', [
            'email' => self::EMAIL, 'email_canonical' => self::EMAIL,
            'password_hash' => password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]),
            'status' => 'ACTIVE', 'display_name' => 'Rollback-only primary fixture',
            'created_at' => '2026-11-05 12:00:00.123456', 'updated_at' => '2026-11-05 12:00:00.123456',
        ]);
        $this->userId = $this->connection->lastInsertId();
    }

    protected function tearDown(): void
    {
        if ($this->connection !== null) {
            while ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            \App\Tests\Fixtures\AuthAuditFixture::cleanup();
            $this->connection->close();
        }
        parent::tearDown();
    }

    public function testLoginFormAndGetCannotAuthenticate(): void
    {
        $this->client->request('GET', '/login?email='.urlencode(self::EMAIL).'&password=ignored');
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(4, 'form input, form button');
        self::assertSelectorExists('input[name="email"][autocomplete="username"]');
        self::assertSelectorExists('input[name="password"][autocomplete="current-password"]:not([value])');
        self::assertSelectorExists('form[method="post"] input[name="_csrf_token"]');
        self::assertSelectorNotExists('input[name="_target_path"]');
        self::assertStringContainsString('no-store', $this->client->getResponse()->headers->get('Cache-Control'));
        $this->client->request('GET', '/auth/primary');
        $this->assertRedirectPath('/login');
    }

    public function testValidNfcLoginFixedRedirectAndSessionRotation(): void
    {
        $this->client->request('GET', '/_qa/denied');
        $this->assertRedirectPath('/login');
        $this->client->setServerParameter('HTTP_REFERER', 'https://attacker.example.invalid/');
        $csrf = $this->loginCsrf();
        $before = $this->sessionId();
        $this->submit(self::EMAIL, "Cafe\u{301} synthetic primary passphrase", $csrf, [
            '_target_path' => 'https://attacker.example.invalid/',
        ]);
        $this->assertRedirectPath('/mfa/enroll');
        self::assertTrue($before !== $this->sessionId(), 'The authenticated session ID must change.');
        $after = $this->readSession();
        self::assertArrayHasKey('_security_main', $after);
        self::assertArrayHasKey('_ops_lifetime', $after);
        self::assertArrayNotHasKey('_security_main', $this->readSession($before));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT security_version FROM ops_users WHERE id = ?', [$this->userId]));
        self::assertNull($this->connection->fetchOne('SELECT last_login_at FROM ops_users WHERE id = ?', [$this->userId]));
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Authentification renforcée');
        self::assertSelectorTextContains('p', 'Mrhbazhni OPS');
        self::assertSelectorExists('form[action="/logout"][method="post"]');
        self::assertNotContains('ROLE_OPS_MFA_COMPLETE', static::getContainer()->get('security.token_storage')->getToken()->getRoleNames());
    }

    public function testAllAccountFailuresHaveIdenticalPublicBehaviorAndNoWrites(): void
    {
        $hash = $this->connection->fetchOne('SELECT password_hash FROM ops_users WHERE id = ?', [$this->userId]);
        foreach (['unknown', 'wrong', 'SUSPENDED', 'DISABLED'] as $case) {
            $this->connection->executeStatement('UPDATE ops_users SET status = ? WHERE id = ?', [
                in_array($case, ['SUSPENDED', 'DISABLED'], true) ? $case : 'ACTIVE', $this->userId,
            ]);
            $csrf = $this->loginCsrf();
            $this->submit($case === 'unknown' ? 'unknown@example.invalid' : self::EMAIL,
                $case === 'wrong' ? 'Incorrect synthetic passphrase' : self::PASSWORD, $csrf);
            self::assertResponseStatusCodeSame(302);
            $this->assertRedirectPath('/login');
            $this->client->followRedirect();
            self::assertResponseIsSuccessful();
            self::assertSelectorTextSame('[role="alert"]', OpsLoginAuthenticator::FAILURE_MESSAGE);
            self::assertSelectorNotExists('input[name="password"][value]');
            $body = $this->client->getResponse()->getContent();
            foreach (['SUSPENDED', 'DISABLED', 'UserNotFound', self::EMAIL, 'unknown@example.invalid'] as $forbidden) {
                self::assertStringNotContainsString($forbidden, $body);
            }
            self::assertTrue(hash_equals($hash, $this->connection->fetchOne('SELECT password_hash FROM ops_users WHERE id = ?', [$this->userId])));
            self::assertNull($this->connection->fetchOne('SELECT last_login_at FROM ops_users WHERE id = ?', [$this->userId]));
        }
    }

    #[DataProvider('invalidCsrf')]
    public function testInvalidLoginCsrfCannotAuthenticate(?string $csrf): void
    {
        $this->loginCsrf();
        $this->submit(self::EMAIL, self::PASSWORD, $csrf);
        $this->assertRedirectPath('/login');
        $this->client->followRedirect();
        self::assertSelectorTextSame('[role="alert"]', OpsLoginAuthenticator::FAILURE_MESSAGE);
        $this->client->request('GET', '/auth/primary');
        $this->assertRedirectPath('/login');
    }

    public static function invalidCsrf(): iterable
    {
        yield 'missing' => [null];
        yield 'invalid' => ['invalid-token'];
    }

    public function testJsonLoginRejected(): void
    {
        $csrf = $this->loginCsrf();
        $this->client->request('POST', '/login', [], [], ['CONTENT_TYPE' => 'application/json'],
            json_encode(['email' => self::EMAIL, 'password' => self::PASSWORD, '_csrf_token' => $csrf], JSON_THROW_ON_ERROR));
        $this->assertRedirectPath('/login');
        $this->client->request('GET', '/auth/primary');
        $this->assertRedirectPath('/login');
    }

    public function testThrottleThresholdAndReset(): void
    {
        $csrf = $this->loginCsrf();
        for ($i = 0; $i < 5; ++$i) {
            $this->submit(strtoupper(self::EMAIL), 'Incorrect synthetic passphrase', $csrf);
            $this->assertRedirectPath('/login');
            self::assertSame('ops.primary_authentication_failed', $this->lastSignal());
        }
        $this->submit(self::EMAIL, self::PASSWORD, $csrf);
        $this->assertRedirectPath('/login');
        self::assertSame('ops.primary_authentication_throttled', $this->lastSignal());
        static::getContainer()->get('cache.rate_limiter')->clear();
        $this->submit(self::EMAIL, self::PASSWORD, $csrf);
        $this->assertRedirectPath('/mfa/enroll');
    }

    public function testThrottleSeparatesIdentifiersAndIpsButRetainsGlobalLimit(): void
    {
        $csrf = $this->loginCsrf();
        for ($i = 0; $i < 5; ++$i) {
            $this->submit('unknown@example.invalid', self::PASSWORD, $csrf);
        }
        $this->submit(self::EMAIL, self::PASSWORD, $csrf);
        $this->assertRedirectPath('/mfa/enroll');
        // A new IP has its own username+IP and IP-global buckets.
        $this->client->setServerParameter('REMOTE_ADDR', '192.0.2.22');
        $this->client->request('POST', '/logout', ['_csrf_token' => $this->logoutCsrf()]);
        $csrf = $this->loginCsrf();
        $this->submit('unknown@example.invalid', self::PASSWORD, $csrf);
        self::assertSame('ops.primary_authentication_failed', $this->lastSignal());
        // Distinct identifiers still share the global 25-failure IP budget.
        static::getContainer()->get('cache.rate_limiter')->clear();
        for ($i = 0; $i < 25; ++$i) {
            $this->submit('unknown-'.$i.'@example.invalid', self::PASSWORD, $csrf);
            self::assertSame('ops.primary_authentication_failed', $this->lastSignal());
        }
        $this->submit(self::EMAIL, self::PASSWORD, $csrf);
        self::assertSame('ops.primary_authentication_throttled', $this->lastSignal());
        $this->assertRedirectPath('/login');
    }

    public function testAnonymousPrimaryAndPrimaryOnlyProtectedRouteDenied(): void
    {
        $this->client->request('GET', '/auth/primary');
        $this->assertRedirectPath('/login');
        $this->login();
        $this->client->request('GET', '/_qa/denied');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/auth/primary');
        self::assertResponseIsSuccessful();
    }

    public function testLogoutCsrfPostOnlyAndSessionInvalidation(): void
    {
        $this->login();
        $this->client->request('GET', '/logout');
        self::assertResponseStatusCodeSame(405);
        $this->client->request('GET', '/auth/primary');
        self::assertResponseIsSuccessful();
        $this->client->request('POST', '/logout');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/auth/primary');
        self::assertResponseIsSuccessful();
        $this->client->request('POST', '/logout', ['_csrf_token' => 'invalid']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/auth/primary');
        self::assertResponseIsSuccessful();
        $csrf = $this->client->getCrawler()->filter('input[name="_csrf_token"]')->attr('value');
        $old = $this->sessionId();
        $this->client->request('POST', '/logout', ['_csrf_token' => $csrf]);
        $this->assertRedirectPath('/login');
        self::assertTrue($old !== $this->sessionId(), 'Logout must retire the authenticated session.');
        self::assertArrayNotHasKey('_security_main', $this->readSession());
        self::assertArrayNotHasKey('_ops_lifetime', $this->readSession());
        $this->client->request('GET', '/auth/primary');
        $this->assertRedirectPath('/login');
    }

    public function testIdleExactBoundaryAndHeadPolling(): void
    {
        $this->login();
        $initial = $this->readSession()['_ops_lifetime'];
        $this->clock->modify('+899 seconds');
        $this->client->request('HEAD', '/auth/primary');
        self::assertResponseIsSuccessful();
        self::assertSame($initial, $this->readSession()['_ops_lifetime']);
        $this->clock->modify('+1 second');
        $this->client->request('GET', '/auth/primary');
        $this->assertRedirectPath('/login');
        self::assertArrayNotHasKey('_security_main', $this->readSession());
    }

    public function testHumanActivityExtendsIdleOnly(): void
    {
        $this->login();
        $initial = $this->readSession()['_ops_lifetime'];
        $this->clock->modify('+899 seconds');
        $this->client->request('GET', '/auth/primary');
        self::assertResponseIsSuccessful();
        $fresh = $this->readSession()['_ops_lifetime'];
        self::assertSame($initial['authenticated_at'], $fresh['authenticated_at']);
        self::assertSame($initial['last_human_activity_at'] + 899, $fresh['last_human_activity_at']);
        $this->clock->modify('+899 seconds');
        $this->client->request('HEAD', '/auth/primary');
        self::assertResponseIsSuccessful();
        $this->clock->modify('+1 second');
        $this->client->request('GET', '/auth/primary');
        $this->assertRedirectPath('/login');
    }

    public function testExpiredSessionOnDeniedPathRedirectsSafely(): void
    {
        $this->login();
        $this->clock->modify('+900 seconds');
        $this->client->request('GET', '/_qa/denied');
        $this->assertRedirectPath('/login');
        self::assertArrayNotHasKey('_security_main', $this->readSession());
    }

    public function testAbsoluteExactBoundaryDespiteHumanRequests(): void
    {
        $this->login();
        for ($i = 0; $i < 32; ++$i) {
            $this->clock->modify('+899 seconds');
            $this->client->request('GET', '/auth/primary');
            self::assertResponseIsSuccessful();
        }
        $this->clock->modify('+31 seconds');
        $this->client->request('GET', '/auth/primary');
        self::assertResponseIsSuccessful();
        $this->clock->modify('+1 second');
        $this->client->request('GET', '/auth/primary');
        $this->assertRedirectPath('/login');
    }

    #[DataProvider('revocationCases')]
    public function testLiveSessionRevocation(string $column, int|string $value): void
    {
        $this->login();
        if ($column === 'security_version') {
            $this->connection->executeStatement('UPDATE ops_users SET security_version = ? WHERE id = ?', [$value, $this->userId]);
        } else {
            $this->connection->executeStatement('UPDATE ops_users SET status = ? WHERE id = ?', [$value, $this->userId]);
        }
        $this->client->request('GET', '/auth/primary');
        $this->assertRedirectPath('/login');
        self::assertArrayNotHasKey('_security_main', $this->readSession());
    }

    public static function revocationCases(): iterable
    {
        yield 'version' => ['security_version', 2];
        yield 'suspended' => ['status', 'SUSPENDED'];
        yield 'disabled' => ['status', 'DISABLED'];
    }

    public function testPasswordRehashThroughActualLogin(): void
    {
        $old = password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 5]);
        $this->connection->executeStatement('UPDATE ops_users SET password_hash = ? WHERE id = ?', [$old, $this->userId]);
        $this->login();
        $new = $this->connection->fetchOne('SELECT password_hash FROM ops_users WHERE id = ?', [$this->userId]);
        self::assertFalse(hash_equals($old, $new), 'Successful authentication must persist the upgraded hash.');
        self::assertSame(4, password_get_info($new)['options']['cost']);
        self::assertTrue(password_verify(self::PASSWORD, $new));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT security_version FROM ops_users WHERE id = ?', [$this->userId]));
        $this->client->request('GET', '/auth/primary');
        self::assertResponseIsSuccessful();
    }

    public function testSecuritySignalsContainNoSensitiveContext(): void
    {
        $csrf = $this->loginCsrf();
        $this->submit(self::EMAIL, 'Incorrect synthetic passphrase', $csrf);
        $handler = static::getContainer()->get('monolog.handler.ops_security');
        self::assertInstanceOf(TestHandler::class, $handler);
        self::assertNotEmpty($handler->getRecords());
        foreach ($handler->getRecords() as $record) {
            if ($record->message === 'ops.durable_audit_unavailable') {
                self::assertSame(['event_code'], array_keys($record->context));
                self::assertNotNull(\App\Security\Audit\OpsAuditEventCode::tryFrom($record->context['event_code']));
                continue;
            }
            self::assertSame([], $record->context);
            self::assertContains($record->message, [
                'ops.primary_authentication_succeeded', 'ops.primary_authentication_failed',
                'ops.primary_authentication_throttled', 'ops.primary_session_expired', 'ops.primary_session_logged_out',
            ]);
            foreach ([self::EMAIL, self::PASSWORD, $csrf, $this->sessionId()] as $sensitive) {
                self::assertStringNotContainsString($sensitive, $record->message);
            }
        }
    }

    private function login(): void
    {
        $this->submit(self::EMAIL, self::PASSWORD, $this->loginCsrf());
        $this->assertRedirectPath('/mfa/enroll');
    }

    private function loginCsrf(): string
    {
        $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        return $this->client->getCrawler()->filter('input[name="_csrf_token"]')->attr('value');
    }

    private function logoutCsrf(): string
    {
        $this->client->request('GET', '/auth/primary');
        self::assertResponseIsSuccessful();
        return $this->client->getCrawler()->filter('input[name="_csrf_token"]')->attr('value');
    }

    private function submit(string $email, string $password, ?string $csrf, array $extra = []): void
    {
        $fields = array_merge(['email' => $email, 'password' => $password], $extra);
        if ($csrf !== null) $fields['_csrf_token'] = $csrf;
        $this->client->request('POST', '/login', $fields);
    }

    private function assertRedirectPath(string $path): void
    {
        self::assertResponseStatusCodeSame(302);
        self::assertSame($path, parse_url($this->client->getResponse()->headers->get('Location'), PHP_URL_PATH));
    }

    private function sessionId(): ?string
    {
        return $this->client->getCookieJar()->get('MOCKSESSID')?->getValue();
    }

    private function readSession(?string $id = null): array
    {
        $id ??= $this->sessionId();
        if ($id === null) {
            return [];
        }
        $session = new Session(new MockFileSessionStorage(self::$kernel->getCacheDir().'/sessions', 'MOCKSESSID'));
        $session->setId($id);
        $session->start();
        $data = $session->all();
        $session->save();
        return $data;
    }

    private function lastSignal(): string
    {
        $records = static::getContainer()->get('monolog.handler.ops_security')->getRecords();
        self::assertNotEmpty($records);
        foreach (array_reverse($records) as $record) {
            if ($record->message === 'ops.durable_audit_unavailable') {
                self::assertSame(['event_code'], array_keys($record->context));
                self::assertNotNull(\App\Security\Audit\OpsAuditEventCode::tryFrom($record->context['event_code']));
                continue;
            }
            return $record->message;
        }
        self::fail('No primary authentication signal was emitted.');
    }
}
