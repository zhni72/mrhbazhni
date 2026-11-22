<?php

declare(strict_types=1);

namespace App\Tests\Tours;

use App\Tours\{ProvisioningResult, TourType};
use App\Tours\Api\{ApiErrorCode, ApiResponse, DisabledToursApiTransport, OperationState, PreparedApiTourCatalog,
    PreparedClassicTourBackend, PreparedOrganizedTripBackend, ProvisioningCommand, TourResponseMapper,
    ToursApiClient, ToursApiException};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

final class ToursApiOperationTest extends TestCase
{
    private function command(): ProvisioningCommand
    {
        return new ProvisioningCommand(ApiContractFixture::OPERATION_ID, '9', 'rev_17');
    }

    public function testLostPutResponseIsRecoveredOnlyByOriginalIdentity(): void
    {
        $transport = ApiContractFixture::transport(new \RuntimeException('private credential SQL server path'),
            new ApiResponse(200, ApiContractFixture::operation('SUCCEEDED')));
        $api = new ToursApiClient($transport);
        $command = $this->command();
        $unknown = $api->submit($command);
        self::assertTrue($unknown->outcomeUnknown);
        self::assertSame($command, $unknown->command);
        self::assertNull($unknown->operation);
        self::assertSame(ApiErrorCode::BACKEND_UNAVAILABLE, $unknown->error);
        self::assertCount(1, $transport->calls);
        $resolved = $api->recover($unknown->command);
        self::assertFalse($resolved->outcomeUnknown);
        self::assertSame(OperationState::SUCCEEDED, $resolved->operation->state);
        self::assertSame($command, $resolved->command);
        self::assertSame([
            ['method' => 'PUT', 'path' => $command->path(), 'body' => $command->body()],
            ['method' => 'GET', 'path' => $command->path(), 'body' => null],
        ], $transport->calls);
    }

    public function testRepeatedExplicitPutRepresentsTheSameBusinessIntent(): void
    {
        $transport = ApiContractFixture::transport(new ApiResponse(201, ApiContractFixture::operation()),
            new ApiResponse(200, ApiContractFixture::operation('RUNNING')));
        $api = new ToursApiClient($transport); $command = $this->command();
        self::assertSame(OperationState::PENDING, $api->submit($command)->operation->state);
        self::assertSame(OperationState::RUNNING, $api->submit($command)->operation->state);
        self::assertCount(2, $transport->calls);
        self::assertSame($transport->calls[0], $transport->calls[1]);
    }

    public function testRecovery404RemainsUncertainAndCanLaterResolveWithoutNewPut(): void
    {
        $transport = ApiContractFixture::transport(
            new ApiResponse(404, ['error' => ['code' => 'OPERATION_NOT_FOUND']]),
            new ApiResponse(200, ApiContractFixture::operation('SUCCEEDED')));
        $api = new ToursApiClient($transport); $command = $this->command();
        $first = $api->recover($command);
        self::assertTrue($first->outcomeUnknown);
        self::assertNull($first->operation);
        self::assertSame(ApiErrorCode::OPERATION_NOT_FOUND, $first->error);
        self::assertSame(OperationState::SUCCEEDED, $api->recover($command)->operation->state);
        self::assertSame(['GET', 'GET'], array_column($transport->calls, 'method'));
        self::assertSame([$command->path(), $command->path()], array_column($transport->calls, 'path'));
    }

