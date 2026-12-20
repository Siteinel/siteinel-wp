<?php

declare(strict_types=1);

namespace Siteinel\WP\Core\IpList;

if (! defined('ABSPATH')) {
    exit;
}

enum SuspicionLevel: string
{
    case Low = 'low';
    case Mid = 'mid';
    case High = 'high';
    case Confirmed = 'confirmed';
}
