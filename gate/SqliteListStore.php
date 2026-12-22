<?php

namespace Siteinel\WP\Gate;

if (! defined('ABSPATH')) {
    exit;
}

use Siteinel\WP\Core\Ip\Cidr;
use Siteinel\WP\Core\Ip\IpAddress;
use Siteinel\WP\Core\IpList\IpList;
use Siteinel\WP\Core\IpList\ListStore;

/**
 * The current IP list in the plugin's database. The gate asks for one visitor's entries (forIp), so
 * the cost of a request does not grow with the list. Until the App delivers a list, reads fall back
 * to the bundled baseline, like FileListStore.
 */
final class SqliteListStore implements ListStore
{
    public function __construct(private \SQLite3 $db, private ?ListStore $fallback = null) {}

    public function load(): ?array
    {
        $header = $this->header();
        if ($header === null) {
            return $this->fallback?->load();
        }
        $list = ['block' => [], 'allow' => []];
        $rows = $this->db->query('SELECT kind, entry FROM ranges');
        while ($rows instanceof \SQLite3Result && is_array($row = $rows->fetchArray(SQLITE3_ASSOC))) {
            $list[$row['kind']][] = json_decode((string) $row['entry'], true);
        }

        return $this->complete($header, $list);
    }

    /** The list reduced to the entries that cover $ip, with the policy and every agent name. */
    public function forIp(string $ip): ?IpList
    {
        try {
            $header = $this->header();
            if ($header === null) {
                $data = $this->fallback?->load();

                return $data === null ? null : IpList::fromArray($data);
            }

            return IpList::fromArray($this->complete($header, $this->covering($header, $ip)));
        } catch (\SQLite3Exception) {
            $data = $this->fallback?->load(); // Damaged mid-flight: the bundled list still protects.

            return $data === null ? null : IpList::fromArray($data);
        }
    }

    /** @throws \RuntimeException when the list cannot be stored (see FileListStore::save) */
    public function save(array $list): void
    {
        try {
            Database::write($this->db, function () use ($list): void {
                $this->db->exec('DELETE FROM ranges');
                $this->db->exec('DELETE FROM agents');
                $prefixes = [4 => [], 6 => []];
                foreach (['block', 'allow'] as $kind) {
                    foreach ($list[$kind] ?? [] as $entry) {
                        $cidr = Cidr::parse((string) $entry['cidr']);
                        $prefixes[$cidr->version][$cidr->prefix] = true;
                        Database::run($this->db, 'INSERT OR REPLACE INTO ranges VALUES (?, ?, ?, ?)', [[$kind, SQLITE3_TEXT], [$cidr->network, SQLITE3_BLOB], [$cidr->prefix, SQLITE3_INTEGER], [self::json($entry), SQLITE3_TEXT]]);
                    }
                }
                foreach ($list['ai_agents'] ?? [] as $name) {
                    Database::run($this->db, 'INSERT OR IGNORE INTO agents VALUES (?)', [[(string) $name, SQLITE3_TEXT]]);
                }
                $header = array_diff_key($list, ['block' => 1, 'allow' => 1, 'ai_agents' => 1]);
                // The prefix lengths in use, so a lookup asks only for networks that can exist.
                $header['prefixes'] = array_map('array_keys', $prefixes);
                Database::run($this->db, 'INSERT OR REPLACE INTO list VALUES (1, ?)', [[self::json($header), SQLITE3_TEXT]]);
            });
        } catch (\Throwable $e) {
            throw new \RuntimeException('siteinel_list_not_saved', 0, $e); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- not output.
        }
    }

    /**
     * @param  array<string, mixed>  $header
     * @return array{block: list<mixed>, allow: list<mixed>}
     */
    private function covering(array $header, string $ip): array
    {
        $found = ['block' => [], 'allow' => []];
        $address = IpAddress::tryParse($ip);
        if ($address === null) {
            return $found;
        }
        foreach ($header['prefixes'][$address->version] ?? [] as $prefix) {
            $rows = Database::run($this->db, "SELECT kind, entry FROM ranges WHERE kind IN ('block', 'allow') AND network = ? AND prefix = ?", [[Cidr::mask($address->packed, (int) $prefix), SQLITE3_BLOB], [(int) $prefix, SQLITE3_INTEGER]]);
            while (is_array($row = $rows->fetchArray(SQLITE3_ASSOC))) {
                $found[(string) $row['kind'] === 'allow' ? 'allow' : 'block'][] = json_decode((string) $row['entry'], true);
            }
        }

        return $found;
    }

    /** @return array<string, mixed>|null */
    private function header(): ?array
    {
        $raw = $this->db->querySingle('SELECT header FROM list WHERE id = 1');
        $header = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($header) ? $header : null;
    }

    /**
     * @param  array<string, mixed>  $header
     * @param  array<string, mixed>  $ranges
     * @return array<string, mixed>
     */
    private function complete(array $header, array $ranges): array
    {
        unset($header['prefixes']);
        $agents = [];
        $rows = $this->db->query('SELECT name FROM agents');
        while ($rows instanceof \SQLite3Result && is_array($row = $rows->fetchArray(SQLITE3_NUM))) {
            $agents[] = (string) $row[0];
        }

        return $header + $ranges + ['ai_agents' => $agents];
    }

    private static function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }
}
