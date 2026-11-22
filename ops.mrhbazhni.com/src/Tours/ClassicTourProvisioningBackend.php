<?php

declare(strict_types=1);

namespace App\Tours;

interface ClassicTourProvisioningBackend
{
    public function isAvailable(): bool;
    public function provision(TourOperationalData $tour): ProvisioningResult;
}
