<?php
/** Engine-local receipt persistence; all statements are fixed and prepared. */
class CityToursOrganizedProvisioningReceiptRepository {
    private $db;
    public function __construct(mysqli $db){$this->db=$db;}
    public function connection(): mysqli{return $this->db;}
    public function owns_lock(array $c): bool{return (int)($this->select('SELECT IS_USED_LOCK(?) AS owner',[$this->key($c)])[0]['owner']??0)===$this->db->thread_id;}
    public static function command(array $c): array {
        if(count($c)!==3 || array_diff(['operation_id','tour_id','expected_revision'],array_keys($c)))throw new InvalidArgumentException('invalid_command');
        foreach($c as $v)if(!is_string($v))throw new InvalidArgumentException('invalid_command');
        if(!preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D',$c['operation_id']) || !preg_match('/\A[1-9][0-9]{0,19}\z/D',$c['tour_id']) || !preg_match('/\A[A-Za-z0-9_-]{1,128}\z/D',$c['expected_revision']))throw new InvalidArgumentException('invalid_command');
        return ['operation_id'=>$c['operation_id'],'tour_id'=>$c['tour_id'],'expected_revision'=>$c['expected_revision']];
    }
    public static function fingerprint(array $c): string{return hash('sha256',json_encode(['tour_id'=>$c['tour_id'],'expected_revision'=>$c['expected_revision']],JSON_THROW_ON_ERROR));}
    public function lock(array $c): bool{return (int)($this->select('SELECT GET_LOCK(?,0) AS acquired',[$this->key($c)])[0]['acquired']??0)===1;}
    public function unlock(array $c): void{$this->select('SELECT RELEASE_LOCK(?) AS released',[$this->key($c)]);}
    private function key(array $c): string{return 'orgreceipt_'.substr(hash('sha256',$c['operation_id']),0,48);}
    public function lookup(array $c): ?array {
        $row=$this->select('SELECT * FROM organized_provisioning_receipts WHERE operation_id=?',[$c['operation_id']])[0]??null;
        if($row!==null && ($row['tour_id']!==$c['tour_id'] || $row['expected_revision']!==$c['expected_revision'] || !hash_equals($row['command_fingerprint'],self::fingerprint($c))))throw new DomainException('command_conflict');
        return $row;
    }
    public function claim(array $c): array {
        if($this->in_transaction() || !$this->owns_lock($c))throw new LogicException('receipt_claim_requires_lock');
        $this->db->begin_transaction();
        try {
            $old=$this->lookup($c);
            if($old===null)$this->execute('INSERT INTO organized_provisioning_receipts(operation_id,tour_id,expected_revision,command_fingerprint,state,created_at) VALUES(?,?,?,?,?,UTC_TIMESTAMP(6))',[$c['operation_id'],$c['tour_id'],$c['expected_revision'],self::fingerprint($c),'RUNNING']);
            $row=$this->lookup($c);if(!$this->db->commit())throw new RuntimeException('claim_unknown');return $row;
        }catch(Throwable $e){@$this->db->rollback();throw $e;}
    }
    public function transactional_tables(): bool {
        foreach(['tours','tour_departures','tour_pickup_points','time_slots','tour_seasonal_pricing','pricing_rules','organized_provisioning_receipts'] as $name){$row=$this->select('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?',[$name])[0]??[];if(strtoupper((string)($row['ENGINE']??''))!=='INNODB')return false;}return true;
    }
    public function succeed_inside_transaction(array $c,array $result,string $revision): void {
        if(!$this->in_transaction() || !$this->owns_lock($c) || !preg_match('/\A[A-Za-z0-9_-]{1,128}\z/D',$revision) || $revision===$c['expected_revision'])throw new LogicException('receipt_transaction_required');
        $statement=$this->execute("UPDATE organized_provisioning_receipts SET state='SUCCEEDED',result_code='organized_tour_provisioned',result_json=?,authoritative_revision=?,completed_at=UTC_TIMESTAMP(6) WHERE operation_id=? AND command_fingerprint=? AND state='RUNNING'",[json_encode($result,JSON_THROW_ON_ERROR),$revision,$c['operation_id'],self::fingerprint($c)]);
        $affected=$statement->affected_rows;$statement->close();
        if($affected!==1)throw new RuntimeException('receipt_not_written');
    }
    public function finish_without_effect(array $c,string $state,string $code): array {
        if($this->in_transaction() || !$this->owns_lock($c) || !in_array($state,['REJECTED','FAILED'],true) || !preg_match('/\A[a-z_]{1,64}\z/D',$code))throw new LogicException('invalid_terminal_state');
        $this->db->begin_transaction();
        try {$this->execute('UPDATE organized_provisioning_receipts SET state=?,result_code=?,completed_at=UTC_TIMESTAMP(6) WHERE operation_id=? AND command_fingerprint=? AND state=?',[$state,$code,$c['operation_id'],self::fingerprint($c),'RUNNING']);if(!$this->db->commit())throw new RuntimeException('terminal_unknown');return $this->lookup($c);}catch(Throwable $e){@$this->db->rollback();throw $e;}
    }
    private function in_transaction(): bool{return (int)($this->select('SELECT @@in_transaction AS active',[])[0]['active']??0)===1;}
    private function execute(string $sql,array $args): mysqli_stmt {$s=$this->db->prepare($sql);if(!$s)throw new RuntimeException('receipt_prepare_failed');if($args)$s->bind_param(str_repeat('s',count($args)),...$args);if(!$s->execute())throw new RuntimeException('receipt_write_failed');return $s;}
    private function select(string $sql,array $args): array{$s=$this->execute($sql,$args);$r=$s->get_result();$rows=$r->fetch_all(MYSQLI_ASSOC);$s->close();return $rows;}
}
