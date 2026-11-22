<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Security\Identity\OpsUserRepository;
use App\Security\Mfa\{OpsMfaSessionState, OpsRecoverySessionState, OpsTotpReplacementSessionState};
use App\Security\Session\OpsSessionLifetimeGuard;
use App\Tests\Fixtures\{RecoveryBatchFixture, SecurityAuditFixture};
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorToken;
use Symfony\Bundle\FrameworkBundle\{KernelBrowser, Test\WebTestCase};
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\{Request, RequestStack};
use Symfony\Component\HttpFoundation\Session\{Session, Storage\MockFileSessionStorage};
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

final class RbacAdminTest extends WebTestCase
{
    private KernelBrowser $client;
    private Connection $db;
    private Connection $admin;
    private MockClock $clock;
    private string $actor;
    private string $target;
    private bool $owned = false;
    private const URL = '/admin/security/rbac';
    private const AT = '2030-01-01 12:00:00.123456';
    private const CANARY = 'C4DD-secret-session-recovery-hash-canary';

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('OPS_DB_QA_ENABLED') !== '1') self::markTestSkipped('Isolated local QA only.');
        RecoveryBatchFixture::assertIsolated();
        $this->client = static::createClient(['debug' => false], ['HTTPS' => 'on', 'HTTP_HOST' => 'ops.example.invalid']);
        $this->client->disableReboot();
        $this->clock = new MockClock('2030-01-01T12:00:01.123456Z');
        static::getContainer()->set('clock', $this->clock);
        $this->db = static::getContainer()->get('doctrine.dbal.default_connection');
        $this->admin = SecurityAuditFixture::admin();
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM ops_users'));
        self::assertSame([], $this->events());
        $this->owned = true;
        $this->actor = $this->user('ACTIVE', 'Security administrator');
        $this->target = $this->user('ACTIVE', '<img src=x onerror="alert(1)">');
        $this->role($this->actor, 'SECURITY_ADMIN');
        foreach (['ops_identity_bootstrap', 'ops_rbac_bootstrap'] as $table) {
            $this->db->executeStatement("UPDATE $table SET consumed_at = UTC_TIMESTAMP(6), consumed_user_id = ?", [$this->actor]);
        }
    }

    protected function tearDown(): void
    {
        if ($this->owned) {
            if ($this->db->isTransactionActive()) $this->db->rollBack();
            $this->admin->executeStatement('DROP TRIGGER IF EXISTS qa_c4dd_audit_failure');
            $this->admin->executeStatement('DELETE FROM ops_security_audit_events');
            $this->db->executeStatement('DELETE FROM ops_user_roles');
            $this->db->executeStatement('DELETE FROM ops_users');
            foreach (['ops_identity_bootstrap', 'ops_rbac_bootstrap'] as $table) {
                $this->db->executeStatement("UPDATE $table SET consumed_at = NULL, consumed_user_id = NULL");
            }
            $this->db->close();
            $this->admin->close();
        }
        parent::tearDown();
    }

    public static function accessStates(): iterable
    {
        foreach (['anonymous', 'primary', 'challenge', 'recovery', 'replacement', 'no_role', 'normal'] as $mode) yield $mode => [$mode];
    }

    #[DataProvider('accessStates')]
    public function testGetAccessStates(string $mode): void
    {
        if ($mode === 'no_role') $this->db->executeStatement('DELETE FROM ops_user_roles');
        if ($mode !== 'anonymous') $this->signIn($mode);
        $this->client->request('GET', self::URL);
        if ($mode === 'anonymous') self::assertResponseRedirects('/login');
        elseif ($mode === 'challenge') {
            self::assertTrue(in_array($this->client->getResponse()->getStatusCode(), [302, 403], true));
        } else self::assertResponseStatusCodeSame($mode === 'normal' ? 200 : 403);
        $html = $this->client->getResponse()->getContent();
        if ($mode !== 'normal') self::assertStringNotContainsString('Security administrator', $html);
        else {
            self::assertSelectorTextContains('h1', 'Identities and roles');
            self::assertCount(2, $this->client->getCrawler()->filter('article.identity'));
            self::assertStringContainsString('&lt;img', $html);
            self::assertStringNotContainsString('<img src=x', $html);
            self::assertStringContainsString('no-store', $this->client->getResponse()->headers->get('Cache-Control'));
            self::assertStringNotContainsString(self::CANARY, $html);
            self::assertStringNotContainsString('security_version', $html);
            self::assertStringNotContainsString('password_hash', $html);
            self::assertStringNotContainsString($this->session()->getId(), $html);
            foreach ($this->client->getCrawler()->filter('input[name="_csrf_token"]') as $input) {
                $token = $input->getAttribute('value');
                $copy = new \DOMDocument();
                $copy->appendChild($copy->importNode($this->client->getCrawler()->getNode(0), true));
                foreach (iterator_to_array((new \DOMXPath($copy))->query('//input[@name="_csrf_token"]')) as $node) $node->parentNode->removeChild($node);
                self::assertStringNotContainsString($token, $copy->saveHTML());
            }
        }
        self::assertSame([], $this->events());
    }

    public function testHttpAssignRevokeAndNoopsUseCanonicalAudit(): void
    {
        $this->signIn();
        $this->post('assign', $this->target, 'AUDITOR', ['source_channel' => 'CLI', 'operation_id' => self::CANARY]);
        self::assertResponseRedirects(self::URL, 303);
        self::assertSame(2, $this->version($this->target));
        self::assertNull($this->assignment()['revoked_at']);
        $event = $this->events()[0];
        $this->assertEvent($event, 'ROLE_ASSIGNED');
        self::assertSame(1, (int) $event['security_version_before']);
        self::assertSame(2, (int) $event['security_version_after']);
        $this->post('assign', $this->target, 'AUDITOR');
        self::assertResponseRedirects(self::URL, 303);
        self::assertSame(2, $this->version($this->target));
        self::assertCount(1, $this->events());
        $this->post('revoke', $this->target, 'AUDITOR');
        self::assertResponseRedirects(self::URL, 303);
        self::assertSame(3, $this->version($this->target));
        self::assertNotNull($this->assignment()['revoked_at']);
        $events = $this->events();
        self::assertCount(2, $events);
        $this->assertEvent($events[1], 'ROLE_REVOKED');
        self::assertSame(2, (int) $events[1]['security_version_before']);
        self::assertSame(3, (int) $events[1]['security_version_after']);
        self::assertNotSame($events[0]['operation_id'], $events[1]['operation_id']);
        $this->post('revoke', $this->target, 'AUDITOR');
        self::assertResponseRedirects(self::URL, 303);
        $this->post('revoke', $this->target, 'TEAM_MANAGER');
        self::assertResponseRedirects(self::URL, 303);
        self::assertSame(3, $this->version($this->target));
        self::assertCount(2, $this->events());
    }

    public static function denialCases(): iterable
    {
        foreach (['no_permission_assign', 'no_permission_revoke', 'self', 'unknown_assign', 'unknown_revoke', 'missing', 'inactive', 'last_admin'] as $case) yield $case => [$case];
    }

    #[DataProvider('denialCases')]
    public function testBusinessDenialsAreGenericAndAuditedByExistingService(string $case): void
    {
        if (str_starts_with($case, 'no_permission')) $this->db->executeStatement('DELETE FROM ops_user_roles');
        if ($case === 'inactive') $this->db->update('ops_users', ['status' => 'SUSPENDED'], ['id' => $this->target]);
        $this->signIn();
        $target = in_array($case, ['self', 'last_admin'], true) ? $this->actor : ($case === 'missing' ? '999999' : $this->target);
        $role = str_starts_with($case, 'unknown') ? 'UNKNOWN_ROLE' : ($case === 'last_admin' ? 'SECURITY_ADMIN' : 'AUDITOR');
        $action = in_array($case, ['last_admin', 'unknown_revoke', 'no_permission_revoke'], true) ? 'revoke' : 'assign';
        $this->post($action, $target, $role);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(1, $this->version($this->actor));
        self::assertSame(1, $this->version($this->target));
        self::assertCount(1, $this->events());
        $event = $this->events()[0];
        $reason = match ($case) {
            'self' => 'SELF_ASSIGNMENT', 'unknown_assign', 'unknown_revoke' => 'UNKNOWN_ROLE',
            'missing' => 'TARGET_NOT_FOUND', 'inactive' => 'TARGET_INACTIVE', 'last_admin' => 'LAST_SECURITY_ADMIN',
            default => 'ACTOR_NOT_AUTHORIZED',
        };
        self::assertSame($reason, $event['reason_code']);
        self::assertSame($case === 'last_admin' ? 'LAST_SECURITY_ADMIN_PROTECTION_TRIGGERED'
            : ($action === 'assign' ? 'ROLE_ASSIGN_DENIED' : 'ROLE_REVOKE_DENIED'), $event['event_code']);
        self::assertSame('HTTP', $event['source_channel']);
        self::assertSame('DENIED', $event['outcome']);
        self::assertSame($target, (string) $event['target_user_id']);
        self::assertSame($this->actor, (string) $event['actor_user_id']);
        $html = $this->client->getResponse()->getContent();
        self::assertStringNotContainsString($reason, $html);
        self::assertStringNotContainsString('RuntimeException', $html);
        self::assertStringNotContainsString(self::CANARY, $html);
    }

    public static function csrfCases(): iterable
    {
        foreach (['assign', 'revoke'] as $action) foreach (['missing', 'invalid', 'other_action', 'other_target', 'other_role', 'array'] as $case) yield $action.'/'.$case => [$action, $case];
    }

    #[DataProvider('csrfCases')]
    public function testCsrfIsBoundToActionAndTarget(string $action, string $case): void
    {
        $this->signIn();
        if ($action === 'revoke') $this->role($this->target, 'AUDITOR');
        $csrf = match ($case) {
            'missing' => null, 'invalid' => 'invalid', 'array' => ['invalid'],
            'other_action' => $this->csrf($action === 'assign' ? 'revoke' : 'assign', $this->target, 'AUDITOR'),
            'other_target' => $this->csrf($action, $this->actor, 'AUDITOR'),
            'other_role' => $this->csrf($action, $this->target, 'TEAM_MANAGER'),
        };
        $this->client->request('POST', $this->path($action, $this->target, 'AUDITOR'), $csrf === null ? [] : ['_csrf_token' => $csrf]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(1, $this->version($this->target));
        self::assertSame([], $this->events());
        self::assertSame($action === 'revoke', $this->assignment() !== false);
    }

    public function testMutationsHaveNoGetRouteAndAnonymousPostCannotMutate(): void
    {
        foreach (['assign', 'revoke'] as $action) {
            $this->client->request('GET', $this->path($action, $this->target, 'AUDITOR'));
            self::assertResponseStatusCodeSame(405);
            $this->client->request('POST', $this->path($action, $this->target, 'AUDITOR'));
            self::assertResponseRedirects('/login');
        }
        self::assertSame([], $this->events());
        self::assertSame(1, $this->version($this->target));
    }

    public function testPermittedSelfRevocationInvalidatesExistingSession(): void
    {
        $this->role($this->target, 'SECURITY_ADMIN');
        $this->signIn();
        $this->post('revoke', $this->actor, 'SECURITY_ADMIN');
        self::assertResponseRedirects(self::URL, 303);
        self::assertSame(2, $this->version($this->actor));
        self::assertCount(1, $this->events());
        $event = $this->events()[0];
        self::assertSame('ROLE_REVOKED', $event['event_code']);
        self::assertSame('HTTP', $event['source_channel']);
        self::assertSame($this->actor, (string) $event['actor_user_id']);
        self::assertSame($this->actor, (string) $event['target_user_id']);
        $this->client->followRedirect();
        self::assertResponseRedirects('/login');
        self::assertArrayNotHasKey('_security_main', $this->session()->all());
        self::assertArrayNotHasKey('_ops_mfa', $this->session()->all());
    }

    public static function storageFailures(): iterable
    {
        yield 'assign success audit failure' => ['assign', false];
        yield 'revoke success audit failure' => ['revoke', false];
        yield 'denial append failure' => ['assign', true];
    }

    #[DataProvider('storageFailures')]
    public function testAuditStorageFailureKeepsHttpMutationFailClosed(string $action, bool $denied): void
    {
        if ($action === 'revoke') $this->role($this->target, 'AUDITOR');
        if ($denied) $this->db->executeStatement('DELETE FROM ops_user_roles');
        $this->signIn();
        $this->admin->executeStatement("CREATE TRIGGER qa_c4dd_audit_failure BEFORE INSERT ON ops_security_audit_events
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'C4DD-secret-session-recovery-hash-canary'");
        $this->post($action, $this->target, 'AUDITOR');
        self::assertResponseStatusCodeSame($denied ? 403 : 503);
        self::assertSame(1, $this->version($this->target));
        self::assertSame([], $this->events());
        self::assertFalse($this->db->isTransactionActive());
        $row = $this->assignment();
        if ($action === 'revoke') self::assertNull($row['revoked_at']);
        else self::assertFalse($row);
        $html = $this->client->getResponse()->getContent();
        foreach ([self::CANARY, 'SQLSTATE', 'RuntimeException', 'PDOException'] as $value) self::assertStringNotContainsString($value, $html);
    }

    public function testPaginationIsBoundedDeterministicAndReadOnly(): void
    {
        for ($i = 0; $i < 49; ++$i) $this->user('ACTIVE', 'QA pagination '.$i);
        $this->signIn();
        $this->client->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        $first = $this->client->getCrawler()->filter('article.identity')->each(static fn ($node) => $node->attr('data-user-id'));
        self::assertCount(50, $first);
        self::assertSelectorExists('a[rel="next"]');
        $this->client->request('GET', self::URL.'?page=2');
        self::assertResponseIsSuccessful();
        $second = $this->client->getCrawler()->filter('article.identity')->each(static fn ($node) => $node->attr('data-user-id'));
        self::assertCount(1, $second);
        self::assertSame([], array_intersect($first, $second));
        self::assertSelectorNotExists('a[rel="next"]');
        self::assertSelectorExists('a[rel="prev"]');
        self::assertSame([], $this->events());
    }

    public static function invalidPages(): iterable
    {
        foreach (['0', '-1', '10001', 'invalid', ['1']] as $page) yield [$page];
    }

    #[DataProvider('invalidPages')]
    public function testInvalidPageInputsAreControlled(mixed $page): void
    {
        $this->signIn();
        $this->client->request('GET', self::URL, ['page' => $page]);
        self::assertResponseStatusCodeSame(400);
        self::assertSame([], $this->events());
    }

    private function signIn(string $mode = 'normal'): void
    {
        $user = (new OpsUserRepository($this->db))->findById($this->actor);
        $session = $this->session();
        $state = new OpsMfaSessionState();
        $state->beginPrimary($session, $user);
        (new OpsSessionLifetimeGuard($this->clock))->beginAuthenticatedSession($session);
        if (!in_array($mode, ['primary', 'challenge'], true)) $state->complete($session, $user, $this->clock->now());
        if ($mode === 'recovery') $session->set(OpsRecoverySessionState::KEY, []);
        if ($mode === 'replacement') $session->set(OpsTotpReplacementSessionState::KEY, []);
        $token = new PostAuthenticationToken($user, 'main', $user->getRoles());
        if ($mode === 'challenge') $token = new TwoFactorToken($token, null, 'main', ['totp']);
        $session->set('_security_main', serialize($token));
        $session->save();
        $this->client->getCookieJar()->set(new Cookie('MOCKSESSID', $session->getId(), null, '/', 'ops.example.invalid', true));
    }

    private function session(): Session
    {
        $session = new Session(new MockFileSessionStorage(self::$kernel->getCacheDir().'/sessions', 'MOCKSESSID'));
        if ($id = $this->client->getCookieJar()->get('MOCKSESSID')?->getValue()) $session->setId($id);
        $session->start();
        return $session;
    }

    private function csrf(string $action, string $target, string $role): string
    {
        $session = $this->session();
        $request = Request::create('https://ops.example.invalid'.self::URL);
        $request->setSession($session);
        $stack = static::getContainer()->get(RequestStack::class);
        $stack->push($request);
        try {
            return static::getContainer()->get(CsrfTokenManagerInterface::class)->getToken('rbac_'.$action.':'.$target.':'.$role)->getValue();
        } finally { $session->save(); $stack->pop(); }
    }

    private function post(string $action, string $target, string $role, array $extra = []): void
    {
        $this->client->request('POST', $this->path($action, $target, $role), [
            '_csrf_token' => $this->csrf($action, $target, $role),
        ] + $extra, [], ['HTTP_X_SOURCE_CHANNEL' => 'CLI']);
    }

    private function path(string $action, string $target, string $role): string
    {
        return self::URL.'/users/'.$target.'/roles/'.$role.'/'.$action;
    }

    private function events(): array
    {
        return $this->admin->fetchAllAssociative('SELECT * FROM ops_security_audit_events ORDER BY id');
    }

    private function version(string $id): int
    {
        return (int) $this->db->fetchOne('SELECT security_version FROM ops_users WHERE id = ?', [$id]);
    }

    private function assignment(): array|false
    {
        return $this->db->fetchAssociative("SELECT * FROM ops_user_roles WHERE user_id = ? AND role_code = 'AUDITOR'", [$this->target]);
    }

    private function role(string $user, string $role): void
    {
        $this->db->insert('ops_user_roles', ['user_id' => $user, 'role_code' => $role, 'assigned_at' => self::AT, 'assigned_by' => $user]);
    }

    private function user(string $status, string $name): string
    {
        $email = 'rbac-'.bin2hex(random_bytes(8)).'@example.invalid';
        $this->db->insert('ops_users', ['email' => $email, 'email_canonical' => $email, 'display_name' => $name,
            'password_hash' => self::CANARY, 'status' => $status, 'security_version' => 1,
            'created_at' => self::AT, 'updated_at' => self::AT]);
        return (string) $this->db->lastInsertId();
    }

    private function assertEvent(array $event, string $code): void
    {
        self::assertSame($code, $event['event_code']);
        self::assertSame('SUCCESS', $event['outcome']);
        self::assertSame('HTTP', $event['source_channel']);
        self::assertSame('RBAC_MUTATION', $event['source_component']);
        self::assertSame('AUDITOR', $event['role_code']);
        self::assertSame($this->actor, (string) $event['actor_user_id']);
        self::assertSame($this->target, (string) $event['target_user_id']);
        self::assertNotSame(self::CANARY, $event['operation_id']);
    }
}
