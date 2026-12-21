<?php
declare(strict_types=1);

use Ismers\Gateway\Database;
use Ismers\Gateway\Gateway;

require dirname(__DIR__) . '/vendor/autoload.php';

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');

$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($method === 'GET' && rtrim($path, '/') === '/health') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['status' => 'ok', 'service' => 'ismers-api-gateway']);
    exit;
}

try {
    (new Gateway(Database::connect()))->handle($method, rtrim($path, '/') ?: '/');
} catch (Throwable $exception) {
    error_log('Gateway bootstrap failed: ' . $exception->getMessage());
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['error' => ['code' => 'service_unavailable', 'message' => 'The gateway is temporarily unavailable.']]);
}
