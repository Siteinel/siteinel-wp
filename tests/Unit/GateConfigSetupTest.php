<?php

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Siteinel\WP\Gate\Config;
use Siteinel\WP\Gate\Database;
use Siteinel\WP\Gate\Gate;

beforeEach(function (): void {
    Functions\when('get_option')->alias(fn (string $name, $default = false) => $default);
    Functions\when('current_user_can')->justReturn(true);
    Functions\when('get_current_screen')->alias(fn () => (object) ['id' => $this->screen]);
    $this->screen = 'dashboard';
    if (file_exists(Config::path())) {
        unlink(Config::path());
    }
});

afterEach(function (): void {
    Database::close();
    array_map('unlink', glob(Config::dataDir().'/siteinel-*.sqlite*') ?: []);
    if (file_exists(Config::path())) {
        unlink(Config::path());
    }
});

function gptBotAnswer(): ?int
{
    return Gate::fromGlobals(['REMOTE_ADDR' => '203.0.113.9', 'REQUEST_URI' => '/', 'REQUEST_METHOD' => 'GET', 'HTTP_USER_AGENT' => 'GPTBot/1.2'], [], [], 1_000_000)?->status;
}

test('an active plugin without a config creates it on the next request, and the gate works', function (): void {
    Actions\expectAdded('init')->once()->with([Siteinel_Gate_Sync::class, 'ensure']);
    Siteinel_Gate_Sync::register();
    expect(gptBotAnswer())->toBeNull();

    Siteinel_Gate_Sync::ensure();

    expect(gptBotAnswer())->toBe(403);
});

test('an existing config keeps its settings while storage is set up, then is left alone', function (): void {
    Config::write(['plan' => 'guardian', 'enabled' => false]);
    $secret = Config::load()->values['site_secret'];
    Siteinel_Gate_Sync::ensure();
    expect(Config::load()->values)->toMatchArray(['plan' => 'guardian', 'enabled' => false, 'site_secret' => $secret]);
    $before = (string) file_get_contents(Config::path());

    Siteinel_Gate_Sync::ensure();

    expect((string) file_get_contents(Config::path()))->toBe($before);
});

test('the owner is told when the config is missing, and only then', function (): void {
    ob_start();
    Siteinel_Gate_Sync::render_notice();
    expect((string) ob_get_clean())->toContain('not protecting this site')->toContain(Config::dataDir());

    $this->screen = 'edit-post';
    ob_start();
    Siteinel_Gate_Sync::render_notice();
    expect((string) ob_get_clean())->toBe('');

    $this->screen = 'dashboard';
    Siteinel_Gate_Sync::ensure();
    ob_start();
    Siteinel_Gate_Sync::render_notice();
    expect((string) ob_get_clean())->toBe('');
});
