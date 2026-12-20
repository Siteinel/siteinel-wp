<?php

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

$root = dirname(__DIR__, 2);

test('the bundled core is fully prefixed and guarded', function () use ($root): void {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/lib/siteinel-core', FilesystemIterator::SKIP_DOTS));
    $count = 0;
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $code = (string) file_get_contents($file->getPathname());
        expect($code)->not->toContain('Siteinel\\Core\\')
            ->and($code)->toContain('namespace Siteinel\\WP\\Core')
            ->and($code)->toContain("defined('ABSPATH')");
        $count++;
    }

    expect($count)->toBeGreaterThan(50)
        ->and((string) file_get_contents($root.'/lib/siteinel-core/SOURCE'))->toMatch('/commit: [0-9a-f]{40}/');
});

test('the plugin autoloader loads prefixed core classes', function () use ($root): void {
    Siteinel_Autoloader::register($root.'/lib/siteinel-core');
    Siteinel_Autoloader::load('Siteinel\\WP\\Core\\Signing\\CanonicalJson');

    expect(class_exists('Siteinel\\WP\\Core\\Signing\\CanonicalJson', false))->toBeTrue()
        ->and(Siteinel_Core_Bridge::available())->toBeTrue()
        ->and(Siteinel_Core_Bridge::default_policy()->high)->toBe(0.70);
});

test('booting announces the core when it is available', function (): void {
    Siteinel_Core_Bridge::boot();

    expect(Actions\did('siteinel_core_loaded'))->toBe(1);
});

test('confirmed bots get a hard challenge unless the site opts in to 403', function (): void {
    Functions\when('get_option')->justReturn(false);
    expect(Siteinel_Settings::block_confirmed())->toBeFalse();

    Functions\when('get_option')->justReturn('1');
    expect(Siteinel_Settings::block_confirmed())->toBeTrue();
});
