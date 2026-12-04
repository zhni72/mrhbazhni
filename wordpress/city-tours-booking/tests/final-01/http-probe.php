<?php
if (getenv('FINAL01_QA') !== '1') exit(90);
$request=json_decode(base64_decode($argv[1]),true,512,JSON_THROW_ON_ERROR);
if (!str_starts_with($request['path'],'/')) exit(90);
$headers=$request['headers'];
$headers[]='Host: '.parse_url(getenv('FINAL01_URL'),PHP_URL_HOST).':'.parse_url(getenv('FINAL01_URL'),PHP_URL_PORT);
$cookies=[];
$curl=curl_init('http://127.0.0.1:8080'.$request['path']);
curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>$headers,CURLOPT_TIMEOUT=>30,
    CURLOPT_HEADERFUNCTION=>static function($curl,$line) use (&$cookies) {
        if (stripos($line,'Set-Cookie:')===0) $cookies[]=trim(substr($line,11));
        return strlen($line);
    }]);
if (isset($request['body'])) curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$request['body']]);
$body=curl_exec($curl);
if ($body===false) throw new RuntimeException('Local HTTP transport failed: '.curl_error($curl));
echo json_encode(['status'=>curl_getinfo($curl,CURLINFO_RESPONSE_CODE),'text'=>$body,'cookies'=>$cookies],JSON_THROW_ON_ERROR);
