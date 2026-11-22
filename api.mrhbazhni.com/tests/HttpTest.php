<?php

declare(strict_types=1);

namespace Mrhbazhni\ToursApi\Tests;

use Mrhbazhni\ToursApi\Application\DisabledExecutionWorker;
use Mrhbazhni\ToursApi\Infrastructure\{DisabledClassicExecutor, DisabledOrganizedExecutor, DisabledTourRepository};
use Mrhbazhni\ToursApi\Kernel;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\{Request, Response};

final class HttpTest extends DatabaseTestCase
{
    private ?Kernel $kernel = null;

    protected function tearDown(): void
    {
        $this->kernel?->shutdown(); $this->kernel = null;
        parent::tearDown();
    }

    private function request(string $method, string $path, mixed $body = null, ?string $token = Fixture::TOKEN, bool $https = true, string $type = 'application/json'): Response
    {
        $this->kernel ??= new Kernel('test', false);
        $server = ['HTTPS' => $https ? 'on' : 'off', 'HTTP_HOST' => 'api.local.invalid', 'CONTENT_TYPE' => $type];
        if ($token !== null) $server['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
        $content = is_string($body) ? $body : ($body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR));
        $request = Request::create($path, $method, [], [], [], $server, $content);
        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);
        self::assertStringContainsString('application/json', $response->headers->get('Content-Type'));
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        self::assertSame([], $response->headers->getCookies());
        foreach ([Fixture::TOKEN, Fixture::READ_TOKEN, Fixture::WRITE_TOKEN, 'password', 'SQLSTATE', '/app/', 'Stack trace'] as $secret) self::assertStringNotContainsString($secret, $response->getContent());
        return $response;
    }

    private function body(Response $response): array { return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR); }
    private function path(): string { return '/v1/provisioning-operations/'.Fixture::ID; }
    private function command(): array { return ['tour_id' => '9', 'expected_revision' => 'rev_17']; }

    public function testAuthAndScopeBoundaryIsStatelessAndFailClosed(): void
    {
        self::assertSame(401, $this->request('GET', '/v1/tours', token: null)->getStatusCode());
        self::assertSame(401, $this->request('GET', '/v1/tours', token: str_repeat('x', 40))->getStatusCode());
        self::assertSame(403, $this->request('PUT', $this->path(), $this->command(), Fixture::READ_TOKEN)->getStatusCode());
        self::assertSame(403, $this->request('GET', $this->path(), token: Fixture::WRITE_TOKEN)->getStatusCode());
        self::assertSame(403, $this->request('GET', '/v1/tours', https: false)->getStatusCode());
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM provisioning_operations'));
        Fixture::environment('API_SERVICE_CREDENTIALS', '[]');
        $this->kernel?->shutdown(); $this->kernel = null;
        self::assertSame(401, $this->request('GET', '/v1/tours')->getStatusCode());
    }

    public function testRuntimeToursRemainUnavailableRatherThanInventingData(): void
    {
        foreach (['/v1/tours', '/v1/tours/9'] as $path) {
            $response = $this->request('GET', $path);
            self::assertSame(503, $response->getStatusCode());
            self::assertSame(['error' => ['code' => 'BACKEND_UNAVAILABLE']], $this->body($response));
        }
    }

    public function testAdmissionReplayConflictAndGetRecoveryAfterDiscardedResponse(): void
    {
        $first = $this->request('PUT', $this->path(), $this->command());
        self::assertSame(201, $first->getStatusCode());
        self::assertSame($this->path(), $first->headers->get('Location'));
        $snapshot = $this->body($first);
        self::assertSame('PENDING', $snapshot['state']);
        // Simulate a client that never received the first response.
        $read = $this->request('GET', $this->path(), token: Fixture::READ_TOKEN);
        self::assertSame(200, $read->getStatusCode()); self::assertSame($snapshot, $this->body($read));
        $retry = $this->request('PUT', $this->path(), $this->command());
        self::assertSame(200, $retry->getStatusCode()); self::assertSame($snapshot, $this->body($retry));
        $different = $this->request('PUT', $this->path(), ['tour_id' => '10', 'expected_revision' => 'rev_99']);
        self::assertSame(409, $different->getStatusCode());
        self::assertSame(['error' => ['code' => 'OPERATION_ID_CONFLICT']], $this->body($different));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM provisioning_operations'));
    }

    public function testUnknownGetNeverCreatesAnOperationAndOwnershipIsHidden(): void
    {
        self::assertSame(404, $this->request('GET', $this->path())->getStatusCode());
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM provisioning_operations'));
        $this->request('PUT', $this->path(), $this->command());
        self::assertSame(404, $this->request('GET', $this->path(), token: Fixture::OTHER_TOKEN)->getStatusCode());
        self::assertSame(404, $this->request('PUT', $this->path(), $this->command(), Fixture::OTHER_TOKEN)->getStatusCode());
        self::assertSame(200, $this->request('GET', $this->path(), token: Fixture::READ_TOKEN)->getStatusCode());
    }

    public function testLegacyCoarseScopeAndCredentialRotationKeepTheSameOwner(): void
    {
        self::assertSame(201, $this->request('PUT', $this->path(), $this->command(), Fixture::WRITE_TOKEN)->getStatusCode());
        self::assertSame(200, $this->request('GET', $this->path(), token: Fixture::LEGACY_TOKEN)->getStatusCode());
        self::assertSame(200, $this->request('PUT', $this->path(), $this->command(), Fixture::LEGACY_TOKEN)->getStatusCode());
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM provisioning_operations'));
    }

    public function testDisabledWorkerSettlesOnceWithoutAnySuccessAndTerminalReplayIs409(): void
    {
        $this->request('PUT', $this->path(), $this->command());
        $worker = new DisabledExecutionWorker($this->repository, new DisabledTourRepository(), new DisabledClassicExecutor(), new DisabledOrganizedExecutor());
        self::assertTrue($worker->runOne()); self::assertFalse($worker->runOne());
        $response = $this->request('GET', $this->path());
        self::assertSame(200, $response->getStatusCode()); $operation = $this->body($response);
        self::assertSame('FAILED', $operation['state']);
        self::assertSame('PROVISIONING_FAILED', $operation['result_code']);
        self::assertNotNull($operation['completed_at']); self::assertNull($operation['authoritative_revision']);
        $retry = $this->request('PUT', $this->path(), $this->command());
        self::assertSame(409, $retry->getStatusCode()); self::assertSame($operation, $this->body($retry)['operation']);
        self::assertFalse($worker->runOne());
    }

    public static function invalidRequests(): iterable
    {
        $path = '/v1/provisioning-operations/'.Fixture::ID;
        foreach (['', 'not-json', 'null', '[]', '{}', '{"tour_id":9,"expected_revision":"x"}', '{"tour_id":"9","expected_revision":"x","type":"CLASSIC"}', '{"tour_id":"9"}', str_repeat('x', 4097)] as $body) yield ['PUT', $path, $body];
        yield ['PUT', '/v1/provisioning-operations/bad-id', '{}'];
        yield ['GET', '/v1/provisioning-operations/bad-id', null];
        yield ['GET', '/v1/tours/0', null];
        yield ['GET', '/v1/tours?limit[]=1', null];
        yield ['GET', '/v1/tours?limit=0', null];
        yield ['GET', '/v1/tours?cursor[]=x', null];
        yield ['GET', '/v1/tours?editorial=x', null];
        yield ['GET', $path.'?anything=x', null];
        yield ['POST', $path, '{}'];
    }

    #[DataProvider('invalidRequests')]
    public function testInvalidInputsCannotCreateData(string $method, string $path, mixed $body): void
    {
        $response = $this->request($method, $path, $body);
        self::assertSame(400, $response->getStatusCode()); self::assertSame(['error' => ['code' => 'INVALID_REQUEST']], $this->body($response));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM provisioning_operations'));
    }

    public function testInvalidContentTypeAndDatabaseErrorsNeverLeak(): void
    {
        self::assertSame(400, $this->request('PUT', $this->path(), $this->command(), type: 'text/plain')->getStatusCode());
        $this->db->executeStatement("CREATE TRIGGER qa_reject_insert BEFORE INSERT ON provisioning_operations FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'private-dsn-secret-path'");
        try {
            $response = $this->request('PUT', $this->path(), $this->command());
            self::assertSame(503, $response->getStatusCode());
            self::assertSame(['error' => ['code' => 'BACKEND_UNAVAILABLE']], $this->body($response));
            self::assertStringNotContainsString('private-dsn-secret-path', $response->getContent());
        } finally { $this->db->executeStatement('DROP TRIGGER qa_reject_insert'); }
    }

    public function testExactlyFourRuntimeOperationsAndFrozen3A2Compatibility(): void
    {
        $response = $this->request('PUT', $this->path(), $this->command());
        $routes = [];
        foreach ($this->kernel->getContainer()->get('router')->getRouteCollection() as $name => $route) if (str_starts_with($name, 'api_')) $routes[] = [$route->getPath(), $route->getMethods()];
        self::assertCount(4, $routes);
        $reference = $_SERVER['API_OPS_CONTRACT_ROOT'] ?? '';
        self::assertFileExists($reference.'/docs/api/tours-provisioning-v1.openapi.json');
        $loader = new \Composer\Autoload\ClassLoader();
        $loader->addPsr4('App\\Tours\\', $reference.'/src/Tours'); $loader->register();
        try {
            $operation = \App\Tours\Api\ProvisioningOperation::fromArray($this->body($response));
            self::assertSame('PENDING', $operation->state->value);
            $spec = json_decode(file_get_contents($reference.'/docs/api/tours-provisioning-v1.openapi.json'), true, flags: JSON_THROW_ON_ERROR);
            foreach ($routes as [$path, $methods]) foreach ($methods as $method) self::assertArrayHasKey(strtolower($method), $spec['paths'][$path]);
        } finally { $loader->unregister(); }
    }
}
