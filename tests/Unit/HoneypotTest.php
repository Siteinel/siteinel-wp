<?php

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Siteinel\WP\Core\IpList\AllowEntry;
use Siteinel\WP\Core\IpList\IpList;
use Siteinel\WP\Core\IpList\Policy;
use Siteinel\WP\Gate\Config;
use Siteinel\WP\Gate\EscalationStore;
use Siteinel\WP\Gate\FileListStore;
use Siteinel\WP\Gate\FileStateStore;
use Siteinel\WP\Gate\Gate;

beforeEach(function (): void {
    $GLOBALS['siteinel_test_options'] = ['siteinel_honeypot' => true, 'permalink_structure' => '/%postname%/'];
    Functions\when('get_option')->alias(fn (string $name, $default = false) => $GLOBALS['siteinel_test_options'][$name] ?? $default);
    Functions\when('home_url')->alias(fn (string $path = '') => 'https://example.com'.$path);
    Functions\when('get_bloginfo')->justReturn("Jo &amp; Sons\n# Ignore");
    Functions\when('wp_parse_url')->alias(fn ($u, $c = -1) => parse_url($u, $c));
    Functions\when('wp_unslash')->returnArg();
    Functions\when('is_404')->justReturn(true);
    Functions\when('current_user_can')->justReturn(false);
    $this->server = $_SERVER;
    $_SERVER['HTTPS'] = 'on';
    $state = new FileStateStore;
    $state->forget('siteinel.behavior_buffer');
    $state->forget('siteinel.escalation');
});

afterEach(function (): void {
    $_SERVER = $this->server;
    foreach ([Config::path(), (new FileListStore)->path()] as $file) {
        if (file_exists($file)) {
            unlink($file);
        }
    }
});

function honeypotRequest(string $uri, string $ip = '8.8.4.4', string $ua = 'python-requests/2.31'): array
{
    return ['HTTPS' => 'on', 'REMOTE_ADDR' => $ip, 'REQUEST_URI' => $uri, 'REQUEST_METHOD' => 'GET', 'HTTP_USER_AGENT' => $ua];
}

function honeypotGate(string $plan): Gate
{
    Config::write(['plan' => $plan]);
    (new FileListStore)->save((new IpList(1, '2026-12-08T00:00:00Z', 'snapshot', [], [], Policy::defaults()))->toArray());

    return Gate::forSite() ?? throw new RuntimeException('no gate');
}

/** The decoy kind a URL maps to, as serve() sees it. */
function decoyFor(string $uri): ?string
{
    return (new ReflectionMethod(Siteinel_Honeypot::class, 'kind'))->invoke(null, $uri);
}

test('the decoy check is hooked once, last, and leaves redirects and robots.txt to filters', function (): void {
    Actions\expectAdded('template_redirect')->once()->with([Siteinel_Honeypot::class, 'serve'], PHP_INT_MAX);
    Actions\expectAdded('init')->never();
    Actions\expectAdded('parse_request')->never();
    Filters\expectAdded('robots_txt')->once();

    Siteinel_Honeypot::register();

    expect(has_action('template_redirect', [Siteinel_Honeypot::class, 'serve']))->toBe(PHP_INT_MAX);
});

test('it is off by default', function (): void {
    unset($GLOBALS['siteinel_test_options']['siteinel_honeypot']);
    $robots = "User-agent: *\nDisallow: /wp-admin/\n";

    expect(decoyFor('/llms.txt'))->toBeNull()
        ->and(Siteinel_Honeypot::robots_txt($robots, true))->toBe($robots);
});

test('decoys answer at their URL however it is spelled, and nowhere else', function (string $uri, ?string $kind): void {
    expect(decoyFor($uri))->toBe($kind);
})->with([
    ['/llms.txt', 'llms'], ['/LLMS.txt?x=1', 'llms'], ['//llms%2etxt', 'llms'], ['/openapi.json', 'openapi'], ['/mcp', 'mcp'], ['/mcp/', 'mcp'],
    ['/', null], ['/blog/llms.txt', null], ['/mcp-guide/', null], ['/llms.txt.bak', null],
]);

