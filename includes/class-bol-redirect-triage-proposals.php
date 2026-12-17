<?php
/**
 * Proposals: changes worked out in advance that a reviewer approves or
 * rejects. Every change of state goes through decide(), and every applied
 * action stores what it replaced so it can be undone.
 *
 * @package BOL_Redirect_Triage
 */

defined( 'ABSPATH' ) || exit;

/**
 * Decide, apply and undo proposals. Static; no hooks.
 */
class BOL_Redirect_Triage_Proposals {

	/**
	 * Post meta keys WordPress manages itself; never set by a proposal.
	 */
	const PROTECTED_META = array( '_edit_lock', '_edit_last', '_wp_attached_file', '_wp_attachment_metadata', '_wp_old_slug', '_wp_old_date', '_wp_trash_meta_status', '_wp_trash_meta_time', '_wp_desired_post_slug', '_encloseme', '_pingme' );

	/**
	 * Options that decide who can do what, or whether the site loads at all;
	 * never set by a proposal.
	 */
	const PROTECTED_OPTIONS = array( 'siteurl', 'home', 'users_can_register', 'default_role', 'admin_email', 'new_admin_email', 'active_plugins', 'active_sitewide_plugins', 'template', 'stylesheet', 'cron', 'rewrite_rules', 'db_version', 'initial_db_version', 'auto_update_plugins', 'auto_update_themes', 'recently_activated', 'uninstall_plugins', 'auth_key', 'auth_salt', 'logged_in_key', 'logged_in_salt', 'nonce_key', 'nonce_salt', 'secret_key' );

	/**
	 * Capability needed to approve or reject. It can only narrow access:
	 * the screen itself needs the Redirect Triage capability.
	 *
	 * @return string
	 */
	public static function review_capability() {
		/**
		 * Filters the capability needed to approve or reject proposals.
		 *
		 * Approving only applies a proposal when the reviewer may also make
		 * each of its changes (edit that post, manage options, and so on);
		 * otherwise it waits, approved, for someone who may.
		 *
		 * @param string $cap Capability. Defaults to the Redirect Triage capability.
		 */
		return (string) apply_filters( 'bol_redirect_triage_review_capability', BOL_Redirect_Triage_Redirection::capability() );
	}

	/**
	 * Capability needed to import proposals.
	 *
	 * @return string
	 */
	public static function import_capability() {
		/**
		 * Filters the capability needed to import proposals.
		 *
		 * @param string $cap Capability. Default manage_options.
		 */
		return (string) apply_filters( 'bol_redirect_triage_import_capability', 'manage_options' );
	}

	/**
	 * Add proposals from decoded JSON.
	 *
	 * @param array $items Raw proposals.
	 * @return array{added:int,skipped:int,errors:string[]}
	 */
	public static function import( array $items ) {
		BOL_Redirect_Triage_Proposal_Store::maybe_install();
		$result = array(
			'added'   => 0,
			'skipped' => 0,
			'errors'  => array(),
		);
		foreach ( $items as $i => $raw ) {
			list( $proposal, $error ) = BOL_Redirect_Triage_Proposal_Schema::proposal( $raw );
			if ( null === $proposal ) {
				/* translators: 1: position in the file, 2: what is wrong. */
				$result['errors'][] = sprintf( __( 'Proposal %1$d: %2$s', 'bol-redirect-triage' ), $i + 1, $error );
				continue;
			}
			$added = BOL_Redirect_Triage_Proposal_Store::add( $proposal );
			if ( $added ) {
				++$result['added'];
			} elseif ( null === $added ) {
				++$result['skipped'];
			} else {
				/* translators: %d: position in the file. */
				$result['errors'][] = sprintf( __( 'Proposal %d: the database refused it (is the question or a value very long?).', 'bol-redirect-triage' ), $i + 1 );
			}
		}
		return $result;
	}

	/**
	 * Decide one proposal.
	 *
	 * @param int    $id       Proposal ID.
	 * @param string $decision approve | reject | apply | undo.
	 * @param array  $args     approve: values (index => edited value);
	 *                         reject: note.
	 * @return string|WP_Error What happened, in a sentence.
	 */
	public static function decide( $id, $decision, array $args = array() ) {
		if ( ! current_user_can( self::review_capability() ) ) {
			return new WP_Error( 'bol_rt_cap', __( 'You aren\'t allowed to decide proposals.', 'bol-redirect-triage' ) );
		}
		switch ( $decision ) {
			case 'approve':
				return self::approve( $id, isset( $args['values'] ) && is_array( $args['values'] ) ? $args['values'] : array() );
			case 'reject':
				return self::reject( $id, isset( $args['note'] ) ? (string) $args['note'] : '' );
			case 'apply':
				$item = BOL_Redirect_Triage_Proposal_Store::claim( $id, array( 'approved', 'failed' ) );
				if ( ! $item ) {
					return self::not_available();
				}
				return self::apply( $item );
			case 'undo':
				return self::undo( $id );
		}
		return new WP_Error( 'bol_rt_decision', __( 'Unknown decision.', 'bol-redirect-triage' ) );
	}

