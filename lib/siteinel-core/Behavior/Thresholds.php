<?php

declare(strict_types=1);

namespace Siteinel\WP\Core\Behavior;

if (! defined('ABSPATH')) {
    exit;
}

final class Thresholds
{
    public function __construct(
        public readonly int $burstRequests = 30,
        public readonly int $burstWindowSeconds = 10,
        public readonly int $breadthPaths = 60,
        public readonly int $breadthWindowSeconds = 60,
        public readonly int $assetRequests = 100,
        public readonly int $assetWindowSeconds = 60,
    ) {}
}
