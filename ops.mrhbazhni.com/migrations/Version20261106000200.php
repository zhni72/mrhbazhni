<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\{Schema, Table};
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261106000200 extends AbstractMigration
{
    public function getDescription(): string { return 'Add an atomic, hash-only OPS TOTP replay ledger.'; }
    public function isTransactional(): bool { return false; }

    public function up(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $this->abortIf(!$platform instanceof AbstractMySQLPlatform, 'MySQL or MariaDB required.');
        $table = new Table('ops_mfa_totp_replays');
        $table->addOption('engine', 'InnoDB');
        $table->addOption('charset', 'utf8mb4');
        $table->addOption('collation', 'utf8mb4_bin');
        $table->addColumn('id', Types::BIGINT, ['unsigned' => true, 'autoincrement' => true]);
        $table->addColumn('ops_user_id', Types::BIGINT, ['unsigned' => true]);
        $table->addColumn('code_fingerprint', Types::BINARY, ['length' => 32, 'fixed' => true]);
        $table->addColumn('key_version', Types::SMALLINT, ['unsigned' => true]);
        $table->addColumn('used_at', Types::DATETIME_IMMUTABLE, ['columnDefinition' => 'DATETIME(6) NOT NULL']);
        $table->addColumn('expires_at', Types::DATETIME_IMMUTABLE, ['columnDefinition' => 'DATETIME(6) NOT NULL']);
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['ops_user_id', 'code_fingerprint'], 'uniq_ops_mfa_totp_replay_user_code');
        $table->addIndex(['expires_at'], 'idx_ops_mfa_totp_replay_expiry');
        $table->addForeignKeyConstraint('ops_users', ['ops_user_id'], ['id'],
            ['onDelete' => 'RESTRICT', 'onUpdate' => 'RESTRICT'], 'fk_ops_mfa_totp_replay_user');
        foreach ($platform->getCreateTableSQL($table) as $sql) $this->addSql($sql);
        $this->addSql('ALTER TABLE ops_mfa_totp_replays ADD CONSTRAINT chk_ops_mfa_totp_replay_version CHECK (key_version >= 1)');
        $this->addSql('ALTER TABLE ops_mfa_totp_replays ADD CONSTRAINT chk_ops_mfa_totp_replay_expiry CHECK (expires_at > used_at)');
    }

    public function down(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $this->abortIf(!$platform instanceof AbstractMySQLPlatform, 'MySQL or MariaDB required.');
        $this->addSql($platform->getDropTableSQL('ops_mfa_totp_replays'));
    }
}
