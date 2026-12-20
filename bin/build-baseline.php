<?php

/**
 * Release step: turn the App's Free snapshot into the baseline bundled in the plugin zip.
 *
 *   curl -s https://api.siteinel.app/api/v1/ip-list?... > snapshot.json   (signed client pull)
 *   php bin/build-baseline.php snapshot.json            # writes data/baseline-list.json
 *   php bin/build-baseline.php --empty                  # resets to an empty baseline
 *
 * The snapshot must be a full (non-delta) artifact; it is stored with scope "snapshot".
 * The baseline is read-only fallback for the gate: the list updater stores App deliveries in
 * wp-content/siteinel/list.php without consulting it, so its version never blocks an update.
 */
define('ABSPATH', __DIR__.'/');

require_once dirname(__DIR__).'/includes/class-siteinel-autoloader.php';
Siteinel_Autoloader::register(dirname(__DIR__).'/lib/siteinel-core');

use Siteinel\WP\Core\IpList\ArtifactParser;
use Siteinel\WP\Core\IpList\IpList;
use Siteinel\WP\Core\IpList\Policy;

$target = getenv('SITEINEL_BASELINE_TARGET') ?: dirname(__DIR__).'/data/baseline-list.json';
$arg = $argv[1] ?? '';

if ($arg === '--empty') {
    $list = new IpList(1, gmdate('Y-m-d\TH:i:s\Z'), 'snapshot', [], [], Policy::defaults());
} else {
    $data = is_readable($arg) ? json_decode((string) file_get_contents($arg), true) : null;
    $data = is_array($data) && is_array($data['list'] ?? null) ? $data['list'] : $data;
    $parsed = is_array($data) ? ArtifactParser::parse($data) : null;
    if ($parsed === null || $parsed['delta']) {
        fwrite(STDERR, "Usage: php bin/build-baseline.php <full-snapshot.json>|--empty\n");
        exit(1);
    }
    // Everybody can read this file: the App's own detection values stay out of it.
    $policy = $parsed['policy'] ?? Policy::defaults();
    $policy = new Policy($policy->version, $policy->mid, $policy->high, $policy->confirmed);
    $list = new IpList($parsed['version'], $parsed['generated_at'], 'snapshot', $parsed['block'], $parsed['allow'] ?? [], $policy, $parsed['ai_agents'] ?? []);
}

$json = json_encode($list->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
$tmp = $target.'.tmp';
if ($json === false || file_put_contents($tmp, $json."\n") !== strlen($json) + 1 || ! rename($tmp, $target)) {
    @unlink($tmp);
    fwrite(STDERR, "Could not write {$target}\n");
    exit(1);
}
fwrite(STDOUT, sprintf("Baseline v%d with %d block / %d allow entries -> %s\n", $list->version, count($list->toArray()['block']), count($list->toArray()['allow']), $target));
