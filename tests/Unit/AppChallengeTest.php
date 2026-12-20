<?php

use Siteinel\WP\Core\Api\ApiClient;
use Siteinel\WP\Core\Api\ClientConfig;
use Siteinel\WP\Core\Api\FailureType;
use Siteinel\WP\Core\Api\TransportException;
use Siteinel\WP\Core\Api\TransportResponse;
use Siteinel\WP\Core\Challenge\AllowToken;
use Siteinel\WP\Core\Challenge\AppChallengeRenderer;
use Siteinel\WP\Core\Challenge\L0Renderer;
use Siteinel\WP\Core\IpList\BlockEntry;
use Siteinel\WP\Core\IpList\IpList;
use Siteinel\WP\Core\IpList\Policy;
use Siteinel\WP\Core\State\InMemoryStateStore;
use Siteinel\WP\Gate\Config;
use Siteinel\WP\Gate\FileListStore;
use Siteinel\WP\Gate\Gate;

const APP_SECRET = 'site-secret-site-secret-site-secret-0123';

beforeEach(function (): void {
    $this->transport = new QueueTransport;
    $state = new InMemoryStateStore;
    $this->client = new ApiClient(new ClientConfig('https://api.siteinel.test/api/v1', 'example.com', 'wp', '1.0.0-test'), $this->transport, $state);
    $this->client->credentials()->store('sec-1', str_repeat('s', 64));
});

function appGate(ApiClient $client, string $plan = 'scout'): Gate
{
    $store = new FileListStore;
    $store->save((new IpList(3, '2026-12-08T00:00:00Z', 'full', [
        BlockEntry::fromArray(['cidr' => '198.51.100.0/24', 'confidence' => 0.8, 'category' => 'ai_crawler', 'confirmed' => false]),
    ], [], Policy::defaults()))->toArray());

    return new Gate(new Config(['site_secret' => APP_SECRET, 'plan' => $plan, 'block_confirmed' => false, 'enabled' => true]), $store, null, null, $client);
}

function minted(string $renderer = 'challenge.medium.pick', array $payload = []): TransportResponse
{
    return new TransportResponse(201, (string) json_encode([
        'challenge_id' => '9b2f6f3e-1c1d-4d39-9a0e-5f7f2b1c0a11', 'level' => 'medium', 'renderer' => $renderer,
        'payload' => $payload ?: ['mode' => 'multi', 'prompt' => 'Select all the tools.', 'options' => ['hammer', 'otter', 'wrench', 'plum']],
    ]));
}

test('a paid site shows an App-minted challenge at the decision level', function (): void {
    $this->transport->queue = [minted()];

    $response = appGate($this->client)->handle(['REMOTE_ADDR' => '198.51.100.9', 'REQUEST_URI' => '/pricing'], [], [], 1_000_000_000);

    expect($response->status)->toBe(403)
        ->and($response->body)->toContain(AppChallengeRenderer::FIELD_ID)->not->toContain('tools')->not->toContain('hammer')->toContain('type="checkbox"')->toContain('Use sound instead')
        ->and($response->headers['Cache-Control'])->toContain('no-store')
        ->and($this->transport->sent[0]['url'])->toEndWith('/challenge/mint');
});

test('a correct answer verified by the App sets the allow cookie for the App ttl', function (): void {
    $this->transport->queue = [new TransportResponse(200, (string) json_encode(['passed' => true, 'reason' => 'passed', 'allow_ttl' => 900]))];

    $response = appGate($this->client)->handle(['REMOTE_ADDR' => '198.51.100.9', 'REQUEST_URI' => '/pricing', 'REQUEST_METHOD' => 'POST'], [], [AppChallengeRenderer::FIELD_ID => '9b2f6f3e-1c1d-4d39-9a0e-5f7f2b1c0a11', AppChallengeRenderer::FIELD_ANSWER => ['hammer', 'wrench']], 1_000_000_000_000);

    expect($response->status)->toBe(303)
        ->and($response->cookies[AllowToken::COOKIE]['expires'])->toBe(1_000_000_000 + 900)
        ->and(appGate($this->client)->handle(['REMOTE_ADDR' => '198.51.100.9', 'REQUEST_URI' => '/'], [AllowToken::COOKIE => $response->cookies[AllowToken::COOKIE]['value']], [], 1_000_000_010_000))->toBeNull();
});

