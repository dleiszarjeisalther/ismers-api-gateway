<?php
declare(strict_types=1);

namespace Ismers\Gateway;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use RuntimeException;
use Throwable;

final class TokenService
{
    public function __construct(
        private readonly string $issuer,
        private readonly string $keyId,
        private readonly string $privateKeyFile,
        private readonly string $publicKeyFile
    ) {}

    public function issue(string $clientId, string $audience, array $scopes, int $ttl): string
    {
        $privateKey = $this->readKey($this->privateKeyFile);
        $now = time();
        return JWT::encode([
            'iss' => $this->issuer,
            'sub' => $clientId,
            'aud' => $audience,
            'iat' => $now,
            'nbf' => $now,
            'exp' => $now + $ttl,
            'jti' => bin2hex(random_bytes(16)),
            'scope' => implode(' ', $scopes),
        ], $privateKey, 'RS256', $this->keyId);
    }

    public function verify(string $token, string $audience, string $requiredScope): array
    {
        JWT::$leeway = 5;
        $publicKey = $this->readKey($this->publicKeyFile);
        try {
            $claims = (array) JWT::decode($token, new Key($publicKey, 'RS256'));
        } catch (Throwable $exception) {
            throw new GatewayException('Invalid or expired bearer token.', 401, 'invalid_token', $exception);
        }

        if (($claims['iss'] ?? null) !== $this->issuer) {
            throw new GatewayException('Token issuer is not accepted.', 401, 'invalid_token');
        }
        $issuedAt = (int) ($claims['iat'] ?? 0);
        $notBefore = (int) ($claims['nbf'] ?? 0);
        $expiresAt = (int) ($claims['exp'] ?? 0);
        if (trim((string) ($claims['sub'] ?? '')) === '' || $issuedAt < 1 || $notBefore < 1 || $notBefore > time() + 5 || $expiresAt <= $issuedAt || ($expiresAt - $issuedAt) > 900) {
            throw new GatewayException('Token claims are incomplete or exceed the maximum lifetime.', 401, 'invalid_token');
        }
        $tokenAudiences = is_array($claims['aud'] ?? null) ? $claims['aud'] : [$claims['aud'] ?? null];
        if (!in_array($audience, $tokenAudiences, true)) {
            throw new GatewayException('Token audience does not match this service.', 403, 'insufficient_audience');
        }
        $scopes = preg_split('/\s+/', trim((string) ($claims['scope'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (!in_array($requiredScope, $scopes, true)) {
            throw new GatewayException('Token does not include the required scope.', 403, 'insufficient_scope');
        }
        return $claims;
    }

    private function readKey(string $path): string
    {
        if ($path === '' || !is_file($path) || !is_readable($path)) {
            throw new RuntimeException('Gateway signing or verification key is not configured.');
        }
        $key = file_get_contents($path);
        if (!is_string($key) || trim($key) === '') {
            throw new RuntimeException('Gateway signing or verification key cannot be read.');
        }
        return $key;
    }
}
