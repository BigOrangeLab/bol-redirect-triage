<?php
/**
 * Tools → Redirect Triage.
 *
 * @package BOL_Redirect_Triage
 */

defined( 'ABSPATH' ) || exit;

/**
 * The admin screen: import, a batch of pending URLs, recent decisions with
 * undo, proposals (see BOL_Redirect_Triage_Proposals_Admin), and settings. Every form posts to admin-post.php with a nonce and a
 * capability check, then redirects back with a notice.
 */
class BOL_Redirect_Triage_Admin {

	const PAGE = 'bol-redirect-triage';

	/**
	 * The Proposals tab.
	 *
	 * @var BOL_Redirect_Triage_Proposals_Admin
	 */
	private $proposals;

	/**
	 * Hook in.
	 */
	public function __construct() {
		$this->proposals = new BOL_Redirect_Triage_Proposals_Admin( $this );
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		foreach ( array( 'save', 'import', 'undo', 'settings' ) as $action ) {
			add_action( 'admin_post_bol_rt_' . $action, array( $this, 'handle_' . $action ) );
		}
	}

	/**
	 * Menu entry under Tools.
	 *
	 * @return void
	 */
	public function menu() {
		add_management_page(
			__( 'Redirect Triage', 'bol-redirect-triage' ),
			__( 'Redirect Triage', 'bol-redirect-triage' ),
			BOL_Redirect_Triage_Redirection::capability(),
			self::PAGE,
			array( $this, 'render' )
		);
	}

	/**
	 * Script and styles, on this screen only.
	 *
	 * @param string $hook Admin page hook.
	 * @return void
	 */
	public function assets( $hook ) {
		if ( 'tools_page_' . self::PAGE !== $hook ) {
			return;
		}
		$url = plugin_dir_url( BOL_REDIRECT_TRIAGE_FILE );
		$ver = static function ( $file ) {
			// Version plus file time, so an edited asset isn't served stale from cache.
			return BOL_REDIRECT_TRIAGE_VERSION . '.' . (int) filemtime( BOL_REDIRECT_TRIAGE_DIR . $file );
		};
		wp_enqueue_style( 'bol-redirect-triage', $url . 'assets/admin.css', array(), $ver( 'assets/admin.css' ) );
		wp_enqueue_script( 'bol-redirect-triage', $url . 'assets/admin.js', array(), $ver( 'assets/admin.js' ), true );
		wp_localize_script(
			'bol-redirect-triage',
			'bolRedirectTriage',
			array(
				'root'  => esc_url_raw( rest_url() ),
				'nonce' => wp_create_nonce( 'wp_rest' ),
				'types' => $this->type_labels(),
				'i18n'  => array(
					'searching'  => __( 'Searching…', 'bol-redirect-triage' ),
					'none'       => __( 'No published matches.', 'bol-redirect-triage' ),
					'checking'   => __( 'Checking the Internet Archive…', 'bol-redirect-triage' ),
					'capture'    => __( 'Closest capture', 'bol-redirect-triage' ),
					'noCapture'  => __( 'No captures found.', 'bol-redirect-triage' ),
					'archiveErr' => __( 'Archive lookup failed.', 'bol-redirect-triage' ),
					'confirmPub' => __( 'Publish this page now? It will be visible to everyone.', 'bol-redirect-triage' ),
				),
			)
		);
	}

