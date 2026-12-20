<?php

use Siteinel\WP\Core\Challenge\AppChallengeRenderer;
use Siteinel\WP\Core\Challenge\L0Renderer;
use Siteinel\WP\Core\IpList\BlockEntry;
use Siteinel\WP\Core\IpList\IpList;
use Siteinel\WP\Core\IpList\Policy;
use Siteinel\WP\Gate\Config;
use Siteinel\WP\Gate\FileListStore;
use Siteinel\WP\Gate\Gate;

const PWN = '\'");pwn()//</title></textarea></script><script>pwn()</script><img src=x onerror=pwn()>';

function attackedGate(array $rules = ['/']): Gate
{
    $store = new FileListStore(sys_get_temp_dir().'/siteinel-injection-'.getmypid().'.php');
    $store->save((new IpList(1, '2026-12-08T00:00:00Z', 'snapshot', [BlockEntry::fromArray(['cidr' => '198.51.100.0/24', 'confidence' => 0.8, 'category' => 'ai_crawler', 'confirmed' => false])], [], Policy::defaults()))->toArray());

    return new Gate(new Config(['site_secret' => str_repeat('a', 64), 'plan' => 'no_account', 'block_confirmed' => false, 'enabled' => true, 'ai_disallowed_paths' => $rules, 'ip_header' => 'x-forwarded-for']), $store);
}

afterAll(fn () => @unlink(sys_get_temp_dir().'/siteinel-injection-'.getmypid().'.php'));

/** Values of every kind PHP can hand over, also where text is expected. */
function oddValues(): array
{
    return [PWN, "\xff\xfe\x80", "\0", "a\r\nX-Pwn: 1", "' OR 1=1 --", '<?php pwn(); ?>', '${pwn()}', '../../etc/passwd', str_repeat('A', 20000), str_repeat("\u{1F600}", 500), '%', '%ff', '', '-1', '1e999', ['x'], ['a' => ['b' => 'c']], null, 7, true];
}

// The gate lets a visitor in when it fails itself, so nothing a visitor sends may make it fail.
test('no input of a bot makes the gate fail open', function (): void {
    $base = ['REMOTE_ADDR' => '8.8.4.4', 'REQUEST_URI' => '/a', 'REQUEST_METHOD' => 'POST', 'HTTP_USER_AGENT' => 'GPTBot/1.2', 'SCRIPT_FILENAME' => '/var/www/index.php'];
    $gate = attackedGate();
    foreach (oddValues() as $value) {
        $text = is_string($value) ? $value : '';
        foreach (['REQUEST_URI' => '/'.$text, 'HTTP_USER_AGENT' => 'GPTBot/1.2 '.$text, 'HTTP_X_FORWARDED_FOR' => $value, 'HTTP_REFERER' => $value, 'HTTP_ORIGIN' => $value, 'HTTP_SIGNATURE_AGENT' => $value, 'HTTP_ACCEPT_LANGUAGE' => $value, 'HTTP_HOST' => $value, 'QUERY_STRING' => $value] as $name => $sent) {
            expect($gate->handle([$name => $sent] + $base, [], [], 1_000_000)?->status)->toBe(403, $name.json_encode($value, JSON_PARTIAL_OUTPUT_ON_ERROR));
        }
        $fields = array_fill_keys([L0Renderer::FIELD_TOKEN, L0Renderer::FIELD_ANSWER, L0Renderer::FIELD_SOUND, AppChallengeRenderer::FIELD_ID, AppChallengeRenderer::FIELD_ANSWER, AppChallengeRenderer::FIELD_TYPED, Gate::REPORT_FIELD, 'page', 'rest_route', 'p'], $value);
        expect($gate->handle($base, ['siteinel_allow' => $value, 'wordpress_logged_in_x' => $value], $fields, 1_000_000)?->status)->toBe(403);
    }
});

test('a challenge page shows nothing of the request as code, and posts only to this site', function (): void {
    foreach (oddValues() as $value) {
        $text = is_string($value) ? $value : '';
        foreach (['/a?x='.$text, '/'.$text, '//evil.example/'.$text, '/\\evil.example', 'javascript:pwn()', 'https://evil.example/'] as $uri) {
            $server = ['REMOTE_ADDR' => '198.51.100.9', 'REQUEST_URI' => $uri, 'REQUEST_METHOD' => 'POST', 'HTTP_USER_AGENT' => 'x'.$text, 'HTTP_HOST' => 'evil.example'];
            $response = attackedGate([])->handle($server, [], [L0Renderer::FIELD_TOKEN => $value, L0Renderer::FIELD_ANSWER => $value], 1_000_000);
            expect($response?->body)->not->toBeNull()->not->toContain('<script>pwn')->not->toContain('<img src=x');
            preg_match_all('/action="([^"]*)"/', $response->body, $actions);
            foreach ($actions[1] as $action) {
                expect(preg_match('~^/(?![/\\\\])~', html_entity_decode($action)))->toBe(1, $action);
            }
            expect(preg_grep('/[\r\n]/', $response->headers))->toBe([]);
        }
    }
});

test('a challenge from the App is shown as text too', function (): void {
    foreach (['single', 'multi', 'ordered'] as $mode) {
        $html = AppChallengeRenderer::render(['renderer' => 'challenge.light.click', 'challenge_id' => PWN, 'payload' => ['mode' => $mode, 'prompt' => PWN, 'items' => [PWN, ['x']], 'options' => [PWN, 'red'], 'colors' => true]], '/a"><script>pwn()</script>', str_repeat('a', 64), PWN);
        expect($html)->not->toBeNull()->not->toContain('<script>pwn')->not->toContain('<img src=x');
    }
});
