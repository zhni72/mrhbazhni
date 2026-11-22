<?php
declare(strict_types=1);
namespace Mrhbazhni\ToursApi\Migrations;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261122000200 extends AbstractMigration
{
    public function getDescription():string{return 'Add immutable WP operational fact snapshots and per-tour heads.';}
    public function isTransactional():bool{return false;}
    public function up(Schema $schema):void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform,'MariaDB/MySQL only.');
        $this->addSql("CREATE TABLE wp_tour_facts_projection (tour_id VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, product_id VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, source_revision VARCHAR(68) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, payload_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, payload_json TEXT NOT NULL, producer_id VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, exported_at DATETIME(6) NOT NULL, received_at DATETIME(6) NOT NULL, PRIMARY KEY(tour_id,source_revision)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $this->addSql("CREATE TABLE wp_tour_facts_deliveries (tour_id VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, source_sequence BIGINT UNSIGNED NOT NULL, source_revision VARCHAR(68) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, payload_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, payload_json TEXT NOT NULL, exported_at DATETIME(6) NOT NULL, received_at DATETIME(6) NOT NULL, PRIMARY KEY(tour_id,source_sequence), FOREIGN KEY(tour_id,source_revision) REFERENCES wp_tour_facts_projection(tour_id,source_revision), CHECK(source_sequence BETWEEN 1 AND 2147483647)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $this->addSql("CREATE TABLE wp_tour_facts_heads (tour_id VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY, source_sequence BIGINT UNSIGNED NOT NULL, source_revision VARCHAR(68) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, producer_id VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, FOREIGN KEY(tour_id,source_sequence) REFERENCES wp_tour_facts_deliveries(tour_id,source_sequence)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }
    public function down(Schema $schema):void{$this->throwIrreversibleMigrationException('Immutable integration history is retained.');}
}
