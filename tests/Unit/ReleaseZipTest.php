<?php

test('every file the plugin loads without a check is in the released zip', function (): void {
    $root = dirname(__DIR__, 2);
    $ignored = [];
    foreach (file($root.'/.gitattributes', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (str_ends_with($line, ' export-ignore')) {
            $ignored[] = substr($line, 1, -strlen(' export-ignore'));
        }
    }
    expect($ignored)->toContain('bin', 'tests', 'includes/class-siteinel-demo-seed.php');

    $source = (string) file_get_contents($root.'/includes/class-siteinel.php');
    preg_match_all("#^\t\trequire_once .*'([a-z/.-]+)';#m", $source, $always);
    expect($always[1])->not->toBeEmpty()->and(array_intersect($always[1], $ignored))->toBe([]);
});

test('translation files stay out of the released zip: WordPress.org delivers them', function (): void {
    $lines = file(dirname(__DIR__, 2).'/.gitattributes', FILE_IGNORE_NEW_LINES);

    expect($lines)->toContain('/languages/*.po export-ignore', '/languages/*.mo export-ignore')->not->toContain('/languages export-ignore');
});

test('the version is the same everywhere it is written', function (): void {
    $root = dirname(__DIR__, 2);
    $plugin = (string) file_get_contents($root.'/siteinel.php');
    preg_match('/^ \* Version: +(\S+)/m', $plugin, $header);
    preg_match("/'SITEINEL_VERSION', '([^']+)'/", $plugin, $constant);
    preg_match('/^Stable tag: (\S+)/m', (string) file_get_contents($root.'/README.txt'), $stable);

    expect($constant[1])->toBe($header[1])->and($stable[1])->toBe($header[1]);
});
