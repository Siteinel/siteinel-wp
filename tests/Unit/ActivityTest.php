<?php

use Brain\Monkey\Functions;
use Siteinel\WP\Core\IpList\BlockEntry;
use Siteinel\WP\Core\IpList\IpList;
use Siteinel\WP\Core\IpList\Policy;
use Siteinel\WP\Core\Stats\Outcome;
use Siteinel\WP\Gate\ActivityLog;
use Siteinel\WP\Gate\BehaviorRecorder;
use Siteinel\WP\Gate\Config;
use Siteinel\WP\Gate\FileListStore;
use Siteinel\WP\Gate\FileStateStore;
use Siteinel\WP\Gate\Gate;

function activityLog(string $storage): ActivityLog
{
    (new FileStateStore)->forget('siteinel.activity');
    $db = null;
    if ($storage === 'sqlite') {
        $db = new SQLite3(':memory:');
        $db->enableExceptions(true);
    }

    return new ActivityLog($db, new FileStateStore);
}

test('counts are kept per hour and dropped after 31 days', function (string $storage): void {
    $log = activityLog($storage);
    expect($log->hours(3_600_000))->toBe([]);

    $log->add('suspected', 3_600_000);
    $log->add('blocked', 3_600_010);
    $log->add('blocked', 3_603_600);
    expect($log->hours(3_603_600))->toEqual([1000 => ['blocked' => 1, 'suspected' => 2], 1001 => ['blocked' => 1, 'suspected' => 1]]);

    $later = 3_603_600 + 744 * 3600;
    expect($log->hours($later))->toBe([]);
    $log->prune($later);
    $log->add('challenged', $later);
    expect($log->hours($later))->toHaveCount(1)->and($log->hours(3_603_600))->not->toHaveKey(1000);
})->with(['sqlite', 'files']);

test('the gate counts what it did: ordinary visitors only as passed, blocked search engines not at all', function (): void {
    $log = activityLog('sqlite');
    $store = new FileListStore(sys_get_temp_dir().'/siteinel-activity-list.php');
    $entry = fn (string $cidr, float $confidence): BlockEntry => BlockEntry::fromArray(['cidr' => $cidr, 'confidence' => $confidence, 'category' => 'ai_crawler', 'confirmed' => false]);
    $store->save((new IpList(2, '2026-12-08T00:00:00Z', 'full', [$entry('198.51.100.0/24', 0.8), $entry('203.0.113.0/24', 0.5)], [], Policy::defaults()))->toArray());
    $gate = new Gate(new Config(['site_secret' => str_repeat('k', 64), 'plan' => 'scout', 'block_confirmed' => false, 'enabled' => true, 'block_search_engines' => true]), $store, BehaviorRecorder::forPlan('scout'), null, null, null, $log);
    $ask = fn (string $ip, string $ua) => $gate->handle(['REMOTE_ADDR' => $ip, 'REQUEST_URI' => '/', 'REQUEST_METHOD' => 'GET', 'HTTP_USER_AGENT' => $ua, 'HTTP_ACCEPT_LANGUAGE' => 'en'], [], [], 3_600_000_000);

    $ask('8.8.8.8', 'Mozilla/5.0 Firefox/145.0');
    $ask('8.8.4.4', 'Googlebot/2.1');
    expect($log->hours(3_600_000))->toBe([1000 => ['passed' => 1]]);

    $ask('8.8.8.8', 'GPTBot/1.3');
    $ask('198.51.100.7', 'Mozilla/5.0 Firefox/145.0');
    $ask('203.0.113.7', 'Mozilla/5.0 Firefox/145.0');
    expect($log->hours(3_600_000)[1000])->toEqualCanonicalizing(['passed' => 2, 'suspected' => 3, 'challenged' => 1, 'blocked' => 1]);
});

