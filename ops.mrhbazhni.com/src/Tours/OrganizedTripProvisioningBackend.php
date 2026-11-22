<?php

declare(strict_types=1);

namespace App\Tours;

/** Future controlled boundary, not a copy of the WordPress executor or its payload. */
interface OrganizedTripProvisioningBackend
{
    public function isAvailable(): bool;
    public function provision(TourOperationalData $tour): ProvisioningResult;
}
