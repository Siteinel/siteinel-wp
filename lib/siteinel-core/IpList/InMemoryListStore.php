<?php

declare(strict_types=1);

namespace Siteinel\WP\Core\IpList;

if (! defined('ABSPATH')) {
    exit;
}

final class InMemoryListStore implements ListStore
{
    /** @param  array<string, mixed>|null  $list */
    public function __construct(private ?array $list = null) {}

    public function load(): ?array
    {
        return $this->list;
    }

    public function save(array $list): void
    {
        $this->list = $list;
    }
}
