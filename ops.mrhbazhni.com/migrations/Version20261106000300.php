<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261106000300 extends AbstractMigration
{
    public function getDescription(): string { return 'Add retained recovery batch lifecycle and an owner-bound active pointer.'; }
    public function isTransactional(): bool { return false; }

    public function up(Schema $schema): void
    {
        $this->assertPlatform();
        $this->validateLegacyRecoveryRows();
        // Reject ambiguous legacy history before any MySQL-family implicit DDL commit.
        $history = $this->connection->fetchAllAssociative(
            'SELECT batch_id, ops_user_id, MIN(created_at) AS first_created, MAX(used_at) AS last_used,
             SUM(CASE WHEN used_at IS NULL THEN 1 ELSE 0 END) AS remaining
             FROM ops_mfa_recovery_codes GROUP BY batch_id, ops_user_id',
        );
        $owners = $active = [];
        foreach ($history as $row) {
            $batch = $row['batch_id']; $user = (string) $row['ops_user_id'];
            $this->abortIf(!preg_match('/\A[0-9a-f]{32}\z/D', $batch), 'Legacy recovery batch identifiers require review.');
            $this->abortIf(isset($owners[$batch]) && $owners[$batch] !== $user, 'Legacy recovery batch ownership requires review.');
            $owners[$batch] = $user;
            if ((int) $row['remaining'] > 0) {
                $this->abortIf(isset($active[$user]), 'Multiple unused legacy recovery batches require review.');
                $active[$user] = true;
            }
            if ((int) $row['remaining'] === 0) {
                $firstCreated = $this->parseLegacyTimestamp($row['first_created']);
                $lastUsed = $this->parseLegacyTimestamp($row['last_used']);
                $this->abortIf($firstCreated === null || $lastUsed === null || $lastUsed < $firstCreated,
                    'Legacy recovery timestamps require review.');
            }
        }

        $this->addSql("CREATE TABLE ops_mfa_recovery_batches (
            batch_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            ops_user_id BIGINT UNSIGNED NOT NULL,
            status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            created_at DATETIME(6) NOT NULL,
            revoked_at DATETIME(6) DEFAULT NULL,
            exhausted_at DATETIME(6) DEFAULT NULL,
            revocation_reason VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
            active_ops_user_id BIGINT UNSIGNED GENERATED ALWAYS AS
                (CASE WHEN status = 'ACTIVE' THEN ops_user_id ELSE NULL END) STORED,
            PRIMARY KEY (batch_id),
            UNIQUE INDEX uniq_ops_recovery_batch_owner (batch_id, ops_user_id),
            UNIQUE INDEX uniq_ops_recovery_batch_state (batch_id, ops_user_id, status),
            UNIQUE INDEX uniq_ops_recovery_active_owner (active_ops_user_id),
            INDEX idx_ops_recovery_batch_user (ops_user_id, created_at),
            CONSTRAINT fk_ops_recovery_batch_user FOREIGN KEY (ops_user_id)
                REFERENCES ops_users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
            CONSTRAINT chk_ops_recovery_batch_id CHECK
                (CHAR_LENGTH(batch_id) = 32 AND batch_id REGEXP '^[0-9a-f]{32}$'),
            CONSTRAINT chk_ops_recovery_batch_lifecycle CHECK (
                (status = 'ACTIVE' AND CHAR_LENGTH(status) = 6 AND revoked_at IS NULL
                    AND exhausted_at IS NULL AND revocation_reason IS NULL)
                OR (status = 'REVOKED' AND CHAR_LENGTH(status) = 7 AND revoked_at IS NOT NULL
                    AND revoked_at >= created_at AND exhausted_at IS NULL
                    AND revocation_reason IS NOT NULL AND CHAR_LENGTH(revocation_reason) BETWEEN 1 AND 64)
                OR (status = 'EXHAUSTED' AND CHAR_LENGTH(status) = 9 AND exhausted_at IS NOT NULL
                    AND exhausted_at >= created_at AND revoked_at IS NULL AND revocation_reason IS NULL)
            )
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");
        $this->addSql("CREATE TABLE ops_mfa_recovery_active_batches (
            ops_user_id BIGINT UNSIGNED NOT NULL,
            batch_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            batch_status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'ACTIVE',
            PRIMARY KEY (ops_user_id),
            UNIQUE INDEX uniq_ops_recovery_pointer_batch (batch_id),
            INDEX idx_ops_recovery_pointer_state (batch_id, ops_user_id, batch_status),
            CONSTRAINT fk_ops_recovery_pointer_user FOREIGN KEY (ops_user_id)
                REFERENCES ops_users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
            CONSTRAINT fk_ops_recovery_pointer_state FOREIGN KEY (batch_id, ops_user_id, batch_status)
                REFERENCES ops_mfa_recovery_batches (batch_id, ops_user_id, status)
                ON DELETE RESTRICT ON UPDATE RESTRICT,
            CONSTRAINT chk_ops_recovery_pointer_active CHECK
                (batch_status = 'ACTIVE' AND CHAR_LENGTH(batch_status) = 6)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin");

        // Retain all code rows and their real consumption times, including legacy batches.
        $this->addSql("INSERT INTO ops_mfa_recovery_batches
            (batch_id, ops_user_id, status, created_at, exhausted_at)
            SELECT batch_id, ops_user_id,
                CASE WHEN SUM(CASE WHEN used_at IS NULL THEN 1 ELSE 0 END) > 0 THEN 'ACTIVE' ELSE 'EXHAUSTED' END,
                MIN(created_at),
                CASE WHEN SUM(CASE WHEN used_at IS NULL THEN 1 ELSE 0 END) = 0 THEN MAX(used_at) ELSE NULL END
            FROM ops_mfa_recovery_codes GROUP BY batch_id, ops_user_id");
        $this->addSql("INSERT INTO ops_mfa_recovery_active_batches (ops_user_id, batch_id, batch_status)
            SELECT ops_user_id, batch_id, 'ACTIVE' FROM ops_mfa_recovery_batches WHERE status = 'ACTIVE'");
        $this->addSql('CREATE INDEX idx_ops_recovery_code_batch_owner ON ops_mfa_recovery_codes (batch_id, ops_user_id)');
        $this->addSql('ALTER TABLE ops_mfa_recovery_codes ADD CONSTRAINT fk_ops_recovery_code_batch
            FOREIGN KEY (batch_id, ops_user_id) REFERENCES ops_mfa_recovery_batches (batch_id, ops_user_id)
            ON DELETE RESTRICT ON UPDATE RESTRICT');
    }

    public function down(Schema $schema): void
    {
        $this->assertPlatform();
        // Removing metadata must not silently resurrect previously revoked unused codes.
        $unsafe = $this->connection->fetchOne("SELECT COUNT(*)
            FROM ops_mfa_recovery_codes c
            INNER JOIN ops_mfa_recovery_batches b ON b.batch_id = c.batch_id AND b.ops_user_id = c.ops_user_id
            WHERE b.status = 'REVOKED' AND c.used_at IS NULL");
        $this->abortIf((int) $unsafe !== 0, 'Downgrade would lose recovery revocation semantics; reviewed archival is required.');
        $this->addSql('ALTER TABLE ops_mfa_recovery_codes DROP FOREIGN KEY fk_ops_recovery_code_batch');
        $this->addSql('DROP INDEX idx_ops_recovery_code_batch_owner ON ops_mfa_recovery_codes');
        $this->addSql('DROP TABLE ops_mfa_recovery_active_batches');
        $this->addSql('DROP TABLE ops_mfa_recovery_batches');
    }

    private function validateLegacyRecoveryRows(): void
    {
        foreach ($this->connection->iterateAssociative(
            'SELECT id, ops_user_id, batch_id, created_at, used_at FROM ops_mfa_recovery_codes ORDER BY id',
        ) as $row) {
            $created = $this->parseLegacyTimestamp($row['created_at'] ?? null);
            $this->abortIf($created === null, $this->legacyRowError($row, 'invalid_created_at'));
            $this->abortIf(!array_key_exists('used_at', $row), $this->legacyRowError($row, 'missing_used_at'));
            $used = $row['used_at'] === null ? null : $this->parseLegacyTimestamp($row['used_at']);
            $this->abortIf($row['used_at'] !== null && $used === null, $this->legacyRowError($row, 'invalid_used_at'));
            $this->abortIf($used !== null && $used < $created, $this->legacyRowError($row, 'used_before_created'));
        }
    }

    private function parseLegacyTimestamp(mixed $raw): ?\DateTimeImmutable
    {
        // DBAL returns DATETIME strings. Accept whole seconds or exactly six decimals.
        if (!is_string($raw) || !preg_match('/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{6})?\z/D', $raw)) {
            return null;
        }
        $canonical = strlen($raw) === 19 ? $raw.'.000000' : $raw;
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $canonical, new \DateTimeZone('UTC'));
        return $date !== false && $date->format('Y-m-d H:i:s.u') === $canonical ? $date : null;
    }

    private function legacyRowError(array $row, string $category): string
    {
        $id = (string) ($row['id'] ?? '');
        $batch = (string) ($row['batch_id'] ?? '');
        $id = preg_match('/\A[1-9][0-9]{0,19}\z/D', $id) ? $id : '[invalid]';
        $batch = preg_match('/\A[0-9a-f]{32}\z/D', $batch) ? $batch : '[invalid]';
        return sprintf('Legacy recovery row %s, batch %s: %s.', $id, $batch, $category);
    }

    private function assertPlatform(): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'MySQL or MariaDB required.');
    }
}
