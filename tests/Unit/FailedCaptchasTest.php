<?php

use Siteinel\WP\Core\Api\ApiClient;
use Siteinel\WP\Core\Api\ClientConfig;
use Siteinel\WP\Core\Api\TransportResponse;
use Siteinel\WP\Core\Behavior\EventBuffer;
use Siteinel\WP\Core\Behavior\InMemoryCounterStore;
use Siteinel\WP\Core\Challenge\AllowToken;
use Siteinel\WP\Core\Challenge\AppChallengeRenderer;
use Siteinel\WP\Core\Challenge\L0ChallengeService;
use Siteinel\WP\Core\Challenge\L0Renderer;
use Siteinel\WP\Core\IpList\BlockEntry;
use Siteinel\WP\Core\IpList\IpList;
use Siteinel\WP\Core\IpList\Policy;
use Siteinel\WP\Core\State\InMemoryStateStore;
use Siteinel\WP\Gate\BehaviorRecorder;
use Siteinel\WP\Gate\Config;
use Siteinel\WP\Gate\FailedCaptchas;
use Siteinel\WP\Gate\FileListStore;
use Siteinel\WP\Gate\Gate;
use Siteinel\WP\Gate\Response;
use Siteinel\WP\Gate\Suspects;

const CAPTCHA_SECRET = '0123456789abcdef0123456789abcdef0123456789abcdef';
const CAPTCHA_NOW = 1_800_000_000;

beforeEach(function (): void {
    $this->state = new InMemoryStateStore;
    $this->counters = new InMemoryCounterStore;
    $this->captchas = new FailedCaptchas($this->state);
    $list = new FileListStore;
    $list->save((new IpList(3, '2026-12-08T00:00:00Z', 'full', [
        BlockEntry::fromArray(['cidr' => '198.51.100.0/24', 'confidence' => 0.8, 'category' => 'ai_crawler', 'confirmed' => false]),
    ], [], Policy::defaults()))->toArray());
    $this->gate = fn (array $config = [], ?ApiClient $app = null): Gate => new Gate(
        new Config($config + ['site_secret' => CAPTCHA_SECRET, 'plan' => $app === null ? 'free_account' : 'scout', 'block_confirmed' => false, 'enabled' => true]),
        $list, new BehaviorRecorder($this->state, $this->counters, true), null, $app, new Suspects($this->state), null, $this->captchas,
    );
    $this->visit = fn (string $ip, int $at = CAPTCHA_NOW, array $server = [], array $config = [], array $cookies = []): string => verdict(($this->gate)($config)->handle($server + ['REMOTE_ADDR' => $ip, 'REQUEST_URI' => '/pricing', 'HTTP_USER_AGENT' => 'Mozilla/5.0 Firefox/145.0'], $cookies, [], $at * 1000));
    $this->answer = function (string $ip, bool $right = false, int $at = CAPTCHA_NOW, array $server = [], array $config = [], int $age = 5): string {
        $challenge = (new L0ChallengeService(CAPTCHA_SECRET))->issue($ip, ($at - $age) * 1000);
        $verify = fn (string $option): bool => in_array((new L0ChallengeService(CAPTCHA_SECRET))->verify($challenge->token, $option, $ip, $at * 1000)->reason, ['passed', 'expired'], true);
        $options = array_values(array_filter($challenge->values, fn (string $option): bool => $verify($option) === $right));

        return verdict(($this->gate)($config)->handle($server + ['REMOTE_ADDR' => $ip, 'REQUEST_URI' => '/pricing', 'REQUEST_METHOD' => 'POST', 'HTTP_USER_AGENT' => 'Mozilla/5.0 Firefox/145.0'], [], [L0Renderer::FIELD_TOKEN => $challenge->token, L0Renderer::FIELD_ANSWER => $options[0]], $at * 1000));
    };
});

function verdict(?Response $response): string
{
    return $response?->headers['X-Siteinel'] ?? 'allow';
}

