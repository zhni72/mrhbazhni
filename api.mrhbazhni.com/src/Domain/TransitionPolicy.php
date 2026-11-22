<?php

declare(strict_types=1);

namespace Mrhbazhni\ToursApi\Domain;

final class TransitionPolicy
{
    public function allows(OperationState $from, OperationState $to): bool
    {
        return ($from === OperationState::PENDING && $to === OperationState::RUNNING)
            || ($from === OperationState::RUNNING && $to->terminal());
    }

    public function assertAllowed(Operation $operation, OperationState $to, ?ErrorCode $result, ?string $revision): void
    {
        if (!$this->allows($operation->state, $to)) throw new \DomainException('Illegal operation transition.');
        $valid = match ($to) {
            OperationState::RUNNING => $result === null && $revision === null,
            OperationState::SUCCEEDED => $result === null && $revision !== null
                && preg_match('/\A[A-Za-z0-9_-]{1,128}\z/D', $revision) && $revision !== $operation->expectedRevision,
            OperationState::FAILED => $result === ErrorCode::PROVISIONING_FAILED && $revision === null,
            OperationState::REJECTED => in_array($result, [ErrorCode::TOUR_NOT_FOUND, ErrorCode::UNKNOWN_TOUR_TYPE,
                ErrorCode::PROVISIONING_NOT_READY, ErrorCode::REVISION_CONFLICT,
                ErrorCode::PROVISIONING_ALREADY_COMPLETED, ErrorCode::PROVISIONING_REJECTED], true) && $revision === null,
            default => false,
        };
        if (!$valid) throw new \DomainException('Invalid operation result.');
    }
}
