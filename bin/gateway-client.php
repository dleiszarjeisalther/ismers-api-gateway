<?php
declare(strict_types=1);

use Ismers\Gateway\ClientRegistry;
use Ismers\Gateway\Database;
use Ismers\Gateway\RouteRegistry;

require dirname(__DIR__) . '/vendor/autoload.php';

function usage(): never
{
    fwrite(STDERR, "Usage:\n  php bin/gateway-client.php create <client-id> <audience[,audience]> <scope[,scope]>\n  php bin/gateway-client.php rotate <client-id>\n  php bin/gateway-client.php revoke <client-id>\n");
    exit(2);
}

$command = $argv[1] ?? '';
$clientId = $argv[2] ?? '';
if (!in_array($command, ['create', 'rotate', 'revoke'], true) || $clientId === '') usage();

if ($command === 'create') {
    if (!isset($argv[3], $argv[4]) || preg_match('/^[A-Za-z0-9._-]{3,100}$/', $clientId) !== 1) usage();
    $audiences = array_values(array_filter(array_map('trim', explode(',', $argv[3]))));
    $scopes = array_values(array_filter(array_map('trim', explode(',', $argv[4]))));
    if ($audiences === [] || $scopes === []) usage();
    $routes = new RouteRegistry();
    $audiencesWithScopes = [];
    foreach ($scopes as $scope) {
        $audience = explode(':', $scope, 2)[0];
        if (!in_array($audience, $audiences, true) || !$routes->allowsScope($audience, $scope)) {
            fwrite(STDERR, "Scope must belong to an enabled route and a requested audience. Check GET /discovery.\n");
            exit(2);
        }
        $audiencesWithScopes[] = $audience;
    }
    if (array_diff($audiences, $audiencesWithScopes) !== []) {
        fwrite(STDERR, "Provide at least one active scope per requested audience.\n");
        exit(2);
    }
    $registry = new ClientRegistry(Database::connect());
    $secret = rtrim(strtr(base64_encode(random_bytes(36)), '+/', '-_'), '=');
    $registry->create($clientId, $secret, $audiences, $scopes);
    fwrite(STDOUT, "client_id={$clientId}\nclient_secret={$secret}\nStore the secret now; it cannot be shown again.\n");
    exit(0);
}

$registry = new ClientRegistry(Database::connect());
if ($command === 'rotate') {
    $secret = rtrim(strtr(base64_encode(random_bytes(36)), '+/', '-_'), '=');
    if (!$registry->rotate($clientId, $secret)) {
        fwrite(STDERR, "Client not found.\n");
        exit(1);
    }
    fwrite(STDOUT, "client_id={$clientId}\nclient_secret={$secret}\nStore the new secret now; it cannot be shown again.\n");
    exit(0);
}

if (!$registry->revoke($clientId)) {
    fwrite(STDERR, "Active client not found.\n");
    exit(1);
}
fwrite(STDOUT, "Client revoked. Existing signed access tokens remain valid until expiry (at most 15 minutes).\n");
