<?php
declare(strict_types=1);
namespace Mrhbazhni\ToursApi\Infrastructure;
use Mrhbazhni\ToursApi\Domain\{Command, ExecutionOutcome, ProvisioningEngine};

/** No real bridge is installed. In particular this class can never report success. */
final class DisabledProvisioningEngine implements ProvisioningEngine
{
    // Disabled transport cannot prove that a previously RUNNING operation had no effect.
    public function lookup(Command $command): ExecutionOutcome { return ExecutionOutcome::unavailable(); }
    public function execute(Command $command, string $branch): ExecutionOutcome { return ExecutionOutcome::disabled(); }
}
