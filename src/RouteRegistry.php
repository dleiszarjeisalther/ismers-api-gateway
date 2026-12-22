<?php
declare(strict_types=1);

namespace Ismers\Gateway;

final class RouteRegistry
{
    private array $subsystems;
    private array $routes;

    public function __construct()
    {
        $this->subsystems = require dirname(__DIR__) . '/config/subsystems.php';
        $this->routes = require dirname(__DIR__) . '/config/routes.php';
    }

    private function enabled(string $audience): bool
    {
        $host = $this->subsystems[$audience] ?? [];
        return ($host['enabled'] ?? false) === true && ($host['requires_owner_security'] ?? true) === false;
    }

    public function resolve(string $key): array
    {
        $route = $this->routes[$key] ?? null;
        if ($route === null) {
            throw new GatewayException('Route not found.', 404, 'not_found');
        }
        $audience = $route['audience'];
        if (!$this->enabled($audience)) {
            throw new GatewayException('This subsystem route is staged and unavailable.', 503, 'route_staged');
        }
        // Only the maintainer's fixed registry can opt a route into anonymous access.
        $access = array_key_exists('access', $route) ? $route['access'] : 'protected';
        if ($access === 'public') {
            if (!str_starts_with($key, 'GET /v1/') || !array_key_exists('scope', $route)
                || $route['scope'] !== null || !empty($route['source_module_header'])) {
                throw new GatewayException('Invalid public route configuration.', 503, 'invalid_route');
            }
        } elseif ($access !== 'protected' || !$this->validScope($audience, $route['scope'] ?? null)) {
            throw new GatewayException('Invalid protected route configuration.', 503, 'invalid_route');
        }
        $route['access'] = $access;
        $route['base_url'] = $this->subsystems[$audience]['base_url'];
        return $route;
    }

    private function validScope(string $audience, mixed $scope): bool
    {
        return is_string($scope) && str_starts_with($scope, $audience . ':') && !preg_match('/\s/', $scope);
    }

    public function allowsScope(string $audience, string $scope): bool
    {
        if (!$this->enabled($audience) || !$this->validScope($audience, $scope)) {
            return false;
        }
        foreach ($this->routes as $route) {
            if ($route['audience'] === $audience && ($route['scope'] ?? null) === $scope
                && (!array_key_exists('access', $route) || $route['access'] === 'protected')) {
                return true;
            }
        }
        return false;
    }

    public function discovery(): array
    {
        $public = ['/health', '/discovery'];
        $protected = [];
        $contracts = [];
        foreach ($this->routes as $key => $entry) {
            if (!$this->enabled($entry['audience'])) continue;
            $route = $this->resolve($key);
            if ($route['access'] === 'public') {
                $public[] = substr($key, 4);
            } else {
                $protected[] = $key;
            }
            $contracts[$key] = [
                'access' => $route['access'],
                'audience' => $route['audience'],
                'scope' => $route['scope'],
                'query' => $route['query'],
                'optional_headers' => !empty($route['source_module_header']) ? ['X-Source-Module'] : [],
            ];
        }
        $systems = [];
        foreach ($this->subsystems as $name => $system) {
            $systems[$name] = ['host' => $system['host'], 'enabled' => $this->enabled($name)];
        }
        return [
            'service' => 'ISMERS API Gateway',
            'version' => '1.2.0',
            'public_routes' => $public,
            'protected_routes' => $protected,
            'subsystems' => $systems,
            'token_endpoint' => '/oauth/token',
            'contracts' => $contracts,
        ];
    }
}
