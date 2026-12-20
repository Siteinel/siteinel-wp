<?php

use Brain\Monkey\Functions;
use Siteinel\WP\Core\Api\ApiClient;
use Siteinel\WP\Core\Api\ClientConfig;
use Siteinel\WP\Core\Api\FailureType;
use Siteinel\WP\Core\Api\TransportException;
use Siteinel\WP\Core\Api\TransportResponse;
use Siteinel\WP\Core\Signing\ArtifactSigner;
use Siteinel\WP\Core\Signing\Ed25519;
use Siteinel\WP\Gate\Config;
use Siteinel\WP\Gate\FileListStore;

beforeEach(function (): void {
    $GLOBALS['siteinel_test_options'] = ['siteinel_connected' => true, 'siteinel_domain' => 'example.com'];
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
    ['public' => $this->publicKey, 'secret' => $this->secretKey] = Ed25519::generateKeyPair();
    if (file_exists((new FileListStore)->path())) {
        unlink((new FileListStore)->path());
    }
});

afterEach(function (): void {
    Siteinel_Sync::$client = null;
    if (file_exists((new FileListStore)->path())) {
        unlink((new FileListStore)->path());
    }
});

function signedList(string $secretKey, int $version, array $block = []): TransportResponse
{
    $artifact = ArtifactSigner::sign(['version' => $version, 'generated_at' => '2026-12-08T00:00:00Z', 'scope' => 'top_n', 'block' => $block, 'allow' => []], 'ak-1', $secretKey);

    return new TransportResponse(200, (string) json_encode($artifact));
}

function account(string $plan = 'scout', ?string $due = null): TransportResponse
{
    return new TransportResponse(200, (string) json_encode(['api_version' => 1, 'plan' => $plan, 'status' => 'active', 'cadence' => 'daily', 'next_list_due_at' => $due]));
}

test('connecting stores the credential and App key, refreshes the plan and replaces the baseline with the App snapshot', function (): void {
    $this->transport->queue = [account('scout'), signedList($this->secretKey, 5, [['cidr' => '203.0.113.0/24', 'confidence' => 0.9, 'category' => 'ai_crawler', 'confirmed' => false]])];

    Siteinel_Sync::on_connected(['secret_id' => 'sec-1', 'secret' => str_repeat('s', 64), 'app_key_id' => 'ak-1', 'app_public_key' => $this->publicKey]);

    expect(Siteinel_Sync::client()->credentials()->current())->toBe(['id' => 'sec-1', 'secret' => str_repeat('s', 64)])
        ->and(get_option('siteinel_plan'))->toBe('scout')
        ->and(Config::load()->values['plan'])->toBe('scout')
        ->and(Siteinel_Sync::status()['list_version'])->toBe(5)
        ->and((new FileListStore)->load()['version'])->toBe(5)
        ->and($this->transport->sent[1]['url'])->toBe('https://api.siteinel.test/api/v1/ip-list');
});

test('a list signed by an unknown key is rejected and the current list kept', function (): void {
    Siteinel_Sync::client()->credentials()->store('sec-1', str_repeat('s', 64));
    Siteinel_Sync::trust_app_key('ak-1', $this->publicKey);
    $otherSecret = Ed25519::generateKeyPair()['secret'];
    $this->transport->queue = [signedList($otherSecret, 9)];

    expect(Siteinel_Sync::pull_list(true))->toBe('bad_signature')
        ->and((new FileListStore)->load())->toBeNull();
});

test('pulls send since=<version>, accept 304, and fall back to a full list when a delta does not fit', function (): void {
    Siteinel_Sync::client()->credentials()->store('sec-1', str_repeat('s', 64));
    Siteinel_Sync::trust_app_key('ak-1', $this->publicKey);
    $this->transport->queue = [signedList($this->secretKey, 3)];
    Siteinel_Sync::pull_list(true);

    $this->transport->queue = [new TransportResponse(304, '')];
    expect(Siteinel_Sync::pull_list(true))->toBe('not_modified')
        ->and($this->transport->sent[1]['url'])->toEndWith('/ip-list?since=3&scope=top_n');

    $delta = ArtifactSigner::sign(['version' => 8, 'base_version' => 7, 'delta' => true, 'generated_at' => '2026-12-08T00:00:00Z', 'scope' => 'top_n', 'block' => [], 'remove' => []], 'ak-1', $this->secretKey);
    $this->transport->queue = [new TransportResponse(200, (string) json_encode($delta)), signedList($this->secretKey, 8)];
    expect(Siteinel_Sync::pull_list(true))->toBe('applied')
        ->and($this->transport->sent[3]['url'])->toEndWith('/ip-list')
        ->and(Siteinel_Sync::status()['list_version'])->toBe(8);
});

