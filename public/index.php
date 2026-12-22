<?php
declare(strict_types=1);

use Ismers\Gateway\Gateway;

require dirname(__DIR__) . '/vendor/autoload.php';

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');

$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

try {
    (new Gateway())->handle($method, rtrim($path, '/') ?: '/');
} catch (Throwable $exception) {
    error_log('Gateway bootstrap failed: ' . $exception::class . ' - ' . $exception->getMessage() . ' in ' . $exception->getFile() . ':' . $exception->getLine());
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['error' => ['code' => 'service_unavailable', 'message' => 'The gateway is temporarily unavailable.']]);
}
