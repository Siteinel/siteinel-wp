<?php

use Brain\Monkey\Functions;
use Siteinel\WP\Core\Robots\Finding;

beforeEach(function (): void {
    $GLOBALS['siteinel_test_options'] = ['siteinel_ai_disallowed_paths' => '/', 'siteinel_honeypot' => true];
    Functions\when('get_option')->alias(fn (string $name, $default = false) => $GLOBALS['siteinel_test_options'][$name] ?? $default);
    Functions\when('home_url')->alias(fn (string $path = '') => 'https://example.com'.$path);
    Functions\when('site_url')->justReturn('https://example.com/wp');
    Functions\when('admin_url')->alias(fn (string $path = '') => 'https://example.com/wp/wp-admin/'.$path);
    Functions\when('wp_parse_url')->alias(fn ($u, $c = -1) => parse_url($u, $c));
    Functions\when('get_home_path')->justReturn(sys_get_temp_dir().'/siteinel-robots-'.getmypid().'/');
    Functions\when('apply_filters')->alias(fn (string $hook, $value, ...$rest) => $hook === 'robots_txt' ? Siteinel_Robots::robots_txt(Siteinel_Honeypot::robots_txt($value, $rest[0]), $rest[0]) : $value);
    $this->server = $_SERVER;
    $_SERVER['HTTPS'] = 'on';
    is_dir(sys_get_temp_dir().'/siteinel-robots-'.getmypid()) || mkdir(sys_get_temp_dir().'/siteinel-robots-'.getmypid());
});

afterEach(function (): void {
    $_SERVER = $this->server;
    $dir = sys_get_temp_dir().'/siteinel-robots-'.getmypid();
    if (is_file($dir.'/robots.txt')) {
        unlink($dir.'/robots.txt');
    }
    if (is_dir($dir)) {
        rmdir($dir);
    }
});

$codes = static fn (array $findings): array => array_map(static fn (Finding $f): string => $f->code, $findings);

test('the robots.txt of WordPress is checked as bots get it, and gets the AI rules only when asked', function () use ($codes): void {
    $now = Siteinel_Robots::current();
    expect($now['source'])->toBe('wordpress')
        ->and($now['text'])->toStartWith("User-agent: *\nDisallow: /wp/wp-admin/\nAllow: /wp/wp-admin/admin-ajax.php\n")->toContain('Disallow: /llms.txt')
        ->and($codes(Siteinel_Robots::findings($now['text'], 'wordpress')))->toBe(['ai_open'])
        // The group of the honeypot is ours, and on purpose; in a file it is the owner's to fix.
        ->and($codes(Siteinel_Robots::findings($now['text'])))->toBe(['repeated_agent', 'ai_open']);

    $GLOBALS['siteinel_test_options'][Siteinel_Robots::AI_RULES] = true;
    $now = Siteinel_Robots::current();
    expect($now['text'])->toContain("User-agent: GPTBot\n")->and($codes(Siteinel_Robots::findings($now['text'])))->not->toContain('ai_open')
        // A site that does not want to be found keeps its "Disallow: /", and nothing is added.
        ->and(Siteinel_Robots::robots_txt("User-agent: *\nDisallow: /\n", false))->toBe("User-agent: *\nDisallow: /\n");
});

test('a file on the server is read, never written', function () use ($codes): void {
    $file = sys_get_temp_dir().'/siteinel-robots-'.getmypid().'/robots.txt';
    file_put_contents($file, "User-agent: *\nDisallow: /backup/\n");
    $now = Siteinel_Robots::current();

    expect($now)->toBe(['source' => 'file', 'text' => "User-agent: *\nDisallow: /backup/\n"])
        ->and($codes(Siteinel_Robots::findings($now['text'])))->toBe(['decoys_open', 'reveals', 'ai_open'])
        ->and(file_get_contents($file))->toBe("User-agent: *\nDisallow: /backup/\n");

    // In a subfolder, without a file at the top of the domain, there is nothing to check.
    unlink($file);
    Functions\when('home_url')->alias(fn (string $path = '') => 'https://example.com/shop'.$path);
    Functions\when('get_home_path')->justReturn(sys_get_temp_dir().'/siteinel-robots-'.getmypid().'/shop/');
    expect(Siteinel_Robots::current()['source'])->toBe('none');
});

test('every finding has words, with what came from the file in them', function (): void {
    Functions\when('__')->returnArg();
    foreach (['too_big', 'unknown_line', 'unknown_field', 'sitemap_url', 'outside_group', 'relative_path', 'blocks_everything', 'decoys_open', 'reveals', 'conflict', 'crawl_delay', 'repeated_agent', 'ai_open', 'no_sitemap'] as $code) {
        $text = Siteinel_Robots::message(new Finding($code, Finding::ADVICE, 1, '<b>x</b>'));
        expect($text)->not->toBe($code);
        if ($code === 'ai_open') {
            expect(Siteinel_Robots::message(new Finding($code, Finding::ADVICE, null, implode(', ', range(1, 10)))))->toContain('1, 2, 3, 4, 5, 6, 7, 8 and 2 more')->not->toContain('9');
        }
        if (str_contains($text, '%') || ! in_array($code, ['too_big', 'outside_group', 'blocks_everything', 'crawl_delay'], true)) {
            expect($text)->toContain('<b>x</b>');
        }
    }
});

test('only an admin with a valid nonce turns the AI rules on or off', function (): void {
    Functions\when('current_user_can')->justReturn(false);
    Functions\when('esc_html__')->returnArg();
    Functions\when('wp_die')->alias(function (): void {
        throw new RuntimeException('died');
    });
    expect(fn () => Siteinel_Robots::handle())->toThrow(RuntimeException::class, 'died');

    Functions\when('current_user_can')->justReturn(true);
    Functions\expect('check_admin_referer')->once()->with(Siteinel_Robots::ACTION);
    Functions\expect('update_option')->once()->with(Siteinel_Robots::AI_RULES, true, false);
    Functions\when('wp_safe_redirect')->alias(function (string $url): void {
        throw new RuntimeException($url);
    });
    $_POST['on'] = '1';
    try {
        expect(fn () => Siteinel_Robots::handle())->toThrow(RuntimeException::class, 'tab=help#siteinel-robots');
    } finally {
        unset($_POST['on']);
    }
});
