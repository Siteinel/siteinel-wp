<?php

use Siteinel\WP\Core\Behavior\EventBuffer;
use Siteinel\WP\Core\Behavior\InMemoryCounterStore;
use Siteinel\WP\Core\Challenge\AllowToken;
use Siteinel\WP\Core\Challenge\L0Renderer;
use Siteinel\WP\Core\IpList\BlockEntry;
use Siteinel\WP\Core\IpList\IpList;
use Siteinel\WP\Core\IpList\Policy;
use Siteinel\WP\Core\State\InMemoryStateStore;
use Siteinel\WP\Gate\BehaviorRecorder;
use Siteinel\WP\Gate\Config;
use Siteinel\WP\Gate\FileListStore;
use Siteinel\WP\Gate\Gate;

const GATE_SECRET = '0123456789abcdef0123456789abcdef0123456789abcdef';

function gateList(): FileListStore
{
    $store = new FileListStore;
    $block = array_map(fn (array $e) => BlockEntry::fromArray($e), [
        ['cidr' => '203.0.113.0/24', 'confidence' => 0.99, 'category' => 'ai_crawler', 'confirmed' => true],
        ['cidr' => '198.51.100.0/24', 'confidence' => 0.80, 'category' => 'ai_crawler', 'confirmed' => false],
        ['cidr' => '192.0.2.0/24', 'confidence' => 0.45, 'category' => 'behavior', 'confirmed' => false],
    ]);
    $store->save((new IpList(7, '2026-12-08T00:00:00Z', 'snapshot', $block, [], Policy::defaults()))->toArray());

    return $store;
}

function gate(array $overrides = []): Gate
{
    return new Gate(new Config(array_merge(['site_secret' => GATE_SECRET, 'plan' => 'no_account', 'block_confirmed' => false, 'enabled' => true], $overrides)), gateList());
}

function req(string $ip, string $uri = '/pricing', string $method = 'GET'): array
{
    return ['REMOTE_ADDR' => $ip, 'REQUEST_URI' => $uri, 'REQUEST_METHOD' => $method, 'HTTP_USER_AGENT' => 'python-requests/2.31'];
}

afterAll(function (): void {
    foreach (array_merge(glob(Config::dataDir().'/*') ?: [], [Config::dataDir().'/.htaccess']) as $file) {
        @unlink($file);
    }
    @rmdir(Config::dataDir());
});

test('unlisted visitors pass straight through', function (): void {
    expect(gate()->handle(req('8.8.4.4'), [], [], 1_000_000))->toBeNull();
});

test('low and mid suspicion are allowed (tracked later), high gets the L0 challenge', function (): void {
    expect(gate()->handle(req('192.0.2.9'), [], [], 1_000_000))->toBeNull();

    $response = gate()->handle(req('198.51.100.9'), [], [], 1_000_000);
    expect($response->status)->toBe(403)
        ->and($response->headers['X-Siteinel'])->toBe('challenge')
        ->and($response->headers['Cache-Control'])->toContain('no-store')
        ->and($response->body)->toContain(L0Renderer::FIELD_TOKEN);
});

test('confirmed bots get a hard challenge unless the site opts in to 403', function (): void {
    expect(gate()->handle(req('203.0.113.5'), [], [], 1_000_000)->headers['X-Siteinel'])->toBe('challenge');

    $blocked = gate(['block_confirmed' => true])->handle(req('203.0.113.5'), [], [], 1_000_000);
    expect($blocked->status)->toBe(403)->and($blocked->headers['X-Siteinel'])->toBe('block')
        ->and($blocked->headers['Cache-Control'])->toContain('no-store')->and($blocked->headers['Vary'])->toContain('Cookie');
});

