<?php

use Brain\Monkey\Functions;
use Siteinel\WP\Core\Api\ApiClient;
use Siteinel\WP\Core\Api\ClientConfig;
use Siteinel\WP\Core\Api\TransportResponse;
use Siteinel\WP\Core\Country\CountryFile;
use Siteinel\WP\Core\Country\CountryUpdater;
use Siteinel\WP\Core\Signing\ArtifactSigner;
use Siteinel\WP\Core\Signing\Ed25519;
use Siteinel\WP\Core\Stats\Outcome;
use Siteinel\WP\Gate\ActivityLog;
use Siteinel\WP\Gate\Config;
use Siteinel\WP\Gate\FileListStore;
use Siteinel\WP\Gate\FileStateStore;
use Siteinel\WP\Gate\Gate;

beforeEach(function (): void {
    Config::ensureDataDir();
    file_put_contents(Config::countryPath(), CountryFile::build([['1.0.1.0', '1.0.3.255', 'CN'], ['8.8.8.0', '8.8.8.255', 'US']], '2026-12'));
    $GLOBALS['siteinel_test_options'] = ['siteinel_connected' => true, 'siteinel_domain' => 'example.com', 'siteinel_plan' => 'scout', 'siteinel_blocked_countries' => ['CN']];
    Functions\when('get_option')->alias(fn (string $name, $default = false) => $GLOBALS['siteinel_test_options'][$name] ?? $default);
    Functions\when('update_option')->alias(function (string $name, $value): bool {
        $GLOBALS['siteinel_test_options'][$name] = $value;

        return true;
    });
    $this->transport = new QueueTransport;
    Siteinel_Sync::$client = new ApiClient(new ClientConfig('https://api.siteinel.test/api/v1', 'example.com', 'wp', '1.0.0-test'), $this->transport, new Siteinel_State_Store);
    Siteinel_Sync::client()->credentials()->store('sec-1', str_repeat('s', 64));
});

afterEach(function (): void {
    Siteinel_Sync::$client = null;
    array_map('unlink', glob(Config::countryPath()) ?: []);
});

/** @param  array<string, mixed>  $values */
function countryGate(array $values = [], ?ActivityLog $log = null, array $list = []): Gate
{
    $store = new FileListStore(sys_get_temp_dir().'/siteinel-country-list.php');
    $store->save($list + ['version' => 2, 'generated_at' => '2026-12-08T00:00:00Z', 'scope' => 'full', 'block' => [], 'allow' => [], 'policy' => ['version' => 1, 'cutoffs' => ['mid' => 0.4, 'high' => 0.7, 'confirmed' => 0.95]]]);

    return new Gate(new Config($values + ['site_secret' => str_repeat('k', 64), 'plan' => 'scout', 'block_confirmed' => false, 'enabled' => true, 'blocked_countries' => ['CN']]), $store, activity: $log);
}

function visitFrom(Gate $gate, string $ip, array $server = []): ?string
{
    return $gate->handle($server + ['REMOTE_ADDR' => $ip, 'REQUEST_URI' => '/', 'REQUEST_METHOD' => 'GET', 'HTTP_USER_AGENT' => 'Mozilla/5.0 Firefox/145.0', 'HTTP_ACCEPT_LANGUAGE' => 'en'], [], [], 3_600_000_000)?->headers['X-Siteinel'] ?? null;
}

test('visitors from a closed country are refused, and the owner can always sign in', function (): void {
    expect(visitFrom(countryGate(), '1.0.1.9'))->toBe('block')
        ->and(visitFrom(countryGate(), '8.8.8.8'))->toBeNull()
        ->and(visitFrom(countryGate(), '1.0.1.9', ['REQUEST_URI' => '/wp-login.php']))->toBeNull()
        ->and(countryGate(['blocked_page' => true])->refuse(['REMOTE_ADDR' => '1.0.1.9', 'HTTP_ACCEPT' => 'text/html', 'HTTP_HOST' => 'example.com'], 'country_blocked', 1)->body)->toContain('closed to visitors from your country');
    unlink(Config::countryPath());
    expect(visitFrom(countryGate(), '1.0.1.9'))->toBeNull();
});

test('without a paid plan a country from a CDN is blocked, and the old country file is deleted', function (string $plan): void {
    $GLOBALS['siteinel_test_options']['siteinel_plan'] = $plan;
    expect(Siteinel_Sync::pull_countries())->toBeNull()->and(Config::countryPath())->not->toBeFile()
        ->and(visitFrom(countryGate(['plan' => $plan]), '1.0.1.9'))->toBeNull()
        ->and(visitFrom(countryGate(['plan' => $plan]), '173.245.48.5', ['HTTP_CF_CONNECTING_IP' => '8.8.8.8', 'HTTP_CF_IPCOUNTRY' => 'CN']))->toBe('block');
})->with(['no_account', 'free_account']);

