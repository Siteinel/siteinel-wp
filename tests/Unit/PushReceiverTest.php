<?php

use Brain\Monkey\Functions;
use Siteinel\WP\Core\Signing\AppKeyAnnouncement;
use Siteinel\WP\Core\Signing\ArtifactSigner;
use Siteinel\WP\Core\Signing\Ed25519;
use Siteinel\WP\Core\Signing\InMemoryNonceStore;
use Siteinel\WP\Core\Signing\PushSigner;
use Siteinel\WP\Gate\Config;
use Siteinel\WP\Gate\FailedCaptchas;
use Siteinel\WP\Gate\FileListStore;
use Siteinel\WP\Gate\Storage;
use Siteinel\WP\Gate\Suspects;

const PUSH_PATH = '/wp-json/siteinel/v1/push';

beforeEach(function (): void {
    $GLOBALS['siteinel_test_options'] = ['siteinel_domain' => 'example.com'];
    Functions\when('get_option')->alias(fn (string $name, $default = false) => $GLOBALS['siteinel_test_options'][$name] ?? $default);
    Functions\when('update_option')->alias(function (string $name, $value): bool {
        $GLOBALS['siteinel_test_options'][$name] = $value;

        return true;
    });
    Functions\when('wp_next_scheduled')->justReturn(false);
    Functions\when('wp_schedule_single_event')->alias(function (int $ts, string $hook): bool {
        $GLOBALS['siteinel_test_scheduled'][] = $hook;

        return true;
    });
    $GLOBALS['siteinel_test_scheduled'] = [];

    ['public' => $this->pub, 'secret' => $this->sec] = Ed25519::generateKeyPair();
    Siteinel_Sync::trust_app_key('ak-1', $this->pub);
    Siteinel_Push_Receiver::$nonces = new InMemoryNonceStore;
    if (file_exists((new FileListStore)->path())) {
        unlink((new FileListStore)->path());
    }
});

afterEach(function (): void {
    Siteinel_Push_Receiver::$nonces = null;
});

function push(string $secretKey, string $type, array $data, string $domain = 'example.com', ?string $nonce = null, string $keyId = 'ak-1'): array
{
    $body = (string) json_encode(['type' => $type, 'domain' => $domain, 'data' => $data]);
    $headers = (new PushSigner($keyId, $secretKey))->sign('POST', PUSH_PATH, $body, $domain, $nonce);

    return [$headers, $body];
}

function listArtifact(string $secretKey, int $version): array
{
    return ArtifactSigner::sign(['version' => $version, 'generated_at' => '2026-12-08T00:00:00Z', 'scope' => 'full', 'block' => [['cidr' => '203.0.113.0/24', 'confidence' => 0.9, 'category' => 'ai_crawler', 'confirmed' => false]], 'allow' => []], 'ak-1', $secretKey);
}

test('a signed ip_list push is applied and recorded; an older version gets 409 stale_version', function (): void {
    [$headers, $body] = push($this->sec, 'ip_list', listArtifact($this->sec, 7));
    $result = Siteinel_Push_Receiver::handle('POST', PUSH_PATH, $headers, $body);

    expect($result['status'])->toBe(200)
        ->and((new FileListStore)->load()['version'])->toBe(7)
        ->and(Siteinel_Sync::status()['list_version'])->toBe(7)
        ->and(Siteinel_Sync::status()['last_push_at'])->toBeInt();

    [$headers, $body] = push($this->sec, 'ip_list', listArtifact($this->sec, 6));
    expect(Siteinel_Push_Receiver::handle('POST', PUSH_PATH, $headers, $body))->toBe(['status' => 409, 'body' => ['error' => 'stale_version']])
        ->and((new FileListStore)->load()['version'])->toBe(7);
});

