<?php
declare(strict_types=1);
namespace Mrhbazhni\ToursApi\Tests\Integration3A6;
use Doctrine\DBAL\Connection;
use Mrhbazhni\ToursApi\Domain\{ApiProblem,Command,OperationState,WpTourFactsSnapshot};
use Mrhbazhni\ToursApi\Infrastructure\OperationQueue;
use Mrhbazhni\ToursApi\Application\RecoverableExecutionWorker;
use Mrhbazhni\ToursApi\Tests\Operational\{LocalFixture,ReadySource};
use PHPUnit\Framework\{TestCase,Attributes\DataProvider};

final class IntegrationTest extends TestCase
{
    private Connection $db;
    protected function setUp():void{$this->db=Fixture::db();Fixture::clear($this->db);Fixture::seed($this->db);}
    protected function tearDown():void{Fixture::clear($this->db);$this->db->close();}
    private function export(int $id):array{$r=BridgeClient::http('http://api-3a6-bridge:8080/qa/export','POST',['tour_id'=>$id],getenv('QA_BRIDGE_TOKEN'));self::assertSame(200,$r[0]);return $r[1];}
    private function import(array $p,?string $token=null):array{return BridgeClient::http('http://api-3a6-provider:8080/internal/v1/wp-tour-facts/'.$p['tour_id'],'PUT',$p,$token??getenv('QA_WP_TOKEN'));}
    private function stored(string $id='2'):array{return Fixture::facts()->find($id)->payload;}
    private function execute(array $c,string $path='/qa/execute'):array{$r=BridgeClient::http('http://api-3a6-bridge:8080'.$path,'POST',$c,getenv('QA_BRIDGE_TOKEN'));self::assertSame(200,$r[0]);return $r[1]??[];}
    private function effects(int $product=9001):int{return (int)$this->db->fetchOne('SELECT COUNT(*) FROM tours WHERE wc_product_id=?',[$product]);}
    private function receipts():int{return (int)$this->db->fetchOne('SELECT COUNT(*) FROM organized_provisioning_receipts');}
    private function worker():RecoverableExecutionWorker{return new RecoverableExecutionWorker(new OperationQueue($this->db),LocalFixture::operations($this->db),new ReadySource(Fixture::source()),new BridgeClient());}
    private function admit(array $c,bool $running=false):void{$repo=LocalFixture::operations($this->db);$repo->admit('ops-qa',new Command($c['operation_id'],$c['tour_id'],$c['expected_revision']));if($running)$repo->transition($c['operation_id'],'ops-qa',OperationState::PENDING,OperationState::RUNNING);}
    private function operation(array $c):\Mrhbazhni\ToursApi\Domain\Operation{return LocalFixture::operations($this->db)->findOwned($c['operation_id'],'ops-qa');}