	/**
	 * Approve every pending proposal in a group, without edits.
	 *
	 * At most $limit per call, so one request stays well inside PHP's time
	 * limit; "left" says how many are still pending in the group.
	 *
	 * @param string $group      Group name.
	 * @param string $confidence Only this confidence ('' for all).
	 * @param int    $limit      Most to approve in this call.
	 * @return array{done:string[],fail:string[],left:int}
	 */
	public static function approve_group( $group, $confidence = '', $limit = 100 ) {
		$done  = array();
		$fail  = array();
		$items = array_values(
			array_filter(
				BOL_Redirect_Triage_Proposal_Store::in_status( 'pending', 0, $group ),
				static function ( $item ) use ( $confidence ) {
					return '' === $confidence || $confidence === $item->confidence;
				}
			)
		);
		$left  = max( 0, count( $items ) - $limit );
		foreach ( array_slice( $items, 0, $limit ) as $item ) {
			$result = self::decide( (int) $item->id, 'approve' );
			if ( is_wp_error( $result ) ) {
				$fail[] = sprintf( '#%d: %s', $item->id, $result->get_error_message() );
			} else {
				$done[] = sprintf( '#%d: %s', $item->id, $result );
			}
		}
		return array(
			'done' => $done,
			'fail' => $fail,
			'left' => $left,
		);
	}

	/**
	 * Whether approving should also apply, when the reviewer may.
	 *
	 * @return bool
	 */
	public static function apply_on_approve() {
		$settings = BOL_Redirect_Triage::settings();
		return ! empty( $settings['apply_on_approve'] );
	}

	/**
	 * Approve, with any edits, and apply if set to and permitted.
	 *
	 * @param int   $id     ID.
	 * @param array $values Edited values, by action index.
	 * @return string|WP_Error
	 */
	private static function approve( $id, array $values ) {
		$item = BOL_Redirect_Triage_Proposal_Store::claim( $id, array( 'pending' ) );
		if ( ! $item ) {
			return self::not_available();
		}

		$actions = $item->actions;
		$edits   = array();
		foreach ( $values as $index => $value ) {
			$index = (int) $index;
			if ( ! isset( $actions[ $index ] ) || empty( $actions[ $index ]['editable'] ) || ! is_string( $value ) ) {
				continue;
			}
			// Browsers send CRLF and drop a newline that opens a textarea: compare like with like.
			$value = str_replace( "\r\n", "\n", $value );
			if ( trim( $value, "\n" ) === trim( str_replace( "\r\n", "\n", $actions[ $index ]['value'] ), "\n" ) ) {
				continue;
			}
			// Whoever applies may have more rights than whoever edited: keep markup to what the editor could post.
			if ( ! current_user_can( 'unfiltered_html' ) && false !== strpos( $value, '<' ) ) {
				$value = wp_kses_post( $value );
			}
			$edited                = $actions[ $index ];
			$edited['value']       = $value;
			list( $clean, $error ) = BOL_Redirect_Triage_Proposal_Schema::action( $edited );
			if ( null === $clean ) {
				BOL_Redirect_Triage_Proposal_Store::release( $id, 'pending' );
				/* translators: %s: what is wrong. */
				return new WP_Error( 'bol_rt_edit', sprintf( __( 'That edit can\'t be used: %s', 'bol-redirect-triage' ), $error ) );
			}
			$edits[ $index ]   = array(
				'from' => $actions[ $index ]['value'],
				'to'   => $value,
			);
			$actions[ $index ] = $clean;
		}

		$entry = array( 'action' => 'approved' );
		if ( $edits ) {
			$entry['edits'] = $edits;
		}
		if ( ! BOL_Redirect_Triage_Proposal_Store::update( $id, 'busy', $entry, array( 'actions' => $actions ) ) ) {
			BOL_Redirect_Triage_Proposal_Store::release( $id, 'pending' );
			return new WP_Error( 'bol_rt_save', __( 'Couldn\'t save the approval.', 'bol-redirect-triage' ) );
		}
		$item->actions = $actions;

		if ( self::apply_on_approve() && ! is_wp_error( self::permitted( $actions ) ) ) {
			return self::apply( $item );
		}
		BOL_Redirect_Triage_Proposal_Store::release( $id, 'approved' );
		return self::apply_on_approve()
			? __( 'Approved. Someone allowed to make these changes still needs to apply it.', 'bol-redirect-triage' )
			: __( 'Approved; ready to apply.', 'bol-redirect-triage' );
	}

