<?php
/**
 * Runs the plugin's unit tests: `composer test` or `php tests/run.php`.
 *
 * phpcs:ignoreFile -- test scaffolding, not plugin code.
 */

require __DIR__ . '/bootstrap.php';

$failures = 0;
$count    = 0;

function check( $condition, $label ) {
	global $failures, $count;
	++$count;
	if ( $condition ) {
		echo "ok   $label\n";
	} else {
		++$failures;
		echo "FAIL $label\n";
	}
}

$U = 'BOL_Redirect_Triage_Urls';

// query_post_id().
check( 123 === $U::query_post_id( '/?p=123', 'example.org' ), '/?p=123' );
check( 45 === $U::query_post_id( '/?page_id=45', 'example.org' ), '/?page_id=45' );
check( 7 === $U::query_post_id( '/index.php?p=7&preview=true', 'example.org' ), '/index.php?p=7 with extra args' );
check( 9 === $U::query_post_id( 'https://example.org/?p=9', 'example.org' ), 'absolute URL on own host' );
check( 9 === $U::query_post_id( 'https://EXAMPLE.org/?p=9', 'example.org' ), 'host compared case-insensitively' );
check( 0 === $U::query_post_id( 'https://other.org/?p=9', 'example.org' ), 'other host ignored' );
check( 0 === $U::query_post_id( '/recipes/?p=9', 'example.org' ), 'query on a non-root path ignored' );
check( 0 === $U::query_post_id( '/?p=abc', 'example.org' ), 'non-numeric ID ignored' );
check( 0 === $U::query_post_id( '/about/', 'example.org' ), 'pretty permalink not resolved here' );
check( 0 === $U::query_post_id( '', 'example.org' ), 'empty' );

// clean_target().
$t = $U::clean_target( '/recipes/oats/', 'example.org' );
check( $t && '/recipes/oats/' === $t['url'] && ! $t['external'], 'relative path kept' );
$t = $U::clean_target( 'https://example.org/a/b/?x=1#y', 'example.org' );
check( $t && '/a/b/?x=1#y' === $t['url'] && ! $t['external'], 'own absolute URL reduced to path, query and fragment kept' );
$t = $U::clean_target( 'https://example.org', 'example.org' );
check( $t && '/' === $t['url'], 'own home URL becomes /' );
$t = $U::clean_target( 'https://oldwayspt.org/x', 'example.org' );
check( $t && 'https://oldwayspt.org/x' === $t['url'] && $t['external'], 'external URL kept whole' );
check( null === $U::clean_target( '//evil.example/x', 'example.org' ), 'protocol-relative refused' );
check( null === $U::clean_target( 'javascript:alert(1)', 'example.org' ), 'javascript: refused' );
check( null === $U::clean_target( 'ftp://example.org/x', 'example.org' ), 'non-http scheme refused' );
check( null === $U::clean_target( 'recipes/oats', 'example.org' ), 'bare relative path refused' );
check( null === $U::clean_target( '/has space', 'example.org' ), 'whitespace refused' );
check( null === $U::clean_target( '   ', 'example.org' ), 'blank refused' );

// archive URLs.
check( 'https://web.archive.org/web/20261212000000/https://example.org/a' === $U::archive_dated_url( '/a', 'https://example.org', '2026-12-12' ), 'dated archive URL' );
check( 'https://web.archive.org/web/*/https://example.org/old/page' === $U::archive_calendar_url( '/old/page', 'https://example.org/' ), 'archive calendar URL' );
check( 'https://example.org/x?y=1' === $U::absolute( 'x?y=1', 'https://example.org' ), 'absolute() joins slashes once' );
check( 'http://a.org/z' === $U::absolute( 'http://a.org/z', 'https://example.org' ), 'absolute() leaves full URLs alone' );

echo "\n$count checks, $failures failed\n";
exit( $failures ? 1 : 0 );