    public static function uncertainResponses(): iterable
    {
        yield '503' => [new ApiResponse(503, ['error' => ['code' => 'BACKEND_UNAVAILABLE']])];
        yield 'bad JSON shape' => [new ApiResponse(200, ['ok' => true])];
        yield 'HTML gateway failure' => [new ApiResponse(502, ['message' => 'private-secret'], 'text/html')];
        yield 'redirect' => [new ApiResponse(302, ['error' => ['code' => 'BACKEND_UNAVAILABLE']])];
        yield '204 without result' => [new ApiResponse(204, [])];
        yield 'failed hidden by 200' => [new ApiResponse(200, ApiContractFixture::operation('FAILED'))];
        yield 'rejected hidden by 200' => [new ApiResponse(200, ApiContractFixture::operation('REJECTED'))];
        yield '201 is admission not success' => [new ApiResponse(201, ApiContractFixture::operation('SUCCEEDED'))];
        yield 'wrong operation binding' => [new ApiResponse(201, ApiContractFixture::operation('PENDING', ['operation_id' => ApiContractFixture::OTHER_ID]))];
        yield 'wrong tour binding' => [new ApiResponse(201, ApiContractFixture::operation('PENDING', ['tour_id' => '10']))];
        yield 'wrong original revision' => [new ApiResponse(201, ApiContractFixture::operation('PENDING', ['expected_revision' => 'rev_99']))];
        yield 'technical error text' => [new ApiResponse(503, ['error' => ['code' => 'BACKEND_UNAVAILABLE', 'message' => 'private-secret']])];
    }

    #[DataProvider('uncertainResponses')]
    public function testUncertainPutNeverCreatesFailedOrAutomaticallyRetries(ApiResponse $response): void
    {
        $transport = ApiContractFixture::transport($response);
        $command = $this->command();
        $outcome = (new ToursApiClient($transport))->submit($command);
        self::assertTrue($outcome->outcomeUnknown);
        self::assertNull($outcome->operation);
        self::assertSame($command, $outcome->command);
        self::assertCount(1, $transport->calls);
    }

    public static function preAdmissionErrors(): iterable
    {
        foreach (['INVALID_REQUEST', 'UNAUTHENTICATED', 'FORBIDDEN', 'TOUR_NOT_FOUND',
            'UNKNOWN_TOUR_TYPE', 'PROVISIONING_NOT_READY', 'REVISION_CONFLICT',
            'PROVISIONING_ALREADY_COMPLETED', 'PROVISIONING_REJECTED', 'OPERATION_ID_CONFLICT'] as $code) yield $code => [$code];
    }

    #[DataProvider('preAdmissionErrors')]
    public function testExplicitPreAdmissionRefusalsAreTypedWithoutInventingFailedState(string $code): void
    {
        $error = ApiErrorCode::from($code);
        $transport = ApiContractFixture::transport(new ApiResponse($error->httpStatus(), ['error' => ['code' => $code]]));
        $command = $this->command(); $outcome = (new ToursApiClient($transport))->submit($command);
        self::assertFalse($outcome->outcomeUnknown);
        self::assertSame($error, $outcome->error);
        self::assertNull($outcome->operation);
        self::assertSame($command, $outcome->command);
        self::assertCount(1, $transport->calls);
    }

    public static function terminalErrors(): iterable
    {
        yield 'Rejected' => ['REJECTED', 'PROVISIONING_NOT_READY'];
        yield 'Failed definite rollback' => ['FAILED', 'PROVISIONING_FAILED'];
    }

    #[DataProvider('terminalErrors')]
    public function testExplicitTerminalErrorIncludesTheMatchingDurableOperation(string $state, string $code): void
    {
        $error = ApiErrorCode::from($code);
        $transport = ApiContractFixture::transport(new ApiResponse($error->httpStatus(), [
            'error' => ['code' => $code], 'operation' => ApiContractFixture::operation($state),
        ]));
        $outcome = (new ToursApiClient($transport))->submit($this->command());
        self::assertFalse($outcome->outcomeUnknown);
        self::assertSame(OperationState::from($state), $outcome->operation->state);
        self::assertSame($code, $outcome->operation->resultCode);
        self::assertNull($outcome->error);
    }

    public static function recoveryErrors(): iterable
    {
        foreach (['UNAUTHENTICATED', 'FORBIDDEN', 'BACKEND_UNAVAILABLE'] as $code) yield $code => [$code];
    }

