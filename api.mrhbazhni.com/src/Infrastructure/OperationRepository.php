<?php

declare(strict_types=1);

namespace Mrhbazhni\ToursApi\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Mrhbazhni\ToursApi\Domain\{Admission, ApiProblem, Clock, Command, ErrorCode, Operation, OperationState, TransitionPolicy};

final class OperationRepository
{
    public function __construct(private Connection $db, private Clock $clock, private TransitionPolicy $policy) {}

    public function admit(string $owner, Command $command): Admission
    {
        $now = $this->timestamp();
        try {
            $this->db->beginTransaction();
            $this->db->executeStatement(
                "INSERT INTO provisioning_operations
                (operation_id, service_identity, tour_id, expected_revision, command_fingerprint,
                 state, result_code, created_at, updated_at, completed_at, authoritative_revision)
                VALUES (:id, :owner, :tour, :revision, :fingerprint, 'PENDING', NULL, :created, :updated, NULL, NULL)",
                ['id' => $command->operationId, 'owner' => $owner, 'tour' => $command->tourId,
                    'revision' => $command->expectedRevision, 'fingerprint' => $command->fingerprint(),
                    'created' => $now, 'updated' => $now],
            );
            $operation = $this->load($command->operationId);
            $this->db->commit();
            return new Admission(true, $operation);
        } catch (UniqueConstraintViolationException) {
            // A concurrent insert is settled by the PK. Read on a fresh transaction/snapshot.
            $this->rollback();
            $operation = $this->findOwned($command->operationId, $owner);
            if ($operation === null) throw new ApiProblem(ErrorCode::OPERATION_NOT_FOUND);
            if (!$operation->matches($owner, $command)) throw new ApiProblem(ErrorCode::OPERATION_ID_CONFLICT);
            return new Admission(false, $operation);
        } catch (\Throwable) {
            // A lost COMMIT acknowledgement is unknown: never synthesize FAILED or retry INSERT.
            $this->rollback();
            throw new ApiProblem(ErrorCode::BACKEND_UNAVAILABLE);
        }
    }

    public function findOwned(string $id, string $owner): ?Operation
    {
        try {
            $row = $this->db->fetchAssociative('SELECT * FROM provisioning_operations WHERE operation_id = :id AND service_identity = :owner', ['id' => $id, 'owner' => $owner]);
            return $row === false ? null : Operation::fromRow($row);
        } catch (\Throwable) {
            throw new ApiProblem(ErrorCode::BACKEND_UNAVAILABLE);
        }
    }

    /** One local worker claim; no external work occurs inside the transaction. */
    public function claimNext(): ?Operation
    {
        return $this->transaction(function (): ?Operation {
            $row = $this->db->fetchAssociative("SELECT * FROM provisioning_operations WHERE state = 'PENDING' ORDER BY created_at, operation_id LIMIT 1 FOR UPDATE SKIP LOCKED");
            if ($row === false) return null;
            $operation = Operation::fromRow($row);
            $this->policy->assertAllowed($operation, OperationState::RUNNING, null, null);
            $this->writeTransition($operation, OperationState::RUNNING, null, null);
            return $this->load($operation->id);
        });
    }

    public function transition(string $id, string $owner, OperationState $expected, OperationState $next, ?ErrorCode $result = null, ?string $revision = null): bool
    {
        return $this->transaction(function () use ($id, $owner, $expected, $next, $result, $revision): bool {
            $row = $this->db->fetchAssociative('SELECT * FROM provisioning_operations WHERE operation_id = :id AND service_identity = :owner FOR UPDATE', ['id' => $id, 'owner' => $owner]);
            if ($row === false) return false;
            $operation = Operation::fromRow($row);
            if ($operation->state !== $expected) return false;
            $this->policy->assertAllowed($operation, $next, $result, $revision);
            $this->writeTransition($operation, $next, $result, $revision);
            return true;
        });
    }

    private function writeTransition(Operation $operation, OperationState $next, ?ErrorCode $result, ?string $revision): void
    {
        $now = $this->timestamp();
        if ($now < $operation->updatedAt) $now = $operation->updatedAt;
        $this->db->executeStatement(
            'UPDATE provisioning_operations SET state = :state, result_code = :result,
             authoritative_revision = :revision, updated_at = :updated, completed_at = :completed
             WHERE operation_id = :id AND service_identity = :owner AND state = :expected',
            ['state' => $next->value, 'result' => $next === OperationState::SUCCEEDED ? 'PROVISIONING_SUCCEEDED' : $result?->value,
                'revision' => $revision, 'updated' => $now, 'completed' => $next->terminal() ? $now : null,
                'id' => $operation->id, 'owner' => $operation->owner, 'expected' => $operation->state->value],
        );
    }

    private function load(string $id): Operation
    {
        $row = $this->db->fetchAssociative('SELECT * FROM provisioning_operations WHERE operation_id = :id', ['id' => $id]);
        if ($row === false) throw new \RuntimeException('Operation not observable.');
        return Operation::fromRow($row);
    }

    private function transaction(callable $work): mixed
    {
        try {
            $this->db->beginTransaction();
            $result = $work();
            $this->db->commit();
            return $result;
        } catch (\DomainException $error) {
            $this->rollback();
            throw $error;
        } catch (\Throwable) {
            $this->rollback();
            throw new ApiProblem(ErrorCode::BACKEND_UNAVAILABLE);
        }
    }

    private function timestamp(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    private function rollback(): void
    {
        try { if ($this->db->isTransactionActive()) $this->db->rollBack(); }
        catch (\Throwable) { $this->db->close(); }
    }
}
