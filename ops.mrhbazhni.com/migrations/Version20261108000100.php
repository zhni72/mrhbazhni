<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261108000100 extends AbstractMigration
{
    public function getDescription(): string { return 'Add indexed keyed lookup for newly issued recovery codes.'; }
    public function isTransactional(): bool { return false; }

    public function up(Schema $schema): void
    {
        $this->assertPlatform();
        $this->addSql('ALTER TABLE ops_mfa_recovery_codes
            ADD lookup_fingerprint BINARY(32) DEFAULT NULL,
            ADD lookup_key_version SMALLINT UNSIGNED DEFAULT NULL,
            ADD CONSTRAINT chk_ops_recovery_lookup_pair CHECK (
                (lookup_fingerprint IS NULL AND lookup_key_version IS NULL)
                OR (lookup_fingerprint IS NOT NULL AND lookup_key_version IS NOT NULL AND lookup_key_version > 0)
            ),
            ADD UNIQUE INDEX uniq_ops_recovery_lookup (ops_user_id, lookup_key_version, lookup_fingerprint)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(true, 'Recovery lookup migration is forward-only; dropping fingerprints would disable issued codes.');
    }

    private function assertPlatform(): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'MySQL or MariaDB required.');
    }
}
