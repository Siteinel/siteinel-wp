<?php

use Brain\Monkey\Functions;
use Siteinel\WP\Gate\Config;

beforeEach(function (): void {
    $GLOBALS['siteinel_test_options'] = ['siteinel_ai_disallowed_paths' => "/\n", 'siteinel_ai_allowed_paths' => '/blog/', 'siteinel_honeypot' => true];
    Functions\when('get_option')->alias(fn (string $name, $default = false) => $GLOBALS['siteinel_test_options'][$name] ?? $default);
    Functions\when('home_url')->alias(fn (string $path = '') => 'https://example.com'.$path);
    Functions\when('admin_url')->alias(fn (string $path = '') => 'https://example.com/wp-admin/'.$path);
    Functions\when('site_url')->justReturn('https://example.com');
    Functions\when('rest_url')->alias(fn (string $path = '') => 'https://example.com/wp-json/'.$path);
    Functions\when('wp_parse_url')->alias(fn ($u, $c = -1) => parse_url($u, $c));
    Functions\when('get_home_path')->justReturn(sys_get_temp_dir().'/siteinel-files-'.getmypid().'/');
    Functions\when('wp_strip_all_tags')->alias('strip_tags');
    Functions\when('wp_json_encode')->alias('json_encode');
    Functions\when('get_bloginfo')->alias(fn (string $what): string => ['name' => 'Tea &amp; Co', 'description' => 'Loose leaf', 'version' => '7.2'][$what] ?? '');
    Functions\when('get_posts')->alias(fn (array $query): array => $query['post_type'] === 'page'
        ? [(object) ['title' => 'Shop', 'url' => 'https://example.com/shop/'], (object) ['title' => 'Blog', 'url' => 'https://example.com/blog/']] : []);
    Functions\when('get_the_title')->alias(fn (object $post): string => $post->title);
    Functions\when('get_permalink')->alias(fn (object $post): string => $post->url);
    $this->server = $_SERVER;
    $_SERVER['HTTPS'] = 'on';
});

afterEach(function (): void {
    $_SERVER = $this->server;
});

test('llms.txt served by the plugin lists only what AI bots may open, with the owner\'s text, and is open to them', function (): void {
    expect(Siteinel_Files::open_paths())->toBe([])
        ->and(Siteinel_Honeypot::active_paths())->toContain('/llms.txt');

    $GLOBALS['siteinel_test_options'] += ['siteinel_llms_serve' => true, 'siteinel_llms_intro' => 'We sell tea.'];
    expect(Siteinel_Files::llms_txt())->toBe("# Tea & Co\n\nWe sell tea.\n\n> Loose leaf\n\n## Pages\n\n- [Blog](https://example.com/blog/)\n")
        ->and(Siteinel_Files::open_paths())->toBe(['/llms.txt'])
        ->and(Siteinel_Settings::ai_open_paths())->toBe(['/blog/', '/llms.txt'])
        ->and(Siteinel_Settings::ai_may_open('/llms.txt'))->toBeTrue()
        ->and(Siteinel_Settings::ai_may_open('/shop/'))->toBeFalse()
        // No decoy where the real file is, and robots.txt lets AI bots read it.
        ->and(Siteinel_Honeypot::active_paths())->not->toContain('/llms.txt')
        ->and(Siteinel_Help::ai_group())->toContain('Allow: /llms.txt');
});

test('the MCP catalog is served only for a real MCP server, at the top of the domain', function (): void {
    $GLOBALS['siteinel_test_options']['siteinel_ai_catalog'] = true;
    expect(Siteinel_Files::has_mcp())->toBeFalse()->and(Siteinel_Files::catalog_on())->toBeFalse()->and(Siteinel_Files::open_paths())->toBe([]);

    if (! class_exists('WP\\MCP\\Core\\McpAdapter')) {
        eval('namespace WP\\MCP\\Core; final class McpAdapter {}');
    }
    expect(Siteinel_Files::catalog_on())->toBeTrue()
        ->and(Siteinel_Files::open_paths())->toBe(['/.well-known/ai-catalog.json'])
        ->and(Siteinel_Files::catalog())->toBe([
            'specVersion' => '1.0',
            'entries' => [[
                'identifier' => 'urn:air:example.com:mcp:wordpress',
                'type' => 'application/mcp-server-card+json',
                'data' => [
                    '$schema' => 'https://static.modelcontextprotocol.io/schemas/v1/server-card.schema.json',
                    'name' => 'com.example/wordpress',
                    'version' => '7.2',
                    'description' => 'Loose leaf',
                    'websiteUrl' => 'https://example.com/',
                    'remotes' => [['type' => 'streamable-http', 'url' => 'https://example.com/wp-json/mcp/mcp-adapter-default-server']],
                    'title' => 'Tea & Co',
                ],
            ]],
        ]);

    Functions\when('home_url')->alias(fn (string $path = '') => 'https://example.com/shop'.$path);
    Functions\when('get_home_path')->justReturn(sys_get_temp_dir().'/siteinel-files-'.getmypid().'/shop/');
    expect(Siteinel_Files::catalog_on())->toBeFalse();
});

