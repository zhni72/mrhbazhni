<?php

declare(strict_types=1);

namespace App\Tours;

/** No operational read source is connected. Never populate this with demo tours. */
final class EmptyTourCatalog implements TourCatalog
{
    public function all(): array { return []; }
    public function find(string $tourId): ?TourOperationalData { return null; }
    public function isAvailable(): bool { return false; }
}
