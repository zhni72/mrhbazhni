<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261110000100 extends AbstractMigration
{
    private const TABLE_OPTIONS = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin';

    public function getDescription(): string
    {
        return 'Add the fixed OPS RBAC catalog, assignment state and bootstrap singleton.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->requireMySql();

        $this->addSql('CREATE TABLE ops_permissions (code VARCHAR(48) NOT NULL PRIMARY KEY)'.self::TABLE_OPTIONS);
        $this->addSql('CREATE TABLE ops_roles (code VARCHAR(48) NOT NULL PRIMARY KEY)'.self::TABLE_OPTIONS);
        $this->addSql('CREATE TABLE ops_role_permissions (
            role_code VARCHAR(48) NOT NULL,
            permission_code VARCHAR(48) NOT NULL,
            PRIMARY KEY (role_code, permission_code),
            CONSTRAINT fk_ops_rp_role FOREIGN KEY (role_code) REFERENCES ops_roles (code) ON DELETE RESTRICT ON UPDATE RESTRICT,
            CONSTRAINT fk_ops_rp_perm FOREIGN KEY (permission_code) REFERENCES ops_permissions (code) ON DELETE RESTRICT ON UPDATE RESTRICT
        )'.self::TABLE_OPTIONS);
        $this->addSql('CREATE TABLE ops_user_roles (
            user_id BIGINT UNSIGNED NOT NULL,
            role_code VARCHAR(48) NOT NULL,
            assigned_at DATETIME(6) NOT NULL,
            assigned_by BIGINT UNSIGNED DEFAULT NULL,
            revoked_at DATETIME(6) DEFAULT NULL,
            revoked_by BIGINT UNSIGNED DEFAULT NULL,
            PRIMARY KEY (user_id, role_code),
            INDEX idx_ops_ur_effective (role_code, revoked_at, user_id),
            CONSTRAINT fk_ops_ur_user FOREIGN KEY (user_id) REFERENCES ops_users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
            CONSTRAINT fk_ops_ur_role FOREIGN KEY (role_code) REFERENCES ops_roles (code) ON DELETE RESTRICT ON UPDATE RESTRICT,
            CONSTRAINT fk_ops_ur_assigner FOREIGN KEY (assigned_by) REFERENCES ops_users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
            CONSTRAINT fk_ops_ur_revoker FOREIGN KEY (revoked_by) REFERENCES ops_users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
            CONSTRAINT chk_ops_ur_revocation CHECK ((revoked_at IS NULL AND revoked_by IS NULL) OR (revoked_at IS NOT NULL AND revoked_at >= assigned_at))
        )'.self::TABLE_OPTIONS);
        $this->addSql("CREATE TABLE ops_rbac_bootstrap (
            bootstrap_key VARBINARY(32) NOT NULL PRIMARY KEY,
            created_at DATETIME(6) NOT NULL,
            consumed_at DATETIME(6) DEFAULT NULL,
            consumed_user_id BIGINT UNSIGNED DEFAULT NULL,
            CONSTRAINT chk_ops_rbac_key CHECK (bootstrap_key = 'initial_ops_rbac'),
            CONSTRAINT chk_ops_rbac_consumption CHECK (
                (consumed_at IS NULL AND consumed_user_id IS NULL)
                OR (consumed_at IS NOT NULL AND consumed_user_id IS NOT NULL AND consumed_user_id > 0 AND consumed_at >= created_at)
            )
        )".self::TABLE_OPTIONS);

        // Freeze this migration's seeds independently of future application releases.
        foreach ([
            'DASHBOARD_VIEW',
            'IDENTITIES_VIEW',
            'IDENTITIES_MANAGE',
            'ROLE_ASSIGN',
            'TOURS_VIEW',
            'TOURS_MANAGE',
            'ORGANIZED_TRIPS_VIEW',
            'ORGANIZED_TRIPS_MANAGE',
            'RESERVATIONS_VIEW',
            'DEPARTURE_TEAM_VIEW',
            'RESERVATIONS_MANAGE',
            'GUIDES_VIEW',
            'GUIDES_MANAGE',
            'OPERATIONAL_STAFF_VIEW',
            'OPERATIONAL_STAFF_MANAGE',
            'DEPARTURE_TEAM_MANAGE',
            'AUDIT_VIEW',
        ] as $permission) {
            $this->addSql('INSERT INTO ops_permissions (code) VALUES (?)', [$permission]);
        }
        foreach ([
            'SECURITY_ADMIN' => ['DASHBOARD_VIEW', 'IDENTITIES_VIEW', 'IDENTITIES_MANAGE', 'ROLE_ASSIGN'],
            'OPERATIONS_MANAGER' => ['DASHBOARD_VIEW', 'TOURS_VIEW', 'TOURS_MANAGE', 'ORGANIZED_TRIPS_VIEW', 'ORGANIZED_TRIPS_MANAGE', 'RESERVATIONS_VIEW', 'DEPARTURE_TEAM_VIEW'],
            'RESERVATIONS_MANAGER' => ['DASHBOARD_VIEW', 'RESERVATIONS_VIEW', 'RESERVATIONS_MANAGE'],
            'TEAM_MANAGER' => ['DASHBOARD_VIEW', 'ORGANIZED_TRIPS_VIEW', 'GUIDES_VIEW', 'GUIDES_MANAGE', 'OPERATIONAL_STAFF_VIEW', 'OPERATIONAL_STAFF_MANAGE', 'DEPARTURE_TEAM_VIEW', 'DEPARTURE_TEAM_MANAGE'],
            'AUDITOR' => ['DASHBOARD_VIEW', 'TOURS_VIEW', 'ORGANIZED_TRIPS_VIEW', 'RESERVATIONS_VIEW', 'GUIDES_VIEW', 'OPERATIONAL_STAFF_VIEW', 'DEPARTURE_TEAM_VIEW'],
        ] as $role => $permissions) {
            $this->addSql('INSERT INTO ops_roles (code) VALUES (?)', [$role]);
            foreach ($permissions as $permission) {
                $this->addSql('INSERT INTO ops_role_permissions (role_code, permission_code) VALUES (?, ?)', [$role, $permission]);
            }
        }
        $this->addSql("INSERT INTO ops_rbac_bootstrap (bootstrap_key, created_at) VALUES ('initial_ops_rbac', UTC_TIMESTAMP(6))");
    }

    public function down(Schema $schema): void
    {
        $this->requireMySql();
        $this->abortIf((int) $this->connection->fetchOne('SELECT COUNT(*) FROM ops_user_roles') !== 0
            || (int) $this->connection->fetchOne("SELECT COUNT(*) FROM ops_rbac_bootstrap
                WHERE bootstrap_key = 'initial_ops_rbac' AND consumed_at IS NULL AND consumed_user_id IS NULL") !== 1,
            'Cannot remove RBAC state with assignments or a missing or consumed bootstrap singleton.');
        foreach (['ops_user_roles', 'ops_role_permissions', 'ops_rbac_bootstrap', 'ops_roles', 'ops_permissions'] as $table) {
            $this->addSql('DROP TABLE '.$table);
        }
    }

    private function requireMySql(): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform,
            'This migration targets MySQL and MariaDB only.');
    }
}
