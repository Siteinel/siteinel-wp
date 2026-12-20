<?php

use Brain\Monkey\Functions;
use Siteinel\WP\Gate\Config;
use Siteinel\WP\Gate\FileListStore;
use Siteinel\WP\Gate\Gate;

beforeEach(function (): void {
    $this->store = new FileListStore(sys_get_temp_dir().'/siteinel-search-'.getmypid().'.php');
    Config::writeData($this->store->path(), ['version' => 2, 'generated_at' => 'now', 'scope' => 'full', 'search_agents' => ['Googlebot', 'DuckDuckBot'], 'block' => [],
        'allow' => [['cidr' => '66.249.64.0/19', 'category' => 'search_engine', 'operator' => 'google']]]);
    $this->call = function (string $ip, string $ua, array $config = [], string $uri = '/') {
        $values = $config + ['site_secret' => str_repeat('a', 64), 'plan' => 'scout', 'block_confirmed' => false, 'enabled' => true];

        return (new Gate(new Config($values), $this->store))->handle(['REMOTE_ADDR' => $ip, 'REQUEST_URI' => $uri, 'HTTP_USER_AGENT' => $ua], [], [], 1_000_000);
    };
});

afterEach(function (): void {
    unlink($this->store->path());
});

test('search engines are let through by default, on a paid plan too', function (): void {
    expect(($this->call)('66.249.66.1', 'Googlebot/2.1'))->toBeNull()
        ->and(($this->call)('8.8.4.4', 'DuckDuckBot/1.1'))->toBeNull();
});

test('a site can refuse them by address and by name, but not its visitors or robots.txt', function (): void {
    $on = ['block_search_engines' => true];

    expect(($this->call)('66.249.66.1', 'Mozilla/5.0', $on)->status)->toBe(403)
        ->and(($this->call)('8.8.4.4', 'DuckDuckBot/1.1', $on)->status)->toBe(403)
        ->and(($this->call)('8.8.4.4', 'Mozilla/5.0 Firefox/145.0', $on))->toBeNull()
        ->and(($this->call)('66.249.66.1', 'Googlebot/2.1', $on, '/robots.txt'))->toBeNull();
});

test('it works on every plan, by address and by name', function (string $plan): void {
    $on = ['block_search_engines' => true, 'plan' => $plan];
    // YandexBot is not in this site's list: the plugin knows it by itself.
    expect(($this->call)('66.249.66.1', 'Mozilla/5.0', $on)->status)->toBe(403)
        ->and(($this->call)('8.8.4.4', 'YandexBot/3.0', $on)->status)->toBe(403)
        ->and(($this->call)('8.8.4.4', 'YandexBot/3.0', ['plan' => $plan]))->toBeNull();
})->with(['no_account', 'free_account', 'scout', 'guardian', 'sentinel']);

test('the setting is off by default, and reaches the gate config', function (): void {
    Functions\when('get_option')->alias(fn (string $name, $default = false) => $default);
    Siteinel_Gate_Sync::sync();
    expect(Config::load()->values['block_search_engines'])->toBeFalse();

    Functions\when('get_option')->alias(fn (string $name, $default = false) => [Siteinel_Settings::BLOCK_SEARCH_ENGINES => '1'][$name] ?? $default);
    Siteinel_Gate_Sync::sync();
    expect(Config::load()->values['block_search_engines'])->toBeTrue();
});
