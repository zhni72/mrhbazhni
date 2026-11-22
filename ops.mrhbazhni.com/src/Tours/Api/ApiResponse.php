<?php

declare(strict_types=1);

namespace App\Tours\Api;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Decoded response supplied by a future transport; never returned directly to the UI. */
#[Exclude]
final readonly class ApiResponse
{
    public function __construct(
        public int $status,
        #[\SensitiveParameter] public array $body,
        public string $contentType = 'application/json',
    ) {}
}
