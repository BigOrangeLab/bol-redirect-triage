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
 * cached, falling back to the CDX API when it times out, so the admin screen
 * can say whether a capture exists and link to it.
 * The calendar and dated links need no lookup and are always shown.
 */
class BOL_Redirect_Triage_Archive {

	const API = 'https://archive.org/wayback/available';
	const CDX = 'https://web.archive.org/cdx/search/cdx';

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
		return self::for_item( $item );
	}

	/**
	 * Look up a queued item's capture: cached, then the availability API,
	 * then the CDX API when the availability API times out (it gives up
	 * after five seconds on its side, for about a third of requests).
	 *
	 * @param object $item Queue row.
	 * @return array {available, url, timestamp, cached?, error?, detail?}
	 */
	public static function for_item( $item ) {
		$settings = BOL_Redirect_Triage::settings();
		$url      = BOL_Redirect_Triage_Urls::absolute( $item->url, $settings['archive_base'] );
		$stamp    = str_replace( '-', '', $settings['archive_date'] );
		$key      = 'bol_rt_wb_' . md5( $url . '|' . $stamp );

		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			$cached['cached'] = true;
			return $cached;
		}

		$result = self::availability( $url, $stamp );
		if ( ! empty( $result['error'] ) ) {
			$fallback = self::cdx( $url, $stamp );
			$result   = empty( $fallback['error'] )
				? $fallback
				: self::failed( $result['detail'] . '; ' . $fallback['detail'] );
		}
		if ( ! empty( $result['error'] ) ) {
			return $result;
		}

		// Captures from before a fixed date don't change; a "none" might.
		$ttl = $result['available'] ? ( $stamp ? MONTH_IN_SECONDS : WEEK_IN_SECONDS ) : DAY_IN_SECONDS;
		set_transient( $key, $result, $ttl );
		return $result;
	}

	/**
	 * The availability API: the capture closest to a date.
	 *
	 * @param string $url   Absolute old URL.
	 * @param string $stamp YYYYMMDD or empty.
	 * @return array
	 */
	private static function availability( $url, $stamp ) {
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
			return self::failed( 'availability: ' . ( is_wp_error( $response ) ? $response->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code( $response ) ) );
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || ! empty( $body['error'] ) ) {
			// It answers 200 with an "error" (usually its own timeout): not a "no".
			return self::failed( 'availability: ' . ( is_array( $body ) && isset( $body['error']['message'] ) ? (string) $body['error']['message'] : 'bad response' ) );
		}

		$snapshot = isset( $body['archived_snapshots']['closest'] ) ? $body['archived_snapshots']['closest'] : null;
		if ( is_array( $snapshot ) && ! empty( $snapshot['available'] ) && ! empty( $snapshot['url'] ) ) {
			return array(
				'available' => true,
				'url'       => set_url_scheme( esc_url_raw( $snapshot['url'] ), 'https' ),
				'timestamp' => isset( $snapshot['timestamp'] ) ? (string) $snapshot['timestamp'] : '',
			);
		}
		return self::none();
	}

	/**
	 * The CDX API: the latest successful capture up to a date.
	 *
	 * @param string $url   Absolute old URL.
	 * @param string $stamp YYYYMMDD or empty.
	 * @return array
	 */
	private static function cdx( $url, $stamp ) {
		$response = wp_safe_remote_get(
			add_query_arg(
				array_filter(
					array(
						'url'    => rawurlencode( $url ),
						'to'     => $stamp,
						'output' => 'json',
						'fl'     => 'timestamp',
						'filter' => 'statuscode:200',
						'limit'  => '-1',
					)
				),
				self::CDX
			),
			array( 'timeout' => 15 )
		);
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return self::failed( 'cdx: ' . ( is_wp_error( $response ) ? $response->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code( $response ) ) );
		}

		$rows = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $rows ) ) {
			// An empty body is how CDX says "no captures".
			return '' === trim( (string) wp_remote_retrieve_body( $response ) ) ? self::none() : self::failed( 'cdx: bad response' );
		}
		// First row is the header.
		$last = count( $rows ) > 1 ? end( $rows ) : null;
		if ( ! is_array( $last ) || empty( $last[0] ) || ! ctype_digit( (string) $last[0] ) ) {
			return self::none();
		}
		return array(
			'available' => true,
			'url'       => 'https://web.archive.org/web/' . $last[0] . '/' . $url,
			'timestamp' => (string) $last[0],
		);
	}

	/**
	 * No capture.
	 *
	 * @return array
	 */
	private static function none() {
		return array(
			'available' => false,
			'url'       => '',
			'timestamp' => '',
		);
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
