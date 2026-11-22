<?php
declare(strict_types=1);
namespace Mrhbazhni\ToursApi\Tests\Operational;
use Doctrine\DBAL\{Connection, Schema\Schema};
use Mrhbazhni\ToursApi\Domain\{SystemClock, TransitionPolicy};
use Mrhbazhni\ToursApi\Infrastructure\{ConnectionFactory, LegacyOperationalTourRepository, OperationRepository};
use Psr\Log\NullLogger;

final class LocalFixture
{
    public static function connection(bool $reader = false): Connection
    {
        $url = getenv($reader ? 'API_LEGACY_READONLY_URL' : 'API_DATABASE_URL') ?: '';
        $parts = parse_url($url);
        if (getenv('APP_ENV') !== 'test' || ($parts['host'] ?? '') !== 'api-3a5-db' || ($parts['path'] ?? '') !== '/qa_3a5') throw new \RuntimeException('Local synthetic database guard.');
        return (new ConnectionFactory())->create($url);
    }
    public static function source(): LegacyOperationalTourRepository { return new LegacyOperationalTourRepository(self::connection(true)); }
    public static function operations(Connection $db): OperationRepository { return new OperationRepository($db, new SystemClock(), new TransitionPolicy()); }

    public static function schema(Connection $db): void
    {
        require_once dirname(__DIR__, 2).'/migrations/Version20261122000100.php';
        if (!$db->createSchemaManager()->tablesExist(['provisioning_operations'])) {
            $m = new \Mrhbazhni\ToursApi\Migrations\Version20261122000100($db, new NullLogger());
            $m->up(new Schema());
            foreach ($m->getSql() as $sql) $db->executeStatement($sql->getStatement());
        }
        // Minimal QA types inferred from legacy prepared queries, NOT a certified production DDL.
        foreach ([
            'tours' => 'tour_id BIGINT PRIMARY KEY AUTO_INCREMENT, wc_product_id BIGINT NOT NULL, name VARCHAR(200), ville VARCHAR(200), duration_minutes INT, min_capacity INT, max_capacity INT, base_price_adult DECIMAL(12,2), base_price_child DECIMAL(12,2), status VARCHAR(32), editorial_test_only TEXT NULL, updated_at DATETIME NULL',
            'legacy_product_operational_facts' => 'wc_product_id BIGINT PRIMARY KEY, product_type VARCHAR(40), experience_type VARCHAR(40) NULL, currency CHAR(3), timezone VARCHAR(80), published INT, purchasable INT, in_stock INT, catalog_price DECIMAL(12,2), provenance VARCHAR(80), observed_at DATETIME NULL',
            'time_slots' => 'slot_id BIGINT PRIMARY KEY AUTO_INCREMENT, tour_id BIGINT, start_time TIME, end_time TIME, week_days TEXT, status VARCHAR(32)',
            'tour_departures' => 'departure_id BIGINT PRIMARY KEY AUTO_INCREMENT, tour_id BIGINT, departure_date DATE, reference_start_time TIME, capacity_total INT, minimum_to_operate INT, booking_cutoff_datetime DATETIME NULL, status VARCHAR(32)',
            'tour_pickup_points' => 'pickup_id BIGINT PRIMARY KEY AUTO_INCREMENT, tour_id BIGINT, city VARCHAR(200), meeting_point VARCHAR(200), address TEXT NULL, pickup_time TIME, arrival_before_minutes INT, note TEXT NULL, sort_order INT, status VARCHAR(32)',
            'tour_seasonal_pricing' => 'qa_row_id BIGINT PRIMARY KEY AUTO_INCREMENT, tour_id BIGINT, season_name VARCHAR(200), season_type VARCHAR(32), start_date DATE, end_date DATE, adult_price DECIMAL(12,2), child_price DECIMAL(12,2), multiplier DECIMAL(8,4), status VARCHAR(32)',
            'pricing_rules' => 'rule_id BIGINT PRIMARY KEY AUTO_INCREMENT, tour_id BIGINT, rule_type VARCHAR(32), min_people INT, max_people INT, adjustment_type VARCHAR(32), adjustment_value DECIMAL(12,2), start_date DATE NULL, end_date DATE NULL',
            'qa_engine_receipts' => 'operation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY, fingerprint CHAR(64), tour_id VARCHAR(20), expected_revision VARCHAR(128), branch VARCHAR(16), state VARCHAR(16), result_code VARCHAR(40) NULL, revision VARCHAR(128) NULL',
            'qa_engine_effects' => 'operation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY, branch VARCHAR(16)',
        ] as $table => $columns) $db->executeStatement('CREATE TABLE IF NOT EXISTS '.$table.' ('.$columns.') ENGINE=InnoDB');
    }
    public static function clear(Connection $db): void
    {
        foreach (self::tables() as $table) $db->executeStatement('DELETE FROM '.$table);
    }
    public static function tables(): array { return ['provisioning_operations', 'qa_engine_receipts', 'qa_engine_effects', 'pricing_rules', 'tour_seasonal_pricing', 'tour_pickup_points', 'tour_departures', 'time_slots', 'legacy_product_operational_facts', 'tours']; }
    public static function seed(Connection $db): void
    {
        foreach ([[1,101,'tour',''],[2,102,'simple','organized_trip']] as [$id,$product,$type,$experience]) {
            $db->insert('tours', ['tour_id'=>$id,'wc_product_id'=>$product,'name'=>'Synthetic operational '.$id,'ville'=>'QA','duration_minutes'=>90,'min_capacity'=>1,'max_capacity'=>12,'base_price_adult'=>'55.00','base_price_child'=>'27.50','status'=>'active']);
            $db->insert('legacy_product_operational_facts', ['wc_product_id'=>$product,'product_type'=>$type,'experience_type'=>$experience,'currency'=>'EUR','timezone'=>'Africa/Casablanca','published'=>1,'purchasable'=>1,'in_stock'=>1,'catalog_price'=>'55.00','provenance'=>'verified_wp_operational_v1']);
        }
        $db->insert('time_slots', ['slot_id'=>1,'tour_id'=>1,'start_time'=>'09:00:00','end_time'=>'10:30:00','week_days'=>'[1,2,3,4,5,6,7]','status'=>'active']);
        $db->insert('tour_departures', ['departure_id'=>1,'tour_id'=>2,'departure_date'=>'2027-01-15','reference_start_time'=>'06:15:00','capacity_total'=>30,'minimum_to_operate'=>4,'booking_cutoff_datetime'=>'2027-01-14 18:00:00','status'=>'open']);
        $db->insert('tour_pickup_points', ['pickup_id'=>1,'tour_id'=>2,'city'=>'QA city','meeting_point'=>'QA meeting','pickup_time'=>'05:45:00','arrival_before_minutes'=>15,'sort_order'=>1,'status'=>'active']);
        $db->insert('tour_seasonal_pricing', ['tour_id'=>2,'season_name'=>'QA season','season_type'=>'low','start_date'=>'2027-01-01','end_date'=>'2027-01-31','adult_price'=>'49.50','child_price'=>'24.75','multiplier'=>'0.9000','status'=>'active']);
        $db->insert('pricing_rules', ['rule_id'=>1,'tour_id'=>2,'rule_type'=>'group_discount','min_people'=>5,'max_people'=>9,'adjustment_type'=>'percentage','adjustment_value'=>'10.00']);
    }
}
