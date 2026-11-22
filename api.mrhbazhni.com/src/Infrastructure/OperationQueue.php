<?php
declare(strict_types=1);
namespace Mrhbazhni\ToursApi\Infrastructure;
use Doctrine\DBAL\Connection;
use Mrhbazhni\ToursApi\Domain\Operation;

/** Existing durable registry is the queue. Session locks also cover RUNNING reconciliation. */
final class OperationQueue
{
    public function __construct(private Connection $db) {}
    public function candidates(): array
    {
        return $this->db->fetchFirstColumn("SELECT operation_id FROM provisioning_operations WHERE state IN ('PENDING','RUNNING') ORDER BY updated_at, operation_id LIMIT 100");
    }
    public function acquire(string $id): bool { return (int) $this->db->fetchOne('SELECT GET_LOCK(:name, 0)', ['name' => $this->key($id)]) === 1; }
    public function release(string $id): void { $this->db->fetchOne('SELECT RELEASE_LOCK(:name)', ['name' => $this->key($id)]); }
    public function load(string $id): ?Operation
    {
        $row = $this->db->fetchAssociative('SELECT * FROM provisioning_operations WHERE operation_id = :id', ['id' => $id]);
        return $row === false ? null : Operation::fromRow($row);
    }
    private function key(string $id): string { return 'api3a5_'.substr(hash('sha256', $id), 0, 48); }
}
