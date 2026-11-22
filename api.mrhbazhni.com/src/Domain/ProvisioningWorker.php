<?php
declare(strict_types=1);
namespace Mrhbazhni\ToursApi\Domain;

interface ProvisioningWorker
{
    public function runOne(): bool;
}
