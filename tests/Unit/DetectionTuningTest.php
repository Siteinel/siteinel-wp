<?php

use Siteinel\WP\Core\Behavior\Detection;
use Siteinel\WP\Core\IpList\IpList;
use Siteinel\WP\Core\IpList\Policy;
use Siteinel\WP\Gate\BehaviorRecorder;
use Siteinel\WP\Gate\Config;
use Siteinel\WP\Gate\EscalationStore;
use Siteinel\WP\Gate\FileCounterStore;
use Siteinel\WP\Gate\FileListStore;
use Siteinel\WP\Gate\FileStateStore;
use Siteinel\WP\Gate\Gate;
use Siteinel\WP\Gate\Suspects;

beforeEach(function (): void {
    if (file_exists((new FileStateStore)->path())) {
        unlink((new FileStateStore)->path());
    }
    array_map('unlink', glob((new FileCounterStore)->dir().'/*.php') ?: []);
    $this->listPath = sys_get_temp_dir().'/siteinel-tuned-list-'.getmypid().'.php';
});

afterEach(fn () => is_file($this->listPath) && unlink($this->listPath));

/** A browser that sends no language: one sign, worth 2 of 3 points as built in. */
$odd = ['REMOTE_ADDR' => '8.8.4.4', 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/', 'HTTPS' => 'on', 'HTTP_HOST' => 'example.com', 'HTTP_SEC_FETCH_MODE' => 'navigate',
    'HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36'];

test('the values delivered with the list decide, and the built-in ones without them', function (?Detection $detection, bool $challenged) use ($odd): void {
    $store = new FileListStore($this->listPath);
    $store->save((new IpList(5, '2026-12-18T00:00:00Z', 'full', [], [], new Policy(3, 0.4, 0.7, 0.95, $detection)))->toArray());
    $state = new FileStateStore;
    $gate = new Gate(new Config(['site_secret' => str_repeat('k', 64), 'plan' => 'scout', 'block_confirmed' => false, 'enabled' => true]), $store, BehaviorRecorder::forPlan('scout'), new EscalationStore($state), null, new Suspects($state));

    expect($gate->handle($odd, [], [], 1_000_000_000))->toBeNull();
    expect($gate->handle($odd, [], [], 1_000_001_000)?->status)->toBe($challenged ? 403 : null);
})->with([
    'built in' => [null, false],
    'stricter' => [new Detection(['header_mismatch' => 3] + Detection::POINTS), true],
]);

test('the list bundled with the plugin never holds the detection values of the App', function (): void {
    $target = sys_get_temp_dir().'/siteinel-baseline-'.getmypid().'.json';
    $source = $target.'.in';
    file_put_contents($source, json_encode((new IpList(5, '2026-12-18T00:00:00Z', 'full', [], [], new Policy(3, 0.4, 0.7, 0.95, new Detection(threshold: 4))))->toArray()));
    exec('SITEINEL_BASELINE_TARGET='.escapeshellarg($target).' php '.escapeshellarg(dirname(__DIR__, 2).'/bin/build-baseline.php').' '.escapeshellarg($source).' 2>&1', $out, $code);
    $built = json_decode((string) file_get_contents($target), true);
    unlink($target);
    unlink($source);

    expect($code)->toBe(0)->and($built['policy'])->toHaveKey('cutoffs')->not->toHaveKey('detection')
        ->and(json_decode((string) file_get_contents(dirname(__DIR__, 2).'/data/baseline-list.json'), true)['policy'])->not->toHaveKey('detection');
});
