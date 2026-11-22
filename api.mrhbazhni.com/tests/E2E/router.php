<?php

// Explicit local-only front controller; never deployed in public/.
if (getenv('APP_ENV') !== 'test' || getenv('API_E2E_LOCAL_HTTP') !== '1') {
    http_response_code(404); exit;
}
require dirname(__DIR__, 2).'/vendor/autoload.php';
(new Symfony\Component\Dotenv\Dotenv())->bootEnv(dirname(__DIR__, 2).'/.env');
// Simulates the trusted HTTPS front controller on an isolated HTTP-only test link.
// This does not configure TLS or trusted proxies and must never be used in production.
$_SERVER['HTTPS'] = 'on';
$request = Symfony\Component\HttpFoundation\Request::createFromGlobals();
$kernel = new Mrhbazhni\ToursApi\Kernel('test', false);
$response = $kernel->handle($request);
file_put_contents('/qa/requests.ndjson', json_encode([
    'server' => getenv('API_E2E_LABEL'), 'method' => $request->getMethod(),
    'path' => $request->getPathInfo(), 'status' => $response->getStatusCode(),
], JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
$response->send();
$kernel->terminate($request, $response);
