<?php
/**
 * The queue table.
 *
 * @package BOL_Redirect_Triage
 */

defined( 'ABSPATH' ) || exit;

/**
 * Storage for queued URLs. Static; no hooks.
 *
 * Statuses:
 * - pending:  waiting for a decision.
 * - waiting:  an editor chose to keep pointing at an unpublished page; it
 *             resolves itself when that page is published.
 * - resolved: decided (redirected, published, or sent to a 404/410).
 * - busy:     a decision is being applied right now (see claim()).
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery -- a custom table; reads are per request and small.
 */
class BOL_Redirect_Triage_Store {

	const DB_VERSION        = 1;
	const DB_VERSION_OPTION = 'bol_redirect_triage_db_version';

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'bol_redirect_triage';
	}

	/**
	 * Create or upgrade the table.
	 *
	 * @return void
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				url varchar(2000) NOT NULL,
				url_hash char(32) NOT NULL,
				source varchar(20) NOT NULL DEFAULT 'manual',
				redirect_id bigint(20) unsigned NOT NULL DEFAULT 0,
				target_post_id bigint(20) unsigned NOT NULL DEFAULT 0,
				hits bigint(20) unsigned NOT NULL DEFAULT 0,
				status varchar(20) NOT NULL DEFAULT 'pending',
				skipped_at datetime DEFAULT NULL,
				history longtext,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY url_hash (url_hash),
				KEY status_hits (status,hits),
				KEY target_post_id (target_post_id)
			) {$charset};"
		);
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
	}

	/**
	 * Install when the stored schema version is behind (e.g. a deploy that
	 * didn't run the activation hook).
	 *
	 * @return void
	 */
	public static function maybe_install() {
		if ( (int) get_option( self::DB_VERSION_OPTION ) < self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Queue a URL, or refresh it when it's already queued and undecided.
	 *
	 * A refresh only changes the fields the new row supplies, so pasting a URL
	 * that is already queued from Redirection keeps its link to that redirect.
	 *
	 * @param array $row url (required), source, redirect_id, target_post_id, hits.
	 * @return string 'added', 'updated', 'kept' (already decided) or 'failed'.
	 */
	public static function add( array $row ) {
		global $wpdb;
		$table = self::table();
		$url   = (string) $row['url'];
		if ( '' === $url || strlen( $url ) > 2000 ) {
			return 'failed';
		}
		$hash = md5( $url );
		$now  = current_time( 'mysql', true );

		$fields = array();
		foreach ( array( 'redirect_id', 'target_post_id', 'hits' ) as $key ) {
			if ( isset( $row[ $key ] ) ) {
				$fields[ $key ] = (int) $row[ $key ];
			}
		}

		$existing = $wpdb->get_row( $wpdb->prepare( "SELECT id, status, source FROM {$table} WHERE url_hash = %s", $hash ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $existing ) {
			if ( 'pending' !== $existing->status ) {
				return 'kept';
			}
			// A manual paste never downgrades a row that came from Redirection or the 404 log.
			if ( isset( $row['source'] ) && 'manual' !== $row['source'] ) {
				$fields['source'] = (string) $row['source'];
			}
			$fields['updated_at'] = $now;
			$wpdb->update( $table, $fields, array( 'id' => (int) $existing->id ) );
			return 'updated';
		}

		$inserted = $wpdb->insert(
			$table,
			array_merge(
				array(
					'redirect_id'    => 0,
					'target_post_id' => 0,
					'hits'           => 0,
				),
				$fields,
				array(
					'url'        => $url,
					'url_hash'   => $hash,
					'source'     => isset( $row['source'] ) ? (string) $row['source'] : 'manual',
					'status'     => 'pending',
					'history'    => '[]',
					'created_at' => $now,
					'updated_at' => $now,
				)
			)
		);
		return $inserted ? 'added' : 'failed';
	}

	/**
	 * Take an undecided item for a decision, so two submissions can't both act
	 * on it. Returns the status it had, or null when it was already taken or
	 * decided.
	 *
	 * @param int $id Item ID.
	 * @return string|null
	 */
	public static function claim( $id ) {
		global $wpdb;
		$item = self::get( $id );
		if ( ! $item || ! in_array( $item->status, array( 'pending', 'waiting' ), true ) ) {
			return null;
		}
		$taken = $wpdb->update(
			self::table(),
			array( 'status' => 'busy' ),
			array(
				'id'     => (int) $id,
				'status' => $item->status,
			)
		);
		return $taken ? $item->status : null;
	}

	/**
	 * Hand back a claimed item unchanged (the decision failed).
	 *
	 * @param int    $id     Item ID.
	 * @param string $status Status to restore.
	 * @return void
	 */
	public static function release( $id, $status ) {
		global $wpdb;
		$wpdb->update(
			self::table(),
			array( 'status' => $status ),
			array(
				'id'     => (int) $id,
				'status' => 'busy',
			)
		);
	}

	/**
	 * The next pending items: never-skipped first, most hits first.
	 *
	 * @param int $limit How many.
	 * @return object[]
	 */
	public static function batch( $limit ) {
		global $wpdb;
		$table = self::table();
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE status = 'pending' ORDER BY skipped_at IS NOT NULL, skipped_at ASC, hits DESC, id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				max( 1, (int) $limit )
			)
		);
	}

	/**
	 * One item.
	 *
	 * @param int $id Item ID.
	 * @return object|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$table = self::table();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Recently decided items, newest first.
	 *
	 * @param int $limit How many.
	 * @return object[]
	 */
	public static function recent( $limit ) {
		global $wpdb;
		$table = self::table();
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE status <> 'pending' ORDER BY updated_at DESC, id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				max( 1, (int) $limit )
			)
		);
	}

	/**
	 * Count by status.
	 *
	 * @return array<string,int>
	 */
	public static function counts() {
		global $wpdb;
		$table  = self::table();
		$counts = array(
			'pending'  => 0,
			'waiting'  => 0,
			'resolved' => 0,
		);
		foreach ( $wpdb->get_results( "SELECT status, COUNT(*) AS n FROM {$table} GROUP BY status" ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$counts[ $row->status ] = (int) $row->n;
		}
		return $counts;
	}

	/**
	 * Change an item's status, appending an entry to its history.
	 *
	 * @param int    $id     Item ID.
	 * @param string $status New status.
	 * @param array  $entry  History entry: action, plus whatever undo needs.
	 * @return void
	 */
	public static function decide( $id, $status, array $entry ) {
		global $wpdb;
		$item = self::get( $id );
		if ( ! $item ) {
			return;
		}
		$history   = self::history( $item );
		$history[] = array_merge(
			array(
				'user' => get_current_user_id(),
				'time' => time(),
			),
			$entry
		);
		$wpdb->update(
			self::table(),
			array(
				'status'     => $status,
				'skipped_at' => null,
				'history'    => wp_json_encode( $history ),
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'id' => (int) $id )
		);
	}

	/**
	 * Push an item to the back of the queue.
	 *
	 * @param int $id Item ID.
	 * @return void
	 */
	public static function skip( $id ) {
		global $wpdb;
		$wpdb->update(
			self::table(),
			array( 'skipped_at' => current_time( 'mysql', true ) ),
			array(
				'id'     => (int) $id,
				'status' => 'pending',
			)
		);
	}

	/**
	 * An item's history entries, oldest first.
	 *
	 * @param object $item Queue row.
	 * @return array[]
	 */
	public static function history( $item ) {
		$history = json_decode( (string) $item->history, true );
		return is_array( $history ) ? $history : array();
	}

	/**
	 * Items resolved because a post was published (their latest decision is
	 * "published" for that post).
	 *
	 * @param int $post_id Post ID.
	 * @return object[]
	 */
	public static function resolved_by_publish( $post_id ) {
		global $wpdb;
		$table = self::table();
		$found = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE target_post_id = %d AND status = 'resolved'", $post_id ) ) as $item ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$history = self::history( $item );
			$last    = end( $history );
			if ( $last && 'published' === $last['action'] && (int) $last['post_id'] === (int) $post_id ) {
				$found[] = $item;
			}
		}
		return $found;
	}

	/**
	 * Undecided items pointing at a post (including one being decided now).
	 *
	 * @param int $post_id Post ID.
	 * @return object[]
	 */
	public static function for_post( $post_id ) {
		global $wpdb;
		$table = self::table();
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE target_post_id = %d AND status IN ('pending','waiting','busy')", $post_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
