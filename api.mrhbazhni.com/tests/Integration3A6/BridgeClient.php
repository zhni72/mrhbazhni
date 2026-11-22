<?php
declare(strict_types=1);
namespace Mrhbazhni\ToursApi\Tests\Integration3A6;
use Mrhbazhni\ToursApi\Domain\{Command,ErrorCode,ExecutionOutcome,ProvisioningEngine};

/** Local HTTP transport for qualification ONLY; never registered as an application executor. */
final class BridgeClient implements ProvisioningEngine
{
    public function lookup(Command $c):ExecutionOutcome{return $this->outcome($this->request('/qa/lookup',$c),$c);}
    public function execute(Command $c,string $branch):ExecutionOutcome{if($branch!=='ORGANIZED')return ExecutionOutcome::disabled();return $this->outcome($this->request('/qa/execute',$c),$c);}
    private function request(string $path,Command $c):array{
        if(getenv('APP_ENV')!=='test')throw new \LogicException();
        $result=self::http('http://api-3a6-bridge:8080'.$path,'POST',['operation_id'=>$c->operationId,'tour_id'=>$c->tourId,'expected_revision'=>$c->expectedRevision],getenv('QA_BRIDGE_TOKEN'));
        if($result[0]!==200 || !is_array($result[1]))throw new \RuntimeException('Unknown bridge outcome');return $result[1];
    }
    private function outcome(array $r,Command $c):ExecutionOutcome{
        if(isset($r['operation_id']) && ($r['operation_id']!==$c->operationId || ($r['tour_id']??null)!==$c->tourId))return ExecutionOutcome::unavailable();
        return match($r['state']??''){
            'NOT_STARTED'=>ExecutionOutcome::notExecuted(),'RUNNING'=>ExecutionOutcome::running('ORGANIZED'),
            'SUCCEEDED'=>ExecutionOutcome::succeeded($r['authoritative_revision']),
            'REJECTED'=>ExecutionOutcome::rejected(($r['result_code']??'')==='revision_conflict'?ErrorCode::REVISION_CONFLICT:ErrorCode::PROVISIONING_REJECTED),
            'FAILED'=>ExecutionOutcome::failed(),default=>ExecutionOutcome::unavailable(),
        };
    }
    public static function http(string $url,string $method,?array $body=null,?string $token=null):array{
        if(!str_starts_with($url,'http://api-3a6-bridge:8080/') && !str_starts_with($url,'http://api-3a6-provider:8080/'))throw new \LogicException('Local URL guard');
        $headers="Content-Type: application/json\r\n";if($token!==null)$headers.='Authorization: Bearer '.$token."\r\n";
        $context=stream_context_create(['http'=>['method'=>$method,'header'=>$headers,'content'=>$body===null?'':json_encode($body,JSON_THROW_ON_ERROR),'ignore_errors'=>true,'follow_location'=>0,'timeout'=>25]]);
        $content=@file_get_contents($url,false,$context);$status=0;foreach(http_get_last_response_headers()??[] as $h)if(preg_match('~^HTTP/\S+ ([0-9]{3})~',$h,$m))$status=(int)$m[1];
        return [$status,json_decode($content?:'',true),$content?:''];
    }
}