test('a wrong answer gets a fresh App challenge', function (): void {
    $this->transport->queue = [new TransportResponse(200, (string) json_encode(['passed' => false, 'reason' => 'wrong_answer'])), minted()];

    $response = appGate($this->client)->handle(['REMOTE_ADDR' => '198.51.100.9', 'REQUEST_URI' => '/', 'REQUEST_METHOD' => 'POST'], [], [AppChallengeRenderer::FIELD_ID => 'x', AppChallengeRenderer::FIELD_ANSWER => 'otter'], 1_000_000_000_000);

    expect($response->status)->toBe(403)->and($response->body)->toContain('not right')->toContain(AppChallengeRenderer::FIELD_ID);
});

test('an unreachable App falls back to the local L0, never a block', function (): void {
    $this->transport->queue = [new TransportException(FailureType::Timeout)];
    $response = appGate($this->client)->handle(['REMOTE_ADDR' => '198.51.100.9', 'REQUEST_URI' => '/'], [], [], 1_000_000_000);
    expect($response->body)->toContain(L0Renderer::FIELD_TOKEN);

    $this->transport->queue = [new TransportException(FailureType::Connect)];
    $verify = appGate($this->client)->handle(['REMOTE_ADDR' => '198.51.100.9', 'REQUEST_URI' => '/', 'REQUEST_METHOD' => 'POST'], [], [AppChallengeRenderer::FIELD_ID => 'x', AppChallengeRenderer::FIELD_ANSWER => 'a'], 1_000_000_000);
    expect($verify->body)->toContain(L0Renderer::FIELD_TOKEN);
});

test('an unknown renderer falls back to L0 and is reported as unsupported_renderer', function (): void {
    $this->transport->queue = [minted('challenge.xl.drag')];

    $response = appGate($this->client)->handle(['REMOTE_ADDR' => '198.51.100.9', 'REQUEST_URI' => '/'], [], [], 1_000_000_000);

    expect($response->body)->toContain(L0Renderer::FIELD_TOKEN)
        ->and(array_column($this->client->failures()->pending(), 'endpoint'))->toContain('challenge/render:unsupported_renderer:challenge.xl.drag');
});

test('Free sites never call the App for a challenge', function (): void {
    $response = appGate($this->client, 'free_account')->handle(['REMOTE_ADDR' => '198.51.100.9', 'REQUEST_URI' => '/'], [], [], 1_000_000_000);

    expect($response->body)->toContain(L0Renderer::FIELD_TOKEN)->and($this->transport->sent)->toBe([])
        ->and(Gate::appClient(new Config(['site_secret' => APP_SECRET, 'plan' => 'free_account', 'block_confirmed' => false, 'enabled' => true])))->toBeNull();
});

/** What the buttons or boxes of a page send. */
function choices(string $html): array
{
    preg_match_all('/(?:name="siteinel_ch_answer(?:\[\])?" value|data-v)="(s1-[^"]+)"/', $html, $m);

    return $m[1];
}

