<?php

use Brain\Monkey\Functions;
use Siteinel\WP\Gate\Config;

test('activation and setting changes are mirrored into the gate config', function (): void {
    Functions\when('get_option')->alias(fn (string $name, $default = false) => match ($name) {
        'siteinel_plan' => 'scout',
        Siteinel_Settings::BLOCK_CONFIRMED => '1',
        default => $default,
    });

    Siteinel_Gate_Sync::sync();
    $config = Config::load();
    expect($config->values['plan'])->toBe('scout')->and($config->values['block_confirmed'])->toBeTrue()->and($config->values['enabled'])->toBeTrue();

    Siteinel_Gate_Sync::disable();
    expect(Config::load()->values['enabled'])->toBeFalse()
        ->and(Config::load()->values['site_secret'])->toBe($config->values['site_secret']);
});

test('a plan change alone rewrites the gate config', function (): void {
    Brain\Monkey\Actions\expectAdded('update_option_siteinel_plan')->once();
    Brain\Monkey\Actions\expectAdded('add_option_siteinel_plan')->once();

    Siteinel_Gate_Sync::register();

    expect(Mockery::getContainer()->mockery_getExpectationCount())->toBeGreaterThanOrEqual(2);
});
