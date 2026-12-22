<?php
declare(strict_types=1);

namespace Ismers\Gateway;

final class RateLimiter
{
    public function __construct(
        private readonly bool $enabled,
        private readonly int $tokenMax,
        private readonly int $tokenWindow,
        private readonly int $apiMax,
        private readonly int $apiWindow,
        private readonly bool $trustProxy,
        private readonly string $storageDir
    ) {}

    public static function fromEnvironment(): self
    {
        $enabledRaw = getenv('RATE_LIMIT_ENABLED');
        $enabled = $enabledRaw === false || trim($enabledRaw) === ''
            ? true
            : filter_var($enabledRaw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;

        $trustProxyRaw = getenv('RATE_LIMIT_TRUST_PROXY');
        $trustProxy = $trustProxyRaw !== false
            && (filter_var($trustProxyRaw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false);

        $dir = trim((string) (getenv('RATE_LIMIT_STORAGE_DIR') ?: ''));
        if ($dir === '') {
            $dir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'ismers-gateway-ratelimit';
        }

        return new self(
            $enabled,
            self::positiveInt('RATE_LIMIT_TOKEN_MAX', 30),
            self::positiveInt('RATE_LIMIT_TOKEN_WINDOW', 60),
            self::positiveInt('RATE_LIMIT_API_MAX', 120),
            self::positiveInt('RATE_LIMIT_API_WINDOW', 60),
            $trustProxy,
            $dir
        );
    }

    /**
     * @return array{allowed: bool, limit: int, remaining: int, reset: int, retry_after: int}
     */
    public function checkToken(string $clientIp): array
    {
        return $this->consume('token:' . $clientIp, $this->tokenMax, $this->tokenWindow);
    }

    /**
     * @return array{allowed: bool, limit: int, remaining: int, reset: int, retry_after: int}
     */
    public function checkApi(string $identifier): array
    {
        return $this->consume('api:' . $identifier, $this->apiMax, $this->apiWindow);
    }

    public function clientIp(array $server): string
    {
        if ($this->trustProxy && isset($server['HTTP_X_FORWARDED_FOR']) && is_string($server['HTTP_X_FORWARDED_FOR'])) {
            $first = trim(explode(',', $server['HTTP_X_FORWARDED_FOR'], 2)[0]);
            if (filter_var($first, FILTER_VALIDATE_IP) !== false) {
                return $first;
            }
        }
        $remote = trim((string) ($server['REMOTE_ADDR'] ?? ''));
        return filter_var($remote, FILTER_VALIDATE_IP) !== false ? $remote : 'unknown';
    }

    /**
     * @return array{allowed: bool, limit: int, remaining: int, reset: int, retry_after: int}
     */
    private function consume(string $key, int $limit, int $window): array
    {
        $now = time();
        if (!$this->enabled) {
            return ['allowed' => true, 'limit' => $limit, 'remaining' => $limit, 'reset' => $now + $window, 'retry_after' => 0];
        }

        if (!is_dir($this->storageDir) && !@mkdir($this->storageDir, 0700, true) && !is_dir($this->storageDir)) {
            error_log('Gateway rate limiter storage directory is unavailable.');
            return ['allowed' => true, 'limit' => $limit, 'remaining' => $limit, 'reset' => $now + $window, 'retry_after' => 0];
        }

        $file = rtrim($this->storageDir, '/\\') . DIRECTORY_SEPARATOR . hash('sha256', $key) . '.json';
        $handle = @fopen($file, 'c+');
        if ($handle === false) {
            error_log('Gateway rate limiter could not open bucket file.');
            return ['allowed' => true, 'limit' => $limit, 'remaining' => $limit, 'reset' => $now + $window, 'retry_after' => 0];
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                return ['allowed' => true, 'limit' => $limit, 'remaining' => $limit, 'reset' => $now + $window, 'retry_after' => 0];
            }

            $raw = stream_get_contents($handle);
            $state = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
            if (!is_array($state) || !isset($state['count'], $state['reset']) || (int) $state['reset'] <= $now) {
                $count = 0;
                $reset = $now + $window;
            } else {
                $count = (int) $state['count'];
                $reset = (int) $state['reset'];
            }

            $allowed = $count < $limit;
            if ($allowed) {
                $count++;
            }

            rewind($handle);
            ftruncate($handle, 0);
            fwrite($handle, json_encode(['count' => $count, 'reset' => $reset], JSON_THROW_ON_ERROR));
            fflush($handle);

            return [
                'allowed' => $allowed,
                'limit' => $limit,
                'remaining' => max(0, $limit - $count),
                'reset' => $reset,
                'retry_after' => $allowed ? 0 : max(1, $reset - $now),
            ];
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private static function positiveInt(string $name, int $default): int
    {
        $raw = getenv($name);
        if ($raw === false || trim($raw) === '') {
            return $default;
        }
        $value = filter_var(trim($raw), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
        return $value === false ? $default : (int) $value;
    }
}
