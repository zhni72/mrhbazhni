<?php

declare(strict_types=1);

namespace App\Tests\Tours;

use App\Tours\{ProvisioningState, TourType};
use App\Tours\Api\{ApiErrorCode, OperationState, ProvisioningCommand, ProvisioningOperation, TourResponseMapper, ToursApiException};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ToursApiContractTest extends TestCase
{
    public static function types(): iterable { yield 'Classic' => ['CLASSIC']; yield 'Organized' => ['ORGANIZED']; }

    #[DataProvider('types')]
    public function testValidAuthoritativeMappingDoesNotComputeBusinessRules(string $type): void
    {
        $snapshot = (new TourResponseMapper())->tour(ApiContractFixture::tour($type));
        self::assertSame(TourType::from($type), $snapshot->data->type);
        self::assertSame('9', $snapshot->data->id);
        self::assertSame('17', $snapshot->data->productId);
        self::assertSame('55.00', $snapshot->data->adultPrice);
        self::assertSame('27.50', $snapshot->data->childPrice);
        self::assertSame('rev_17', $snapshot->revision);
        self::assertSame('Africa/Casablanca', $snapshot->timezone);
        self::assertSame(ProvisioningState::READY, $snapshot->data->provisioningState);
        if ($type === 'ORGANIZED') {
            self::assertSame(9, $snapshot->data->maxCapacity);
            self::assertSame(30, $snapshot->data->departures[0]['capacity_total']);
            self::assertSame('Point mémoire', $snapshot->data->pickups[0]['meeting_point']);
        }
    }

    public static function missing(): iterable
    {
        foreach (array_keys(ApiContractFixture::tour()) as $field) yield $field => [$field];
    }

    #[DataProvider('missing')]
    public function testEveryRequiredFieldMustExistIncludingNullableFields(string $field): void
    {
        $body = ApiContractFixture::tour(); unset($body[$field]);
        $this->expectExceptionObject(new ToursApiException(ApiErrorCode::INVALID_RESPONSE));
        (new TourResponseMapper())->tour($body);
    }

    public static function invalidTours(): iterable
    {
        yield 'UNKNOWN' => [['type' => 'UNKNOWN']];
        yield 'invalid type' => [['type' => 'private']];
        yield 'lowercase type' => [['type' => 'classic']];
        yield 'array type' => [['type' => ['ORGANIZED']]];
        yield 'integer id' => [['id' => 9]];
        yield 'leading zero' => [['id' => '09']];
        yield 'bad revision' => [['revision' => '../../secret']];
        yield 'bad state' => [['provisioning_state' => 'SUCCEEDED']];
        yield 'float money' => [['adult_price' => 55.0]];
        yield 'bad precision' => [['adult_price' => '55.5']];
        yield 'negative money' => [['child_price' => '-1.00']];
        yield 'missing currency' => [['currency' => null]];
        yield 'negative duration' => [['duration_minutes' => -1]];
        yield 'float capacity' => [['min_capacity' => 2.0]];
        yield 'bad currency' => [['currency' => 'eur']];
        yield 'blank label' => [['operational_label' => '   ']];
        yield 'control label' => [['operational_label' => "secret\npath"]];
        yield 'invalid zone' => [['timezone' => 'Mars/Space']];
        yield 'null list' => [['slots' => null]];
        yield 'bad clock' => [['slots' => [['id' => '1', 'start_time' => '24:00:00', 'end_time' => '25:00:00', 'status' => 'active']]]];
        yield 'minute overflow' => [['pickups' => [['id' => '1', 'city' => 'Fès', 'meeting_point' => 'Point', 'pickup_time' => '12:60:00']]]];
        yield 'invalid date' => [['departures' => [['id' => '1', 'departure_date' => '2030-02-30', 'reference_start_time' => '06:00:00', 'capacity_total' => 30, 'status' => 'open']]]];
        yield 'unknown departure status' => [['departures' => [['id' => '1', 'departure_date' => '2030-02-01', 'reference_start_time' => '06:00:00', 'capacity_total' => 30, 'status' => 'available']]]];
    }

    #[DataProvider('invalidTours')]
    public function testMalformedOperationalValuesAreNotDefaulted(array $overrides): void
    {
        $this->expectExceptionObject(new ToursApiException(ApiErrorCode::INVALID_RESPONSE));
        (new TourResponseMapper())->tour(ApiContractFixture::tour('CLASSIC', $overrides));
    }

    public static function editorial(): iterable
    {
        foreach (['title', 'content', 'seo', 'media', 'password', '_mzh_experience_type'] as $field) yield $field => [$field];
    }

    #[DataProvider('editorial')]
    public function testUnexpectedEditorialAndSecretFieldsAreRejected(string $field): void
    {
        $this->expectExceptionObject(new ToursApiException(ApiErrorCode::INVALID_RESPONSE));
        (new TourResponseMapper())->tour(ApiContractFixture::tour('CLASSIC', [$field => 'secret canary']));
    }

    public function testUnknownNestedPropertiesAreRejected(): void
    {
        $body = ApiContractFixture::tour('ORGANIZED');
        $body['pickups'][0]['customer_email'] = 'secret@example.invalid';
        $this->expectExceptionObject(new ToursApiException(ApiErrorCode::INVALID_RESPONSE));
        (new TourResponseMapper())->tour($body);
    }

    public function testUnknownNullableValuesRemainUnknownAndPricesRemainStrings(): void
    {
        $body = ApiContractFixture::tour('CLASSIC', ['provisioning_state' => 'UNKNOWN', 'operational_status' => null,
            'product_id' => null, 'duration_minutes' => null, 'min_capacity' => null, 'max_capacity' => null,
            'adult_price' => null, 'child_price' => null, 'currency' => null]);
        $data = (new TourResponseMapper())->tour($body)->data;
        self::assertNull($data->adultPrice); self::assertNull($data->durationMinutes);
        self::assertSame(ProvisioningState::UNKNOWN, $data->provisioningState);
    }

    public static function invalidPages(): iterable
    {
        $tour = ApiContractFixture::tour();
        yield 'missing cursor' => [['items' => [$tour]]];
        yield 'duplicate id' => [['items' => [$tour, $tour], 'next_cursor' => null]];
        yield 'bad cursor' => [['items' => [], 'next_cursor' => 'https://foreign.invalid']];
        yield 'not a list' => [['items' => ['x' => $tour], 'next_cursor' => null]];
        yield 'unexpected editorial' => [['items' => [], 'next_cursor' => null, 'seo' => []]];
    }

    #[DataProvider('invalidPages')]
    public function testCatalogEnvelopeAndDuplicateIdentityFailClosed(array $body): void
    {
        $this->expectExceptionObject(new ToursApiException(ApiErrorCode::INVALID_RESPONSE));
        (new TourResponseMapper())->page($body);
    }

    public static function states(): iterable
    {
        foreach (OperationState::cases() as $state) yield $state->value => [$state->value];
    }

    #[DataProvider('states')]
    public function testOperationStatesHaveDistinctTypedMeanings(string $state): void
    {
        $operation = ProvisioningOperation::fromArray(ApiContractFixture::operation($state));
        self::assertSame(OperationState::from($state), $operation->state);
        self::assertSame($operation->state->isTerminal(), $operation->completedAt !== null);
        self::assertSame('rev_17', $operation->expectedRevision);
    }

    public static function malformedOperations(): iterable
    {
        yield 'unknown is client-only' => [['state' => 'UNKNOWN']];
        yield 'pending completed' => [['completed_at' => '2030-03-01T12:00:01.000000Z']];
        yield 'pending result' => [['result_code' => 'PROVISIONING_FAILED']];
        yield 'success no completion' => [['state' => 'SUCCEEDED', 'result_code' => 'PROVISIONING_SUCCEEDED', 'authoritative_revision' => 'rev_18']];
        yield 'failed unproven code' => [['state' => 'FAILED', 'completed_at' => '2030-03-01T12:00:01.000000Z', 'result_code' => 'BACKEND_UNAVAILABLE']];
        yield 'completion before creation' => [['state' => 'FAILED', 'completed_at' => '2030-03-01T11:59:59.999999Z', 'result_code' => 'PROVISIONING_FAILED']];
        yield 'non UTC' => [['created_at' => '2030-03-01T12:00:00.000000+01:00']];
        yield 'bad leap day' => [['created_at' => '2030-02-29T12:00:00.000000Z']];
        yield 'technical result' => [['state' => 'REJECTED', 'completed_at' => '2030-03-01T12:00:01.000000Z', 'result_code' => 'SQLSTATE private-secret']];
        yield 'secret property' => [['stack_trace' => 'private-secret']];
        yield 'bad uuid' => [['operation_id' => '../secret']];
        yield 'empty revision' => [['expected_revision' => '']];
    }

    #[DataProvider('malformedOperations')]
    public function testMalformedOrAmbiguousDataCannotClaimAnOperationOutcome(array $overrides): void
    {
        $this->expectExceptionObject(new ToursApiException(ApiErrorCode::INVALID_RESPONSE));
        ProvisioningOperation::fromArray(ApiContractFixture::operation('PENDING', $overrides));
    }

    public function testSucceededRequiresAnAdvancedAuthoritativeRevision(): void
    {
        $this->expectExceptionObject(new ToursApiException(ApiErrorCode::INVALID_RESPONSE));
        ProvisioningOperation::fromArray(ApiContractFixture::operation('SUCCEEDED', ['authoritative_revision' => 'rev_17']));
    }

    public function testCommandIdentityAndBodyAreStableAndMinimal(): void
    {
        $snapshot = (new TourResponseMapper())->tour(ApiContractFixture::tour('ORGANIZED'));
        $planned = ProvisioningCommand::plan($snapshot);
        $same = new ProvisioningCommand($planned->operationId, $planned->tourId, $planned->expectedRevision);
        self::assertSame($planned->path(), $same->path());
        self::assertSame(['tour_id' => '9', 'expected_revision' => 'rev_17'], $same->body());
        self::assertMatchesRegularExpression('/^[a-f0-9-]{36}$/', $planned->operationId);
        self::assertNotSame($planned->operationId, ProvisioningCommand::plan($snapshot)->operationId);
    }

    public function testInvalidClientCommandIsNotSerialized(): void
    {
        $this->expectExceptionObject(new ToursApiException(ApiErrorCode::INVALID_REQUEST));
        new ProvisioningCommand('browser-not-a-uuid', '9', 'rev_17');
    }

    public function testOpenApiReflectsTheModeledContractAndOnlyFourOperations(): void
    {
        $schema = json_decode(file_get_contents(dirname(__DIR__, 2).'/docs/api/tours-provisioning-v1.openapi.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('3.1.0', $schema['openapi']);
        self::assertSame([['url' => 'https://api.mrhbazhni.com']], $schema['servers']);
        self::assertSame([['ServiceBearer' => []]], $schema['security']);
        self::assertSame('bearer', $schema['components']['securitySchemes']['ServiceBearer']['scheme']);
        self::assertSame(['/v1/tours', '/v1/tours/{tourId}', '/v1/provisioning-operations/{operationId}'], array_keys($schema['paths']));
        $operations = 0;
        foreach ($schema['paths'] as $path) {
            foreach ($path as $method => $operation) {
                if ($method === 'parameters') continue;
                self::assertContains($method, ['get', 'put']); ++$operations;
                self::assertNotEmpty($operation['x-required-service-scopes']);
                foreach ($operation['responses'] as $status => $response) {
                    if ((int) $status < 400) continue;
                    $codes = $response['content']['application/json']['schema']['properties']['error']['properties']['code']['enum'];
                    foreach ($codes as $code) self::assertSame((int) $status, ApiErrorCode::from($code)->httpStatus());
                }
            }
        }
        self::assertSame(4, $operations);
        $types = $schema['components']['schemas'];
        foreach (['Tour' => ApiContractFixture::tour('ORGANIZED'), 'Operation' => ApiContractFixture::operation(),
            'Command' => ['tour_id' => '9', 'expected_revision' => 'rev_17']] as $name => $fixture) {
            self::assertSame(array_keys($fixture), $types[$name]['required']);
            self::assertSame(array_keys($fixture), array_keys($types[$name]['properties']));
            self::assertFalse($types[$name]['additionalProperties']);
        }
        self::assertSame(['CLASSIC', 'ORGANIZED'], $types['Tour']['properties']['type']['enum']);
        self::assertSame(array_column(OperationState::cases(), 'value'), $types['Operation']['properties']['state']['enum']);
        $put = $schema['paths']['/v1/provisioning-operations/{operationId}']['put'];
        self::assertSame('PENDING', $put['responses']['201']['content']['application/json']['schema']['allOf'][1]['properties']['state']['const']);
        $this->checkReferences($schema, $types);
    }

    private function checkReferences(array $node, array $types): void
    {
        foreach ($node as $key => $value) {
            if ($key === '$ref') {
                self::assertStringStartsWith('#/components/schemas/', $value);
                self::assertArrayHasKey(substr($value, strlen('#/components/schemas/')), $types);
            } elseif (is_array($value)) {
                $this->checkReferences($value, $types);
            }
        }
    }
}
