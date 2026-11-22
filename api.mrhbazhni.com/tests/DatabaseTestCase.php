<?php

declare(strict_types=1);

namespace Mrhbazhni\ToursApi\Tests;

use Doctrine\DBAL\Connection;
use Mrhbazhni\ToursApi\Domain\{SystemClock, TransitionPolicy};
use Mrhbazhni\ToursApi\Infrastructure\OperationRepository;
use PHPUnit\Framework\TestCase;

abstract class DatabaseTestCase extends TestCase
{
    protected Connection $db;
    protected OperationRepository $repository;

    protected function setUp(): void
    {
        Fixture::configure();
        $this->db = Fixture::connection();
        if (!$this->db->createSchemaManager()->tablesExist(['provisioning_operations'])) Fixture::migrate($this->db);
        self::assertSame([], $this->db->fetchFirstColumn("SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()"));
        $this->db->executeStatement('DELETE FROM provisioning_operations');
        $this->repository = new OperationRepository($this->db, new SystemClock(), new TransitionPolicy());
    }

    protected function tearDown(): void
    {
        $this->db->executeStatement('DELETE FROM provisioning_operations');
        $this->db->close();
    }
}
