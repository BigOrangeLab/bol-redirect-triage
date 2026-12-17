<?php
/**
 * Remove the queue and proposals tables and options. Redirects already
 * written to Redirection, and changes applied from proposals, are left as
 * they are.
 *
 * @package BOL_Redirect_Triage
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}bol_redirect_triage" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed table name.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}bol_redirect_triage_proposals" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed table name.
delete_option( 'bol_redirect_triage_db_version' );
delete_option( 'bol_redirect_triage_proposals_db_version' );
delete_option( 'bol_redirect_triage_settings' );
