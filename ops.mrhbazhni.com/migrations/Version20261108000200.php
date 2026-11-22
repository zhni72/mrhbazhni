<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261108000200 extends AbstractMigration
{
    public function getDescription(): string { return 'Add isolated lost-device TOTP replacement and lifecycle metadata.'; }
    public function isTransactional(): bool { return false; }

    public function up(Schema $schema): void
    {
        $this->assertPlatform();
        $this->addSql("CREATE TABLE ops_mfa_totp_replacements (
            id BIGINT UNSIGNED AUTO_INCREMENT NOT NULL,
            ops_user_id BIGINT UNSIGNED NOT NULL,
            old_totp_id BIGINT UNSIGNED NOT NULL,
            old_confirmed_at DATETIME(6) NOT NULL,
            quarantined_at DATETIME(6) NOT NULL,
            old_revoked_at DATETIME(6) DEFAULT NULL,
            status VARCHAR(9) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            reason VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'LOST_DEVICE',
            secret_ciphertext BLOB DEFAULT NULL,
            secret_nonce BINARY(24) DEFAULT NULL,
            secret_key_version SMALLINT UNSIGNED DEFAULT NULL,
            security_version INT UNSIGNED NOT NULL,
            started_at DATETIME(6) NOT NULL,
            expires_at DATETIME(6) NOT NULL,
            confirmed_at DATETIME(6) DEFAULT NULL,
            completed_at DATETIME(6) DEFAULT NULL,
            expired_at DATETIME(6) DEFAULT NULL,
            pending_owner BIGINT UNSIGNED GENERATED ALWAYS AS
                (CASE WHEN status = 'PENDING' THEN ops_user_id ELSE NULL END) STORED,
            PRIMARY KEY (id),
            UNIQUE INDEX uniq_ops_totp_replacement_pending (pending_owner),
            INDEX idx_ops_totp_replacement_owner (ops_user_id, id),
            CONSTRAINT fk_ops_totp_replacement_owner FOREIGN KEY (ops_user_id)
                REFERENCES ops_users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
            CONSTRAINT chk_ops_totp_replacement_times CHECK (
                old_confirmed_at <= quarantined_at AND quarantined_at <= started_at
                AND expires_at > started_at AND security_version >= 1 AND reason = 'LOST_DEVICE'
            ),
            CONSTRAINT chk_ops_totp_replacement_state CHECK (
                (status = 'PENDING' AND CHAR_LENGTH(status) = 7
                    AND secret_ciphertext IS NOT NULL AND secret_nonce IS NOT NULL
                    AND secret_key_version IS NOT NULL AND secret_key_version >= 1
                    AND confirmed_at IS NULL AND completed_at IS NULL AND old_revoked_at IS NULL AND expired_at IS NULL)
                OR (status = 'EXPIRED' AND CHAR_LENGTH(status) = 7
                    AND secret_ciphertext IS NULL AND secret_nonce IS NULL AND secret_key_version IS NULL
                    AND confirmed_at IS NULL AND completed_at IS NULL AND old_revoked_at IS NULL
                    AND expired_at IS NOT NULL AND expired_at > expires_at)
                OR (status = 'COMPLETED' AND CHAR_LENGTH(status) = 9
                    AND secret_ciphertext IS NULL AND secret_nonce IS NULL AND secret_key_version IS NULL
                    AND confirmed_at IS NOT NULL AND confirmed_at BETWEEN started_at AND expires_at
                    AND completed_at IS NOT NULL AND completed_at = confirmed_at
                    AND old_revoked_at IS NOT NULL AND old_revoked_at = completed_at AND expired_at IS NULL)
            )
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
    }

    public function down(Schema $schema): void
    {
        $this->assertPlatform();
        $this->abortIf((int) $this->connection->fetchOne('SELECT COUNT(*) FROM ops_mfa_totp_replacements') !== 0,
            'Replacement lifecycle history makes this downgrade unsafe.');
        $this->addSql('DROP TABLE ops_mfa_totp_replacements');
    }

    private function assertPlatform(): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'MySQL or MariaDB required.');
    }
}
