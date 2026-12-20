<?php

namespace Siteinel\WP\Gate;

if (! defined('ABSPATH')) {
    exit;
}

use Siteinel\WP\Core\State\StateStore;

/**
 * Core client state where the API credential (core key `siteinel.credentials`) is kept in the
 * guarded config.php, shared by the gate and WordPress, and everything else (RTT samples,
 * failure log) in another store. One copy of the credential means a rotation seen by either
 * side is used by both.
 */
final class GateStateStore implements StateStore
{
    public const CREDENTIALS = 'siteinel.credentials';

    public function __construct(private StateStore $rest) {}

    public function get(string $key, mixed $default = null): mixed
    {
        if ($key !== self::CREDENTIALS) {
            return $this->rest->get($key, $default);
        }

        return Config::load()?->values['credentials'] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $key === self::CREDENTIALS ? Config::write(['credentials' => $value]) : $this->rest->set($key, $value);
    }

    public function forget(string $key): void
    {
        $key === self::CREDENTIALS ? Config::write(['credentials' => null]) : $this->rest->forget($key);
    }
}
