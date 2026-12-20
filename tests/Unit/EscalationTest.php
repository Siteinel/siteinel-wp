<?php

use Brain\Monkey\Functions;
use Siteinel\WP\Core\Api\ApiClient;
use Siteinel\WP\Core\Api\ClientConfig;
use Siteinel\WP\Core\Api\FailureType;
use Siteinel\WP\Core\Api\TransportException;
use Siteinel\WP\Core\Api\TransportResponse;
use Siteinel\WP\Core\Behavior\Event;
use Siteinel\WP\Core\Behavior\EventType;
use Siteinel\WP\Core\IpList\IpList;
use Siteinel\WP\Core\IpList\Policy;
use Siteinel\WP\Core\State\StateStore;
use Siteinel\WP\Gate\BehaviorRecorder;
use Siteinel\WP\Gate\Config;
use Siteinel\WP\Gate\EscalationStore;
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
    $GLOBALS['siteinel_test_options'] = ['siteinel_connected' => true, 'siteinel_domain' => 'example.com', 'siteinel_plan' => 'guardian'];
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
    $this->store = new EscalationStore(new FileStateStore);
});

afterEach(function (): void {
    Siteinel_Sync::$client = null;
});

function escalationGate(string $plan = 'guardian'): Gate
{
    $list = new FileListStore;
    $list->save((new IpList(2, '2026-12-08T00:00:00Z', 'full', [], [], Policy::defaults()))->toArray());

    return new Gate(new Config(['site_secret' => str_repeat('k', 64), 'plan' => $plan, 'block_confirmed' => false, 'enabled' => true]), $list, BehaviorRecorder::forPlan($plan), new EscalationStore(new FileStateStore));
}

function scrape(Gate $gate, string $ip, int $start, int $count = 30): void
{
    for ($i = 0; $i < $count; $i++) {
        $gate->handle(['REMOTE_ADDR' => $ip, 'REQUEST_URI' => '/p-'.$i, 'HTTP_USER_AGENT' => 'python-requests/2'], [], [], $start * 1000 + $i * 100);
    }
}

test('suspicious behavior from an unlisted IP on Guardian is queued, never checked inline', function (): void {
    scrape(escalationGate(), '8.8.4.4', 1_000_000_000);

    $pending = $this->store->pending(1_000_000_030, 10);
    expect($pending)->toHaveKey('8.8.4.4')
        ->and(array_column($pending['8.8.4.4']['signals'], 'type'))->toContain('path_burst')->toContain('ua_anomaly')
        ->and($this->transport->sent)->toBe([]);
});

test('Scout and Free never escalate', function (string $plan): void {
    scrape(escalationGate($plan), '8.8.4.4', 1_000_000_000);

    expect($this->store->pending(1_000_000_030, 10))->toBe([]);
})->with(['scout', 'free_account']);

test('a high verdict from /ip-check challenges the IP on its next request', function (): void {
    scrape(escalationGate(), '8.8.4.4', 1_000_000_000);
    $this->transport->queue = [new TransportResponse(200, (string) json_encode(['level' => 'high', 'action' => 'challenge', 'ttl' => 600]))];

    expect(Siteinel_Escalation::run($this->store, 1_000_000_031))->toBe(1)
        ->and($this->transport->sent[0]['url'])->toEndWith('/ip-check');

    $response = escalationGate()->handle(['REMOTE_ADDR' => '8.8.4.4', 'REQUEST_URI' => '/'], [], [], 1_000_000_040_000);
    expect($response?->headers['X-Siteinel'])->toBe('challenge')
        ->and(escalationGate()->handle(['REMOTE_ADDR' => '8.8.4.4', 'REQUEST_URI' => '/'], [], [], (1_000_000_031 + 700) * 1000))->toBeNull();
});

test('an allow verdict lets the IP through and stops further checks', function (): void {
    scrape(escalationGate(), '8.8.4.4', 1_000_000_000);
    $this->transport->queue = [new TransportResponse(200, (string) json_encode(['level' => 'low', 'action' => 'allow', 'ttl' => 3600]))];
    Siteinel_Escalation::run($this->store, 1_000_000_031);

    scrape(escalationGate(), '8.8.4.4', 1_000_000_100);
    expect(escalationGate()->handle(['REMOTE_ADDR' => '8.8.4.4', 'REQUEST_URI' => '/'], [], [], 1_000_000_200_000))->toBeNull()
        ->and($this->store->pending(1_000_000_200, 10))->toBe([]);
});

test('an unreachable App gives L0 on the next request and opens the breaker after repeated failures', function (): void {
    foreach (['8.8.4.4', '8.8.8.8', '1.1.1.1', '9.9.9.9'] as $n => $ip) {
        scrape(escalationGate(), $ip, 1_000_000_000 + $n * 100);
    }
    $this->transport->queue = [new TransportException(FailureType::Timeout), new TransportException(FailureType::Timeout), new TransportException(FailureType::Timeout)];

    expect(Siteinel_Escalation::run($this->store, 1_000_000_500))->toBe(3)
        ->and(get_option(Siteinel_Escalation::BREAKER_OPTION))->toBe(1_000_000_500 + Siteinel_Escalation::BREAKER_SECONDS);

    $l0 = escalationGate()->handle(['REMOTE_ADDR' => '8.8.4.4', 'REQUEST_URI' => '/'], [], [], 1_000_000_510_000);
    expect($l0?->headers['X-Siteinel'])->toBe('challenge');

    expect(Siteinel_Escalation::run($this->store, 1_000_000_520))->toBe(0)
        ->and($this->store->verdict('9.9.9.9', 1_000_000_520)['action'])->toBe('local_challenge')
        ->and($this->transport->sent)->toHaveCount(3);
});