test('solving L0 sets a short-lived allow cookie that lets the visitor through', function (): void {
    $page = gate()->handle(req('198.51.100.9'), [], [], 1_000_000);
    preg_match('/name="'.L0Renderer::FIELD_TOKEN.'" value="([^"]+)"/', $page->body, $token);
    preg_match_all('/name="'.L0Renderer::FIELD_ANSWER.'" value="([^"]+)"/', $page->body, $options);

    $passed = null;
    foreach ($options[1] as $option) {
        $response = gate()->handle(req('198.51.100.9', '/pricing', 'POST'), [], [L0Renderer::FIELD_TOKEN => html_entity_decode($token[1]), L0Renderer::FIELD_ANSWER => html_entity_decode($option)], 1_005_000);
        if ($response->status === 303) {
            $passed = $response;
        }
    }

    expect($passed)->not->toBeNull()
        ->and($passed->headers['Location'])->toBe('/pricing');
    $cookie = $passed->cookies[AllowToken::COOKIE]['value'];
    expect(gate()->handle(req('198.51.100.9'), [AllowToken::COOKIE => $cookie], [], 1_010_000))->toBeNull()
        ->and(gate()->handle(req('198.51.100.10'), [AllowToken::COOKIE => $cookie], [], 1_010_000))->not->toBeNull();
});

test('a visitor who cannot see the picture gets beeps, again after a wrong count', function (): void {
    $ask = gate()->handle(req('198.51.100.9', '/pricing', 'POST'), [], [L0Renderer::FIELD_SOUND => '1'], 1_000_000);
    expect($ask->status)->toBe(403)->and($ask->body)->toContain('<audio controls')->not->toContain('not right');
    preg_match('/name="'.L0Renderer::FIELD_TOKEN.'" value="([^"]+)"/', $ask->body, $token);
    $answer = fn (string $count) => gate()->handle(req('198.51.100.9', '/pricing', 'POST'), [], [L0Renderer::FIELD_TOKEN => $token[1], L0Renderer::FIELD_ANSWER => $count, L0Renderer::FIELD_SOUND => '1'], 1_005_000);

    expect($answer('99')->body)->toContain('<audio controls')->toContain('not right');
    $right = array_filter(range(2, 7), fn (int $n): bool => $answer((string) $n)->status === 303);
    expect($right)->toHaveCount(1);
});

test('a wrong answer re-renders the challenge', function (): void {
    $response = gate()->handle(req('198.51.100.9', '/', 'POST'), [], [L0Renderer::FIELD_TOKEN => 'forged', L0Renderer::FIELD_ANSWER => 'x'], 1_000_000);

    expect($response->status)->toBe(403)->and($response->body)->toContain('not right');
});

test('wp-admin, login, cron and the push route are never gated', function (string $uri, string $method): void {
    expect(gate(['block_confirmed' => true])->handle(req('203.0.113.5', $uri, $method), [], [], 1_000_000))->toBeNull();
})->with([['/wp-admin/', 'GET'], ['/blog/wp-admin/options.php', 'GET'], ['/wp-login.php?action=lostpassword', 'GET'], ['/wp-cron.php', 'GET'], ['/wp-json/siteinel/v1/push', 'POST'], ['/blog/wp-json/siteinel/v1/push', 'POST'], ['/?rest_route=/siteinel/v1/push', 'POST']]);

test('a corrupt gate config fails open instead of fataling', function (): void {
    Config::ensureDataDir();
    file_put_contents(Config::path(), '<?php return [ broken');

    $response = Gate::fromGlobals(req('203.0.113.5'), [], [], 1_000_000);
    unlink(Config::path());

    expect($response)->toBeNull();
});

test('redirects never leave the site', function (string $uri): void {
    expect(gate()->handle(req('198.51.100.9', $uri), [], [], 1_000_000)->body)->toContain('action="/"');
})->with(['//evil.example/x', '/\\evil.example', '/a\\b', "/x\r\nLocation: //evil"]);

