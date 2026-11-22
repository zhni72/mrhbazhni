<?php
declare(strict_types=1);
namespace Mrhbazhni\ToursApi\Tests\Operational;
use Doctrine\DBAL\Connection;
use Mrhbazhni\ToursApi\Application\RecoverableExecutionWorker;
use Mrhbazhni\ToursApi\Domain\{ApiProblem, Command, ErrorCode, OperationState};
use Mrhbazhni\ToursApi\Infrastructure\{DisabledProvisioningEngine, LegacyOperationalTourRepository, OperationQueue};
use Mrhbazhni\ToursApi\Kernel;
use Mrhbazhni\ToursApi\Tests\Fixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class OperationalQualificationTest extends TestCase
{
    private Connection $db;
    protected function setUp(): void
    {
        $this->db=LocalFixture::connection(); LocalFixture::schema($this->db); LocalFixture::clear($this->db); LocalFixture::seed($this->db);
        Fixture::configure(); Fixture::environment('API_LOCAL_OPERATIONAL_SOURCE','legacy_readonly');
    }
    protected function tearDown(): void
    {
        LocalFixture::clear($this->db); $this->db->close();
    }
    private function command(string $tour='2',int $sequence=1): Command
    {
        return new Command(sprintf('123e4567-e89b-42d3-a456-%012d',$sequence),$tour,LocalFixture::source()->find($tour)['revision']);
    }
    private function worker(string $mode='success',bool $ready=true): RecoverableExecutionWorker
    {
        return new RecoverableExecutionWorker(new OperationQueue($this->db),LocalFixture::operations($this->db),$ready?new ReadySource(LocalFixture::source()):LocalFixture::source(),new SyntheticDurableEngine(LocalFixture::connection(),$mode));
    }
    private function admit(Command $c,bool $running=false): void
    {
        $repo=LocalFixture::operations($this->db); $repo->admit('ops-qa',$c);
        if ($running) $repo->transition($c->operationId,'ops-qa',OperationState::PENDING,OperationState::RUNNING);
    }
    private function state(Command $c): string { return LocalFixture::operations($this->db)->findOwned($c->operationId,'ops-qa')->state->value; }
    private function effects(): int { return (int)$this->db->fetchOne('SELECT COUNT(*) FROM qa_engine_effects'); }

    public function testSourceIsRealReadOnlyTypedAndWireCompatible(): void
    {
        $source=LocalFixture::source(); $classic=$source->find('1'); $organized=$source->find('2');
        self::assertSame('CLASSIC',$classic['type']); self::assertSame('ORGANIZED',$organized['type']);
        self::assertSame('101',$classic['product_id']); self::assertSame('102',$organized['product_id']);
        self::assertSame('55.00',$organized['adult_price']); self::assertSame('EUR',$organized['currency']);
        self::assertSame('BACKEND_UNAVAILABLE',$organized['provisioning_state']);
        self::assertCount(1,$classic['slots']); self::assertCount(1,$organized['departures']); self::assertCount(1,$organized['pickups']);
        self::assertSame($organized,$source->find('2')); self::assertNull($source->find('999'));
        $page=$source->page(null,1); self::assertSame('1',$page['items'][0]['id']); self::assertSame('after_1',$page['next_cursor']);
        $last=$source->page($page['next_cursor'],1); self::assertSame('2',$last['items'][0]['id']); self::assertNull($last['next_cursor']);
        $loader=new \Composer\Autoload\ClassLoader(); $loader->addPsr4('App\\Tours\\','/ops/src/Tours'); $loader->register();
        try { $mapper=new \App\Tours\Api\TourResponseMapper(); self::assertSame('ORGANIZED',$mapper->tour($organized)->data->type->value); $mapper->page($source->page(null,100)); }
        finally {$loader->unregister();}
        $reader=LocalFixture::connection(true);
        try { $reader->executeStatement("UPDATE tours SET name='forbidden' WHERE tour_id=1"); self::fail('Reader was able to write.'); }
        catch (\Doctrine\DBAL\Exception) { self::assertSame('Synthetic operational 1',$source->find('1')['operational_label']); }
    }
    public static function mutations(): iterable
    {
        foreach ([
            "UPDATE tours SET base_price_adult=56 WHERE tour_id=2",
            "UPDATE tours SET max_capacity=13 WHERE tour_id=2",
            "UPDATE tours SET min_capacity=2 WHERE tour_id=2",
            "UPDATE tours SET duration_minutes=180 WHERE tour_id=2",
            "UPDATE tours SET status='inactive' WHERE tour_id=2",
            "UPDATE tours SET wc_product_id=103 WHERE tour_id=2",
            "UPDATE legacy_product_operational_facts SET product_type='tour',experience_type='' WHERE wc_product_id=102",
            "UPDATE legacy_product_operational_facts SET currency='USD' WHERE wc_product_id=102",
            "UPDATE legacy_product_operational_facts SET timezone='UTC' WHERE wc_product_id=102",
            "UPDATE legacy_product_operational_facts SET purchasable=0 WHERE wc_product_id=102",
            "UPDATE tour_departures SET booking_cutoff_datetime='2027-01-14 17:00:00' WHERE tour_id=2",
            "UPDATE tour_departures SET capacity_total=31 WHERE tour_id=2",
            "UPDATE tour_pickup_points SET note='Operational meeting note' WHERE tour_id=2",
            "UPDATE tour_pickup_points SET address='Meeting address' WHERE tour_id=2",
            "UPDATE tour_seasonal_pricing SET adult_price=48 WHERE tour_id=2",
            "UPDATE pricing_rules SET adjustment_value=11 WHERE tour_id=2",
            "INSERT INTO time_slots(tour_id,start_time,end_time,week_days,status) VALUES(2,'09:00','10:00','[1]','active')",
        ] as $sql) yield [$sql];
    }
    #[DataProvider('mutations')]
    public function testOperationalChangesAdvanceRevision(string $sql): void
    {
        $before=LocalFixture::source()->find('2')['revision'];
        if (str_contains($sql,'wc_product_id=103')) $this->db->executeStatement('INSERT INTO legacy_product_operational_facts SELECT 103,product_type,experience_type,currency,timezone,published,purchasable,in_stock,catalog_price,provenance,observed_at FROM legacy_product_operational_facts WHERE wc_product_id=102');
        $this->db->executeStatement($sql);
        self::assertNotSame($before,LocalFixture::source()->find('2')['revision']);
    }
    public function testEditorialAndObservationClocksAreExcludedAndMultiplicityIsPreserved(): void
    {
        $before=LocalFixture::source()->find('2');
        $this->db->executeStatement("UPDATE tours SET editorial_test_only='PRIVATE SEO AND MEDIA',updated_at=NOW() WHERE tour_id=2");
        $this->db->executeStatement('UPDATE legacy_product_operational_facts SET observed_at=NOW()');
        self::assertSame($before,LocalFixture::source()->find('2'));
        self::assertStringNotContainsString('PRIVATE SEO',json_encode($before));
        $this->db->executeStatement('INSERT INTO tour_seasonal_pricing(tour_id,season_name,season_type,start_date,end_date,adult_price,child_price,multiplier,status) SELECT tour_id,season_name,season_type,start_date,end_date,adult_price,child_price,multiplier,status FROM tour_seasonal_pricing');
        self::assertNotSame($before['revision'],LocalFixture::source()->find('2')['revision']);
    }
    public static function invalidSources(): iterable
    {
        yield ["UPDATE legacy_product_operational_facts SET product_type='simple',experience_type='' WHERE wc_product_id=102"];
        yield ["UPDATE legacy_product_operational_facts SET product_type='tour',experience_type='organized_trip' WHERE wc_product_id=102"];
        yield ["DELETE FROM legacy_product_operational_facts WHERE wc_product_id=102"];
        yield ["UPDATE legacy_product_operational_facts SET provenance='unverified' WHERE wc_product_id=102"];
        yield ["UPDATE tours SET duration_minutes=0 WHERE tour_id=2"];
        yield ["UPDATE tours SET name='' WHERE tour_id=2"];
        yield ["UPDATE tour_departures SET reference_start_time='25:00:00' WHERE tour_id=2"];
        yield ["UPDATE legacy_product_operational_facts SET timezone='not/a/timezone' WHERE wc_product_id=102"];
        yield ["UPDATE legacy_product_operational_facts SET timezone='+02:00' WHERE wc_product_id=102"];
        yield ["INSERT INTO tours(wc_product_id,status) VALUES(102,'inactive')"];
    }
    #[DataProvider('invalidSources')]
    public function testUnknownMalformedAndAmbiguousSourceFailsClosed(string $sql): void
    {
        $this->db->executeStatement($sql);
        try {LocalFixture::source()->find('2');self::fail('Invalid source accepted');}
        catch(ApiProblem $e) {self::assertSame(ErrorCode::BACKEND_UNAVAILABLE,$e->reason);}
    }
    public function testCatalogControllerUsesDatabaseAndRetains404And503Profiles(): void
    {
        $kernel=new Kernel('test',false);
        try {
            foreach ([['/v1/tours?limit=1',200],['/v1/tours/2',200],['/v1/tours/999',404]] as [$path,$status]) {
                $request=Request::create($path,'GET',server:['HTTPS'=>'on','HTTP_HOST'=>'api.local.invalid','HTTP_AUTHORIZATION'=>'Bearer '.Fixture::TOKEN]);
                $response=$kernel->handle($request); $kernel->terminate($request,$response); self::assertSame($status,$response->getStatusCode());
                if ($path==='/v1/tours/2') self::assertSame('102',json_decode($response->getContent(),true)['product_id']);
            }
            $this->db->executeStatement("UPDATE legacy_product_operational_facts SET experience_type='' WHERE wc_product_id=102");
            $request=Request::create('/v1/tours/2','GET',server:['HTTPS'=>'on','HTTP_AUTHORIZATION'=>'Bearer '.Fixture::TOKEN]);
            $response=$kernel->handle($request); self::assertSame(503,$response->getStatusCode());
            self::assertSame(['error'=>['code'=>'BACKEND_UNAVAILABLE']],json_decode($response->getContent(),true));
            $this->db->executeStatement('RENAME TABLE tours TO qa_missing_tours');
            try { $response=$kernel->handle(Request::create('/v1/tours','GET',server:['HTTPS'=>'on','HTTP_AUTHORIZATION'=>'Bearer '.Fixture::TOKEN])); self::assertSame(503,$response->getStatusCode()); }
            finally {$this->db->executeStatement('RENAME TABLE qa_missing_tours TO tours');}
        } finally {$kernel->shutdown();}
    }
    public function testIdempotenceDifferentIdsAndBothBranches(): void
    {
        foreach (['1','2'] as $index=>$tour) {
            $c=$this->command($tour,$index+1); $this->admit($c); self::assertTrue($this->worker()->runOne());
            self::assertSame('SUCCEEDED',$this->state($c));
            $engine=new SyntheticDurableEngine(LocalFixture::connection()); $result=$engine->execute($c,$tour==='1'?'CLASSIC':'ORGANIZED');
            self::assertSame('SUCCEEDED',$result->state);
            self::assertSame('UNAVAILABLE',$engine->execute($c,$tour==='1'?'ORGANIZED':'CLASSIC')->state);
            self::assertSame(LocalFixture::source()->find($tour)['revision'],$result->revision);
            self::assertFalse($this->worker()->runOne());
        }
        self::assertSame(2,$this->effects());
        self::assertSame(['CLASSIC','ORGANIZED'],$this->db->fetchFirstColumn('SELECT branch FROM qa_engine_effects ORDER BY branch'));
        $c=$this->command('2',3);$this->admit($c); self::assertTrue($this->worker()->runOne()); self::assertSame(3,$this->effects());
    }
    public function testStaleRevisionRejectedBeforeEngineAndEngineRechecksUnderFence(): void
    {
        $c=$this->command();$this->admit($c);$this->db->executeStatement('UPDATE tours SET max_capacity=13 WHERE tour_id=2');
        self::assertTrue($this->worker()->runOne());self::assertSame('REJECTED',$this->state($c));
        self::assertSame('REVISION_CONFLICT',LocalFixture::operations($this->db)->findOwned($c->operationId,'ops-qa')->resultCode);
        self::assertSame(409,ErrorCode::REVISION_CONFLICT->status()); self::assertSame(0,$this->effects());
        self::assertSame(0,(int)$this->db->fetchOne('SELECT COUNT(*) FROM qa_engine_receipts'));
        $outcome=(new SyntheticDurableEngine(LocalFixture::connection()))->execute($c,'ORGANIZED');
        self::assertSame('REJECTED',$outcome->state); self::assertSame(ErrorCode::REVISION_CONFLICT,$outcome->code); self::assertSame(0,$this->effects());
    }
    public function testDisabledEngineAndUnavailableReadinessCannotSucceed(): void
    {
        $c=$this->command();$this->admit($c);
        $w=new RecoverableExecutionWorker(new OperationQueue($this->db),LocalFixture::operations($this->db),new ReadySource(LocalFixture::source()),new DisabledProvisioningEngine());
        self::assertFalse($w->runOne());self::assertSame('RUNNING',$this->state($c));self::assertSame(0,$this->effects());
        // Reconcile the first intent with a known test engine before testing readiness.
        self::assertTrue($this->worker()->runOne());
        $d=$this->command('2',2);$this->admit($d);self::assertTrue($this->worker(ready:false)->runOne());self::assertSame('REJECTED',$this->state($d));
        self::assertSame('PROVISIONING_NOT_READY',LocalFixture::operations($this->db)->findOwned($d->operationId,'ops-qa')->resultCode);
        self::assertSame(1,$this->effects());
    }
    public function testProvenEngineRollbackBecomesControlledFailure(): void
    {
        $c=$this->command();$before=LocalFixture::source()->find('2');$this->admit($c);
        self::assertTrue($this->worker('exception')->runOne());self::assertSame('FAILED',$this->state($c));self::assertSame(0,$this->effects());self::assertSame($before,LocalFixture::source()->find('2'));
    }
    public function testUnknownEngineExceptionNeverBecomesProvenFailure(): void
    {
        $c=$this->command();$this->admit($c);
        $engine=$this->createMock(\Mrhbazhni\ToursApi\Domain\ProvisioningEngine::class);
        $engine->expects(self::once())->method('lookup')->willReturn(\Mrhbazhni\ToursApi\Domain\ExecutionOutcome::notExecuted());
        $engine->expects(self::once())->method('execute')->willThrowException(new \RuntimeException('Unknown remote outcome'));
        $w=new RecoverableExecutionWorker(new OperationQueue($this->db),LocalFixture::operations($this->db),new ReadySource(LocalFixture::source()),$engine);
        self::assertFalse($w->runOne());self::assertSame('RUNNING',$this->state($c));self::assertSame(0,$this->effects());
    }
    public static function crashWindows(): iterable { yield 'A'=>[false,'success',true,'SUCCEEDED'];yield 'B'=>[true,'success',true,'SUCCEEDED'];yield 'C'=>[false,'lost_success',false,'SUCCEEDED'];yield 'D'=>[false,'lost_rejection',false,'REJECTED']; }
    #[DataProvider('crashWindows')]
    public function testCrashWindowsRecoverThroughFreshWorker(bool $running,string $mode,bool $firstSettles,string $terminal): void
    {
        $c=$this->command();$this->admit($c,$running);
        self::assertSame($firstSettles,$this->worker($mode)->runOne());
        if (!$firstSettles) {self::assertSame('RUNNING',$this->state($c));self::assertTrue($this->worker()->runOne());}
        self::assertSame($terminal,$this->state($c)); self::assertSame($terminal==='SUCCEEDED'?1:0,$this->effects());
        self::assertFalse($this->worker()->runOne());
        self::assertSame($c->fingerprint(),$this->db->fetchOne('SELECT fingerprint FROM qa_engine_receipts WHERE operation_id=?',[$c->operationId]));
    }
    public function testEngineAdmissionCrashResumesSameReceiptAndConflictingReuseIsRefused(): void
    {
        $c=$this->command();$this->admit($c,true);
        $engine=new SyntheticDurableEngine(LocalFixture::connection(),'after_admission');self::assertSame('UNAVAILABLE',$engine->execute($c,'ORGANIZED')->state);
        self::assertSame(0,$this->effects());self::assertTrue($this->worker()->runOne());self::assertSame(1,$this->effects());
        $conflict=new Command($c->operationId,'1',$c->expectedRevision);
        self::assertSame('UNAVAILABLE',(new SyntheticDurableEngine(LocalFixture::connection()))->execute($conflict,'CLASSIC')->state);
        self::assertSame(1,$this->effects());
    }
    public static function raceModes(): iterable {yield ['worker'];yield ['engine'];}
    #[DataProvider('raceModes')]
    public function testTwoRealProcessesProduceOnlyOneEffect(string $mode): void
    {
        $c=$this->command();$this->admit($c);
        $barrier='/tmp/qa-3a5-'.bin2hex(random_bytes(8));$processes=[];
        try {
            for($i=0;$i<2;++$i) {
                $cmd=[PHP_BINARY,__DIR__.'/race.php',$barrier,$mode,$c->operationId,$c->tourId,$c->expectedRevision,'ORGANIZED'];
                $p=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
                self::assertIsResource($p);fclose($pipes[0]);$processes[]=[$p,$pipes];
            }
            touch($barrier);
            foreach($processes as [$p,$pipes]) { $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);self::assertSame(0,proc_close($p),$err);self::assertNotSame('',$out); }
            self::assertSame(1,$this->effects()); self::assertSame(1,(int)$this->db->fetchOne('SELECT COUNT(*) FROM qa_engine_receipts'));
            $this->worker()->runOne();self::assertSame('SUCCEEDED',$this->state($c));
        } finally {if(is_file($barrier))unlink($barrier);}
    }
}
