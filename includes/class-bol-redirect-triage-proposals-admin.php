<?php
/**
 * The Proposals tab of Tools → Redirect Triage.
 *
 * @package BOL_Redirect_Triage
 */

defined( 'ABSPATH' ) || exit;

/**
 * Review proposals: approve, edit then approve, reject, apply, undo; import
 * and export.
 */
class BOL_Redirect_Triage_Proposals_Admin {

	/**
	 * The screen this tab belongs to.
	 *
	 * @var BOL_Redirect_Triage_Admin
	 */
	private $screen;

	/**
	 * Hook up the form handlers.
	 *
	 * @param BOL_Redirect_Triage_Admin $screen The Redirect Triage screen.
	 */
	public function __construct( BOL_Redirect_Triage_Admin $screen ) {
		$this->screen = $screen;
		foreach ( array( 'proposal', 'proposal_group', 'proposal_import', 'proposal_export' ) as $action ) {
			add_action( 'admin_post_bol_rt_' . $action, array( $this, 'handle_' . $action ) );
		}
	}

	/**
	 * Render the tab.
	 *
	 * @return void
	 */
	public function render() {
		BOL_Redirect_Triage_Proposal_Store::maybe_install();
		BOL_Redirect_Triage_Proposal_Store::recover_stale();
		$counts = BOL_Redirect_Triage_Proposal_Store::counts();
		$line   = sprintf(
			/* translators: 1-5: counts. */
			__( '%1$d to review · %2$d approved, not applied yet · %3$d applied · %4$d rejected · %5$d failed', 'bol-redirect-triage' ),
			$counts['pending'],
			$counts['approved'],
			$counts['applied'],
			$counts['rejected'],
			$counts['failed']
		);
		if ( $counts['partial'] ) {
			/* translators: %d: count. */
			$line .= ' · ' . sprintf( __( '%d partly reversed (undo again)', 'bol-redirect-triage' ), $counts['partial'] );
		}
		if ( $counts['busy'] ) {
			/* translators: %d: count. */
			$line .= ' · ' . sprintf( __( '%d being changed right now', 'bol-redirect-triage' ), $counts['busy'] );
		}
		printf( '<p class="bol-rt-counts">%s</p>', esc_html( $line ) );

		if ( ! current_user_can( BOL_Redirect_Triage_Proposals::review_capability() ) ) {
			echo '<p>' . esc_html__( 'You aren\'t allowed to review proposals.', 'bol-redirect-triage' ) . '</p>';
		} else {
			$this->render_groups();
			$this->render_pending();
			$this->render_approved();
			$this->render_recent();
		}
		$this->render_import();
	}

