<?php
declare(strict_types=1);

namespace Ismers\Gateway\Tests;

use Ismers\Gateway\Gateway;
use Ismers\Gateway\GatewayException;
use Ismers\Gateway\RouteRegistry;
use Ismers\Gateway\HttpTransport;
use Ismers\Gateway\TokenService;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GatewayTest extends TestCase
{
    private const WORKFORCE = '/v1/core2/integrations/bi/workforce-summary';
    private const ATTENDANCE = '/v1/core2/integrations/bi/attendance-summary';
    private const WORKFORCE_SCOPE = 'core2:workforce-summary:read';
    private const ATTENDANCE_SCOPE = 'core2:attendance-summary:read';
    private const READ = 'bias:analytics:read';
    private const WRITE = 'bias:ingest:write';

    private array $environment = [];
    private array $globals;
    private TokenService $tokens;
    private HttpTransport $http;
    private array $requests = [];
    private array $response = [200, '{"data":[]}'];

    protected function setUp(): void
    {
        $this->globals = [$_SERVER, $_GET, $_POST, http_response_code()];
        $_SERVER = $_GET = $_POST = [];
        $issuer = 'https://gateway.example.test';
        $private = __DIR__ . '/fixtures/test-private.pem';
        $public = __DIR__ . '/fixtures/test-public.pem';
        foreach ([
            'APP_ENV' => 'local', 'CORE2_API_BASE_URL' => 'http://core2.test:9012',
            'BIAS_API_BASE_URL' => 'https://bias.example.test', 'GATEWAY_ISSUER' => $issuer,
            'GATEWAY_JWT_PRIVATE_KEY_FILE' => $private, 'GATEWAY_JWT_PUBLIC_KEY_FILE' => $public,
            'GATEWAY_CORS_ALLOWED_ORIGINS' => 'https://portal.example.test,*',
            'RATE_LIMIT_ENABLED' => 'false',
        ] as $key => $value) {
            $this->environment[$key] = getenv($key);
            putenv($key . '=' . $value);
        }
        $this->tokens = new TokenService($issuer, 'test', $private, $public);
        $this->http = $this->createStub(HttpTransport::class);
        $this->http->method('send')->willReturnCallback(function (...$request): array {
            $this->requests[] = $request;
            return $this->response;
        });
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $key => $value) {
            putenv($value === false ? $key : "$key=$value");
        }
        [$_SERVER, $_GET, $_POST, $status] = $this->globals;
        http_response_code($status ?: 200);
    }

    private function call(string $method, string $path, int $expected, ?PDO $db = null): array
    {
        ob_start();
        try {
            (new Gateway($db, $this->http))->handle($method, $path);
            $output = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::assertSame($expected, http_response_code());
        return $output === '' ? [] : json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    }

    private function authorize(string $audience, string $scope): void
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $this->tokens->issue('test-client', $audience, [$scope], 600);
    }

    public function testDiscoveryListsOnlyActiveContractsAndEveryProtectedRouteRequiresAuth(): void
    {
        $info = $this->call('GET', '/discovery', 200);
        self::assertSame(['/health', '/discovery', '/v1/metrics/catalog'], $info['public_routes']);
        self::assertSame(['core2', 'bias'], array_keys(array_filter($info['subsystems'], fn ($s) => $s['enabled'])));
        self::assertCount(10, $info['subsystems']);
        self::assertCount(10, $info['protected_routes']);
        self::assertSame(self::ATTENDANCE_SCOPE, $info['contracts']['GET ' . self::ATTENDANCE]['scope']);
        self::assertSame(['X-Source-Module'], $info['contracts']['POST /v1/bias/ingest']['optional_headers']);
        self::assertStringNotContainsString('core2.test:9012', json_encode($info));
        foreach ($info['protected_routes'] as $key) {
            [$method, $path] = explode(' ', $key);
            self::assertNotEmpty($info['contracts'][$key]['scope']);
            $this->call($method, $path, 401);
        }
        $this->call('GET', '/v1/core1/status', 404);
        $this->call('POST', self::WORKFORCE, 404);
        self::assertSame([], $this->requests);
    }

    public function testTokenGrantRequiresActiveRouteAndMatchingClientAndAudience(): void
    {
        $secret = bin2hex(random_bytes(12));
        $row = [
            'client_id' => 'test-client', 'status' => 'active',
            'client_secret_hash' => password_hash($secret, PASSWORD_DEFAULT),
            'allowed_audiences' => json_encode(['bias', 'core2', 'core1']),
            'allowed_scopes' => json_encode([self::READ, self::WORKFORCE_SCOPE, 'core1:staged:read']),
        ];
        $statement = $this->createStub(PDOStatement::class);
        $statement->method('fetch')->willReturn($row);
        $db = $this->createStub(PDO::class);
        $db->method('prepare')->willReturn($statement);
        $_POST = ['grant_type' => 'client_credentials', 'client_id' => 'test-client', 'client_secret' => $secret,
            'audience' => 'core2', 'scope' => self::WORKFORCE_SCOPE];
        $result = $this->call('POST', '/oauth/token', 200, $db);
        self::assertSame('test-client', $this->tokens->verify($result['access_token'], 'core2', self::WORKFORCE_SCOPE)['sub']);
        foreach ([
            ['core2', self::READ], ['core2', self::WORKFORCE_SCOPE . ' ' . self::READ],
            ['core1', 'core1:staged:read'], ['core2', self::ATTENDANCE_SCOPE],
        ] as [$audience, $scope]) {
            $_POST['audience'] = $audience;
            $_POST['scope'] = $scope;
            self::assertSame('invalid_scope', $this->call('POST', '/oauth/token', 400, $db)['error']['code']);
        }
        $_POST['client_secret'] = '';
        $this->call('POST', '/oauth/token', 401, $db);
    }

    public function testWrongAudienceAndScopeNeverReachProvider(): void
    {
        $this->authorize('bias', self::READ);
        $this->call('GET', self::WORKFORCE, 403);
        $this->authorize('core2', self::ATTENDANCE_SCOPE);
        $this->call('GET', self::WORKFORCE, 403);
        $this->authorize('bias', self::READ);
        $this->call('POST', '/v1/bias/ingest', 403);
        self::assertSame([], $this->requests);
    }

    public function testHerdKeepsFixedRouteAndForwardsCursorAndDateFilters(): void
    {
        $this->authorize('core2', self::ATTENDANCE_SCOPE);
        $filters = ['cursor' => 'a+/=', 'limit' => '100', 'start_date' => '2026-06-01', 'end_date' => '2026-08-29'];
        $_GET = $filters + ['route' => 'ignore', 'status' => 'ignore', 'client_secret' => 'ignore'];
        $this->response = [200, '{"data":[],"next_cursor":"offset-2","count":0}'];
        self::assertSame('offset-2', $this->call('GET', self::ATTENDANCE, 200)['next_cursor']);
        [$method, $url, $headers] = $this->requests[0];
        self::assertSame('GET', $method);
        self::assertStringStartsWith('http://core2.test:9012/api/index.php?', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame(['route' => 'v1/integration/bi/attendance-summary'] + $filters, $query);
        self::assertContains('Authorization: ' . $_SERVER['HTTP_AUTHORIZATION'], $headers);
    }

    public function testProductionUsesCleanPathsAndRejectsHttpEvenForCore2(): void
    {
        $this->authorize('core2', self::WORKFORCE_SCOPE);
        putenv('APP_ENV=production');
        $this->call('GET', self::WORKFORCE, 503);
        putenv('APP_ENV=local');
        putenv('CORE2_API_BASE_URL=http://other.test');
        $this->call('GET', self::WORKFORCE, 503);
        putenv('APP_ENV=production');
        putenv('CORE2_API_BASE_URL=https://core2.example.test');
        $_GET = ['start_date' => 'ignore', 'limit' => '1'];
        $this->call('GET', self::WORKFORCE, 200);
        self::assertCount(1, $this->requests);
        self::assertSame('https://core2.example.test/api/v1/integration/bi/workforce-summary?limit=1', $this->requests[0][1]);
    }

    public static function readFilters(): array
    {
        return [
            ['summary', []],
            ['kpis', ['department_id' => '3', 'category' => 'HR', 'status' => 'warning']],
            ['kpis/history', ['kpi_id' => '4', 'limit' => '365']],
            ['kpis/history', ['code' => 'HR-01']],
            ['kpis/history', ['kpi_code' => 'HR-01']],
            ['forecasts', ['metric_code' => 'CASH_FLOW', 'limit' => '5']],
            ['alerts', ['severity' => 'critical', 'limit' => '1']],
            ['reports/statutory', ['limit' => '10']],
        ];
    }

    #[DataProvider('readFilters')]
    public function testOnlyApprovedBiasFiltersReachTheirEndpoint(string $endpoint, array $filters): void
    {
        $this->authorize('bias', self::READ);
        $_GET = $filters + ['cursor' => 'ignore', 'domain' => 'ignore', 'url' => 'ignore'];
        $_SERVER['HTTP_X_SOURCE_MODULE'] = 'MOD-02';
        $this->call('GET', '/v1/bias/' . $endpoint, 200);
        [, $url, $headers] = $this->requests[0];
        self::assertSame('https://bias.example.test/api/v1/public/' . $endpoint .
            ($filters ? '?' . http_build_query($filters) : ''), $url);
        self::assertNotContains('X-Source-Module: MOD-02', $headers);
    }

    public function testCatalogKeepsDomainAndDropsCredentials(): void
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ignored';
        $_GET = ['domain' => 'HR', 'status' => 'ignored', 'access_token' => 'ignored'];
        $this->call('GET', '/v1/metrics/catalog', 200);
        self::assertSame(['GET', 'https://bias.example.test/api/v1/public/metrics?domain=HR',
            ['Accept: application/json'], ''], $this->requests[0]);
        $_GET = ['domain' => ['HR']];
        $this->call('GET', '/v1/metrics/catalog', 422);
        self::assertCount(1, $this->requests);
    }

    public function testAdditionalPublicGetUsesFixedFiltersAndSharedIpLimit(): void
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'public-test-' . bin2hex(random_bytes(6));
        $gateway = new Gateway(null, $this->http, new \Ismers\Gateway\RateLimiter(true, 2, 60, 1, 60, false, $dir));
        $registry = (new \ReflectionProperty(Gateway::class, 'routes'))->getValue($gateway);
        $property = new \ReflectionProperty(RouteRegistry::class, 'routes');
        $property->setValue($registry, $property->getValue($registry) + [
            'GET /v1/bias/example' => [
                'access' => 'public', 'scope' => null, 'audience' => 'bias',
                'upstream' => '/example', 'query' => ['limit'],
            ],
        ]);
        $info = $registry->discovery();
        self::assertContains('/v1/bias/example', $info['public_routes']);
        self::assertSame('public', $info['contracts']['GET /v1/bias/example']['access']);
        self::assertSame('protected', $info['contracts']['GET ' . self::WORKFORCE]['access']);
        $_GET = ['limit' => '5', 'draft' => '1'];
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ignored';
        $_SERVER['HTTP_X_SOURCE_MODULE'] = 'MOD-01';
        ob_start();
        try {
            $gateway->handle('GET', '/v1/bias/example');
            self::assertSame(200, http_response_code());
            self::assertSame([['GET', 'https://bias.example.test/example?limit=5', ['Accept: application/json'], '']], $this->requests);
            $gateway->handle('GET', '/v1/metrics/catalog');
            self::assertSame(429, http_response_code());
            self::assertCount(1, $this->requests);
        } finally {
            ob_end_clean();
            foreach (glob($dir . DIRECTORY_SEPARATOR . '*.json') ?: [] as $file) unlink($file);
            if (is_dir($dir)) rmdir($dir);
        }
    }

    public function testInvalidAccessAndStagedRoutesFailClosed(): void
    {
        $registry = new RouteRegistry();
        $property = new \ReflectionProperty(RouteRegistry::class, 'routes');
        $public = ['access' => 'public', 'scope' => null];
        foreach ([
            ['GET', []], ['GET', ['scope' => null]], ['GET', ['access' => 'public']],
            ['GET', ['access' => 'protected', 'scope' => null]],
            ['GET', ['access' => 'unsure', 'scope' => self::READ]],
            ['GET', ['access' => 'public', 'scope' => self::READ]],
            ['GET', $public + ['source_module_header' => true]], ['POST', $public],
            ['GET', $public + ['audience' => 'core1']],
        ] as [$method, $route]) {
            $key = $method . ' /v1/example';
            $property->setValue($registry, [$key => $route + ['audience' => 'bias']]);
            self::assertFalse($registry->allowsScope('bias', self::READ));
            try {
                $registry->resolve($key);
                self::fail('Expected route rejection');
            } catch (GatewayException $error) {
                self::assertSame(503, $error->status);
                self::assertSame(isset($route['audience']) ? 'route_staged' : 'invalid_route', $error->errorCode);
            }
        }
    }

    public function testSourceModuleHeaderIsValidatedForBothIngestRoutes(): void
    {
        $this->authorize('bias', self::WRITE);
        $this->response = [201, '{"success":true}'];
        foreach (['ingest', 'ingest/batch'] as $index => $suffix) {
            $_SERVER['HTTP_X_SOURCE_MODULE'] = 'MOD-10';
            $this->call('POST', '/v1/bias/' . $suffix, 201);
            [$method, $url, $headers] = $this->requests[$index];
            self::assertSame('POST', $method);
            self::assertSame('https://bias.example.test/api/v1/public/' . $suffix, $url);
            self::assertContains('X-Source-Module: MOD-10', $headers);
            self::assertContains('Content-Type: application/json', $headers);
        }
        $_SERVER['HTTP_X_SOURCE_MODULE'] = 'MOD-11';
        $this->call('POST', '/v1/bias/ingest', 422);
        self::assertCount(2, $this->requests);
    }

    public static function errorCases(): array
    {
        return [
            [422, '{"error":{"code":"validation_error","message":"private"}}', 422, 'validation_error'],
            [409, '{"error":{"code":"KPI_INACTIVE","message":"private"}}', 409, 'KPI_INACTIVE'],
            [401, '<html>private</html>', 401, 'upstream_rejected'],
            [429, '{"error":{"code":"private"}}', 429, 'upstream_rejected'],
            [302, 'private', 502, 'upstream_unavailable'],
            [500, 'private', 502, 'upstream_unavailable'],
            [200, '<html>private</html>', 502, 'invalid_upstream_response'],
        ];
    }

    #[DataProvider('errorCases')]
    public function testProviderErrorsAreSanitized(int $status, string $body, int $expected, string $code): void
    {
        $this->response = [$status, $body];
        if ($status === 409) {
            $this->authorize('bias', self::WRITE);
            $result = $this->call('POST', '/v1/bias/ingest', $expected);
        } else {
            $this->authorize('core2', self::ATTENDANCE_SCOPE);
            $result = $this->call('GET', self::ATTENDANCE, $expected);
        }
        self::assertSame($code, $result['error']['code']);
        self::assertStringNotContainsString('private', json_encode($result));
    }

    public function testCore2ValidationIncludesTheCorrectableParameter(): void
    {
        $this->authorize('core2', self::WORKFORCE_SCOPE);
        $this->response = [422, '{"error":{"code":"validation_error","message":"limit must be between 1 and 100."}}'];
        $result = $this->call('GET', self::WORKFORCE, 422);
        self::assertSame('limit must be between 1 and 100.', $result['error']['message']);
    }

    public function testPreflightRequiresExactAllowedOrigin(): void
    {
        foreach (['https://unlisted.example.test', '*'] as $origin) {
            $_SERVER['HTTP_ORIGIN'] = $origin;
            $this->call('OPTIONS', self::WORKFORCE, 403);
        }
        $_SERVER['HTTP_ORIGIN'] = 'https://portal.example.test';
        $this->call('OPTIONS', self::WORKFORCE, 204);
        $this->call('GET', self::WORKFORCE, 401);
        self::assertSame([], $this->requests);
    }

    public function testRateLimitReturns429ForTokenAndApiRoutesWhileSkippingHealth(): void
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gw-rl-test-' . bin2hex(random_bytes(6));
        $limiter = new \Ismers\Gateway\RateLimiter(true, 2, 60, 2, 60, true, $dir);
        $callWithLimiter = function (string $method, string $path, int $expected) use ($limiter): array {
            ob_start();
            try {
                (new Gateway(null, $this->http, $limiter))->handle($method, $path);
                $output = ob_get_contents();
            } finally {
                ob_end_clean();
            }
            self::assertSame($expected, http_response_code());
            return $output === '' ? [] : json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        };

        try {
            // /health is exempt from rate limiting.
            for ($i = 0; $i < 4; $i++) {
                $callWithLimiter('GET', '/health', 200);
            }

            // Token endpoint limits per client IP (using X-Forwarded-For when trustProxy=true).
            $_SERVER['REMOTE_ADDR'] = '10.0.0.1';
            $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.10, 10.0.0.1';
            $callWithLimiter('POST', '/oauth/token', 400);
            $callWithLimiter('POST', '/oauth/token', 400);
            $blocked = $callWithLimiter('POST', '/oauth/token', 429);
            self::assertSame('rate_limit_exceeded', $blocked['error']['code']);

            // Different forwarded IP has its own bucket.
            $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.11';
            $callWithLimiter('POST', '/oauth/token', 400);

            // Protected routes limit per verified client_id (sub).
            $this->authorize('core2', self::WORKFORCE_SCOPE);
            $callWithLimiter('GET', self::WORKFORCE, 200);
            $callWithLimiter('GET', self::WORKFORCE, 200);
            $apiBlocked = $callWithLimiter('GET', self::WORKFORCE, 429);
            self::assertSame('rate_limit_exceeded', $apiBlocked['error']['code']);
        } finally {
            foreach (glob($dir . DIRECTORY_SEPARATOR . '*.json') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }
}
