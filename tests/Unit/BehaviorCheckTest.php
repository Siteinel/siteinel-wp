<?php

use Brain\Monkey\Functions;
use Siteinel\WP\Gate\BehaviorRecorder;
use Siteinel\WP\Gate\Config;
use Siteinel\WP\Gate\EscalationStore;
use Siteinel\WP\Gate\FileCounterStore;
use Siteinel\WP\Gate\FileListStore;
use Siteinel\WP\Gate\FileStateStore;
use Siteinel\WP\Gate\Gate;
use Siteinel\WP\Gate\Suspects;

const BROWSER_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36';

beforeEach(function (): void {
    if (file_exists((new FileStateStore)->path())) {
        unlink((new FileStateStore)->path());
    }
    array_map('unlink', glob((new FileCounterStore)->dir().'/*.php') ?: []);
});

function checkGate(string $plan = 'no_account', array $config = []): Gate
{
    $state = new FileStateStore;

    return new Gate(new Config($config + ['site_secret' => str_repeat('k', 64), 'plan' => $plan, 'block_confirmed' => false, 'enabled' => true]), new FileListStore(sys_get_temp_dir().'/siteinel-no-list.php'), BehaviorRecorder::forPlan($plan), new EscalationStore($state), null, new Suspects($state));
}

/** A page view by a real Chrome; pass null to leave a header out. */
function view(string $uri = '/', array $headers = []): array
{
    return array_filter($headers + ['REMOTE_ADDR' => '8.8.4.4', 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $uri, 'HTTPS' => 'on', 'HTTP_HOST' => 'example.com', 'HTTP_USER_AGENT' => BROWSER_UA, 'HTTP_ACCEPT_LANGUAGE' => 'en', 'HTTP_SEC_FETCH_MODE' => 'navigate'], static fn ($v): bool => $v !== null);
}

/** The page script's report, as sendBeacon() posts it. */
function reportFrom(array $fields, array $headers = []): array
{
    return [view('/?siteinel_signal=1', $headers + ['REQUEST_METHOD' => 'POST', 'HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_SEC_FETCH_MODE' => 'no-cors']), [], $fields + ['siteinel_signal' => '1', 'page' => '/pricing/', 'webdriver' => '0', 'globals' => '0', 'headless' => '0', 'jumps' => '0']];
}

test('a browser driven by software gets a captcha on its next request, on every plan', function (string $plan): void {
    $gate = checkGate($plan);

    expect($gate->handle(view(), [], [], 1_000_000_000))->toBeNull();
    expect($gate->handle(...[...reportFrom(['webdriver' => '1']), 1_000_001_000])?->status)->toBe(204);

    $next = $gate->handle(view('/pricing/'), [], [], 1_000_002_000);
    expect($next?->status)->toBe(403)->and($next->headers[Gate::HEADER])->toBe('challenge')
        ->and($gate->handle(view('/', ['REMOTE_ADDR' => '8.8.8.8']), [], [], 1_000_002_000))->toBeNull()
        ->and($gate->handle(view(), [], [], 1_000_001_000 + (Suspects::TTL + 1) * 1000))->toBeNull();
})->with(['no_account', 'free_account', 'scout', 'guardian']);

test('a person reading many pages with the script running is never challenged', function (): void {
    $gate = checkGate('scout');
    $gate->handle(...[...reportFrom([]), 1_000_000_000]);
    for ($i = 0; $i < 40; $i++) {
        expect($gate->handle(view('/post-'.$i.'/'), [], [], 1_000_000_000 + $i * 4000))->toBeNull();
    }

    expect((new FileStateStore)->get('siteinel.behavior_buffer'))->toBeNull();
});

test('a scraper with a copied browser name is challenged after a few pages', function (): void {
    $gate = checkGate('scout');
    $statuses = [];
    for ($i = 0; $i < 7; $i++) {
        $statuses[] = $gate->handle(view('/post-'.$i.'/', ['HTTP_ACCEPT_LANGUAGE' => null, 'HTTP_SEC_FETCH_MODE' => null]), [], [], 1_000_000_000 + $i * 5000)?->status;
    }

    expect($statuses)->toBe([null, null, null, null, null, 403, 403])
        ->and(array_column((array) (new FileStateStore)->get('siteinel.behavior_buffer'), 'type'))->toContain('header_mismatch')->toContain('no_script');
});

