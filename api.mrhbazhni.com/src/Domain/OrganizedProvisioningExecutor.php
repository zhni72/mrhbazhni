<?php

declare(strict_types=1);

namespace Mrhbazhni\ToursApi\Domain;

interface OrganizedProvisioningExecutor
{
    public function isAvailable(): bool;
}
