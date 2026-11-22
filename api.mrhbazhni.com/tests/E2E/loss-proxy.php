<?php

if (getenv('APP_ENV') !== 'test' || getenv('API_E2E_LOCAL_HTTP') !== '1') {
    http_response_code(404); exit;
}
$method = $_SERVER['REQUEST_METHOD'] ?? '';
$path = $_SERVER['REQUEST_URI'] ?? '';
$authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!in_array($method, ['GET', 'PUT'], true) || !str_starts_with($path, '/v1/')
    || preg_match('/[\r\n]/', $authorization)) { http_response_code(400); exit; }
$context = stream_context_create(['http' => [
    'method' => $method,
    'header' => "Authorization: ".$authorization."\r\nAccept: application/json\r\nContent-Type: application/json\r\n",
    'content' => file_get_contents('php://input'),
    'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 5,
]]);
$body = @file_get_contents('http://api-3a4-provider:8080'.$path, false, $context);
$status = 503;
foreach (http_get_last_response_headers() ?? [] as $header) if (preg_match('/^HTTP\/\S+ ([0-9]{3})/', $header, $matches)) $status = (int) $matches[1];
file_put_contents('/qa/requests.ndjson', json_encode(['server' => 'loss-proxy', 'method' => $method, 'path' => parse_url($path, PHP_URL_PATH), 'status' => $status])."\n", FILE_APPEND | LOCK_EX);
header('Content-Type: application/json'); header('Connection: close');
if ($body === false) { http_response_code(503); echo '{"error":{"code":"BACKEND_UNAVAILABLE"}}'; exit; }
http_response_code($status);
if ($method === 'PUT') {
    // The provider response was fully received after its durable COMMIT.
    // Drop the remaining bytes deliberately: the OPS client cannot use the response.
    header('Content-Length: '.(strlen($body) + 128));
    echo substr($body, 0, 1); flush(); exit;
}
echo $body;
