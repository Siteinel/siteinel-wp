<?php

use Brain\Monkey;

uses()
    ->beforeEach(function (): void {
        Monkey\setUp();
        // Pass-through for the common escaping/i18n helpers.
        Monkey\Functions\stubTranslationFunctions();
        Monkey\Functions\stubEscapeFunctions();
        Monkey\Functions\stubs([
            'home_url' => fn (string $path = ''): string => 'https://example.com'.$path,
            'untrailingslashit' => fn (string $s): string => rtrim($s, '/\\'),
            'wp_json_encode' => fn ($data) => json_encode($data),
            'plugin_dir_path' => fn (string $file): string => dirname($file).'/',
            'is_multisite' => fn (): bool => false,
            'get_current_screen' => fn () => (object) ['id' => 'settings_page_siteinel'],
            'is_wp_error' => fn ($thing): bool => $thing instanceof WP_Error,
            'wp_delete_file' => fn (string $file) => @unlink($file),
            'wp_is_writable' => fn (string $path): bool => is_writable($path),
            'wp_mkdir_p' => fn (string $dir): bool => is_dir($dir) || @mkdir($dir, 0755, true),
            'sanitize_text_field' => fn ($s): string => is_string($s) ? trim(strip_tags($s)) : '',
            'wp_strip_all_tags' => fn (string $s): string => trim(strip_tags($s)),
            'sanitize_key' => fn (string $s): string => (string) preg_replace('/[^a-z0-9_\-]/', '', strtolower($s)),
        ]);
    })
    ->afterEach(fn () => Monkey\tearDown())
    ->in('Unit');
