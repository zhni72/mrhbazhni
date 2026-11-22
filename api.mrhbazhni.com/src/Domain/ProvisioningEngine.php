<?php
declare(strict_types=1);
namespace Mrhbazhni\ToursApi\Domain;

/** Narrow command boundary. Receipts MUST bind operationId to the immutable command fingerprint.
 * Terminal receipt and business effect MUST commit together in the engine, never the API transaction.
 * An uncertain commit/transport outcome is unavailable, NOT a proven failure.
 */
interface ProvisioningEngine
{
    public function lookup(Command $command): ExecutionOutcome;
    public function execute(Command $command, string $branch): ExecutionOutcome;
}
