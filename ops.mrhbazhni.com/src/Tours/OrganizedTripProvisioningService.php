<?php

declare(strict_types=1);

namespace App\Tours;

/** Delegation only. The future backend retains its own validation and transaction. */
final class OrganizedTripProvisioningService
{
    public function __construct(private readonly OrganizedTripProvisioningBackend $backend) {}

    public function isAvailable(): bool { return $this->backend->isAvailable(); }

    public function provision(TourOperationalData $tour): ProvisioningResult
    {
        if ($tour->type !== TourType::ORGANIZED) return ProvisioningResult::UNKNOWN_TYPE;
        if (!$this->backend->isAvailable()) return ProvisioningResult::BACKEND_UNAVAILABLE;
        if ($tour->provisioningState !== ProvisioningState::READY) return ProvisioningResult::NOT_READY;
        return $this->backend->provision($tour);
    }
}
