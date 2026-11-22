<?php

declare(strict_types=1);

namespace Mrhbazhni\ToursApi\Application;

use Mrhbazhni\ToursApi\Domain\{Admission, ApiProblem, Command, ErrorCode, Operation, OperationState};
use Mrhbazhni\ToursApi\Infrastructure\OperationRepository;

final class OperationService
{
    public function __construct(private OperationRepository $operations) {}

    public function put(string $owner, Command $command): Admission
    {
        $admission = $this->operations->admit($owner, $command);
        $operation = $admission->operation;
        if (!$admission->created && $operation->state->terminal() && $operation->state !== OperationState::SUCCEEDED) {
            throw new ApiProblem(ErrorCode::from($operation->resultCode), $operation);
        }
        return $admission;
    }

    public function get(string $owner, string $id): Operation
    {
        Command::assertOperationId($id);
        return $this->operations->findOwned($id, $owner) ?? throw new ApiProblem(ErrorCode::OPERATION_NOT_FOUND);
    }
}
