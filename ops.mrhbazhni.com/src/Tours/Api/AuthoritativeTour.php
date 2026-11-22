<?php

declare(strict_types=1);

namespace App\Tours\Api;

use App\Tours\{TourOperationalData, TourType};
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class AuthoritativeTour
{
    public function __construct(
        public TourOperationalData $data,
        public string $revision,
        public string $timezone,
    ) {
        WireFormat::revision($revision);
        if ($data->type === TourType::UNKNOWN || !in_array($timezone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) WireFormat::reject();
    }
}