test('a blocked IP cannot solve its way past the 403', function (): void {
    $response = gate(['block_confirmed' => true])->handle(req('203.0.113.5', '/', 'POST'), [], [L0Renderer::FIELD_TOKEN => 'anything', L0Renderer::FIELD_ANSWER => 'x'], 1_000_000);

    expect($response->status)->toBe(403)->and($response->headers['X-Siteinel'])->toBe('block')->and($response->cookies)->toBe([]);
});

test('an L0 answer from a visitor who is not challenged is left for WordPress', function (): void {
    expect(gate()->handle(req('8.8.4.4', '/contact', 'POST'), [], [L0Renderer::FIELD_TOKEN => 'x', L0Renderer::FIELD_ANSWER => 'y'], 1_000_000))->toBeNull();
});

test('the push exemption is POST-only and covers subdirectory installs', function (): void {
    $flagged = gate(['block_confirmed' => true]);

    expect($flagged->handle(req('203.0.113.5', '/pricing?rest_route=/siteinel/v1/push'), [], [], 1_000_000))->not->toBeNull()
        ->and($flagged->handle(req('203.0.113.5', '/?rest_route=/siteinel/v1/push'), [], [], 1_000_000))->not->toBeNull()
        ->and($flagged->handle(req('203.0.113.5', '/wp-json/siteinel/v1/push'), [], [], 1_000_000))->not->toBeNull()
        ->and($flagged->handle(req('203.0.113.5', '/index.php?rest_route=/siteinel/v1/push', 'POST'), [], [], 1_000_000))->toBeNull()
        ->and($flagged->handle(req('203.0.113.5', '/blog/index.php?rest_route=/siteinel/v1/push', 'POST'), [], [], 1_000_000))->toBeNull()
        ->and($flagged->handle(req('203.0.113.5', '/blog/?rest_route=/siteinel/v1/push', 'POST'), [], [], 1_000_000))->toBeNull();
});

test('a disabled gate or missing config fails open', function (): void {
    expect(gate(['enabled' => false])->handle(req('203.0.113.5'), [], [], 1_000_000))->toBeNull();
    if (file_exists(Config::path())) {
        unlink(Config::path());
    }
    expect(Config::load())->toBeNull();
});

test('the list file is PHP-guarded, so a server that ignores .htaccess never serves it', function (): void {
    gateList();
    $raw = (string) file_get_contents((new FileListStore)->path());

    expect((new FileListStore)->path())->toEndWith('.php')
        ->and($raw)->toStartWith('<?php exit; ?>')
        ->and((string) shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg((new FileListStore)->path())))->toBe('');
});

test('reading the list never writes or deletes files', function (): void {
    gateList();
    $legacy = Config::dataDir().'/list.json';
    file_put_contents($legacy, '{"version":4');
    $before = (string) file_get_contents((new FileListStore)->path());

    expect((new FileListStore)->load()['version'])->toBe(7)
        ->and(file_exists($legacy))->toBeTrue()
        ->and((string) file_get_contents((new FileListStore)->path()))->toBe($before);

    // Without list.php the bundled baseline is used, not an old unguarded file.
    unlink((new FileListStore)->path());
    expect((new FileListStore)->load())->toBeNull()->and(file_exists($legacy))->toBeTrue();
    unlink($legacy);
});

test('a list that cannot be written is an error, not a silent success', function (): void {
    $store = new FileListStore(sys_get_temp_dir().'/siteinel-no-such-dir-'.uniqid().'/x/list.php');

    expect(fn () => $store->save(['version' => 1]))->toThrow(RuntimeException::class);
});

test('withLock serialises work and returns its result', function (): void {
    expect(Config::withLock('test', fn () => 42))->toBe(42);
});

test('config is written atomically into a protected data directory', function (): void {
    expect(Config::write(['plan' => 'scout']))->toBeTrue();

    $config = Config::load();
    expect($config->values['plan'])->toBe('scout')
        ->and(strlen($config->values['site_secret']))->toBe(64)
        ->and(file_exists(Config::dataDir().'/.htaccess'))->toBeTrue();

    Config::write(['block_confirmed' => true]);
    expect(Config::load()->values['site_secret'])->toBe($config->values['site_secret']);
});

