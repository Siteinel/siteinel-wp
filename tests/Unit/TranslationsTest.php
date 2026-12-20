<?php

use Siteinel\WP\Core\Challenge\AppChallengeRenderer;
use Siteinel\WP\Core\Support\VisitorText;
use Siteinel\WP\Gate\Gate;

/** @return array<string, string> msgid => msgstr (first form), from a .po file */
function poEntries(string $file): array
{
    $entries = [];
    $text = (string) file_get_contents($file);
    preg_match_all('/^(?:msgctxt "(?:[^"\\\\]|\\\\.)*"\n)?msgid ((?:"(?:[^"\\\\]|\\\\.)*"\n)+)(?:msgid_plural (?:"(?:[^"\\\\]|\\\\.)*"\n)+)?msgstr(?:\[0\])? ((?:"(?:[^"\\\\]|\\\\.)*"\n)+)/m', $text, $m, PREG_SET_ORDER);
    $join = fn (string $lines): string => stripcslashes(implode('', array_map(fn ($l) => substr($l, 1, -1), array_filter(explode("\n", $lines)))));
    foreach ($m as $entry) {
        $entries[$join($entry[1])] = $join($entry[2]);
    }
    unset($entries['']);

    return $entries;
}

/** @return list<string> */
function printfTokens(string $text): array
{
    preg_match_all('/%(?:\d+\$)?[sd]/', $text, $m);
    $tokens = array_map(fn (string $t): string => preg_replace('/^%\d+\$/', '%', $t), $m[0]);
    sort($tokens);

    return $tokens;
}

test('every shipped language translates every string, with the same placeholders', function (string $locale) {
    $dir = dirname(__DIR__, 2).'/languages';
    $template = poEntries($dir.'/siteinel.pot');
    $po = poEntries($dir."/siteinel-{$locale}.po");

    expect($template)->not->toBeEmpty()
        ->and(array_values(array_diff(array_keys($template), array_keys($po))))->toBe([])
        ->and($dir."/siteinel-{$locale}.mo")->toBeFile()
        ->and(filemtime($dir."/siteinel-{$locale}.mo"))->toBeGreaterThanOrEqual(filemtime($dir."/siteinel-{$locale}.po") - 5);
    foreach ($template as $english => $_) {
        expect($po[$english])->not->toBe('', $english)
            ->and(printfTokens($po[$english]))->toBe(printfTokens($english), "{$locale}: {$english}");
    }
})->with(array_values(Siteinel_i18n::SHIPPED));

test('a regional locale gets the shipped file of its language', function (string $locale, ?string $file) {
    $dir = dirname(__DIR__, 2).'/languages';
    expect(Siteinel_i18n::fallback_file($locale, $dir))->toBe($file === null ? null : $dir.'/'.$file);
})->with([
    ['es_MX', 'siteinel-es_ES.mo'],
    ['de_DE_formal', 'siteinel-de_DE.mo'],
    ['de_CH', 'siteinel-de_DE.mo'],
    ['fr_CA', 'siteinel-fr_FR.mo'],
    ['pt_PT', 'siteinel-pt_BR.mo'],
    ['it_IT', null],   // Has its own file: WordPress loads it.
    ['ja', null],
    ['en_US', null],
    ['nl_NL', null],
    ['../../etc', null],
    ['', null],
]);

test('the gate speaks the visitor language', function () {
    $server = ['HTTP_ACCEPT_LANGUAGE' => 'es-ES,es;q=0.9'];
    expect(Gate::language($server))->toBe('es')
        ->and(Gate::refusal($server)->body)->toBe("Acceso denegado.\n")
        ->and(Gate::refusal([])->body)->toBe("Access denied.\n")
        ->and(Gate::language(['HTTP_ACCEPT_LANGUAGE' => ['x']]))->toBe('en');
});

test('App challenges are drawn with the words around them in the visitor language', function () {
    $minted = ['challenge_id' => 'ch_1', 'renderer' => 'challenge.medium.pick', 'payload' => ['mode' => 'multi', 'prompt' => 'pick the fruit', 'options' => ['apple', 'car']]];
    $html = AppChallengeRenderer::render($minted, 'https://example.com/', str_repeat('k', 64), 'That was not right. Please try again.', 'de');

    expect($html)->toContain('<html lang="de">')
        ->toContain('<title>Kurze Prüfung</title>')
        ->toContain('Das war nicht richtig. Bitte versuchen Sie es erneut.')
        ->toContain('>Weiter</button>')
        ->toContain('aria-label="Auswahl 1"')
        ->toContain('Bild nicht sichtbar?')
        ->and(AppChallengeRenderer::render($minted, 'https://example.com/', str_repeat('k', 64), null, '"><x>'))->toContain('<html lang="en">');
    expect(VisitorText::get('Continue', 'de'))->toBe('Weiter');
});
