<?php
/** Explicit push only. No hooks/cron and no WordPress bootstrap. */
class CityToursWpTourFactsExporter {
    private $db;private $capture;private $publish;
    public function __construct(mysqli $db,callable $capture,callable $publish){$this->db=$db;$this->capture=$capture;$this->publish=$publish;}
    public function export(int $tour_id): array {
        if($tour_id<1)return ['success'=>false,'code'=>'invalid_tour'];
        $key='wpexport_'.substr(hash('sha256',(string)$tour_id),0,48);$locked=false;
        try {
            if((int)$this->db->query('SELECT @@in_transaction')->fetch_row()[0]!==0)throw new LogicException('nested_export_transaction');
            $locked=(int)($this->select('SELECT GET_LOCK(?,0) AS acquired',[$key])[0]['acquired']??0)===1;
            if(!$locked)return ['success'=>false,'code'=>'export_busy'];
            $old=$this->select('SELECT source_sequence,payload_fingerprint,payload_json,pending FROM wp_tour_facts_export_state WHERE tour_id=?',[$tour_id])[0]??null;
            if($old!==null && (int)$old['pending']===1){$payload=json_decode($old['payload_json'],true,32,JSON_THROW_ON_ERROR);}
            else {
                $mapping=$this->select('SELECT wc_product_id FROM tours WHERE tour_id=?',[$tour_id]);
                $product_id=(int)($mapping[0]['wc_product_id']??0);
                if(count($mapping)!==1 || $product_id<1 || (int)($this->select('SELECT COUNT(*) AS n FROM tours WHERE wc_product_id=?',[$product_id])[0]['n']??0)!==1)throw new RuntimeException('mapping_unavailable');
                $facts=($this->capture)($product_id);
                $keys=['product_exists','wc_product_type','experience_type','currency','timezone','published','purchasable','in_stock','catalog_price'];
                if(!is_array($facts) || count($facts)!==count($keys) || array_diff($keys,array_keys($facts)))throw new RuntimeException('invalid_capture');
                $payload=['schema_version'=>1,'tour_id'=>(string)$tour_id,'product_id'=>(string)$product_id]+$facts;
                ksort($payload,SORT_STRING);$revision='wp1_'.hash('sha256',self::json($payload));
                if($old!==null && (json_decode($old['payload_json'],true,32,JSON_THROW_ON_ERROR)['source_revision']??null)===$revision)$payload=json_decode($old['payload_json'],true,32,JSON_THROW_ON_ERROR);
                else {
                    $sequence=$old===null?1:(int)$old['source_sequence']+1;if($sequence>2147483647)throw new RuntimeException('export_sequence_exhausted');
                    $payload+=['source_revision'=>$revision,'source_sequence'=>$sequence,'exported_at'=>gmdate('Y-m-d\TH:i:s').'.000000Z'];
                    ksort($payload,SORT_STRING);$json=self::json($payload);$fingerprint=hash('sha256',$json);
                    $this->db->begin_transaction();
                    if($old===null)$this->execute('INSERT INTO wp_tour_facts_export_state(tour_id,source_sequence,payload_fingerprint,payload_json,pending) VALUES(?,?,?,?,1)',[$tour_id,$sequence,$fingerprint,$json]);
                    else $this->execute('UPDATE wp_tour_facts_export_state SET source_sequence=?,payload_fingerprint=?,payload_json=?,pending=1 WHERE tour_id=?',[$sequence,$fingerprint,$json,$tour_id]);
                    if(!$this->db->commit())throw new RuntimeException('export_commit_unknown');
                }
            }
            // Durable exact payload exists before network; a lost response retries these bytes.
            if(($this->publish)($payload)!==true)return ['success'=>false,'code'=>'export_pending','source_revision'=>$payload['source_revision'],'source_sequence'=>$payload['source_sequence']];
            $this->execute('UPDATE wp_tour_facts_export_state SET pending=0 WHERE tour_id=? AND source_sequence=? AND payload_fingerprint=?',[$tour_id,$payload['source_sequence'],hash('sha256',self::json($payload))]);
            return ['success'=>true,'code'=>'facts_exported','source_revision'=>$payload['source_revision'],'source_sequence'=>$payload['source_sequence']];
        }catch(Throwable $e){try{@$this->db->rollback();}catch(Throwable $ignored){}return ['success'=>false,'code'=>'export_unavailable'];}
        finally{if($locked)try{$this->select('SELECT RELEASE_LOCK(?) AS released',[$key]);}catch(Throwable $ignored){}}
    }
    public static function publish_wordpress_http(array $payload): bool {
        if(getenv('MRHBA_WP_FACTS_EXPORT_ENABLED')!=='1' || !function_exists('wp_remote_request'))return false;
        $url=(string)getenv('MRHBA_WP_FACTS_API_URL');$token=(string)getenv('MRHBA_WP_FACTS_API_TOKEN');$parts=parse_url($url);
        if(!is_array($parts) || ($parts['scheme']??'')!=='https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) || !preg_match('/\A[A-Za-z0-9._~+\/-]{32,512}={0,2}\z/D',$token))return false;
        $response=wp_remote_request(rtrim($url,'/').'/internal/v1/wp-tour-facts/'.$payload['tour_id'],['method'=>'PUT','timeout'=>10,'redirection'=>0,'sslverify'=>true,'headers'=>['Authorization'=>'Bearer '.$token,'Content-Type'=>'application/json'],'body'=>self::json($payload)]);
        if(is_wp_error($response) || wp_remote_retrieve_response_code($response)!==200)return false;
        $ack=json_decode(wp_remote_retrieve_body($response),true);
        return is_array($ack) && ($ack['accepted']??null)===true && ($ack['tour_id']??null)===$payload['tour_id'] && ($ack['source_revision']??null)===$payload['source_revision'] && ($ack['source_sequence']??null)===$payload['source_sequence'];
    }
    private static function json(array $data): string{ksort($data,SORT_STRING);return json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);}
    private function execute(string $sql,array $args): mysqli_stmt{$s=$this->db->prepare($sql);$s->bind_param(str_repeat('s',count($args)),...$args);if(!$s->execute())throw new RuntimeException('export_store_failed');return $s;}
    private function select(string $sql,array $args): array{$s=$this->execute($sql,$args);$rows=$s->get_result()->fetch_all(MYSQLI_ASSOC);$s->close();return $rows;}
}