test('five wrong captchas in a day close the site to the address for 24 hours', function (): void {
    foreach ([0, 3600, 7200, 10800] as $after) {
        expect(($this->answer)('198.51.100.9', at: CAPTCHA_NOW + $after))->toBe('challenge');
    }
    $fifth = CAPTCHA_NOW + 14400;
    expect(($this->answer)('198.51.100.9', at: $fifth))->toBe('block')
        ->and(($this->visit)('198.51.100.9', $fifth + 1))->toBe('block')
        // A right answer comes too late, and others are not affected.
        ->and(($this->answer)('198.51.100.9', true, $fifth + 10))->toBe('block')
        ->and(($this->visit)('198.51.100.10', $fifth + 1))->toBe('challenge')
        ->and(($this->visit)('198.51.100.9', $fifth + 86399))->toBe('block')
        ->and(($this->visit)('198.51.100.9', $fifth + 86400))->toBe('challenge')
        // Then it counts from the start.
        ->and(($this->answer)('198.51.100.9', at: $fifth + 86401))->toBe('challenge');
});

test('an address that is only suspected stays blocked when the suspicion is over', function (): void {
    (new Suspects($this->state))->mark('8.8.4.4', CAPTCHA_NOW);
    foreach (range(1, 5) as $i) {
        $last = ($this->answer)('8.8.4.4', at: CAPTCHA_NOW + $i);
    }
    expect($last)->toBe('block')->and(($this->visit)('8.8.4.4', CAPTCHA_NOW + 7200))->toBe('block');
});

test('wrong answers spread over more than a day, or with a right one in between, do not block', function (): void {
    foreach (range(0, 9) as $i) {
        expect(($this->answer)('198.51.100.9', at: CAPTCHA_NOW + $i * 21601))->toBe('challenge');
    }
    foreach ([1, 2] as $round) {
        foreach (range(1, 4) as $i) {
            expect(($this->answer)('198.51.100.20'))->toBe('challenge');
        }
        expect(($this->answer)('198.51.100.20', true))->toBe('pass');
    }
});

test('late answers, answers sent by another site and visitors who passed do not count', function (): void {
    foreach (range(1, 6) as $i) {
        expect(($this->answer)('198.51.100.9', true, age: 4000))->toBe('challenge')
            ->and(($this->answer)('198.51.100.9', server: ['HTTP_SEC_FETCH_SITE' => 'cross-site']))->toBe('challenge');
    }
    expect($this->captchas->blockedUntil('198.51.100.9', CAPTCHA_NOW))->toBeNull()
        ->and(($this->answer)('198.51.100.9', true, server: ['HTTP_SEC_FETCH_SITE' => 'cross-site']))->toBe('challenge');

    $this->captchas->failed('198.51.100.9', CAPTCHA_NOW);
    $cookie = [AllowToken::COOKIE => (new AllowToken(CAPTCHA_SECRET))->issue('198.51.100.9', CAPTCHA_NOW)];
    foreach (range(1, 5) as $i) {
        $this->captchas->failed('198.51.100.9', CAPTCHA_NOW);
    }
    expect(($this->visit)('198.51.100.9'))->toBe('block')->and(($this->visit)('198.51.100.9', cookies: $cookie))->toBe('allow');
});

