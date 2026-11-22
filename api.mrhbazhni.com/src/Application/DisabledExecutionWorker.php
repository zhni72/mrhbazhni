<?php

declare(strict_types=1);

namespace Mrhbazhni\ToursApi\Application;

use Mrhbazhni\ToursApi\Domain\{ApiProblem, AuthoritativeTourRepository, ClassicProvisioningExecutor,
    ErrorCode, OperationState, OrganizedProvisioningExecutor};
use Mrhbazhni\ToursApi\Infrastructure\OperationRepository;

/** Explicit local drain only. No business execute() method or success path is enabled in 3A3. */
final class DisabledExecutionWorker implements \Mrhbazhni\ToursApi\Domain\ProvisioningWorker
{
    public function __construct(
        private OperationRepository $operations,
        private AuthoritativeTourRepository $tours,
        private ClassicProvisioningExecutor $classic,
        private OrganizedProvisioningExecutor $organized,
    ) {}

    public function runOne(): bool
    {
        $operation = $this->operations->claimNext();
        if ($operation === null) return false;
        $state = OperationState::FAILED;
        $code = ErrorCode::PROVISIONING_FAILED;
        try {
            $tour = $this->tours->find($operation->tourId);
            if ($tour === null) { $state = OperationState::REJECTED; $code = ErrorCode::TOUR_NOT_FOUND; }
            elseif (($tour['revision'] ?? null) !== $operation->expectedRevision) { $state = OperationState::REJECTED; $code = ErrorCode::REVISION_CONFLICT; }
            elseif (!in_array($tour['type'] ?? null, ['CLASSIC', 'ORGANIZED'], true)) { $state = OperationState::REJECTED; $code = ErrorCode::UNKNOWN_TOUR_TYPE; }
            else {
                // Availability is preparatory only; even a future enabled implementation cannot execute here.
                $executor = $tour['type'] === 'CLASSIC' ? $this->classic : $this->organized;
                $executor->isAvailable();
            }
        } catch (ApiProblem $problem) {
            if ($problem->reason !== ErrorCode::BACKEND_UNAVAILABLE) throw $problem;
            // Known disabled source, no executor invoked and no business effect attempted.
        }
        // Unexpected errors/ambiguous DB commits deliberately leave RUNNING for future reconciliation.
        $this->operations->transition($operation->id, $operation->owner, OperationState::RUNNING, $state, $code);
        return true;
    }
}
