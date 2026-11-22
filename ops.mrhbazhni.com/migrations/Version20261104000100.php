<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261104000100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the independent OPS identity persistence root without user data.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $this->abortIf(!$platform instanceof AbstractMySQLPlatform, 'This migration targets MySQL and MariaDB only.');

        $table = new Table('ops_users');
        $table->addOption('engine', 'InnoDB');
        $table->addOption('charset', 'utf8mb4');
        $table->addOption('collation', 'utf8mb4_bin');
        $table->addColumn('id', Types::BIGINT, ['unsigned' => true, 'autoincrement' => true]);
        $table->addColumn('email', Types::STRING, ['length' => 254]);
        $table->addColumn('email_canonical', Types::STRING, ['length' => 254]);
        $table->addColumn('password_hash', Types::STRING, ['length' => 255]);
        $table->addColumn('status', Types::STRING, ['length' => 32]);
        $table->addColumn('display_name', Types::STRING, ['length' => 160]);
        $table->addColumn('security_version', Types::INTEGER, ['unsigned' => true, 'default' => 1]);

        // Both target families support DATETIME(6); DBAL's default declaration loses microseconds.
        foreach (['created_at', 'updated_at'] as $column) {
            $table->addColumn($column, Types::DATETIME_IMMUTABLE, ['columnDefinition' => 'DATETIME(6) NOT NULL']);
        }
        foreach (['last_login_at', 'credentials_changed_at'] as $column) {
            $table->addColumn($column, Types::DATETIME_IMMUTABLE, [
                'notnull' => false,
                'columnDefinition' => 'DATETIME(6) DEFAULT NULL',
            ]);
        }

        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['email_canonical'], 'uniq_ops_users_email_canonical');

        foreach ($platform->getCreateTableSQL($table) as $sql) {
            $this->addSql($sql);
        }
        $this->addSql('ALTER TABLE ops_users ADD CONSTRAINT chk_ops_users_security_version_positive CHECK (security_version >= 1)');
    }

    public function down(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $this->abortIf(!$platform instanceof AbstractMySQLPlatform, 'This migration targets MySQL and MariaDB only.');
        $this->addSql($platform->getDropTableSQL('ops_users'));
    }
}