    #[DataProvider('recoveryErrors')]
    public function testRecoveryFailureDoesNotEraseTheOriginalUncertainIntent(string $code): void
    {
        $error = ApiErrorCode::from($code);
        $transport = ApiContractFixture::transport(new ApiResponse($error->httpStatus(), ['error' => ['code' => $code]]));
        $outcome = (new ToursApiClient($transport))->recover($this->command());
        self::assertTrue($outcome->outcomeUnknown); self::assertNull($outcome->operation);
        self::assertSame($error, $outcome->error);
        self::assertSame(['GET'], array_column($transport->calls, 'method'));
    }

    public function testGetCanReadFailedAsAResourceWithoutClaimingMutationSuccess(): void
    {
        $transport = ApiContractFixture::transport(new ApiResponse(200, ApiContractFixture::operation('FAILED')));
        $operation = (new ToursApiClient($transport))->operation(ApiContractFixture::OPERATION_ID);
        self::assertSame(OperationState::FAILED, $operation->state);
        self::assertSame('PROVISIONING_FAILED', $operation->resultCode);
        self::assertSame('GET', $transport->calls[0]['method']);
    }

    public function testCatalogAdapterMapsDistinctPagesWithoutEditorialPayload(): void
    {
        $transport = ApiContractFixture::transport(
            new ApiResponse(200, ['items' => [ApiContractFixture::tour()], 'next_cursor' => 'page_2']),
            new ApiResponse(200, ['items' => [ApiContractFixture::tour('ORGANIZED', ['id' => '10'])], 'next_cursor' => null]));
        $catalog = new PreparedApiTourCatalog(new ToursApiClient($transport), true);
        $tours = $catalog->all();
        self::assertSame(['9', '10'], array_column($tours, 'id'));
        self::assertSame([TourType::CLASSIC, TourType::ORGANIZED], array_column($tours, 'type'));
        self::assertSame(['/v1/tours?limit=100', '/v1/tours?limit=100&cursor=page_2'], array_column($transport->calls, 'path'));
        self::assertSame(['GET', 'GET'], array_column($transport->calls, 'method'));
    }

    public static function pageFailures(): iterable
    {
        yield 'duplicate across pages' => [true];
        yield 'cursor cycle' => [false];
    }

    #[DataProvider('pageFailures')]
    public function testPreparedCatalogNeverReturnsPartialOrCyclicData(bool $duplicate): void
    {
        $transport = ApiContractFixture::transport(
            new ApiResponse(200, ['items' => [ApiContractFixture::tour()], 'next_cursor' => 'page_2']),
            new ApiResponse(200, ['items' => $duplicate ? [ApiContractFixture::tour()] : [], 'next_cursor' => $duplicate ? null : 'page_2']));
        $this->expectExceptionObject(new ToursApiException(ApiErrorCode::INVALID_RESPONSE));
        (new PreparedApiTourCatalog(new ToursApiClient($transport), true))->all();
    }

    public function testDetailUsesAuthoritativeIdentityAndRevision(): void
    {
        $transport = ApiContractFixture::transport(new ApiResponse(200, ApiContractFixture::tour('ORGANIZED')));
        $tour = (new ToursApiClient($transport))->tour('9');
        $command = (new PreparedOrganizedTripBackend())->command($tour, ApiContractFixture::OPERATION_ID);
        self::assertSame(['tour_id' => '9', 'expected_revision' => 'rev_17'], $command->body());
        self::assertSame('/v1/tours/9', $transport->calls[0]['path']);
    }

