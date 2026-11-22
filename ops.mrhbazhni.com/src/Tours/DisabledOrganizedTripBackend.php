<?php

declare(strict_types=1);

namespace App\Tours;

final class DisabledOrganizedTripBackend implements OrganizedTripProvisioningBackend
{
    public function isAvailable(): bool { return false; }
    public function provision(TourOperationalData $tour): ProvisioningResult
    {
        return ProvisioningResult::BACKEND_UNAVAILABLE;
    }
}
