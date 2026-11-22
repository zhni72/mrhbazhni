<?php

declare(strict_types=1);

namespace App\Tours\Http;

use App\Tours\{OrganizedTripProvisioningBackend, ProvisioningResult, TourOperationalData, TourType};
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final class HttpOrganizedTripBackend implements OrganizedTripProvisioningBackend
{
    public function __construct(private HttpProvisioningGateway $gateway) {}
    public function isAvailable(): bool { return $this->gateway->isAvailable(); }
    public function provision(TourOperationalData $tour): ProvisioningResult { return $this->gateway->provision($tour, TourType::ORGANIZED); }
}
