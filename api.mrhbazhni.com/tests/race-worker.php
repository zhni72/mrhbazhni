<?php

require __DIR__.'/bootstrap.php';

use Mrhbazhni\ToursApi\Kernel;
use Mrhbazhni\ToursApi\Tests\Fixture;
use Symfony\Component\HttpFoundation\Request;

Fixture::configure();
$kernel = new Kernel('test', false); $kernel->boot();
[$script, $barrier, $child, $revision] = $argv;
file_put_contents($barrier.'/'.$child.'.ready', 'ready');
$deadline = microtime(true) + 20;
while (!is_file($barrier.'/go')) {
    if (microtime(true) > $deadline) exit(2);
    usleep(1000);
}
$request = Request::create('/v1/provisioning-operations/'.Fixture::ID, 'PUT', [], [], [],
    ['HTTPS' => 'on', 'HTTP_HOST' => 'api.local.invalid', 'HTTP_AUTHORIZATION' => 'Bearer '.Fixture::TOKEN, 'CONTENT_TYPE' => 'application/json'],
    json_encode(['tour_id' => '9', 'expected_revision' => $revision], JSON_THROW_ON_ERROR));
$response = $kernel->handle($request);
echo json_encode(['status' => $response->getStatusCode(), 'body' => json_decode($response->getContent(), true)], JSON_THROW_ON_ERROR);
$kernel->terminate($request, $response); $kernel->shutdown();
