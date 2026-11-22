<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261109000100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Precreate the one-shot OPS identity bootstrap lifecycle state.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->requireMySql();
        $this->addSql("CREATE TABLE ops_identity_bootstrap (
            bootstrap_key VARBINARY(32) NOT NULL PRIMARY KEY,
            created_at DATETIME(6) NOT NULL,
            consumed_at DATETIME(6) DEFAULT NULL,
            consumed_user_id BIGINT UNSIGNED DEFAULT NULL,
            CONSTRAINT chk_ops_bootstrap_key CHECK (bootstrap_key = 'initial_ops_identity'),
            CONSTRAINT chk_ops_bootstrap_consumed CHECK (
                (consumed_at IS NULL AND consumed_user_id IS NULL)
                OR (consumed_at IS NOT NULL AND consumed_user_id IS NOT NULL AND consumed_user_id > 0)
            )
        ) ENGINE=InnoDB");
        // Keep the consumed user ID even if the identity is later removed.
        $this->addSql("INSERT INTO ops_identity_bootstrap (bootstrap_key, created_at)
            VALUES ('initial_ops_identity', UTC_TIMESTAMP(6))");
    }

    public function down(Schema $schema): void
    {
        $this->requireMySql();
        $this->abortIf($this->connection->isTransactionActive() || !$this->connection->isAutoCommit(),
            'Bootstrap downgrade requires an autocommit migration connection.');
        $pristine = "bootstrap_key = 'initial_ops_identity' AND consumed_at IS NULL AND consumed_user_id IS NULL";
        $this->abortIf((int) $this->connection->fetchOne("SELECT COUNT(*) FROM ops_identity_bootstrap WHERE ".$pristine) !== 1,
            'A missing or consumed bootstrap singleton cannot be downgraded.');

        // DELETE serializes with bootstrap's row lock. After it commits, runtime
        // must refuse the missing row, even if the following DDL is interrupted.
        $this->addSql('CREATE TEMPORARY TABLE ops_bootstrap_down_guard (affected INT NOT NULL PRIMARY KEY)');
        $this->addSql('INSERT INTO ops_bootstrap_down_guard (affected) VALUES (0)');
        $this->addSql('DELETE FROM ops_identity_bootstrap WHERE '.$pristine);
        // A zero-row DELETE collides with the guard's primary key before DROP.
        $this->addSql('INSERT INTO ops_bootstrap_down_guard (affected) VALUES (ROW_COUNT())');
        $this->addSql('DROP TABLE ops_identity_bootstrap');
        $this->addSql('DROP TEMPORARY TABLE ops_bootstrap_down_guard');
    }

    private function requireMySql(): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform,
            'This migration targets MySQL and MariaDB only.');
    }
}
