<?php

use Brain\Monkey\Functions;
use Siteinel\WP\Gate\Gate;

test('the visitor IP comes from the chosen proxy header, falling back to REMOTE_ADDR', function (): void {
    $ip = static fn (array $server, string $header): string => Gate::visitor($server, $header)->address;
    $server = ['REMOTE_ADDR' => '10.0.0.5', 'HTTP_CF_CONNECTING_IP' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '6.6.6.6, 198.51.100.4', 'HTTP_X_REAL_IP' => 'garbage'];

    expect($ip($server, ''))->toBe('198.51.100.4')
        ->and($ip($server, 'none'))->toBe('10.0.0.5')
        // Anybody can write a header: from an unknown address it does not change who the visitor is.
        ->and($ip(['REMOTE_ADDR' => '8.8.4.4'] + $server, ''))->toBe('8.8.4.4')
        ->and(Siteinel_Settings::sanitize_ip_header('none'))->toBe('none')
        ->and($ip($server, 'cf-connecting-ip'))->toBe('203.0.113.9')
        ->and($ip($server, 'x-forwarded-for'))->toBe('198.51.100.4')
        ->and($ip($server, 'x-real-ip'))->toBe('10.0.0.5')
        ->and(Siteinel_Settings::sanitize_ip_header('X-Forwarded-For'))->toBe('x-forwarded-for')
        ->and(Siteinel_Settings::sanitize_ip_header('x-custom-evil'))->toBe('');
});

test('with trusted proxies a header counts only when it comes from one of them', function (string $header): void {
    $headers = ['HTTP_X_FORWARDED_FOR' => '8.8.8.8', 'HTTP_X_CLIENT_IP' => '8.8.8.8'];
    $through = Gate::visitor(['REMOTE_ADDR' => '203.0.113.9'] + $headers, $header, ['203.0.113.0/24']);
    $around = Gate::visitor(['REMOTE_ADDR' => '8.8.4.4'] + $headers, $header, ['203.0.113.0/24']);

    expect($through->address)->toBe('8.8.8.8')->and($around->address)->toBe('8.8.4.4')->and($around->claimed)->toBe('8.8.8.8');
})->with(['automatic' => '', 'a header of the choices' => 'x-forwarded-for', 'a header by name' => 'x-client-ip']);

test('the advanced proxy settings are cleaned', function (): void {
    $errors = [];
    Functions\when('__')->returnArg();
    Functions\when('esc_html')->alias('htmlspecialchars');
    Functions\when('add_settings_error')->alias(function (string $setting, string $code, string $message) use (&$errors): void {
        $errors[] = ['code' => $code, 'message' => $message];
    });
    Functions\when('get_settings_errors')->alias(function () use (&$errors): array {
        return $errors;
    });
    expect(Siteinel_Settings::sanitize_trusted_proxies("203.0.113.9\r\n 2001:db8::/32, 203.0.113.9"))->toBe("203.0.113.9/32\n2001:db8::/32")
        ->and($errors)->toBe([])
        ->and(Siteinel_Settings::sanitize_trusted_proxies("0.0.0.0/0\n<b>x</b>\n10.0.0.0/8"))->toBe('10.0.0.0/8')
        ->and(Siteinel_Settings::sanitize_trusted_proxies('nonsense'))->toBe('')
        // WordPress cleans a new option twice.
        ->and($errors)->toHaveCount(1)->and($errors[0]['message'])->toContain('0.0.0.0/0, &lt;b&gt;x')
        ->and(Siteinel_Settings::sanitize_header_name(' X-Client-IP: '))->toBe('x-client-ip')
        ->and(Siteinel_Settings::sanitize_header_name("x\r\ny"))->toBe('');

    foreach (['x-client-ip' => 'x-client-ip', 'not a name' => ''] as $name => $header) {
        Functions\when('get_option')->alias(fn (string $option, mixed $default = false): mixed => ['siteinel_ip_header' => 'custom', 'siteinel_ip_header_name' => $name][$option] ?? $default);
        expect(Siteinel_Settings::visitor_header())->toBe($header);
    }
});
