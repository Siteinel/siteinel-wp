<?php

use Brain\Monkey\Functions;
use Siteinel\WP\Core\IpList\BlockEntry;
use Siteinel\WP\Core\IpList\IpList;
use Siteinel\WP\Core\IpList\Policy;
use Siteinel\WP\Core\State\InMemoryStateStore;
use Siteinel\WP\Core\Support\VisitorText;
use Siteinel\WP\Gate\BlockedPage;
use Siteinel\WP\Gate\Config;
use Siteinel\WP\Gate\FailedCaptchas;
use Siteinel\WP\Gate\FileListStore;
use Siteinel\WP\Gate\Gate;
use Siteinel\WP\Gate\Response;

const BLOCKED_NOW = 1_800_000_000;

beforeEach(function (): void {
    $list = new FileListStore;
    $list->save((new IpList(3, '2026-12-08T00:00:00Z', 'full', [
        BlockEntry::fromArray(['cidr' => '198.51.100.0/24', 'confidence' => 1.0, 'category' => 'ai_crawler', 'confirmed' => true]),
    ], [], Policy::defaults()))->toArray());
    $this->captchas = new FailedCaptchas(new InMemoryStateStore);
    $this->visit = fn (array $server, array $config = []): ?Response => (new Gate(
        new Config($config + ['blocked_page' => true, 'site_secret' => str_repeat('0123456789abcdef', 3), 'plan' => 'free_account', 'block_confirmed' => true, 'enabled' => true, 'domain' => 'shop.example']),
        $list, captchas: $this->captchas,
    ))->handle($server + ['REMOTE_ADDR' => '8.8.4.4', 'REQUEST_URI' => '/pricing', 'HTTP_USER_AGENT' => 'Mozilla/5.0 Firefox/145.0', 'HTTP_ACCEPT' => 'text/html,application/xhtml+xml,*/*;q=0.8'], [], [], BLOCKED_NOW * 1000);
});