	/**
	 * Reject.
	 *
	 * @param int    $id   ID.
	 * @param string $note Why, optionally.
	 * @return string|WP_Error
	 */
	private static function reject( $id, $note ) {
		$item = BOL_Redirect_Triage_Proposal_Store::claim( $id, array( 'pending' ) );
		if ( ! $item ) {
			return self::not_available();
		}
		$entry = array( 'action' => 'rejected' );
		if ( '' !== trim( $note ) ) {
			$entry['note'] = trim( $note );
		}
		BOL_Redirect_Triage_Proposal_Store::update( $id, 'rejected', $entry );
		return __( 'Rejected.', 'bol-redirect-triage' );
	}

	/**
	 * Run a claimed proposal's actions in order. If one fails, the ones
	 * already run are undone, so nothing is left half applied; if even that
	 * fails, the proposal is "partial" and keeps the undo data for exactly
	 * the changes still on the site.
	 *
	 * @param object $item Claimed proposal.
	 * @return string|WP_Error
	 */
	private static function apply( $item ) {
		$id      = (int) $item->id;
		$allowed = self::permitted( $item->actions );
		if ( is_wp_error( $allowed ) ) {
			BOL_Redirect_Triage_Proposal_Store::release( $id, $item->status );
			return $allowed;
		}

		$undo = array();
		foreach ( $item->actions as $index => $action ) {
			$result = self::run( $action );
			if ( is_wp_error( $result ) ) {
				return self::abandon( $id, $item->actions, $undo, sprintf( '%s: %s', self::describe( $action ), $result->get_error_message() ) );
			}
			$undo[ $index ] = $result;
		}

		$saved = BOL_Redirect_Triage_Proposal_Store::update(
			$id,
			'applied',
			array( 'action' => 'applied' ),
			array(
				'undo'    => $undo,
				'message' => '',
			)
		);
		if ( ! $saved ) {
			return self::abandon( $id, $item->actions, $undo, __( 'The changes were made but what they replaced couldn\'t be recorded, so they were reversed.', 'bol-redirect-triage' ) );
		}
		return __( 'Applied.', 'bol-redirect-triage' );
	}

	/**
	 * Reverse what an apply did so far and record why it stopped.
	 *
	 * @param int    $id      ID.
	 * @param array  $actions Actions.
	 * @param array  $undo    Undo data of the actions that ran.
	 * @param string $message Why it stopped.
	 * @return WP_Error
	 */
	private static function abandon( $id, array $actions, array $undo, $message ) {
		$left = self::revert_all( $actions, $undo );
		if ( ! $left ) {
			BOL_Redirect_Triage_Proposal_Store::update(
				$id,
				'failed',
				array(
					'action'  => 'failed',
					'message' => $message,
				),
				array(
					'undo'    => null,
					'message' => $message,
				)
			);
			return new WP_Error( 'bol_rt_apply', $message );
		}
		/* translators: %s: what could not be put back. */
		$message .= ' ' . sprintf( __( 'Putting back the earlier changes also failed (%s); use Undo to try again.', 'bol-redirect-triage' ), implode( '; ', $left ) );
		self::mark_partial( $id, array_intersect_key( $undo, $left ), $message );
		return new WP_Error( 'bol_rt_apply', $message );
	}

	/**
	 * Record that some changes are still on the site.
	 *
	 * @param int    $id      ID.
	 * @param array  $undo    Undo data for exactly those changes.
	 * @param string $message Why.
	 * @return void
	 */
	private static function mark_partial( $id, array $undo, $message ) {
		$saved = BOL_Redirect_Triage_Proposal_Store::update(
			$id,
			'partial',
			array(
				'action'  => 'partial',
				'message' => $message,
			),
			array(
				'undo'    => $undo,
				'message' => $message,
			)
		);
		if ( ! $saved ) {
			// Keep whatever undo data the row already has rather than lose it.
			BOL_Redirect_Triage_Proposal_Store::update( $id, 'partial', array( 'action' => 'partial' ), array( 'message' => $message ) );
		}
	}

