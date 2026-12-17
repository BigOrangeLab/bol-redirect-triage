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
$t = $U::clean_target( 'https://example.net/x', 'example.org' );
check( $t && 'https://example.net/x' === $t['url'] && $t['external'], 'external URL kept whole' );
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

// Proposal schema.
$S = 'BOL_Redirect_Triage_Proposal_Schema';

$meta = array( 'type' => 'post_meta', 'post_id' => '12', 'key' => '_yoast_wpseo_metadesc', 'value' => 'Fresh bread.', 'editable' => true );
list( $a, $e ) = $S::action( $meta );
check( '' === $e && 12 === $a['post_id'] && true === $a['editable'], 'post_meta action accepted, id cast, editable kept' );
list( $a, $e ) = $S::action( array( 'type' => 'post_meta', 'post_id' => 12, 'key' => 'k', 'value' => array( 1, 2 ), 'editable' => true ) );
check( '' === $e && false === $a['editable'], 'array values are never editable' );
list( $a, $e ) = $S::action( array( 'type' => 'post_meta', 'post_id' => 0, 'key' => 'k', 'value' => 'v' ) );
check( null === $a && false !== strpos( $e, 'post_id' ), 'post_id 0 refused' );
list( $a, $e ) = $S::action( array( 'type' => 'post_meta', 'post_id' => '12abc', 'key' => 'k', 'value' => 'v' ) );
check( null === $a, 'non-numeric post_id refused' );
list( $a, $e ) = $S::action( array( 'type' => 'post_meta', 'post_id' => 1, 'key' => 'k' ) );
check( null === $a && false !== strpos( $e, 'value' ), 'missing value refused' );
list( $a, $e ) = $S::action( array( 'type' => 'post_meta', 'post_id' => 1, 'key' => 'k', 'value' => new stdClass() ) );
check( null === $a, 'object value refused' );
list( $a, $e ) = $S::action( array( 'type' => 'shell', 'cmd' => 'rm' ) );
check( null === $a && false !== strpos( $e, 'unknown type' ), 'unknown type refused' );
list( $a, $e ) = $S::action( array( 'type' => 'post_field', 'post_id' => 1, 'field' => 'post_author', 'value' => '1' ) );
check( null === $a, 'post_author not settable' );
list( $a, $e ) = $S::action( array( 'type' => 'post_field', 'post_id' => 1, 'field' => 'post_title', 'value' => 'New' ) );
check( '' === $e, 'post_title settable' );
list( $a, $e ) = $S::action( array( 'type' => 'post_status', 'post_id' => 1, 'value' => 'trash' ) );
check( null === $a, 'trash is not an allowed status' );
list( $a, $e ) = $S::action( array( 'type' => 'post_status', 'post_id' => 1, 'value' => 'draft', 'editable' => true ) );
check( '' === $e && false === $a['editable'], 'status accepted, never editable' );
list( $a, $e ) = $S::action( array( 'type' => 'option', 'name' => 'blogdescription', 'value' => false ) );
check( '' === $e, 'boolean option value accepted' );
list( $a, $e ) = $S::action( array( 'type' => 'replace', 'post_id' => 3, 'search' => 'http://old/x.pdf', 'value' => '' ) );
check( '' === $e && '' === $a['value'], 'replace with empty string accepted' );
list( $a, $e ) = $S::action( array( 'type' => 'replace', 'post_id' => 3, 'search' => ' old ', 'value' => ' new ' ) );
check( '' === $e && ' old ' === $a['search'], 'replace search kept exactly, spaces included' );
list( $a, $e ) = $S::action( array( 'type' => 'replace', 'post_id' => 3, 'search' => '   ', 'value' => 'x' ) );
check( null === $a, 'blank search refused' );
list( $a, $e ) = $S::action( array( 'type' => 'redirect', 'source' => 'old/page', 'value' => '/new/' ) );
check( null === $a && false !== strpos( $e, 'source' ), 'redirect source must start with /' );
list( $a, $e ) = $S::action( array( 'type' => 'redirect', 'source' => '/old/page', 'value' => '410' ) );
check( '' === $e, 'redirect to 410 accepted' );
list( $a, $e ) = $S::action( array( 'type' => 'alt_text', 'post_id' => 9, 'value' => 'A loaf', 'label' => ' Alt ' ) );
check( '' === $e && 'Alt' === $a['label'], 'alt_text accepted, label trimmed' );

$good = array(
	'key'        => 'k1',
	'group'      => 'Descriptions',
	'confidence' => 'HIGH',
	'question'   => ' Use it? ',
	'context'    => array(
		'text'  => 'Matched by id.',
		'links' => array(
			array( 'label' => 'Old', 'url' => 'https://old.example.org/a' ),
			array( 'label' => 'Bad', 'url' => 'javascript:alert(1)' ),
			array( 'url' => '/about/' ),
			'nonsense',
		),
	),
	'actions'    => array( $meta ),
);
list( $p, $e ) = $S::proposal( $good );
check( '' === $e && 'Use it?' === $p['question'] && 'high' === $p['confidence'], 'proposal accepted, question trimmed, confidence lowercased' );
check( 2 === count( $p['context']['links'] ) && '/about/' === $p['context']['links'][1]['label'], 'unsafe and malformed links dropped; label defaults to URL' );
list( $p, $e ) = $S::proposal( array_merge( $good, array( 'confidence' => 'certain' ) ) );
check( null === $p, 'unknown confidence refused' );
list( $p, $e ) = $S::proposal( array_merge( $good, array( 'question' => '' ) ) );
check( null === $p, 'empty question refused' );
list( $p, $e ) = $S::proposal( array_merge( $good, array( 'actions' => array() ) ) );
check( null === $p, 'no actions refused' );
list( $p, $e ) = $S::proposal( array_merge( $good, array( 'actions' => array( 'a' => $meta ) ) ) );
check( null === $p, 'actions must be a list' );
list( $p, $e ) = $S::proposal( array_merge( $good, array( 'actions' => array( $meta, array( 'type' => 'nope' ) ) ) ) );
check( null === $p && 0 === strpos( $e, 'action 2:' ), 'error names the failing action' );
list( $p, $e ) = $S::proposal( array_merge( $good, array( 'key' => str_repeat( 'k', 192 ) ) ) );
check( null === $p, 'over-long key refused' );

check( array( 1 ) === $S::file_items( array( 'proposals' => array( 1 ) ) ), 'file: {"proposals": [...]}' );
check( array( 1, 2 ) === $S::file_items( array( 1, 2 ) ), 'file: bare list' );
check( null === $S::file_items( array( 'a' => 1 ) ), 'file: object without proposals refused' );
check( null === $S::file_items( null ), 'file: invalid JSON refused' );

check( $S::same( '5', 5 ) && $S::same( true, '1' ) && $S::same( false, '' ), 'same(): WordPress string round trips' );
check( ! $S::same( 'a', 'b' ) && ! $S::same( array( 1 ), array( 2 ) ) && $S::same( array( 'x' => 1 ), array( 'x' => 1 ) ), 'same(): differences and arrays' );

echo "\n$count checks, $failures failed\n";
exit( $failures ? 1 : 0 );
