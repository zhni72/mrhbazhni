<?php

declare(strict_types=1);

namespace Mrhbazhni\ToursApi\Infrastructure;

use Mrhbazhni\ToursApi\Domain\OrganizedProvisioningExecutor;

final class DisabledOrganizedExecutor implements OrganizedProvisioningExecutor
{
    public function isAvailable(): bool { return false; }
}