test('a bad signature, wrong domain, wrong path or unknown key is rejected with invalid_signature', function (): void {
    [, $otherSec] = array_values(Ed25519::generateKeyPair());
    [$headers, $body] = push($otherSec, 'ip_list', listArtifact($this->sec, 7));
    expect(Siteinel_Push_Receiver::handle('POST', PUSH_PATH, $headers, $body)['body'])->toBe(['error' => 'invalid_signature', 'reason' => 'invalid_signature.bad_signature']);

    [$headers, $body] = push($this->sec, 'test', [], 'evil.example');
    expect(Siteinel_Push_Receiver::handle('POST', PUSH_PATH, $headers, $body)['body']['reason'])->toBe('invalid_signature.domain_mismatch');

    [$headers, $body] = push($this->sec, 'test', []);
    expect(Siteinel_Push_Receiver::handle('POST', '/elsewhere', $headers, $body)['status'])->toBe(401);

    [$headers, $body] = push($this->sec, 'test', [], keyId: 'ak-unknown');
    expect(Siteinel_Push_Receiver::handle('POST', PUSH_PATH, $headers, $body)['body']['reason'])->toBe('invalid_signature.unknown_key')
        ->and((new FileListStore)->load())->toBeNull();
});

test('a push for the same hostname in another account changes nothing', function (): void {
    update_option('siteinel_domain_id', 'mine');
    update_option('siteinel_plan', 'guardian');
    $send = function (array $extra): array {
        $body = (string) json_encode(['type' => 'plan', 'domain' => 'example.com', 'data' => ['plan' => 'scout']] + $extra);

        return Siteinel_Push_Receiver::handle('POST', PUSH_PATH, (new PushSigner('ak-1', $this->sec))->sign('POST', PUSH_PATH, $body, 'example.com'), $body);
    };

    expect($send(['domain_id' => 'theirs']))->toBe(['status' => 403, 'body' => ['error' => 'other_account']])
        ->and(get_option('siteinel_plan'))->toBe('guardian')
        ->and($send(['domain_id' => 'mine'])['status'])->toBe(200)
        ->and(get_option('siteinel_plan'))->toBe('scout');
});

test('a replayed push is rejected', function (): void {
    [$headers, $body] = push($this->sec, 'test', ['test_id' => 't1'], nonce: 'nonce-123456789012');

    expect(Siteinel_Push_Receiver::handle('POST', PUSH_PATH, $headers, $body)['status'])->toBe(200)
        ->and(Siteinel_Push_Receiver::handle('POST', PUSH_PATH, $headers, $body)['body']['reason'])->toBe('invalid_signature.replayed_nonce');
});

test('an artifact not signed by a trusted App key is refused even inside a valid push', function (): void {
    $otherSec = Ed25519::generateKeyPair()['secret'];
    [$headers, $body] = push($this->sec, 'ip_list', listArtifact($otherSec, 9));

    expect(Siteinel_Push_Receiver::handle('POST', PUSH_PATH, $headers, $body)['status'])->toBe(400)
        ->and((new FileListStore)->load())->toBeNull();
});

test('a delta that does not fit queues a full pull', function (): void {
    $delta = ArtifactSigner::sign(['version' => 9, 'base_version' => 8, 'delta' => true, 'generated_at' => '2026-12-08T00:00:00Z', 'scope' => 'full', 'block' => [], 'remove' => []], 'ak-1', $this->sec);
    [$headers, $body] = push($this->sec, 'ip_list', $delta);

    expect(Siteinel_Push_Receiver::handle('POST', PUSH_PATH, $headers, $body)['body'])->toBe(['error' => 'needs_full_list'])
        ->and($GLOBALS['siteinel_test_scheduled'])->toBe([Siteinel_Sync::PULL_NOW_HOOK]);
});

test('a plan push updates the plan and the gate config', function (): void {
    [$headers, $body] = push($this->sec, 'plan', ['plan' => 'guardian', 'status' => 'active']);

    expect(Siteinel_Push_Receiver::handle('POST', PUSH_PATH, $headers, $body)['status'])->toBe(200)
        ->and(get_option('siteinel_plan'))->toBe('guardian')
        ->and(Config::load()->values['plan'])->toBe('guardian');
});

