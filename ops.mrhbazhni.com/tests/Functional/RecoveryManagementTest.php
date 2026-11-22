<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Security\Identity\OpsUserRepository;
use App\Security\Mfa\OpsRecoveryCodeFormat;
use App\Tests\Fixtures\RecoveryBatchFixture;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\{KernelBrowser, Test\WebTestCase};
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Session\{Session, Storage\MockFileSessionStorage};

final class RecoveryManagementTest extends WebTestCase
{
    private ?Connection $db = null;
    private KernelBrowser $client;
    private MockClock $clock;
    private string $id;
    private string $email;
    private array $previousKeys = [];
    private const PASSWORD = 'Synthetic recovery HTTP QA only';

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('OPS_DB_QA_ENABLED') !== '1') self::markTestSkipped('Isolated recovery HTTP QA only.');
        RecoveryBatchFixture::assertIsolated();
        foreach (['OPS_MFA_ENCRYPTION_KEY', 'OPS_MFA_REPLAY_KEY', 'OPS_RECOVERY_LOOKUP_KEY'] as $name) {
            $this->previousKeys[$name] = [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];
            $key = base64_encode(random_bytes(32)); putenv($name.'='.$key); $_ENV[$name] = $_SERVER[$name] = $key;
        }
        $this->client = static::createClient([], ['HTTPS' => 'on', 'HTTP_HOST' => 'ops.example.invalid']);
        $this->client->disableReboot();
        $this->clock = new MockClock('2026-11-06T12:00:00.123456Z');
        static::getContainer()->set('clock', $this->clock);
        static::getContainer()->get('cache.rate_limiter')->clear();
        $this->db = static::getContainer()->get('doctrine.dbal.default_connection');
        $this->email = 'recovery-http-'.bin2hex(random_bytes(8)).'@example.invalid';
        $this->db->insert('ops_users', ['email' => $this->email, 'email_canonical' => $this->email,
            'password_hash' => password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]),
            'status' => 'ACTIVE', 'display_name' => 'Ephemeral recovery HTTP',
            'created_at' => '2026-11-06 12:00:00.123456', 'updated_at' => '2026-11-06 12:00:00.123456']);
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

    public function testAnonymousPrimaryAndIntermediateCannotManage(): void
    {
        foreach (['/mfa/recovery-codes', '/mfa/recovery-codes/generate', '/mfa/recovery-codes/regenerate'] as $path) {
            $this->client->request(str_ends_with($path, 'codes') ? 'GET' : 'POST', $path);
            self::assertResponseRedirects('/login');
        }
        $this->login(); $this->client->request('GET', '/mfa/recovery-codes'); self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/mfa/recovery-codes/generate'); self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->rowCount('ops_mfa_recovery_batches'));
        $this->active(); $this->login();
        $this->client->request('GET', '/mfa/recovery-codes'); self::assertResponseRedirects('/mfa/challenge');
        self::assertSame(0, $this->rowCount('ops_mfa_recovery_batches'));
    }

    #[DataProvider('csrfCases')]
    public function testCsrfMissingOrInvalidIsRejected(string $path, ?string $csrf): void
    {
        $this->complete();
        $fields = ['_confirm_regenerate' => '1', '_batch_id' => str_repeat('a', 32)];
        if ($csrf !== null) $fields['_csrf_token'] = $csrf;
        $this->client->request('POST', $path, $fields);
        self::assertResponseStatusCodeSame(403); self::assertSame(0, $this->rowCount('ops_mfa_recovery_batches'));
    }

    public static function csrfCases(): iterable
    {
        foreach (['/mfa/recovery-codes/generate', '/mfa/recovery-codes/regenerate'] as $path) foreach ([null, 'invalid'] as $csrf) yield [$path, $csrf];
    }

    public function testStaleMfaDeniedAndExactBoundaryAllowedWithoutTimestampRefresh(): void
    {
        $this->complete(); $marker = $this->session()['_ops_mfa'];
        $csrf = $this->csrf();
        $this->clock->modify('+300 seconds');
        $this->client->request('GET', '/mfa/recovery-codes'); self::assertResponseIsSuccessful();
        self::assertSame($marker, $this->session()['_ops_mfa']); self::assertSame(0, $this->rowCount('ops_mfa_recovery_batches'));
        $this->clock->modify('+1 microsecond');
        $this->client->request('POST', '/mfa/recovery-codes/generate', ['_csrf_token' => $csrf]);
        self::assertResponseStatusCodeSame(403); self::assertSame(0, $this->rowCount('ops_mfa_recovery_codes'));
        $this->client->request('GET', '/mfa/recovery-codes'); self::assertResponseStatusCodeSame(403);
    }

    public function testInitialGenerationOnlyOnceAndGetNeverRedisplays(): void
    {
        $this->complete(); $before = $this->counts(); $csrf = $this->csrf();
        self::assertSame($before, $this->counts());
        $marker = $this->session()['_ops_mfa'];
        $this->client->request('POST', '/mfa/recovery-codes/generate', ['_csrf_token' => $csrf]);
        $codes = $this->assertPrivateCodeBody();
        self::assertSame(1, $this->version()); self::assertSame($marker, $this->session()['_ops_mfa']);
        self::assertSame([1, 1, 10], $this->counts());
        $rows = $this->db->fetchFirstColumn('SELECT code_hash FROM ops_mfa_recovery_codes WHERE ops_user_id = ? ORDER BY id', [$this->id]);
        $hasher = static::getContainer()->get('test.ops_recovery_hasher');
        foreach ($codes as $i => $code) self::assertTrue($hasher->verify(OpsRecoveryCodeFormat::canonicalize($code), $rows[$i]));
        $this->assertFingerprints($codes);
        $this->assertNoPersistedPlaintext($codes, $rows);
        $this->client->request('GET', '/mfa/recovery-codes');
        self::assertResponseIsSuccessful();
        foreach ($codes as $code) self::assertStringNotContainsString($code, $this->client->getResponse()->getContent());
        $this->client->request('POST', '/mfa/recovery-codes/generate', ['_csrf_token' => $csrf]);
        self::assertResponseStatusCodeSame(409); self::assertSame([1, 1, 10], $this->counts());
        self::assertSelectorNotExists('code');
        $this->client->request('GET', '/_qa/denied'); self::assertResponseStatusCodeSame(403);
        foreach (['/mfa/recovery-codes/generate', '/mfa/recovery-codes/regenerate'] as $path) {
            $this->client->request('GET', $path); self::assertResponseStatusCodeSame(405);
        }
    }

    public function testRegenerationCommitsOnceInvalidatesSessionAndDirectlyDisplays(): void
    {
        $this->complete();
        $this->client->request('POST', '/mfa/recovery-codes/generate', ['_csrf_token' => $this->csrf()]);
        $oldCodes = $this->assertPrivateCodeBody(); $csrf = $this->csrf();
        $oldBatch = $this->client->getCrawler()->filter('input[name="_batch_id"]')->attr('value');
        $oldSession = $this->sessionId();
        $this->client->request('POST', '/mfa/recovery-codes/regenerate', ['_csrf_token' => $csrf, '_batch_id' => $oldBatch]);
        self::assertResponseStatusCodeSame(400); self::assertSame([1, 1, 10], $this->counts());
        $this->client->request('POST', '/mfa/recovery-codes/regenerate', [
            '_csrf_token' => $csrf, '_batch_id' => $oldBatch, '_confirm_regenerate' => '1',
        ]);
        $codes = $this->assertPrivateCodeBody(); self::assertNotSame($oldCodes, $codes);
        $this->assertFingerprints($codes);
        self::assertSame(2, $this->version()); self::assertSame([2, 1, 20], $this->counts());
        self::assertSame('REVOKED', $this->db->fetchOne('SELECT status FROM ops_mfa_recovery_batches WHERE batch_id = ?', [$oldBatch]));
        self::assertSame(10, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_mfa_recovery_codes WHERE batch_id = ? AND used_at IS NULL', [$oldBatch]));
        self::assertArrayNotHasKey('_security_main', $this->session()); self::assertArrayNotHasKey('_ops_mfa', $this->session());
        self::assertArrayNotHasKey('_security_main', $this->session($oldSession));
        $this->assertNoPersistedPlaintext($codes);
        $this->client->request('GET', '/mfa/recovery-codes'); self::assertResponseRedirects('/login');
        $this->client->request('POST', '/mfa/recovery-codes/regenerate', [
            '_csrf_token' => $csrf, '_batch_id' => $oldBatch, '_confirm_regenerate' => '1',
        ]);
        self::assertResponseRedirects('/login'); self::assertSame(2, $this->version());
        // A saved recovery code is NOT accepted by the frozen TOTP firewall.
        $this->login(); $this->client->request('GET', '/mfa/challenge');
        $token = $this->client->getCrawler()->filter('form[action="/mfa/check"] input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', '/mfa/check', ['_csrf_token' => $token, '_auth_code' => $codes[0]]);
        self::assertResponseRedirects('/mfa/challenge'); self::assertArrayNotHasKey('_ops_mfa', $this->session());
        self::assertSame([2, 1, 20], $this->counts());
    }

    private function assertPrivateCodeBody(): array
    {
        self::assertResponseIsSuccessful(); $response = $this->client->getResponse(); $html = $response->getContent();
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        self::assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        self::assertSame('DENY', $response->headers->get('X-Frame-Options'));
        self::assertStringContainsString("default-src 'none'", $response->headers->get('Content-Security-Policy'));
        self::assertStringContainsString("frame-ancestors 'none'", $response->headers->get('Content-Security-Policy'));
        foreach (['<script', '<link', '<img', 'https://', 'http://', 'download=', '_csrf_token'] as $forbidden) self::assertStringNotContainsString($forbidden, $html);
        $codes = $this->client->getCrawler()->filter('li code')->each(static fn($node) => $node->text());
        self::assertCount(10, $codes); self::assertCount(10, array_unique($codes));
        foreach ($codes as $code) {
            self::assertMatchesRegularExpression('/\A[0-9A-F]{8}(?:-[0-9A-F]{8}){3}\z/D', $code);
            self::assertStringNotContainsString($code, (string) $response->headers);
        }
        return $codes;
    }
    private function assertNoPersistedPlaintext(array $codes, array $hashes = []): void
    {
        $session = serialize($this->session());
        $logs = '';
        foreach (glob(self::$kernel->getLogDir().'/*.log') ?: [] as $file) $logs .= file_get_contents($file);
        foreach ($codes as $code) foreach ([$code, OpsRecoveryCodeFormat::canonicalize($code)] as $secret) {
            self::assertStringNotContainsString($secret, $session); self::assertStringNotContainsString($secret, $logs);
            self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_mfa_recovery_codes WHERE code_hash = ?', [$secret]));
        }
        foreach ($hashes as $hash) { self::assertStringNotContainsString($hash, $session); self::assertStringNotContainsString($hash, $logs); }
    }
    private function complete(): void
    {
        $this->active(); $this->login(); $this->client->request('GET', '/mfa/challenge');
        $csrf = $this->client->getCrawler()->filter('form[action="/mfa/check"] input[name="_csrf_token"]')->attr('value');
        $user = static::getContainer()->get(OpsUserRepository::class)->findById($this->id);
        $identity = static::getContainer()->get('test.ops_totp_factory')->forVerification($user);
        $code = static::getContainer()->get('scheb_two_factor.security.totp_factory')->createTotpForUser($identity)->now();
        $this->client->request('POST', '/mfa/check', ['_csrf_token' => $csrf, '_auth_code' => $code]);
        self::assertResponseRedirects('/auth/mfa-complete');
    }
    private function active(): void
    {
        $repo = static::getContainer()->get('test.ops_totp_repository'); $cipher = static::getContainer()->get('test.ops_mfa_cipher');
        $sealed = $cipher->encrypt($this->id, 'JBSWY3DPEHPK3PXP');
        $repo->savePending($this->id, $sealed, $this->clock->now()); self::assertTrue($repo->activateVerified($this->id, $sealed, $this->clock->now()));
    }
    private function login(): void
    {
        $this->client->request('GET', '/login');
        $csrf = $this->client->getCrawler()->filter('input[name="_csrf_token"]')->attr('value');
        $this->client->request('POST', '/login', ['email' => $this->email, 'password' => self::PASSWORD, '_csrf_token' => $csrf]);
    }
    private function csrf(): string
    {
        $this->client->request('GET', '/mfa/recovery-codes'); self::assertResponseIsSuccessful();
        return $this->client->getCrawler()->filter('input[name="_csrf_token"]')->attr('value');
    }
    private function sessionId(): ?string { return $this->client->getCookieJar()->get('MOCKSESSID')?->getValue(); }
    private function session(?string $id = null): array
    {
        $id ??= $this->sessionId(); if ($id === null) return [];
        $session = new Session(new MockFileSessionStorage(self::$kernel->getCacheDir().'/sessions', 'MOCKSESSID'));
        $session->setId($id); $session->start(); $data = $session->all(); $session->save(); return $data;
    }
    private function rowCount(string $table): int { return (int) $this->db->fetchOne('SELECT COUNT(*) FROM '.$table.' WHERE ops_user_id = ?', [$this->id]); }
    private function assertFingerprints(array $codes): void
    {
        $lookup = static::getContainer()->get('test.ops_recovery_lookup');
        $repository = static::getContainer()->get('test.ops_recovery_repository');
        foreach ($codes as $code) {
            $fingerprint = $lookup->fingerprint($this->id, OpsRecoveryCodeFormat::canonicalize($code));
            self::assertNotNull($repository->findOnlineMatch($this->id, $fingerprint));
        }
    }
    private function counts(): array { return array_map($this->rowCount(...), ['ops_mfa_recovery_batches', 'ops_mfa_recovery_active_batches', 'ops_mfa_recovery_codes']); }
    private function version(): int { return (int) $this->db->fetchOne('SELECT security_version FROM ops_users WHERE id = ?', [$this->id]); }
}
