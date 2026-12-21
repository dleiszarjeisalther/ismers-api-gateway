<?php
declare(strict_types=1);

namespace Ismers\Gateway;

use PDO;
use Throwable;

final class Gateway
{
    private ClientRegistry $clients;
    private TokenService $tokens;
    private array $subsystems;

    public function __construct(private readonly PDO $db)
    {
        $this->clients = new ClientRegistry($db);
        $this->tokens = new TokenService(
            getenv('GATEWAY_ISSUER') ?: 'https://api.greatsolomonmpservices.com',
            getenv('GATEWAY_KEY_ID') ?: 'ismers-gateway-2026-01',
            getenv('GATEWAY_JWT_PRIVATE_KEY_FILE') ?: '',
            getenv('GATEWAY_JWT_PUBLIC_KEY_FILE') ?: ''
        );
        $this->subsystems = require dirname(__DIR__) . '/config/subsystems.php';
    }

    public function handle(string $method, string $path): void
    {
        try {
            $this->applyCors();
            if ($method === 'OPTIONS') {
                http_response_code(204);
                return;
            }
            if ($method === 'GET' && $path === '/health') {
                $this->json(['status' => 'ok', 'service' => 'ismers-api-gateway']);
                return;
            }
            if ($method === 'GET' && $path === '/discovery') {
                $this->json([
                    'service' => 'ISMERS API Gateway',
                    'version' => '1.0.0',
                    'public_routes' => ['/health', '/discovery', '/v1/metrics/catalog'],
                    'protected_routes' => [
                        'GET /v1/core2/integrations/bi/workforce-summary',
                        'GET /v1/core2/integrations/bi/attendance-summary',
                        'GET /v1/bias/summary', 'GET /v1/bias/kpis', 'GET /v1/bias/kpis/history',
                        'GET /v1/bias/forecasts', 'GET /v1/bias/alerts', 'GET /v1/bias/reports/statutory',
                        'POST /v1/bias/ingest', 'POST /v1/bias/ingest/batch',
                    ],
                    'subsystems' => array_map(static fn (array $item): array => ['host' => $item['host'], 'enabled' => $item['enabled']], $this->subsystems),
                ]);
                return;
            }
            if ($method === 'POST' && $path === '/oauth/token') {
                $this->issueToken();
                return;
            }
            if ($method === 'GET' && $path === '/v1/metrics/catalog') {
                $this->proxy('GET', $this->baseUrl('bias') . '/api/v1/public/metrics', null, false);
                return;
            }

            $routes = [
                'GET /v1/core2/integrations/bi/workforce-summary' => ['core2', 'core2:workforce-summary:read', '/api/v1/integration/bi/workforce-summary'],
                'GET /v1/core2/integrations/bi/attendance-summary' => ['core2', 'core2:attendance-summary:read', '/api/v1/integration/bi/attendance-summary'],
                'GET /v1/bias/summary' => ['bias', 'bias:analytics:read', '/api/v1/public/summary'],
                'GET /v1/bias/kpis' => ['bias', 'bias:analytics:read', '/api/v1/public/kpis'],
                'GET /v1/bias/kpis/history' => ['bias', 'bias:analytics:read', '/api/v1/public/kpis/history'],
                'GET /v1/bias/forecasts' => ['bias', 'bias:analytics:read', '/api/v1/public/forecasts'],
                'GET /v1/bias/alerts' => ['bias', 'bias:analytics:read', '/api/v1/public/alerts'],
                'GET /v1/bias/reports/statutory' => ['bias', 'bias:analytics:read', '/api/v1/public/reports/statutory'],
                'POST /v1/bias/ingest' => ['bias', 'bias:ingest:write', '/api/v1/public/ingest'],
                'POST /v1/bias/ingest/batch' => ['bias', 'bias:ingest:write', '/api/v1/public/ingest/batch'],
            ];
            $key = $method . ' ' . $path;
            if (!isset($routes[$key])) {
                throw new GatewayException('Route not found.', 404, 'not_found');
            }

            [$audience, $scope, $upstreamPath] = $routes[$key];
            if (empty($this->subsystems[$audience]['enabled'])) {
                throw new GatewayException('This subsystem route is staged and unavailable.', 503, 'route_staged');
            }
            $this->verifyRequest($audience, $scope);
            $baseUrl = $this->baseUrl($audience);
            $this->proxy($method, $baseUrl . $upstreamPath, $audience, true);
        } catch (GatewayException $exception) {
            $this->error($exception->status, $exception->errorCode, $exception->getMessage());
        } catch (Throwable $exception) {
            error_log('Gateway request failed: ' . $exception->getMessage());
            $this->error(500, 'server_error', 'The gateway could not complete the request.');
        }
    }