	/**
	 * Undo: reverse an applied (or partly reversed) proposal's changes, or
	 * reopen a decision. Back to pending either way, to decide again.
	 *
	 * @param int $id ID.
	 * @return string|WP_Error
	 */
	private static function undo( $id ) {
		$item = BOL_Redirect_Triage_Proposal_Store::claim( $id, array( 'applied', 'partial', 'approved', 'rejected', 'failed' ) );
		if ( ! $item ) {
			return self::not_available();
		}
		$reverses = in_array( $item->status, array( 'applied', 'partial' ), true );
		if ( $reverses ) {
			$allowed = self::permitted( $item->actions );
			if ( is_wp_error( $allowed ) ) {
				BOL_Redirect_Triage_Proposal_Store::release( $id, $item->status );
				return $allowed;
			}
			foreach ( $item->undo as $index => $data ) {
				if ( isset( $item->actions[ $index ] ) && is_array( $data ) && self::changed_since( $item->actions[ $index ], $data ) ) {
					BOL_Redirect_Triage_Proposal_Store::release( $id, $item->status );
					/* translators: %s: the change, e.g. Set the tagline setting. */
					return new WP_Error( 'bol_rt_changed', sprintf( __( 'Not undone: the value has been changed again since this was applied (%s). Change it back by hand if needed.', 'bol-redirect-triage' ), self::describe( $item->actions[ $index ] ) ) );
				}
			}
			$left = self::revert_all( $item->actions, $item->undo );
			if ( $left ) {
				/* translators: %s: what could not be put back. */
				$message = sprintf( __( 'Some changes couldn\'t be put back (%s); the rest were. Use Undo to try again.', 'bol-redirect-triage' ), implode( '; ', $left ) );
				self::mark_partial( $id, array_intersect_key( $item->undo, $left ), $message );
				return new WP_Error( 'bol_rt_revert', $message );
			}
		}
		BOL_Redirect_Triage_Proposal_Store::update(
			$id,
			'pending',
			array(
				'action' => 'undone',
				'was'    => $item->status,
			),
			array(
				'undo'    => null,
				'message' => '',
			)
		);
		return $reverses ? __( 'Undone: the changes are reversed and it\'s back in the queue.', 'bol-redirect-triage' ) : __( 'Back in the queue.', 'bol-redirect-triage' );
	}

	/**
	 * Reverse applied actions, last first.
	 *
	 * @param array $actions Actions.
	 * @param array $undo    Undo data by action index.
	 * @return array<int,string> The ones that couldn't be reversed, by index; empty when all were.
	 */
	private static function revert_all( array $actions, array $undo ) {
		$left = array();
		foreach ( array_reverse( array_keys( $undo ) ) as $index ) {
			if ( ! isset( $actions[ $index ] ) || ! is_array( $undo[ $index ] ) ) {
				continue;
			}
			$result = self::revert( $actions[ $index ], $undo[ $index ] );
			if ( is_wp_error( $result ) ) {
				$left[ $index ] = self::describe( $actions[ $index ] ) . ': ' . $result->get_error_message();
			}
		}
		return $left;
	}

	/**
	 * Whether the current user may make every one of these changes.
	 *
	 * @param array $actions Actions.
	 * @return true|WP_Error
	 */
	public static function permitted( array $actions ) {
		foreach ( $actions as $action ) {
			$error = self::check( $action );
			if ( '' !== $error ) {
				return new WP_Error( 'bol_rt_forbidden', self::describe( $action ) . ': ' . $error );
			}
		}
		return true;
	}

	/**
	 * Check one action can be run by the current user.
	 *
	 * @param array $action Action.
	 * @return string Error, or ''.
	 */
	private static function check( array $action ) {
		switch ( $action['type'] ) {
			case 'post_meta':
			case 'alt_text':
			case 'post_field':
			case 'post_status':
			case 'replace':
				$post = get_post( $action['post_id'] );
				if ( ! $post ) {
					return __( 'that post doesn\'t exist.', 'bol-redirect-triage' );
				}
				if ( ! current_user_can( 'edit_post', $post->ID ) ) {
					return __( 'you aren\'t allowed to edit that post.', 'bol-redirect-triage' );
				}
				if ( 'alt_text' === $action['type'] && 'attachment' !== $post->post_type ) {
					return __( 'that isn\'t a media item.', 'bol-redirect-triage' );
				}
				if ( 'post_meta' === $action['type'] ) {
					return self::meta_allowed( $action['key'], $post->ID );
				}
				if ( 'post_status' === $action['type'] && in_array( $action['value'], array( 'publish', 'private' ), true ) ) {
					$type = get_post_type_object( $post->post_type );
					if ( ! $type || ! current_user_can( $type->cap->publish_posts ) ) {
						return __( 'you aren\'t allowed to publish that.', 'bol-redirect-triage' );
					}
				}
				return '';
			case 'option':
				if ( ! current_user_can( 'manage_options' ) ) {
					return __( 'you aren\'t allowed to change settings.', 'bol-redirect-triage' );
				}
				return self::option_allowed( $action['name'] );
			case 'redirect':
				if ( ! BOL_Redirect_Triage_Redirection::available() ) {
					return __( 'the Redirection plugin isn\'t active.', 'bol-redirect-triage' );
				}
				if ( ! current_user_can( BOL_Redirect_Triage_Redirection::capability() ) ) {
					return __( 'you aren\'t allowed to add redirects.', 'bol-redirect-triage' );
				}
				return '';
		}
		return __( 'unknown action.', 'bol-redirect-triage' );
	}