test('a country in a header counts only when it comes from the proxy', function (): void {
    $cloudflare = ['HTTP_CF_CONNECTING_IP' => '8.8.8.8', 'HTTP_CF_IPCOUNTRY' => 'CN'];
    $cdn = ['HTTP_X_FORWARDED_FOR' => '8.8.8.8', 'HTTP_CLOUDFRONT_VIEWER_COUNTRY' => 'CN'];
    expect(visitFrom(countryGate(), '173.245.48.5', $cloudflare))->toBe('block')
        ->and(visitFrom(countryGate(), '8.8.8.8', $cloudflare))->toBeNull()
        ->and(visitFrom(countryGate(['ip_header' => 'cf-connecting-ip']), '10.0.0.5', $cloudflare))->toBe('block')
        ->and(visitFrom(countryGate(), '10.0.0.5', $cdn))->toBeNull()
        ->and(visitFrom(countryGate(['country_header' => 'cloudfront-viewer-country']), '10.0.0.5', $cdn))->toBe('block')
        ->and(visitFrom(countryGate(['country_header' => 'cloudfront-viewer-country']), '8.8.8.8', $cdn))->toBeNull();
});

test('user agents the App chose always get a captcha', function (): void {
    expect(visitFrom(countryGate(list: ['challenge_agents' => ['SlowBot']]), '8.8.8.8', ['HTTP_USER_AGENT' => 'SlowBot/2.0']))->toBe('challenge');
});

test('every request for a page has one outcome, and they add up', function (): void {
    $db = new SQLite3(':memory:');
    $db->enableExceptions(true);
    $log = new ActivityLog($db, new FileStateStore);
    $gate = countryGate([], $log, ['challenge_agents' => ['SlowBot']]);
    visitFrom($gate, '8.8.8.8');
    visitFrom($gate, '8.8.8.8');
    visitFrom($gate, '1.0.1.9');
    visitFrom($gate, '8.8.8.8', ['HTTP_USER_AGENT' => 'GPTBot/1.3']);
    visitFrom($gate, '8.8.8.8', ['HTTP_USER_AGENT' => 'SlowBot/2.0']);
    $gate->handle(['REMOTE_ADDR' => '1.0.1.9', 'REQUEST_URI' => '/?siteinel_signal=1', 'REQUEST_METHOD' => 'POST', 'HTTP_USER_AGENT' => 'Firefox'], [], ['siteinel_signal' => '1'], 3_600_000_000);

    expect($log->visits(3_600_000))->toEqual([1000 => ['passed' => 2, 'blocked_country' => 1, 'blocked_ai' => 1, 'challenged' => 1]])
        ->and($log->hours(3_600_000)[1000])->toMatchArray(['passed' => 2, 'challenged' => 1]);
    $box = Siteinel_Activity::outcomes($log->visits(3_600_000), 3_600_000, new DateTimeZone('UTC'));
    expect($box['day']['total'])->toBe(5)->and(array_sum($box['month']['rows']))->toBe(5)->and($box['day']['rows']['Blocked: country'])->toBe(1);
});

test('the numbers are sent once an hour, and the last hour again', function (): void {
    $db = new SQLite3(':memory:');
    $db->enableExceptions(true);
    $log = new ActivityLog($db, new FileStateStore);
    $now = 1_800_000_000;
    $log->visit(Outcome::Passed, $now);
    $this->transport->queue = [new TransportResponse(202, '{"accepted":1}'), new TransportResponse(202, '{"accepted":1}')];

    expect(Siteinel_Sync::send_visits($now, $log))->toBe('sent')->and(Siteinel_Sync::send_visits($now + 60, $log))->toBeNull();
    $body = json_decode($this->transport->sent[0]['body'], true);
    expect($this->transport->sent[0]['url'])->toEndWith('/visits')->and($body['hours'])->toBe([['hour' => '2027-01-15T08:00:00Z', 'counts' => ['passed' => 1]]]);

    $GLOBALS['siteinel_test_options']['siteinel_plan'] = 'free_account';
    expect(Siteinel_Sync::send_visits($now + 7200, $log))->toBeNull();
});

test('the country file is fetched only when it is needed, and only when the App signed it', function (): void {
    unlink(Config::countryPath());
    ['public' => $public, 'secret' => $secret] = Ed25519::generateKeyPair();
    Siteinel_Sync::trust_app_key('ak-1', $public);
    $good = ArtifactSigner::sign(CountryUpdater::pack(CountryFile::build([['1.0.1.0', '1.0.1.255', 'CN']], '2027-01'), '2027-01'), 'ak-1', $secret);
    $this->transport->queue = [new TransportResponse(200, (string) json_encode(['version' => '2027-02'] + $good)), new TransportResponse(200, (string) json_encode($good))];

    expect(Siteinel_Sync::pull_countries())->toBe('failed')->and(Config::countryPath())->not->toBeFile()
        ->and(Siteinel_Sync::pull_countries())->toBe('updated')
        ->and(CountryFile::open(Config::countryPath())?->version)->toBe('2027-01')
        ->and(Siteinel_Sync::pull_countries())->toBe('current');

    $GLOBALS['siteinel_test_options']['siteinel_blocked_countries'] = [];
    expect(Siteinel_Sync::pull_countries())->toBeNull();
});
