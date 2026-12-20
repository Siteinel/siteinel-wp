<?php

use Brain\Monkey\Functions;
use Siteinel\WP\Core\Api\ApiClient;
use Siteinel\WP\Core\Api\ClientConfig;
use Siteinel\WP\Core\State\InMemoryStateStore;
use Siteinel\WP\Gate\Config;

beforeEach(function (): void {
    $GLOBALS['siteinel_test_options'] = ['siteinel_connected' => true, 'siteinel_domain' => 'example.com', 'siteinel_plan' => 'scout'];
    Functions\when('get_option')->alias(fn (string $name, $default = false) => $GLOBALS['siteinel_test_options'][$name] ?? $default);
    Functions\when('update_option')->alias(function (string $name, $value): bool {
        $GLOBALS['siteinel_test_options'][$name] = $value;

        return true;
    });
    $this->transport = new QueueTransport;
    Siteinel_Sync::$client = new ApiClient(new ClientConfig('https://api.siteinel.test/api/v1', 'example.com', 'wp', '1.0.0-test'), $this->transport, new InMemoryStateStore);
    Siteinel_Sync::client()->credentials()->store('sec-1', str_repeat('s', 64));
});

afterEach(function (): void {
    Siteinel_Sync::$client = null;
});

/** Everything the settings screen needs from WordPress. Returns what a tab prints. */
function settingsTab(string $tab): string
{
    foreach (['wp_nonce_field', 'settings_fields', 'settings_errors'] as $fn) {
        Functions\when($fn)->justReturn('');
    }
    Functions\when('checked')->alias(function ($v, $c = true): void {
        echo $v == $c ? "checked='checked'" : '';
    });
    Functions\when('selected')->alias(function ($v, $c = true): void {
        echo $v == $c ? "selected='selected'" : '';
    });
    Functions\when('disabled')->alias(function ($v): void {
        echo $v ? "disabled='disabled'" : '';
    });
    Functions\when('admin_url')->alias(fn ($p = '') => 'https://example.com/wp-admin/'.$p);
    Functions\when('home_url')->justReturn('https://example.com');
    Functions\when('wp_parse_url')->alias(fn ($u, $c = -1) => parse_url($u, $c));
    Functions\when('wp_timezone')->justReturn(new DateTimeZone('UTC'));
    Functions\when('wp_date')->alias(fn ($f, $t, $z) => (new DateTimeImmutable('@'.$t))->setTimezone($z)->format($f));
    Functions\when('number_format_i18n')->alias(fn ($n) => number_format((float) $n));
    Functions\when('get_admin_page_title')->justReturn('Siteinel');
    Functions\when('get_transient')->justReturn(['ok' => false, 'detail' => 'Blocked <b>x</b>', 'help_url' => 'https://siteinel.com/docs/push-allowlisting', 'egress_ips' => ['192.0.2.10']]);
    Functions\when('human_time_diff')->justReturn('5 mins');
    Functions\when('sanitize_key')->returnArg();
    Functions\when('wp_unslash')->returnArg();
    Functions\when('get_current_user_id')->justReturn(1);
    Functions\when('get_user_meta')->justReturn('');
    Functions\when('esc_url')->returnArg();
    Functions\when('esc_textarea')->returnArg();
    Functions\when('current_user_can')->justReturn(true);
    Functions\when('plugin_dir_path')->alias(fn ($f) => dirname($f).'/');

    Functions\when('wp_kses')->returnArg();
    Functions\when('plugin_dir_url')->justReturn('https://example.com/wp-content/plugins/siteinel/admin/');
    $_GET['tab'] = $tab;

    ob_start();
    try {
        require dirname(__DIR__, 2).'/admin/partials/siteinel-admin-display.php';
    } finally {
        $html = (string) ob_get_clean();
        unset($_GET['tab']);
    }

    return $html;
}

