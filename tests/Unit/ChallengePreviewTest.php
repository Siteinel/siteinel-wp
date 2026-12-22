<?php

use Brain\Monkey\Functions;
use Siteinel\WP\Core\Api\ApiClient;
use Siteinel\WP\Core\Api\ClientConfig;
use Siteinel\WP\Core\Api\FailureType;
use Siteinel\WP\Core\Api\TransportException;
use Siteinel\WP\Core\Api\TransportResponse;
use Siteinel\WP\Core\Challenge\AppChallengeRenderer;
use Siteinel\WP\Core\Challenge\L0ChallengeService;
use Siteinel\WP\Core\Challenge\L0Renderer;
use Siteinel\WP\Core\State\InMemoryStateStore;
use Siteinel\WP\Gate\Config;
use Siteinel\WP\Gate\FileStateStore;

const TRY_URL = 'https://example.com/wp-admin/admin-post.php?action=siteinel_try_challenge';

beforeEach(function (): void {
    Functions\when('get_option')->alias(fn (string $name, $default = false) => $name === 'siteinel_connected' ? true : $default);
    Functions\when('admin_url')->alias(fn ($p = '') => 'https://example.com/wp-admin/'.$p);
    Functions\when('esc_url')->returnArg();
    Functions\when('wp_parse_url')->alias(fn ($u, $c = -1) => parse_url($u, $c));
    Config::write(['plan' => 'scout']);
    (new FileStateStore)->forget('siteinel.behavior_buffer');
    $this->transport = new QueueTransport;
    Siteinel_Sync::$client = new ApiClient(new ClientConfig('https://api.siteinel.test/api/v1', 'example.com', 'wp', '1.0.0-test'), $this->transport, new InMemoryStateStore);
    Siteinel_Sync::client()->credentials()->store('sec-1', str_repeat('s', 64));
});

afterEach(function (): void {
    Siteinel_Sync::$client = null;
});

test('dynamic levels are offered on paid plans only, and cannot be forced', function (string $plan, bool $paid): void {
    $available = array_keys(array_filter(array_column(Siteinel_Challenge_Preview::levels($plan), 'available')));

    expect($available)->toBe($paid ? [0, 1, 2, 3, 4] : [0, 4]);
    if (! $paid) {
        expect(Siteinel_Challenge_Preview::page('hard', $plan, TRY_URL, [], 1_000_000))->toContain('Not part of your plan')
            ->and($this->transport->sent)->toBe([]);
    }
})->with([['no_account', false], ['free_account', false], ['scout', true], ['sentinel', true]]);

test('the basic captcha can be solved, and the solution is worth nothing on the live site', function (): void {
    $html = Siteinel_Challenge_Preview::page('l0', 'no_account', TRY_URL, [], 1_000_000);
    expect($html)->toContain('Preview: what a suspected AI visitor sees')->toContain('action="'.htmlspecialchars(TRY_URL));

    preg_match('/name="'.L0Renderer::FIELD_TOKEN.'" value="([^"]+)"/', $html, $token);
    preg_match_all('/name="'.L0Renderer::FIELD_ANSWER.'" value="([^"]+)"/', $html, $options);
    $results = array_map(fn (string $o): string => Siteinel_Challenge_Preview::page('l0', 'no_account', TRY_URL, [L0Renderer::FIELD_TOKEN => html_entity_decode($token[1]), L0Renderer::FIELD_ANSWER => html_entity_decode($o)], 1_005_000), $options[1]);

    expect(count(array_filter($results, fn (string $r): bool => str_contains($r, '<h1>Passed</h1>'))))->toBe(1)
        ->and(count(array_filter($results, fn (string $r): bool => str_contains($r, 'That was not right'))))->toBe(count($results) - 1)
        ->and((new FileStateStore)->get('siteinel.behavior_buffer'))->toBeNull();

    $live = new L0ChallengeService(Config::load()->values['site_secret']);
    foreach ($options[1] as $option) {
        expect($live->verify(html_entity_decode($token[1]), html_entity_decode($option), Siteinel_Challenge_Preview::PREVIEW_IP, 1_005_000)->passed)->toBeFalse();
    }
});

test('a dynamic challenge is minted for the documentation address, and a passed answer is confirmed', function (): void {
    $minted = ['challenge_id' => '3f0f6bb0-0000-4000-8000-000000000000', 'renderer' => 'challenge.medium.pick', 'payload' => ['mode' => 'single', 'prompt' => 'Click "x".', 'options' => ['x', 'y']]];
    $this->transport->queue = [new TransportResponse(201, (string) json_encode($minted)), new TransportResponse(200, '{"passed":true}')];

    expect(Siteinel_Challenge_Preview::page('medium', 'scout', TRY_URL, [], 1_000_000))->toContain('<svg')->not->toContain('&quot;x&quot;')
        ->and(Siteinel_Challenge_Preview::page('medium', 'scout', TRY_URL, [AppChallengeRenderer::FIELD_ID => $minted['challenge_id'], AppChallengeRenderer::FIELD_ANSWER => 'x'], 1_005_000))->toContain('<h1>Passed</h1>')
        ->and(json_decode($this->transport->sent[0]['body'], true))->toMatchArray(['ip' => '192.0.2.1', 'level' => 'medium']);
});

test('every level offers sound instead of the picture', function (): void {
    foreach (['l0' => 'no_account', 'hard' => 'scout'] as $level => $plan) {
        expect(Siteinel_Challenge_Preview::page($level, $plan, TRY_URL, [L0Renderer::FIELD_SOUND => '1'], 1_000_000))->toContain('<audio controls');
    }
    expect($this->transport->sent)->toBe([]);
});

test('it explains what happens when the App does not answer, and what a block looks like', function (): void {
    $this->transport->queue = [new TransportException(FailureType::Timeout)];

    expect(Siteinel_Challenge_Preview::page('hard', 'scout', TRY_URL, [], 1_000_000))->toContain('Siteinel did not answer')
        ->and(Siteinel_Challenge_Preview::page('block', 'no_account', TRY_URL, [], 1_000_000))->toContain('one line of text')->not->toContain('protected against AI bots by')->toContain('Preview: what')
        ->and(Siteinel_Challenge_Preview::page('nonsense', 'scout', TRY_URL, [], 1_000_000))->toContain('Not part of your plan');

    Functions\when('get_option')->alias(fn (string $name, $default = false) => $name === Siteinel_Settings::BLOCKED_PAGE ? '1' : $default);
    expect(Siteinel_Challenge_Preview::page('block', 'no_account', TRY_URL, [], 1_000_000))->toContain('protected against AI bots by')->toContain('Preview: what');
});
