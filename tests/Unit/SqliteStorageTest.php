<?php

use Brain\Monkey\Functions;
use Siteinel\WP\Core\IpList\IpList;
use Siteinel\WP\Gate\Config;
use Siteinel\WP\Gate\Database;
use Siteinel\WP\Gate\FileCounterStore;
use Siteinel\WP\Gate\FileListStore;
use Siteinel\WP\Gate\FileStateStore;
use Siteinel\WP\Gate\Gate;
use Siteinel\WP\Gate\SqliteCounterStore;
use Siteinel\WP\Gate\SqliteListStore;
use Siteinel\WP\Gate\SqliteStateStore;
use Siteinel\WP\Gate\Storage;

function wipeSiteinelData(): void
{
    Database::close();
    foreach (['siteinel-*.sqlite*', 'config.php', 'list.php', 'state.php', 'counters/*.php'] as $pattern) {
        array_map('unlink', glob(Config::dataDir().'/'.$pattern) ?: []);
    }
}

beforeEach(function (): void {
    wipeSiteinelData();
    $this->wpOptions = ['siteinel_plan' => 'guardian', 'siteinel_connected' => true];
    Functions\when('get_option')->alias(fn (string $name, $default = false) => $this->wpOptions[$name] ?? $default);
    $this->pulls = 0;
    Functions\when('wp_next_scheduled')->justReturn(false);
    Functions\when('wp_schedule_single_event')->alias(function (): bool {
        $this->pulls++;

        return true;
    });
});

afterEach(fn () => wipeSiteinelData());

/** @return array<string, mixed> */
function storedList(int $version = 5): array
{
    $block = fn (string $cidr, float $confidence = 0.99): array => ['cidr' => $cidr, 'confidence' => $confidence, 'category' => 'ai_crawler', 'confirmed' => $confidence >= 0.95];

    return IpList::fromArray([
        'version' => $version, 'generated_at' => '2026-12-15T00:00:00Z', 'scope' => 'full',
        'block' => [$block('203.0.113.0/24', 0.7), $block('203.0.113.64/26'), $block('198.51.100.7/32'), $block('2001:db8::/32'), $block('10.0.0.0/8', 0.5)],
        'allow' => [['cidr' => '66.249.64.0/19', 'category' => 'search_engine', 'operator' => 'google']],
        'ai_agents' => ['NewAgentBot', 'OtherBot'],
    ])->toArray();
}

function blockedBy(?IpList $list, string $ip): array
{
    return [$list?->matchBlock($ip)?->toArray(), $list?->matchAllow($ip)?->toArray(), $list?->version, $list?->policy->toArray()];
}

test('setup creates the database under a name nobody can guess', function (): void {
    Siteinel_Gate_Sync::ensure();

    $secret = Config::load()->values['site_secret'];
    expect(Config::load()->values['storage'])->toBe('sqlite')
        ->and(Storage::ipList())->toBeInstanceOf(SqliteListStore::class)
        ->and(Storage::state())->toBeInstanceOf(SqliteStateStore::class)
        ->and(Storage::counters())->toBeInstanceOf(SqliteCounterStore::class)
        ->and(basename(Database::path()))->toMatch('/^siteinel-[0-9a-f]{32}\.sqlite$/')->not->toContain(substr($secret, 0, 12))
        ->and(file_exists((new FileListStore)->path()))->toBeFalse();
});

test('a lookup gives the same answer as the whole list, for IPv4 and IPv6', function (string $ip): void {
    Siteinel_Gate_Sync::ensure();
    Storage::ipList()->save(storedList());
    $store = Storage::ipList();
    $one = $store->forIp($ip);

    expect(blockedBy($one, $ip))->toBe(blockedBy(IpList::fromArray(storedList()), $ip))
        ->and(blockedBy(IpList::fromArray($store->load()), $ip))->toBe(blockedBy($one, $ip))
        ->and($one->aiAgents)->toBe(['NewAgentBot', 'OtherBot']);
})->with(['203.0.113.1', '203.0.113.70', '198.51.100.7', '198.51.100.8', '10.200.3.4', '2001:db8:1::5', '2001:db9::1', '66.249.66.1', '::ffff:203.0.113.70', '0.0.0.0', 'not-an-ip']);

