<?php

declare(strict_types=1);

namespace App\Tours\Api;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final class DisabledToursApiTransport implements ToursApiTransport
{
    public function request(string $method, string $path, ?array $body = null): ApiResponse
    {
        throw new ToursApiException(ApiErrorCode::BACKEND_UNAVAILABLE);
    }
}
