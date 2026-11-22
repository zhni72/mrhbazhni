<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Security\Identity\{OpsUser, OpsUserRepository};
use App\Security\Mfa\{OpsMfaSessionState, OpsRecoverySessionState, OpsTotpReplacementSessionState};
use App\Security\Session\OpsSessionLifetimeGuard;
use App\Tests\Security\IdentityFixture;
use App\Tours\{ClassicTourProvisioningBackend, EmptyTourCatalog, ProvisioningResult, ProvisioningState, TourCatalog, TourOperationalData, TourType};
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\{KernelBrowser, Test\WebTestCase};
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\{Request, RequestStack};
use Symfony\Component\HttpFoundation\Session\{Session, Storage\MockFileSessionStorage};
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

final class ToursTest extends WebTestCase
{
    private KernelBrowser $client;
    private MockClock $clock;
    private OpsUser $user;
    private string $role = 'OPERATIONS_MANAGER';
    private array $tours;
    private bool $storageFailure = false;
    private int $lookups = 0;

    private const ROLES = [
        'OPERATIONS_MANAGER' => ['DASHBOARD_VIEW', 'TOURS_VIEW', 'TOURS_MANAGE', 'ORGANIZED_TRIPS_VIEW', 'ORGANIZED_TRIPS_MANAGE', 'RESERVATIONS_VIEW', 'DEPARTURE_TEAM_VIEW'],
        'TEAM_MANAGER' => ['DASHBOARD_VIEW', 'ORGANIZED_TRIPS_VIEW', 'GUIDES_VIEW', 'GUIDES_MANAGE', 'OPERATIONAL_STAFF_VIEW', 'OPERATIONAL_STAFF_MANAGE', 'DEPARTURE_TEAM_VIEW', 'DEPARTURE_TEAM_MANAGE'],
        'AUDITOR' => ['DASHBOARD_VIEW', 'TOURS_VIEW', 'ORGANIZED_TRIPS_VIEW', 'RESERVATIONS_VIEW', 'GUIDES_VIEW', 'OPERATIONAL_STAFF_VIEW', 'DEPARTURE_TEAM_VIEW'],
        'RESERVATIONS_MANAGER' => ['DASHBOARD_VIEW', 'RESERVATIONS_VIEW', 'RESERVATIONS_MANAGE'],
        'SECURITY_ADMIN' => ['DASHBOARD_VIEW', 'IDENTITIES_VIEW', 'IDENTITIES_MANAGE', 'ROLE_ASSIGN'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient(['debug' => false], [
            'HTTPS' => 'on', 'HTTP_HOST' => 'ops.example.invalid', 'REMOTE_ADDR' => '192.0.2.55',
        ]);
        $this->client->disableReboot();
        $this->clock = new MockClock('2030-01-01T12:00:01.123456Z');
        static::getContainer()->set('clock', $this->clock);
        $this->user = IdentityFixture::user(['id' => '7']);
        $identities = $this->createMock(OpsUserRepository::class);
        $identities->method('findById')->willReturnCallback(fn (string $id) => $id === $this->user->id ? $this->user : null);
        $identities->expects(self::never())->method('upgradePasswordHash');
        $identities->expects(self::never())->method('recordLastLogin');
        static::getContainer()->set(OpsUserRepository::class, $identities);

        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('executeStatement');
        $db->expects(self::never())->method('beginTransaction');
        $db->expects(self::never())->method('insert');
        $db->method('fetchAllAssociative')->willReturnCallback(function (string $sql, array $params): array {
            self::assertStringContainsString('ops_user_roles', $sql);
            self::assertSame(['7', 'ACTIVE', 1], $params);
            return array_map(fn ($permission) => [
                'role_code' => $this->role, 'catalog_role' => $this->role,
                'permission_code' => $permission, 'catalog_permission' => $permission,
            ], self::ROLES[$this->role] ?? []);
        });
        static::getContainer()->set('doctrine.dbal.default_connection', $db);

        $this->tours = [
            '1' => new TourOperationalData('1', '<img src=x onerror=alert(1)> Référence classique', TourType::CLASSIC,
                operationalStatus: 'active', provisioningState: ProvisioningState::READY, productId: '17',
                durationMinutes: 120, minCapacity: 1, maxCapacity: 12, adultPrice: '45.50', childPrice: '22.75', currency: 'EUR',
                slots: [['start_time' => '09:00:00', 'end_time' => '11:00:00', 'status' => 'active']]),
            '2' => new TourOperationalData('2', 'Référence organisée mémoire', TourType::ORGANIZED,
                operationalStatus: 'active', durationMinutes: 2880, minCapacity: 2, maxCapacity: 9,
                departures: [['departure_date' => '2030-02-01', 'reference_start_time' => '06:00:00', 'capacity_total' => 30, 'status' => 'open']],
                pickups: [['city' => 'Fès', 'meeting_point' => 'Point mémoire', 'pickup_time' => '05:30:00']]),
            '3' => new TourOperationalData('3', 'Référence non classée', operationalStatus: 'active'),
        ];
        $catalog = $this->createStub(TourCatalog::class);
        $catalog->method('all')->willReturnCallback(function (): array {
            if ($this->storageFailure) throw new \RuntimeException('private-secret mysql://user:password@server /srv/private');
            return array_values($this->tours);
        });
        $catalog->method('find')->willReturnCallback(function (string $id): ?TourOperationalData {
            ++$this->lookups;
            if ($this->storageFailure) throw new \RuntimeException('private-secret /srv/private');
            return $this->tours[$id] ?? null;
        });
        $catalog->method('isAvailable')->willReturn(true);
        static::getContainer()->set(TourCatalog::class,
            $this->name() === 'testRuntimeEmptyCatalogAndMissingDetailDoNotInventTours' ? new EmptyTourCatalog() : $catalog);
    }

    public static function urls(): iterable
    {
        yield 'listing' => ['/tours'];
        yield 'detail' => ['/tours/1'];
    }

    #[DataProvider('urls')]
    public function testAnonymousCannotReadTours(string $url): void
    {
        $this->client->request('GET', $url);
        self::assertResponseRedirects('/login');
        self::assertSame(0, $this->lookups);
        self::assertStringNotContainsString('Référence classique', $this->client->getResponse()->getContent());
    }

    public static function denied(): iterable
    {
        foreach (['primary', 'recovery', 'replacement', 'no_role', 'RESERVATIONS_MANAGER', 'SECURITY_ADMIN'] as $state) {
            foreach (self::urls() as $label => [$url]) yield $state.'/'.$label => [$state, $url];
        }
    }

    #[DataProvider('denied')]
    public function testExistingMfaAndPermissionVoterDeniesBeforeCatalog(string $state, string $url): void
    {
        if ($state === 'no_role') $this->role = 'NONE';
        elseif (isset(self::ROLES[$state])) $this->role = $state;
        $this->signIn(in_array($state, ['primary', 'recovery', 'replacement'], true) ? $state : 'normal');
        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->lookups);
        self::assertStringNotContainsString('Référence classique', $this->client->getResponse()->getContent());
    }

