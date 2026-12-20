<?php

test('the gate and bundled core never call mbstring', function (): void {
    $users = [];
    foreach (['gate', 'lib/siteinel-core'] as $dir) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/'.$dir, FilesystemIterator::SKIP_DOTS)) as $file) {
            if (preg_match('/\bmb_[a-z_]+\s*\(/', (string) file_get_contents((string) $file)) === 1) {
                $users[] = (string) $file;
            }
        }
    }

    expect($users)->toBe([]);
});

test('on PHP without mbstring a flagged visitor is still challenged and queued', function (): void {
    $dir = sys_get_temp_dir().'/siteinel-nomb-'.bin2hex(random_bytes(6));
    $script = tempnam(sys_get_temp_dir(), 'siteinel');
    $root = var_export(dirname(__DIR__, 2), true);
    file_put_contents($script, "<?php define('ABSPATH', '/'); define('SITEINEL_DATA_DIR', ".var_export($dir, true).");
require {$root}.'/includes/class-siteinel-autoloader.php';
Siteinel_Autoloader::register({$root}.'/lib/siteinel-core');
".<<<'PHP'
use Siteinel\WP\Core\Behavior\{Event, EventType};
use Siteinel\WP\Core\IpList\{BlockEntry, IpList, Policy};
use Siteinel\WP\Core\Challenge\AppChallengeRenderer;
use Siteinel\WP\Gate\{Config, EscalationStore, FileListStore, FileStateStore, Gate};
Config::write(['plan' => 'sentinel']);
(new FileListStore)->save((new IpList(1, '2026-12-08T00:00:00Z', 'snapshot', [BlockEntry::fromArray(['cidr' => '203.0.113.0/24', 'confidence' => 0.99, 'category' => 'ai_crawler', 'confirmed' => true])], [], Policy::defaults()))->toArray());
$server = ['REMOTE_ADDR' => '203.0.113.5', 'REQUEST_URI' => '/', 'REQUEST_METHOD' => 'POST', 'HTTP_USER_AGENT' => "Agent \xFF"];
$events = [Event::make(EventType::cases()[0], '8.8.4.4', "Agent \xFF", '/a', 1000)];
(new EscalationStore(new FileStateStore))->queue('8.8.4.4', "Agent \xFF", $events, 1000);
echo json_encode([
    'mbstring' => function_exists('mb_substr'),
    'challenged' => Gate::fromGlobals($server, [], [AppChallengeRenderer::FIELD_ID => 'x', AppChallengeRenderer::FIELD_ANSWER => 'blue'], 1_000_000)?->headers['X-Siteinel'] ?? null,
    'queued' => array_keys((new EscalationStore(new FileStateStore))->pending(1000, 5)),
]);
PHP);
    exec(escapeshellarg(PHP_BINARY).' -d disable_functions=mb_substr,mb_scrub,mb_strlen '.escapeshellarg($script).' 2>/dev/null', $out);
    array_map('unlink', array_merge(glob($dir.'/*') ?: [], glob($dir.'/.h*') ?: [], [$script]));
    @rmdir($dir);

    expect(json_decode((string) end($out), true))->toBe(['mbstring' => false, 'challenged' => 'challenge', 'queued' => ['8.8.4.4']]);
});