	/**
	 * Labels for public post types, keyed by name.
	 *
	 * @return array<string,string>
	 */
	private function type_labels() {
		$labels = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			if ( 'attachment' === $type->name ) {
				continue;
			}
			$labels[ $type->name ] = $type->labels->singular_name;
		}
		return $labels;
	}

	/**
	 * Render the screen.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( BOL_Redirect_Triage_Redirection::capability() ) ) {
			return;
		}
		$settings = BOL_Redirect_Triage::settings();
		$counts   = BOL_Redirect_Triage_Store::counts();
		echo '<div class="wrap bol-rt">';
		echo '<h1>' . esc_html__( 'Redirect Triage', 'bol-redirect-triage' ) . '</h1>';

		$this->notices();

		if ( ! BOL_Redirect_Triage_Redirection::available() ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'The Redirection plugin isn\'t active, so decisions can\'t be saved.', 'bol-redirect-triage' ) . '</p></div></div>';
			return;
		}

		$tab  = $this->current_tab();
		$tabs = array(
			'triage'    => __( 'Triage', 'bol-redirect-triage' ),
			'add'       => __( 'Add URLs', 'bol-redirect-triage' ),
			'proposals' => __( 'Proposals', 'bol-redirect-triage' ),
			'settings'  => __( 'Settings', 'bol-redirect-triage' ),
		);
		echo '<nav class="nav-tab-wrapper wp-clearfix" aria-label="' . esc_attr__( 'Redirect Triage sections', 'bol-redirect-triage' ) . '">';
		foreach ( $tabs as $key => $label ) {
			printf(
				'<a href="%s" class="nav-tab%s"%s>%s</a>',
				esc_url( $this->page_url( $key ) ),
				$tab === $key ? ' nav-tab-active' : '',
				$tab === $key ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';

		// The redirect queue's counts, on its own tabs (Proposals has its own).
		if ( in_array( $tab, array( 'triage', 'add' ), true ) ) {
			printf(
				'<p class="bol-rt-counts">%s</p>',
				esc_html(
					sprintf(
						/* translators: 1: pending count, 2: waiting count, 3: decided count. */
						__( '%1$d to decide · %2$d waiting for their page to be published · %3$d decided', 'bol-redirect-triage' ),
						$counts['pending'],
						$counts['waiting'],
						$counts['resolved']
					)
				)
			);
		}

		if ( 'add' === $tab ) {
			$this->render_import( $settings );
		} elseif ( 'settings' === $tab ) {
			$this->render_settings( $settings );
		} elseif ( 'proposals' === $tab ) {
			$this->proposals->render();
		} else {
			$this->render_batch( $settings );
			$this->render_recent();
		}
		echo '</div>';
	}

	/**
	 * The tab being shown.
	 *
	 * @return string triage | add | proposals | settings
	 */
	private function current_tab() {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only.
		return in_array( $tab, array( 'add', 'proposals', 'settings' ), true ) ? $tab : 'triage';
	}

	/**
	 * URL of this screen, on a tab.
	 *
	 * @param string $tab Tab key.
	 * @return string
	 */
	public function page_url( $tab = 'triage' ) {
		$args = array( 'page' => self::PAGE );
		if ( 'triage' !== $tab ) {
			$args['tab'] = $tab;
		}
		return add_query_arg( $args, admin_url( 'tools.php' ) );
	}

	/**
	 * The batch of pending items.
	 *
	 * @param array $settings Settings.
	 * @return void
	 */
	private function render_batch( array $settings ) {
		$items = BOL_Redirect_Triage_Store::batch( $settings['batch_size'] );
		echo '<h2>' . esc_html__( 'Next up', 'bol-redirect-triage' ) . '</h2>';
		if ( ! $items ) {
			echo '<p>' . esc_html__( 'Nothing to decide. Add more on the Add URLs tab, or check back later.', 'bol-redirect-triage' ) . '</p>';
			return;
		}
		echo '<p class="description">' . esc_html__( 'Choose what should happen to each old URL. Rows you leave on "Decide later" stay where they are. Most-visited first.', 'bol-redirect-triage' ) . '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'bol_rt_save' );
		echo '<input type="hidden" name="action" value="bol_rt_save">';
		echo '<table class="widefat striped bol-rt-batch"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Old URL', 'bol-redirect-triage' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Goes to now', 'bol-redirect-triage' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Decision', 'bol-redirect-triage' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $items as $item ) {
			$this->render_row( $item, $settings );
		}
		echo '</tbody></table>';
		submit_button( __( 'Save decisions', 'bol-redirect-triage' ) );
		echo '</form>';
	}

	/**
	 * One pending row.
	 *
	 * @param object $item     Queue row.
	 * @param array  $settings Settings.
	 * @return void
	 */
	private function render_row( $item, array $settings ) {
		$id     = (int) $item->id;
		$name   = 'items[' . $id . ']';
		$post   = $item->target_post_id ? get_post( $item->target_post_id ) : null;
		$target = $item->redirect_id ? BOL_Redirect_Triage_Redirection::current_target( $item->redirect_id ) : '';

		echo '<tr>';

		// Old URL.
		echo '<td class="bol-rt-old">';
		printf( '<code class="bol-rt-url">%s</code>', esc_html( urldecode( $item->url ) ) );
		printf(
			'<div class="bol-rt-meta" title="%s">%s · %s</div><div class="bol-rt-links">',
			esc_attr( $this->hits_explained( $item->source ) ),
			esc_html( $this->hits_label( $item ) ),
			esc_html( $this->source_label( $item->source ) )
		);
		printf(
			'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
			esc_url( BOL_Redirect_Triage_Urls::archive_calendar_url( $item->url, $settings['archive_base'] ) ),
			esc_html__( 'Internet Archive captures', 'bol-redirect-triage' )
		);
		if ( $settings['archive_date'] ) {
			printf(
				' · <a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
				esc_url( BOL_Redirect_Triage_Urls::archive_dated_url( $item->url, $settings['archive_base'], $settings['archive_date'] ) ),
				/* translators: %s: date. */
				esc_html( sprintf( __( 'As it was before %s', 'bol-redirect-triage' ), date_i18n( get_option( 'date_format' ), strtotime( $settings['archive_date'] ) ) ) )
			);
		}
		printf( ' · <span class="bol-rt-capture" data-id="%d"></span>', (int) $id );
		echo '</div></td>';

		// Current target.
		echo '<td class="bol-rt-now">';
		if ( $post ) {
			$status = get_post_status_object( $post->post_status );
			printf(
				'<strong>%s</strong> <span class="bol-rt-status">%s</span><br>',
				esc_html( get_the_title( $post ) ? get_the_title( $post ) : __( '(no title)', 'bol-redirect-triage' ) ),
				esc_html( $status ? $status->label : $post->post_status )
			);
			$links = array();
			if ( current_user_can( 'edit_post', $post->ID ) ) {
				$links[] = sprintf( '<a href="%s" target="_blank" rel="noopener">%s</a>', esc_url( get_edit_post_link( $post->ID ) ), esc_html__( 'Edit', 'bol-redirect-triage' ) );
			}
			$links[] = sprintf( '<a href="%s" target="_blank" rel="noopener">%s</a>', esc_url( get_preview_post_link( $post ) ), esc_html__( 'Preview', 'bol-redirect-triage' ) );
			echo wp_kses_post( implode( ' · ', $links ) );
		} elseif ( $item->target_post_id ) {
			echo esc_html__( 'A page that no longer exists', 'bol-redirect-triage' );
		} elseif ( $target ) {
			printf( '<code>%s</code>', esc_html( $target ) );
		} else {
			echo esc_html__( 'Not found (404)', 'bol-redirect-triage' );
		}
		echo '</td>';

		// Decision.
		echo '<td class="bol-rt-decide">';
		$choices             = array( '' => __( 'Decide later', 'bol-redirect-triage' ) );
		$choices['redirect'] = __( 'Redirect to…', 'bol-redirect-triage' );
		if ( $post && 'publish' !== $post->post_status && 'trash' !== $post->post_status ) {
			if ( current_user_can( 'publish_post', $post->ID ) && ! BOL_Redirect_Triage::is_future_dated( $post ) ) {
				$choices['publish'] = __( 'Publish that page', 'bol-redirect-triage' );
			}
			$choices['wait'] = __( 'Keep waiting for that page', 'bol-redirect-triage' );
		}
		$choices['gone404'] = __( 'Show the 404 page', 'bol-redirect-triage' );
		$choices['gone410'] = __( 'Gone for good (410)', 'bol-redirect-triage' );
		$choices['skip']    = __( 'Skip for now', 'bol-redirect-triage' );

		echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Decision', 'bol-redirect-triage' ) . '</legend>';
		foreach ( $choices as $value => $label ) {
			printf(
				'<label class="bol-rt-choice"><input type="radio" name="%1$s[action]" value="%2$s"%3$s%4$s> %5$s</label>',
				esc_attr( $name ),
				esc_attr( $value ),
				checked( '', $value, false ),
				'publish' === $value ? ' data-confirm="1"' : '',
				esc_html( $label )
			);
		}
		echo '</fieldset>';

		printf(
			'<div class="bol-rt-target"><select class="bol-rt-type" aria-label="%1$s"><option value="">%2$s</option>%3$s</select>
			<input type="text" class="bol-rt-search regular-text" name="%4$s[target]" placeholder="%5$s" autocomplete="off" aria-label="%6$s">
			<input type="hidden" class="bol-rt-post" name="%4$s[post_id]" value="">
			<ul class="bol-rt-results" role="listbox" hidden></ul></div>',
			esc_attr__( 'Content type', 'bol-redirect-triage' ),
			esc_html__( 'Any type', 'bol-redirect-triage' ),
			$this->type_options(), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in type_options().
			esc_attr( $name ),
			esc_attr__( 'Search titles, or paste a URL', 'bol-redirect-triage' ),
			esc_attr__( 'Redirect target', 'bol-redirect-triage' )
		);
		echo '</td></tr>';
	}

	/**
	 * <option>s for public post types.
	 *
	 * @return string
	 */
	private function type_options() {
		$html = '';
		foreach ( $this->type_labels() as $name => $label ) {
			$html .= sprintf( '<option value="%s">%s</option>', esc_attr( $name ), esc_html( $label ) );
		}
		return $html;
	}

	/**
	 * Recent decisions, with undo.
	 *
	 * @return void
	 */
	private function render_recent() {
		$items = BOL_Redirect_Triage_Store::recent( 20 );
		if ( ! $items ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Recent decisions', 'bol-redirect-triage' ) . '</h2>';
		echo '<table class="widefat striped bol-rt-recent"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Old URL', 'bol-redirect-triage' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Decision', 'bol-redirect-triage' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'By', 'bol-redirect-triage' ) . '</th>';
		echo '<th scope="col"><span class="screen-reader-text">' . esc_html__( 'Undo', 'bol-redirect-triage' ) . '</span></th>';
		echo '</tr></thead><tbody>';
		foreach ( $items as $item ) {
			$history = BOL_Redirect_Triage_Store::history( $item );
			$last    = $history ? end( $history ) : array();
			$user    = ! empty( $last['user'] ) ? get_userdata( (int) $last['user'] ) : false;
			echo '<tr>';
			printf( '<td><code>%s</code></td>', esc_html( urldecode( $item->url ) ) );
			printf( '<td>%s</td>', esc_html( $this->describe( $last ) ) );
			printf(
				'<td>%s<br><span class="bol-rt-meta">%s</span></td>',
				esc_html( $user ? $user->display_name : '—' ),
				esc_html( ! empty( $last['time'] ) ? sprintf( /* translators: %s: time ago. */ __( '%s ago', 'bol-redirect-triage' ), human_time_diff( (int) $last['time'] ) ) : '' )
			);
			echo '<td><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'bol_rt_undo' );
			printf( '<input type="hidden" name="action" value="bol_rt_undo"><input type="hidden" name="id" value="%d">', (int) $item->id );
			submit_button( __( 'Undo', 'bol-redirect-triage' ), 'small', 'submit', false );
			echo '</form></td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Import tools.
	 *
	 * @param array $settings Settings.
	 * @return void
	 */
	private function render_import( array $settings ) {
		echo '<h2>' . esc_html__( 'Add URLs to the queue', 'bol-redirect-triage' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="bol-rt-import">';
		wp_nonce_field( 'bol_rt_import' );
		echo '<input type="hidden" name="action" value="bol_rt_import">';
		echo '<p>';
		submit_button( __( 'Queue redirects that point at unpublished pages', 'bol-redirect-triage' ), 'secondary', 'source_unpublished', false );
		echo '</p><p>';
		printf(
			'<label>%1$s <input type="number" min="1" name="min_hits" value="%2$d" class="small-text"></label> ',
			esc_html__( 'Not-found URLs with at least this many visits:', 'bol-redirect-triage' ),
			(int) $settings['min_404_hits']
		);
		submit_button( __( 'Queue top 404s', 'bol-redirect-triage' ), 'secondary', 'source_404', false );
		echo '</p><p><label for="bol-rt-list">' . esc_html__( 'Or paste URLs on this site, one per line:', 'bol-redirect-triage' ) . '</label><br>';
		echo '<textarea id="bol-rt-list" name="list" rows="4" class="large-text code"></textarea></p>';
		submit_button( __( 'Queue these URLs', 'bol-redirect-triage' ), 'secondary', 'source_list', false );
		echo '</form>';
	}

	/**
	 * Settings form.
	 *
	 * @param array $settings Settings.
	 * @return void
	 */
	private function render_settings( array $settings ) {
		echo '<h2>' . esc_html__( 'Settings', 'bol-redirect-triage' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'bol_rt_settings' );
		echo '<input type="hidden" name="action" value="bol_rt_settings"><table class="form-table" role="presentation">';

		printf(
			'<tr><th scope="row"><label for="bol-rt-batch">%s</label></th><td><input id="bol-rt-batch" type="number" min="1" max="50" name="batch_size" value="%d" class="small-text"></td></tr>',
			esc_html__( 'URLs per batch', 'bol-redirect-triage' ),
			(int) $settings['batch_size']
		);

		echo '<tr><th scope="row"><label for="bol-rt-group">' . esc_html__( 'Group for new redirects', 'bol-redirect-triage' ) . '</label></th><td><select id="bol-rt-group" name="group_id">';
		foreach ( BOL_Redirect_Triage_Redirection::groups() as $gid => $gname ) {
			printf( '<option value="%d"%s>%s</option>', (int) $gid, selected( BOL_Redirect_Triage::group_for_new(), $gid, false ), esc_html( $gname ) );
		}
		echo '</select><p class="description">' . esc_html__( 'Used when a queued URL has no redirect yet (from the 404 log or a pasted list).', 'bol-redirect-triage' ) . '</p></td></tr>';

		printf(
			'<tr><th scope="row"><label for="bol-rt-archive">%s</label></th><td><input id="bol-rt-archive" type="url" name="archive_base" value="%s" class="regular-text"><p class="description">%s</p></td></tr>',
			esc_html__( 'Old site address', 'bol-redirect-triage' ),
			esc_attr( $settings['archive_base'] ),
			esc_html__( 'Where the old URLs used to live, for Internet Archive links. Usually this site\'s own address.', 'bol-redirect-triage' )
		);

		printf(
			'<tr><th scope="row"><label for="bol-rt-archive-date">%s</label></th><td><input id="bol-rt-archive-date" type="date" name="archive_date" value="%s"><p class="description">%s</p></td></tr>',
			esc_html__( 'Old site until', 'bol-redirect-triage' ),
			esc_attr( $settings['archive_date'] ),
			esc_html__( 'The day the old site was replaced. "Closest capture" links aim for a capture from before then, so they show the old page rather than today\'s redirect. Leave empty for the latest capture.', 'bol-redirect-triage' )
		);

		printf(
			'<tr><th scope="row">%s</th><td><label><input type="checkbox" name="apply_on_approve" value="1"%s> %s</label><p class="description">%s</p></td></tr>',
			esc_html__( 'Proposals', 'bol-redirect-triage' ),
			checked( $settings['apply_on_approve'], true, false ),
			esc_html__( 'Apply a proposal as soon as it is approved', 'bol-redirect-triage' ),
			esc_html__( 'Only when the person approving may make each change themselves (edit that post, change settings, add redirects). Otherwise, or with this off, approved proposals wait for someone who may to apply them.', 'bol-redirect-triage' )
		);

		echo '</table>';
		submit_button( __( 'Save settings', 'bol-redirect-triage' ) );
		echo '</form>';
	}

	/**
	 * Save a batch of decisions.
	 *
	 * @return void
	 */
	public function handle_save() {
		$this->guard( 'bol_rt_save' );
		$items = isset( $_POST['items'] ) && is_array( $_POST['items'] ) ? wp_unslash( $_POST['items'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- nonce checked in guard(); each field is sanitised below.
		$done  = array();
		$fail  = array();

		foreach ( $items as $id => $fields ) {
			$id     = (int) $id;
			$action = isset( $fields['action'] ) ? sanitize_key( $fields['action'] ) : '';
			// Not sanitize_text_field(): it strips %XX sequences out of URLs.
			// clean_target() and Redirection's sanitiser validate it instead.
			$target = isset( $fields['target'] ) ? trim( wp_check_invalid_utf8( (string) $fields['target'] ) ) : '';
			$post   = isset( $fields['post_id'] ) ? absint( $fields['post_id'] ) : 0;

			// A target typed or picked with no choice made means "redirect".
			if ( '' === $action && ( '' !== $target || $post ) ) {
				$action = 'redirect';
			}
			if ( '' === $action ) {
				continue;
			}

			$args = array();
			if ( 'redirect' === $action ) {
				$args = array(
					'target'  => $target,
					'post_id' => $post,
				);
			} elseif ( 'gone404' === $action || 'gone410' === $action ) {
				$args   = array( 'code' => 'gone410' === $action ? 410 : 404 );
				$action = 'gone';
			}

			$item   = BOL_Redirect_Triage_Store::get( $id );
			$label  = $item ? urldecode( $item->url ) : '#' . $id;
			$result = BOL_Redirect_Triage::apply( $id, $action, $args );
			if ( is_wp_error( $result ) ) {
				$fail[] = $label . ': ' . $result->get_error_message();
			} else {
				$done[] = $label . ': ' . $result;
			}
		}

		$this->back( $done, $fail );
	}

	/**
	 * Run an import.
	 *
	 * @return void
	 */
	public function handle_import() {
		$this->guard( 'bol_rt_import' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in guard().
		if ( isset( $_POST['source_404'] ) ) {
			$min    = isset( $_POST['min_hits'] ) ? absint( $_POST['min_hits'] ) : 20;
			$result = BOL_Redirect_Triage::import_404s( $min );
			$this->save_setting( 'min_404_hits', max( 1, $min ) );
		} elseif ( isset( $_POST['source_list'] ) ) {
			// Each line is validated by clean_target(); sanitize_textarea_field() would strip %XX from URLs.
			$result = BOL_Redirect_Triage::import_list( isset( $_POST['list'] ) ? wp_check_invalid_utf8( wp_unslash( $_POST['list'] ) ) : '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		} else {
			$result = BOL_Redirect_Triage::import_unpublished();
		}
		// phpcs:enable

		$message = sprintf(
			/* translators: 1: added, 2: refreshed, 3: already decided. */
			__( 'Queued %1$d new URLs, refreshed %2$d, left %3$d already decided alone.', 'bol-redirect-triage' ),
			$result['added'],
			$result['updated'],
			$result['kept']
		);
		$fail = array();
		if ( ! empty( $result['invalid'] ) ) {
			/* translators: %d: number of lines. */
			$fail[] = sprintf( __( '%d lines weren\'t paths or URLs on this site.', 'bol-redirect-triage' ), $result['invalid'] );
		}
		if ( ! empty( $result['failed'] ) ) {
			/* translators: %d: number of URLs. */
			$fail[] = sprintf( __( '%d URLs couldn\'t be queued (too long, or added at the same moment by someone else).', 'bol-redirect-triage' ), $result['failed'] );
		}
		// Back to the queue when something was added; stay on the tab otherwise.
		$this->back( array( $message ), $fail, $result['added'] || $result['updated'] ? 'triage' : 'add' );
	}

	/**
	 * Undo one decision.
	 *
	 * @return void
	 */
	public function handle_undo() {
		$this->guard( 'bol_rt_undo' );
		$id     = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$result = BOL_Redirect_Triage::apply( $id, 'undo' );
		is_wp_error( $result ) ? $this->back( array(), array( $result->get_error_message() ) ) : $this->back( array( $result ), array() );
	}

	/**
	 * Save settings.
	 *
	 * @return void
	 */
	public function handle_settings() {
		$this->guard( 'bol_rt_settings' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in guard().
		$groups = BOL_Redirect_Triage_Redirection::groups();
		$group  = isset( $_POST['group_id'] ) ? absint( $_POST['group_id'] ) : 0;
		$saved  = get_option( BOL_Redirect_Triage::SETTINGS_OPTION, array() );
		$saved  = is_array( $saved ) ? $saved : array();

		$saved['batch_size']       = isset( $_POST['batch_size'] ) ? max( 1, min( 50, absint( $_POST['batch_size'] ) ) ) : 10;
		$saved['group_id']         = isset( $groups[ $group ] ) ? $group : 0;
		$saved['archive_base']     = isset( $_POST['archive_base'] ) ? esc_url_raw( wp_unslash( $_POST['archive_base'] ), array( 'http', 'https' ) ) : '';
		$date                      = isset( $_POST['archive_date'] ) ? sanitize_text_field( wp_unslash( $_POST['archive_date'] ) ) : '';
		$saved['archive_date']     = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : '';
		$saved['apply_on_approve'] = ! empty( $_POST['apply_on_approve'] );
		// phpcs:enable
		update_option( BOL_Redirect_Triage::SETTINGS_OPTION, $saved, false );
		$this->back( array( __( 'Settings saved.', 'bol-redirect-triage' ) ), array(), 'settings' );
	}

	/**
	 * Nonce and capability check for a form handler.
	 *
	 * @param string $action Nonce action.
	 * @return void
	 */
	private function guard( $action ) {
		if ( ! current_user_can( BOL_Redirect_Triage_Redirection::capability() ) ) {
			wp_die( esc_html__( 'You aren\'t allowed to do that.', 'bol-redirect-triage' ), 403 );
		}
		check_admin_referer( $action );
		if ( ! BOL_Redirect_Triage_Redirection::available() ) {
			wp_die( esc_html__( 'The Redirection plugin isn\'t active.', 'bol-redirect-triage' ) );
		}
	}

	/**
	 * Store one setting.
	 *
	 * @param string $key   Key.
	 * @param mixed  $value Value.
	 * @return void
	 */
	private function save_setting( $key, $value ) {
		$saved         = get_option( BOL_Redirect_Triage::SETTINGS_OPTION, array() );
		$saved         = is_array( $saved ) ? $saved : array();
		$saved[ $key ] = $value;
		update_option( BOL_Redirect_Triage::SETTINGS_OPTION, $saved, false );
	}

	/**
	 * Redirect back to the screen with notices.
	 *
	 * @param string[] $done Success lines.
	 * @param string[] $fail Error lines.
	 * @param string   $tab  Tab to return to.
	 * @return void
	 */
	public function back( array $done, array $fail, $tab = 'triage' ) {
		set_transient(
			'bol_rt_notice_' . get_current_user_id(),
			array(
				'done' => $done,
				'fail' => $fail,
			),
			300
		);
		wp_safe_redirect( $this->page_url( $tab ) );
		exit;
	}

	/**
	 * Show and clear the notices from the last action.
	 *
	 * @return void
	 */
	private function notices() {
		$key    = 'bol_rt_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) ) {
			return;
		}
		delete_transient( $key );
		foreach ( array(
			'fail' => 'error',
			'done' => 'success',
		) as $kind => $class ) {
			if ( empty( $notice[ $kind ] ) ) {
				continue;
			}
			echo '<div class="notice notice-' . esc_attr( $class ) . ' is-dismissible"><ul>';
			foreach ( $notice[ $kind ] as $line ) {
				echo '<li>' . esc_html( $line ) . '</li>';
			}
			echo '</ul></div>';
		}
	}

	/**
	 * Plain-language summary of a history entry.
	 *
	 * @param array $entry History entry.
	 * @return string
	 */
	private function describe( array $entry ) {
		$action = isset( $entry['action'] ) ? $entry['action'] : '';
		switch ( $action ) {
			case 'redirect':
				/* translators: %s: target URL. */
				return sprintf( __( 'Redirected to %s', 'bol-redirect-triage' ), $entry['target'] );
			case 'published':
				/* translators: %s: post title. */
				return sprintf( __( 'Page published: %s', 'bol-redirect-triage' ), get_the_title( (int) $entry['post_id'] ) );
			case 'wait':
				return __( 'Waiting for its page to be published', 'bol-redirect-triage' );
			case 'gone':
				return 410 === (int) $entry['code'] ? __( 'Gone for good (410)', 'bol-redirect-triage' ) : __( 'Shows the 404 page', 'bol-redirect-triage' );
		}
		return $action;
	}

	/**
	 * Visit count, saying what it counts.
	 *
	 * @param object $item Queue row.
	 * @return string
	 */
	private function hits_label( $item ) {
		$hits = (int) $item->hits;
		$n    = number_format_i18n( $hits );
		if ( '404' === $item->source ) {
			$days = $this->log_days();
			return $days
				/* translators: 1: number of visits, 2: number of days. */
				? sprintf( _n( '%1$s visit in the last %2$d days', '%1$s visits in the last %2$d days', $hits, 'bol-redirect-triage' ), $n, $days )
				/* translators: %s: number of visits. */
				: sprintf( _n( '%s logged visit', '%s logged visits', $hits, 'bol-redirect-triage' ), $n );
		}
		if ( 'redirection' === $item->source ) {
			/* translators: %s: number of visits. */
			return sprintf( _n( '%s visit since the redirect was added', '%s visits since the redirect was added', $hits, 'bol-redirect-triage' ), $n );
		}
		/* translators: %s: number of visits. */
		return sprintf( _n( '%s visit', '%s visits', $hits, 'bol-redirect-triage' ), $n );
	}

	/**
	 * Longer explanation of the visit count, for a tooltip.
	 *
	 * @param string $source Source key.
	 * @return string
	 */
	private function hits_explained( $source ) {
		if ( '404' === $source ) {
			return __( 'Requests for this URL in Redirection\'s 404 log when it was queued. Older requests are pruned by Redirection\'s log settings.', 'bol-redirect-triage' );
		}
		return __( 'Redirection\'s hit counter for this redirect when it was queued: every visit since the redirect was created, or since its count was last reset.', 'bol-redirect-triage' );
	}

	/**
	 * How many days Redirection keeps 404 log entries (0 = forever).
	 *
	 * @return int
	 */
	private function log_days() {
		$options = class_exists( 'Red_Options' ) ? Red_Options::get() : array();
		return isset( $options['expire_404'] ) ? (int) $options['expire_404'] : 0;
	}

	/**
	 * Label for where an item came from.
	 *
	 * @param string $source Source key.
	 * @return string
	 */
	private function source_label( $source ) {
		switch ( $source ) {
			case 'redirection':
				return __( 'redirect to an unpublished page', 'bol-redirect-triage' );
			case '404':
				return __( 'from the 404 log', 'bol-redirect-triage' );
		}
		return __( 'added by hand', 'bol-redirect-triage' );
	}
}