test('search engines, shared addresses and sites that turned it off are left alone', function (): void {
    $fail = function (string $ip): void {
        foreach (range(1, 5) as $i) {
            $this->captchas->failed($ip, CAPTCHA_NOW);
        }
    };
    foreach (['66.249.66.1', '10.0.0.5', '198.51.100.9'] as $ip) {
        $fail($ip);
    }
    $list = new FileListStore;
    $data = $list->load();
    $data['allow'] = [['cidr' => '66.249.64.0/19', 'category' => 'search_engine', 'operator' => 'google']];
    $list->save($data);

    expect(($this->visit)('66.249.66.1', server: ['HTTP_USER_AGENT' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)']))->toBe('allow')
        ->and(($this->visit)('10.0.0.5'))->toBe('allow')
        ->and(($this->visit)('198.51.100.9', config: ['block_failed_captchas' => false]))->toBe('challenge')
        // A proxy the owner did not set up: every visitor comes from its address.
        ->and(($this->visit)('198.51.100.9', server: ['HTTP_CF_CONNECTING_IP' => '8.8.4.4']))->toBe('challenge')
        ->and(($this->visit)('198.51.100.9'))->toBe('block');
    foreach (range(1, 6) as $i) {
        expect(($this->answer)('198.51.100.30', server: ['HTTP_X_FORWARDED_FOR' => '8.8.4.'.$i]))->toBe('challenge');
    }
    expect(($this->visit)('198.51.100.30'))->toBe('challenge');
});

test('wrong answers to challenges of the App count too', function (): void {
    $transport = new QueueTransport;
    $client = new ApiClient(new ClientConfig('https://api.siteinel.test/api/v1', 'example.com', 'wp', '1.0.0-test'), $transport, new InMemoryStateStore);
    $client->credentials()->store('sec-1', str_repeat('s', 64));
    $send = function (string $reason) use ($transport, $client): string {
        $transport->queue = [new TransportResponse(200, (string) json_encode(['passed' => $reason === 'passed', 'reason' => $reason]))];

        return verdict(($this->gate)([], $client)->handle(['REMOTE_ADDR' => '198.51.100.9', 'REQUEST_URI' => '/', 'REQUEST_METHOD' => 'POST'], [], [AppChallengeRenderer::FIELD_ID => 'x', AppChallengeRenderer::FIELD_ANSWER => 'otter'], CAPTCHA_NOW * 1000));
    };

    foreach (['wrong_answer', 'too_fast', 'wrong_answer', 'wrong_answer', 'expired', 'already_used', 'ip_mismatch'] as $reason) {
        expect($send($reason))->toBe('challenge');
    }
    expect($send('passed'))->toBe('pass');
    foreach (range(1, 4) as $i) {
        expect($send('wrong_answer'))->toBe('challenge');
    }
    expect($send('wrong_answer'))->toBe('block');
});

test('the block is reported with its end, once an hour', function (): void {
    foreach (range(1, 5) as $i) {
        ($this->answer)('198.51.100.9');
    }
    ($this->visit)('198.51.100.9', CAPTCHA_NOW + 60);
    ($this->visit)('198.51.100.9', CAPTCHA_NOW + 4000);

    $events = array_values(array_filter((new EventBuffer($this->state, 60))->drain(CAPTCHA_NOW), fn (array $e): bool => $e['type'] === 'list_block'));
    expect(array_column($events, 'meta'))->toBe(array_fill(0, 2, ['failed_captchas' => 5, 'until' => CAPTCHA_NOW + 86400]));
});

test('after a reset the address is checked like any other', function (): void {
    foreach (range(1, 5) as $i) {
        ($this->answer)('198.51.100.9');
    }
    expect(($this->visit)('198.51.100.9'))->toBe('block');
    $this->captchas->reset('198.51.100.9', CAPTCHA_NOW + 60);

    // On the list, so it gets a captcha again, and the count starts over.
    expect(($this->visit)('198.51.100.9', CAPTCHA_NOW + 61))->toBe('challenge')
        ->and($this->state->get('siteinel.failed_captchas'))->toBe([]);
    foreach (range(1, 4) as $i) {
        expect(($this->answer)('198.51.100.9', at: CAPTCHA_NOW + 70))->toBe('challenge');
    }
    expect(($this->answer)('198.51.100.9', at: CAPTCHA_NOW + 70))->toBe('block');
});

test('a reset that arrives late leaves what came after it', function (): void {
    $later = CAPTCHA_NOW + 3600;
    foreach (range(1, 5) as $i) {
        $this->captchas->failed('198.51.100.9', $later);
        $i < 4 && $this->captchas->failed('198.51.100.20', $i < 3 ? CAPTCHA_NOW : $later);
    }
    foreach (['198.51.100.9', '198.51.100.20', '198.51.100.99'] as $ip) {
        $this->captchas->reset($ip, CAPTCHA_NOW);
    }
    expect($this->captchas->blockedUntil('198.51.100.9', $later))->toBe($later + 86400)
        ->and($this->state->get('siteinel.failed_captchas')['198.51.100.20'])->toBe(['failed' => [$later], 'until' => 0]);

    // The clocks of the App and the site differ a little.
    $this->captchas->reset('198.51.100.9', $later - 200);
    expect($this->captchas->blockedUntil('198.51.100.9', $later))->toBeNull();
});

test('a reset takes the suspicion off too, unless it is newer', function (): void {
    $suspects = new Suspects($this->state);
    $suspects->mark('8.8.4.4', CAPTCHA_NOW);
    $suspects->mark('8.8.8.8', CAPTCHA_NOW);
    $suspects->reset('8.8.4.4', CAPTCHA_NOW - 1000);
    expect(($this->visit)('8.8.4.4'))->toBe('challenge');
    $suspects->reset('8.8.4.4', CAPTCHA_NOW);
    expect(($this->visit)('8.8.4.4'))->toBe('allow')->and(($this->visit)('8.8.8.8'))->toBe('challenge');
});

test('IPv6 visitors count per network, and the store stays bounded', function (): void {
    foreach (range(1, 5) as $i) {
        $until = $this->captchas->failed('2606:4700:1:2::'.$i, CAPTCHA_NOW);
    }
    expect($until)->toBe(CAPTCHA_NOW + 86400)
        ->and($this->captchas->blockedUntil('2606:4700:1:2:ffff::9', CAPTCHA_NOW))->not->toBeNull()
        ->and($this->captchas->blockedUntil('2606:4700:1:3::1', CAPTCHA_NOW))->toBeNull()
        // One dual-stack server must not put every IPv4 visitor in one basket.
        ->and($this->captchas->failed('::ffff:8.8.4.4', CAPTCHA_NOW))->toBeNull()
        ->and(array_keys($this->state->get('siteinel.failed_captchas')))->toBe(['2606:4700:1:2::/64', '8.8.4.4']);

    $this->captchas->failed('8.8.8.8', CAPTCHA_NOW + 90000);
    expect(array_keys($this->state->get('siteinel.failed_captchas')))->toBe(['8.8.8.8']);
});

test('a made-up header does not get around the rule, and nobody else is blocked with it', function (): void {
    $fake = ['HTTP_X_FORWARDED_FOR' => '8.8.8.8'];
    foreach (range(1, 4) as $i) {
        expect(($this->answer)('198.51.100.30', server: $fake))->toBe('challenge');
    }
    expect(($this->answer)('198.51.100.30', server: $fake))->toBe('block')
        ->and(($this->visit)('198.51.100.30', server: $fake))->toBe('block')
        // Others behind the same unknown proxy, and the address that was named, are not blocked.
        ->and(($this->visit)('198.51.100.30', server: ['HTTP_X_FORWARDED_FOR' => '8.8.4.4']))->toBe('challenge')
        ->and(($this->visit)('198.51.100.30'))->toBe('challenge')
        ->and($this->captchas->blockedUntil('8.8.8.8', CAPTCHA_NOW))->toBeNull();

    // Without an address in it, the header counts for nothing. The same when the owner says there is no proxy.
    foreach (range(1, 5) as $i) {
        ($this->answer)('198.51.100.31', server: ['HTTP_X_FORWARDED_FOR' => 'x'.$i]);
        $last = ($this->answer)('198.51.100.32', server: ['HTTP_X_FORWARDED_FOR' => '8.8.4.'.$i], config: ['ip_header' => 'none']);
    }
    expect(($this->visit)('198.51.100.31'))->toBe('block')->and($last)->toBe('block')->and(($this->visit)('198.51.100.32'))->toBe('block');

    // A reset of the address ends all of it.
    $this->captchas->reset('198.51.100.30', CAPTCHA_NOW);
    expect(($this->visit)('198.51.100.30', server: $fake))->toBe('challenge');
});

test('behind Cloudflare the visitor is blocked, not Cloudflare', function (): void {
    $through = static fn (string $ip): array => ['HTTP_CF_CONNECTING_IP' => $ip, 'HTTP_X_FORWARDED_FOR' => $ip];
    foreach (range(1, 5) as $i) {
        ($this->answer)('172.68.10.20', server: $through('198.51.100.40'));
    }
    expect(($this->visit)('172.68.99.1', server: $through('198.51.100.40')))->toBe('block')
        ->and(($this->visit)('172.68.10.20', server: $through('198.51.100.41')))->toBe('challenge');
});

test('a sender that makes up addresses does not push out the count of others', function (): void {
    foreach (range(1, 5) as $i) {
        $this->captchas->failed('8.8.8.8', CAPTCHA_NOW);
    }
    foreach (range(0, 2100) as $i) {
        $this->captchas->failed('198.51.100.30', CAPTCHA_NOW, long2ip(ip2long('9.0.0.0') + $i));
    }
    expect($this->captchas->blockedUntil('8.8.8.8', CAPTCHA_NOW))->not->toBeNull();
});
