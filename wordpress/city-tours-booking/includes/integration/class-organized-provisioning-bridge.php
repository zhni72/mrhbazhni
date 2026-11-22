<?php
/** Unwired foundation. CREATE identity mismatch is NOT resolved by this class. */
class CityToursOrganizedProvisioningBridge {
    private $repository;private $executor;private $payload;private $current_revision;private $result_revision;private $harness;
    public function __construct(CityToursOrganizedProvisioningReceiptRepository $repository,CityToursOrganizedTripProvisioningExecutor $executor,callable $payload,callable $current_revision,callable $result_revision,bool $local_harness=false){$this->repository=$repository;$this->executor=$executor;$this->payload=$payload;$this->current_revision=$current_revision;$this->result_revision=$result_revision;$this->harness=$local_harness;}
    public function lookup(array $command): array {
        try{$c=CityToursOrganizedProvisioningReceiptRepository::command($command);return $this->wire($this->repository->lookup($c));}
        catch(DomainException $e){return ['state'=>'CONFLICT','result_code'=>'command_conflict'];}
        catch(Throwable $e){return ['state'=>'UNAVAILABLE','result_code'=>'bridge_unavailable'];}
    }
    public function execute(array $command): array {
        if(!$this->harness || getenv('APP_ENV')!=='test' || getenv('QA_3A6_HARNESS')!=='1')return ['state'=>'DISABLED','result_code'=>'organized_create_identity_unresolved'];
        $locked=false;
        try {
            if(($this->repository->connection()->query('SELECT DATABASE()')->fetch_row()[0]??'')!=='qa_3a6')return ['state'=>'DISABLED','result_code'=>'organized_create_identity_unresolved'];
            $c=CityToursOrganizedProvisioningReceiptRepository::command($command);
            if(!$this->repository->transactional_tables())return ['state'=>'UNAVAILABLE','result_code'=>'non_transactional_source'];
            $locked=$this->repository->lock($c);if(!$locked){$known=$this->repository->lookup($c);return $known===null?['state'=>'RUNNING','result_code'=>'operation_in_progress']:$this->wire($known);}
            $row=$this->repository->claim($c);if($row['state']!=='RUNNING')return $this->wire($row);
            if(($this->current_revision)($c)!==$c['expected_revision'])return $this->wire($this->repository->finish_without_effect($c,'REJECTED','revision_conflict'));
            $payload=($this->payload)($c);if(!is_array($payload))throw new RuntimeException('payload_unavailable');
            $context=new CityToursOrganizedProvisioningReceiptContext($this->repository,$c,$this->current_revision,$this->result_revision);
            $result=$this->executor->provision_with_receipt($payload,$context);
            if(!empty($result['success']))return $this->wire($this->repository->lookup($c));
            $code=(string)($result['code']??'provisioning_failed');
            if($code==='commit_outcome_unknown')return ['state'=>'UNAVAILABLE','result_code'=>$code];
            $state=in_array($code,['preflight_failed','active_mapping_exists','inactive_mapping_requires_review','product_state_changed','revision_conflict'],true)?'REJECTED':'FAILED';
            return $this->wire($this->repository->finish_without_effect($c,$state,$code));
        }catch(DomainException $e){return ['state'=>'CONFLICT','result_code'=>'command_conflict'];}
        catch(Throwable $e){return ['state'=>'UNAVAILABLE','result_code'=>'bridge_unavailable'];}
        finally{if($locked)try{$this->repository->unlock($c);}catch(Throwable $e){}}
    }
    private function wire(?array $row): array {
        if($row===null)return ['state'=>'NOT_STARTED','result_code'=>null];
        $out=['state'=>$row['state'],'result_code'=>$row['result_code'],'operation_id'=>$row['operation_id'],'tour_id'=>$row['tour_id'],'authoritative_revision'=>$row['authoritative_revision']];
        if($row['state']==='SUCCEEDED')$out['result']=json_decode($row['result_json'],true,512,JSON_THROW_ON_ERROR);return $out;
    }
}
