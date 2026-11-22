<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261120000100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add immutable structured OPS audit storage; privileges are provisioned separately.';
    }

    public function isTransactional(): bool { return false; }

    public function up(Schema $schema): void
    {
        $this->requireMySql();
        $this->addSql("CREATE TABLE ops_security_audit_events (
            id BIGINT UNSIGNED AUTO_INCREMENT NOT NULL PRIMARY KEY,
            event_id BINARY(16) NOT NULL,
            operation_id BINARY(16) NOT NULL,
            occurred_at DATETIME(6) NOT NULL,
            event_code VARBINARY(64) NOT NULL,
            outcome VARBINARY(16) NOT NULL,
            source_channel VARBINARY(8) NOT NULL,
            source_component VARBINARY(48) NOT NULL,
            actor_user_id BIGINT UNSIGNED DEFAULT NULL,
            target_user_id BIGINT UNSIGNED DEFAULT NULL,
            role_code VARBINARY(48) DEFAULT NULL,
            reason_code VARBINARY(48) DEFAULT NULL,
            security_version_before INT UNSIGNED DEFAULT NULL,
            security_version_after INT UNSIGNED DEFAULT NULL,
            UNIQUE KEY uniq_ops_audit_event (event_id),
            UNIQUE KEY uniq_ops_audit_operation_event (operation_id, event_code),
            INDEX idx_ops_audit_time (occurred_at, id),
            INDEX idx_ops_audit_code_time (event_code, occurred_at, id),
            INDEX idx_ops_audit_actor_time (actor_user_id, occurred_at, id),
            INDEX idx_ops_audit_target_time (target_user_id, occurred_at, id),
            CONSTRAINT chk_ops_audit_code CHECK (event_code IN ('IDENTITY_BOOTSTRAP_SUCCEEDED', 'RBAC_BOOTSTRAP_SUCCEEDED', 'ROLE_ASSIGNED', 'ROLE_REVOKED', 'ROLE_ASSIGN_DENIED', 'ROLE_REVOKE_DENIED', 'LAST_SECURITY_ADMIN_PROTECTION_TRIGGERED')),
            CONSTRAINT chk_ops_audit_outcome CHECK (outcome IN ('SUCCESS', 'DENIED', 'FAILED')),
            CONSTRAINT chk_ops_audit_channel CHECK (source_channel IN ('CLI', 'HTTP', 'SYSTEM')),
            CONSTRAINT chk_ops_audit_component CHECK (source_component IN ('IDENTITY_BOOTSTRAP', 'RBAC_BOOTSTRAP', 'RBAC_MUTATION')),
            CONSTRAINT chk_ops_audit_role CHECK (role_code IS NULL OR role_code IN ('SECURITY_ADMIN', 'OPERATIONS_MANAGER', 'RESERVATIONS_MANAGER', 'TEAM_MANAGER', 'AUDITOR')),
            CONSTRAINT chk_ops_audit_reason CHECK (reason_code IS NULL OR reason_code IN ('ACTOR_NOT_AUTHORIZED', 'TARGET_NOT_FOUND', 'TARGET_INACTIVE', 'UNKNOWN_ROLE', 'SELF_ASSIGNMENT', 'LAST_SECURITY_ADMIN', 'STORAGE_FAILURE', 'BOOTSTRAP_PRECONDITION')),
            CONSTRAINT chk_ops_audit_ids CHECK ((actor_user_id IS NULL OR actor_user_id > 0) AND (target_user_id IS NULL OR target_user_id > 0)),
            CONSTRAINT chk_ops_audit_versions CHECK ((security_version_before IS NULL OR security_version_before > 0)
                AND (security_version_after IS NULL OR security_version_after > 0))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    }

    public function down(Schema $schema): void
    {
        $this->requireMySql();
        $this->abortIf((int) $this->connection->fetchOne('SELECT COUNT(*) FROM ops_security_audit_events') !== 0,
            'Cannot drop nonempty audit history.');
        $this->addSql('DROP TABLE ops_security_audit_events');
    }

    private function requireMySql(): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform,
            'This migration targets MySQL and MariaDB only.');
    }
}
