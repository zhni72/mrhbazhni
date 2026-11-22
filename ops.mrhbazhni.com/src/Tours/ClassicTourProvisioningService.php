<?php

declare(strict_types=1);

namespace App\Tours;

final class ClassicTourProvisioningService
{
    public function __construct(private readonly ClassicTourProvisioningBackend $backend) {}

    public function isAvailable(): bool { return $this->backend->isAvailable(); }

    public function provision(TourOperationalData $tour): ProvisioningResult
    {
        if ($tour->type !== TourType::CLASSIC) return ProvisioningResult::UNKNOWN_TYPE;
        if (!$this->backend->isAvailable()) return ProvisioningResult::BACKEND_UNAVAILABLE;
        if ($tour->provisioningState !== ProvisioningState::READY) return ProvisioningResult::NOT_READY;
        return $this->backend->provision($tour);
    }
}
