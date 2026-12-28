<?php

use Brain\Monkey\Functions;
use Siteinel\WP\Gate\Config;
use Siteinel\WP\Gate\DataDir;
use Siteinel\WP\Gate\FileCounterStore;

beforeEach(function (): void {
    $this->base = sys_get_temp_dir().'/siteinel-datadir-'.uniqid();
    mkdir($this->base, 0755, true);
    $this->key = str_repeat('a1', 16);
    $this->dir = $this->base.'/siteinel/'.$this->key;
});

afterEach(fn () => exec('rm -rf '.escapeshellarg($this->base)));

test('the data is in the uploads folder of the site, under its random key', function (): void {
    Functions\when('wp_upload_dir')->justReturn(['basedir' => $this->base]);
    Functions\when('get_option')->alias(fn (string $name) => $name === DataDir::KEY_OPTION ? $this->key : false);

    expect(DataDir::ofSite())->toBe($this->dir);
});

test('the folder and its parent are closed to the web', function (): void {
    expect(Config::protect($this->dir))->toBeTrue();
    foreach ([$this->dir, dirname($this->dir)] as $dir) {
        expect($dir.'/index.php')->toBeFile()->and((string) file_get_contents($dir.'/.htaccess'))->toContain('denied');
    }
    expect(file_exists($this->base.'/.htaccess'))->toBeFalse()   // The uploads folder itself is not ours.
        ->and(Config::protect('s3://bucket/uploads/siteinel/'.$this->key))->toBeFalse()
        ->and(Config::protect(''))->toBeFalse();
});

test('before WordPress has loaded, each site of a network finds its own folder', function (): void {
    $server = fn (string $host, string $uri): array => ['HTTP_HOST' => $host, 'REQUEST_URI' => $uri];
    DataDir::noteSite($this->dir, 'example.com', '/', '/data/main');
    DataDir::noteSite($this->dir, 'example.com', '/shop/', '/data/shop');
    DataDir::noteSite($this->dir, 'blog.example.com', '/', '/data/blog');
    DataDir::noteSite($this->dir, 'example.com', '/plain/', '');   // A site where Siteinel is not active.
    $find = fn (string $host, string $uri): string => DataDir::early($this->dir, $server($host, $uri), true);

    expect($find('example.com', '/about/?x=/shop/'))->toBe('/data/main')
        ->and($find('example.com', '/shop/cart/1/2/3/?a=b'))->toBe('/data/shop')
        ->and($find('EXAMPLE.com:443', '/Shop'))->toBe('/data/shop')
        ->and($find('example.com', '/plain/page'))->toBe('')
        ->and(DataDir::isNoted($this->dir, 'example.com', '/plain/'))->toBeTrue()
        ->and($find('blog.example.com', '/shop/'))->toBe('/data/blog')
        ->and($find('www.example.com', '/shop/'))->toBe('/data/shop')
        ->and($find('other.test', '/'))->toBe('')
        ->and($find('../../etc', '/../../'))->toBe('')
        ->and(DataDir::early($this->dir, [], true))->toBe('')
        ->and(DataDir::early($this->dir, $server('any.test', '/'), false))->toBe($this->dir);
});

test('moving keeps the settings, list and database, and removes the old folder', function (): void {
    $old = $this->base.'/old';
    mkdir($old.'/counters', 0755, true);
    foreach (['config.php', 'siteinel-ab.sqlite', 'siteinel-ab.sqlite-wal', 'countries.bin', 'lock-setup.php', 'index.php', '.htaccess', 'counters/x.php'] as $file) {
        file_put_contents($old.'/'.$file, $file);
    }

    expect(DataDir::move($old, $this->dir))->toBeTrue()->and(is_dir($old))->toBeFalse();
    foreach (['config.php', 'siteinel-ab.sqlite', 'siteinel-ab.sqlite-wal', 'countries.bin'] as $file) {
        expect((string) file_get_contents($this->dir.'/'.$file))->toBe($file);
    }
    expect(DataDir::move($old, $this->dir))->toBeFalse();   // Nothing left to move.
});

test('deleting removes only what is Siteinel\'s', function (): void {
    Config::protect($this->dir);
    DataDir::noteSite($this->dir, 'example.com', '/', '/x');
    file_put_contents($this->dir.'/config.php', 'x');
    mkdir($this->base.'/siteinel/photos');
    file_put_contents($this->base.'/siteinel/photos/config.php', 'the owner\'s');

    DataDir::deleteRoot($this->base.'/siteinel');
    expect(is_dir($this->dir))->toBeFalse()->and($this->base.'/siteinel/photos/config.php')->toBeFile();

    exec('rm -rf '.escapeshellarg($this->base.'/siteinel/photos'));
    DataDir::deleteRoot($this->base.'/siteinel');
    expect(is_dir($this->base.'/siteinel'))->toBeFalse();
});

test('the name of a counter file does not give the address away', function (): void {
    (new FileCounterStore($this->base))->hit('203.0.113.5', 'all', 60, 1_000);

    $file = basename((glob($this->base.'/*.php') ?: [''])[0], '.php');
    expect($file)->toHaveLength(64)->not->toBe(hash('sha256', '203.0.113.5'))->not->toBe(sha1('203.0.113.5'));
});
