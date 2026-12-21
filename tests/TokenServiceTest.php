<?php
declare(strict_types=1);

namespace Ismers\Gateway\Tests;

use Firebase\JWT\JWT;
use Ismers\Gateway\GatewayException;
use Ismers\Gateway\TokenService;
use PHPUnit\Framework\TestCase;

final class TokenServiceTest extends TestCase
{
    private string $privateKey;
    private string $publicKey;
    private string $privateKeyFile;
    private string $publicKeyFile;
    private TokenService $tokens;

    protected function setUp(): void
    {
        $fixtureDir = __DIR__ . '/fixtures';
        $this->privateKeyFile = $fixtureDir . '/test-private.pem';
        $this->publicKeyFile = $fixtureDir . '/test-public.pem';
        $this->privateKey = (string) file_get_contents($this->privateKeyFile);
        $this->publicKey = (string) file_get_contents($this->publicKeyFile);
        $this->tokens = new TokenService('https://api.greatsolomonmpservices.com', 'test-key', $this->privateKeyFile, $this->publicKeyFile);
    }

    public function testIssuesAndVerifiesLeastPrivilegeClaims(): void
    {
        $token = $this->tokens->issue('bi-reader', 'core2', ['core2:workforce-summary:read'], 600);
        $claims = $this->tokens->verify($token, 'core2', 'core2:workforce-summary:read');
        self::assertSame('bi-reader', $claims['sub']);
        self::assertSame('core2', $claims['aud']);
        self::assertSame('core2:workforce-summary:read', $claims['scope']);
    }

    public function testRejectsWrongAudienceAndScope(): void
    {
        $token = $this->tokens->issue('bi-reader', 'core2', ['core2:workforce-summary:read'], 600);
        try {
            $this->tokens->verify($token, 'bias', 'core2:workforce-summary:read');
            self::fail('Wrong audience should be rejected.');
        } catch (GatewayException $exception) {
            self::assertSame(403, $exception->status);
        }
        try {
            $this->tokens->verify($token, 'core2', 'core2:attendance-summary:read');
            self::fail('Wrong scope should be rejected.');
        } catch (GatewayException $exception) {
            self::assertSame(403, $exception->status);
        }
    }

    public function testRejectsExpiredToken(): void
    {
        $token = JWT::encode([
            'iss' => 'https://api.greatsolomonmpservices.com',
            'sub' => 'bi-reader',
            'aud' => 'core2',
            'iat' => time() - 120,
            'nbf' => time() - 120,
            'exp' => time() - 60,
            'scope' => 'core2:workforce-summary:read',
        ], $this->privateKey, 'RS256');
        try {
            $this->tokens->verify($token, 'core2', 'core2:workforce-summary:read');
            self::fail('Expired token should be rejected.');
        } catch (GatewayException $exception) {
            self::assertSame(401, $exception->status);
        }
    }

    public function testRejectsInvalidToken(): void
    {
        try {
            $this->tokens->verify('not-a-jwt', 'core2', 'core2:workforce-summary:read');
            self::fail('Invalid token should be rejected.');
        } catch (GatewayException $exception) {
            self::assertSame(401, $exception->status);
        }
    }

}
