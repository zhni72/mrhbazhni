<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\{AbstractMySQLPlatform, MariaDBPlatform};
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261120000200 extends AbstractMigration
{
    private const OLD_CODES = ['IDENTITY_BOOTSTRAP_SUCCEEDED', 'RBAC_BOOTSTRAP_SUCCEEDED', 'ROLE_ASSIGNED', 'ROLE_REVOKED', 'ROLE_ASSIGN_DENIED', 'ROLE_REVOKE_DENIED', 'LAST_SECURITY_ADMIN_PROTECTION_TRIGGERED'];
    private const CODES = ['IDENTITY_BOOTSTRAP_SUCCEEDED', 'RBAC_BOOTSTRAP_SUCCEEDED', 'ROLE_ASSIGNED', 'ROLE_REVOKED', 'ROLE_ASSIGN_DENIED', 'ROLE_REVOKE_DENIED', 'LAST_SECURITY_ADMIN_PROTECTION_TRIGGERED', 'LOGIN_PRIMARY_SUCCEEDED', 'LOGIN_FAILED', 'LOGOUT', 'TOTP_ENROLLMENT_STARTED', 'TOTP_ENROLLED', 'MFA_SUCCEEDED', 'MFA_FAILED', 'TOTP_REPLAY_REJECTED', 'RECOVERY_CODES_GENERATED', 'RECOVERY_CODES_REGENERATED', 'RECOVERY_CODE_CONSUMED', 'RECOVERY_AUTH_SUCCEEDED', 'RECOVERY_AUTH_FAILED', 'TOTP_REPLACEMENT_STARTED', 'TOTP_REPLACED'];
    private const OLD_COMPONENTS = ['IDENTITY_BOOTSTRAP', 'RBAC_BOOTSTRAP', 'RBAC_MUTATION'];
    private const COMPONENTS = ['IDENTITY_BOOTSTRAP', 'RBAC_BOOTSTRAP', 'RBAC_MUTATION', 'AUTHENTICATION', 'MFA', 'RECOVERY', 'TOTP_REPLACEMENT'];
    private const OLD_REASONS = ['ACTOR_NOT_AUTHORIZED', 'TARGET_NOT_FOUND', 'TARGET_INACTIVE', 'UNKNOWN_ROLE', 'SELF_ASSIGNMENT', 'LAST_SECURITY_ADMIN', 'STORAGE_FAILURE', 'BOOTSTRAP_PRECONDITION'];
    private const REASONS = ['ACTOR_NOT_AUTHORIZED', 'TARGET_NOT_FOUND', 'TARGET_INACTIVE', 'UNKNOWN_ROLE', 'SELF_ASSIGNMENT', 'LAST_SECURITY_ADMIN', 'STORAGE_FAILURE', 'BOOTSTRAP_PRECONDITION', 'INVALID_CREDENTIALS', 'RATE_LIMITED', 'MFA_INVALID', 'TOTP_REPLAY', 'RECOVERY_INVALID'];

    public function getDescription(): string { return 'Extend only closed audit dimensions for authentication, MFA and recovery.'; }
    public function isTransactional(): bool { return false; }

    public function up(Schema $schema): void
    {
        $this->requireMySql();
        $this->replaceChecks(self::CODES, self::COMPONENTS, self::REASONS);
    }

    public function down(Schema $schema): void
    {
        $this->requireMySql();
        $this->abortIf((int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM ops_security_audit_events WHERE event_code NOT IN ('.self::values(self::OLD_CODES).')
             OR source_component NOT IN ('.self::values(self::OLD_COMPONENTS).')
             OR (reason_code IS NOT NULL AND reason_code NOT IN ('.self::values(self::OLD_REASONS).'))',
        ) !== 0, 'Cannot narrow audit dimensions while extended history exists.');
        $this->replaceChecks(self::OLD_CODES, self::OLD_COMPONENTS, self::OLD_REASONS);
    }

    private function replaceChecks(array $codes, array $components, array $reasons): void
    {
        $drop = $this->connection->getDatabasePlatform() instanceof MariaDBPlatform ? 'DROP CONSTRAINT ' : 'DROP CHECK ';
        // One ALTER preserves the checks atomically; historical storage and indexes are untouched.
        $this->addSql('ALTER TABLE ops_security_audit_events '
            .$drop.'chk_ops_audit_code, '.$drop.'chk_ops_audit_component, '.$drop.'chk_ops_audit_reason, '
            .'ADD CONSTRAINT chk_ops_audit_code CHECK (event_code IN ('.self::values($codes).')), '
            .'ADD CONSTRAINT chk_ops_audit_component CHECK (source_component IN ('.self::values($components).')), '
            .'ADD CONSTRAINT chk_ops_audit_reason CHECK (reason_code IS NULL OR reason_code IN ('.self::values($reasons).'))');
    }

    private static function values(array $values): string { return "'".implode("', '", $values)."'"; }

    private function requireMySql(): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform,
            'This migration targets MySQL and MariaDB only.');
    }
}