test('only an admin with a valid nonce changes the files', function (): void {
    Functions\when('current_user_can')->justReturn(false);
    Functions\when('esc_html__')->returnArg();
    Functions\when('wp_die')->alias(function (): void {
        throw new RuntimeException('died');
    });
    expect(fn () => Siteinel_Files::handle())->toThrow(RuntimeException::class, 'died');

    Functions\when('current_user_can')->justReturn(true);
    Functions\when('sanitize_key')->returnArg();
    Functions\when('wp_unslash')->returnArg();
    Functions\when('sanitize_textarea_field')->alias(fn (string $text): string => strip_tags($text));
    Functions\expect('check_admin_referer')->once()->with(Siteinel_Files::ACTION);
    Functions\expect('update_option')->once()->with(Siteinel_Files::LLMS_INTRO, 'Hi there', false);
    Functions\when('wp_safe_redirect')->alias(function (string $url): void {
        throw new RuntimeException($url);
    });
    $_POST = ['what' => 'intro', 'intro' => 'Hi <b>there</b>'];
    try {
        expect(fn () => Siteinel_Files::handle())->toThrow(RuntimeException::class, 'tab=help#siteinel-llms');
    } finally {
        $_POST = [];
    }
});

test('a robots.txt or llms.txt file that no longer fits the settings is named, until it fits', function (): void {
    Functions\when('__')->returnArg();
    $dir = sys_get_temp_dir().'/siteinel-files-'.getmypid();
    is_dir($dir) || mkdir($dir);
    try {
        expect(Siteinel_Admin::files_out_of_date())->toBe([]);
        file_put_contents($dir.'/robots.txt', "User-agent: *\nDisallow: /wp-admin/\n");
        file_put_contents($dir.'/llms.txt', "# Tea\n");
        $rows = Siteinel_Admin::files_out_of_date();
        expect(array_column($rows, 'url'))->toBe(['https://example.com/wp-admin/options-general.php?page=siteinel&tab=help#siteinel-robots', 'https://example.com/wp-admin/options-general.php?page=siteinel&tab=help#siteinel-llms']);

        file_put_contents($dir.'/robots.txt', Siteinel_Help::robots_txt());
        $GLOBALS['siteinel_test_options']['siteinel_ai_allowed_paths'] = "/blog/\n/news/";
        expect(Siteinel_Admin::files_out_of_date())->toHaveCount(2);
        $GLOBALS['siteinel_test_options']['siteinel_ai_allowed_paths'] = "/blog/\n/llms.txt";
        file_put_contents($dir.'/robots.txt', Siteinel_Help::robots_txt());
        expect(Siteinel_Admin::files_out_of_date())->toBe([]);
    } finally {
        array_map('unlink', glob($dir.'/*'));
        rmdir($dir);
    }
});

test('a new site gets the rules for AI bots in robots.txt; one that had the plugin keeps its choice', function (): void {
    $file = Config::path();
    $before = is_file($file) ? file_get_contents($file) : null;
    try {
        is_file($file) && unlink($file);
        Functions\expect('add_option')->once()->with(Siteinel_Robots::AI_RULES, true, '', false);
        Siteinel_Robots::first_install();

        Config::write([]);
        expect(Config::load())->not->toBeNull();
        Functions\expect('add_option')->never();
        Siteinel_Robots::first_install();
    } finally {
        is_file($file) && unlink($file);
        $before !== null && file_put_contents($file, $before);
    }
});

test('the gate follows an MCP server that came or went, on the next admin page', function (): void {
    if (! class_exists('WP\\MCP\\Core\\McpAdapter')) {
        eval('namespace WP\\MCP\\Core; final class McpAdapter {}');
    }
    $file = Config::path();
    $before = is_file($file) ? file_get_contents($file) : null;
    try {
        Config::write(['ai_allowed_paths' => ['/blog/']]);
        Siteinel_Files::keep_gate_open();
        expect(Config::load()->values['ai_allowed_paths'])->toBe(['/blog/']);

        $GLOBALS['siteinel_test_options']['siteinel_ai_catalog'] = true;
        Siteinel_Files::keep_gate_open();
        expect(Config::load()->values['ai_allowed_paths'])->toBe(['/blog/', '/.well-known/ai-catalog.json']);
    } finally {
        is_file($file) && unlink($file);
        $before !== null && file_put_contents($file, $before);
    }
});
