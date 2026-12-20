<?php

use Siteinel\WP\Core\Api\Transport;
use Siteinel\WP\Core\Api\TransportException;
use Siteinel\WP\Core\Api\TransportResponse;

/**
 * Scripted core Transport for tests: returns (or throws) queued responses in order.
 */
final class QueueTransport implements Transport
{
    /** @var list<TransportResponse|TransportException> */
    public array $queue = [];

    /** @var list<array{method: string, url: string, body: string}> */
    public array $sent = [];

    public function send(string $method, string $url, array $headers, string $body, int $timeoutMs): TransportResponse
    {
        $this->sent[] = ['method' => $method, 'url' => $url, 'body' => $body];
        $next = array_shift($this->queue) ?? new TransportResponse(500, '{}');
        if ($next instanceof TransportException) {
            throw $next;
        }

        return $next;
    }
}
