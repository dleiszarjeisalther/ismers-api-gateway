<?php
declare(strict_types=1);

namespace Ismers\Gateway;

use PDO;
use Throwable;

final class Gateway
{
    private TokenService $tokens;
    private RouteRegistry $routes;
    private RateLimiter $rateLimiter;

    public function __construct(
        private readonly ?PDO $db = null,
        private readonly HttpTransport $http = new HttpTransport(),
        ?RateLimiter $rateLimiter = null
    ) {
        $this->routes = new RouteRegistry();
        $this->rateLimiter = $rateLimiter ?? RateLimiter::fromEnvironment();
        $this->tokens = new TokenService(
            getenv('GATEWAY_ISSUER') ?: 'https://api.greatsolomonmpservices.com',
            getenv('GATEWAY_KEY_ID') ?: 'ismers-gateway-2026-01',
            getenv('GATEWAY_JWT_PRIVATE_KEY_FILE') ?: '',
            getenv('GATEWAY_JWT_PUBLIC_KEY_FILE') ?: ''
        );
    }

    public function handle(string $method, string $path): void
    {
        try {
            $this->applyCors($method, $path);
            if ($method === 'OPTIONS') {
                http_response_code(204);
                return;
            }
            if ($method === 'GET' && $path === '/health') {
                $this->json(['status' => 'ok', 'service' => 'ismers-api-gateway']);
                return;
            }
            if ($method === 'GET' && $path === '/discovery') {
                $this->json($this->routes->discovery());
                return;
            }
            if ($method === 'POST' && $path === '/oauth/token') {
                $this->enforceRateLimit($this->rateLimiter->checkToken($this->rateLimiter->clientIp($_SERVER)));
                $this->issueToken();
                return;
            }

            $route = $this->routes->resolve($method . ' ' . $path);
            $headers = ['Accept: application/json'];
            if ($route['access'] !== 'public') {
                $claims = $this->verifyRequest($route['audience'], $route['scope']);
                $this->enforceRateLimit($this->rateLimiter->checkApi('client:' . (string) $claims['sub']));
                $headers[] = 'Authorization: ' . trim((string) $_SERVER['HTTP_AUTHORIZATION']);
            } else {
                $this->enforceRateLimit($this->rateLimiter->checkApi('ip:' . $this->rateLimiter->clientIp($_SERVER)));
            }
            $this->proxy($method, $route, $headers);
        } catch (GatewayException $exception) {
            $this->error($exception->status, $exception->errorCode, $exception->getMessage());
        } catch (Throwable $exception) {
            error_log('Gateway request failed: ' . $exception::class);
            $this->error(500, 'server_error', 'The gateway could not complete the request.');
        }
    }

