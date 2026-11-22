<?php

declare(strict_types=1);

namespace App\Tours;

final class DisabledClassicTourBackend implements ClassicTourProvisioningBackend
{
    public function isAvailable(): bool { return false; }
    public function provision(TourOperationalData $tour): ProvisioningResult
    {
        return ProvisioningResult::BACKEND_UNAVAILABLE;
    }
}
