<?php
/**
 * WP-CLI: wp redirect-triage.
 *
 * @package BOL_Redirect_Triage
 */

defined( 'ABSPATH' ) || exit;

/**
 * Fill and inspect the redirect triage queue.
 */
class BOL_Redirect_Triage_CLI {

	/**
	 * Add URLs to the queue.
	 *
	 * ## OPTIONS
	 *
	 * [--source=<source>]
	 * : unpublished (redirects to drafts and other unpublished pages), 404 (most-visited uncovered 404s), or file (paths, one per line, from --file).
	 * ---
	 * default: unpublished
	 * options:
	 *   - unpublished
	 *   - 404
	 *   - file
	 * ---
	 *
	 * [--min-hits=<n>]
	 * : For 404: minimum visits.
	 * ---
	 * default: 20
	 * ---
	 *
	 * [--limit=<n>]
	 * : For 404: maximum URLs.
	 * ---
	 * default: 200
	 * ---
	 *
	 * [--file=<path>]
	 * : For file: a text file of paths. Use - for stdin.
	 *
	 * ## EXAMPLES
	 *
	 *     wp redirect-triage import
	 *     wp redirect-triage import --source=404 --min-hits=50
	 *
	 * @param array $args  Positional args.
	 * @param array $assoc Options.
	 * @return void
	 */
	public function import( $args, $assoc ) {
		$this->require_redirection();
		BOL_Redirect_Triage_Store::maybe_install();
		$source = isset( $assoc['source'] ) ? $assoc['source'] : 'unpublished';

		if ( '404' === $source ) {
			$result = BOL_Redirect_Triage::import_404s( (int) $assoc['min-hits'], (int) $assoc['limit'] );
		} elseif ( 'file' === $source ) {
			if ( empty( $assoc['file'] ) ) {
				WP_CLI::error( '--file is required with --source=file.' );
			}
			$text = '-' === $assoc['file'] ? stream_get_contents( STDIN ) : file_get_contents( $assoc['file'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
			if ( false === $text ) {
				WP_CLI::error( 'Could not read the file.' );
			}
			$result = BOL_Redirect_Triage::import_list( $text );
		} else {
			$result = BOL_Redirect_Triage::import_unpublished();
		}

		WP_CLI::success(
			sprintf(
				'Added %d, refreshed %d, kept %d already decided%s.',
				$result['added'],
				$result['updated'],
				$result['kept'],
				( isset( $result['invalid'] ) ? sprintf( ', skipped %d invalid lines', $result['invalid'] ) : '' ) . ( empty( $result['failed'] ) ? '' : sprintf( ', %d failed', $result['failed'] ) )
			)
		);
	}

	/**
	 * List queued URLs.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : pending, waiting or resolved.
	 * ---
	 * default: pending
	 * ---
	 *
	 * [--limit=<n>]
	 * : How many.
	 * ---
	 * default: 50
	 * ---
	 *
	 * [--format=<format>]
	 * : table, csv or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array $args  Positional args.
	 * @param array $assoc Options.
	 * @return void
	 *
	 * @subcommand list
	 */
	public function list_( $args, $assoc ) {
		global $wpdb;
		BOL_Redirect_Triage_Store::maybe_install();
		$table = BOL_Redirect_Triage_Store::table();
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT id, url, hits, source, redirect_id, target_post_id, status FROM {$table} WHERE status = %s ORDER BY hits DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$assoc['status'],
				(int) $assoc['limit']
			),
			ARRAY_A
		);
		WP_CLI\Utils\format_items( $assoc['format'], $rows, array( 'id', 'url', 'hits', 'source', 'redirect_id', 'target_post_id', 'status' ) );
	}

	/**
	 * Look up Internet Archive captures for queued URLs ahead of time, so the
	 * admin screen shows them straight from the cache.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<n>]
	 * : How many pending URLs, most-visited first.
	 * ---
	 * default: 100
	 * ---
	 *
	 * [--pause=<seconds>]
	 * : Pause between lookups, to go easy on the Archive.
	 * ---
	 * default: 1
	 * ---
	 *
	 * @param array $args  Positional args.
	 * @param array $assoc Options.
	 * @return void
	 *
	 * @subcommand archive-warm
	 */
	public function archive_warm( $args, $assoc ) {
		$tally = array(
			'cached'  => 0,
			'capture' => 0,
			'none'    => 0,
			'failed'  => 0,
		);
		foreach ( BOL_Redirect_Triage_Store::batch( (int) $assoc['limit'] ) as $item ) {
			$result = BOL_Redirect_Triage_Archive::for_item( $item );
			if ( ! empty( $result['cached'] ) ) {
				++$tally['cached'];
				continue;
			}
			if ( ! empty( $result['error'] ) ) {
				++$tally['failed'];
				WP_CLI::debug( $item->url . ': ' . $result['detail'] );
			} else {
				++$tally[ $result['available'] ? 'capture' : 'none' ];
			}
			sleep( max( 0, (int) $assoc['pause'] ) );
		}
		WP_CLI::success( sprintf( 'Already cached %d, found %d, no capture %d, failed %d (run again to retry failures).', $tally['cached'], $tally['capture'], $tally['none'], $tally['failed'] ) );
	}

	/**
	 * Counts by status.
	 *
	 * @return void
	 */
	public function stats() {
		BOL_Redirect_Triage_Store::maybe_install();
		foreach ( BOL_Redirect_Triage_Store::counts() as $status => $n ) {
			WP_CLI::log( sprintf( '%-9s %d', $status, $n ) );
		}
	}

	/**
	 * Decide one item.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Queue item ID.
	 *
	 * <action>
	 * : redirect, publish, wait, gone, skip or undo.
	 *
	 * [--target=<url>]
	 * : For redirect: a path on this site or a full URL.
	 *
	 * [--post-id=<id>]
	 * : For redirect: a published post to send it to.
	 *
	 * [--code=<code>]
	 * : For gone: 404 or 410.
	 * ---
	 * default: 404
	 * ---
	 *
	 * Use WP-CLI's global --user so publishing is permitted and the history
	 * records who decided.
	 *
	 * @param array $args  Positional args.
	 * @param array $assoc Options.
	 * @return void
	 */
	public function decide( $args, $assoc ) {
		$this->require_redirection();
		list( $id, $action ) = $args;
		$result              = BOL_Redirect_Triage::apply(
			(int) $id,
			$action,
			array(
				'target'  => isset( $assoc['target'] ) ? $assoc['target'] : '',
				'post_id' => isset( $assoc['post-id'] ) ? (int) $assoc['post-id'] : 0,
				'code'    => (int) $assoc['code'],
			)
		);
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		WP_CLI::success( $result );
	}

	/**
	 * Stop when Redirection isn't active.
	 *
	 * @return void
	 */
	private function require_redirection() {
		if ( ! BOL_Redirect_Triage_Redirection::available() ) {
			WP_CLI::error( 'The Redirection plugin is not active.' );
		}
	}
}
