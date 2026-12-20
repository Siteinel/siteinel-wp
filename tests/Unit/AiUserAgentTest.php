<?php

use Brain\Monkey\Functions;
use Siteinel\WP\Core\Behavior\CounterStore;
use Siteinel\WP\Core\Behavior\EventBuffer;
use Siteinel\WP\Core\Behavior\InMemoryCounterStore;
use Siteinel\WP\Core\State\InMemoryStateStore;
use Siteinel\WP\Gate\BehaviorRecorder;
use Siteinel\WP\Gate\Config;
use Siteinel\WP\Gate\FileListStore;
use Siteinel\WP\Gate\Gate;

function aiGateResponse(string $uri, ?array $paths, string $userAgent = 'Mozilla/5.0 (compatible; GPTBot/1.2)')
{
    $values = ['site_secret' => str_repeat('a', 64), 'plan' => 'no_account', 'block_confirmed' => false, 'enabled' => true];
    if ($paths !== null) {
        $values['ai_disallowed_paths'] = $paths;
    }
    $gate = new Gate(new Config($values), new FileListStore(sys_get_temp_dir().'/siteinel-no-list.php'));

    return $gate->handle(['REMOTE_ADDR' => '8.8.4.4', 'REQUEST_URI' => $uri, 'REQUEST_METHOD' => 'GET', 'HTTP_USER_AGENT' => $userAgent], [], [], 1_000_000);
}

test('a declared AI bot on an unlisted IP gets an uncacheable 403 on a closed URL', function (): void {
    $response = aiGateResponse('/members/a?x=1', ['/members/']);

    expect($response->status)->toBe(403)
        ->and($response->headers['X-Siteinel'])->toBe('block')
        ->and($response->headers['Cache-Control'])->toContain('no-store')
        ->and($response->headers['Vary'])->toContain('User-Agent');
});

test('open URLs, an empty rule list, browsers and robots.txt are not blocked', function (): void {
    expect(aiGateResponse('/blog/', ['/members/']))->toBeNull()
        ->and(aiGateResponse('/blog/', []))->toBeNull()
        ->and(aiGateResponse('/members/', ['/'], 'Mozilla/5.0 Firefox/145.0'))->toBeNull()
        ->and(aiGateResponse('/robots.txt', ['/']))->toBeNull()
        ->and(aiGateResponse('/robots.txt?rest_route=/wp/v2/posts', ['/'])?->status)->toBe(403);
});

test('the whole site is closed to AI bots until the owner says otherwise', function (): void {
    expect(aiGateResponse('/anything', null)->status)->toBe(403);

    Functions\when('get_option')->alias(fn (string $name, $default = false) => $default);
    expect(Siteinel_Settings::ai_disallowed_paths())->toBe(['/']);
});

test('the setting is cleaned up and an empty value reaches the gate as off', function (): void {
    expect(Siteinel_Settings::sanitize_path_rules(" /a/ \r\n\r\nmembers\n*.pdf$\n/a/"))->toBe("/a/\n/members\n*.pdf$")
        ->and(Siteinel_Settings::sanitize_path_rules(['x']))->toBe('');

    Functions\when('get_option')->alias(fn (string $name, $default = false) => $name === Siteinel_Settings::AI_DISALLOWED_PATHS ? '' : $default);
    Siteinel_Gate_Sync::sync();
    expect(Config::load()->values['ai_disallowed_paths'])->toBe([]);
});

test('closed URLs reach the gate config', function (): void {
    Functions\when('get_option')->alias(fn (string $name, $default = false) => $name === Siteinel_Settings::AI_DISALLOWED_PATHS ? "/members/\n/docs/" : $default);
    Siteinel_Gate_Sync::sync();

    expect(Config::load()->values['ai_disallowed_paths'])->toBe(['/members/', '/docs/']);
});