	/**
	 * Whether a meta key may be set.
	 *
	 * @param string $key     Meta key.
	 * @param int    $post_id Post ID.
	 * @return string Error, or ''.
	 */
	private static function meta_allowed( $key, $post_id ) {
		// Meta keys compare case-insensitively in MySQL, so the lists must too.
		$lower   = strtolower( $key );
		$allowed = ! in_array( $lower, self::PROTECTED_META, true ) && 0 !== strpos( $lower, '_wp_trash_' );
		/**
		 * Filters whether a proposal may set a post meta key.
		 *
		 * @param bool   $allowed Whether it may.
		 * @param string $key     Meta key.
		 * @param int    $post_id Post ID.
		 */
		if ( ! apply_filters( 'bol_redirect_triage_meta_allowed', $allowed, $key, $post_id ) ) {
			return __( 'that field is managed by WordPress.', 'bol-redirect-triage' );
		}
		if ( count( get_post_meta( $post_id, $key, false ) ) > 1 ) {
			return __( 'that field has several values, which proposals can\'t change.', 'bol-redirect-triage' );
		}
		return '';
	}

	/**
	 * Whether an option may be set.
	 *
	 * @param string $name Option name.
	 * @return string Error, or ''.
	 */
	private static function option_allowed( $name ) {
		global $wpdb;
		// Option names compare case-insensitively in MySQL, so the lists must too.
		$lower   = strtolower( $name );
		$allowed = ! in_array( $lower, self::PROTECTED_OPTIONS, true )
			&& ! preg_match( '/user_roles$/', $lower ) // Any site's roles, on multisite too.
			&& 0 !== strpos( $lower, '_transient' )
			&& 0 !== strpos( $lower, '_site_transient' )
			&& 0 !== strpos( $lower, 'bol_redirect_triage' );
		/**
		 * Filters whether a proposal may set an option.
		 *
		 * @param bool   $allowed Whether it may.
		 * @param string $name    Option name.
		 */
		return apply_filters( 'bol_redirect_triage_option_allowed', $allowed, $name ) ? '' : __( 'that setting can\'t be changed by a proposal.', 'bol-redirect-triage' );
	}

	/**
	 * Run one action.
	 *
	 * @param array $action Action (checked).
	 * @return array|WP_Error Undo data.
	 */
	private static function run( array $action ) {
		switch ( $action['type'] ) {
			case 'post_meta':
			case 'alt_text':
				$key = self::meta_key( $action );
				$had = metadata_exists( 'post', $action['post_id'], $key );
				$was = $had ? get_post_meta( $action['post_id'], $key, true ) : null;
				update_post_meta( $action['post_id'], $key, wp_slash( $action['value'] ) );
				return array(
					'had' => $had,
					'was' => $was,
					'now' => get_post_meta( $action['post_id'], $key, true ),
				);

			case 'post_field':
				$was    = get_post_field( $action['field'], $action['post_id'], 'raw' );
				$result = wp_update_post(
					wp_slash(
						array(
							'ID'             => $action['post_id'],
							$action['field'] => $action['value'],
						)
					),
					true
				);
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				return array(
					'was' => $was,
					'now' => get_post_field( $action['field'], $action['post_id'], 'raw' ),
				);

			case 'post_status':
				$was = get_post_status( $action['post_id'] );
				if ( $was !== $action['value'] ) {
					$result = wp_update_post(
						array(
							'ID'          => $action['post_id'],
							'post_status' => $action['value'],
						),
						true
					);
					if ( is_wp_error( $result ) ) {
						return $result;
					}
				}
				// A future-dated post becomes "future", not "publish"; undo compares with what it became.
				return array(
					'was' => $was,
					'now' => get_post_status( $action['post_id'] ),
				);

			case 'option':
				$missing = new stdClass();
				$was     = get_option( $action['name'], $missing );
				update_option( $action['name'], $action['value'] );
				// Read back: sanitize_option may have changed it (the tagline is HTML-escaped, for one).
				return array(
					'had' => $was !== $missing,
					'was' => $was === $missing ? null : $was,
					'now' => get_option( $action['name'] ),
				);

			case 'replace':
				$before = (string) get_post_field( 'post_content', $action['post_id'], 'raw' );
				if ( false === strpos( $before, $action['search'] ) ) {
					return new WP_Error( 'bol_rt_not_found', __( 'the text to replace isn\'t in the content any more.', 'bol-redirect-triage' ) );
				}
				$result = wp_update_post(
					wp_slash(
						array(
							'ID'           => $action['post_id'],
							'post_content' => str_replace( $action['search'], $action['value'], $before ),
						)
					),
					true
				);
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				return array(
					'was' => $before,
					'now' => (string) get_post_field( 'post_content', $action['post_id'], 'raw' ),
				);

			case 'redirect':
				return self::run_redirect( $action );
		}
		return new WP_Error( 'bol_rt_type', __( 'unknown action.', 'bol-redirect-triage' ) );
	}

