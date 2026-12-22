<?php

namespace Siteinel\WP\Gate;

if (! defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This runs before WordPress has loaded, when its own functions do not exist yet. Exceptions are caught, not printed.

use Siteinel\WP\Core\Api\FailureType;
use Siteinel\WP\Core\Api\Transport;
use Siteinel\WP\Core\Api\TransportException;
use Siteinel\WP\Core\Api\TransportResponse;

/**
 * core Transport over ext-curl for the gate (WordPress's HTTP API is not loaded yet).
 * TLS is verified; redirects are never followed.
 */
final class CurlTransport implements Transport
{
    public function send(string $method, string $url, array $headers, string $body, int $timeoutMs): TransportResponse
    {
        if (! Config::isSafeUrl($url)) {
            throw new TransportException(FailureType::Tls, 'https_required');
        }
        if (! function_exists('curl_init')) {
            throw new TransportException(FailureType::Other, 'curl_unavailable');
        }
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name.': '.$value;
        }
        $responseHeaders = [];
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_TIMEOUT_MS => max(1, $timeoutMs),
            CURLOPT_CONNECTTIMEOUT_MS => max(1, $timeoutMs),
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return strlen($line);
            },
        ]);
        if ($body !== '') {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }
        $result = curl_exec($handle);
        $errno = curl_errno($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

        if ($result === false || $errno !== 0) {
            throw new TransportException(self::failureType($errno), (string) $errno);
        }

        return new TransportResponse($status, is_string($result) ? $result : '', $responseHeaders);
    }

    public static function failureType(int $errno): FailureType
    {
        return match ($errno) {
            28 => FailureType::Timeout,
            6 => FailureType::Dns,
            35, 51, 58, 60 => FailureType::Tls,
            7 => FailureType::Connect,
            default => FailureType::Other,
        };
    }
}
