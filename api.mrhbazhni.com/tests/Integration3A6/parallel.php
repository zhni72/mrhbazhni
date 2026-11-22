<?php
require dirname(__DIR__,2).'/vendor/autoload.php';
use Mrhbazhni\ToursApi\Tests\Integration3A6\{Fixture,BridgeClient};
use Mrhbazhni\ToursApi\Tests\Operational\ReadySource;
use Mrhbazhni\ToursApi\Application\RecoverableExecutionWorker;
use Mrhbazhni\ToursApi\Infrastructure\OperationQueue;
while(!is_file($argv[1]))usleep(1000);
if($argv[2]==='worker'){$db=Fixture::db();$w=new RecoverableExecutionWorker(new OperationQueue($db),\Mrhbazhni\ToursApi\Tests\Operational\LocalFixture::operations($db),new ReadySource(Fixture::source()),new BridgeClient());$w->runOne();echo 'DONE';}
else {$c=json_decode($argv[3],true,flags:JSON_THROW_ON_ERROR);$r=BridgeClient::http('http://api-3a6-bridge:8080/qa/execute','POST',$c,getenv('QA_BRIDGE_TOKEN'));echo json_encode($r[1]);if($r[0]!==200)exit(1);}