    public function testAuthorizedListingUsesFrenchOperationalDataAndEscapesLabels(): void
    {
        $this->signIn();
        $this->client->request('GET', '/tours');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'Tours');
        self::assertCount(3, $this->client->getCrawler()->filter('tr[data-tour-id]'));
        self::assertStringContainsString('Classique', $this->client->getResponse()->getContent());
        self::assertStringContainsString('Voyage organisé', $this->client->getResponse()->getContent());
        self::assertStringContainsString('Backend non raccordé', $this->client->getResponse()->getContent());
        self::assertStringContainsString('&lt;img', $this->client->getResponse()->getContent());
        self::assertSelectorNotExists('img');
        self::assertStringContainsString('no-store', $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertNotEmpty($this->client->getResponse()->headers->get('Content-Security-Policy'));
    }

    public function testOrganizedOnlyViewerSeesOnlyOrganizedAndCannotReadClassic(): void
    {
        $this->role = 'TEAM_MANAGER'; $this->signIn();
        $this->client->request('GET', '/tours');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->client->getCrawler()->filter('tr[data-tour-id="2"]'));
        self::assertCount(1, $this->client->getCrawler()->filter('tr[data-tour-id]'));
        $this->client->request('GET', '/tours/1');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/tours/3');
        self::assertResponseStatusCodeSame(403);
    }

    public function testRuntimeEmptyCatalogAndMissingDetailDoNotInventTours(): void
    {
        $this->signIn();
        $this->client->request('GET', '/tours');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[role="status"]', 'n’est pas encore raccordée');
        self::assertSelectorTextContains('.empty', 'Aucun tour disponible');
        self::assertCount(0, $this->client->getCrawler()->filter('tr[data-tour-id]'));
        $this->client->request('GET', '/tours/1');
        self::assertResponseStatusCodeSame(404);
        self::assertSelectorTextSame('[role="alert"]', 'Ce tour n’est pas disponible.');
    }

    public function testCatalogCannotSubstituteAnotherTourIdentity(): void
    {
        $this->tours['1'] = $this->tours['2'];
        $this->signIn();
        $this->client->request('GET', '/tours/1');
        self::assertResponseStatusCodeSame(503);
        self::assertStringNotContainsString('Référence organisée mémoire', $this->client->getResponse()->getContent());
    }

    #[DataProvider('urls')]
    public function testCatalogErrorsAreControlledWithoutTechnicalDisclosure(string $url): void
    {
        $this->storageFailure = true; $this->signIn();
        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(503);
        self::assertSelectorTextContains('[role="alert"]', 'temporairement indisponibles');
        foreach (['private-secret', 'mysql://', '/srv/private', 'password@server', 'RuntimeException'] as $secret) {
            self::assertStringNotContainsString($secret, $this->client->getResponse()->getContent());
        }
    }

    public static function ids(): iterable { yield 'Classic' => ['1']; yield 'Organized' => ['2']; }

    #[DataProvider('ids')]
    public function testDetailDisplaysAvailableOperationsAndNoDisabledAction(string $id): void
    {
        $this->signIn();
        $this->client->request('GET', '/tours/'.$id);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h2#identity', 'Fiche opérationnelle');
        self::assertStringContainsString('Le service de provisioning n’est pas encore raccordé.', $this->client->getResponse()->getContent());
        self::assertSelectorNotExists('form[action$="/provision"]');
        self::assertSame(1, $this->lookups);
        if ($id === '1') {
            self::assertStringContainsString('120 minutes', $this->client->getResponse()->getContent());
            self::assertStringContainsString('45.50 EUR', $this->client->getResponse()->getContent());
            self::assertStringContainsString('09:00:00', $this->client->getResponse()->getContent());
        } else {
            self::assertStringContainsString('2030-02-01', $this->client->getResponse()->getContent());
            self::assertStringContainsString('Capacité totale : 30', $this->client->getResponse()->getContent());
            self::assertStringContainsString('Point mémoire', $this->client->getResponse()->getContent());
        }
    }

    #[DataProvider('ids')]
    public function testAuthorizedDirectPostFailsClosedAndIgnoresCallerType(string $id): void
    {
        $this->signIn();
        $this->client->request('POST', '/tours/'.$id.'/provision', [
            '_csrf_token' => $this->csrf($id), 'type' => 'CLASSIC', 'product_id' => '999', 'status' => 'active',
        ]);
        self::assertResponseStatusCodeSame(503);
        self::assertSelectorTextSame('[role="alert"]', 'Le service de provisioning n’est pas encore raccordé.');
        self::assertSelectorNotExists('form[action$="/provision"]');
        self::assertSame(2, $this->lookups);
    }

    public function testReadOnlyRoleCannotReachProvisioner(): void
    {
        $this->role = 'AUDITOR'; $this->signIn();
        $backend = $this->createMock(ClassicTourProvisioningBackend::class);
        $backend->expects(self::never())->method('isAvailable');
        $backend->expects(self::never())->method('provision');
        static::getContainer()->set(ClassicTourProvisioningBackend::class, $backend);
        $this->client->request('POST', '/tours/1/provision', ['_csrf_token' => $this->csrf('1')]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(1, $this->lookups);
    }

    public static function invalidCsrf(): iterable { yield 'missing' => [[]]; yield 'invalid' => [['_csrf_token' => 'invalid']]; yield 'array' => [['_csrf_token' => ['invalid']]]; }

    #[DataProvider('invalidCsrf')]
    public function testMutationRequiresValidTourSpecificCsrf(array $fields): void
    {
        $this->signIn();
        $this->client->request('POST', '/tours/1/provision', $fields);
        self::assertResponseStatusCodeSame(403);
        self::assertSelectorTextSame('[role="alert"]', 'Action non autorisée.');
        self::assertSame(0, $this->lookups);
    }

    public function testCsrfCannotBeReusedForAnotherTour(): void
    {
        $this->signIn();
        $this->client->request('POST', '/tours/2/provision', ['_csrf_token' => $this->csrf('1')]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->lookups);
    }

    public function testButtonRequiresReadyStatePermissionAndAnAvailableBackend(): void
    {
        $backend = $this->createMock(ClassicTourProvisioningBackend::class);
        $backend->method('isAvailable')->willReturn(true);
        $backend->expects(self::never())->method('provision');
        static::getContainer()->set(ClassicTourProvisioningBackend::class, $backend);
        $this->signIn();
        $this->client->request('GET', '/tours/1');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[action="/tours/1/provision"] input[name="_csrf_token"]');
        self::assertSelectorTextContains('form[action="/tours/1/provision"] button', 'Provisionner');
        $this->role = 'AUDITOR';
        $this->client->request('GET', '/tours/1');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('form[action$="/provision"]');
    }

    public function testUnknownTypeCanBeViewedButNeverManaged(): void
    {
        $this->signIn();
        $this->client->request('GET', '/tours/3');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Type inconnu', $this->client->getResponse()->getContent());
        self::assertSelectorNotExists('form[action$="/provision"]');
        $this->client->request('POST', '/tours/3/provision', ['_csrf_token' => $this->csrf('3')]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testProvisioningRouteHasNoGetOrAlternateWriteMethod(): void
    {
        $this->signIn();
        foreach (['GET', 'PUT', 'DELETE'] as $method) {
            $this->client->request($method, '/tours/1/provision');
            self::assertResponseStatusCodeSame(405);
        }
        self::assertSame(0, $this->lookups);
    }

    private function signIn(string $mode = 'normal'): void
    {
        $session = $this->session();
        $mfa = new OpsMfaSessionState();
        $mfa->beginPrimary($session, $this->user);
        (new OpsSessionLifetimeGuard($this->clock))->beginAuthenticatedSession($session);
        if ($mode !== 'primary') $mfa->complete($session, $this->user, $this->clock->now());
        if ($mode === 'recovery') $session->set(OpsRecoverySessionState::KEY, []);
        if ($mode === 'replacement') $session->set(OpsTotpReplacementSessionState::KEY, []);
        $session->set('_security_main', serialize(new PostAuthenticationToken($this->user, 'main', $this->user->getRoles())));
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

    private function csrf(string $id): string
    {
        $session = $this->session();
        $request = Request::create('https://ops.example.invalid/tours/'.$id);
        $request->setSession($session);
        $stack = static::getContainer()->get(RequestStack::class);
        $stack->push($request);
        try {
            return static::getContainer()->get(CsrfTokenManagerInterface::class)->getToken('tour_provision:'.$id)->getValue();
        } finally {
            $session->save(); $stack->pop();
        }
    }
}
