<?php

/**
 * The API address and its development override (no WordPress bootstrap).
 *
 *   php bin/assert-api-base.php
 *
 * @package Siteinel
 */

declare(strict_types=1);

if ( PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg' ) {
	header( 'HTTP/1.1 403 Forbidden' );
	echo 'CLI only.';
	exit( 1 );
}

define( 'ABSPATH', __DIR__ . '/' );

require_once dirname( __DIR__ ) . '/gate/Config.php';

$failures = 0;

$assert = static function ( bool $ok, string $message ) use ( &$failures ): void {
	if ( $ok ) {
		fwrite( STDOUT, "OK  {$message}\n" );
		return;
	}

	++$failures;
	fwrite( STDERR, "FAIL {$message}\n" );
};

$assert(
	Siteinel\WP\Gate\Config::apiBase() === 'https://api.siteinel.app/api/v1',
	'production address is fixed in code'
);

define( 'SITEINEL_API_BASE', 'https://from-constant.test/api/v1/' );
$assert(
	Siteinel\WP\Gate\Config::apiBase() === 'https://from-constant.test/api/v1',
	'SITEINEL_API_BASE in wp-config.php overrides it for development'
);

exit( $failures > 0 ? 1 : 0 );
