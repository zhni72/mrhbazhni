<?php

declare(strict_types=1);

namespace App\Tours\Api;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final class ToursApiException extends \RuntimeException
{
    public function __construct(public readonly ApiErrorCode $reason)
    {
        parent::__construct($reason->message());
    }
}
