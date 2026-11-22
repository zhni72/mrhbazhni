<?php

declare(strict_types=1);

namespace App\Tours;

interface TourCatalog
{
    /** @return list<TourOperationalData> */
    public function all(): array;
    public function find(string $tourId): ?TourOperationalData;
    public function isAvailable(): bool;
}
