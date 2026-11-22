<?php

declare(strict_types=1);

namespace App\Tours\Api;

interface ToursApiTransport
{
    /**
     * Future implementation: fixed HTTPS origin, trusted Bearer credential, no redirects,
     * no automatic retries, no credential/response logging. No implementation performs I/O here.
     */
    public function request(string $method, string $path, ?array $body = null): ApiResponse;
}
