<?php
// Only mounted into the separate local PHP/mysqli harness. Never a public endpoint.
require __DIR__.'/wp-stubs.php';
if(getenv('QA_3A6_HARNESS')!=='1'){http_response_code(503);exit;}
$token=substr($_SERVER['HTTP_AUTHORIZATION']??'',7);
if(!str_starts_with($_SERVER['HTTP_AUTHORIZATION']??'','Bearer ') || !hash_equals((string)getenv('QA_BRIDGE_TOKEN_SHA256'),hash('sha256',$token))){http_response_code(401);exit;}
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
header('Content-Type: application/json');header('Cache-Control: no-store');
try {
 foreach(['class-organized-trip-provisioning-preflight-validator.php','class-organized-trip-provisioning-writer.php','class-organized-trip-provisioning-executor.php'] as $f)require_once '/legacy/includes/'.$f;
 foreach(['class-organized-provisioning-receipt-repository.php','class-organized-provisioning-receipt-context.php','class-organized-provisioning-bridge.php','class-wordpress-operational-facts-reader.php','class-wp-tour-facts-exporter.php'] as $f)require_once '/legacy/includes/integration/'.$f;
 $db=qa_connection();
 if($_SERVER['REQUEST_METHOD']!=='POST')throw new InvalidArgumentException();
 $body=file_get_contents('php://input');if(strlen($body)>8192)throw new InvalidArgumentException();$c=json_decode($body,true,16,JSON_THROW_ON_ERROR);
 if($path==='/qa/export') {
  if(!is_array($c)||array_keys($c)!==['tour_id']||!is_int($c['tour_id']))throw new InvalidArgumentException();
  $publisher=function(array $payload):bool {
   $ctx=stream_context_create(['http'=>['method'=>'PUT','timeout'=>15,'ignore_errors'=>true,'follow_location'=>0,'header'=>'Content-Type: application/json'."\r\n".'Authorization: Bearer '.getenv('QA_WP_TOKEN'),'content'=>json_encode($payload,JSON_THROW_ON_ERROR)]]);
   $body=file_get_contents('http://api-3a6-provider:8080/internal/v1/wp-tour-facts/'.$payload['tour_id'],false,$ctx);
   $ack=json_decode($body?:'',true);global $wpdb;if($wpdb->get_var("SELECT option_value FROM qa_wp_options WHERE option_name='qa_drop_export_ack'")==='1')return false;
   return ($ack['accepted']??false)===true && ($ack['source_revision']??'')===$payload['source_revision'] && ($ack['source_sequence']??null)===$payload['source_sequence'];
  };
  $result=(new CityToursWpTourFactsExporter($db,[new CityToursWordPressOperationalFactsReader(),'capture'],$publisher))->export($c['tour_id']);
 } else {
  if(!is_array($c))throw new InvalidArgumentException();$c=CityToursOrganizedProvisioningReceiptRepository::command($c);
  $fault=$db->execute_query('SELECT fault FROM qa_create_candidates WHERE operation_id=?',[$c['operation_id']])->fetch_row()[0]??'';
  if($fault==='commit_ack_lost'){$db=new QaCommitAckLostConnection(getenv('QA_DB_HOST'),getenv('MARIADB_USER'),getenv('MARIADB_PASSWORD'),getenv('QA_DB_NAME'));$db->operation=$c['operation_id'];}
  $load=function(array $cmd)use($db){$s=$db->prepare('SELECT * FROM qa_create_candidates WHERE operation_id=?');$s->bind_param('s',$cmd['operation_id']);$s->execute();return $s->get_result()->fetch_assoc()?:[];};
  $executor=new CityToursOrganizedTripProvisioningExecutor($db,new CityToursOrganizedTripProvisioningPreflightValidator($db),new CityToursOrganizedTripProvisioningWriter($db));$revision_reads=0;
  $bridge=new CityToursOrganizedProvisioningBridge(new CityToursOrganizedProvisioningReceiptRepository($db),$executor,
   function($cmd)use($load){return json_decode($load($cmd)['payload_json']??'null',true);},
   function($cmd)use($load,&$revision_reads){++$revision_reads;$observer=qa_connection();try{if($revision_reads===2 && ($load($cmd)['fault']??'')==='revision_race')$observer->execute_query("UPDATE qa_create_candidates SET current_revision='qa_changed_before_writer' WHERE operation_id=?",[$cmd['operation_id']]);return $observer->execute_query('SELECT current_revision FROM qa_create_candidates WHERE operation_id=?',[$cmd['operation_id']])->fetch_row()[0]??null;}finally{$observer->close();}},
   function($result)use($db){$id=(int)$result['tour_id'];$row=$db->execute_query('SELECT tour_id,wc_product_id,duration_minutes,base_price_adult,base_price_child FROM tours WHERE tour_id=?',[$id])->fetch_assoc();return 'qa_result_'.hash('sha256',json_encode($row,JSON_THROW_ON_ERROR));},$path!=='/qa/disabled');
  if($path==='/qa/execute' || $path==='/qa/disabled')$result=$bridge->execute($c);elseif($path==='/qa/lookup')$result=$bridge->lookup($c);
  elseif($path==='/qa/claim'){$repository=new CityToursOrganizedProvisioningReceiptRepository($db);if(!$repository->lock($c))throw new RuntimeException();try{$repository->claim($c);$result=$bridge->lookup($c);}finally{$repository->unlock($c);}}
  else throw new InvalidArgumentException();
  $fault=$load($c)['fault']??'';
  if($path==='/qa/execute' && (($fault==='lose_success' && ($result['state']??'')==='SUCCEEDED') || ($fault==='lose_rejection' && ($result['state']??'')==='REJECTED')))exit;
 }
 echo json_encode($result,JSON_THROW_ON_ERROR);
}catch(InvalidArgumentException $e){http_response_code(400);echo '{"error":"invalid_command"}';}
catch(Throwable $e){http_response_code(503);echo '{"error":"bridge_unavailable"}';}
