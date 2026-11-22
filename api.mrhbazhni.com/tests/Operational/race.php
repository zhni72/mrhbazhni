<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/vendor/autoload.php';
use Mrhbazhni\ToursApi\Application\RecoverableExecutionWorker;
use Mrhbazhni\ToursApi\Infrastructure\OperationQueue;
use Mrhbazhni\ToursApi\Domain\Command;
use Mrhbazhni\ToursApi\Tests\Operational\{LocalFixture,ReadySource,SyntheticDurableEngine};
while (!is_file($argv[1])) usleep(1000);
$db=LocalFixture::connection();
if (($argv[2]??'') === 'engine') {
    $result=(new SyntheticDurableEngine($db))->execute(new Command($argv[3],$argv[4],$argv[5]),$argv[6]);
    echo $result->state;
} else {
    $worker=new RecoverableExecutionWorker(new OperationQueue($db),LocalFixture::operations($db),new ReadySource(LocalFixture::source()),new SyntheticDurableEngine(LocalFixture::connection()));
    $worker->runOne(); echo 'DONE';
}
