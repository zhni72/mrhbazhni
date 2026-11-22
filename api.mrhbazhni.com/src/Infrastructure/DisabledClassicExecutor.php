<?php

declare(strict_types=1);

namespace Mrhbazhni\ToursApi\Infrastructure;

use Mrhbazhni\ToursApi\Domain\ClassicProvisioningExecutor;

final class DisabledClassicExecutor implements ClassicProvisioningExecutor
{
    public function isAvailable(): bool { return false; }
}
