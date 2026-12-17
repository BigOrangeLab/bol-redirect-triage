<?php
/**
 * The proposals table.
 *
 * @package BOL_Redirect_Triage
 */

defined( 'ABSPATH' ) || exit;

/**
 * Storage for proposals. Static; no hooks.
 *
 * Statuses:
 * - pending:  waiting for a reviewer.
 * - approved: a reviewer agreed; not applied yet (they couldn't, or the
 *             site applies approvals separately).
 * - applied:  its actions ran; the undo data is stored.
 * - rejected: a reviewer said no.
 * - failed:   approved, but applying it failed; its changes were reversed.
 * - partial:  a reversal failed part way: some changes are still on the
 *             site, and undo_data holds exactly those. Only undo (retrying
 *             the reversal) is allowed.
 * - busy:     being changed right now (see claim()). held_from keeps the
 *             status it was claimed from, so a request that dies mid-change
 *             (timeout, fatal) is put back after STALE seconds.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery -- a custom table; reads are per request and small.
 * phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
 */
class BOL_Redirect_Triage_Proposal_Store {

	const DB_VERSION        = 2;
	const DB_VERSION_OPTION = 'bol_redirect_triage_proposals_db_version';
	const STATUSES          = array( 'pending', 'approved', 'applied', 'rejected', 'failed', 'partial', 'busy' );

