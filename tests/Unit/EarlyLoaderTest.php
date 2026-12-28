<?php

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/siteinel-loader-'.uniqid();
    mkdir($this->dir.'/wp-content', 0755, true);
    $this->loader = new Siteinel_Early_Loader($this->dir.'/wp-content', $this->dir.'/wp-content/mu-plugins', '/srv/www/wp-content/plugins/siteinel/gate/bootstrap.php', "/srv/www/o'brien/uploads/siteinel/abc");
});

afterEach(function (): void {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($this->dir);
});

test('on a site without a page cache it installs only the MU loader', function (): void {
    expect($this->loader->install())->toBe(['mu' => true, 'advanced_cache' => 'missing']);

    $mu = (string) file_get_contents($this->loader->mu_path());
    expect($mu)->toContain("require_once '/srv/www/wp-content/plugins/siteinel/gate/bootstrap.php'")
        ->toContain("define( 'SITEINEL_EARLY_DIR', '/srv/www/o\\'brien/uploads/siteinel/abc' )")
        ->and(file_exists($this->loader->advanced_cache_path()))->toBeFalse()
        ->and(shell_exec('php -l '.escapeshellarg($this->loader->mu_path()).' 2>&1'))->toContain('No syntax errors');
});

test('the drop-in of older versions is removed, so a cache plugin can be set up', function (): void {
    file_put_contents($this->loader->advanced_cache_path(), "<?php\n".Siteinel_Early_Loader::OWN_MARKER.". Managed by the Siteinel plugin.\n");

    expect($this->loader->install()['advanced_cache'])->toBe('missing')->and(file_exists($this->loader->advanced_cache_path()))->toBeFalse();
});

test('it chains into another plugin\'s advanced-cache.php ahead of its code, once', function (): void {
    $theirs = "<?php\n// WP Rocket advanced cache\ndefine( 'WP_ROCKET_ADVANCED_CACHE', true );\nserve_cached_page();\n";
    file_put_contents($this->loader->advanced_cache_path(), $theirs);

    expect($this->loader->install()['advanced_cache'])->toBe('chained');
    $this->loader->install();

    $code = (string) file_get_contents($this->loader->advanced_cache_path());
    expect(substr_count($code, Siteinel_Early_Loader::BEGIN))->toBe(1)
        ->and(strpos($code, 'gate/bootstrap.php'))->toBeLessThan(strpos($code, 'serve_cached_page'))
        ->and($this->loader->status()['cache_plugin'])->toBe('wp-rocket');
});

test('a regenerated cache file gets the hook back', function (): void {
    file_put_contents($this->loader->advanced_cache_path(), "<?php\n// W3 Total Cache\n");
    $this->loader->install();
    file_put_contents($this->loader->advanced_cache_path(), "<?php\n// W3 Total Cache regenerated\n");

    expect($this->loader->status()['advanced_cache'])->toBe('foreign')
        ->and($this->loader->install()['advanced_cache'])->toBe('chained');
});

test('uninstall removes only what Siteinel added', function (): void {
    $theirs = "<?php\n// WP SUPER CACHE\n\$x = 1;\n";
    file_put_contents($this->loader->advanced_cache_path(), $theirs);
    $this->loader->install();

    $this->loader->uninstall();

    expect((string) file_get_contents($this->loader->advanced_cache_path()))->toBe($theirs)
        ->and(file_exists($this->loader->mu_path()))->toBeFalse();

    unlink($this->loader->advanced_cache_path());
    $this->loader->install();
    $this->loader->uninstall();
    expect(file_exists($this->loader->advanced_cache_path()))->toBeFalse();
});

test('an unwritable cache file is reported, not overwritten', function (): void {
    file_put_contents($this->loader->advanced_cache_path(), "<?php\n// LiteSpeed cache\n");
    chmod($this->loader->advanced_cache_path(), 0444);

    expect($this->loader->install()['advanced_cache'])->toBe('unwritable')
        ->and(Siteinel_Early_Loader::notice_for(['mu' => true, 'advanced_cache' => 'foreign', 'cache_plugin' => 'litespeed-cache', 'wp_cache' => true]))->toContain('not writable');
    chmod($this->loader->advanced_cache_path(), 0644);
});

test('drop-in writes are atomic: the file is replaced, never truncated in place', function (): void {
    $original = "<?php\n// WP Rocket\n";
    file_put_contents($this->loader->advanced_cache_path(), $original);
    // A request that already opened the drop-in keeps reading the complete old file: only a
    // rename (not an in-place rewrite) guarantees that, on every filesystem.
    $reader = fopen($this->loader->advanced_cache_path(), 'r');

    $this->loader->install();

    expect(stream_get_contents($reader))->toBe($original)
        ->and((string) file_get_contents($this->loader->advanced_cache_path()))->toContain('Siteinel early gate')
        ->and(glob($this->dir.'/wp-content/*.tmp'))->toBe([]);
    fclose($reader);
});

test('LiteSpeed server cache gets its own guidance', function (): void {
    expect(Siteinel_Early_Loader::notice_for(['mu' => true, 'advanced_cache' => 'chained', 'cache_plugin' => 'litespeed-cache', 'wp_cache' => true]))->toContain('LiteSpeed')
        ->and(Siteinel_Early_Loader::notice_for(['mu' => true, 'advanced_cache' => 'chained', 'cache_plugin' => 'wp-rocket', 'wp_cache' => true]))->toBe('');
});

test('the gate behind the hook still answers a flagged visitor on a cache-hit path', function (): void {
    // The drop-in runs before the cache plugin serves: simulate that ordering end to end.
    $content = $this->dir.'/wp-content';
    $gate = $content.'/gate.php';
    file_put_contents($gate, "<?php\n\$GLOBALS['siteinel_ran'] = true;\n");
    $loader = new Siteinel_Early_Loader($content, $content.'/mu-plugins', $gate, $content);
    file_put_contents($loader->advanced_cache_path(), "<?php\n// WP Rocket\n\$GLOBALS['cache_served'] = empty(\$GLOBALS['siteinel_ran']) ? 'before-gate' : 'after-gate';\n");
    $loader->install();

    include $loader->advanced_cache_path();

    expect($GLOBALS['cache_served'])->toBe('after-gate');
});
