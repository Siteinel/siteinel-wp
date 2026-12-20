<?php

use Siteinel\WP\Core\IpList\IpList;
use Siteinel\WP\Gate\Config;
use Siteinel\WP\Gate\FileListStore;
use Siteinel\WP\Gate\Gate;

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/siteinel-baseline-'.uniqid();
    mkdir($this->dir);
    $this->baseline = $this->dir.'/baseline.json';
    file_put_contents($this->baseline, json_encode([
        'version' => 3, 'generated_at' => '2026-12-01T00:00:00Z', 'scope' => 'snapshot',
        'block' => [['cidr' => '198.51.100.0/24', 'confidence' => 0.8, 'category' => 'ai_crawler', 'confirmed' => false]],
        'allow' => [],
    ]));
});

afterEach(function (): void {
    array_map('unlink', glob($this->dir.'/*') ?: []);
    rmdir($this->dir);
});

test('the plugin ships a usable starting list, so a site without an account is protected by IP too', function (): void {
    $list = IpList::fromArray(json_decode((string) file_get_contents(FileListStore::bundledBaseline()), true));

    // Fails CI, and so a release, when the list was reset with build-baseline.php --empty.
    expect($list)->not->toBeNull()
        ->and($list->scope)->toBe('snapshot')
        ->and($list->blockCount())->toBeGreaterThanOrEqual(25)
        ->and($list->allowCount())->toBeGreaterThan(0)
        ->and($list->aiAgents)->toContain('GPTBot', 'ClaudeBot', 'PerplexityBot', 'DeepSeekBot', 'GrokBot', 'MistralAI-User', 'KimiBot')
        ->and(preg_grep('/meta|google|amazon|bytespider/i', $list->aiAgents))->toBe([])
        ->and($list->matchAllow('66.249.66.1')?->operator)->toBe('google')
        ->and($list->matchBlock('66.249.66.1'))->toBeNull();
});

test('a new install challenges a listed AI crawler before it ever connects', function (): void {
    $store = new FileListStore($this->dir.'/list.json', FileListStore::bundledBaseline());
    $listed = explode('/', (string) $store->load()['block'][0]['cidr'])[0];
    $gate = new Gate(new Config(['site_secret' => str_repeat('a', 64), 'plan' => 'no_account', 'block_confirmed' => false, 'enabled' => true]), $store);

    expect($gate->handle(['REMOTE_ADDR' => $listed, 'REQUEST_URI' => '/', 'REQUEST_METHOD' => 'GET', 'HTTP_USER_AGENT' => 'Mozilla/5.0'], [], [], 1_000_000)?->headers['X-Siteinel'])->toBe('challenge');
});

test('a never-connected, offline site enforces from the bundled baseline', function (): void {
    $store = new FileListStore($this->dir.'/list.json', $this->baseline);
    $gate = new Gate(new Config(['site_secret' => str_repeat('a', 64), 'plan' => 'no_account', 'block_confirmed' => false, 'enabled' => true]), $store);

    $response = $gate->handle(['REMOTE_ADDR' => '198.51.100.7', 'REQUEST_URI' => '/', 'REQUEST_METHOD' => 'GET'], [], [], 1_000_000);

    expect($response?->headers['X-Siteinel'])->toBe('challenge');
});

test('an App-delivered list replaces the baseline and the bundled file is never written', function (): void {
    $store = new FileListStore($this->dir.'/list.json', $this->baseline);
    expect($store->load()['version'])->toBe(3);

    $store->save(['version' => 9, 'generated_at' => '2026-12-08T00:00:00Z', 'scope' => 'top_n', 'block' => [], 'allow' => []]);

    expect($store->load()['version'])->toBe(9)
        ->and(json_decode((string) file_get_contents($this->baseline), true)['version'])->toBe(3);
});

test('the release script builds the baseline from a full App snapshot and rejects deltas', function (): void {
    $snapshot = $this->dir.'/snapshot.json';
    $bundled = FileListStore::bundledBaseline();
    $original = (string) file_get_contents($bundled);

    file_put_contents($snapshot, json_encode(['version' => 12, 'generated_at' => '2026-12-08T00:00:00Z', 'scope' => 'top_n', 'block' => [['cidr' => '203.0.113.0/24', 'confidence' => 0.99, 'category' => 'ai_crawler', 'confirmed' => true]], 'allow' => []]));
    exec('php '.escapeshellarg(dirname(__DIR__, 2).'/bin/build-baseline.php').' '.escapeshellarg($snapshot).' 2>&1', $out, $code);
    $built = json_decode((string) file_get_contents($bundled), true);
    file_put_contents($bundled, $original);

    expect($code)->toBe(0)->and($built['version'])->toBe(12)->and($built['scope'])->toBe('snapshot')->and($built['block'])->toHaveCount(1);

    file_put_contents($snapshot, json_encode(['version' => 13, 'base_version' => 12, 'delta' => true, 'generated_at' => '2026-12-08T00:00:00Z', 'scope' => 'top_n', 'block' => [], 'remove' => []]));
    exec('php '.escapeshellarg(dirname(__DIR__, 2).'/bin/build-baseline.php').' '.escapeshellarg($snapshot).' 2>&1', $out2, $code2);
    expect($code2)->toBe(1)->and((string) file_get_contents($bundled))->toBe($original);
});

test('the release script fails loudly when it cannot write the baseline', function (): void {
    mkdir($this->dir.'/target-is-a-dir');
    exec('SITEINEL_BASELINE_TARGET='.escapeshellarg($this->dir.'/target-is-a-dir').' php '.escapeshellarg(dirname(__DIR__, 2).'/bin/build-baseline.php').' --empty 2>&1', $out, $code);
    rmdir($this->dir.'/target-is-a-dir');

    expect($code)->toBe(1)->and(implode("\n", $out))->toContain('Could not write')
        ->and(glob($this->dir.'/*.tmp'))->toBe([]);
});

test('connecting refreshes the gate config with the new plan', function (): void {
    Brain\Monkey\Functions\when('get_option')->alias(fn (string $name, $default = false) => $name === 'siteinel_plan' ? 'guardian' : $default);
    Brain\Monkey\Actions\expectAdded('siteinel_connected')->once();

    Siteinel_Gate_Sync::register();
    Siteinel_Gate_Sync::sync();

    expect(Config::load()->values['plan'])->toBe('guardian');
});
