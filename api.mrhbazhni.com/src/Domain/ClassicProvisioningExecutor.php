<?php

declare(strict_types=1);

namespace Mrhbazhni\ToursApi\Domain;

interface ClassicProvisioningExecutor
{
    public function isAvailable(): bool;
}
