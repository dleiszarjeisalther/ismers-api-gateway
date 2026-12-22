<?php
declare(strict_types=1);

namespace Ismers\Gateway;

class HttpTransport
{
    /** @return array{int, string} HTTP status and raw response body */
    public function send(string $method, string $url, array $headers, string $body): array
    {
        if (!function_exists('curl_init')) {
            throw new GatewayException('The gateway HTTP client is unavailable.', 503, 'upstream_unavailable');
        }
        $handle = curl_init($url);
        if ($handle === false) {
            throw new GatewayException('The upstream request could not start.', 502, 'upstream_unavailable');
        }
        $protocol = str_starts_with($url, 'http://') ? CURLPROTO_HTTP : CURLPROTO_HTTPS;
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
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($handle, $options);
        $response = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($handle);
        curl_close($handle);

        if ($response === false) {
            // cURL error strings can contain URLs. Log only the numeric reason.
            error_log('Gateway transport failed: cURL ' . $errno);
            if ($errno === CURLE_OPERATION_TIMEDOUT) {
                throw new GatewayException('The upstream service timed out.', 504, 'upstream_timeout');
            }
            throw new GatewayException('The upstream service is unavailable.', 502, 'upstream_unavailable');
        }
        return [$status, (string) $response];
    }
}