    private function issueToken(): void
    {
        $body = $_POST;
        if ($body === []) {
            $decoded = json_decode((string) file_get_contents('php://input'), true);
            $body = is_array($decoded) ? $decoded : [];
        }
        if (($body['grant_type'] ?? '') !== 'client_credentials') {
            throw new GatewayException('Only client_credentials is supported.', 400, 'unsupported_grant_type');
        }
        $clientId = trim((string) ($body['client_id'] ?? ''));
        $secret = (string) ($body['client_secret'] ?? '');
        $audience = trim((string) ($body['audience'] ?? ''));
        $requestedScopes = preg_split('/\s+/', trim((string) ($body['scope'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $client = $clientId !== '' ? $this->clients->find($clientId) : null;
        if (!$client || $client['status'] !== 'active' || !password_verify($secret, (string) $client['client_secret_hash'])) {
            throw new GatewayException('Client credentials are invalid.', 401, 'invalid_client');
        }
        if (!in_array($audience, $client['allowed_audiences'], true) || $requestedScopes === []) {
            throw new GatewayException('Requested audience or scope is not allowed.', 400, 'invalid_scope');
        }
        foreach ($requestedScopes as $scope) {
            if (!in_array($scope, $client['allowed_scopes'], true)) {
                throw new GatewayException('Requested audience or scope is not allowed.', 400, 'invalid_scope');
            }
        }

        $ttl = max(60, min(900, (int) (getenv('GATEWAY_TOKEN_TTL') ?: 600)));
        try {
            $token = $this->tokens->issue($clientId, $audience, $requestedScopes, $ttl);
        } catch (Throwable $exception) {
            throw new GatewayException('Token signing is not configured.', 503, 'signing_unavailable', $exception);
        }
        $this->json(['access_token' => $token, 'token_type' => 'Bearer', 'expires_in' => $ttl, 'scope' => implode(' ', $requestedScopes)]);
    }

    private function verifyRequest(string $audience, string $scope): void
    {
        $authorization = trim((string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
        if (preg_match('/^Bearer\s+(.+)$/i', $authorization, $match) !== 1) {
            throw new GatewayException('A bearer token is required.', 401, 'missing_token');
        }
        try {
            $this->tokens->verify(trim($match[1]), $audience, $scope);
        } catch (GatewayException $exception) {
            throw $exception;
        } catch (\RuntimeException $exception) {
            throw new GatewayException('Token verification is not configured.', 503, 'verification_unavailable', $exception);
        }
    }

    private function proxy(string $method, string $url, ?string $audience, bool $forwardAuthorization): void
    {
        if (!function_exists('curl_init')) throw new GatewayException('The gateway HTTP client is unavailable.', 503, 'upstream_unavailable');
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $protocol = CURLPROTO_HTTPS;
        if ($scheme === 'http' && strtolower((string) (getenv('APP_ENV') ?: 'production')) === 'local' && $audience === 'core2' && $host === 'core2.test') {
            $protocol = CURLPROTO_HTTP;
        } elseif ($scheme !== 'https') {
            throw new GatewayException('Only HTTPS upstreams are allowed outside the local Core2 .test route.', 503, 'invalid_upstream');
        }
        $query = [];
        foreach (['cursor', 'limit', 'start_date', 'end_date', 'kpi_id', 'kpi_code'] as $key) {
            if (isset($_GET[$key]) && is_scalar($_GET[$key])) $query[$key] = (string) $_GET[$key];
        }
        if ($query !== []) $url .= '?' . http_build_query($query);

        $headers = ['Accept: application/json'];
        if ($forwardAuthorization) $headers[] = 'Authorization: ' . (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
        $handle = curl_init($url);
        if ($handle === false) throw new GatewayException('The upstream request could not start.', 502, 'upstream_unavailable');
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => $protocol,
            CURLOPT_REDIR_PROTOCOLS => $protocol,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => $headers,
        ];
        if ($method === 'POST') {
            $rawBody = file_get_contents('php://input');
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = is_string($rawBody) ? $rawBody : '';
            $options[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
        }
        curl_setopt_array($handle, $options);
        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $contentType = (string) curl_getinfo($handle, CURLINFO_CONTENT_TYPE);
        $failed = $body === false;
        $curlError = curl_error($handle);
        curl_close($handle);
        if ($failed || $status < 200 || $status >= 300) {
            error_log('Gateway upstream failed' . ($audience ? ' (' . $audience . ')' : '') . ': ' . ($curlError !== '' ? $curlError : 'HTTP ' . $status));
            throw new GatewayException('The upstream service is unavailable.', 502, 'upstream_unavailable');
        }
        http_response_code($status);
        header('Content-Type: ' . ($contentType !== '' ? $contentType : 'application/json; charset=utf-8'));
        header('Cache-Control: no-store');
        echo (string) $body;
    }

    private function applyCors(): void
    {
        $origin = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
        if ($origin === '') return;
        $allowed = array_values(array_filter(array_map('trim', explode(',', (string) (getenv('GATEWAY_CORS_ALLOWED_ORIGINS') ?: '')))));
        if (!in_array($origin, $allowed, true)) {
            throw new GatewayException('Origin is not allowed.', 403, 'origin_not_allowed');
        }
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Vary: Origin');
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
        header('Access-Control-Allow-Headers: Authorization, Content-Type, Accept');
        header('Access-Control-Expose-Headers: X-Request-Id');
    }

    private function baseUrl(string $subsystem): string
    {
        return rtrim((string) ($this->subsystems[$subsystem]['base_url'] ?? ''), '/');
    }

    private function json(array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function error(int $status, string $code, string $message): void
    {
        $this->json(['error' => ['code' => $code, 'message' => $message]], $status);
    }
}
