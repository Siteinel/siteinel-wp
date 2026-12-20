<?php

declare(strict_types=1);

namespace Siteinel\WP\Core\Clock;

if (! defined('ABSPATH')) {
    exit;
}

final class SystemClock implements Clock
{
    public function now(): int
    {
        return time();
    }
}