test('key rotation trusts the new key only when the previous trusted key signed it', function (): void {
    ['public' => $newPub, 'secret' => $newSec] = Ed25519::generateKeyPair();
    $good = AppKeyAnnouncement::create('ak-2', $newPub, 'ak-1', $this->sec)->toArray();
    [$headers, $body] = push($this->sec, 'key_rotation', ['app_key_announce' => $good]);

    expect(Siteinel_Push_Receiver::handle('POST', PUSH_PATH, $headers, $body)['status'])->toBe(200)
        ->and(Siteinel_Sync::app_keys())->toHaveKey('ak-2');

    $rogue = AppKeyAnnouncement::create('ak-3', Ed25519::generateKeyPair()['public'], 'ak-1', $newSec)->toArray();
    [$headers, $body] = push($this->sec, 'key_rotation', ['app_key_announce' => $rogue]);
    expect(Siteinel_Push_Receiver::handle('POST', PUSH_PATH, $headers, $body)['body'])->toBe(['error' => 'invalid_key_announcement'])
        ->and(Siteinel_Sync::app_keys())->not->toHaveKey('ak-3');
});

test('test pushes echo the test id; garbage is a 400', function (): void {
    [$headers, $body] = push($this->sec, 'test', ['test_id' => 'abc']);

    expect(Siteinel_Push_Receiver::handle('POST', PUSH_PATH, $headers, $body))->toBe(['status' => 200, 'body' => ['ok' => true, 'test_id' => 'abc']])
        ->and(Siteinel_Push_Receiver::handle('POST', PUSH_PATH, [], 'not json')['status'])->toBe(400);
});

test('nonces are remembered atomically: the second claim of the same nonce fails', function (): void {
    $store = new Siteinel_Transient_Nonce_Store;
    $nonce = 'n-'.uniqid();

    expect($store->remember('app:ak-1', $nonce, 300))->toBeTrue()
        ->and($store->remember('app:ak-1', $nonce, 300))->toBeFalse()
        ->and($store->remember('app:ak-2', $nonce, 300))->toBeTrue();
});

test('a list that cannot be stored answers 500 so the App retries the push', function (): void {
    [$headers, $body] = push($this->sec, 'ip_list', listArtifact($this->sec, 7));
    chmod(Config::dataDir(), 0555);
    try {
        $result = Siteinel_Push_Receiver::handle('POST', PUSH_PATH, $headers, $body);
    } finally {
        chmod(Config::dataDir(), 0755);
    }

    expect($result)->toBe(['status' => 500, 'body' => ['error' => 'storage_failed']]);
});

test('a captcha pass opens the site to an address, and a past time takes it back', function (): void {
    $captchas = new FailedCaptchas(Storage::state());
    foreach (range(1, 5) as $i) {
        $captchas->failed('8.8.4.4', time());
    }
    $suspects = new Suspects(Storage::state());
    $suspects->mark('8.8.4.4', time());
    $send = fn (array $data, string $type = 'captcha_reset'): array => Siteinel_Push_Receiver::handle('POST', PUSH_PATH, ...push($this->sec, $type, $data));

    expect($captchas->blockedUntil('8.8.4.4', time()))->not->toBeNull()
        ->and($send(['ip' => '8.8.4.4', 'at' => time() - 4000])['status'])->toBe(200)
        ->and($captchas->blockedUntil('8.8.4.4', time()))->not->toBeNull()
        ->and($suspects->has('8.8.4.4', time()))->toBeTrue()
        ->and($send(['ip' => '8.8.4.4', 'at' => time()])['status'])->toBe(200)
        ->and($captchas->blockedUntil('8.8.4.4', time()))->toBeNull()
        ->and($suspects->has('8.8.4.4', time()))->toBeFalse()
        ->and($send(['ip' => 'x', 'at' => time()])['status'])->toBe(400)
        ->and($send(['ip' => '8.8.4.4'])['status'])->toBe(400)
        ->and($send(['ip' => '8.8.4.4', 'until' => time() + 100], 'captcha_pass'))->toBe(['status' => 400, 'body' => ['error' => 'unknown_type']]);
});
