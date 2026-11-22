<?php
declare(strict_types=1);
namespace Mrhbazhni\ToursApi\Application;
use Mrhbazhni\ToursApi\Domain\{AuthoritativeTourRepository, Command, ErrorCode, ExecutionOutcome, Operation, OperationState, ProvisioningEngine, ProvisioningWorker};
use Mrhbazhni\ToursApi\Infrastructure\{OperationQueue, OperationRepository};

final class RecoverableExecutionWorker implements ProvisioningWorker
{
    public function __construct(private OperationQueue $queue, private OperationRepository $operations, private AuthoritativeTourRepository $tours, private ProvisioningEngine $engine) {}

    public function runOne(): bool
    {
        foreach ($this->queue->candidates() as $id) {
            if (!$this->queue->acquire($id)) continue;
            try {
                $operation = $this->queue->load($id);
                if ($operation === null || $operation->state->terminal()) continue;
                if ($operation->state === OperationState::PENDING) {
                    if (!$this->operations->transition($id, $operation->owner, OperationState::PENDING, OperationState::RUNNING)) continue;
                    $operation = $this->queue->load($id) ?? throw new \RuntimeException();
                }
                // No provider transaction spans the engine call. Lookup precedes revision checks:
                // a committed effect may legitimately have advanced the current revision (crash C).
                $command = new Command($id, $operation->tourId, $operation->expectedRevision);
                $outcome = $this->engine->lookup($command);
                if ($outcome->state === 'RUNNING') {
                    // Resume the durable branch, not a newly classified/edited source snapshot.
                    if (!in_array($outcome->branch, ['CLASSIC', 'ORGANIZED'], true)) continue;
                    $outcome = $this->engine->execute($command, $outcome->branch);
                } elseif ($outcome->state === 'NOT_EXECUTED') {
                    $tour = $this->tours->find($operation->tourId);
                    if ($tour === null) $outcome = ExecutionOutcome::rejected(ErrorCode::TOUR_NOT_FOUND);
                    elseif ($tour['revision'] !== $operation->expectedRevision) $outcome = ExecutionOutcome::rejected(ErrorCode::REVISION_CONFLICT);
                    elseif (!in_array($tour['type'], ['CLASSIC', 'ORGANIZED'], true)) $outcome = ExecutionOutcome::rejected(ErrorCode::UNKNOWN_TOUR_TYPE);
                    elseif ($tour['provisioning_state'] !== 'READY') $outcome = ExecutionOutcome::rejected(ErrorCode::PROVISIONING_NOT_READY);
                    else $outcome = $this->engine->execute($command, $tour['type']);
                }
                if ($this->settle($operation, $outcome)) return true;
            } catch (\Throwable) {
                // An exception does not prove no effect. Keep RUNNING, recover by durable receipt.
            } finally { $this->queue->release($id); }
        }
        return false;
    }

    private function settle(Operation $op, ExecutionOutcome $outcome): bool
    {
        return match ($outcome->state) {
            'SUCCEEDED' => $this->operations->transition($op->id, $op->owner, OperationState::RUNNING, OperationState::SUCCEEDED, revision: $outcome->revision),
            'REJECTED' => $this->operations->transition($op->id, $op->owner, OperationState::RUNNING, OperationState::REJECTED, $outcome->code),
            'FAILED', 'DISABLED' => $this->operations->transition($op->id, $op->owner, OperationState::RUNNING, OperationState::FAILED, ErrorCode::PROVISIONING_FAILED),
            default => false,
        };
    }
}