test('the gate enforces the list, agent names and search-engine ranges from the database', function (): void {
    $this->wpOptions['siteinel_block_confirmed'] = '1';
    Siteinel_Gate_Sync::ensure();
    Siteinel_Gate_Sync::sync();
    Storage::ipList()->save(storedList());
    $ask = fn (string $ip, string $ua = 'Mozilla/5.0'): ?int => Gate::fromGlobals(['REMOTE_ADDR' => $ip, 'REQUEST_URI' => '/', 'REQUEST_METHOD' => 'GET', 'HTTP_USER_AGENT' => $ua], [], [], 1_000_000_000)?->status;

    expect($ask('198.51.100.7'))->toBe(403)
        ->and($ask('8.8.8.8'))->toBeNull()
        ->and($ask('8.8.8.8', 'NewAgentBot/2.0'))->toBe(403)
        ->and($ask('66.249.66.1', 'Googlebot/2.1'))->toBeNull();
});

test('data kept in files moves into the database once, and the files go', function (): void {
    Config::write(['plan' => 'guardian']);
    (new FileListStore)->save(storedList(7));
    (new FileStateStore)->set('siteinel.behavior_buffer', [['type' => 'honeypot_hit']]);
    (new FileCounterStore)->hit('203.0.113.1', 'b', 60, 1000);

    Siteinel_Gate_Sync::ensure();

    expect(Storage::ipList()->load()['version'])->toBe(7)
        ->and(Storage::state()->get('siteinel.behavior_buffer'))->toBe([['type' => 'honeypot_hit']])
        ->and(file_exists((new FileListStore)->path()))->toBeFalse()
        ->and(file_exists((new FileStateStore)->path()))->toBeFalse()
        ->and(is_dir((new FileCounterStore)->dir()))->toBeFalse()
        ->and($this->pulls)->toBe(0);
});

test('a missing or damaged database is rebuilt and the list fetched again', function (string $damage): void {
    Siteinel_Gate_Sync::ensure();
    Storage::ipList()->save(storedList());
    $secret = Config::load()->values['site_secret'];
    $this->pulls = 0;
    Database::close();
    array_map('unlink', glob(Database::path().'-*') ?: []);
    $damage === 'deleted' ? unlink(Database::path()) : file_put_contents(Database::path(), str_repeat('not a database ', 500));

    expect(Gate::fromGlobals(['REMOTE_ADDR' => '8.8.8.8', 'REQUEST_URI' => '/', 'HTTP_USER_AGENT' => 'GPTBot/1.2'], [], [], 1_000_000_000)?->status)->toBe(403);
    Siteinel_Gate_Sync::ensure();

    expect(Storage::ipList())->toBeInstanceOf(SqliteListStore::class)
        ->and(Storage::ipList()->load())->toBeNull()
        ->and($this->pulls)->toBe(1)
        ->and(Config::load()->values['site_secret'])->toBe($secret);
})->with(['deleted', 'damaged']);

test('a list that cannot be saved leaves the previous one in place', function (): void {
    Siteinel_Gate_Sync::ensure();
    $store = Storage::ipList();
    $store->save(storedList(5));
    $bad = storedList(6);
    $bad['block'][] = ['cidr' => 'nonsense'];

    expect(fn () => $store->save($bad))->toThrow(RuntimeException::class, 'siteinel_list_not_saved')
        ->and($store->load()['version'])->toBe(5)
        ->and($store->forIp('198.51.100.7')->matchBlock('198.51.100.7'))->not->toBeNull();
});

test('the gate uses the bundled list until the App delivers one, and the updater never sees it', function (): void {
    Siteinel_Gate_Sync::ensure();

    expect(Storage::ipList()->load())->toBeNull()
        ->and(Storage::ipList(baseline: true)->load())->toBe((new FileListStore(FileListStore::bundledBaseline()))->load())
        ->and(Storage::ipList(baseline: true)->forIp('8.8.8.8'))->not->toBeNull();
});