test('a plan change queues a pull and the new list replaces the old one under the same version', function (): void {
    Siteinel_Sync::client()->credentials()->store('sec-1', str_repeat('s', 64));
    Siteinel_Sync::trust_app_key('ak-1', $this->publicKey);
    $queued = 0;
    Functions\when('wp_next_scheduled')->justReturn(false);
    Functions\when('wp_schedule_single_event')->alias(function () use (&$queued): bool {
        $queued++;

        return true;
    });
    $this->transport->queue = [signedList($this->secretKey, 3)];
    Siteinel_Sync::pull_list(true);

    Siteinel_Sync::apply_account(['plan' => 'free_account', 'list_scope' => 'top_n']);
    expect($queued)->toBe(0);
    Siteinel_Sync::apply_account(['plan' => 'guardian', 'list_scope' => 'full']);
    expect($queued)->toBe(1);

    $full = ArtifactSigner::sign(['version' => 3, 'generated_at' => '2026-12-08T00:00:00Z', 'scope' => 'full', 'block' => [], 'allow' => [], 'ai_agents' => ['meta-webindexer']], 'ak-1', $this->secretKey);
    $this->transport->queue = [new TransportResponse(200, (string) json_encode($full))];
    expect(Siteinel_Sync::pull_list(true))->toBe('applied')
        ->and((new FileListStore)->load()['ai_agents'])->toBe(['meta-webindexer']);
});

test('the scheduled pull waits for the App due time', function (): void {
    Siteinel_Sync::client()->credentials()->store('sec-1', str_repeat('s', 64));
    update_option(Siteinel_Sync::STATUS_OPTION, ['account_at' => time(), 'next_list_due_at' => gmdate('c', time() + 3600)]);

    Siteinel_Sync::run_scheduled();
    expect($this->transport->sent)->toBe([]);

    update_option(Siteinel_Sync::STATUS_OPTION, ['account_at' => time(), 'next_list_due_at' => gmdate('c', time() - 60)]);
    $this->transport->queue = [new TransportResponse(304, '')];
    Siteinel_Sync::run_scheduled();
    expect($this->transport->sent)->toHaveCount(1);
});

test('an unreachable App is recorded as sync health without touching the list', function (): void {
    Siteinel_Sync::client()->credentials()->store('sec-1', str_repeat('s', 64));
    $this->transport->queue = [new TransportException(FailureType::Timeout)];

    expect(Siteinel_Sync::refresh_account())->toBeFalse()
        ->and(Siteinel_Sync::status()['last_error'])->toBe('timeout');
});

test('a redirect from the API is a sync error, not a successful empty refresh', function (): void {
    Siteinel_Sync::client()->credentials()->store('sec-1', str_repeat('s', 64));
    update_option(Siteinel_Sync::STATUS_OPTION, ['next_list_due_at' => '2026-12-09T00:00:00Z']);
    $this->transport->queue = [new TransportResponse(302, '')];

    expect(Siteinel_Sync::refresh_account())->toBeFalse()
        ->and(Siteinel_Sync::status()['last_error'])->toContain('unexpected_redirect')
        ->and(Siteinel_Sync::status()['next_list_due_at'])->toBe('2026-12-09T00:00:00Z');
});

test('the list version is shown as a date, and an old counted one as it is', function (): void {
    expect(Siteinel_Sync::version_label(20261215230721))->toBe('2026-12-15 23:07:21 UTC')
        ->and(Siteinel_Sync::version_label(16))->toBe('16');
});

test('a dated list replaces a counted one', function (): void {
    $this->transport->queue = [account('scout'), signedList($this->secretKey, 16, [['cidr' => '203.0.113.0/24', 'confidence' => 0.9, 'category' => 'ai_crawler', 'confirmed' => false]])];
    Siteinel_Sync::on_connected(['secret_id' => 'sec-1', 'secret' => str_repeat('s', 64), 'app_key_id' => 'ak-1', 'app_public_key' => $this->publicKey]);
    $this->transport->queue = [signedList($this->secretKey, 20261215230721, [['cidr' => '198.51.100.0/24', 'confidence' => 0.9, 'category' => 'ai_crawler', 'confirmed' => false]])];
    Siteinel_Sync::pull_list(true);

    expect(Siteinel_Sync::status()['list_version'])->toBe(20261215230721);
});