	/**
	 * Add a redirect (or a 404/410) in Redirection. Never to unpublished content.
	 *
	 * @param array $action Action.
	 * @return array|WP_Error
	 */
	private static function run_redirect( array $action ) {
		$group = BOL_Redirect_Triage::group_for_new();
		if ( in_array( $action['value'], array( '404', '410' ), true ) ) {
			$id = BOL_Redirect_Triage_Redirection::create_error( $action['source'], (int) $action['value'], $group );
		} else {
			$clean = BOL_Redirect_Triage_Urls::clean_target( $action['value'], BOL_Redirect_Triage_Redirection::home_host() );
			if ( null === $clean ) {
				return new WP_Error( 'bol_rt_target', __( 'the target must be a path on this site or a full http(s) URL.', 'bol-redirect-triage' ) );
			}
			if ( ! $clean['external'] ) {
				$found = BOL_Redirect_Triage_Redirection::target_post_id( $clean['url'] );
				if ( $found && 'publish' !== get_post_status( $found ) ) {
					return new WP_Error( 'bol_rt_unpublished', __( 'the target isn\'t published.', 'bol-redirect-triage' ) );
				}
				$from = (string) wp_parse_url( $action['source'], PHP_URL_PATH );
				$to   = (string) wp_parse_url( $clean['url'], PHP_URL_PATH );
				if ( untrailingslashit( $from ) === untrailingslashit( $to ) ) {
					return new WP_Error( 'bol_rt_loop', __( 'that would redirect the URL to itself.', 'bol-redirect-triage' ) );
				}
			}
			$id = BOL_Redirect_Triage_Redirection::create( $action['source'], $clean['url'], $group );
		}
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		return array(
			'created' => (int) $id,
			'now'     => BOL_Redirect_Triage_Redirection::snapshot( $id ),
		);
	}

	/**
	 * Whether something has changed what an applied action left.
	 *
	 * @param array $action Action.
	 * @param array $undo   Its undo data.
	 * @return bool
	 */
	private static function changed_since( array $action, array $undo ) {
		switch ( $action['type'] ) {
			case 'post_meta':
			case 'alt_text':
				$same = BOL_Redirect_Triage_Proposal_Schema::same( get_post_meta( $action['post_id'], self::meta_key( $action ), true ), array_key_exists( 'now', $undo ) ? $undo['now'] : $action['value'] );
				break;
			case 'post_field':
				$same = BOL_Redirect_Triage_Proposal_Schema::same( get_post_field( $action['field'], $action['post_id'], 'raw' ), $undo['now'] );
				break;
			case 'post_status':
				$same = get_post_status( $action['post_id'] ) === ( isset( $undo['now'] ) ? $undo['now'] : $action['value'] );
				break;
			case 'option':
				$same = BOL_Redirect_Triage_Proposal_Schema::same( get_option( $action['name'] ), array_key_exists( 'now', $undo ) ? $undo['now'] : $action['value'] );
				break;
			case 'redirect':
				// Gone already counts as unchanged: there is nothing left to delete.
				$current = empty( $undo['created'] ) ? null : BOL_Redirect_Triage_Redirection::snapshot( (int) $undo['created'] );
				$same    = null === $current || empty( $undo['now'] ) || BOL_Redirect_Triage_Proposal_Schema::same( $current, $undo['now'] );
				break;
			case 'replace':
				$same = (string) get_post_field( 'post_content', $action['post_id'], 'raw' ) === $undo['now'];
				break;
			default:
				$same = true;
		}
		return ! $same;
	}