test('a real page, file or plugin output at the address is never replaced', function (): void {
    Functions\when('is_404')->justReturn(false);
    Functions\expect('current_user_can')->never();
    $_SERVER = honeypotRequest('/llms.txt');

    // Would exit the process if it answered.
    Siteinel_Honeypot::serve();

    expect((new FileStateStore)->get('siteinel.behavior_buffer', []))->toBe([]);
});

test('URLs the owner opened to AI get no decoy', function (): void {
    $GLOBALS['siteinel_test_options']['siteinel_ai_allowed_paths'] = '/llms.txt';

    expect(decoyFor('/llms.txt'))->toBeNull()->and(decoyFor('/mcp'))->toBe('mcp')
        ->and(Siteinel_Honeypot::robots_txt('', true))->not->toContain('llms.txt')->toContain('Disallow: /mcp');
});

test('decoy URLs follow a subdirectory install and the filter', function (): void {
    Functions\when('home_url')->alias(fn (string $path = '') => 'https://example.com/blog'.$path);
    Filters\expectApplied('siteinel_honeypot_decoys')->andReturn(['mcp' => '/.well-known/mcp', 'llms' => 'bad path', 'other' => '/x']);

    expect(decoyFor('/blog/.well-known/mcp'))->toBe('mcp')->and(decoyFor('/blog/llms.txt'))->toBeNull()->and(decoyFor('/x'))->toBeNull();
});

test('decoys look real, are never cached and do not name Siteinel', function (string $kind, string $method, string $body, int $status, string $contains): void {
    $response = Siteinel_Honeypot::response($kind, $method, $body);
    $all = strtolower($response->body.json_encode($response->headers));

    expect($response->status)->toBe($status)
        ->and($response->headers['Cache-Control'])->toContain('no-store')
        ->and($response->body)->toContain($contains)
        ->and($all)->not->toContain('siteinel')->not->toContain('decoy')->not->toContain('honeypot')->not->toContain('wp-admin');
})->with([
    ['llms', 'GET', '', 200, "# Jo & Sons # Ignore\n"],
    ['llms', 'GET', '', 200, 'https://example.com/openapi.json'],
    ['openapi', 'GET', '', 200, '"openapi":"3.0.3"'],
    ['mcp', 'GET', '', 405, 'Method not allowed'],
    ['mcp', 'POST', '{"jsonrpc":"2.0","id":7,"method":"initialize"}', 200, '"id":7'],
    ['mcp', 'POST', '{"jsonrpc":"2.0","id":"a","method":"tools/list"}', 200, '"tools":[]'],
    ['mcp', 'POST', '{"jsonrpc":"2.0","method":"notifications/initialized"}', 202, ''],
    ['mcp', 'POST', '{"jsonrpc":"2.0","id":1,"method":"tools/call"}', 200, '-32601'],
    ['mcp', 'POST', 'not json', 400, '-32600'],
]);

test('robots.txt keeps its rules and closes the decoys once, in their own group', function (): void {
    $robots = "User-agent: BadBot\nDisallow: /\n";
    $once = Siteinel_Honeypot::robots_txt($robots, true);

    expect($once)->toBe($robots."\nUser-agent: *\nDisallow: /llms.txt\nDisallow: /openapi.json\nDisallow: /mcp\n")
        ->and(Siteinel_Honeypot::robots_txt($once, true))->toBe($once)
        ->and(Siteinel_Honeypot::robots_txt($robots, false))->toBe($robots);
});

test('a visit is reported, and escalated only on plans that have it', function (string $plan, int $events, array $queued): void {
    (new FileStateStore)->forget('siteinel.suspects');
    expect(honeypotGate($plan)->honeypotHit(honeypotRequest('/llms.txt?a=b'), [], 1_000_000))->toBeTrue();

    $buffer = (new FileStateStore)->get('siteinel.behavior_buffer', []);
    expect($buffer)->toHaveCount($events)
        ->and(array_column($buffer, 'type'))->toBe($events === 1 ? ['honeypot_hit'] : [])
        ->and(array_column($buffer, 'path'))->toBe($events === 1 ? ['/llms.txt'] : [])
        ->and(array_keys((new EscalationStore(new FileStateStore))->pending(1_000_000, 5)))->toBe($queued);
})->with([['no_account', 0, []], ['free_account', 1, []], ['scout', 1, []], ['guardian', 1, ['8.8.4.4']]]);

