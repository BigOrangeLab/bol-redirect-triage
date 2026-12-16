<?php
/**
 * Everything that touches the Redirection plugin.
 *
 * @package BOL_Redirect_Triage
 */

defined( 'ABSPATH' ) || exit;

/**
 * Adapter over Redirection's Red_Item / Red_Group classes and its tables.
 * Writes go through Red_Item so Redirection's sanitising, caching and hooks
 * all run as if an editor had made the change in its own screen.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery -- read-only queries against Redirection's tables.
 */
class BOL_Redirect_Triage_Redirection {

	/**
	 * Whether Redirection is loaded.
	 *
	 * @return bool
	 */
	public static function available() {
		return class_exists( 'Red_Item' ) && class_exists( 'Red_Group' );
	}

	/**
	 * Capability needed to triage. Follows Redirection's own setting, so
	 * whoever may edit redirects there may triage here.
	 *
	 * @return string
	 */
	public static function capability() {
		$cap = apply_filters( 'redirection_role', 'manage_options' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Redirection's own filter, read so both plugins agree.
		/**
		 * Filters the capability needed to use Redirect Triage.
		 *
		 * @param string $cap Capability. Defaults to Redirection's.
		 */
		return (string) apply_filters( 'bol_redirect_triage_capability', $cap );
	}

	/**
	 * The site's host, for telling own URLs from external ones.
	 *
	 * @return string
	 */
	public static function home_host() {
		return (string) wp_parse_url( home_url(), PHP_URL_HOST );
	}

	/**
	 * The post a redirect target points at, or 0.
	 *
	 * @param string $target Target URL.
	 * @return int
	 */
	public static function target_post_id( $target ) {
		$id = BOL_Redirect_Triage_Urls::query_post_id( $target, self::home_host() );
		if ( $id ) {
			return $id;
		}
		if ( '' === trim( (string) $target ) || ( preg_match( '#^https?://#i', $target ) && ! self::is_own( $target ) ) ) {
			return 0;
		}
		return (int) url_to_postid( $target );
	}

	/**
	 * Whether an absolute URL is on this site.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private static function is_own( $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		return $host && strtolower( $host ) === strtolower( self::home_host() );
	}

	/**
	 * Enabled URL redirects whose target is a post that isn't published:
	 * a draft, pending, private, scheduled, trashed or missing post.
	 *
	 * Only targets that name a post by ID (/?p=12, /?page_id=12) are checked;
	 * that's how a redirect to an unpublished page has to be written. Only
	 * plain URL matches are taken: conditional redirects (server, referrer,
	 * cookie…) keep their target elsewhere and are left to Redirection's screen.
	 *
	 * @return array[] Each: redirect_id, url, target, target_post_id, hits.
	 */
	public static function unpublished_targets() {
		global $wpdb;
		$rows  = $wpdb->get_results(
			"SELECT id, url, action_data, last_count FROM {$wpdb->prefix}redirection_items
			WHERE status = 'enabled' AND action_type = 'url' AND match_type = 'url' AND regex = 0
			AND ( action_data LIKE '%?p=%' OR action_data LIKE '%?page_id=%' OR action_data LIKE '%&p=%' )"
		);
		$found = array();
		$host  = self::home_host();
		foreach ( $rows as $row ) {
			$target = self::stored_target( $row->action_data );
			$post   = BOL_Redirect_Triage_Urls::query_post_id( $target, $host );
			if ( ! $post || 'publish' === get_post_status( $post ) ) {
				continue;
			}
			$found[] = array(
				'redirect_id'    => (int) $row->id,
				'url'            => (string) $row->url,
				'target'         => $target,
				'target_post_id' => $post,
				'hits'           => (int) $row->last_count,
			);
		}
		return $found;
	}

	/**
	 * The most-requested 404s that no redirect covers.
	 *
	 * Leaves out /?p=ID requests: those are visitors following a redirect to
	 * an unpublished page, already queued through that redirect.
	 *
	 * @param int $min_hits Minimum hits.
	 * @param int $limit    Maximum URLs.
	 * @return array[] Each: url, hits.
	 */
	public static function top_404s( $min_hits, $limit ) {
		global $wpdb;
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT l.url, COUNT(*) AS hits FROM {$wpdb->prefix}redirection_404 l
				LEFT JOIN {$wpdb->prefix}redirection_items i ON i.url = l.url
				WHERE i.id IS NULL
				AND l.url NOT LIKE %s AND l.url NOT LIKE %s AND l.url NOT LIKE %s
				GROUP BY l.url HAVING hits >= %d ORDER BY hits DESC LIMIT %d",
				$wpdb->esc_like( '/?p=' ) . '%',
				$wpdb->esc_like( '/?page_id=' ) . '%',
				$wpdb->esc_like( '/index.php?p=' ) . '%',
				max( 1, (int) $min_hits ),
				max( 1, (int) $limit )
			)
		);
		$found = array();
		foreach ( $rows as $row ) {
			$found[] = array(
				'url'  => (string) $row->url,
				'hits' => (int) $row->hits,
			);
		}
		return $found;
	}

	/**
	 * Redirect groups, id => name.
	 *
	 * @return array<int,string>
	 */
	public static function groups() {
		global $wpdb;
		$groups = array();
		foreach ( $wpdb->get_results( "SELECT id, name FROM {$wpdb->prefix}redirection_groups WHERE status = 'enabled' ORDER BY id" ) as $row ) {
			$groups[ (int) $row->id ] = (string) $row->name;
		}
		return $groups;
	}

	/**
	 * A redirect's current state, enough to restore it.
	 *
	 * @param int $redirect_id Redirect ID.
	 * @return array|null action_type, action_code, target, enabled.
	 */
	public static function snapshot( $redirect_id ) {
		$item = self::item( $redirect_id );
		if ( ! $item ) {
			return null;
		}
		$json = $item->to_json();
		return array(
			'action_type' => $json['action_type'],
			'action_code' => (int) $json['action_code'],
			'action_data' => is_array( $json['action_data'] ) ? $json['action_data'] : array(),
			'target'      => is_array( $json['action_data'] ) && isset( $json['action_data']['url'] ) ? (string) $json['action_data']['url'] : '',
			'enabled'     => (bool) $json['enabled'],
		);
	}

	/**
	 * Current target of a redirect, for display.
	 *
	 * @param int $redirect_id Redirect ID.
	 * @return string
	 */
	public static function current_target( $redirect_id ) {
		$snap = self::snapshot( $redirect_id );
		return $snap ? $snap['target'] : '';
	}

	/**
	 * Point a redirect at a URL (301 unless it already uses another redirect code).
	 *
	 * @param int    $redirect_id Redirect ID.
	 * @param string $target      Target URL.
	 * @return true|WP_Error
	 */
	public static function set_target( $redirect_id, $target ) {
		$item = self::item( $redirect_id );
		if ( ! $item ) {
			return new WP_Error( 'bol_rt_missing', __( 'That redirect no longer exists in Redirection.', 'bol-redirect-triage' ) );
		}
		$json = self::details( $item );
		$code = (int) $json['action_code'];

		if ( 'url' !== $json['match_type'] ) {
			return new WP_Error( 'bol_rt_match', __( 'That redirect has conditions (server, referrer…); change it in Redirection instead.', 'bol-redirect-triage' ) );
		}
		$json['action_type'] = 'url';
		$json['action_code'] = in_array( $code, array( 301, 302, 307, 308 ), true ) ? $code : 301;
		$json['action_data'] = array( 'url' => $target );
		return self::save( $item, $json, true );
	}

	/**
	 * Make a redirect answer with an error page instead (404 or 410).
	 *
	 * @param int $redirect_id Redirect ID.
	 * @param int $code        404 or 410.
	 * @return true|WP_Error
	 */
	public static function set_error( $redirect_id, $code ) {
		$item = self::item( $redirect_id );
		if ( ! $item ) {
			return new WP_Error( 'bol_rt_missing', __( 'That redirect no longer exists in Redirection.', 'bol-redirect-triage' ) );
		}
		$json = self::details( $item );
		if ( 'url' !== $json['match_type'] ) {
			return new WP_Error( 'bol_rt_match', __( 'That redirect has conditions (server, referrer…); change it in Redirection instead.', 'bol-redirect-triage' ) );
		}
		$json['action_type'] = 'error';
		$json['action_code'] = 410 === (int) $code ? 410 : 404;
		$json['action_data'] = array( 'url' => '' );
		return self::save( $item, $json, true );
	}

	/**
	 * Put a redirect back as a snapshot recorded it.
	 *
	 * @param int   $redirect_id Redirect ID.
	 * @param array $snapshot    From snapshot().
	 * @return true|WP_Error
	 */
	public static function restore( $redirect_id, array $snapshot ) {
		$item = self::item( $redirect_id );
		if ( ! $item ) {
			return new WP_Error( 'bol_rt_missing', __( 'That redirect no longer exists in Redirection.', 'bol-redirect-triage' ) );
		}
		$json                = self::details( $item );
		$json['action_type'] = $snapshot['action_type'];
		$json['action_code'] = (int) $snapshot['action_code'];
		$json['action_data'] = ! empty( $snapshot['action_data'] ) && is_array( $snapshot['action_data'] )
			? $snapshot['action_data']
			: array( 'url' => (string) $snapshot['target'] );
		return self::save( $item, $json, ! empty( $snapshot['enabled'] ) );
	}

	/**
	 * Create a 301 redirect.
	 *
	 * @param string $url      Source URL (path).
	 * @param string $target   Target URL.
	 * @param int    $group_id Redirection group.
	 * @return int|WP_Error New redirect ID.
	 */
	public static function create( $url, $target, $group_id ) {
		$item = Red_Item::create(
			array(
				'url'         => $url,
				'match_type'  => 'url',
				'action_type' => 'url',
				'action_code' => 301,
				'action_data' => array( 'url' => $target ),
				'group_id'    => (int) $group_id,
				'title'       => __( 'Added by Redirect Triage', 'bol-redirect-triage' ),
			)
		);
		return is_wp_error( $item ) ? $item : (int) $item->get_id();
	}

	/**
	 * Create a redirect that answers with an error page (410 Gone).
	 *
	 * @param string $url      Source URL (path).
	 * @param int    $code     404 or 410.
	 * @param int    $group_id Redirection group.
	 * @return int|WP_Error New redirect ID.
	 */
	public static function create_error( $url, $code, $group_id ) {
		$item = Red_Item::create(
			array(
				'url'         => $url,
				'match_type'  => 'url',
				'action_type' => 'error',
				'action_code' => 410 === (int) $code ? 410 : 404,
				'action_data' => array( 'url' => '' ),
				'group_id'    => (int) $group_id,
				'title'       => __( 'Added by Redirect Triage', 'bol-redirect-triage' ),
			)
		);
		return is_wp_error( $item ) ? $item : (int) $item->get_id();
	}

	/**
	 * Delete a redirect (used to undo one this plugin created).
	 *
	 * @param int $redirect_id Redirect ID.
	 * @return void
	 */
	public static function delete( $redirect_id ) {
		$item = self::item( $redirect_id );
		if ( $item ) {
			$item->delete();
		}
	}

	/**
	 * Update a redirect and set whether it's enabled. Red_Item::update()
	 * ignores the enabled flag, so it's applied separately.
	 *
	 * @param Red_Item $item    Redirect.
	 * @param array    $json    Details for update().
	 * @param bool     $enabled Enabled afterwards.
	 * @return true|WP_Error
	 */
	private static function save( $item, array $json, $enabled ) {
		unset( $json['enabled'] );
		$result = $item->update( $json );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( $enabled && ! $item->is_enabled() ) {
			$item->enable();
		} elseif ( ! $enabled && $item->is_enabled() ) {
			$item->disable();
		}
		return true;
	}

	/**
	 * Load a Red_Item.
	 *
	 * @param int $redirect_id Redirect ID.
	 * @return Red_Item|false
	 */
	private static function item( $redirect_id ) {
		return $redirect_id && self::available() ? Red_Item::get_by_id( (int) $redirect_id ) : false;
	}

	/**
	 * A redirect's details in the shape Red_Item::update() takes, minus the
	 * read-only fields that it would otherwise overwrite (hit count, last hit).
	 *
	 * @param Red_Item $item Redirect.
	 * @return array
	 */
	private static function details( $item ) {
		$json = $item->to_json();
		unset( $json['id'], $json['hits'], $json['last_access'], $json['match_url'] );
		return $json;
	}

	/**
	 * The target URL inside a stored action_data value (plain URL for simple
	 * redirects; serialized array for some matchers).
	 *
	 * @param string $action_data Stored value.
	 * @return string
	 */
	private static function stored_target( $action_data ) {
		$data = maybe_unserialize( $action_data );
		if ( is_array( $data ) ) {
			foreach ( array( 'url', 'url_from', 'url_notfrom' ) as $key ) {
				if ( ! empty( $data[ $key ] ) ) {
					return (string) $data[ $key ];
				}
			}
			return '';
		}
		return (string) $data;
	}
}
