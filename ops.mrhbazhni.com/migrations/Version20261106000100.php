<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\{Schema, Table};
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261106000100 extends AbstractMigration
{
    public function getDescription(): string { return 'Add isolated encrypted TOTP and hash-only recovery persistence without enrollment data.'; }
    public function isTransactional(): bool { return false; }

    public function up(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $this->abortIf(!$platform instanceof AbstractMySQLPlatform, 'MySQL or MariaDB required.');
        $totp = $this->table('ops_mfa_totp');
        $totp->addColumn('status', Types::STRING, ['length' => 16]);
        $totp->addColumn('secret_ciphertext', Types::BLOB);
        $totp->addColumn('secret_nonce', Types::BINARY, ['length' => 24, 'fixed' => true]);
        $totp->addColumn('secret_key_version', Types::SMALLINT, ['unsigned' => true]);
        $this->timestamp($totp, 'created_at');
        $this->timestamp($totp, 'updated_at');
        $this->timestamp($totp, 'confirmed_at', true);
        $totp->addUniqueIndex(['ops_user_id'], 'uniq_ops_mfa_totp_user');
        $totp->addForeignKeyConstraint('ops_users', ['ops_user_id'], ['id'],
            ['onDelete' => 'RESTRICT', 'onUpdate' => 'RESTRICT'], 'fk_ops_mfa_totp_user');
        foreach ($platform->getCreateTableSQL($totp) as $sql) $this->addSql($sql);
        $this->addSql("ALTER TABLE ops_mfa_totp ADD CONSTRAINT chk_ops_mfa_totp_status CHECK (
            (status = 'PENDING' AND CHAR_LENGTH(status) = 7)
            OR (status = 'ACTIVE' AND CHAR_LENGTH(status) = 6)
            OR (status = 'REVOKED' AND CHAR_LENGTH(status) = 7))");
        $this->addSql('ALTER TABLE ops_mfa_totp ADD CONSTRAINT chk_ops_mfa_totp_key_version CHECK (secret_key_version >= 1)');

        $codes = $this->table('ops_mfa_recovery_codes');
        $codes->addColumn('batch_id', Types::STRING, ['length' => 32,
            'columnDefinition' => 'CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL']);
        $codes->addColumn('code_hash', Types::STRING, ['length' => 255,
            'columnDefinition' => 'VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL']);
        $this->timestamp($codes, 'created_at');
        $this->timestamp($codes, 'used_at', true);
        $codes->addUniqueIndex(['ops_user_id', 'code_hash'], 'uniq_ops_mfa_recovery_user_hash');
        $codes->addIndex(['ops_user_id', 'used_at'], 'idx_ops_mfa_recovery_unused');
        $codes->addIndex(['ops_user_id', 'batch_id'], 'idx_ops_mfa_recovery_batch');
        $codes->addForeignKeyConstraint('ops_users', ['ops_user_id'], ['id'],
            ['onDelete' => 'RESTRICT', 'onUpdate' => 'RESTRICT'], 'fk_ops_mfa_recovery_user');
        foreach ($platform->getCreateTableSQL($codes) as $sql) $this->addSql($sql);
    }

    public function down(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $this->abortIf(!$platform instanceof AbstractMySQLPlatform, 'MySQL or MariaDB required.');
        $this->addSql($platform->getDropTableSQL('ops_mfa_recovery_codes'));
        $this->addSql($platform->getDropTableSQL('ops_mfa_totp'));
    }

    private function table(string $name): Table
    {
        $table = new Table($name);
        $table->addOption('engine', 'InnoDB');
        $table->addOption('charset', 'utf8mb4');
        $table->addOption('collation', 'utf8mb4_bin');
        $table->addColumn('id', Types::BIGINT, ['unsigned' => true, 'autoincrement' => true]);
        $table->addColumn('ops_user_id', Types::BIGINT, ['unsigned' => true]);
        $table->setPrimaryKey(['id']);
        return $table;
    }

    private function timestamp(Table $table, string $name, bool $nullable = false): void
    {
        $table->addColumn($name, Types::DATETIME_IMMUTABLE, [
            'notnull' => !$nullable,
            'columnDefinition' => $nullable ? 'DATETIME(6) DEFAULT NULL' : 'DATETIME(6) NOT NULL',
        ]);
    }
}
