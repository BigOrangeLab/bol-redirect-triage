<?php
/**
 * Internet Archive lookups: what an old URL used to hold.
 *
 * @package BOL_Redirect_Triage
 */

defined( 'ABSPATH' ) || exit;

/**
 * A REST route that asks the Wayback Machine's availability API for the
 * capture closest to a date (the "Old site until" setting, else today),
 * cached, so the admin screen can say whether a capture exists and link to it.
 * The calendar and dated links need no lookup and are always shown.
 */
class BOL_Redirect_Triage_Archive {

	const API = 'https://archive.org/wayback/available';

	/**
	 * Register the route.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register' ) );
	}

	/**
	 * REST route: GET bol-redirect-triage/v1/archive?id=<queue item>.
	 *
	 * @return void
	 */
	public static function register() {
		register_rest_route(
			'bol-redirect-triage/v1',
			'/archive',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'lookup' ),
				'permission_callback' => static function () {
					return current_user_can( BOL_Redirect_Triage_Redirection::capability() );
				},
				'args'                => array(
					'id' => array(
						'type'     => 'integer',
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * Look up the closest capture of a queued URL.
	 *
	 * Only queued URLs can be looked up, so the route can't be used to make
	 * the server fetch arbitrary addresses.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error {available, url, timestamp, error?, detail?}
	 */
	public static function lookup( $request ) {
		$item = BOL_Redirect_Triage_Store::get( (int) $request['id'] );
		if ( ! $item ) {
			return new WP_Error( 'bol_rt_missing', __( 'Not in the queue.', 'bol-redirect-triage' ), array( 'status' => 404 ) );
		}
		$settings = BOL_Redirect_Triage::settings();
		$url      = BOL_Redirect_Triage_Urls::absolute( $item->url, $settings['archive_base'] );
		$stamp    = str_replace( '-', '', $settings['archive_date'] );
		$key      = 'bol_rt_wb_' . md5( $url . '|' . $stamp );

		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$response = wp_safe_remote_get(
			add_query_arg(
				array_filter(
					array(
						'url'       => rawurlencode( $url ),
						'timestamp' => $stamp,
					)
				),
				self::API
			),
			array( 'timeout' => 8 )
		);
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return self::failed( is_wp_error( $response ) ? $response->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code( $response ) );
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || ! empty( $body['error'] ) ) {
			// The API answers 200 with an "error" (often a timeout): not a "no".
			return self::failed( is_array( $body ) && isset( $body['error']['message'] ) ? (string) $body['error']['message'] : 'bad response' );
		}

		$snapshot = isset( $body['archived_snapshots']['closest'] ) ? $body['archived_snapshots']['closest'] : null;
		$result   = array(
			'available' => false,
			'url'       => '',
			'timestamp' => '',
		);
		if ( is_array( $snapshot ) && ! empty( $snapshot['available'] ) && ! empty( $snapshot['url'] ) ) {
			$result = array(
				'available' => true,
				'url'       => set_url_scheme( esc_url_raw( $snapshot['url'] ), 'https' ),
				'timestamp' => isset( $snapshot['timestamp'] ) ? (string) $snapshot['timestamp'] : '',
			);
		}

		set_transient( $key, $result, $result['available'] ? WEEK_IN_SECONDS : DAY_IN_SECONDS );
		return $result;
	}

	/**
	 * A failed lookup. Answered with a 200 and an error field rather than a
	 * 5xx, which some proxies replace with their own error page. Not cached.
	 *
	 * @param string $detail Why, for the browser console.
	 * @return array
	 */
	private static function failed( $detail ) {
		return array(
			'available' => false,
			'error'     => true,
			'detail'    => $detail,
			'url'       => '',
			'timestamp' => '',
		);
	}
}

BOL_Redirect_Triage_Archive::init();
