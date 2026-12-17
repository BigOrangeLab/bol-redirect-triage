<?php
/**
 * Plugin Name: BOL Redirect Triage
 * Description: Work through a queue of old URLs a few at a time and decide where each should go: pick published content with search, publish the draft it points at, or let it 404. Decisions are written to the Redirection plugin, and each can be undone. Links to the Internet Archive show what an old URL used to hold.
 * Version: 0.1.0
 * Requires PHP: 7.4
 * Requires at least: 6.7
 * Requires Plugins: redirection
 * Author: Big Orange Lab
 * License: GPL2
 * Text Domain: bol-redirect-triage
 *
 * @package BOL_Redirect_Triage
 */

defined( 'ABSPATH' ) || exit;

define( 'BOL_REDIRECT_TRIAGE_VERSION', '0.1.0' );
define( 'BOL_REDIRECT_TRIAGE_FILE', __FILE__ );
define( 'BOL_REDIRECT_TRIAGE_DIR', plugin_dir_path( __FILE__ ) );

require_once BOL_REDIRECT_TRIAGE_DIR . 'includes/class-bol-redirect-triage-urls.php';
require_once BOL_REDIRECT_TRIAGE_DIR . 'includes/class-bol-redirect-triage-store.php';
require_once BOL_REDIRECT_TRIAGE_DIR . 'includes/class-bol-redirect-triage-redirection.php';
require_once BOL_REDIRECT_TRIAGE_DIR . 'includes/class-bol-redirect-triage.php';
require_once BOL_REDIRECT_TRIAGE_DIR . 'includes/class-bol-redirect-triage-archive.php';
require_once BOL_REDIRECT_TRIAGE_DIR . 'includes/class-bol-redirect-triage-proposal-schema.php';
require_once BOL_REDIRECT_TRIAGE_DIR . 'includes/class-bol-redirect-triage-proposal-store.php';
require_once BOL_REDIRECT_TRIAGE_DIR . 'includes/class-bol-redirect-triage-proposals.php';

register_activation_hook( __FILE__, array( 'BOL_Redirect_Triage_Store', 'install' ) );
register_activation_hook( __FILE__, array( 'BOL_Redirect_Triage_Proposal_Store', 'install' ) );

BOL_Redirect_Triage::instance();

if ( is_admin() ) {
	require_once BOL_REDIRECT_TRIAGE_DIR . 'includes/class-bol-redirect-triage-admin.php';
	require_once BOL_REDIRECT_TRIAGE_DIR . 'includes/class-bol-redirect-triage-proposals-admin.php';
	new BOL_Redirect_Triage_Admin();
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once BOL_REDIRECT_TRIAGE_DIR . 'includes/class-bol-redirect-triage-cli.php';
	WP_CLI::add_command( 'redirect-triage', 'BOL_Redirect_Triage_CLI' );
	require_once BOL_REDIRECT_TRIAGE_DIR . 'includes/class-bol-redirect-triage-proposals-cli.php';
	WP_CLI::add_command( 'redirect-triage proposals', 'BOL_Redirect_Triage_Proposals_CLI' );
}
