<?php

declare(strict_types=1);

namespace Mrhbazhni\ToursApi\Infrastructure;

use Mrhbazhni\ToursApi\Domain\{ApiProblem, AuthoritativeTourRepository, ErrorCode};

final class DisabledTourRepository implements AuthoritativeTourRepository
{
    public function page(?string $cursor, int $limit): array
    {
        throw new ApiProblem(ErrorCode::BACKEND_UNAVAILABLE);
    }

    public function find(string $tourId): ?array
    {
        throw new ApiProblem(ErrorCode::BACKEND_UNAVAILABLE);
    }
}
