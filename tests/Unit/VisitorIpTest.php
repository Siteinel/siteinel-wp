<?php

use Siteinel\WP\Gate\Gate;

test('the visitor IP comes from the chosen proxy header, falling back to REMOTE_ADDR', function (): void {
    $server = ['REMOTE_ADDR' => '10.0.0.5', 'HTTP_CF_CONNECTING_IP' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '6.6.6.6, 198.51.100.4', 'HTTP_X_REAL_IP' => 'garbage'];

    expect(Gate::clientIp($server, ''))->toBe('10.0.0.5')
        ->and(Gate::clientIp($server, 'cf-connecting-ip'))->toBe('203.0.113.9')
        ->and(Gate::clientIp($server, 'x-forwarded-for'))->toBe('198.51.100.4')
        ->and(Gate::clientIp($server, 'x-real-ip'))->toBe('10.0.0.5')
        ->and(Siteinel_Settings::sanitize_ip_header('X-Forwarded-For'))->toBe('x-forwarded-for')
        ->and(Siteinel_Settings::sanitize_ip_header('x-custom-evil'))->toBe('');
});