test('a blocked script alone, a feed reader or a webhook is not challenged', function (array $headers, string $uri): void {
    $gate = checkGate('scout');
    for ($i = 0; $i < 20; $i++) {
        expect($gate->handle(view($uri, $headers), [], [], 1_000_000_000 + $i * 5000))->toBeNull();
    }
})->with([
    'script blocked' => [[], '/post/'],
    'feed reader' => [['HTTP_USER_AGENT' => 'Feedly/1.0', 'HTTP_ACCEPT_LANGUAGE' => null], '/feed/'],
    'webhook' => [['HTTP_USER_AGENT' => 'Stripe/1.0 (+https://stripe.com/docs/webhooks)', 'REQUEST_METHOD' => 'POST', 'HTTP_ACCEPT_LANGUAGE' => null], '/wp-json/wc/v3/stripe'],
]);

test('another site cannot get visitors challenged here', function (array $headers, bool $counts): void {
    $gate = checkGate();
    expect($gate->handle(...[...reportFrom(['webdriver' => '1'], $headers), 1_000_000_000])?->status)->toBe(204);

    expect($gate->handle(view(), [], [], 1_000_001_000)?->status)->toBe($counts ? 403 : null);
})->with([
    'same origin' => [[], true],
    'another site' => [['HTTP_SEC_FETCH_SITE' => 'cross-site'], false],
    'a sister subdomain' => [['HTTP_SEC_FETCH_SITE' => 'same-site'], false],
    'old browser, same origin' => [['HTTP_SEC_FETCH_SITE' => null, 'HTTP_ORIGIN' => 'https://example.com'], true],
    'old browser, other origin' => [['HTTP_SEC_FETCH_SITE' => null, 'HTTP_ORIGIN' => 'https://evil.example'], false],
    'no origin at all' => [['HTTP_SEC_FETCH_SITE' => null], false],
]);

test('turned off, reports are dropped and nobody is challenged', function (): void {
    $gate = checkGate('scout', ['behavior_check' => false]);
    (new Suspects(new FileStateStore))->mark('8.8.4.4', 1_000_000);
    $gate->handle(...[...reportFrom(['webdriver' => '1']), 1_000_000_000]);

    expect($gate->handle(view(), [], [], 1_000_001_000))->toBeNull()
        ->and((new FileStateStore)->get('siteinel.behavior_buffer'))->toBeNull();
});

test('a decoy visit leads to a captcha, and a block verdict from the App still wins', function (): void {
    $gate = checkGate('guardian');
    $gate->honeypotHit(view('/llms.txt'), [], 1_000_000);
    expect($gate->handle(view(), [], [], 1_000_001_000)?->headers[Gate::HEADER])->toBe('challenge');

    (new EscalationStore(new FileStateStore))->setVerdict('8.8.4.4', 'confirmed', 'block', 3600, 1_000_001);
    expect($gate->handle(view(), [], [], 1_000_002_000)?->headers[Gate::HEADER])->toBe('block');
});

test('the script is added to public pages only while the check is on, and not for administrators', function (mixed $option, bool $admin, bool $added): void {
    Functions\when('get_option')->alias(fn (string $name, $default = false) => $name === 'siteinel_behavior_check' && $option !== null ? $option : $default);
    Functions\when('current_user_can')->justReturn($admin);
    Functions\when('plugin_dir_url')->justReturn('https://example.com/wp-content/plugins/siteinel/public/');
    Functions\expect('wp_enqueue_script')->times($added ? 1 : 0)->with('siteinel', 'https://example.com/wp-content/plugins/siteinel/public/js/siteinel-public.js', [], '1.0.0', true);
    $inline = null;
    Functions\when('wp_add_inline_script')->alias(function (string $handle, string $code, string $where) use (&$inline): bool {
        $inline = $code.$where;

        return true;
    });

    (new Siteinel_Public('siteinel', '1.0.0'))->enqueue_scripts();

    expect($inline)->toBe($added ? 'window.siteinelCheck = '.json_encode(['url' => 'https://example.com/?siteinel_signal=1']).';before' : null);
})->with([[null, false, true], ['1', false, true], ['0', false, false], [null, true, false]]);

