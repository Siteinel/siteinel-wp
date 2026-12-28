<?php

use Siteinel\WP\Core\Challenge\AppChallengeRenderer;
use Siteinel\WP\Core\Support\VisitorText;
use Siteinel\WP\Gate\Gate;

test('the gate speaks the visitor language', function () {
    $server = ['HTTP_ACCEPT_LANGUAGE' => 'es-ES,es;q=0.9'];
    expect(Gate::language($server))->toBe('es')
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