	/**
	 * Pending proposals by group, each with approve-all.
	 *
	 * @return void
	 */
	private function render_groups() {
		$groups = BOL_Redirect_Triage_Proposal_Store::pending_groups();
		if ( count( $groups ) < 2 && ! ( 1 === count( $groups ) && $groups[0]['pending'] > 1 ) ) {
			return;
		}
		$current = $this->current_group();
		echo '<h2>' . esc_html__( 'Groups', 'bol-redirect-triage' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Approve a whole group when you trust it, and look closely only at the rest. Approving a group doesn\'t let you edit values first.', 'bol-redirect-triage' ) . '</p>';
		echo '<table class="widefat striped bol-rt-groups"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Group', 'bol-redirect-triage' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'To review', 'bol-redirect-triage' ) . '</th>';
		echo '<th scope="col"><span class="screen-reader-text">' . esc_html__( 'Actions', 'bol-redirect-triage' ) . '</span></th>';
		echo '</tr></thead><tbody>';
		foreach ( $groups as $n ) {
			$group = $n['group'];
			$name  = '' !== $group ? $group : __( '(no group)', 'bol-redirect-triage' );
			echo '<tr><td>';
			if ( $current === $group ) {
				echo '<strong>' . esc_html( $name ) . '</strong>';
			} else {
				printf( '<a href="%s">%s</a>', esc_url( add_query_arg( 'group', rawurlencode( $group ), $this->screen->page_url( 'proposals' ) ) ), esc_html( $name ) );
			}
			echo '</td><td>' . esc_html( number_format_i18n( $n['pending'] ) );
			if ( $n['high'] ) {
				/* translators: %s: number of high-confidence proposals. */
				echo ' <span class="bol-rt-meta">' . esc_html( sprintf( __( '(%s high confidence)', 'bol-redirect-triage' ), number_format_i18n( $n['high'] ) ) ) . '</span>';
			}
			echo '</td><td>';
			/* translators: 1: number of proposals, 2: group name. */
			$this->group_button( $group, '', sprintf( _n( 'Approve %1$s in %2$s', 'Approve all %1$s in %2$s', $n['pending'], 'bol-redirect-triage' ), number_format_i18n( $n['pending'] ), $name ) );
			if ( $n['high'] && $n['high'] < $n['pending'] ) {
				/* translators: %s: number of proposals. */
				$this->group_button( $group, 'high', sprintf( _n( 'Approve the %s high-confidence one', 'Approve the %s high-confidence ones', $n['high'], 'bol-redirect-triage' ), number_format_i18n( $n['high'] ) ) );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		if ( null !== $current ) {
			printf( '<p><a href="%s">%s</a></p>', esc_url( $this->screen->page_url( 'proposals' ) ), esc_html__( 'Show every group', 'bol-redirect-triage' ) );
		}
	}

	/**
	 * One approve-a-group form.
	 *
	 * @param string $group      Group.
	 * @param string $confidence Confidence filter.
	 * @param string $label      Button text.
	 * @return void
	 */
	private function group_button( $group, $confidence, $label ) {
		printf(
			'<form method="post" action="%s" class="bol-rt-inline" data-bol-rt-confirm="%s">',
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_attr( BOL_Redirect_Triage_Proposals::apply_on_approve() ? __( 'Approve these, and apply each one you\'re allowed to? Each can still be undone on its own.', 'bol-redirect-triage' ) : __( 'Approve all of these?', 'bol-redirect-triage' ) )
		);
		wp_nonce_field( 'bol_rt_proposal_group' );
		printf(
			'<input type="hidden" name="action" value="bol_rt_proposal_group"><input type="hidden" name="group" value="%s"><input type="hidden" name="confidence" value="%s">',
			esc_attr( $group ),
			esc_attr( $confidence )
		);
		submit_button( $label, 'small', 'submit', false );
		echo '</form> ';
	}

	/**
	 * Group chosen in the URL, or null for all.
	 *
	 * @return string|null
	 */
	private function current_group() {
		// Kept exactly as sent: it is only compared, in a prepared query, and escaped on output. Sanitising would make some group names unreachable.
		return isset( $_GET['group'] ) && is_string( $_GET['group'] ) ? (string) wp_unslash( $_GET['group'] ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- navigation only; see above.
	}

	/**
	 * The next pending proposals.
	 *
	 * @return void
	 */
	private function render_pending() {
		$settings = BOL_Redirect_Triage::settings();
		$items    = BOL_Redirect_Triage_Proposal_Store::in_status( 'pending', $settings['batch_size'], $this->current_group() );
		echo '<h2>' . esc_html__( 'To review', 'bol-redirect-triage' ) . '</h2>';
		if ( ! $items ) {
			echo '<p>' . esc_html__( 'Nothing to review.', 'bol-redirect-triage' ) . '</p>';
			return;
		}
		echo '<p class="description">' . esc_html__( 'Each proposal says what would change. Where a value can be edited, change it before approving to use your version instead.', 'bol-redirect-triage' ) . '</p>';
		foreach ( $items as $item ) {
			$this->render_proposal( $item );
		}
	}

	/**
	 * One pending proposal, as a form.
	 *
	 * @param object $item Proposal.
	 * @return void
	 */
	private function render_proposal( $item ) {
		$applies = BOL_Redirect_Triage_Proposals::apply_on_approve() && ! is_wp_error( BOL_Redirect_Triage_Proposals::permitted( $item->actions ) );

		echo '<div class="bol-rt-proposal"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'bol_rt_proposal' );
		printf( '<input type="hidden" name="action" value="bol_rt_proposal"><input type="hidden" name="id" value="%d">', (int) $item->id );

		echo '<h3>' . esc_html( $item->question ) . '</h3>';
		$meta = array( '#' . (int) $item->id );
		if ( '' !== $item->grp ) {
			$meta[] = $item->grp;
		}
		if ( '' !== $item->confidence ) {
			$meta[] = $this->confidence_label( $item->confidence );
		}
		echo '<p class="bol-rt-meta">' . esc_html( implode( ' · ', $meta ) ) . '</p>';
		$this->render_context( $item->context );

		echo '<table class="widefat bol-rt-actions"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Change', 'bol-redirect-triage' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Now', 'bol-redirect-triage' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Proposed', 'bol-redirect-triage' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $item->actions as $index => $action ) {
			$this->render_action( (int) $item->id, $index, $action );
		}
		echo '</tbody></table>';

		printf(
			'<p class="bol-rt-decide"><label>%s <input type="text" name="note" class="regular-text"></label></p><p>',
			esc_html__( 'Note, if rejecting (optional):', 'bol-redirect-triage' )
		);
		printf( '<button type="submit" name="decision" value="approve" class="button button-primary">%s</button> ', esc_html( $applies ? __( 'Approve and apply', 'bol-redirect-triage' ) : __( 'Approve', 'bol-redirect-triage' ) ) );
		printf( '<button type="submit" name="decision" value="reject" class="button">%s</button>', esc_html__( 'Reject', 'bol-redirect-triage' ) );
		echo '</p></form></div>';
	}

	/**
	 * One action row.
	 *
	 * @param int   $id     Proposal ID.
	 * @param int   $index  Action index.
	 * @param array $action Action.
	 * @return void
	 */
	private function render_action( $id, $index, array $action ) {
		echo '<tr><td>' . esc_html( BOL_Redirect_Triage_Proposals::describe( $action ) );
		if ( ! empty( $action['post_id'] ) && get_post( $action['post_id'] ) ) {
			$links = array();
			$view  = 'attachment' === get_post_type( $action['post_id'] ) ? wp_get_attachment_url( $action['post_id'] ) : get_permalink( $action['post_id'] );
			if ( $view ) {
				$links[] = sprintf( '<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>', esc_url( $view ), esc_html__( 'View', 'bol-redirect-triage' ) );
			}
			$edit = get_edit_post_link( $action['post_id'] );
			if ( $edit ) {
				$links[] = sprintf( '<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>', esc_url( $edit ), esc_html__( 'Edit', 'bol-redirect-triage' ) );
			}
			if ( $links ) {
				echo '<div class="bol-rt-links">' . wp_kses_post( implode( ' · ', $links ) ) . '</div>';
			}
		}
		foreach ( BOL_Redirect_Triage_Proposals::caveats( $action ) as $caveat ) {
			echo '<div class="bol-rt-caveat">' . esc_html( $caveat ) . '</div>';
		}
		if ( 'replace' === $action['type'] ) {
			echo '<div class="bol-rt-meta">' . esc_html__( 'Replace:', 'bol-redirect-triage' ) . ' <code>' . esc_html( $action['search'] ) . '</code></div>';
		}
		echo '</td><td>';
		$now = BOL_Redirect_Triage_Proposals::current( $action );
		echo null === $now ? '—' : ( '' === $now ? '<em>' . esc_html__( '(empty)', 'bol-redirect-triage' ) . '</em>' : '<span class="bol-rt-value">' . esc_html( $now ) . '</span>' );
		echo '</td><td>';
		$proposed = BOL_Redirect_Triage_Proposals::display( $action['value'] );
		if ( ! empty( $action['editable'] ) ) {
			printf(
				'<label class="screen-reader-text" for="bol-rt-v-%1$d-%2$d">%3$s</label><textarea id="bol-rt-v-%1$d-%2$d" name="values[%2$d]" rows="%4$d" class="large-text">' . "\n" . '%5$s</textarea>',
				(int) $id,
				(int) $index,
				esc_html__( 'Proposed value', 'bol-redirect-triage' ),
				strlen( $proposed ) > 120 ? 4 : 2,
				esc_textarea( $proposed )
			);
		} else {
			echo '' === $proposed ? '<em>' . esc_html__( '(empty)', 'bol-redirect-triage' ) . '</em>' : '<span class="bol-rt-value">' . esc_html( $proposed ) . '</span>';
		}
		echo '</td></tr>';
	}

	/**
	 * Context: explanation, before/after, links.
	 *
	 * @param array $context Context.
	 * @return void
	 */
	private function render_context( array $context ) {
		if ( '' !== $context['text'] ) {
			echo '<p>' . esc_html( $context['text'] ) . '</p>';
		}
		if ( '' !== $context['before'] || '' !== $context['after'] ) {
			echo '<dl class="bol-rt-compare">';
			if ( '' !== $context['before'] ) {
				echo '<dt>' . esc_html__( 'Before', 'bol-redirect-triage' ) . '</dt><dd>' . esc_html( $context['before'] ) . '</dd>';
			}
			if ( '' !== $context['after'] ) {
				echo '<dt>' . esc_html__( 'After', 'bol-redirect-triage' ) . '</dt><dd>' . esc_html( $context['after'] ) . '</dd>';
			}
			echo '</dl>';
		}
		if ( $context['links'] ) {
			$links = array();
			foreach ( $context['links'] as $link ) {
				$url     = 0 === strpos( $link['url'], '/' ) ? home_url( $link['url'] ) : $link['url'];
				$links[] = sprintf( '<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>', esc_url( $url ), esc_html( $link['label'] ) );
			}
			echo '<p class="bol-rt-links">' . wp_kses_post( implode( ' · ', $links ) ) . '</p>';
		}
	}

	/**
	 * Approved proposals waiting to be applied.
	 *
	 * @return void
	 */
	private function render_approved() {
		$items = BOL_Redirect_Triage_Proposal_Store::in_status( 'approved', 50 );
		if ( ! $items ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Approved, not applied yet', 'bol-redirect-triage' ) . '</h2>';
		$this->render_table( $items, true );
	}

	/**
	 * Recently decided proposals, with undo.
	 *
	 * @return void
	 */
	private function render_recent() {
		$items = array_filter(
			BOL_Redirect_Triage_Proposal_Store::recent( 20 ),
			static function ( $item ) {
				return 'approved' !== $item->status;
			}
		);
		if ( ! $items ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Recent decisions', 'bol-redirect-triage' ) . '</h2>';
		$this->render_table( $items, false );
	}

	/**
	 * A table of decided proposals.
	 *
	 * @param object[] $items      Proposals.
	 * @param bool     $with_apply Offer Apply.
	 * @return void
	 */
	private function render_table( array $items, $with_apply ) {
		echo '<table class="widefat striped bol-rt-recent"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Proposal', 'bol-redirect-triage' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Decision', 'bol-redirect-triage' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'By', 'bol-redirect-triage' ) . '</th>';
		echo '<th scope="col"><span class="screen-reader-text">' . esc_html__( 'Actions', 'bol-redirect-triage' ) . '</span></th>';
		echo '</tr></thead><tbody>';
		foreach ( $items as $item ) {
			$last = self::last_decision( $item );
			$user = ! empty( $last['user'] ) ? get_userdata( (int) $last['user'] ) : false;
			echo '<tr><td>' . esc_html( $item->question );
			// Show the values themselves: whoever applies must see what an earlier reviewer may have edited.
			echo '<ul class="bol-rt-meta bol-rt-changes">';
			foreach ( $item->actions as $action ) {
				$value = BOL_Redirect_Triage_Proposals::display( $action['value'] );
				printf(
					'<li>%s: <span class="bol-rt-value">%s</span></li>',
					esc_html( BOL_Redirect_Triage_Proposals::describe( $action ) ),
					esc_html( strlen( $value ) > 300 ? substr( $value, 0, 300 ) . '…' : $value )
				);
				foreach ( BOL_Redirect_Triage_Proposals::caveats( $action ) as $caveat ) {
					echo '<li class="bol-rt-caveat">' . esc_html( $caveat ) . '</li>';
				}
			}
			echo '</ul></td>';
			echo '<td>' . esc_html( $this->status_label( $item->status ) );
			if ( ! empty( $last['edits'] ) ) {
				echo ' <span class="bol-rt-meta">' . esc_html__( '(edited)', 'bol-redirect-triage' ) . '</span>';
			}
			if ( ! empty( $last['note'] ) ) {
				echo '<div class="bol-rt-meta">' . esc_html( $last['note'] ) . '</div>';
			}
			if ( '' !== (string) $item->message ) {
				echo '<div class="bol-rt-meta bol-rt-error">' . esc_html( $item->message ) . '</div>';
			}
			printf(
				'</td><td>%s<br><span class="bol-rt-meta">%s</span></td><td>',
				esc_html( $user ? $user->display_name : '—' ),
				esc_html( ! empty( $last['time'] ) ? sprintf( /* translators: %s: time ago. */ __( '%s ago', 'bol-redirect-triage' ), human_time_diff( (int) $last['time'] ) ) : '' )
			);
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="bol-rt-inline">';
			wp_nonce_field( 'bol_rt_proposal' );
			printf( '<input type="hidden" name="action" value="bol_rt_proposal"><input type="hidden" name="id" value="%d">', (int) $item->id );
			if ( 'partial' !== $item->status && ( $with_apply || 'failed' === $item->status ) && ! is_wp_error( BOL_Redirect_Triage_Proposals::permitted( $item->actions ) ) ) {
				printf( '<button type="submit" name="decision" value="apply" class="button button-small button-primary">%s</button> ', esc_html( 'failed' === $item->status ? __( 'Try again', 'bol-redirect-triage' ) : __( 'Apply', 'bol-redirect-triage' ) ) );
			}
			printf(
				'<button type="submit" name="decision" value="undo" class="button button-small">%s</button>',
				esc_html( 'applied' === $item->status ? __( 'Undo', 'bol-redirect-triage' ) : ( 'partial' === $item->status ? __( 'Undo the rest', 'bol-redirect-triage' ) : __( 'Back to review', 'bol-redirect-triage' ) ) )
			);
			echo '</form></td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Import and export.
	 *
	 * @return void
	 */
	private function render_import() {
		echo '<h2>' . esc_html__( 'Import and export', 'bol-redirect-triage' ) . '</h2>';
		if ( current_user_can( BOL_Redirect_Triage_Proposals::import_capability() ) ) {
			echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'bol_rt_proposal_import' );
			echo '<input type="hidden" name="action" value="bol_rt_proposal_import">';
			printf(
				'<p><label for="bol-rt-proposals-file">%s</label><br><input id="bol-rt-proposals-file" type="file" name="file" accept=".json,application/json"></p><p class="description">%s</p>',
				esc_html__( 'Proposals file (JSON)', 'bol-redirect-triage' ),
				esc_html__( 'A list of proposals, as described in the readme. Proposals with a key that is already queued are skipped, so the same file can be imported again safely. WP-CLI: wp redirect-triage proposals import <file>.', 'bol-redirect-triage' )
			);
			submit_button( __( 'Import', 'bol-redirect-triage' ), 'secondary', 'submit', false );
			echo '</form>';
		}
		printf(
			'<p><a class="button" href="%s">%s</a></p>',
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=bol_rt_proposal_export' ), 'bol_rt_proposal_export' ) ),
			esc_html__( 'Download every proposal and its decision (CSV)', 'bol-redirect-triage' )
		);
	}

	/**
	 * Approve, reject, apply or undo one proposal.
	 *
	 * @return void
	 */
	public function handle_proposal() {
		$this->guard( 'bol_rt_proposal', BOL_Redirect_Triage_Proposals::review_capability() );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in guard().
		$id       = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$decision = isset( $_POST['decision'] ) ? sanitize_key( wp_unslash( $_POST['decision'] ) ) : '';
		$values   = array();
		if ( isset( $_POST['values'] ) && is_array( $_POST['values'] ) ) {
			foreach ( wp_unslash( $_POST['values'] ) as $index => $value ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- values are stored as typed, like the post editor; checked by the schema and escaped on output.
				if ( is_string( $value ) ) {
					$values[ (int) $index ] = $value;
				}
			}
		}
		$note = isset( $_POST['note'] ) ? sanitize_text_field( wp_unslash( $_POST['note'] ) ) : '';
		// phpcs:enable

		$result = BOL_Redirect_Triage_Proposals::decide(
			$id,
			$decision,
			array(
				'values' => $values,
				'note'   => $note,
			)
		);
		// Name the proposal in the notice: after a reload, "#12" alone means nothing.
		$item  = BOL_Redirect_Triage_Proposal_Store::get( $id );
		$which = $item ? sprintf( '#%d “%s”', $id, $item->question ) : '#' . $id;
		if ( is_wp_error( $result ) ) {
			$this->screen->back( array(), array( $which . ': ' . $result->get_error_message() ), 'proposals' );
		}
		$this->screen->back( array( $which . ': ' . $result ), array(), 'proposals' );
	}

	/**
	 * Approve a group.
	 *
	 * @return void
	 */
	public function handle_proposal_group() {
		$this->guard( 'bol_rt_proposal_group', BOL_Redirect_Triage_Proposals::review_capability() );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in guard().
		$group      = isset( $_POST['group'] ) && is_string( $_POST['group'] ) ? (string) wp_unslash( $_POST['group'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared exactly in a prepared query, never output unescaped.
		$confidence = isset( $_POST['confidence'] ) ? sanitize_key( wp_unslash( $_POST['confidence'] ) ) : '';
		// phpcs:enable
		$result = BOL_Redirect_Triage_Proposals::approve_group( $group, $confidence );
		$done   = array(
			/* translators: %d: number of proposals. */
			sprintf( _n( '%d proposal approved.', '%d proposals approved.', count( $result['done'] ), 'bol-redirect-triage' ), count( $result['done'] ) ),
		);
		if ( $result['left'] ) {
			/* translators: %d: number of proposals. */
			$done[] = sprintf( _n( '%d more is still pending in the group; approve the group again to continue.', '%d more are still pending in the group; approve the group again to continue.', $result['left'], 'bol-redirect-triage' ), $result['left'] );
		}
		$this->screen->back( $done, array_slice( $result['fail'], 0, 20 ), 'proposals' );
	}

	/**
	 * Import an uploaded JSON file.
	 *
	 * @return void
	 */
	public function handle_proposal_import() {
		$this->guard( 'bol_rt_proposal_import', BOL_Redirect_Triage_Proposals::import_capability() );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in guard().
		$file = isset( $_FILES['file'] ) && is_array( $_FILES['file'] ) ? $_FILES['file'] : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- only tmp_name, error and size are read, and checked below.
		// phpcs:enable
		$tmp = isset( $file['tmp_name'] ) ? (string) $file['tmp_name'] : '';
		if ( '' === $tmp || ! empty( $file['error'] ) || ! is_uploaded_file( $tmp ) ) {
			$this->screen->back( array(), array( __( 'Choose a JSON file to import.', 'bol-redirect-triage' ) ), 'proposals' );
		}
		if ( (int) $file['size'] > 10 * MB_IN_BYTES ) {
			$this->screen->back( array(), array( __( 'That file is over 10 MB; import it with WP-CLI instead.', 'bol-redirect-triage' ) ), 'proposals' );
		}
		$items = BOL_Redirect_Triage_Proposal_Schema::file_items( json_decode( (string) file_get_contents( $tmp ), true ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local upload.
		if ( null === $items ) {
			$this->screen->back( array(), array( __( 'That isn\'t a list of proposals in JSON.', 'bol-redirect-triage' ) ), 'proposals' );
		}
		$result = BOL_Redirect_Triage_Proposals::import( $items );
		$this->screen->back(
			array(
				/* translators: 1: added, 2: skipped. */
				sprintf( __( '%1$d proposals added; %2$d skipped because they were already queued.', 'bol-redirect-triage' ), $result['added'], $result['skipped'] ),
			),
			array_slice( $result['errors'], 0, 20 ),
			'proposals'
		);
	}

	/**
	 * Download every proposal as CSV.
	 *
	 * @return void
	 */
	public function handle_proposal_export() {
		$this->guard( 'bol_rt_proposal_export', BOL_Redirect_Triage_Redirection::capability() );
		BOL_Redirect_Triage_Proposal_Store::maybe_install();
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="proposals-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming the download.
		fputcsv( $out, array( 'id', 'key', 'group', 'confidence', 'question', 'changes', 'status', 'decided_by', 'decided_at', 'edited', 'note', 'message', 'actions_json' ), ',', '"', '' );
		foreach ( BOL_Redirect_Triage_Proposal_Store::all() as $item ) {
			$last = self::last_decision( $item );
			$user = ! empty( $last['user'] ) ? get_userdata( (int) $last['user'] ) : false;
			$row  = array(
				$item->id,
				(string) $item->ext_key,
				$item->grp,
				$item->confidence,
				$item->question,
				implode( '; ', array_map( array( 'BOL_Redirect_Triage_Proposals', 'describe' ), $item->actions ) ),
				$item->status,
				$user ? $user->user_login : '',
				! empty( $last['time'] ) ? gmdate( 'c', (int) $last['time'] ) : '',
				! empty( $last['edits'] ) ? 'yes' : '',
				! empty( $last['note'] ) ? $last['note'] : '',
				(string) $item->message,
				wp_json_encode( $item->actions ),
			);
			fputcsv( $out, array_map( array( __CLASS__, 'csv_cell' ), $row ), ',', '"', '' ); // No escape character: RFC 4180 quoting only.
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- see fopen.
		exit;
	}

	/**
	 * Keep a spreadsheet from reading a cell as a formula.
	 *
	 * @param mixed $value Cell.
	 * @return string
	 */
	private static function csv_cell( $value ) {
		$value = (string) $value;
		return '' !== $value && false !== strpos( "=+-@\t\r", $value[0] ) && ! is_numeric( $value ) ? "'" . $value : $value;
	}

	/**
	 * The latest decision in a proposal's history (not "added").
	 *
	 * @param object $item Proposal.
	 * @return array
	 */
	private static function last_decision( $item ) {
		for ( $i = count( $item->history ) - 1; $i >= 0; $i-- ) {
			if ( isset( $item->history[ $i ]['action'] ) && 'added' !== $item->history[ $i ]['action'] ) {
				$entry = $item->history[ $i ];
				// Edits and notes are on the approve or reject entry, which "applied" follows.
				if ( 'applied' === $entry['action'] && isset( $item->history[ $i - 1 ]['edits'] ) ) {
					$entry['edits'] = $item->history[ $i - 1 ]['edits'];
				}
				return $entry;
			}
		}
		return array();
	}

	/**
	 * Nonce and capability check.
	 *
	 * @param string $action Nonce action.
	 * @param string $cap    Capability.
	 * @return void
	 */
	private function guard( $action, $cap ) {
		if ( ! current_user_can( BOL_Redirect_Triage_Redirection::capability() ) || ! current_user_can( $cap ) ) {
			wp_die( esc_html__( 'You aren\'t allowed to do that.', 'bol-redirect-triage' ), 403 );
		}
		check_admin_referer( $action );
		BOL_Redirect_Triage_Proposal_Store::maybe_install();
	}

	/**
	 * Label for a status.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	private function status_label( $status ) {
		$labels = array(
			'pending'  => __( 'To review', 'bol-redirect-triage' ),
			'approved' => __( 'Approved', 'bol-redirect-triage' ),
			'applied'  => __( 'Applied', 'bol-redirect-triage' ),
			'rejected' => __( 'Rejected', 'bol-redirect-triage' ),
			'failed'   => __( 'Approved, but applying failed', 'bol-redirect-triage' ),
			'partial'  => __( 'Partly reversed', 'bol-redirect-triage' ),
			'busy'     => __( 'Being changed', 'bol-redirect-triage' ),
		);
		return isset( $labels[ $status ] ) ? $labels[ $status ] : $status;
	}

	/**
	 * Label for a confidence.
	 *
	 * @param string $confidence Confidence.
	 * @return string
	 */
	private function confidence_label( $confidence ) {
		$labels = array(
			'high'   => __( 'high confidence', 'bol-redirect-triage' ),
			'medium' => __( 'medium confidence', 'bol-redirect-triage' ),
			'low'    => __( 'low confidence', 'bol-redirect-triage' ),
		);
		return isset( $labels[ $confidence ] ) ? $labels[ $confidence ] : $confidence;
	}
}
