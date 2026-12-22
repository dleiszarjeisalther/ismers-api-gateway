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
        $privateKey = $this->loadSigningKey(true);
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
        $publicKey = $this->loadSigningKey(false);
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

    private function loadSigningKey(bool $private): string
    {
        $signing = getenv('GATEWAY_JWT_PRIVATE_KEY_PEM');
        $verification = getenv('GATEWAY_JWT_PUBLIC_KEY_PEM');
        if (($signing === false || $signing === '') && ($verification === false || $verification === '')) {
            return $this->readKey($private ? $this->privateKeyFile : $this->publicKeyFile);
        }

        // Require a complete pair so a partial rollout cannot mix inline keys with files.
        $signing = trim((string) $signing);
        $verification = trim((string) $verification);
        if ((!str_starts_with($signing, '-----BEGIN PRIVATE KEY-----')
            && !str_starts_with($signing, '-----BEGIN RSA PRIVATE KEY-----'))
            || !str_starts_with($verification, '-----BEGIN PUBLIC KEY-----')) {
            throw new RuntimeException('Gateway requires both JWT PEM keys.');
        }

        $secret = @openssl_pkey_get_private($signing);
        $public = @openssl_pkey_get_public($verification);
        $details = $secret ? openssl_pkey_get_details($secret) : false;
        $expected = $public ? openssl_pkey_get_details($public) : false;
        if (!$details || !$expected || $details['type'] !== OPENSSL_KEYTYPE_RSA
            || $details['bits'] < 2048 || $details['key'] !== $expected['key']) {
            throw new RuntimeException('Gateway JWT PEM keys must be a matching RSA pair.');
        }

        return $private ? $signing : $verification;
    }

    private function readKey(string $path): string
    {
        if ($path === '') {
            throw new RuntimeException('Gateway signing or verification key is not configured.');
        }
        // Resolve relative paths from the project root (where .env lives)
        $projectRoot = dirname(__DIR__, 1);
        $fullPath = $path;
        if (!is_file($fullPath) || !is_readable($fullPath)) {
            $fullPath = $projectRoot . '/' . ltrim($path, './');
        }
        if (!is_file($fullPath) || !is_readable($fullPath)) {
            throw new RuntimeException('Gateway signing or verification key is not configured.');
        }
        $key = file_get_contents($fullPath);
        if (!is_string($key) || trim($key) === '') {
            throw new RuntimeException('Gateway signing or verification key cannot be read.');
        }
        return $key;
    }
}