test('each renderer draws its mode, keeps the answers out of the code and rejects unknown shapes', function (): void {
    $render = fn (string $renderer, array $payload): ?string => AppChallengeRenderer::render(['challenge_id' => 'c1', 'renderer' => $renderer, 'payload' => $payload], '/', APP_SECRET);
    $click = $render('challenge.light.click', ['mode' => 'single', 'prompt' => 'Click the red button.', 'options' => ['red', 'blue'], 'colors' => true]);
    $sequence = $render('challenge.hard.sequence', ['mode' => 'ordered', 'prompt' => 'Click the words in alphabetical order.', 'options' => ['river', 'apple']]);
    $count = $render('challenge.medium.pick', ['mode' => 'single', 'prompt' => 'How many times does "plum" appear?', 'items' => ['plum', 'plum'], 'options' => ['1', '2']]);

    foreach ([$click, $sequence, $count] as $html) {
        $code = strtolower((string) preg_replace('~<style>.*?</style>~s', '', $html));
        expect($code)->not->toMatch('/\b(red|blue|river|apple|plum|alphabetical)\b/')->toContain('use sound instead');
        expect(choices($html))->toHaveCount(2);
    }
    expect($click)->toMatch('/background:rgb\(\d+,\d+,\d+\)/')
        ->and($sequence)->toContain('<noscript>')
        ->and(substr_count($count, '<span><svg'))->toBe(2)
        ->and($render('challenge.light.click', ['mode' => 'drag', 'options' => ['a']]))->toBeNull();
});

test('text without a drawing is shown as escaped text', function (): void {
    $html = AppChallengeRenderer::render(['challenge_id' => 'c1', 'renderer' => 'challenge.light.click', 'payload' => ['mode' => 'single', 'prompt' => 'Klick <script>x</script>', 'options' => ['Öl', 'b']]], '/', APP_SECRET);

    expect($html)->toContain('>Öl</button>')->toContain('&lt;script&gt;')->not->toContain('<script>x');
});

test('the App gets the plain words of sealed choices, and nothing for forged ones', function (): void {
    $html = AppChallengeRenderer::render(['challenge_id' => 'c1', 'renderer' => 'challenge.hard.sequence', 'payload' => ['mode' => 'ordered', 'prompt' => 'In order', 'options' => ['ice cream', 'apple', 'river', '42']]], '/', APP_SECRET);
    $answer = fn (mixed $value, string $secret = APP_SECRET): string => AppChallengeRenderer::answerFrom([AppChallengeRenderer::FIELD_ANSWER => $value], $secret);

    expect($answer(implode(',', choices($html))))->toBe('ice cream,apple,river,42')
        ->and($answer(array_slice(choices($html), 1, 2)))->toBe('apple,river')
        ->and($answer(choices($html)[0], 'another-site'))->toBe('')
        ->and($answer(str_repeat('a', 5000)))->toBe('')
        ->and($answer(['a', 'b']))->toBe('a,b');
});

test('a sequence typed without JavaScript is sent like a clicked one', function (string $typed, string $sent): void {
    // Without JavaScript the empty click field is submitted as well.
    expect(AppChallengeRenderer::answerFrom([AppChallengeRenderer::FIELD_ANSWER => '', AppChallengeRenderer::FIELD_TYPED => $typed], APP_SECRET))->toBe($sent);
})->with([
    'commas' => ['apple,cloud,river', 'apple,cloud,river'],
    'commas and spaces' => [' apple, cloud , river. ', 'apple,cloud,river'],
    'spaces' => ['apple cloud  river', 'apple,cloud,river'],
    'semicolons' => ['91; 55; 12', '91,55,12'],
    'dashes' => ['91 - 55 - 12', '91,55,12'],
    'arrows' => ['91 > 55 > 12', '91,55,12'],
    'full-width commas' => ['91，55，12', '91,55,12'],
    'options with a space' => ['ice cream, river', 'ice cream,river'],
    'only separators' => [' , ', ''],
]);

test('a clicked answer is sent as is', function (): void {
    expect(AppChallengeRenderer::answerFrom([AppChallengeRenderer::FIELD_ANSWER => 'ice cream,river'], APP_SECRET))->toBe('ice cream,river')
        ->and(AppChallengeRenderer::answerFrom([AppChallengeRenderer::FIELD_ANSWER => 'a', AppChallengeRenderer::FIELD_TYPED => ' '], APP_SECRET))->toBe('a');
});
