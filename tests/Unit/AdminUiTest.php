<?php

use Brain\Monkey\Functions;
use Siteinel\WP\Core\Api\ApiClient;
use Siteinel\WP\Core\Api\ClientConfig;
use Siteinel\WP\Core\State\InMemoryStateStore;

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

test('the settings screen renders every section without errors', function (bool $connected, string $plan): void {
    $GLOBALS['siteinel_test_options']['siteinel_connected'] = $connected;
    $GLOBALS['siteinel_test_options']['siteinel_plan'] = $plan;
    // Even when the App knows a newer version: updates come from WordPress.org only.
    $GLOBALS['siteinel_test_options']['siteinel_sync_status'] = ['plugin_version' => '9.0.0'];
    foreach (['wp_nonce_field', 'settings_fields', 'settings_errors'] as $fn) {
        Functions\when($fn)->justReturn('');
    }
    Functions\when('submit_button')->alias(function ($text = 'Save'): void {
        echo '<button>'.$text.'</button>';
    });
    Functions\when('checked')->alias(fn ($v, $c = true) => $v == $c ? ' checked' : '');
    Functions\when('selected')->alias(fn ($v, $c = true) => $v == $c ? ' selected' : '');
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

    ob_start();
    require dirname(__DIR__, 2).'/admin/partials/siteinel-admin-display.php';
    $html = (string) ob_get_clean();

    expect($html)->toContain('Protection')->toContain('URLs closed to AI bots')->toContain('Visitor IP source')->toContain('Page cache')->not->toContain('<b>x</b>')->not->toContain('API base')->not->toContain('api_base');
    // Usable on every plan: WordPress.org allows no feature that only payment unlocks.
    expect(preg_match('/<input type="checkbox" name="siteinel_block_search_engines"[^>]*>/', $html, $box))->toBe(1)
        ->and($box[0])->not->toContain('disabled')
        ->and($html)->toContain('Block web search engines')->not->toContain('paid account is required')
        ->and($html)->not->toContain('9.0.0')->not->toContain('is available.');
    if ($connected && $plan === 'scout') {
        expect($html)->toContain('Send a test push')->toContain('192.0.2.10');
    }
    // The code box is gray while the site is connected.
    expect(preg_match('/<input name="siteinel_setup_code"[^>]* disabled /', $html))->toBe($connected ? 1 : 0)
        ->and(str_contains($html, 'siteinel_reconnect=1'))->toBe($connected);
    if (! $connected) {
        expect($html)->toContain('Create a free account')->toContain('href="https://siteinel.app/signup" target="_blank" rel="noopener">Get an account');
    }
})->with([[true, 'scout'], [true, 'free_account'], [false, 'no_account']]);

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
