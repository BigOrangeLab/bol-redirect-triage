<?php
/**
 * Decisions: the one place queue items are acted on.
 *
 * @package BOL_Redirect_Triage
 */

defined( 'ABSPATH' ) || exit;

/**
 * Runtime: applies decisions (from the admin screen or WP-CLI) and resolves
 * queued items when the page they point at is published.
 */
class BOL_Redirect_Triage {

	const SETTINGS_OPTION = 'bol_redirect_triage_settings';

	/**
	 * Singleton.
	 *
	 * @var BOL_Redirect_Triage|null
	 */
	private static $instance = null;

	/**
	 * Get the instance.
	 *
	 * @return BOL_Redirect_Triage
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Hook in.
	 */
	private function __construct() {
		add_action( 'admin_init', array( 'BOL_Redirect_Triage_Store', 'maybe_install' ) );
		add_action( 'transition_post_status', array( $this, 'on_publish' ), 10, 3 );
	}

	/**
	 * Settings, with defaults.
	 *
	 * @return array{batch_size:int,group_id:int,archive_base:string,min_404_hits:int,archive_date:string}
	 */
	public static function settings() {
		$saved = get_option( self::SETTINGS_OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		return array(
			'batch_size'       => isset( $saved['batch_size'] ) ? max( 1, min( 50, (int) $saved['batch_size'] ) ) : 10,
			'group_id'         => isset( $saved['group_id'] ) ? (int) $saved['group_id'] : 0,
			'archive_base'     => ! empty( $saved['archive_base'] ) ? (string) $saved['archive_base'] : home_url(),
			'min_404_hits'     => isset( $saved['min_404_hits'] ) ? max( 1, (int) $saved['min_404_hits'] ) : 20,
			'archive_date'     => isset( $saved['archive_date'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $saved['archive_date'] ) ? $saved['archive_date'] : '',
			// Off only once someone unticks it: a reviewer who may make the change usually wants it made.
			'apply_on_approve' => ! isset( $saved['apply_on_approve'] ) || (bool) $saved['apply_on_approve'],
		);
	}

	/**
	 * The Redirection group new redirects go in: the chosen one, or the first
	 * enabled group when none is chosen or it has gone.
	 *
	 * @return int
	 */
	public static function group_for_new() {
		$groups = BOL_Redirect_Triage_Redirection::groups();
		$chosen = self::settings()['group_id'];
		if ( isset( $groups[ $chosen ] ) ) {
			return $chosen;
		}
		return $groups ? (int) array_key_first( $groups ) : 0;
	}

	/**
	 * Queue every enabled redirect whose target isn't published.
	 *
	 * @return array{added:int,updated:int,kept:int,failed:int}
	 */
	public static function import_unpublished() {
		$result = array(
			'added'   => 0,
			'updated' => 0,
			'kept'    => 0,
			'failed'  => 0,
		);
		foreach ( BOL_Redirect_Triage_Redirection::unpublished_targets() as $row ) {
			$row['source'] = 'redirection';
			++$result[ BOL_Redirect_Triage_Store::add( $row ) ];
		}
		return $result;
	}

	/**
	 * Queue the most-requested uncovered 404s.
	 *
	 * @param int $min_hits Minimum hits.
	 * @param int $limit    Maximum URLs.
	 * @return array{added:int,updated:int,kept:int,failed:int}
	 */
	public static function import_404s( $min_hits, $limit = 200 ) {
		$result = array(
			'added'   => 0,
			'updated' => 0,
			'kept'    => 0,
			'failed'  => 0,
		);
		foreach ( BOL_Redirect_Triage_Redirection::top_404s( $min_hits, $limit ) as $row ) {
			$row['source'] = '404';
			++$result[ BOL_Redirect_Triage_Store::add( $row ) ];
		}
		return $result;
	}

	/**
	 * Queue URLs given by hand, one per line.
	 *
	 * @param string $text Lines of paths or URLs on this site.
	 * @return array{added:int,updated:int,kept:int,failed:int,invalid:int}
	 */
	public static function import_list( $text ) {
		$result = array(
			'added'   => 0,
			'updated' => 0,
			'kept'    => 0,
			'failed'  => 0,
			'invalid' => 0,
		);
		$host   = BOL_Redirect_Triage_Redirection::home_host();
		foreach ( preg_split( '/\R/', (string) $text ) as $line ) {
			$clean = BOL_Redirect_Triage_Urls::clean_target( $line, $host );
			if ( null === $clean || $clean['external'] ) {
				if ( '' !== trim( $line ) ) {
					++$result['invalid'];
				}
				continue;
			}
			++$result[ BOL_Redirect_Triage_Store::add(
				array(
					'url'    => $clean['url'],
					'source' => 'manual',
				)
			) ];
		}
		return $result;
	}

	/**
	 * Apply a decision to a queue item.
	 *
	 * @param int    $id     Queue item ID.
	 * @param string $action redirect | publish | wait | gone | skip | undo.
	 * @param array  $args   For redirect: target and/or post_id. For gone: code.
	 * @return string|WP_Error A short confirmation.
	 */
	public static function apply( $id, $action, array $args = array() ) {
		$item = BOL_Redirect_Triage_Store::get( $id );
		if ( ! $item ) {
			return new WP_Error( 'bol_rt_missing', __( 'That item is no longer in the queue.', 'bol-redirect-triage' ) );
		}
		if ( 'undo' !== $action && 'pending' !== $item->status && 'waiting' !== $item->status ) {
			return new WP_Error( 'bol_rt_decided', __( 'That item has already been decided.', 'bol-redirect-triage' ) );
		}

		switch ( $action ) {
			case 'skip':
				BOL_Redirect_Triage_Store::skip( $item->id );
				return __( 'Moved to the back of the queue.', 'bol-redirect-triage' );
			case 'undo':
				return self::undo( $item );
			case 'redirect':
			case 'publish':
			case 'wait':
			case 'gone':
				break;
			default:
				return new WP_Error( 'bol_rt_action', __( 'Unknown action.', 'bol-redirect-triage' ) );
		}

		// Take the item first, so a double submission can't act twice.
		$was = BOL_Redirect_Triage_Store::claim( $item->id );
		if ( null === $was ) {
			return new WP_Error( 'bol_rt_decided', __( 'That item has already been decided.', 'bol-redirect-triage' ) );
		}

		switch ( $action ) {
			case 'redirect':
				$result = self::redirect( $item, $args );
				break;
			case 'publish':
				$result = self::publish( $item );
				break;
			case 'gone':
				$result = self::gone( $item, isset( $args['code'] ) ? (int) $args['code'] : 404 );
				break;
			default:
				BOL_Redirect_Triage_Store::decide( $item->id, 'waiting', array( 'action' => 'wait' ) );
				$result = __( 'Left pointing at the unpublished page. It will clear itself when that page is published.', 'bol-redirect-triage' );
		}

		// Anything that didn't record a decision hands the item back as it was.
		BOL_Redirect_Triage_Store::release( $item->id, $was );
		return $result;
	}

	/**
	 * Redirect an item to a chosen post or URL.
	 *
	 * @param object $item Queue row.
	 * @param array  $args target, post_id.
	 * @return string|WP_Error
	 */
	private static function redirect( $item, array $args ) {
		$post_id = isset( $args['post_id'] ) ? (int) $args['post_id'] : 0;
		$target  = isset( $args['target'] ) ? (string) $args['target'] : '';
		$note    = '';

		if ( $post_id ) {
			if ( 'publish' !== get_post_status( $post_id ) ) {
				return new WP_Error( 'bol_rt_unpublished', __( 'Pick published content: that item isn\'t published.', 'bol-redirect-triage' ) );
			}
			$target = wp_make_link_relative( get_permalink( $post_id ) );
		} else {
			$clean = BOL_Redirect_Triage_Urls::clean_target( $target, BOL_Redirect_Triage_Redirection::home_host() );
			if ( null === $clean ) {
				return new WP_Error( 'bol_rt_target', __( 'Enter a path on this site (starting with /) or a full http(s) URL.', 'bol-redirect-triage' ) );
			}
			$target = $clean['url'];
			if ( ! $clean['external'] ) {
				$found = BOL_Redirect_Triage_Redirection::target_post_id( $target );
				if ( $found && 'publish' !== get_post_status( $found ) ) {
					return new WP_Error( 'bol_rt_unpublished', __( 'That URL points at content that isn\'t published.', 'bol-redirect-triage' ) );
				}
				if ( ! $found ) {
					$note = ' ' . __( '(Not matched to a post or page; check it opens.)', 'bol-redirect-triage' );
				}
			}
		}

		if ( self::same_path( $target, $item->url ) ) {
			return new WP_Error( 'bol_rt_loop', __( 'That would redirect the URL to itself.', 'bol-redirect-triage' ) );
		}

		if ( $item->redirect_id ) {
			$previous = BOL_Redirect_Triage_Redirection::snapshot( $item->redirect_id );
			$result   = BOL_Redirect_Triage_Redirection::set_target( $item->redirect_id, $target );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$entry = array(
				'action'   => 'redirect',
				'target'   => $target,
				'previous' => $previous,
			);
		} else {
			$new = BOL_Redirect_Triage_Redirection::create( $item->url, $target, self::group_for_new() );
			if ( is_wp_error( $new ) ) {
				return $new;
			}
			$entry = array(
				'action'  => 'redirect',
				'target'  => $target,
				'created' => $new,
			);
		}

		BOL_Redirect_Triage_Store::decide( $item->id, 'resolved', $entry );
		/* translators: %s: target URL. */
		return sprintf( __( 'Now redirects to %s.', 'bol-redirect-triage' ), $target ) . $note;
	}

	/**
	 * Publish the page an item points at.
	 *
	 * @param object $item Queue row.
	 * @return string|WP_Error
	 */
	private static function publish( $item ) {
		$post = $item->target_post_id ? get_post( $item->target_post_id ) : null;
		if ( ! $post || 'trash' === $post->post_status ) {
			return new WP_Error( 'bol_rt_no_post', __( 'There is no unpublished page to publish for this URL.', 'bol-redirect-triage' ) );
		}
		if ( ! current_user_can( 'publish_post', $post->ID ) ) {
			return new WP_Error( 'bol_rt_cap', __( 'You can\'t publish that page.', 'bol-redirect-triage' ) );
		}
		if ( self::is_future_dated( $post ) ) {
			// WordPress would schedule it rather than publish it.
			return new WP_Error( 'bol_rt_future', __( 'That page is dated in the future, so WordPress would schedule it instead of publishing it. Change its date in the editor, or keep waiting.', 'bol-redirect-triage' ) );
		}
		if ( 'publish' !== $post->post_status ) {
			$result = wp_update_post(
				array(
					'ID'          => $post->ID,
					'post_status' => 'publish',
				),
				true
			);
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		if ( 'publish' !== get_post_status( $post->ID ) ) {
			return new WP_Error( 'bol_rt_not_published', __( 'WordPress didn\'t publish that page. Open it in the editor to see why.', 'bol-redirect-triage' ) );
		}
		// on_publish() has recorded the decision for every item pointing here.
		/* translators: %s: post title. */
		return sprintf( __( 'Published "%s". The redirect now lands on it.', 'bol-redirect-triage' ), get_the_title( $post ) );
	}

	/**
	 * Answer with a 404 or 410 instead of redirecting.
	 *
	 * @param object $item Queue row.
	 * @param int    $code 404 or 410.
	 * @return string|WP_Error
	 */
	private static function gone( $item, $code ) {
		$code  = 410 === $code ? 410 : 404;
		$entry = array(
			'action' => 'gone',
			'code'   => $code,
		);
		if ( $item->redirect_id ) {
			$entry['previous'] = BOL_Redirect_Triage_Redirection::snapshot( $item->redirect_id );
			$result            = BOL_Redirect_Triage_Redirection::set_error( $item->redirect_id, $code );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		} elseif ( 410 === $code ) {
			// No redirect yet: a 404 needs nothing, but a 410 has to be made.
			$new = BOL_Redirect_Triage_Redirection::create_error( $item->url, 410, self::group_for_new() );
			if ( is_wp_error( $new ) ) {
				return $new;
			}
			$entry['created'] = $new;
		}
		BOL_Redirect_Triage_Store::decide( $item->id, 'resolved', $entry );
		return 410 === $code
			? __( 'Now answers "410 Gone".', 'bol-redirect-triage' )
			: __( 'Now shows the site\'s 404 page.', 'bol-redirect-triage' );
	}

	/**
	 * Whether publishing a post now would schedule it instead.
	 *
	 * @param WP_Post $post Post.
	 * @return bool
	 */
	public static function is_future_dated( $post ) {
		if ( 'future' === $post->post_status ) {
			return true;
		}
		$gmt = $post->post_date_gmt;
		return $gmt && '0000-00-00 00:00:00' !== $gmt && strtotime( $gmt . ' UTC' ) > time();
	}

	/**
	 * Reverse an item's latest decision and put it back in the queue.
	 *
	 * @param object $item Queue row.
	 * @return string|WP_Error
	 */
	private static function undo( $item ) {
		$history = BOL_Redirect_Triage_Store::history( $item );
		$last    = null;
		for ( $i = count( $history ) - 1; $i >= 0; $i-- ) {
			if ( 'undo' !== $history[ $i ]['action'] ) {
				$last = $history[ $i ];
				break;
			}
		}
		if ( ! $last || 'pending' === $item->status ) {
			return new WP_Error( 'bol_rt_nothing', __( 'Nothing to undo.', 'bol-redirect-triage' ) );
		}

		if ( ! empty( $last['created'] ) ) {
			BOL_Redirect_Triage_Redirection::delete( (int) $last['created'] );
		} elseif ( ! empty( $last['previous'] ) && $item->redirect_id ) {
			$result = BOL_Redirect_Triage_Redirection::restore( $item->redirect_id, $last['previous'] );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		} elseif ( 'published' === $last['action'] && ! empty( $last['post_id'] ) ) {
			if ( ! current_user_can( 'edit_post', $last['post_id'] ) ) {
				return new WP_Error( 'bol_rt_cap', __( 'You can\'t unpublish that page.', 'bol-redirect-triage' ) );
			}
			$previous = ! empty( $last['previous_status'] ) && 'future' !== $last['previous_status'] ? $last['previous_status'] : 'draft';
			$reverted = wp_update_post(
				array(
					'ID'          => (int) $last['post_id'],
					'post_status' => $previous,
				),
				true
			);
			if ( is_wp_error( $reverted ) ) {
				return $reverted;
			}
			// Other URLs that were resolved by the same publish go back too.
			foreach ( BOL_Redirect_Triage_Store::resolved_by_publish( (int) $last['post_id'] ) as $other ) {
				if ( (int) $other->id !== (int) $item->id ) {
					BOL_Redirect_Triage_Store::decide(
						$other->id,
						'pending',
						array(
							'action' => 'undo',
							'undid'  => 'published',
						)
					);
				}
			}
		}

		BOL_Redirect_Triage_Store::decide(
			$item->id,
			'pending',
			array(
				'action' => 'undo',
				'undid'  => $last['action'],
			)
		);
		return __( 'Undone, and back in the queue.', 'bol-redirect-triage' );
	}

	/**
	 * When a post is published, resolve the queued items pointing at it.
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post       Post.
	 * @return void
	 */
	public function on_publish( $new_status, $old_status, $post ) {
		if ( 'publish' !== $new_status || 'publish' === $old_status ) {
			return;
		}
		foreach ( BOL_Redirect_Triage_Store::for_post( $post->ID ) as $item ) {
			BOL_Redirect_Triage_Store::decide(
				$item->id,
				'resolved',
				array(
					'action'          => 'published',
					'post_id'         => (int) $post->ID,
					'previous_status' => $old_status,
				)
			);
		}
	}

	/**
	 * Whether two URLs have the same path (ignoring a trailing slash).
	 *
	 * @param string $a URL or path.
	 * @param string $b URL or path.
	 * @return bool
	 */
	private static function same_path( $a, $b ) {
		$pa = (string) wp_parse_url( $a, PHP_URL_PATH );
		$pb = (string) wp_parse_url( $b, PHP_URL_PATH );
		return untrailingslashit( $pa ) === untrailingslashit( $pb ) && '' !== $pa && ! preg_match( '#^https?://#i', $a );
	}
}
