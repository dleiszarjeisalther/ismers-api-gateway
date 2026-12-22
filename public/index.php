<?php
declare(strict_types=1);

use Ismers\Gateway\Gateway;

require dirname(__DIR__) . '/vendor/autoload.php';

// Outside Docker (e.g. Herd), compose.yaml cannot inject the environment.
// Load .env as a fallback; real environment variables always win.
if (getenv('DB_NAME') === false || getenv('DB_USER') === false) {
    $envFile = dirname(__DIR__) . '/.env';
    if (is_readable($envFile)) {
        foreach (parse_ini_file($envFile, false, INI_SCANNER_RAW) ?: [] as $key => $value) {
            if (getenv($key) === false && is_string($value)) {
                putenv($key . '=' . $value);
            }
        }
    }
}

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
