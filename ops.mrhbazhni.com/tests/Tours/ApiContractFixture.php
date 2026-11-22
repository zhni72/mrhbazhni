<?php

declare(strict_types=1);

namespace App\Tests\Tours;

use App\Tours\Api\{ApiResponse, ToursApiTransport};

final class ApiContractFixture
{
    public const OPERATION_ID = '123e4567-e89b-42d3-a456-426614174000';
    public const OTHER_ID = '123e4567-e89b-42d3-a456-426614174001';

    public static function tour(string $type = 'CLASSIC', array $overrides = []): array
    {
        return array_replace([
            'id' => '9', 'operational_label' => 'Référence opérationnelle mémoire', 'type' => $type,
            'operational_status' => 'active', 'provisioning_state' => 'READY', 'product_id' => '17',
            'duration_minutes' => $type === 'CLASSIC' ? 120 : 2880,
            'min_capacity' => 2, 'max_capacity' => 9,
            'adult_price' => '55.00', 'child_price' => '27.50', 'currency' => 'EUR',
            'slots' => [['id' => '91', 'start_time' => '06:15:00', 'end_time' => '18:00:00', 'status' => 'active']],
            'departures' => $type === 'ORGANIZED' ? [['id' => '92', 'departure_date' => '2030-03-01',
                'reference_start_time' => '06:15:00', 'capacity_total' => 30, 'status' => 'open']] : [],
            'pickups' => $type === 'ORGANIZED' ? [['id' => '93', 'city' => 'Fès',
                'meeting_point' => 'Point mémoire', 'pickup_time' => '05:30:00']] : [],
            'revision' => 'rev_17', 'timezone' => 'Africa/Casablanca',
        ], $overrides);
    }

    public static function operation(string $state = 'PENDING', array $overrides = []): array
    {
        return array_replace([
            'operation_id' => self::OPERATION_ID, 'tour_id' => '9', 'expected_revision' => 'rev_17', 'state' => $state,
            'created_at' => '2030-03-01T12:00:00.000000Z',
            'completed_at' => in_array($state, ['PENDING', 'RUNNING'], true) ? null : '2030-03-01T12:00:01.000000Z',
            'result_code' => match ($state) {
                'SUCCEEDED' => 'PROVISIONING_SUCCEEDED', 'REJECTED' => 'PROVISIONING_NOT_READY',
                'FAILED' => 'PROVISIONING_FAILED', default => null,
            },
            'authoritative_revision' => $state === 'SUCCEEDED' ? 'rev_18' : null,
        ], $overrides);
    }

    /** Scripted in-memory boundary; never instantiates an HTTP client or database. */
    public static function transport(ApiResponse|\Throwable ...$responses): ToursApiTransport
    {
        return new class($responses) implements ToursApiTransport {
            public array $calls = [];
            public function __construct(private array $responses) {}
            public function request(string $method, string $path, ?array $body = null): ApiResponse
            {
                $this->calls[] = ['method' => $method, 'path' => $path, 'body' => $body];
                $response = array_shift($this->responses);
                if ($response instanceof \Throwable) throw $response;
                return $response ?? throw new \LogicException('Unexpected transport call.');
            }
        };
    }
}
