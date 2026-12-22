<?php

namespace Siteinel\WP\Gate;

if (! defined('ABSPATH')) {
    exit;
}

use Siteinel\WP\Core\Ip\IpAddress;

/** Under which name this site remembers something about a visitor's address. */
final class AddressKey
{
    /**
     * One name per IPv6 /64: its owner has endless addresses, and could otherwise start over with each
     * or push everybody else's out.
     */
    public static function of(string $ip): string
    {
        $address = IpAddress::tryParse($ip);
        if ($address === null || $address->version === 4) {
            return $address?->toString() ?? $ip;
        }

        return inet_ntop(substr($address->packed, 0, 8).str_repeat("\0", 8)).'/64';
    }
}