    public function testDefaultAdaptersAndTransportRemainDisabledAndUnwired(): void
    {
        $transport = ApiContractFixture::transport();
        $api = new ToursApiClient($transport);
        $catalog = new PreparedApiTourCatalog($api);
        self::assertFalse($catalog->isAvailable()); self::assertSame([], $catalog->all()); self::assertNull($catalog->find('9'));
        self::assertSame([], $transport->calls);
        $mapper = new TourResponseMapper();
        $classic = $mapper->tour(ApiContractFixture::tour());
        $organized = $mapper->tour(ApiContractFixture::tour('ORGANIZED'));
        foreach ([new PreparedClassicTourBackend(), new PreparedOrganizedTripBackend()] as $backend) {
            self::assertFalse($backend->isAvailable());
            self::assertSame(ProvisioningResult::BACKEND_UNAVAILABLE, $backend->provision($classic->data));
        }
        self::assertSame(['tour_id' => '9', 'expected_revision' => 'rev_17'],
            (new PreparedClassicTourBackend())->command($classic, ApiContractFixture::OPERATION_ID)->body());
        $result = (new ToursApiClient())->submit($this->command());
        self::assertTrue($result->outcomeUnknown);
        self::assertSame(ApiErrorCode::BACKEND_UNAVAILABLE, $result->error);
        foreach ([ToursApiClient::class, PreparedApiTourCatalog::class, PreparedClassicTourBackend::class,
            PreparedOrganizedTripBackend::class, DisabledToursApiTransport::class, TourResponseMapper::class] as $class) {
            self::assertNotEmpty((new \ReflectionClass($class))->getAttributes(Exclude::class));
        }
    }

    public function testPreparedBranchCannotAcceptTheOtherAuthoritativeType(): void
    {
        $this->expectExceptionObject(new ToursApiException(ApiErrorCode::UNKNOWN_TOUR_TYPE));
        (new PreparedClassicTourBackend())->command((new TourResponseMapper())->tour(ApiContractFixture::tour('ORGANIZED')), ApiContractFixture::OPERATION_ID);
    }

    public function testRawTransportErrorCannotEscapeIntoApplicationError(): void
    {
        $transport = ApiContractFixture::transport(new \RuntimeException('private-secret DSN /srv/private trace'));
        try {
            (new ToursApiClient($transport))->tour('9');
            self::fail('Must fail closed.');
        } catch (ToursApiException $error) {
            self::assertSame(ApiErrorCode::BACKEND_UNAVAILABLE, $error->reason);
            self::assertNull($error->getPrevious());
            self::assertStringNotContainsString('private-secret', $error->getMessage());
            self::assertStringNotContainsString('/srv/private', $error->getMessage());
        }
        self::assertCount(1, $transport->calls);
    }

    public function testWrongDetailIdentityIsNotMappedToTheRequestedTour(): void
    {
        $transport = ApiContractFixture::transport(new ApiResponse(200, ApiContractFixture::tour('CLASSIC', ['id' => '10'])));
        $this->expectExceptionObject(new ToursApiException(ApiErrorCode::INVALID_RESPONSE));
        (new ToursApiClient($transport))->tour('9');
    }

    public function testOperationBindingMismatchNeverResolvesUnknownOutcome(): void
    {
        $transport = ApiContractFixture::transport(new ApiResponse(200, ApiContractFixture::operation('SUCCEEDED', ['tour_id' => '10'])));
        $outcome = (new ToursApiClient($transport))->recover($this->command());
        self::assertTrue($outcome->outcomeUnknown);
        self::assertSame(ApiErrorCode::INVALID_RESPONSE, $outcome->error);
        self::assertNull($outcome->operation);
    }

    public function testRuntimeContractContainsNoNetworkOrWordPressImplementation(): void
    {
        foreach (glob(dirname(__DIR__, 2).'/src/Tours/Api/*.php') as $file) {
            $source = file_get_contents($file);
            self::assertDoesNotMatchRegularExpression('/wp-load|wc_get_product|wpdb|mysqli|PDO|HttpClientInterface|curl_|file_get_contents|fsockopen|INSERT INTO|DELETE FROM|beginTransaction/', $source);
        }
    }
}
