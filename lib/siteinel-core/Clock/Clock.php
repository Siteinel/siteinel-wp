<?php

declare(strict_types=1);

namespace Siteinel\WP\Core\Clock;

if (! defined('ABSPATH')) {
    exit;
}

interface Clock
{
    /** Current Unix time in seconds. */
    public function now(): int;
}
