<?php

use Brain\Monkey\Functions;
use Siteinel\WP\Core\Api\ApiClient;
use Siteinel\WP\Core\Api\ClientConfig;
use Siteinel\WP\Core\Api\FailureType;
use Siteinel\WP\Core\Api\TransportException;
use Siteinel\WP\Core\Api\TransportResponse;
use Siteinel\WP\Core\Behavior\EventBuffer;
use Siteinel\WP\Core\Challenge\L0Renderer;
use Siteinel\WP\Core\IpList\BlockEntry;
use Siteinel\WP\Core\IpList\IpList;
use Siteinel\WP\Core\IpList\Policy;
use Siteinel\WP\Gate\BehaviorRecorder;
use Siteinel\WP\Gate\Config;
use Siteinel\WP\Gate\FileCounterStore;
use Siteinel\WP\Gate\FileListStore;
use Siteinel\WP\Gate\FileStateStore;
use Siteinel\WP\Gate\Gate;

beforeEach(function (): void {
    foreach ([(new FileStateStore)->path(), (new FileListStore)->path()] as $file) {
        if (file_exists($file)) {
            unlink($file);
        }
    }
    array_map('unlink', glob((new FileCounterStore)->dir().'/*.php') ?: []);

    $GLOBALS['siteinel_test_options'] = ['siteinel_connected' => true, 'siteinel_domain' => 'example.com', 'siteinel_plan' => 'scout'];
    Functions\when('get_option')->alias(fn (string $name, $default = false) => $GLOBALS['siteinel_test_options'][$name] ?? $default);
    Functions\when('update_option')->alias(function (string $name, $value): bool {
        $GLOBALS['siteinel_test_options'][$name] = $value;

        return true;
    });
    Functions\when('delete_option')->alias(function (string $name): bool {
        unset($GLOBALS['siteinel_test_options'][$name]);

        return true;
    });

    $this->transport = new QueueTransport;
    Siteinel_Sync::$client = new ApiClient(new ClientConfig('https://api.siteinel.test/api/v1', 'example.com', 'wp', '1.0.0-test'), $this->transport, new Siteinel_State_Store);
    Siteinel_Sync::client()->credentials()->store('sec-1', str_repeat('s', 64));
});

afterEach(function (): void {
    Siteinel_Sync::$client = null;
});

function behaviorGate(string $plan = 'scout'): Gate
{
    $store = new FileListStore;
    $store->save((new IpList(2, '2026-12-08T00:00:00Z', 'full', [BlockEntry::fromArray(['cidr' => '198.51.100.0/24', 'confidence' => 0.8, 'category' => 'ai_crawler', 'confirmed' => false])], [], Policy::defaults()))->toArray());

    return new Gate(new Config(['site_secret' => str_repeat('k', 64), 'plan' => $plan, 'block_confirmed' => false, 'enabled' => true]), $store, BehaviorRecorder::forPlan($plan));
}

test('a scraping burst from an unlisted IP is buffered as path_burst and ua_anomaly', function (): void {
    $gate = behaviorGate();
    for ($i = 0; $i < 30; $i++) {
        $gate->handle(['REMOTE_ADDR' => '8.8.4.4', 'REQUEST_URI' => '/post-'.$i, 'HTTP_USER_AGENT' => 'python-requests/2.31'], [], [], 1_000_000_000 + $i * 100);
    }

    $types = array_column((array) (new FileStateStore)->get('siteinel.behavior_buffer'), 'type');
    expect($types)->toContain('path_burst')->toContain('ua_anomaly')
        ->and(array_count_values($types)['ua_anomaly'])->toBe(1);
});

test('challenge served, fail and pass are captcha signals, and a captcha takes one answer', function (): void {
    $gate = behaviorGate();
    $gate->handle(['REMOTE_ADDR' => '198.51.100.9', 'REQUEST_URI' => '/', 'REQUEST_METHOD' => 'POST'], [], [L0Renderer::FIELD_TOKEN => 'forged', L0Renderer::FIELD_ANSWER => 'x'], 1_000_001_000);

    $open = function () use ($gate): array {
        $page = $gate->handle(['REMOTE_ADDR' => '198.51.100.9', 'REQUEST_URI' => '/'], [], [], 1_000_000_000);
        preg_match('/name="'.L0Renderer::FIELD_TOKEN.'" value="([^"]+)"/', $page->body, $token);
        preg_match_all('/name="'.L0Renderer::FIELD_ANSWER.'" value="([^"]+)"/', $page->body, $options);

        return [$token[1], $options[1]];
    };
    $answer = fn (string $token, string $option) => $gate->handle(['REMOTE_ADDR' => '198.51.100.9', 'REQUEST_URI' => '/', 'REQUEST_METHOD' => 'POST'], [], [L0Renderer::FIELD_TOKEN => $token, L0Renderer::FIELD_ANSWER => $option], 1_000_005_000)->status;

    // Guess until one is right. Each captcha takes one answer: after a wrong one the right one fails too.
    $passed = false;
    for ($i = 0; $i < 200 && ! $passed; $i++) {
        [$token, $options] = $open();
        $passed = $answer($token, $options[0]) === 303;
        $again = array_map(fn (string $option): int => $answer($token, $option), $options);
        expect(array_unique($again))->toBe([403]);
    }
    expect($passed)->toBeTrue();

    $types = array_column((array) (new FileStateStore)->get('siteinel.behavior_buffer'), 'type');
    expect($types)->toContain('challenge_served')->toContain('challenge_fail')->toContain('challenge_pass');
});

