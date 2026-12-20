<?php

namespace Siteinel\WP\Gate;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * What the gate wants to send instead of the page.
 */
final class Response
{
    /**
     * @param  array<string, string>  $headers
     * @param  array<string, array{value: string, expires: int}>  $cookies
     */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body = '',
        public readonly array $cookies = [],
    ) {}
}