	/**
	 * Reverse one action.
	 *
	 * @param array $action Action.
	 * @param array $undo   Its undo data.
	 * @return true|WP_Error
	 */
	private static function revert( array $action, array $undo ) {
		switch ( $action['type'] ) {
			case 'post_meta':
			case 'alt_text':
				if ( ! empty( $undo['had'] ) ) {
					update_post_meta( $action['post_id'], self::meta_key( $action ), wp_slash( $undo['was'] ) );
				} else {
					delete_post_meta( $action['post_id'], self::meta_key( $action ) );
				}
				return true;

			case 'post_field':
			case 'replace':
				$field  = 'replace' === $action['type'] ? 'post_content' : $action['field'];
				$result = wp_update_post(
					wp_slash(
						array(
							'ID'   => $action['post_id'],
							$field => $undo['was'],
						)
					),
					true
				);
				return is_wp_error( $result ) ? $result : true;

			case 'post_status':
				if ( get_post_status( $action['post_id'] ) === $undo['was'] ) {
					return true;
				}
				$result = wp_update_post(
					array(
						'ID'          => $action['post_id'],
						'post_status' => $undo['was'],
					),
					true
				);
				return is_wp_error( $result ) ? $result : true;

			case 'option':
				if ( ! empty( $undo['had'] ) ) {
					update_option( $action['name'], $undo['was'] );
				} else {
					delete_option( $action['name'] );
				}
				return true;

			case 'redirect':
				if ( ! empty( $undo['created'] ) ) {
					BOL_Redirect_Triage_Redirection::delete( (int) $undo['created'] );
				}
				return true;
		}
		return new WP_Error( 'bol_rt_type', __( 'unknown action.', 'bol-redirect-triage' ) );
	}

	/**
	 * Meta key an action writes.
	 *
	 * @param array $action Action.
	 * @return string
	 */
	private static function meta_key( array $action ) {
		return 'alt_text' === $action['type'] ? '_wp_attachment_image_alt' : $action['key'];
	}

	/**
	 * Plain-language summary of an action.
	 *
	 * @param array $action Action.
	 * @return string
	 */
	public static function describe( array $action ) {
		$title = isset( $action['post_id'] ) ? self::post_title( $action['post_id'] ) : '';
		$label = isset( $action['label'] ) ? $action['label'] : '';
		switch ( $action['type'] ) {
			case 'post_meta':
				/* translators: 1: field name, 2: post title. */
				return sprintf( __( 'Set %1$s on “%2$s”', 'bol-redirect-triage' ), '' !== $label ? $label : $action['key'], $title );
			case 'alt_text':
				/* translators: %s: image title. */
				return sprintf( __( 'Set the alt text of “%s”', 'bol-redirect-triage' ), $title );
			case 'post_field':
				/* translators: 1: field name, 2: post title. */
				return sprintf( __( 'Set the %1$s of “%2$s”', 'bol-redirect-triage' ), '' !== $label ? $label : self::field_label( $action['field'] ), $title );
			case 'post_status':
				$status = get_post_status_object( $action['value'] );
				/* translators: 1: post title, 2: status label. */
				return sprintf( __( 'Make “%1$s” %2$s', 'bol-redirect-triage' ), $title, $status ? strtolower( $status->label ) : $action['value'] );
			case 'option':
				/* translators: %s: setting name. */
				return sprintf( __( 'Set the %s setting', 'bol-redirect-triage' ), '' !== $label ? $label : $action['name'] );
			case 'replace':
				/* translators: %s: post title. */
				return sprintf( __( 'Replace text in “%s”', 'bol-redirect-triage' ), $title );
			case 'redirect':
				if ( in_array( $action['value'], array( '404', '410' ), true ) ) {
					/* translators: 1: old path, 2: status code. */
					return sprintf( __( 'Make %1$s answer %2$s', 'bol-redirect-triage' ), $action['source'], $action['value'] );
				}
				/* translators: %s: old path. */
				return sprintf( __( 'Redirect %s', 'bol-redirect-triage' ), $action['source'] );
		}
		return $action['type'];
	}