test('a blocked visitor reads why, who protects the site and where to appeal', function (array $server, array $config, string $why, string $text): void {
    foreach (range(1, 5) as $i) {
        $this->captchas->failed('8.8.8.8', BLOCKED_NOW);
    }
    $response = ($this->visit)($server, $config);
    $ip = $server['REMOTE_ADDR'] ?? '8.8.4.4';

    expect($response->status)->toBe(403)
        ->and($response->headers)->toMatchArray(['X-Siteinel' => 'block', 'Content-Type' => 'text/html; charset=utf-8', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow'])
        ->and($response->headers['Cache-Control'])->toContain('no-store')
        ->and($response->body)->toContain('This site is protected against AI bots by <a href="https://siteinel.app"')
        ->toContain($text)
        ->toContain('href="https://siteinel.app/appeal?site=shop.example&amp;ip='.$ip.'&amp;why='.$why.'"')
        ->toContain('Your IP address: '.$ip)
        // Works without scripts, and loads nothing.
        ->not->toContain('<script')->not->toContain(' src=')->not->toContain('url(');
})->with([
    'AI bot by name' => [['HTTP_USER_AGENT' => 'GPTBot/1.2'], [], 'agent', 'says that it is an AI bot'],
    'address on the list' => [['REMOTE_ADDR' => '198.51.100.9'], [], 'list', 'on a list of addresses that bots use'],
    'wrong captchas' => [['REMOTE_ADDR' => '8.8.8.8'], [], 'captcha', 'blocked on this site until 2027-01-16 08:00 UTC'],
    'search engine' => [['HTTP_USER_AGENT' => 'Googlebot/2.1'], ['block_search_engines' => true], 'search', 'closed to search engines'],
]);

test('a verdict of the App, or anything new, is a check', function (): void {
    expect(array_map(BlockedPage::why(...), ['escalation_hard', 'something_new']))->toBe(['check', 'check'])
        ->and(BlockedPage::response(['HTTP_ACCEPT' => 'text/html'], 'shop.example', '8.8.4.4', 'check')->body)->toContain('Your visit looked like that of a bot.')
        // No end of the block is known: no date from 1970.
        ->and(BlockedPage::response([], 'shop.example', '8.8.4.4', 'captcha')->body)->not->toContain('1970')->not->toContain('%s');
});

test('a program that does not ask for HTML gets plain text', function (array $accept): void {
    $response = ($this->visit)($accept + ['HTTP_USER_AGENT' => 'GPTBot/1.2']);

    expect($response->status)->toBe(403)
        ->and($response->headers['Content-Type'])->toBe('text/plain; charset=utf-8')
        ->and($response->body)->toStartWith("Access denied.\n")->not->toContain('<')
        ->toContain('https://siteinel.app/appeal?site=shop.example&ip=8.8.4.4&why=agent');
})->with([[['HTTP_ACCEPT' => '*/*']], [['HTTP_ACCEPT' => 'application/json']], [['HTTP_ACCEPT' => null]], [['HTTP_ACCEPT' => ['text/html']]]]);

test('nothing a visitor sends ends up as markup or as a link elsewhere', function (string $host, string $site): void {
    $evil = '"><script>alert(1)</script>';
    $response = ($this->visit)(['REMOTE_ADDR' => '198.51.100.9', 'HTTP_HOST' => $host, 'REQUEST_URI' => '/'.$evil, 'HTTP_USER_AGENT' => $evil, 'HTTP_ACCEPT_LANGUAGE' => $evil, 'HTTP_REFERER' => $evil], ['domain' => '']);
    preg_match('~href="(https://siteinel\.app/appeal[^"]*)"~', $response->body, $link);
    parse_str((string) parse_url(html_entity_decode($link[1]), PHP_URL_QUERY), $query);

    expect($response->body)->not->toContain('<script')->not->toContain('alert(1)')
        ->and($query)->toBe(($site === '' ? [] : ['site' => $site]) + ['ip' => '198.51.100.9', 'why' => 'list']);
})->with([
    ['shop.example', 'shop.example'], ['Shop.Example:8443', 'shop.example'], ['localhost', 'localhost'],
    ['"><script>alert(1)</script>', ''], ['shop.example/evil', ''], ["shop.example\r\nX-Evil: 1", ''], ["shop.example\n", ''], ['a.example&ip=1.1.1.1', ''], ['', ''], [str_repeat('a', 300), ''],
]);

test('what is shown is escaped even when it is not an address', function (): void {
    expect(BlockedPage::html('<b>', '<i>', '<u>', null, '"><p>'))->not->toContain('<b>')->not->toContain('<i>')->not->toContain('<u>')->not->toContain('lang=""');
});

test('the page is off until the owner turns it on', function (): void {
    $saved = [];
    Functions\when('get_option')->alias(function (string $name, $default = false) use (&$saved) {
        return $saved[$name] ?? $default;
    });
    expect(Siteinel_Settings::blocked_page())->toBeFalse();
    $saved[Siteinel_Settings::BLOCKED_PAGE] = '1';
    expect(Siteinel_Settings::blocked_page())->toBeTrue();
});

test('without the page, a blocked visitor reads one line', function (array $config): void {
    $response = ($this->visit)(['REMOTE_ADDR' => '198.51.100.9', 'HTTP_ACCEPT_LANGUAGE' => 'es'], $config);

    expect($response->body)->toBe("Acceso denegado.\n")->and($response->status)->toBe(403)
        ->and($response->headers['Content-Type'])->toBe('text/plain; charset=utf-8')->and($response->headers['X-Siteinel'])->toBe('block');
})->with(['turned off' => [['blocked_page' => false]], 'a config from before the setting' => [['blocked_page' => null]]]);

test('every text of the page is there in every language', function (): void {
    foreach (BlockedPage::texts() as $english => $translations) {
        expect(array_keys($translations))->toEqualCanonicalizing(array_values(array_diff(VisitorText::LANGUAGES, ['en'])), $english);
        foreach ($translations as $text) {
            expect(substr_count($text, '%s'))->toBe(substr_count($english, '%s'), $english);
        }
    }
    expect(($this->visit)(['HTTP_USER_AGENT' => 'GPTBot', 'HTTP_ACCEPT_LANGUAGE' => 'de-DE,de;q=0.9'])->body)
        ->toContain('<html lang="de">')->toContain('Zugriff verweigert.')->toContain('Einspruch gegen die Sperre')->not->toContain('Access denied')->not->toContain('Appeal');
});