test('an exempt name elsewhere in the URL does not open other scripts to a blocked IP', function (string $uri, string $method): void {
    $response = gate(['block_confirmed' => true])->handle(req('203.0.113.5', $uri, $method), [], [], 1_000_000);

    expect($response)->not->toBeNull()->and($response->status)->toBe(403);
})->with([
    'push query on xmlrpc' => ['/xmlrpc.php?rest_route=/siteinel/v1/push', 'POST'],
    'push query on comments' => ['/blog/wp-comments-post.php?rest_route=/siteinel/v1/push', 'POST'],
    'push route as path info' => ['/xmlrpc.php/wp-json/siteinel/v1/push', 'POST'],
    'encoded script name' => ['/xmlrpc%2ephp?rest_route=/siteinel/v1/push', 'POST'],
    'admin as path info' => ['/xmlrpc.php/wp-admin/', 'POST'],
    'login as path info' => ['/xmlrpc.php/wp-login.php', 'POST'],
    'dot segments out of admin' => ['/wp-admin/../xmlrpc.php', 'POST'],
    'encoded dot segments' => ['/wp-login.php/%2e%2e/xmlrpc.php', 'POST'],
    'front controller path info' => ['/index.php/wp-login.php', 'GET'],
    'page below a made-up admin folder' => ['/wp-admin/pricing/', 'GET'],
]);

test('every real admin, login and cron URL stays open to the owner', function (string $uri): void {
    expect(gate(['block_confirmed' => true])->handle(req('203.0.113.5', $uri), [], [], 1_000_000))->toBeNull();
})->with(['/wp-admin', '/wp-admin/', '/wp-admin/index.php', '/wp-admin/network/', '/wp-admin/network/sites.php', '/wp-admin/user/', '/blog/wp-admin/', '/wp-login.php', '/blog/wp-login.php', '//wp-login.php', '/wp-cron.php?doing_wp_cron=1']);

test('a push URL that WordPress would answer with another route is not exempt', function (string $uri, array $post): void {
    expect(gate(['block_confirmed' => true])->handle(req('203.0.113.5', $uri, 'POST'), [], $post, 1_000_000)?->status)->toBe(403);
})->with([
    'query overrides the path' => ['/wp-json/siteinel/v1/push?rest_route=/wp/v2/posts&_method=GET', []],
    'form field overrides the path' => ['/wp-json/siteinel/v1/push', ['rest_route' => '/wp/v2/posts']],
]);

test('App pushes reach WordPress on every permalink style', function (string $uri): void {
    expect(gate(['block_confirmed' => true])->handle(req('203.0.113.5', $uri, 'POST') + ['SCRIPT_FILENAME' => '/srv/www/index.php'], [], [], 1_000_000))->toBeNull();
})->with(['/wp-json/siteinel/v1/push', '/wp-json/siteinel/v1/push/', '/blog/wp-json/siteinel/v1/push', '/index.php/wp-json/siteinel/v1/push', '/?rest_route=/siteinel/v1/push', '/blog/index.php?rest_route=%2Fsiteinel%2Fv1%2Fpush']);

test('an owner URL served by the front page script is site content, not admin', function (string $uri, string $script, bool $open): void {
    $response = gate(['block_confirmed' => true])->handle(req('203.0.113.5', $uri) + ['SCRIPT_FILENAME' => $script], [], [], 1_000_000);

    expect($response === null)->toBe($open);
})->with([
    ['/pricing/wp-login.php?p=5', '/srv/www/index.php', false],
    ['/wp-admin/nothing.php?p=5', '/srv/www/index.php', false],
    ['/wp-admin/', '/srv/www/wp-admin/index.php', true],
    ['/wp-admin/network/', 'C:\\www\\wp-admin\\network\\index.php', true],
    ['/wp-login.php', '/srv/www/wp-login.php', true],
]);

