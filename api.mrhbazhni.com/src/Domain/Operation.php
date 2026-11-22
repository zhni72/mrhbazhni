<?php

declare(strict_types=1);

namespace Mrhbazhni\ToursApi\Domain;

final readonly class Operation
{
    public function __construct(
        public string $id, public string $owner, public string $tourId,
        public string $expectedRevision, public string $fingerprint,
        public OperationState $state, public ?string $resultCode,
        public string $createdAt, public string $updatedAt, public ?string $completedAt,
        public ?string $authoritativeRevision,
    ) {}

    public static function fromRow(array $row): self
    {
        return new self($row['operation_id'], $row['service_identity'], $row['tour_id'],
            $row['expected_revision'], $row['command_fingerprint'], OperationState::from($row['state']),
            $row['result_code'], $row['created_at'], $row['updated_at'], $row['completed_at'], $row['authoritative_revision']);
    }

    public function matches(string $owner, Command $command): bool
    {
        return $this->owner === $owner && hash_equals($this->fingerprint, $command->fingerprint())
            && $this->tourId === $command->tourId && $this->expectedRevision === $command->expectedRevision;
    }

    public function wire(): array
    {
        $utc = static fn (string $date): string => (new \DateTimeImmutable($date, new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
        return [
            'operation_id' => $this->id, 'tour_id' => $this->tourId, 'expected_revision' => $this->expectedRevision,
            'state' => $this->state->value, 'created_at' => $utc($this->createdAt),
            'completed_at' => $this->completedAt === null ? null : $utc($this->completedAt),
            'result_code' => $this->resultCode, 'authoritative_revision' => $this->authoritativeRevision,
        ];
    }
}
