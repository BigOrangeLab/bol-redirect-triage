<?php
/**
 * Minimal WordPress stand-ins for the pure-PHP helper tests.
 *
 * phpcs:ignoreFile -- test scaffolding, not plugin code.
 */

// Command line only: never run if a deploy leaves this folder in a web root.
if ( 'cli' !== PHP_SAPI ) {
	http_response_code( 404 );
	exit;
}

define( 'ABSPATH', __DIR__ . '/' );

function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}

require dirname( __DIR__ ) . '/includes/class-bol-redirect-triage-urls.php';
require dirname( __DIR__ ) . '/includes/class-bol-redirect-triage-proposal-schema.php';