    public function testWpExportAndCombinedCatalogUseActualProjectionWithoutEditorialData():void{
        foreach([1=>'CLASSIC',2=>'ORGANIZED'] as $id=>$type){$r=$this->export($id);self::assertTrue($r['success']);self::assertSame(1,$r['source_sequence']);$tour=Fixture::source()->find((string)$id);self::assertSame($type,$tour['type']);$http=BridgeClient::http('http://api-3a6-provider:8080/v1/tours/'.$id,'GET',token:getenv('QA_OPS_TOKEN'));self::assertSame(200,$http[0]);self::assertSame($type,$http[1]['type']);}
        $raw=$this->db->fetchFirstColumn('SELECT payload_json FROM wp_tour_facts_projection');self::assertCount(2,$raw);
        foreach($raw as $json){self::assertStringNotContainsString('Synthetic editorial',$json);self::assertStringNotContainsString('post_content',$json);self::assertCount(12,json_decode($json,true));}
        self::assertSame(2,(int)$this->db->fetchOne('SELECT COUNT(*) FROM wp_tour_facts_heads'));
        self::assertSame(200,BridgeClient::http('http://api-3a6-provider:8080/v1/tours?limit=1','GET',token:getenv('QA_OPS_TOKEN'))[0]);
    }
    public function testIdempotentExporterAndEditorialOnlyChangePreserveRevisionAndSequence():void{
        $one=$this->export(2);$snapshot=$this->stored();$revision=Fixture::source()->find('2')['revision'];
        $this->db->executeStatement("UPDATE qa_wp_posts SET post_title='Changed SEO title',post_content='Different marketing' WHERE ID=102");
        self::assertSame($one,$this->export(2));self::assertSame($snapshot,$this->stored());self::assertSame($revision,Fixture::source()->find('2')['revision']);self::assertSame(1,(int)$this->db->fetchOne('SELECT COUNT(*) FROM wp_tour_facts_projection'));
    }
    public function testMetaChangeChangesFactsRevisionAndUnknownNeverBecomesClassic():void{
        $this->export(2);$before=$this->stored();
        $this->db->executeStatement("UPDATE qa_wp_postmeta SET meta_value='' WHERE post_id=102 AND meta_key='_mzh_experience_type'");
        $r=$this->export(2);self::assertSame(2,$r['source_sequence']);self::assertNotSame($before['source_revision'],$r['source_revision']);
        self::assertSame(503,BridgeClient::http('http://api-3a6-provider:8080/v1/tours/2','GET',token:getenv('QA_OPS_TOKEN'))[0]);
        $this->db->executeStatement('UPDATE qa_wp_term_relationships SET term_taxonomy_id=1 WHERE object_id=102');$this->export(2);self::assertSame('CLASSIC',Fixture::source()->find('2')['type']);
    }
    public function testOperationalFactsChangeAndReturnAreContentRevisionBased():void{
        $this->export(2);$before=$this->stored();$op=Fixture::source()->find('2')['revision'];
        $this->db->executeStatement("UPDATE qa_wp_posts SET post_status='draft' WHERE ID=102");$this->export(2);
        self::assertFalse($this->stored()['published']);self::assertFalse($this->stored()['purchasable']);self::assertNotSame($op,Fixture::source()->find('2')['revision']);
        $this->db->executeStatement("UPDATE qa_wp_posts SET post_status='publish' WHERE ID=102");$this->export(2);
        self::assertSame(3,$this->stored()['source_sequence']);self::assertSame($before['source_revision'],$this->stored()['source_revision']);self::assertSame($op,Fixture::source()->find('2')['revision']);
    }
    public function testTombstoneBlocksFallbackToOldFacts():void{
        $this->export(2);$this->db->executeStatement('DELETE FROM qa_wp_posts WHERE ID=102');self::assertTrue($this->export(2)['success']);self::assertFalse($this->stored()['product_exists']);
        try{Fixture::source()->find('2');self::fail('Tombstone ignored');}catch(ApiProblem $e){self::assertSame('BACKEND_UNAVAILABLE',$e->reason->value);}
    }
    public function testDedicatedScopeAndInvalidCredentialsAreRefused():void{
        $this->export(2);$p=$this->stored();
        self::assertSame(401,$this->import($p,str_repeat('x',40))[0]);self::assertSame(403,$this->import($p,getenv('QA_OPS_TOKEN'))[0]);
        self::assertSame(403,BridgeClient::http('http://api-3a6-provider:8080/v1/tours','GET',token:getenv('QA_WP_TOKEN'))[0]);
        self::assertSame(409,$this->import($p,getenv('QA_OTHER_WP_TOKEN'))[0]);self::assertSame(1,(int)$this->db->fetchOne('SELECT COUNT(*) FROM wp_tour_facts_projection'));
    }
    public static function badPayloads():iterable{yield ['missing'];yield ['editorial'];yield ['hash'];yield ['type'];}
    #[DataProvider('badPayloads')]
    public function testInvalidSnapshotHasNoPartialPersistence(string $bad):void{
        $this->export(2);$p=$this->stored();$before=$p;
        if($bad==='missing')unset($p['currency']);if($bad==='editorial')$p['post_content']='forbidden';if($bad==='hash')$p['source_revision']='wp1_'.str_repeat('0',64);if($bad==='type')$p['published']='yes';
        self::assertSame(400,$this->import($p)[0]);self::assertSame($before,$this->stored());self::assertSame(1,(int)$this->db->fetchOne('SELECT COUNT(*) FROM wp_tour_facts_projection'));
    }
    public function testSequenceImmutabilityReorderedJsonAndOldRetryCannotRollBackHead():void{
        $this->export(2);$old=$this->stored();self::assertSame(200,$this->import(array_reverse($old,true))[0]);
        $new=$old;$new['source_sequence']=3;self::assertSame(200,$this->import($new)[0]);
        self::assertSame(200,$this->import($old)[0]);self::assertSame(3,$this->stored()['source_sequence']);
        $stale=$old;$stale['source_sequence']=2;self::assertSame(409,$this->import($stale)[0]);
        $conflict=$old;$conflict['exported_at']='2026-11-22T12:00:01.000000Z';self::assertSame(409,$this->import($conflict)[0]);
        self::assertSame(1,(int)$this->db->fetchOne('SELECT COUNT(*) FROM wp_tour_facts_projection'));self::assertSame(2,(int)$this->db->fetchOne('SELECT COUNT(*) FROM wp_tour_facts_deliveries'));
    }
    public function testFactsAndHeadCommitTogetherAndPendingExportRetriesExactSnapshot():void{
        $this->db->executeStatement("CREATE TRIGGER qa_fail_head BEFORE INSERT ON wp_tour_facts_heads FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic head failure'");
        try{$r=$this->export(2);self::assertFalse($r['success']);self::assertSame(0,(int)$this->db->fetchOne('SELECT COUNT(*) FROM wp_tour_facts_projection'));self::assertSame(0,(int)$this->db->fetchOne('SELECT COUNT(*) FROM wp_tour_facts_heads'));self::assertSame(1,(int)$this->db->fetchOne('SELECT pending FROM wp_tour_facts_export_state WHERE tour_id=2'));$pending=$this->db->fetchOne('SELECT payload_json FROM wp_tour_facts_export_state WHERE tour_id=2');}
        finally{$this->db->executeStatement('DROP TRIGGER qa_fail_head');}
        self::assertTrue($this->export(2)['success']);self::assertSame(0,(int)$this->db->fetchOne('SELECT pending FROM wp_tour_facts_export_state WHERE tour_id=2'));self::assertSame($pending,$this->db->fetchOne('SELECT payload_json FROM wp_tour_facts_export_state WHERE tour_id=2'));
    }
    public function testReceiptSuccessRetryAndCommandConflictUseOriginalExecutor():void{
        $c=Fixture::command();Fixture::candidate($this->db,$c);$first=$this->execute($c);self::assertSame('SUCCEEDED',$first['state']);self::assertSame($first,$this->execute($c));
        self::assertSame(1,$this->effects());self::assertSame(1,$this->receipts());self::assertNotSame((int)$c['tour_id'],$first['result']['tour_id']);self::assertSame(9001,$first['result']['product_id']);self::assertSame(102,(int)$this->db->fetchOne('SELECT wc_product_id FROM tours WHERE tour_id=2'));
        foreach(['tour_id','expected_revision'] as $key){$different=$c;$different[$key]=$key==='tour_id'?'1':'different_revision';self::assertSame('CONFLICT',$this->execute($different)['state']);}
        self::assertSame(1,$this->effects());self::assertSame(1,$this->receipts());
    }
    public function testDefaultBridgeRemainsDisabledAndClaimRestartIsRecoverable():void{
        $c=Fixture::command();Fixture::candidate($this->db,$c);self::assertSame('DISABLED',$this->execute($c,'/qa/disabled')['state']);self::assertSame(0,$this->effects());self::assertSame(0,$this->receipts());
        self::assertSame('RUNNING',$this->execute($c,'/qa/claim')['state']);self::assertSame(0,$this->effects());self::assertSame(1,$this->receipts());self::assertSame('SUCCEEDED',$this->execute($c)['state']);self::assertSame(1,$this->effects());self::assertSame(1,$this->receipts());
    }
    public function testRevisionIsRecheckedImmediatelyBeforeOriginalWriter():void{
        $c=Fixture::command();Fixture::candidate($this->db,$c,9001,'revision_race');$r=$this->execute($c);self::assertSame('REJECTED',$r['state']);self::assertSame('revision_conflict',$r['result_code']);self::assertSame(0,$this->effects());self::assertSame('qa_changed_before_writer',$this->db->fetchOne('SELECT current_revision FROM qa_create_candidates WHERE operation_id=?',[$c['operation_id']]));
    }
    public function testSqlCommitAcknowledgementLossIsUnavailableThenReconcilesSuccess():void{
        $c=Fixture::command();Fixture::candidate($this->db,$c,9001,'commit_ack_lost');$r=$this->execute($c);self::assertSame('UNAVAILABLE',$r['state']);self::assertSame('commit_outcome_unknown',$r['result_code']);self::assertSame(1,$this->effects());self::assertSame(1,$this->receipts());
        $known=$this->execute($c,'/qa/lookup');self::assertSame('SUCCEEDED',$known['state']);self::assertSame($known,$this->execute($c));self::assertSame(1,$this->effects());
    }
    public function testExportAcknowledgementLossRetainsExactDurablePayload():void{
        $this->db->insert('qa_wp_options',['option_name'=>'qa_drop_export_ack','option_value'=>'1']);$r=$this->export(2);self::assertFalse($r['success']);self::assertSame(1,(int)$this->db->fetchOne('SELECT COUNT(*) FROM wp_tour_facts_projection'));self::assertSame(1,(int)$this->db->fetchOne('SELECT pending FROM wp_tour_facts_export_state WHERE tour_id=2'));$payload=$this->db->fetchOne('SELECT payload_json FROM wp_tour_facts_export_state WHERE tour_id=2');
        $this->db->executeStatement("UPDATE qa_wp_options SET option_value='0' WHERE option_name='qa_drop_export_ack'");self::assertTrue($this->export(2)['success']);self::assertSame($payload,$this->db->fetchOne('SELECT payload_json FROM wp_tour_facts_export_state WHERE tour_id=2'));self::assertSame(1,(int)$this->db->fetchOne('SELECT COUNT(*) FROM wp_tour_facts_projection'));
    }
    public function testRevisionConflictCreatesDurableRejectionWithoutWriter():void{
        $c=Fixture::command();Fixture::candidate($this->db,$c);$this->db->executeStatement("UPDATE qa_create_candidates SET current_revision='changed'");$r=$this->execute($c);self::assertSame('REJECTED',$r['state']);self::assertSame('revision_conflict',$r['result_code']);self::assertSame($r,$this->execute($c));self::assertSame(0,$this->effects());self::assertSame(1,$this->receipts());
    }
    public function testReceiptWriteFailureRollsBackOriginalBusinessEffects():void{
        $c=Fixture::command();Fixture::candidate($this->db,$c);
        $this->db->executeStatement("CREATE TRIGGER qa_fail_success_receipt BEFORE UPDATE ON organized_provisioning_receipts FOR EACH ROW BEGIN IF NEW.state='SUCCEEDED' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic receipt failure'; END IF; END");
        try{$r=$this->execute($c);self::assertSame('FAILED',$r['state']);self::assertSame(0,$this->effects());self::assertSame(1,$this->receipts());self::assertSame(1,(int)$this->db->fetchOne('SELECT COUNT(*) FROM tour_departures'));self::assertSame(1,(int)$this->db->fetchOne('SELECT COUNT(*) FROM tour_pickup_points'));}
        finally{$this->db->executeStatement('DROP TRIGGER qa_fail_success_receipt');}
        self::assertSame('FAILED',$this->execute($c)['state']);self::assertSame(0,$this->effects());
    }
    public function testPreflightRejectionIsDurableAndNoRulesAreBypassed():void{
        $c=Fixture::command();Fixture::candidate($this->db,$c);$p=Fixture::payload();$p['departures'][0]['reference_start_time']='25:00';$this->db->executeStatement('UPDATE qa_create_candidates SET payload_json=?',[json_encode($p)]);
        $r=$this->execute($c);self::assertSame('REJECTED',$r['state']);self::assertSame('preflight_failed',$r['result_code']);self::assertSame(0,$this->effects());self::assertSame($r,$this->execute($c));
    }
    public function testDifferentOperationsRemainSeparate():void{
        foreach([1=>9001,2=>9002] as $n=>$product){$c=Fixture::command($n);Fixture::candidate($this->db,$c,$product);self::assertSame('SUCCEEDED',$this->execute($c)['state']);}
        self::assertSame(1,$this->effects(9001));self::assertSame(1,$this->effects(9002));self::assertSame(2,$this->receipts());
    }
    public static function windows():iterable{yield 'A'=>['A'];yield 'B'=>['B'];yield 'C'=>['C'];yield 'D'=>['D'];}
    #[DataProvider('windows')]
    public function testProviderToSeparateLegacyCrashWindows(string $window):void{
        $this->export(2);$c=Fixture::command();$c['expected_revision']=Fixture::source()->find('2')['revision'];Fixture::candidate($this->db,$c,9001,$window==='C'?'lose_success':($window==='D'?'lose_rejection':''));
        if($window==='D'){$p=Fixture::payload();$p['departures'][0]['reference_start_time']='25:00';$this->db->executeStatement('UPDATE qa_create_candidates SET payload_json=?',[json_encode($p)]);}
        $this->admit($c,$window==='B');
        $settled=$this->worker()->runOne();
        if(in_array($window,['C','D'],true)){self::assertFalse($settled);self::assertSame('RUNNING',$this->operation($c)->state->value);self::assertSame($window==='C'?1:0,$this->effects());self::assertSame(1,$this->receipts());
            if($window==='C')$this->db->executeStatement('UPDATE tours SET base_price_adult=56 WHERE tour_id=2');
            self::assertTrue($this->worker()->runOne());
        }else self::assertTrue($settled);
        self::assertSame($window==='D'?'REJECTED':'SUCCEEDED',$this->operation($c)->state->value);self::assertSame($window==='D'?0:1,$this->effects());self::assertSame(1,$this->receipts());self::assertFalse($this->worker()->runOne());
    }
    public static function races():iterable{yield ['worker'];yield ['bridge'];}
    #[DataProvider('races')]
    public function testTwoRealProcessesProduceOneLegacyEffect(string $mode):void{
        $this->export(2);$c=Fixture::command();$c['expected_revision']=Fixture::source()->find('2')['revision'];Fixture::candidate($this->db,$c);$this->admit($c);
        $barrier='/tmp/3a6-'.bin2hex(random_bytes(8));$processes=[];
        try{for($i=0;$i<2;++$i){$p=proc_open([PHP_BINARY,__DIR__.'/parallel.php',$barrier,$mode,json_encode($c)],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);self::assertIsResource($p);fclose($pipes[0]);$processes[]=[$p,$pipes];}touch($barrier);
            foreach($processes as [$p,$pipes]){$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);self::assertSame(0,proc_close($p),$err);self::assertNotSame('',$out);}
            $this->worker()->runOne();self::assertSame('SUCCEEDED',$this->operation($c)->state->value);self::assertSame(1,$this->effects());self::assertSame(1,$this->receipts());
        }finally{if(is_file($barrier))unlink($barrier);}
    }
    public function testBridgeRejectsBadAuthAndFreePayloads():void{
        $c=Fixture::command();self::assertSame(401,BridgeClient::http('http://api-3a6-bridge:8080/qa/execute','POST',$c,str_repeat('x',40))[0]);$c['sql']='DELETE FROM tours';self::assertSame(400,BridgeClient::http('http://api-3a6-bridge:8080/qa/execute','POST',$c,getenv('QA_BRIDGE_TOKEN'))[0]);self::assertSame(0,$this->receipts());self::assertSame(0,$this->effects());
    }
}
