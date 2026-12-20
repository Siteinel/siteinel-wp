<?php

use Brain\Monkey\Functions;
use Siteinel\WP\Core\Api\TransportException;
use Siteinel\WP\Gate\Config;
use Siteinel\WP\Gate\CurlTransport;
use Siteinel\WP\Gate\FileListStore;
use Siteinel\WP\Gate\Gate;

beforeEach(function (): void {
    $this->server = $_SERVER;
});
afterEach(function (): void {
    $_SERVER = $this->server;
});

function httpsGate(string $host = 'example.com'): Gate
{
    return new Gate(new Config(['site_secret' => str_repeat('k', 64), 'plan' => 'no_account', 'block_confirmed' => false, 'enabled' => true, 'https_host' => $host]), new FileListStore(sys_get_temp_dir().'/siteinel-no-list.php'));
}

function plain(array $server = []): array
{
    return $server + ['REMOTE_ADDR' => '8.8.4.4', 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/a/?b=1', 'HTTP_HOST' => 'example.com', 'SERVER_PORT' => '80', 'HTTP_USER_AGENT' => 'Mozilla/5.0'];
}

test('http is sent on to https', function (array $server, int $status, string $to): void {
    $response = httpsGate()->handle(plain($server), [], [], 1_000_000);
    expect($response?->status)->toBe($status)->and($response->headers['Location'])->toBe($to)->and($response->headers['Cache-Control'])->toContain('no-store');
})->with([
    'page' => [[], 301, 'https://example.com/a/?b=1'],
    'form or webhook' => [['REQUEST_METHOD' => 'POST'], 308, 'https://example.com/a/?b=1'],
    'www and port' => [['HTTP_HOST' => 'www.example.com:80'], 301, 'https://example.com/a/?b=1'],
    'hostile address' => [['REQUEST_URI' => '//evil.example/x'], 301, 'https://example.com/'],
    'header injection' => [['REQUEST_URI' => "/a\r\nX-Pwn: 1"], 301, 'https://example.com/'],
    'a proxy that saw http' => [['HTTP_X_FORWARDED_PROTO' => 'http'], 301, 'https://example.com/a/?b=1'],
]);

test('no redirect where it would loop, lock out or lead elsewhere', function (array $server, string $host = 'example.com'): void {
    expect(httpsGate($host)->handle(plain($server), [], [], 1_000_000))->toBeNull();
})->with([
    'https' => [['HTTPS' => 'on']],
    'port 443' => [['SERVER_PORT' => '443']],
    'proxy' => [['HTTP_X_FORWARDED_PROTO' => 'https']],
    'proxy chain' => [['HTTP_X_FORWARDED_PROTO' => 'https,http']],
    'Cloudflare' => [['HTTP_CF_VISITOR' => '{"scheme":"https"}']],
    'another host' => [['HTTP_HOST' => 'evil.example']],
    'https never seen' => [[], ''],
    'login' => [['REQUEST_URI' => '/wp-login.php']],
    'admin' => [['REQUEST_URI' => '/wp-admin/']],
    'certificate check' => [['REQUEST_URI' => '/.well-known/acme-challenge/abc']],
]);

test('the redirect starts when an administrator is seen on https, and stops when not', function (): void {
    $admin = true;
    $url = 'https://Example.com';
    Functions\when('current_user_can')->alias(function () use (&$admin): bool {
        return $admin;
    });
    foreach (['home_url', 'site_url'] as $name) {
        Functions\when($name)->alias(function () use (&$url): string {
            return $url;
        });
    }
    Functions\when('wp_parse_url')->alias(fn (string $u, int $c = -1) => parse_url($u, $c));
    Config::write(['https_host' => '']);
    $learn = function (array $server): string {
        $_SERVER = plain($server);
        Siteinel_Https::learn();

        return Config::load()->values['https_host'];
    };

    expect($learn([]))->toBe('')
        ->and($learn(['HTTPS' => 'on']))->toBe('example.com');
    $admin = false;
    expect($learn([]))->toBe('example.com'); // A visitor cannot turn it off.
    $admin = true;
    expect($learn([]))->toBe('');
    $url = 'http://example.com';
    expect($learn(['HTTPS' => 'on']))->toBe('');
});

test('credentials and reports are never sent over http', function (): void {
    foreach (['http://api.siteinel.app/api/v1', 'http://localhost.evil.example/', 'ftp://api.siteinel.app', '//api.siteinel.app', ''] as $url) {
        expect(Config::isSafeUrl($url))->toBeFalse($url);
    }
    expect(Config::isSafeUrl('https://api.siteinel.app/api/v1'))->toBeTrue()->and(Config::isSafeUrl('http://127.0.0.1:8000/api/v1'))->toBeTrue();

    Functions\expect('wp_remote_request')->never();
    foreach ([new CurlTransport, new Siteinel_Wp_Transport] as $transport) {
        expect(fn () => $transport->send('GET', 'http://api.siteinel.app/api/v1/account', [], '', 1000))->toThrow(TransportException::class, 'https_required');
    }
});
