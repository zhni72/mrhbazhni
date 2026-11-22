<?php

declare(strict_types=1);

namespace Mrhbazhni\ToursApi\Tests\E2E;

use Mrhbazhni\ToursApi\Domain\AuthoritativeTourRepository;
use Mrhbazhni\ToursApi\Infrastructure\DisabledTourRepository;

/** Registered only by when@test, and fixture data requires an explicit additional ENV mode. */
final class FixtureTourRepository implements AuthoritativeTourRepository
{
    public static function forMode(?string $mode): AuthoritativeTourRepository
    {
        return $mode === 'fixtures' ? new self() : new DisabledTourRepository();
    }

    public function page(?string $cursor, int $limit): array
    {
        if ($cursor !== null && !in_array($cursor, ['fixture_1','fixture_2'], true)) {
            throw new \Mrhbazhni\ToursApi\Domain\ApiProblem(\Mrhbazhni\ToursApi\Domain\ErrorCode::INVALID_REQUEST);
        }
        $offset = $cursor === null ? 0 : (int) substr($cursor, 8);
        $all = [$this->tour('9', 'CLASSIC'), $this->tour('10', 'ORGANIZED')];
        $items = array_slice($all, $offset, $limit);
        $next = $offset + count($items);
        return ['items' => $items, 'next_cursor' => $next < count($all) ? 'fixture_'.$next : null];
    }

    public function find(string $tourId): ?array
    {
        return match ($tourId) {
            '9' => $this->tour('9', 'CLASSIC'),
            '10' => $this->tour('10', 'ORGANIZED'),
            '11' => $this->tour('11', 'UNKNOWN'),
            default => null,
        };
    }

    private function tour(string $id, string $type): array
    {
        return ['id' => $id, 'operational_label' => $type === 'ORGANIZED' ? 'Voyage organisé QA' : 'Tour classique QA',
            'type' => $type, 'operational_status' => 'active', 'provisioning_state' => 'READY',
            'product_id' => null, 'duration_minutes' => 90, 'min_capacity' => 1, 'max_capacity' => 9,
            'adult_price' => '55.00', 'child_price' => '27.50', 'currency' => 'EUR',
            'slots' => [], 'departures' => [], 'pickups' => [], 'revision' => 'rev_17', 'timezone' => 'Africa/Casablanca'];
    }
}