test('allowed URLs are exceptions, for the user agent and for listed AI ranges', function (): void {
    $store = new FileListStore(sys_get_temp_dir().'/siteinel-ai-list-'.getmypid().'.php');
    $row = ['confidence' => 0.99, 'confirmed' => true];
    Config::writeData($store->path(), ['version' => 2, 'generated_at' => 'now', 'scope' => 'full', 'ai_agents' => ['NewAiBot'], 'block' => [
        ['cidr' => '203.0.113.0/24', 'category' => 'ai_crawler'] + $row,
        ['cidr' => '198.51.100.0/24', 'category' => 'behavior'] + $row,
    ]]);
    $gate = new Gate(new Config(['site_secret' => str_repeat('a', 64), 'plan' => 'no_account', 'block_confirmed' => true, 'enabled' => true, 'ai_disallowed_paths' => ['/'], 'ai_allowed_paths' => ['/blog/']]), $store);
    $call = fn (string $ip, string $uri, string $ua) => $gate->handle(['REMOTE_ADDR' => $ip, 'REQUEST_URI' => $uri, 'HTTP_USER_AGENT' => $ua], [], [], 1_000_000);

    expect($call('203.0.113.5', '/blog/a', 'GPTBot/1.2'))->toBeNull()
        ->and($call('203.0.113.5', '/pricing', 'GPTBot/1.2')->status)->toBe(403)
        ->and($call('198.51.100.5', '/blog/a', 'GPTBot/1.2')->status)->toBe(403)
        ->and($call('8.8.4.4', '/pricing', 'NewAiBot/1.0')->status)->toBe(403);
    unlink($store->path());
});

test('allowed URLs reach the gate config and default to none', function (): void {
    Functions\when('get_option')->alias(fn (string $name, $default = false) => $default);
    expect(Siteinel_Settings::ai_allowed_paths())->toBe([]);

    Functions\when('get_option')->alias(fn (string $name, $default = false) => $name === Siteinel_Settings::AI_ALLOWED_PATHS ? "blog/\n/api/docs" : $default);
    Siteinel_Gate_Sync::sync();
    expect(Config::load()->values['ai_allowed_paths'])->toBe(['/blog/', '/api/docs']);
});

test('an agent that looks like Chrome but signs as ChatGPT is refused', function (): void {
    $server = ['REMOTE_ADDR' => '8.8.8.8', 'REQUEST_URI' => '/', 'HTTP_USER_AGENT' => 'Mozilla/5.0 Chrome/143.0.0.0 Safari/537.36', 'HTTP_SIGNATURE_AGENT' => '"https://chatgpt.com"'];

    expect(gate()->handle($server, [], [], 1_000_000)?->status)->toBe(403)
        ->and(gate()->handle(array_diff_key($server, ['HTTP_SIGNATURE_AGENT' => 1]), [], [], 1_000_000))->toBeNull();
});

function reportingGate(CounterStore $counters, InMemoryStateStore $state, bool $reports = true): Gate
{
    return new Gate(new Config(['site_secret' => str_repeat('a', 64), 'plan' => 'free_account', 'block_confirmed' => false, 'enabled' => true]), new FileListStore(sys_get_temp_dir().'/siteinel-no-list.php'), new BehaviorRecorder($state, $counters, true, $reports));
}

test('a refused AI agent is reported once an hour per address and name', function (): void {
    $state = new InMemoryStateStore;
    $gate = reportingGate(new InMemoryCounterStore, $state);
    $visit = fn (string $ip, string $ua, int $at) => $gate->handle(['REMOTE_ADDR' => $ip, 'REQUEST_URI' => '/a?secret=1', 'HTTP_USER_AGENT' => $ua], [], [], $at * 1000);

    foreach ([1000, 1001, 1002] as $at) {
        expect($visit('8.8.4.4', 'GPTBot/1.2', $at)->status)->toBe(403);
    }
    $visit('8.8.4.4', 'ClaudeBot/1.0', 1003);
    $visit('8.8.8.8', 'GPTBot/1.2', 1004);
    $visit('8.8.4.4', 'GPTBot/1.2', 5000);

    $events = (new EventBuffer($state, 60))->drain(5001);
    expect(array_map(fn (array $e): array => [$e['type'], $e['ip'], $e['user_agent'], $e['path']], $events))->toBe([
        ['ai_agent', '8.8.4.4', 'GPTBot/1.2', '/a'],
        ['ai_agent', '8.8.4.4', 'ClaudeBot/1.0', '/a'],
        ['ai_agent', '8.8.8.8', 'GPTBot/1.2', '/a'],
        ['ai_agent', '8.8.4.4', 'GPTBot/1.2', '/a'],
    ]);
});

