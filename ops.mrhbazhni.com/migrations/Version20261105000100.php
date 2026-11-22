<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261105000100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Restrict OPS identity status to the three exact V1 values.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->assertPlatform();
        // Length checks also reject trailing spaces under PAD SPACE collations.
        $this->addSql("ALTER TABLE ops_users ADD CONSTRAINT chk_ops_users_status CHECK (
            (status = 'ACTIVE' AND CHAR_LENGTH(status) = 6)
            OR (status = 'SUSPENDED' AND CHAR_LENGTH(status) = 9)
            OR (status = 'DISABLED' AND CHAR_LENGTH(status) = 8)
        )");
    }

    public function down(Schema $schema): void
    {
        $this->assertPlatform();
        $keyword = $this->connection->getDatabasePlatform() instanceof MariaDBPlatform ? 'CONSTRAINT' : 'CHECK';
        $this->addSql('ALTER TABLE ops_users DROP '.$keyword.' chk_ops_users_status');
    }

    private function assertPlatform(): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'MySQL or MariaDB required.');
    }
}