test('every tab of the settings screen renders without errors', function (bool $connected, string $plan): void {
    $GLOBALS['siteinel_test_options']['siteinel_connected'] = $connected;
    $GLOBALS['siteinel_test_options']['siteinel_plan'] = $plan;
    // Even when the App knows a newer version: updates come from WordPress.org only.
    $GLOBALS['siteinel_test_options']['siteinel_sync_status'] = ['plugin_version' => '9.0.0'];
    $overview = settingsTab('overview');
    $protection = settingsTab('protection');
    $connection = settingsTab('connection');

    foreach (['overview' => $overview, 'protection' => $protection, 'connection' => $connection] as $tab => $html) {
        expect($html)->not->toContain('API base')->not->toContain('api_base')->not->toContain('<b>x</b>')->not->toContain('9.0.0')->not->toContain('is available.')
            ->and(preg_match_all('/aria-current="page"/', $html))->toBe(1)
            ->and(preg_match('/<a href="([^"]*)" aria-current="page"/', $html, $open))->toBe(1)
            ->and(str_contains($open[1], 'tab='.$tab))->toBe($tab !== 'overview');
    }
    expect($overview)->toContain('AI visits')->and($connection)->toContain('Page cache');

    // Usable on every plan: WordPress.org allows no feature that only payment unlocks.
    expect(preg_match('/<input type="checkbox" name="siteinel_block_search_engines"[^>]*>/', $protection, $box))->toBe(1)
        ->and($box[0])->not->toContain('disabled')
        ->and($protection)->toContain('Block web search engines')->not->toContain('paid account is required');
    expect(str_contains($connection, 'Send a test push'))->toBe($plan === 'scout')
        ->and(str_contains($connection, '192.0.2.10'))->toBe($plan === 'scout');
    // A connected site needs no code: the box opens with Reconnect.
    expect(str_contains($connection, 'name="siteinel_setup_code"'))->toBe(! $connected)
        ->and(str_contains($overview, 'name="siteinel_setup_code"'))->toBe(! $connected)
        ->and(str_contains($connection, 'siteinel_reconnect=1'))->toBe($connected);
    if (! $connected) {
        expect($overview)->toContain('Create a free account')->toContain('What an account adds')
            ->and($connection)->toContain('href="https://siteinel.app/signup" target="_blank" rel="noopener">Get an account');
    }
})->with([[true, 'scout'], [true, 'free_account'], [false, 'no_account']]);

test('the one form of the protection tab sends every setting', function (): void {
    $html = settingsTab('protection');
    expect(preg_match('~<form method="post" action="options.php".*?</form>~s', $html, $form))->toBe(1)
        // A form in a form would end the outer one, and the settings after it would not be saved.
        ->and(substr_count($form[0], '<form'))->toBe(1);
    $names = (new ReflectionClass(Siteinel_Settings::class))->getConstants();
    foreach (['BLOCK_CONFIRMED', 'IP_HEADER', 'BLOCK_SEARCH_ENGINES', 'AI_DISALLOWED_PATHS', 'AI_ALLOWED_PATHS', 'BEHAVIOR_CHECK', 'DASHBOARD_WIDGET', 'HONEYPOT'] as $setting) {
        expect($form[0])->toContain('name="'.$names[$setting].'"');
    }
    // WordPress saves a missing field as empty, so a switch that is off has to send 0, before the box.
    foreach (['BLOCK_SEARCH_ENGINES', 'BEHAVIOR_CHECK', 'DASHBOARD_WIDGET', 'HONEYPOT'] as $setting) {
        expect($form[0])->toMatch('~<input type="hidden" name="'.$names[$setting].'" value="0" />\s*<input type="checkbox" name="'.$names[$setting].'"~');
    }
    expect($html)->toMatch('~<select name="level"[^>]* form="siteinel-try-form"~');
});

test('an unknown tab opens the overview', function (mixed $tab): void {
    Functions\when('sanitize_key')->returnArg();
    Functions\when('wp_unslash')->returnArg();
    $_GET['tab'] = $tab;
    try {
        expect(Siteinel_Admin::tab())->toBe('overview');
    } finally {
        unset($_GET['tab']);
    }
})->with(['', 'nope', '../../wp-config', [['protection']]]);

test('the overview says what needs attention', function (array $sync, bool $connected, string $cache, array $tabs): void {
    $GLOBALS['siteinel_test_options']['siteinel_connected'] = $connected;
    Functions\when('admin_url')->returnArg();
    Functions\when('home_url')->justReturn('https://example.com');
    Functions\when('wp_parse_url')->alias(fn ($u, $c = -1) => parse_url($u, $c));

    expect(array_map(fn (array $row): string => $row['url'], Siteinel_Admin::attention($sync, $cache)))->toBe($tabs);
})->with([
    'all is well' => [['status' => 'active', 'last_error' => null], true, '', []],
    'no connection' => [['last_error' => 'timeout'], true, '', ['options-general.php?page=siteinel&tab=connection']],
    'plan ended' => [['status' => 'canceled'], true, '', ['options-general.php?page=siteinel&tab=connection']],
    'old errors of an account that is gone' => [['status' => 'canceled', 'last_error' => 'timeout'], false, '', []],
    'page cache' => [[], false, 'Not writable.', ['options-general.php?page=siteinel&tab=connection#siteinel-cache']],
]);