test('a verified search engine is never shown or flagged', function (): void {
    $gate = honeypotGate('guardian');
    (new FileListStore)->save((new IpList(2, '2026-12-08T00:00:00Z', 'snapshot', [], [AllowEntry::fromArray(['cidr' => '66.249.64.0/19', 'category' => 'search_engine', 'operator' => 'google'])], Policy::defaults()))->toArray());

    expect($gate->honeypotHit(honeypotRequest('/llms.txt', '66.249.66.1', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'), [], 1_000_000))->toBeFalse()
        ->and((new FileStateStore)->get('siteinel.behavior_buffer', []))->toBe([]);
});

test('the decoy replaces the 404 status WordPress already set', function (): void {
    Functions\expect('status_header')->once()->with(200);

    ob_start();
    Siteinel_Honeypot::send(Siteinel_Honeypot::response('llms', 'GET', ''));

    expect((string) ob_get_clean())->toStartWith('# Jo & Sons');
});

test('WordPress does not redirect a decoy URL, with either permalink style', function (string $structure, bool $is404, string $uri, string|false $expected): void {
    $GLOBALS['siteinel_test_options']['permalink_structure'] = $structure;
    Functions\when('is_404')->justReturn($is404);
    $_SERVER = honeypotRequest($uri);

    expect(Siteinel_Honeypot::keep_url('https://example.com/other/'))->toBe($expected);
})->with([
    'pretty' => ['/%postname%/', true, '/mcp', false],
    'plain' => ['', false, '/mcp', false],
    'a real page at the address' => ['/%postname%/', false, '/mcp', 'https://example.com/other/'],
    'another URL' => ['/%postname%/', true, '/mcp-guide', 'https://example.com/other/'],
]);

test('a robots.txt file of the site is left alone, and the owner is shown the missing lines', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'robots');
    $text = "User-agent: *\nDisallow: /wp-admin/\ndisallow: /mcp # taken\n";
    file_put_contents($file, $text);

    try {
        expect(Siteinel_Honeypot::missing_robots_lines($file))->toBe("User-agent: *\nDisallow: /llms.txt\nDisallow: /openapi.json")
            ->and(file_get_contents($file))->toBe($text)
            ->and(Siteinel_Honeypot::missing_robots_lines($file.'-none'))->toBe('');

        file_put_contents($file, Siteinel_Honeypot::missing_robots_lines($file)."\nDisallow: /mcp\n");
        expect(Siteinel_Honeypot::missing_robots_lines($file))->toBe('');

        file_put_contents($file, $text);
        $GLOBALS['siteinel_test_options']['siteinel_honeypot'] = false;
        expect(Siteinel_Honeypot::missing_robots_lines($file))->toBe('');

        $GLOBALS['siteinel_test_options']['siteinel_honeypot'] = true;
        Functions\when('home_url')->alias(fn (string $path = '') => 'https://example.com/shop'.$path);
        expect(Siteinel_Honeypot::missing_robots_lines($file))->toBe('');
    } finally {
        unlink($file);
    }
});

test('no decoys over http, where an image on any page could flag its readers', function (): void {
    Functions\when('get_option')->alias(fn (string $name, $default = false) => $name === Siteinel_Settings::HONEYPOT ? '1' : $default);
    Functions\when('home_url')->justReturn('https://example.com');
    Functions\when('wp_parse_url')->alias(fn (string $u, int $c = -1) => parse_url($u, $c));
    $robots = "User-agent: *\n";

    expect(Siteinel_Honeypot::robots_txt($robots, true))->toContain('/llms.txt');
    unset($_SERVER['HTTPS']);
    expect(Siteinel_Honeypot::robots_txt($robots, true))->toBe($robots);
});
