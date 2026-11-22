<?php

declare(strict_types=1);

namespace App\Tours;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Operational snapshot only. No editorial content or inferred provisioning state. */
#[Exclude]
final readonly class TourOperationalData
{
    /**
     * @param array<array{start_time?: string, end_time?: string, status?: string}> $slots
     * @param array<array{departure_date?: string, reference_start_time?: string, capacity_total?: int, status?: string}> $departures
     * @param array<array{city?: string, meeting_point?: string, pickup_time?: string}> $pickups
     */
    public function __construct(
        public string $id,
        public string $operationalLabel,
        public TourType $type = TourType::UNKNOWN,
        public ?string $operationalStatus = null,
        public ProvisioningState $provisioningState = ProvisioningState::UNKNOWN,
        public ?string $productId = null,
        public ?int $durationMinutes = null,
        public ?int $minCapacity = null,
        public ?int $maxCapacity = null,
        public ?string $adultPrice = null,
        public ?string $childPrice = null,
        public ?string $currency = null,
        public array $slots = [],
        public array $departures = [],
        public array $pickups = [],
    ) {
        if (!preg_match('/\A[1-9][0-9]{0,19}\z/D', $id) || trim($operationalLabel) === '') {
            throw new \InvalidArgumentException('Invalid operational tour identity.');
        }
    }
}