// Headers as Chrome 143 sends them for each kind of request.
test('nobody is flagged for a decoy that a page put in front of them', function (array $headers, bool $counts): void {
    $gate = checkGate('scout');

    expect($gate->honeypotHit(view('/llms.txt', $headers), [], 1_000_000))->toBe($counts)
        ->and($gate->handle(view(), [], [], 1_000_001_000)?->status)->toBe($counts ? 403 : null)
        ->and((new FileStateStore)->get('siteinel.behavior_buffer') !== null)->toBe($counts);
})->with([
    'image on another site' => [['HTTP_SEC_FETCH_SITE' => 'cross-site', 'HTTP_SEC_FETCH_DEST' => 'image', 'HTTP_SEC_FETCH_MODE' => 'no-cors'], false],
    'link on another site' => [['HTTP_SEC_FETCH_SITE' => 'cross-site', 'HTTP_SEC_FETCH_DEST' => 'document'], false],
    'image in a post' => [['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_SEC_FETCH_DEST' => 'image', 'HTTP_SEC_FETCH_MODE' => 'no-cors'], false],
    'link in a comment' => [['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_SEC_FETCH_DEST' => 'document'], false],
    'address asked for directly' => [['HTTP_SEC_FETCH_SITE' => 'none', 'HTTP_SEC_FETCH_DEST' => 'document'], true],
    'script in a driven browser' => [['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_SEC_FETCH_DEST' => 'empty', 'HTTP_SEC_FETCH_MODE' => 'cors'], true],
    'a tool' => [['HTTP_SEC_FETCH_MODE' => null], true],
]);

test('another page cannot make a visitor look like a scraper', function (array $headers, bool $counts): void {
    $gate = checkGate('scout');
    for ($i = 0; $i < 120; $i++) {
        $gate->handle(view('/missing-'.$i.'.png', $headers), [], [], 1_000_000_000);
    }

    expect($gate->handle(view(), [], [], 1_000_001_000)?->status)->toBe($counts ? 403 : null);
})->with([
    'images on another site' => [['HTTP_SEC_FETCH_SITE' => 'cross-site', 'HTTP_SEC_FETCH_DEST' => 'image'], false],
    'requests by a script on another site' => [['HTTP_SEC_FETCH_SITE' => 'cross-site', 'HTTP_SEC_FETCH_DEST' => 'empty'], false],
    'a scraper' => [[], true],
    'a tool that copies the headers' => [['HTTP_SEC_FETCH_SITE' => 'cross-site', 'HTTP_SEC_FETCH_DEST' => 'image', 'HTTP_USER_AGENT' => 'python-requests/2.31'], true],
]);

test('one IPv6 network holds one mark, so it cannot push others out or step aside', function (): void {
    $suspects = new Suspects(new FileStateStore);
    $suspects->mark('8.8.4.4', 1_000);
    for ($i = 1; $i <= 2100; $i++) {
        $suspects->mark('2001:db8:1:2::'.dechex($i), 1_000);
    }

    expect((new FileStateStore)->get('siteinel.suspects'))->toHaveCount(2)
        ->and($suspects->has('8.8.4.4', 1_001))->toBeTrue()
        ->and($suspects->has('2001:db8:1:2:ffff::1', 1_001))->toBeTrue()
        ->and($suspects->has('2001:db8:1:3::1', 1_001))->toBeFalse();
});

test('a tool that goes fast gets a captcha, a slow one does not', function (): void {
    $gate = checkGate('scout');
    $tool = ['HTTP_USER_AGENT' => 'Go-http-client/2.0', 'HTTP_ACCEPT_LANGUAGE' => null, 'HTTP_SEC_FETCH_MODE' => null];
    $statuses = [];
    for ($i = 0; $i < 22; $i++) {
        $statuses[] = $gate->handle(view('/post-'.$i.'/', $tool), [], [], 1_000_000_000 + $i * 1000)?->status;
        expect($gate->handle(view('/post-'.$i.'/', ['REMOTE_ADDR' => '8.8.8.8'] + $tool), [], [], 1_000_000_000 + $i * 30_000))->toBeNull();
    }

    expect(array_filter(array_slice($statuses, 0, 20)))->toBe([])->and($statuses[20])->toBe(403);
});
