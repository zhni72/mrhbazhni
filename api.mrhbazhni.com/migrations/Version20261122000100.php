<?php

declare(strict_types=1);

namespace Mrhbazhni\ToursApi\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261122000100 extends AbstractMigration
{
    public function getDescription(): string { return 'Add durable immutable provisioning operation identities.'; }
    public function isTransactional(): bool { return false; }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'MariaDB/MySQL only.');
        $this->addSql(<<<'SQL'
CREATE TABLE provisioning_operations (
    operation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    service_identity VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    tour_id VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    expected_revision VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    command_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    state VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    result_code VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    created_at DATETIME(6) NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    completed_at DATETIME(6) DEFAULT NULL,
    authoritative_revision VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    PRIMARY KEY (operation_id),
    INDEX provisioning_pending_idx (state, created_at, operation_id),
    CONSTRAINT provisioning_state_check CHECK (state IN ('PENDING','RUNNING','SUCCEEDED','REJECTED','FAILED')),
    CONSTRAINT provisioning_completion_check CHECK (
        (state IN ('PENDING','RUNNING') AND completed_at IS NULL AND result_code IS NULL)
        OR (state IN ('SUCCEEDED','REJECTED','FAILED') AND completed_at IS NOT NULL AND result_code IS NOT NULL)
    ),
    CONSTRAINT provisioning_time_check CHECK (updated_at >= created_at AND (completed_at IS NULL OR completed_at >= created_at)),
    CONSTRAINT provisioning_success_check CHECK (state <> 'SUCCEEDED' OR (authoritative_revision IS NOT NULL AND authoritative_revision <> expected_revision AND result_code = 'PROVISIONING_SUCCEEDED'))
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Operation identities and tombstones must not be deleted automatically.');
    }
}
