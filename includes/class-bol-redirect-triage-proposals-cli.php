<?php
/**
 * WP-CLI: wp redirect-triage proposals.
 *
 * @package BOL_Redirect_Triage
 */

defined( 'ABSPATH' ) || exit;

/**
 * Queue, list and decide proposals. (Export is on the Proposals tab.)
 *
 * Use WP-CLI's global --user so permission checks pass and the history
 * records who did it.
 */
class BOL_Redirect_Triage_Proposals_CLI {

	/**
	 * Import proposals from a JSON file.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : JSON: a list of proposals, or { "proposals": [ ... ] }. See the readme.
	 *
	 * ## EXAMPLES
	 *
	 *     wp redirect-triage proposals import descriptions.json --user=admin
	 *
	 * @param array $args Positional args.
	 * @return void
	 */
	public function import( $args ) {
		$this->require_cap( BOL_Redirect_Triage_Proposals::import_capability() );
		list( $file ) = $args;
		if ( ! is_readable( $file ) ) {
			WP_CLI::error( "Can't read {$file}." );
		}
		$items = BOL_Redirect_Triage_Proposal_Schema::file_items( json_decode( (string) file_get_contents( $file ), true ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
		if ( null === $items ) {
			WP_CLI::error( 'That file is not a JSON list of proposals.' );
		}
		$result = BOL_Redirect_Triage_Proposals::import( $items );
		foreach ( $result['errors'] as $error ) {
			WP_CLI::warning( $error );
		}
		WP_CLI::success( sprintf( '%d added, %d skipped (key already queued), %d invalid.', $result['added'], $result['skipped'], count( $result['errors'] ) ) );
	}

	/**
	 * Add one proposal.
	 *
	 * ## OPTIONS
	 *
	 * --question=<text>
	 * : What the reviewer is asked.
	 *
	 * --action=<json>
	 * : One action as JSON, e.g. '{"type":"option","name":"blogdescription","value":"Fresh bread daily"}'.
	 * Repeat the whole command for more proposals; for several actions in one, use import.
	 *
	 * [--group=<group>]
	 * : Group name.
	 *
	 * [--confidence=<confidence>]
	 * : high, medium or low.
	 *
	 * [--key=<key>]
	 * : Unique key; adding the same key again is skipped.
	 *
	 * [--context=<text>]
	 * : Explanation shown to the reviewer.
	 *
	 * @param array $args  Positional args.
	 * @param array $assoc Options.
	 * @return void
	 */
	public function add( $args, $assoc ) {
		$this->require_cap( BOL_Redirect_Triage_Proposals::import_capability() );
		$action = json_decode( (string) $assoc['action'], true );
		if ( ! is_array( $action ) ) {
			WP_CLI::error( '--action is not valid JSON.' );
		}
		$result = BOL_Redirect_Triage_Proposals::import(
			array(
				array(
					'question'   => $assoc['question'],
					'group'      => isset( $assoc['group'] ) ? $assoc['group'] : '',
					'confidence' => isset( $assoc['confidence'] ) ? $assoc['confidence'] : '',
					'key'        => isset( $assoc['key'] ) ? $assoc['key'] : '',
					'context'    => array( 'text' => isset( $assoc['context'] ) ? $assoc['context'] : '' ),
					'actions'    => array( $action ),
				),
			)
		);
		if ( $result['errors'] ) {
			WP_CLI::error( $result['errors'][0] );
		}
		if ( ! $result['added'] ) {
			WP_CLI::warning( 'A proposal with that key is already queued.' );
			return;
		}
		WP_CLI::success( 'Added.' );
	}

	/**
	 * List proposals.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : pending, approved, applied, rejected, failed, partial or busy.
	 * ---
	 * default: pending
	 * ---
	 *
	 * [--group=<group>]
	 * : Only this group.
	 *
	 * [--format=<format>]
	 * : table, csv, json, ids or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * @subcommand list
	 *
	 * @param array $args  Positional args.
	 * @param array $assoc Options.
	 * @return void
	 */
	public function list_( $args, $assoc ) {
		BOL_Redirect_Triage_Proposal_Store::maybe_install();
		BOL_Redirect_Triage_Proposal_Store::recover_stale();
		$items = BOL_Redirect_Triage_Proposal_Store::in_status( $assoc['status'], 0, isset( $assoc['group'] ) ? $assoc['group'] : null );
		$rows  = array();
		foreach ( $items as $item ) {
			$rows[] = array(
				'id'         => (int) $item->id,
				'group'      => $item->grp,
				'confidence' => $item->confidence,
				'question'   => $item->question,
				'changes'    => implode( '; ', array_map( array( 'BOL_Redirect_Triage_Proposals', 'describe' ), $item->actions ) ),
				'message'    => (string) $item->message,
			);
		}
		WP_CLI\Utils\format_items( $assoc['format'], $rows, array( 'id', 'group', 'confidence', 'question', 'changes', 'message' ) );
	}

	/**
	 * Approve, reject, apply or undo a proposal.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Proposal ID.
	 *
	 * <decision>
	 * : approve, reject, apply or undo.
	 *
	 * [--note=<text>]
	 * : For reject: why.
	 *
	 * @param array $args  Positional args.
	 * @param array $assoc Options.
	 * @return void
	 */
	public function decide( $args, $assoc ) {
		BOL_Redirect_Triage_Proposal_Store::maybe_install();
		list( $id, $decision ) = $args;
		$result                = BOL_Redirect_Triage_Proposals::decide(
			(int) $id,
			$decision,
			array( 'note' => isset( $assoc['note'] ) ? $assoc['note'] : '' )
		);
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		WP_CLI::success( $result );
	}

	/**
	 * Approve every pending proposal in a group.
	 *
	 * ## OPTIONS
	 *
	 * <group>
	 * : Group name ("" for proposals with no group).
	 *
	 * [--confidence=<confidence>]
	 * : Only those with this confidence.
	 *
	 * @subcommand approve-group
	 *
	 * @param array $args  Positional args.
	 * @param array $assoc Options.
	 * @return void
	 */
	public function approve_group( $args, $assoc ) {
		BOL_Redirect_Triage_Proposal_Store::maybe_install();
		$confidence = isset( $assoc['confidence'] ) ? $assoc['confidence'] : '';
		$done       = 0;
		do {
			$result = BOL_Redirect_Triage_Proposals::approve_group( $args[0], $confidence );
			foreach ( $result['fail'] as $line ) {
				WP_CLI::warning( $line );
			}
			$done += count( $result['done'] );
			// Stop when a batch makes no progress (everything left fails).
		} while ( $result['left'] && $result['done'] );
		WP_CLI::success( sprintf( '%d approved; %d still pending in the group.', $done, $result['left'] ) );
	}

	/**
	 * Stop unless the --user may do this.
	 *
	 * @param string $cap Capability.
	 * @return void
	 */
	private function require_cap( $cap ) {
		if ( ! current_user_can( $cap ) ) {
			WP_CLI::error( "Run this as a user with the {$cap} capability (--user=<login>)." );
		}
	}
}
