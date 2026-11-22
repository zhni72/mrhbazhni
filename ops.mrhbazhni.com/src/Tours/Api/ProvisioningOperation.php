<?php

declare(strict_types=1);

namespace App\Tours\Api;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class ProvisioningOperation
{
    private function __construct(
        public string $operationId,
        public string $tourId,
        public string $expectedRevision,
        public OperationState $state,
        public \DateTimeImmutable $createdAt,
        public ?\DateTimeImmutable $completedAt,
        public ?string $resultCode,
        public ?string $authoritativeRevision,
    ) {}

    public static function fromArray(#[\SensitiveParameter] array $body): self
    {
        $row = WireFormat::object($body, ['operation_id', 'tour_id', 'expected_revision', 'state', 'created_at', 'completed_at', 'result_code', 'authoritative_revision']);
        $id = WireFormat::operationId($row['operation_id']);
        $tour = WireFormat::id($row['tour_id']);
        $expected = WireFormat::revision($row['expected_revision']);
        $state = is_string($row['state']) ? OperationState::tryFrom($row['state']) : null;
        if ($state === null) WireFormat::reject();
        $created = WireFormat::timestamp($row['created_at']);
        $completed = $row['completed_at'] === null ? null : WireFormat::timestamp($row['completed_at']);
        $revision = $row['authoritative_revision'] === null ? null : WireFormat::revision($row['authoritative_revision']);
        if ($state->isTerminal() !== ($completed !== null) || ($completed !== null && $completed < $created)) WireFormat::reject();
        $code = $row['result_code'];
        $valid = match ($state) {
            OperationState::PENDING, OperationState::RUNNING => $code === null,
            OperationState::SUCCEEDED => $code === 'PROVISIONING_SUCCEEDED' && $revision !== null && $revision !== $expected,
            OperationState::FAILED => $code === ApiErrorCode::PROVISIONING_FAILED->value,
            OperationState::REJECTED => in_array($code, array_map(static fn ($c) => $c->value, [
                ApiErrorCode::TOUR_NOT_FOUND, ApiErrorCode::UNKNOWN_TOUR_TYPE, ApiErrorCode::PROVISIONING_NOT_READY,
                ApiErrorCode::REVISION_CONFLICT, ApiErrorCode::PROVISIONING_ALREADY_COMPLETED, ApiErrorCode::PROVISIONING_REJECTED,
            ]), true),
        };
        if (!$valid) WireFormat::reject();
        return new self($id, $tour, $expected, $state, $created, $completed, $code, $revision);
    }

    public function matches(ProvisioningCommand $command): bool
    {
        return $this->operationId === $command->operationId && $this->tourId === $command->tourId
            && $this->expectedRevision === $command->expectedRevision;
    }
}