test('buffered visitor data is PHP-guarded, never served as JSON', function (): void {
    behaviorGate()->handle(['REMOTE_ADDR' => '8.8.4.4', 'REQUEST_URI' => '/', 'HTTP_USER_AGENT' => 'curl/8'], [], [], 1_000_000_000);
    $file = (new FileStateStore)->path();

    expect($file)->toEndWith('state.php')
        ->and((string) file_get_contents($file))->toStartWith('<?php exit; ?>')
        ->and((string) shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($file)))->toBe('');
});

test('sites without an account buffer nothing to report', function (): void {
    behaviorGate('no_account')->handle(['REMOTE_ADDR' => '8.8.4.4', 'REQUEST_URI' => '/', 'HTTP_USER_AGENT' => 'curl/8'], [], [], 1_000_000_000);

    expect((new FileStateStore)->get('siteinel.behavior_buffer'))->toBeNull();
});

test('the flush posts the batch, records health, and keeps it on a network failure', function (): void {
    behaviorGate()->handle(['REMOTE_ADDR' => '8.8.4.4', 'REQUEST_URI' => '/', 'HTTP_USER_AGENT' => 'curl/8'], [], [], 1_000_000_000);

    $this->transport->queue = [new TransportException(FailureType::Timeout)];
    expect(Siteinel_Behavior::send_due(1_000_000_100))->toBe('failed')
        ->and(BehaviorRecorder::forPlan('scout')->buffer()->count())->toBe(1);

    expect(Siteinel_Behavior::send_due(1_000_000_200))->toBeNull(); // Hourly retry after a failure.

    $this->transport->queue = [new TransportResponse(202, (string) json_encode(['accepted' => 1, 'rejected' => 0]))];
    expect(Siteinel_Behavior::send_due(1_000_003_800))->toBe('sent')
        ->and(BehaviorRecorder::forPlan('scout')->buffer()->count())->toBe(0)
        ->and(Siteinel_Sync::status()['last_behavior_flush_at'])->toBe(1_000_003_800)
        ->and($this->transport->sent[1]['url'])->toEndWith('/behavior/events');
});

test('free accounts batch daily; paid plans every minute', function (): void {
    $GLOBALS['siteinel_test_options']['siteinel_plan'] = 'free_account';
    behaviorGate('free_account')->handle(['REMOTE_ADDR' => '8.8.4.4', 'REQUEST_URI' => '/', 'HTTP_USER_AGENT' => 'curl/8'], [], [], 1_000_000_000);
    (new FileStateStore)->set('siteinel.behavior_last_flush', 1_000_000_000);

    expect(Siteinel_Behavior::send_due(1_000_000_000 + 3600))->toBeNull()
        ->and(EventBuffer::intervalFor(false))->toBe(60);
});

test('counter storage stays bounded and stale files are pruned', function (): void {
    $counters = new FileCounterStore;
    for ($i = 0; $i < 400; $i++) {
        $counters->hit('203.0.113.1', 'all', 100000, 1_000_000_000 + $i);
    }
    $file = glob($counters->dir().'/*.php')[0];
    expect(count(Config::decodeData((string) file_get_contents($file))['h']['all']))->toBe(256)
        ->and((string) file_get_contents($file))->toStartWith('<?php exit; ?>');

    touch($file, time() - 7200);
    expect($counters->prune(time()))->toBe(1);
});

test('after six failed reports the retry slows to daily', function (): void {
    behaviorGate()->handle(['REMOTE_ADDR' => '8.8.4.4', 'REQUEST_URI' => '/', 'HTTP_USER_AGENT' => 'curl/8'], [], [], 1_000_000_000);
    update_option(Siteinel_Behavior::FAILURES_OPTION, ['count' => 6, 'last' => 1_000_000_000]);

    expect(Siteinel_Behavior::send_due(1_000_000_000 + 7200))->toBeNull()
        ->and($this->transport->sent)->toBe([]);
});

test('a failed Free flush retries on the hourly schedule, not after another full day', function (): void {
    $GLOBALS['siteinel_test_options']['siteinel_plan'] = 'free_account';
    behaviorGate('free_account')->handle(['REMOTE_ADDR' => '8.8.4.4', 'REQUEST_URI' => '/', 'HTTP_USER_AGENT' => 'curl/8'], [], [], 1_000_000_000);
    (new FileStateStore)->set('siteinel.behavior_last_flush', 1_000_000_000 - 90_000);

    $this->transport->queue = [new TransportException(FailureType::Timeout)];
    expect(Siteinel_Behavior::send_due(1_000_000_000))->toBe('failed')
        ->and((new FileStateStore)->get('siteinel.behavior_last_flush'))->toBe(1_000_000_000 - 90_000)
        ->and(Siteinel_Sync::status()['last_behavior_error_at'])->toBe(1_000_000_000)
        ->and(Siteinel_Sync::status())->not->toHaveKey('last_error_at');

    $this->transport->queue = [new TransportResponse(202, (string) json_encode(['accepted' => 1, 'rejected' => 0]))];
    expect(Siteinel_Behavior::send_due(1_000_000_000 + 3600))->toBe('sent');
});

test('counters are file-backed and locked even when APCu exists', function (): void {
    $counters = new FileCounterStore;
    expect($counters->hit('203.0.113.77', 'all', 60, 1_000_000_000))->toBe(1)
        ->and($counters->hit('203.0.113.77', 'all', 60, 1_000_000_001))->toBe(2)
        ->and(glob($counters->dir().'/*.php'))->not->toBe([]);
});
