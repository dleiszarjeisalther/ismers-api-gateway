<?php
declare(strict_types=1);

// Runs only inside the network-isolated build, against the final Apache site.
if (PHP_SAPI !== 'cli') {
    exit(1);
}

require '/var/www/html/vendor/autoload.php';
if (!class_exists(\Firebase\JWT\JWT::class) || !extension_loaded('pdo_mysql')) {
    throw new RuntimeException('The production JWT or MySQL dependency is missing.');
}

function probe(string $path, int $expected, ?string $form = null): array
{
    $request = curl_init('http://127.0.0.1' . $path);
    curl_setopt_array($request, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_PROXY => '',
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT_MS => 500,
        CURLOPT_TIMEOUT_MS => 2000,
    ]);
    if ($form !== null) {
        curl_setopt($request, CURLOPT_POSTFIELDS, $form);
    }

    // Only the first read may race Apache startup. Never replay a POST.
    $deadline = microtime(true) + 5;
    do {
        $body = curl_exec($request);
        if ($body !== false || $path !== '/health' || curl_errno($request) !== CURLE_COULDNT_CONNECT) {
            break;
        }
        usleep(50000);
    } while (microtime(true) < $deadline);

    $actual = curl_getinfo($request, CURLINFO_RESPONSE_CODE);
    if ($body === false || $actual !== $expected) {
        throw new RuntimeException("$path expected HTTP $expected, received $actual.");
    }
    return json_decode($body, true, 64, JSON_THROW_ON_ERROR);
}

$health = probe('/health', 200);
if (($health['status'] ?? null) !== 'ok' || ($health['service'] ?? null) !== 'ismers-api-gateway') {
    throw new RuntimeException('Unexpected gateway health response.');
}
$discovery = probe('/discovery', 200);
if (($discovery['token_endpoint'] ?? null) !== '/oauth/token' || empty($discovery['contracts'])) {
    throw new RuntimeException('Gateway route discovery failed.');
}

// This grant type is rejected before any client lookup or signing operation.
probe('/oauth/token', 400, 'grant_type=unsupported');
probe('/composer.json', 404);
echo "Gateway HTTP checks passed.\n";
