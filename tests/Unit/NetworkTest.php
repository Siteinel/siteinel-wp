<?php

use Brain\Monkey\Functions;
use Siteinel\WP\Gate\Config;

beforeEach(function (): void {
    $this->stored = [];
    Functions\when('get_option')->alias(fn (string $name, $default = false) => $this->stored[$name] ?? $default);
    Functions\when('delete_option')->alias(function (string $name): bool {
        unset($this->stored[$name]);

        return true;
    });
    Functions\when('wp_parse_url')->alias(fn (string $url, int $part = -1) => parse_url($url, $part));
    Functions\when('get_site')->alias(fn () => (object) ['domain' => 'example.com', 'path' => '/']);
    Config::write(['plan' => 'sentinel', 'credentials' => ['id' => 'sec-1', 'secret' => 'key']]);
});

afterEach(fn () => @unlink(Config::path()));

test('a site keeps the account of its own domain', function (string $domain): void {
    $this->stored = ['siteinel_connected' => true, 'siteinel_domain' => $domain, 'siteinel_plan' => 'sentinel'];
    Siteinel_Network::check_account();

    expect($this->stored)->toHaveKey('siteinel_connected')->and(Config::load()->values['plan'])->toBe('sentinel');
})->with(['example.com', 'www.example.com', 'EXAMPLE.com']);

test('a copied site does not keep the account of the other one, but its settings', function (string $domain): void {
    $this->stored = ['siteinel_connected' => true, 'siteinel_domain' => $domain, 'siteinel_plan' => 'sentinel', 'siteinel_honeypot' => '1'];
    Siteinel_Network::check_account();

    expect($this->stored)->toBe(['siteinel_honeypot' => '1'])->and(Config::load())->toBeNull();
})->with(['other.test', 'shop.example.com', 'example.com.evil.test', '']);

test('an account key without a connection is dropped too', function (): void {
    Siteinel_Network::check_account();

    expect(Config::load())->toBeNull();
});

test('outside a network nothing is registered', function (): void {
    Functions\expect('get_sites')->never();
    Siteinel_Network::register();
    Siteinel_Network::note_folder_sites('/x');

    expect(has_action('init', [Siteinel_Network::class, 'check_account']))->toBeFalse();
});