	/** Seconds after which a busy row is assumed abandoned. */
	const STALE = 600;

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'bol_redirect_triage_proposals';
	}

	/**
	 * Create or update the table.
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
				ext_key varchar(191) DEFAULT NULL,
				grp varchar(191) NOT NULL DEFAULT '',
				confidence varchar(10) NOT NULL DEFAULT '',
				question text NOT NULL,
				context longtext,
				actions longtext NOT NULL,
				status varchar(20) NOT NULL DEFAULT 'pending',
				held_from varchar(20) NOT NULL DEFAULT '',
				undo_data longtext,
				message text,
				history longtext,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY ext_key (ext_key),
				KEY status_grp (status,grp)
			) {$charset};"
		);
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
	}

	/**
	 * Install when the stored schema is older.
	 *
	 * @return void
	 */
	public static function maybe_install() {
		if ( (int) get_option( self::DB_VERSION_OPTION ) < self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Add a validated proposal (see BOL_Redirect_Triage_Proposal_Schema).
	 *
	 * @param array $proposal Clean proposal.
	 * @return int|null|false New ID; null when its key is already queued
	 *                        (keys are unique, case-insensitive); false when
	 *                        the database refused it.
	 */
	public static function add( array $proposal ) {
		global $wpdb;
		if ( '' !== $proposal['key'] && self::id_for_key( $proposal['key'] ) ) {
			return null;
		}
		$now = current_time( 'mysql', true );
		$ok  = $wpdb->insert(
			self::table(),
			array(
				'ext_key'    => '' !== $proposal['key'] ? $proposal['key'] : null,
				'grp'        => $proposal['group'],
				'confidence' => $proposal['confidence'],
				'question'   => $proposal['question'],
				'context'    => wp_json_encode( $proposal['context'] ),
				'actions'    => wp_json_encode( $proposal['actions'] ),
				'status'     => 'pending',
				'history'    => wp_json_encode(
					array(
						array(
							'user'   => get_current_user_id(),
							'time'   => time(),
							'action' => 'added',
						),
					)
				),
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		return $ok ? (int) $wpdb->insert_id : false;
	}

	/**
	 * ID of the proposal with this key.
	 *
	 * @param string $key External key.
	 * @return int
	 */
	public static function id_for_key( $key ) {
		global $wpdb;
		$table = self::table();
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE ext_key = %s", $key ) );
	}

	/**
	 * One proposal, with its JSON columns decoded.
	 *
	 * @param int $id ID.
	 * @return object|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$table = self::table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) );
		return $row ? self::decode( $row ) : null;
	}

	/**
	 * Proposals in a status, by group then age.
	 *
	 * @param string $status Status.
	 * @param int    $limit  Most to return (0 = all).
	 * @param string $group  Only this group; null for all.
	 * @return object[]
	 */
	public static function in_status( $status, $limit = 0, $group = null ) {
		global $wpdb;
		$table = self::table();
		$sql   = "SELECT * FROM {$table} WHERE status = %s";
		$args  = array( $status );
		if ( null !== $group ) {
			$sql   .= ' AND grp = %s';
			$args[] = $group;
		}
		$sql .= ' ORDER BY grp, id';
		if ( $limit > 0 ) {
			$sql   .= ' LIMIT %d';
			$args[] = (int) $limit;
		}
		return array_map( array( __CLASS__, 'decode' ), $wpdb->get_results( $wpdb->prepare( $sql, $args ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- built from placeholders above.
	}

	/**
	 * Most recently decided proposals.
	 *
	 * @param int $limit Most to return.
	 * @return object[]
	 */
	public static function recent( $limit ) {
		global $wpdb;
		$table = self::table();
		return array_map(
			array( __CLASS__, 'decode' ),
			$wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status IN ('approved','applied','rejected','failed','partial') ORDER BY updated_at DESC, id DESC LIMIT %d", $limit ) )
		);
	}

	/**
	 * Every proposal, for export.
	 *
	 * @return object[]
	 */
	public static function all() {
		global $wpdb;
		$table = self::table();
		return array_map( array( __CLASS__, 'decode' ), $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id" ) );
	}

	/**
	 * Count by status.
	 *
	 * @return array<string,int>
	 */
	public static function counts() {
		global $wpdb;
		$table  = self::table();
		$counts = array_fill_keys( self::STATUSES, 0 );
		foreach ( $wpdb->get_results( "SELECT status, COUNT(*) AS n FROM {$table} GROUP BY status" ) as $row ) {
			$counts[ $row->status ] = (int) $row->n;
		}
		return $counts;
	}

	/**
	 * Pending count per group.
	 *
	 * @return array<int,array{group:string,pending:int,high:int}> A list, so numeric group names stay strings.
	 */
	public static function pending_groups() {
		global $wpdb;
		$table  = self::table();
		$groups = array();
		foreach ( $wpdb->get_results( "SELECT grp, confidence, COUNT(*) AS n FROM {$table} WHERE status = 'pending' GROUP BY grp, confidence ORDER BY grp" ) as $row ) {
			if ( ! isset( $groups[ $row->grp ] ) ) {
				$groups[ $row->grp ] = array(
					'pending' => 0,
					'high'    => 0,
				);
			}
			$groups[ $row->grp ]['pending'] += (int) $row->n;
			if ( 'high' === $row->confidence ) {
				$groups[ $row->grp ]['high'] += (int) $row->n;
			}
		}
		$list = array();
		foreach ( $groups as $group => $n ) {
			$list[] = array_merge( array( 'group' => (string) $group ), $n );
		}
		return $list;
	}

	/**
	 * Take a proposal for changing, so two people can't apply it at once.
	 *
	 * @param int      $id   ID.
	 * @param string[] $from Statuses it may be taken from.
	 * @return object|null The proposal as it was, or null if it wasn't in one of those statuses.
	 */
	public static function claim( $id, array $from ) {
		global $wpdb;
		self::recover_stale();
		$item = self::get( $id );
		if ( ! $item || ! in_array( $item->status, $from, true ) ) {
			return null;
		}
		$taken = $wpdb->update(
			self::table(),
			array(
				'status'     => 'busy',
				'held_from'  => $item->status,
				'updated_at' => current_time( 'mysql', true ),
			),
			array(
				'id'     => (int) $id,
				'status' => $item->status,
			)
		);
		return $taken ? $item : null;
	}

	/**
	 * Put back rows left busy by a request that never finished.
	 *
	 * @return int How many.
	 */
	public static function recover_stale() {
		global $wpdb;
		$table = self::table();
		return (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = held_from, held_from = '' WHERE status = 'busy' AND held_from <> '' AND updated_at < %s",
				gmdate( 'Y-m-d H:i:s', time() - self::STALE )
			)
		);
	}

	/**
	 * Record a change of state, appending to the history.
	 *
	 * @param int    $id      ID.
	 * @param string $status  New status.
	 * @param array  $entry   History entry (user and time are added).
	 * @param array  $fields  Other columns to set: actions, undo (arrays), message (string).
	 * @return bool False when the row couldn't be written (e.g. a value JSON can't encode).
	 */
	public static function update( $id, $status, array $entry, array $fields = array() ) {
		global $wpdb;
		$item = self::get( $id );
		if ( ! $item ) {
			return false;
		}
		$history   = $item->history;
		$history[] = array_merge(
			array(
				'user' => get_current_user_id(),
				'time' => time(),
			),
			$entry
		);
		$data      = array(
			'status'     => $status,
			'held_from'  => 'busy' === $status ? $item->held_from : '',
			'history'    => wp_json_encode( $history ),
			'updated_at' => current_time( 'mysql', true ),
		);
		foreach ( array(
			'actions' => 'actions',
			'undo'    => 'undo_data',
		) as $field => $column ) {
			if ( array_key_exists( $field, $fields ) ) {
				$data[ $column ] = null === $fields[ $field ] ? null : wp_json_encode( $fields[ $field ] );
				if ( false === $data[ $column ] ) {
					return false;
				}
			}
		}
		if ( array_key_exists( 'message', $fields ) ) {
			$data['message'] = (string) $fields['message'];
		}
		return false !== $wpdb->update( self::table(), $data, array( 'id' => (int) $id ) );
	}

	/**
	 * Put a claimed proposal back as it was, after a refusal.
	 *
	 * @param int    $id     ID.
	 * @param string $status Status to restore.
	 * @return void
	 */
	public static function release( $id, $status ) {
		global $wpdb;
		$wpdb->update(
			self::table(),
			array(
				'status'    => $status,
				'held_from' => '',
			),
			array(
				'id'     => (int) $id,
				'status' => 'busy',
			)
		);
	}

	/**
	 * Decode a row's JSON columns.
	 *
	 * @param object $row Row.
	 * @return object
	 */
	private static function decode( $row ) {
		$row->undo = $row->undo_data; // "undo" is a reserved word in MySQL, so the column has another name.
		unset( $row->undo_data );
		foreach ( array( 'context', 'actions', 'undo', 'history' ) as $json ) {
			$decoded    = $row->$json ? json_decode( $row->$json, true ) : null;
			$row->$json = is_array( $decoded ) ? $decoded : array();
		}
		$row->context = BOL_Redirect_Triage_Proposal_Schema::context( $row->context );
		return $row;
	}
}