test('without an account nothing is kept, and a failing counter never lets the agent in', function (): void {
    $state = new InMemoryStateStore;
    $server = ['REMOTE_ADDR' => '8.8.4.4', 'REQUEST_URI' => '/', 'HTTP_USER_AGENT' => 'GPTBot/1.2'];
    reportingGate(new InMemoryCounterStore, $state, false)->handle($server, [], [], 1_000_000);
    expect((new EventBuffer($state, 60))->drain(1001))->toBe([]);

    $broken = Mockery::mock(CounterStore::class);
    $broken->shouldReceive('hit')->andThrow(new RuntimeException('disk full'));
    expect(reportingGate($broken, $state)->handle($server, [], [], 1_000_000)->status)->toBe(403);
});

test('a captcha answer counts as the first one while the counters are busy', function (): void {
    $busy = Mockery::mock(CounterStore::class);
    $busy->shouldReceive('hit')->andReturn(0);

    expect((new BehaviorRecorder(new InMemoryStateStore, $busy, false))->isFirstAnswer('8.8.4.4', 'token', 1000))->toBeTrue();
});

test('no HTTP method or query string opens a closed site', function (string $method, string $uri, array $post): void {
    $gate = fn (array $open): Gate => new Gate(new Config(['site_secret' => str_repeat('a', 64), 'plan' => 'no_account', 'block_confirmed' => false, 'enabled' => true, 'ai_disallowed_paths' => ['/'], 'ai_allowed_paths' => $open]), new FileListStore(sys_get_temp_dir().'/siteinel-no-list.php'));
    $server = ['REMOTE_ADDR' => '8.8.4.4', 'REQUEST_URI' => $uri, 'REQUEST_METHOD' => $method, 'HTTP_USER_AGENT' => 'GPTBot/1.2', 'SCRIPT_FILENAME' => '/var/www/index.php'];

    expect($gate([])->handle($server, [], $post, 1_000_000)?->status)->toBe(403)
        ->and($gate(['/open/'])->handle($server, [], $post, 1_000_000)?->status)->toBe(403);
})->with(['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'PROPFIND', 'get', 'ANY'])->with([
    ['/a', []], ['/?p=1', []], ['/index.php/a', []],
    ['/open/?rest_route=/wp/v2/posts', []], ['/open/?rest.route=/wp/v2/posts', []], ['/open/?rest%5Froute=/wp/v2/posts', []], ['/open/?rest_route[]=x', []],
    ['/open/?p=1', []], ['/open/?x=1&name=secret', []], ['/open/', ['rest_route' => '/wp/v2/posts']], ['/open/', ['p' => '1']],
    ['/robots.txt?rest_route=/wp/v2/posts', []], ['/robots.txt', ['rest_route' => '/wp/v2/posts']],
    ['/?rest_route=/siteinel/v1/push#&rest_route=/wp/v2/posts', []], ['/a/wp-login.php', []],
]);

test('a REST rule covers both ways to call the REST API, and harmless parameters close nothing', function (): void {
    $rules = ['/wp-json/', '/members/'];
    foreach (['/?rest_route=/wp/v2/posts', '/shop/?rest_route=/wp/v2/posts', '/index.php/wp-json/wp/v2/posts', '/index.php/members/a'] as $uri) {
        expect(aiGateResponse($uri, $rules)?->status)->toBe(403);
    }
    foreach (['/shop/?utm_source=x', '/index.php', '/?p=1'] as $uri) {
        expect(aiGateResponse($uri, $rules))->toBeNull(); // ?p=1: judged again when WordPress knows the post.
    }
});