test('periods add up, in the time zone of the site', function (): void {
    Functions\when('get_option')->alias(fn (string $name, $default = false) => $default);
    Functions\when('wp_date')->alias(fn ($f, $t, $z) => (new DateTimeImmutable('@'.$t))->setTimezone($z)->format($f));
    $now = gmmktime(5, 30, 0, 12, 15, 2026); // 22:30 on the 14th in Phoenix.
    $hour = intdiv($now, 3600);
    $data = Siteinel_Activity::data([$hour => ['suspected' => 5, 'blocked' => 2], $hour - 23 => ['suspected' => 1], $hour - 24 => ['suspected' => 10], $hour - 24 * 10 => ['suspected' => 100, 'challenged' => 7], $hour - 24 * 40 => ['suspected' => 1000]], $now, new DateTimeZone('America/Phoenix'));

    expect($data['day']['totals'])->toBe(['suspected' => 6, 'challenged' => 0, 'blocked' => 2])
        ->and($data['week']['totals']['suspected'])->toBe(16)
        ->and($data['month']['totals'])->toBe(['suspected' => 116, 'challenged' => 7, 'blocked' => 2])
        ->and($data['day']['labels'])->toHaveCount(24)->and(end($data['day']['labels']))->toBe('22:00')
        ->and($data['week']['labels'])->toBe(['Dec 8', 'Dec 9', 'Dec 10', 'Dec 11', 'Dec 12', 'Dec 13', 'Dec 14'])
        ->and(end($data['month']['series']['suspected']))->toBe(5);
});

test('checked is what passed and what was stopped', function (): void {
    Functions\when('get_option')->alias(fn (string $name, $default = false) => $default);
    Functions\when('wp_date')->alias(fn ($f, $t, $z) => (new DateTimeImmutable('@'.$t))->setTimezone($z)->format($f));
    $now = gmmktime(5, 30, 0, 12, 15, 2026);
    $hour = intdiv($now, 3600);
    $hours = [$hour - 24 * 40 => ['passed' => 999], $hour - 24 * 10 => ['suspected' => 9, 'blocked' => 4], $hour - 30 => ['passed' => 50], $hour => ['passed' => 20, 'suspected' => 5, 'challenged' => 2, 'blocked' => 1]];
    $data = Siteinel_Activity::data($hours, $now, new DateTimeZone('America/Phoenix'));

    expect($data['day']['all'])->toBe(['checked' => 23, 'passed' => 20, 'stopped' => 3])
        ->and($data['week']['all'])->toBe(['checked' => 73, 'passed' => 70, 'stopped' => 3])
        ->and($data['month']['all'])->toBe(['checked' => 77, 'passed' => 70, 'stopped' => 7]);
});

test('a date says since when passed visits are counted, after an update only', function (): void {
    expect(Siteinel_Activity::passed_since([]))->toBeNull()
        ->and(Siteinel_Activity::passed_since([10 => ['blocked' => 1]]))->toBeNull()
        ->and(Siteinel_Activity::passed_since([10 => ['passed' => 1], 11 => ['blocked' => 1]]))->toBeNull()
        ->and(Siteinel_Activity::passed_since([10 => ['blocked' => 1], 12 => ['passed' => 1]]))->toBe(12 * 3600);
});

test('passed visits are not counted in files, where each would wait for the one before', function (): void {
    $log = activityLog('files');
    $log->visit(Outcome::Passed, 3_600_000);
    expect($log->countsPassed())->toBeFalse()->and($log->hours(3_600_000))->toBe([])->and($log->visits(3_600_000))->toBe([])
        ->and(activityLog('sqlite')->countsPassed())->toBeTrue();
});

test('the dashboard box is optional and for administrators', function (bool $on, bool $admin, int $times): void {
    Functions\when('get_option')->justReturn($on);
    Functions\when('current_user_can')->justReturn($admin);
    Functions\expect('wp_add_dashboard_widget')->times($times)->with('siteinel_activity', Mockery::any(), Mockery::any(), null, null, 'normal', 'high');

    Siteinel_Activity::add_widget();
})->with([[true, true, 1], [false, true, 0], [true, false, 0]])->throwsNoExceptions();