    private function issueToken(): void
    {
        // Validate grant_type before any other processing to avoid DB access for invalid requests.
        $body = $_POST;
        if ($body === []) {
            $decoded = json_decode((string) file_get_contents('php://input'), true);
            $body = is_array($decoded) ? $decoded : [];
        }
        $grantType = $body['grant_type'] ?? '';
        if ($grantType !== 'client_credentials') {
            throw new GatewayException('Only client_credentials is supported.', 400, 'unsupported_grant_type');
        }

        foreach (['client_id', 'client_secret', 'scope', 'audience'] as $field) {
            if (isset($body[$field]) && !is_string($body[$field])) {
                throw new GatewayException('Token fields must be strings.', 400, 'invalid_request');
            }
        }
        $clientId = trim((string) ($body['client_id'] ?? ''));
        $secret = (string) ($body['client_secret'] ?? '');
        $audience = trim((string) ($body['audience'] ?? ''));
        $requestedScopes = preg_split('/\s+/', trim((string) ($body['scope'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        try {
            // Discovery and verification of short-lived tokens do not need a registry connection.
            $client = $clientId !== '' ? (new ClientRegistry($this->db ?? Database::connect()))->find($clientId) : null;
        } catch (Throwable $exception) {
            throw new GatewayException('Client registry is unavailable.', 503, 'service_unavailable', $exception);
        }
        if (!$client || $client['status'] !== 'active' || !password_verify($secret, (string) $client['client_secret_hash'])) {
            throw new GatewayException('Client credentials are invalid.', 401, 'invalid_client');
        }
        if (!in_array($audience, $client['allowed_audiences'], true) || $requestedScopes === []) {
            throw new GatewayException('Requested audience or scope is not allowed.', 400, 'invalid_scope');
        }
        foreach ($requestedScopes as $scope) {
            if (!in_array($scope, $client['allowed_scopes'], true) || !$this->routes->allowsScope($audience, $scope)) {
                throw new GatewayException('Requested audience or scope is not allowed.', 400, 'invalid_scope');
            }
        }

        $ttl = max(60, min(900, (int) (getenv('GATEWAY_TOKEN_TTL') ?: 600)));
        try {
            $token = $this->tokens->issue((string) $client['client_id'], $audience, $requestedScopes, $ttl);
        } catch (Throwable $exception) {
            throw new GatewayException('Token signing is not configured.', 503, 'signing_unavailable', $exception);
        }
        $this->json(['access_token' => $token, 'token_type' => 'Bearer', 'expires_in' => $ttl, 'scope' => implode(' ', $requestedScopes)]);
    }

    private function verifyRequest(string $audience, string $scope): array
    {
        $authorization = trim((string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
        if (preg_match('/^Bearer\s+(.+)$/i', $authorization, $match) !== 1) {
            throw new GatewayException('A bearer token is required.', 401, 'missing_token');
        }
        try {
            return $this->tokens->verify(trim($match[1]), $audience, $scope);
        } catch (GatewayException $exception) {
            throw $exception;
        } catch (\RuntimeException $exception) {
            throw new GatewayException('Token verification is not configured.', 503, 'verification_unavailable', $exception);
        }
    }

    /**
     * @param array{allowed: bool, limit: int, remaining: int, reset: int, retry_after: int} $result
     */
    private function enforceRateLimit(array $result): void
    {
        if (!headers_sent()) {
            header('X-RateLimit-Limit: ' . $result['limit']);
            header('X-RateLimit-Remaining: ' . $result['remaining']);
            header('X-RateLimit-Reset: ' . $result['reset']);
        }
        if (!$result['allowed']) {
            if (!headers_sent()) {
                header('Retry-After: ' . $result['retry_after']);
            }
            throw new GatewayException('Too many requests. Please try again later.', 429, 'rate_limit_exceeded');
        }
    }

    private function proxy(string $method, array $route, array $headers): void
    {
        $url = $this->upstreamUrl($route);
        $body = '';
        if ($method === 'POST') {
            $body = (string) file_get_contents('php://input');
            $headers[] = 'Content-Type: application/json';
            if (!empty($route['source_module_header']) && isset($_SERVER['HTTP_X_SOURCE_MODULE'])) {
                $module = trim((string) $_SERVER['HTTP_X_SOURCE_MODULE']);
                if (preg_match('/^MOD-(?:0[1-9]|10)$/D', $module) !== 1) {
                    throw new GatewayException('X-Source-Module must be MOD-01 through MOD-10.', 422, 'invalid_source_module');
                }
                $headers[] = 'X-Source-Module: ' . $module;
            }
        }

        [$status, $response] = $this->http->send($method, $url, $headers, $body);
        if ($status >= 400 && $status < 500) {
            throw $this->providerError($route['audience'], $status, $response);
        }
        if ($status < 200 || $status >= 300) {
            error_log('Gateway upstream failed (' . $route['audience'] . '): HTTP ' . $status);
            throw new GatewayException('The upstream service is unavailable.', 502, 'upstream_unavailable');
        }
        // Reject HTML login pages and malformed JSON. Forward successful JSON unchanged.
        if ($status !== 204 && !is_array(json_decode($response, true))) {
            throw new GatewayException('The upstream service returned invalid JSON.', 502, 'invalid_upstream_response');
        }
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        if ($status !== 204) echo $response;
    }

    private function upstreamUrl(array $route): string
    {
        $base = $route['base_url'];
        $parts = parse_url($base);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $herd = $route['audience'] === 'core2' && $host === 'core2.test'
            && strtolower((string) getenv('APP_ENV')) === 'local';
        if ($host === '' || ($scheme !== 'https' && !($herd && $scheme === 'http'))
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new GatewayException('The configured upstream URL is not allowed.', 503, 'invalid_upstream');
        }

        $path = $route['upstream'];
        $query = [];
        // Herd uses Core2's query-string router. The route always comes from the registry.
        if ($herd) {
            $query['route'] = ltrim(substr($path, strlen('/api/')), '/');
            $path = '/api/index.php';
        }
        foreach ($route['query'] as $key) {
            if (!isset($_GET[$key])) continue;
            if (!is_scalar($_GET[$key])) {
                throw new GatewayException("The {$key} parameter must be a single value.", 422, 'invalid_parameter');
            }
            $query[$key] = (string) $_GET[$key];
        }
        return $base . $path . ($query === [] ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
    }

    private function providerError(string $audience, int $status, string $body): GatewayException
    {
        // Preserve actionable 4xx responses without echoing provider traces, identifiers or HTML.
        $payload = json_decode($body, true);
        $code = $payload['error']['code'] ?? null;
        if ($audience === 'core2' && $status === 422 && $code === 'validation_error') {
            $message = $payload['error']['message'] ?? null;
            $known = [
                'limit must be between 1 and 100.', 'cursor is invalid.',
                'start_date must use YYYY-MM-DD format.', 'end_date must use YYYY-MM-DD format.',
                'start_date must be on or before end_date.',
                'The attendance summary range cannot exceed 90 days.',
            ];
            return new GatewayException(in_array($message, $known, true) ? $message : 'Invalid Core2 request parameters.', 422, $code);
        }
        $messages = [
            'INVALID_KPI_IDENTIFIER' => 'Supply a valid KPI identifier.',
            'MISSING_KPI_IDENTIFIER' => 'Supply kpi_id or kpi_code.',
            'KPI_NOT_FOUND' => 'The requested KPI was not found.',
            'KPI_INACTIVE' => 'The requested KPI is inactive.',
            'MISSING_SOURCE_MODULE' => 'Supply source_module or X-Source-Module.',
            'INVALID_ACTUAL_VALUE' => 'Supply a numeric actual_value.',
            'INVALID_DATE_FORMAT' => 'Use YYYY-MM-DD for measurement_date.',
            'EMPTY_METRICS_BATCH' => 'Supply at least one metric.',
            'BATCH_LIMIT_EXCEEDED' => 'A batch can contain at most 100 metrics.',
        ];
        if ($audience === 'bias' && is_string($code) && isset($messages[$code])) {
            return new GatewayException($messages[$code], $status, $code);
        }
        return new GatewayException('The upstream service rejected the request.', $status, 'upstream_rejected');
    }

    private function applyCors(string $method, string $path): void
    {
        $origin = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
        if ($origin === '') return;
        $allowed = array_values(array_filter(array_map('trim', explode(',', (string) (getenv('GATEWAY_CORS_ALLOWED_ORIGINS') ?: '')))));
        $requestedMethod = $method === 'OPTIONS' ? ($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD'] ?? 'GET') : $method;
        if ($origin !== '*' && $path === '/v1/metrics/catalog' && $requestedMethod === 'GET'
            && in_array('*', $allowed, true)
            && $this->routes->resolve('GET ' . $path)['access'] === 'public') {
            header('Access-Control-Allow-Origin: *');
            header('Access-Control-Allow-Methods: GET, OPTIONS');
            header('Access-Control-Allow-Headers: Accept');
            header('Access-Control-Expose-Headers: X-Request-Id');
            return;
        }
        if ($origin === '*' || !in_array($origin, $allowed, true)) {
            throw new GatewayException('Origin is not allowed.', 403, 'origin_not_allowed');
        }
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Vary: Origin');
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
        header('Access-Control-Allow-Headers: Authorization, Content-Type, Accept, X-Source-Module');
        header('Access-Control-Expose-Headers: X-Request-Id');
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
