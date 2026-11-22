<?php

declare(strict_types=1);

namespace Mrhbazhni\ToursApi\Domain;

interface AuthoritativeTourRepository
{
    /** @return array{items: list<array>, next_cursor: ?string} V1 operational representation only. */
    public function page(?string $cursor, int $limit): array;

    /** V1 authoritative Tour representation; null only for proven absence. */
    public function find(string $tourId): ?array;
}