test('every HTTP method is checked on public URLs', function (string $method): void {
    foreach (['/', '/wp-json/wp/v2/posts', '/?rest_route=/wp/v2/posts', '/xmlrpc.php', '/wp-comments-post.php'] as $uri) {
        expect(gate(['block_confirmed' => true])->handle(req('203.0.113.5', $uri, $method), [], [], 1_000_000)?->status)->toBe(403, $method.' '.$uri);
    }
})->with(['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'TRACE', 'PROPFIND', 'QUERY', 'post', 'ANYTHING', '']);

test('admin-ajax and admin-post are gated for logged-out visitors, with any method', function (string $uri, string $method): void {
    $login = ['wordpress_logged_in_abc' => 'owner|1|x|y'];

    expect(gate(['block_confirmed' => true])->handle(req('203.0.113.5', $uri, $method), [], [], 1_000_000)?->status)->toBe(403)
        ->and(gate(['block_confirmed' => true])->handle(req('203.0.113.5', $uri, $method), $login, [], 1_000_000))->toBeNull()
        ->and(gate()->handle(req('8.8.8.8', $uri, $method), [], [], 1_000_000))->toBeNull();
})->with(['/wp-admin/admin-ajax.php?action=x', '/blog/wp-admin/admin-post.php'])->with(['GET', 'POST', 'PUT']);

test('a made-up login cookie does not open admin-ajax once WordPress has checked it', function (): void {
    Config::write(['block_confirmed' => true]);
    $server = ['REMOTE_ADDR' => '8.8.8.8', 'REQUEST_URI' => '/wp-admin/admin-ajax.php?action=posts', 'REQUEST_METHOD' => 'POST', 'HTTP_USER_AGENT' => 'GPTBot/1.2'];
    $login = ['wordpress_logged_in_abc' => 'fake'];

    expect(Siteinel_Ajax_Guard::judge($server, $login, [])?->status)->toBe(403)
        ->and(Siteinel_Ajax_Guard::judge(['HTTP_USER_AGENT' => 'Mozilla/5.0 Firefox/145.0'] + $server, $login, []))->toBeNull()
        ->and(Siteinel_Ajax_Guard::judge(['REQUEST_URI' => '/wp-admin/index.php'] + $server, $login, []))->toBeNull()
        ->and(Siteinel_Ajax_Guard::judge($server, [], []))->toBeNull();

    Brain\Monkey\Functions\expect('is_user_logged_in')->once()->andReturn(true);
    Siteinel_Ajax_Guard::enforce();
});

test('a refusal by the list is reported once an hour, and only then', function (): void {
    $state = new InMemoryStateStore;
    $counters = new InMemoryCounterStore;
    $make = fn (array $config = [], bool $reports = true): Gate => new Gate(new Config(array_merge(['site_secret' => GATE_SECRET, 'plan' => 'free_account', 'block_confirmed' => true, 'enabled' => true, 'behavior_check' => false], $config)), gateList(), new BehaviorRecorder($state, $counters, true, $reports));
    $visit = fn (Gate $gate, string $ip, int $at) => $gate->handle(req($ip, '/pricing?token=1'), [], [], $at * 1000);

    foreach ([1000, 1001, 5000] as $at) {
        expect($visit($make(), '203.0.113.5', $at)->headers['X-Siteinel'])->toBe('block');
    }
    $visit($make(['block_confirmed' => false]), '203.0.113.6', 5001); // A captcha, not a refusal.
    $visit($make([], false), '203.0.113.7', 5002); // Without an account.

    $events = array_filter((new EventBuffer($state, 60))->drain(5003), fn (array $e): bool => $e['type'] === 'list_block');
    expect(array_values(array_map(fn (array $e): array => [$e['ip'], $e['path']], $events)))->toBe([['203.0.113.5', '/pricing'], ['203.0.113.5', '/pricing']]);
});