	/**
	 * What undo won't put back exactly for this action, in plain words, so
	 * the reviewer knows before approving.
	 *
	 * @param array $action Action.
	 * @return string[]
	 */
	public static function caveats( array $action ) {
		$notes = array();
		if ( 'post_status' === $action['type'] && in_array( $action['value'], array( 'publish', 'private' ), true ) ) {
			$post = get_post( $action['post_id'] );
			if ( $post && 'publish' === $action['value'] && strtotime( $post->post_date_gmt . ' UTC' ) > time() && '0000-00-00 00:00:00' !== $post->post_date_gmt ) {
				$notes[] = __( 'Its date is in the future, so it will be scheduled for that date, not published now.', 'bol-redirect-triage' );
			}
			if ( $post && ! in_array( $post->post_status, array( 'publish', 'private', 'future' ), true ) ) {
				$notes[] = __( 'Undo makes it unpublished again but keeps the publish date (and the address, if it had none yet) that publishing gives it.', 'bol-redirect-triage' );
			}
		}
		if ( in_array( $action['type'], array( 'post_meta', 'alt_text', 'option' ), true ) ) {
			$now = 'option' === $action['type'] ? get_option( $action['name'] ) : get_post_meta( $action['post_id'], self::meta_key( $action ), true );
			if ( self::has_object( $now ) ) {
				$notes[] = __( 'The current value is a structured PHP object. Undo puts back its data, but as a plain list rather than the original object, which some plugins can\'t read.', 'bol-redirect-triage' );
			}
		}
		return $notes;
	}

	/**
	 * Whether a value contains a PHP object anywhere.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function has_object( $value ) {
		if ( is_object( $value ) ) {
			return true;
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $inner ) {
				if ( self::has_object( $inner ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * The value an action would replace, as it stands now, for display.
	 *
	 * @param array $action Action.
	 * @return string|null Null when there is nothing meaningful to show.
	 */
	public static function current( array $action ) {
		switch ( $action['type'] ) {
			case 'post_meta':
			case 'alt_text':
				return get_post( $action['post_id'] ) ? self::display( get_post_meta( $action['post_id'], self::meta_key( $action ), true ) ) : null;
			case 'post_field':
				return get_post( $action['post_id'] ) ? self::display( get_post_field( $action['field'], $action['post_id'], 'raw' ) ) : null;
			case 'post_status':
				$status = get_post_status_object( (string) get_post_status( $action['post_id'] ) );
				return $status ? $status->label : null;
			case 'option':
				return self::display( get_option( $action['name'], '' ) );
			case 'replace':
				$content = (string) get_post_field( 'post_content', $action['post_id'], 'raw' );
				$count   = '' === $content ? 0 : substr_count( $content, $action['search'] );
				/* translators: %d: number of times the text appears. */
				return $count ? sprintf( _n( 'Found %d time', 'Found %d times', $count, 'bol-redirect-triage' ), $count ) : __( 'Not found in the content now', 'bol-redirect-triage' );
		}
		return null;
	}

	/**
	 * A value as text.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function display( $value ) {
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		return is_scalar( $value ) || null === $value ? (string) $value : (string) wp_json_encode( $value );
	}

	/**
	 * Title of a post, or its ID if it has none or is gone.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private static function post_title( $post_id ) {
		$title = get_post( $post_id ) ? get_the_title( $post_id ) : '';
		/* translators: %d: post ID. */
		return '' !== $title ? $title : sprintf( __( 'post %d', 'bol-redirect-triage' ), $post_id );
	}

	/**
	 * Label for a post field.
	 *
	 * @param string $field Field.
	 * @return string
	 */
	private static function field_label( $field ) {
		$labels = array(
			'post_title'     => __( 'title', 'bol-redirect-triage' ),
			'post_excerpt'   => __( 'excerpt', 'bol-redirect-triage' ),
			'post_content'   => __( 'content', 'bol-redirect-triage' ),
			'post_name'      => __( 'slug', 'bol-redirect-triage' ),
			'menu_order'     => __( 'order', 'bol-redirect-triage' ),
			'comment_status' => __( 'comment setting', 'bol-redirect-triage' ),
			'ping_status'    => __( 'pingback setting', 'bol-redirect-triage' ),
		);
		return isset( $labels[ $field ] ) ? $labels[ $field ] : $field;
	}

	/**
	 * Error for a proposal that is gone or already decided.
	 *
	 * @return WP_Error
	 */
	private static function not_available() {
		return new WP_Error( 'bol_rt_taken', __( 'That proposal has already been decided, or someone is deciding it right now. Reload to see where it stands.', 'bol-redirect-triage' ) );
	}
}