test('state and counters behave like the file versions', function (): void {
    Siteinel_Gate_Sync::ensure();
    $state = Storage::state();
    $state->set('a.b', ['x' => 1, 'bad' => "\xFF"]);
    expect($state->get('a.b')['x'])->toBe(1)->and($state->get('none', 'd'))->toBe('d');
    $state->forget('a.b');
    expect($state->get('a.b'))->toBeNull();

    $run = fn ($store): array => [$store->hit('1.2.3.4', 'b', 10, 100), $store->hit('1.2.3.4', 'b', 10, 105), $store->hit('1.2.3.4', 'b', 10, 112), $store->hit('5.6.7.8', 'b', 10, 112),
        $store->distinct('1.2.3.4', 'p', '/a', 10, 112), $store->distinct('1.2.3.4', 'p', '/a', 10, 113), $store->distinct('1.2.3.4', 'p', '/b', 10, 113)];
    expect($run(Storage::counters()))->toBe($run(new FileCounterStore))->toBe([1, 2, 2, 1, 1, 1, 2])
        ->and(Storage::counters()->prune(113 + 3600))->toBe(1)
        ->and(Storage::counters()->prune(113 + 3601))->toBe(1);
});

// A hit that has to wait longer than a visitor should returns 0 and is not counted, so it is tried again
// here. What must never happen is that one request overwrites the count of another.
test('requests running at the same time lose no counts', function (): void {
    Siteinel_Gate_Sync::ensure();
    $script = Config::dataDir().'/parallel.php';
    file_put_contents($script, '<?php define("ABSPATH", "/"); define("SITEINEL_DATA_DIR", '.var_export(Config::dataDir(), true).'); require '.var_export(dirname(__DIR__, 2).'/includes/class-siteinel-autoloader.php', true).'; Siteinel_Autoloader::register('.var_export(dirname(__DIR__, 2).'/lib/siteinel-core', true).'); for ($i = 0; $i < 20; $i++) { for ($try = 0; $try < 100 && Siteinel\WP\Gate\Storage::counters()->hit("1.2.3.4", "b", 60, 1000) === 0; $try++); }');
    $jobs = array_map(fn () => popen(escapeshellarg(PHP_BINARY).' '.escapeshellarg($script).' 2>&1', 'r'), range(1, 5));
    $output = implode('', array_map(fn ($job): string => (string) stream_get_contents($job), $jobs));
    array_map('pclose', $jobs);
    unlink($script);

    expect(str_replace('Warning: Module "herd" is already loaded in Unknown on line 0', '', trim($output)))->toBe('')
        ->and(Storage::counters()->hit('1.2.3.4', 'b', 60, 1000))->toBe(101);
});

test('a server without SQLite keeps using files, and is not asked again on every request', function (): void {
    $script = Config::dataDir().'/nosqlite.php';
    Config::write(['plan' => 'guardian']);
    file_put_contents($script, '<?php define("ABSPATH", "/"); define("SITEINEL_STORAGE", "files"); define("SITEINEL_DATA_DIR", '.var_export(Config::dataDir(), true).'); require '.var_export(dirname(__DIR__, 2).'/includes/class-siteinel-autoloader.php', true).'; Siteinel_Autoloader::register('.var_export(dirname(__DIR__, 2).'/lib/siteinel-core', true).'); use Siteinel\WP\Gate\{Config, Storage}; Storage::setUp("1"); echo json_encode([get_class(Storage::ipList()), get_class(Storage::counters()), Config::load()->values["storage"], Storage::needsSetup(Config::load(), "1"), glob(Config::dataDir()."/*.sqlite")]);');
    $job = popen(escapeshellarg(PHP_BINARY).' '.escapeshellarg($script).' 2>/dev/null', 'r');
    $out = (string) stream_get_contents($job);
    pclose($job);
    unlink($script);

    expect(json_decode(substr($out, (int) strpos($out, '[')), true))->toBe([FileListStore::class, FileCounterStore::class, 'files', false, []]);
});