test('a plan that ended is not promised updates', function (?string $status, bool $promised): void {
    $GLOBALS['siteinel_test_options']['siteinel_sync_status'] = ['plan' => 'scout', 'status' => $status, 'last_pull_at' => 1_700_000_000];
    Config::write(['enabled' => true]);

    expect(str_contains(settingsTab('overview'), 'New versions arrive as soon as they are published.'))->toBe($promised);
})->with([['active', true], [null, true], ['canceled', false]]);

test('the overview does not call a site guarded when the gate is off', function (bool $enabled): void {
    Config::write(['enabled' => $enabled]);
    try {
        $html = settingsTab('overview');
        expect(str_contains($html, 'Your site is guarded'))->toBe($enabled)->and(str_contains($html, 'Your site is not guarded'))->toBe(! $enabled);
    } finally {
        Config::write(['enabled' => true]);
    }
})->with([true, false]);

test('the owner gets a privacy text that mentions reports only when the site sends them', function (bool $connected): void {
    $text = '';
    Functions\when('get_option')->alias(fn (string $name, $default = false) => $name === 'siteinel_connected' ? $connected : $default);
    Functions\when('wp_kses_post')->returnArg();
    Functions\when('wp_add_privacy_policy_content')->alias(function (string $name, string $content) use (&$text): void {
        $text = $content;
    });
    Siteinel_Settings::suggest_privacy_text();

    expect($text)->toContain('sets no tracking cookies')->toContain('siteinel_allow')
        ->and(str_contains($text, 'reported to Siteinel'))->toBe($connected)
        ->and(str_contains($text, Siteinel_Settings::PRIVACY_URL))->toBe($connected);
})->with([true, false]);

test('the code box opens with Reconnect, stays open after a refused code and closes after a new connection', function (): void {
    foreach (['wp_unslash', 'esc_html'] as $fn) {
        Functions\when($fn)->returnArg();
    }
    Functions\when('add_settings_error')->justReturn(null);
    Functions\when('home_url')->justReturn('https://example.com');
    Functions\when('wp_parse_url')->alias(fn ($u, $c = -1) => parse_url($u, $c));
    Functions\when('delete_option')->justReturn(true);
    Functions\when('wp_json_encode')->alias(fn ($v) => json_encode($v));
    $answer = ['code' => 422, 'body' => '{"error":"handshake_failed","message":"Invalid or expired setup code."}'];
    Functions\when('wp_remote_request')->alias(function () use (&$answer): array {
        return $answer;
    });
    Functions\when('is_wp_error')->alias(fn ($v): bool => $v instanceof WP_Error);
    Functions\when('wp_remote_retrieve_response_code')->alias(fn (array $r): int => $r['code']);
    Functions\when('wp_remote_retrieve_body')->alias(fn (array $r): string => $r['body']);

    // What render_settings_page() does with a posted form, without drawing the page.
    $submit = function (string $code): bool {
        $_POST = ['siteinel_setup_code' => $code];
        $failed = new ReflectionProperty(Siteinel_Admin::class, 'connect_failed');
        $failed->setValue(null, ! (new ReflectionMethod(Siteinel_Admin::class, 'handle_connect_submit'))->invoke(new Siteinel_Admin('siteinel', '1.0.0-test')));

        return Siteinel_Admin::reconnecting();
    };

    try {
        expect(Siteinel_Admin::reconnecting())->toBeFalse();
        $_GET['siteinel_reconnect'] = '1';
        expect(Siteinel_Admin::reconnecting())->toBeTrue();
        unset($_GET['siteinel_reconnect']);

        expect($submit(''))->toBeTrue()->and($submit('12'))->toBeTrue()->and($submit('123456'))->toBeTrue();
        $answer = ['code' => 200, 'body' => '{"ok":true,"domain":"example.com","domain_id":"d-1","plan":"scout","secret_id":"sec-2","secret":"'.str_repeat('a', 64).'"}'];
        expect($submit('123456'))->toBeFalse();
    } finally {
        $_POST = [];
        unset($_GET['siteinel_reconnect']);
    }
});