test('a refused check (e.g. plan_required) drops the IP without punishing it', function (): void {
    scrape(escalationGate(), '8.8.4.4', 1_000_000_000);
    $this->transport->queue = [new TransportResponse(403, (string) json_encode(['error' => 'plan_required']))];
    Siteinel_Escalation::run($this->store, 1_000_000_031);

    expect($this->store->pending(1_000_000_031, 10))->toBe([])
        ->and($this->store->verdict('8.8.4.4', 1_000_000_031))->toBeNull();
});

test('escalation storage is bounded', function (): void {
    for ($i = 0; $i < EscalationStore::MAX_PENDING + 50; $i++) {
        $this->store->queue('10.0.'.intdiv($i, 250).'.'.($i % 250), 'ua', [Event::make(EventType::UaAnomaly, '10.0.0.1', 'ua', '/', 1_000_000_000)], 1_000_000_000);
    }

    expect($this->store->pending(1_000_000_000, 1000))->toHaveCount(EscalationStore::MAX_PENDING);
});

test('a full queue keeps the IPs already waiting, and repeat offenders keep their place', function (): void {
    $ua = [Event::make(EventType::UaAnomaly, '10.0.0.1', 'ua', '/', 1_000_000_000)];
    for ($i = 0; $i < EscalationStore::MAX_PENDING; $i++) {
        $this->store->queue('10.0.'.intdiv($i, 250).'.'.($i % 250), 'ua', $ua, 1_000_000_000 + $i);
    }
    $this->store->queue('10.0.0.0', 'ua', $ua, 1_000_000_900); // first in, seen again
    $this->store->queue('172.16.0.1', 'ua', $ua, 1_000_000_901); // new, queue full

    $pending = array_keys($this->store->pending(1_000_000_901, 1000));
    expect($pending[0])->toBe('10.0.0.0')
        ->and($pending)->toHaveCount(EscalationStore::MAX_PENDING)
        ->and($pending)->not->toContain('172.16.0.1');
});

test('rate-limited, unauthorised or redirected checks still challenge the IP locally', function (int $status): void {
    scrape(escalationGate(), '8.8.4.4', 1_000_000_000);
    $this->transport->queue = [new TransportResponse($status, (string) json_encode(['error' => 'x']))];
    Siteinel_Escalation::run($this->store, 1_000_000_031);

    expect($this->store->verdict('8.8.4.4', 1_000_000_031)['action'])->toBe('local_challenge');
    if ($status === 429) {
        expect(get_option(Siteinel_Escalation::BREAKER_OPTION))->toBe(1_000_000_031 + Siteinel_Escalation::BREAKER_SECONDS);
    }
})->with([401, 429, 302]);

test('an IP answered while the request waits for the lock is not queued again', function (): void {
    $state = new class implements StateStore
    {
        public int $reads = 0;

        /** @var array<string, mixed> */
        public array $saved = [];

        public function get(string $key, mixed $default = null): mixed
        {
            // The verdict lands after the first look, before the locked one.
            return ++$this->reads === 1 ? $default : ['pending' => [], 'verdicts' => ['8.8.4.4' => ['level' => 'high', 'action' => 'block', 'expires' => 5000]]];
        }

        public function set(string $key, mixed $value): void
        {
            $this->saved = $value;
        }

        public function forget(string $key): void {}
    };
    $event = Event::make(EventType::cases()[0], '8.8.4.4', 'Scraper', '/a', 1000);

    (new EscalationStore($state))->queue('8.8.4.4', 'Scraper', [$event], 1000);

    expect($state->saved['pending'] ?? [])->toBe([])->and($state->saved['verdicts'])->toHaveKey('8.8.4.4');
});

test('reading state waits for a write in progress', function (): void {
    $store = new FileStateStore;
    $store->set('keep', 'me');
    $script = (string) tempnam(sys_get_temp_dir(), 'siteinel');
    // Another process empties the file under the lock, as a write does, and fills it 0.4s later.
    file_put_contents($script, '<?php $h = fopen($argv[1], "c+"); flock($h, LOCK_EX); $raw = stream_get_contents($h); ftruncate($h, 0); echo "ready\n"; usleep(400000); rewind($h); fwrite($h, $raw); fflush($h); flock($h, LOCK_UN);');
    $writer = popen(implode(' ', array_map('escapeshellarg', [PHP_BINARY, $script, $store->path()])).' 2>/dev/null', 'r');
    do {
        $line = fgets($writer);
    } while ($line !== false && trim($line) !== 'ready');

    expect($store->get('keep'))->toBe('me');
    pclose($writer);
    unlink($script);
});

test('one faint sign is no reason for a captcha while the App is down', function (int $requests, ?string $action): void {
    scrape(escalationGate(), '8.8.4.4', 1_000_000_000, $requests);
    $this->transport->queue = [new TransportException(FailureType::Timeout)];
    Siteinel_Escalation::run($this->store, 1_000_000_031);

    expect($this->store->verdict('8.8.4.4', 1_000_000_032)['action'] ?? null)->toBe($action)
        ->and($this->store->pending(1_000_000_032, 10))->toBe([]);
})->with(['an uptime monitor' => [1, null], 'a scraper' => [30, 'local_challenge']]);
