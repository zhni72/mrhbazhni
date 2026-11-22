<?php
declare(strict_types=1);
namespace Mrhbazhni\ToursApi\Tests\Integration3A6;
use Doctrine\DBAL\{Connection,Schema\Schema};
use Mrhbazhni\ToursApi\Infrastructure\{ConnectionFactory,WpTourFactsRepository,LegacyOperationalTourRepository};
use Mrhbazhni\ToursApi\Domain\SystemClock;
use Psr\Log\NullLogger;

final class Fixture
{
    public static function db(bool $reader=false):Connection {
        $dsn=getenv($reader?'API_LEGACY_READONLY_URL':'API_DATABASE_URL')?:'';$p=parse_url($dsn);
        if(getenv('APP_ENV')!=='test' || ($p['host']??'')!=='api-3a6-db' || ($p['path']??'')!=='/qa_3a6')throw new \RuntimeException('3A6 isolation guard');
        return (new ConnectionFactory())->create($dsn);
    }
    public static function facts():WpTourFactsRepository{return new WpTourFactsRepository(self::db(),new SystemClock());}
    public static function source():LegacyOperationalTourRepository{return new LegacyOperationalTourRepository(self::db(true),self::facts());}
    public static function schema():void {
        $db=self::db();\Mrhbazhni\ToursApi\Tests\Operational\LocalFixture::schema($db);
        require_once dirname(__DIR__,2).'/migrations/Version20261122000200.php';
        if(!$db->createSchemaManager()->tablesExist(['wp_tour_facts_projection'])){$m=new \Mrhbazhni\ToursApi\Migrations\Version20261122000200($db,new NullLogger());$m->up(new Schema());foreach($m->getSql() as $q)$db->executeStatement($q->getStatement());}
        foreach([
            'qa_wp_posts'=>'ID BIGINT PRIMARY KEY,post_type VARCHAR(32),post_status VARCHAR(32),post_title TEXT,post_content TEXT',
            'qa_wp_postmeta'=>'meta_id BIGINT PRIMARY KEY AUTO_INCREMENT,post_id BIGINT,meta_key VARCHAR(80),meta_value TEXT',
            'qa_wp_terms'=>'term_id BIGINT PRIMARY KEY,slug VARCHAR(40)',
            'qa_wp_term_taxonomy'=>'term_taxonomy_id BIGINT PRIMARY KEY,term_id BIGINT,taxonomy VARCHAR(32)',
            'qa_wp_term_relationships'=>'object_id BIGINT,term_taxonomy_id BIGINT',
            'qa_wp_options'=>'option_name VARCHAR(80) PRIMARY KEY,option_value TEXT',
            'qa_create_candidates'=>'operation_id CHAR(36) PRIMARY KEY,product_id BIGINT,payload_json TEXT,current_revision VARCHAR(128),fault VARCHAR(32)',
        ] as $table=>$columns)$db->executeStatement('CREATE TABLE IF NOT EXISTS '.$table.'('.$columns.') ENGINE=InnoDB');
    }
    public static function tables():array{return array_merge(['wp_tour_facts_heads','wp_tour_facts_deliveries','wp_tour_facts_projection','organized_provisioning_receipts','wp_tour_facts_export_state','qa_create_candidates','qa_wp_postmeta','qa_wp_term_relationships','qa_wp_term_taxonomy','qa_wp_terms','qa_wp_posts','qa_wp_options'],\Mrhbazhni\ToursApi\Tests\Operational\LocalFixture::tables());}
    public static function clear(Connection $db):void{foreach(self::tables() as $table)$db->executeStatement('DELETE FROM '.$table);}
    public static function seed(Connection $db):void {
        \Mrhbazhni\ToursApi\Tests\Operational\LocalFixture::seed($db);
        foreach([[101,'tour',''],[102,'simple','organized_trip'],[9001,'simple','organized_trip'],[9002,'simple','organized_trip']] as [$id,$type,$experience]){
            $db->insert('qa_wp_posts',['ID'=>$id,'post_type'=>'product','post_status'=>'publish','post_title'=>'Synthetic editorial title','post_content'=>'Synthetic editorial body']);
            foreach(['_price'=>'55','_stock_status'=>'instock','_mzh_experience_type'=>$experience] as $key=>$value)$db->insert('qa_wp_postmeta',['post_id'=>$id,'meta_key'=>$key,'meta_value'=>$value]);
            $db->executeStatement('INSERT IGNORE INTO qa_wp_terms(term_id,slug) VALUES(?,?)',[$type==='tour'?1:2,$type]);
            $db->executeStatement('INSERT IGNORE INTO qa_wp_term_taxonomy(term_taxonomy_id,term_id,taxonomy) VALUES(?,?,?)',[$type==='tour'?1:2,$type==='tour'?1:2,'product_type']);
            $db->insert('qa_wp_term_relationships',['object_id'=>$id,'term_taxonomy_id'=>$type==='tour'?1:2]);
        }
        foreach(['woocommerce_currency'=>'EUR','timezone_string'=>'Africa/Casablanca'] as $k=>$v)$db->insert('qa_wp_options',['option_name'=>$k,'option_value'=>$v]);
    }
    public static function payload(int $product=9001):array {
        return ['product_id'=>$product,'tour'=>['name'=>'Synthetic original CREATE oracle','ville'=>'QA','duration_days'=>2,'duration_nights'=>1,'base_price_adult'=>'55.00','base_price_child'=>'27.50','min_capacity'=>1,'max_capacity'=>12],
            'departures'=>[['departure_date'=>'2027-01-15','reference_start_time'=>'06:15','capacity_total'=>30,'minimum_to_operate'=>4,'booking_cutoff_datetime'=>null,'status'=>'open']],
            'pickups'=>[['city'=>'QA','meeting_point'=>'Synthetic meeting','pickup_time'=>'05:45','arrival_before_minutes'=>15,'sort_order'=>1,'status'=>'active']],
            'technical_slot'=>['start_time'=>'06:15','end_time'=>'18:00','week_days'=>[1,2,3,4,5,6,7],'status'=>'active'],'seasonal_pricing'=>[],'pricing_rules'=>[]];
    }
    public static function command(int $n=1):array{return ['operation_id'=>sprintf('123e4567-e89b-42d3-a456-%012d',$n),'tour_id'=>'2','expected_revision'=>'qa_candidate_revision_1'];}
    public static function candidate(Connection $db,array $c,int $product=9001,string $fault=''):void{
        // Explicit QA-only fixture keyed by operation, NEVER an existing-tour -> product mapping.
        $db->insert('qa_create_candidates',['operation_id'=>$c['operation_id'],'product_id'=>$product,'payload_json'=>json_encode(self::payload($product),JSON_THROW_ON_ERROR),'current_revision'=>$c['expected_revision'],'fault'=>$fault]);
    }
}
