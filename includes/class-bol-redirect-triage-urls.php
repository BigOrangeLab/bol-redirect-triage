<?php
/**
 * URL helpers with no WordPress dependencies, so they can be unit tested.
 *
 * @package BOL_Redirect_Triage
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pure URL parsing and formatting.
 */
class BOL_Redirect_Triage_Urls {

	/**
	 * The post ID a redirect target names by query string (/?p=12,
	 * /?page_id=12, /index.php?p=12), or 0 when it names none.
	 *
	 * Pretty permalinks are not resolved here; see
	 * BOL_Redirect_Triage_Redirection::target_post_id(), which falls back to
	 * url_to_postid().
	 *
	 * @param string $target Redirect target, relative or absolute.
	 * @param string $home_host The site's host, to accept absolute URLs to it.
	 * @return int
	 */
	public static function query_post_id( $target, $home_host = '' ) {
		$target = trim( (string) $target );
		if ( '' === $target ) {
			return 0;
		}

		$parts = wp_parse_url( $target );
		if ( false === $parts ) {
			return 0;
		}
		if ( isset( $parts['host'] ) && strtolower( $parts['host'] ) !== strtolower( $home_host ) ) {
			return 0;
		}

		$path = isset( $parts['path'] ) ? $parts['path'] : '/';
		if ( ! in_array( $path, array( '', '/', '/index.php' ), true ) || empty( $parts['query'] ) ) {
			return 0;
		}

		parse_str( $parts['query'], $query );
		foreach ( array( 'p', 'page_id', 'post' ) as $key ) {
			if ( isset( $query[ $key ] ) && ctype_digit( (string) $query[ $key ] ) ) {
				return (int) $query[ $key ];
			}
		}
		return 0;
	}

	/**
	 * Clean a target typed or picked by an editor.
	 *
	 * Paths are kept relative. A full URL on the site's own host is reduced to
	 * its path, so the redirect survives a domain change. Other http(s) URLs
	 * are kept whole and marked external.
	 *
	 * @param string $input Target as entered.
	 * @param string $home_host The site's host.
	 * @return array{url:string,external:bool}|null Null when it isn't a usable URL.
	 */
	public static function clean_target( $input, $home_host ) {
		$input = trim( (string) $input );
		if ( '' === $input || preg_match( '/\s/', $input ) ) {
			return null;
		}

		if ( '/' === $input[0] && ( ! isset( $input[1] ) || '/' !== $input[1] ) ) {
			return array(
				'url'      => $input,
				'external' => false,
			);
		}

		$parts = wp_parse_url( $input );
		if ( false === $parts || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return null;
		}
		if ( ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
			return null;
		}

		if ( strtolower( $parts['host'] ) === strtolower( $home_host ) ) {
			$path = isset( $parts['path'] ) && '' !== $parts['path'] ? $parts['path'] : '/';
			if ( isset( $parts['query'] ) ) {
				$path .= '?' . $parts['query'];
			}
			if ( isset( $parts['fragment'] ) ) {
				$path .= '#' . $parts['fragment'];
			}
			return array(
				'url'      => $path,
				'external' => false,
			);
		}

		return array(
			'url'      => $input,
			'external' => true,
		);
	}

	/**
	 * The Internet Archive's list of captures for an old URL.
	 *
	 * @param string $path Old URL path, as the queue stores it.
	 * @param string $base Scheme and host the URL used to live on, e.g. https://example.org.
	 * @return string
	 */
	public static function archive_calendar_url( $path, $base ) {
		return 'https://web.archive.org/web/*/' . self::absolute( $path, $base );
	}

	/**
	 * The Internet Archive capture nearest a date (the Wayback Machine picks
	 * the closest one itself).
	 *
	 * @param string $path Old URL path.
	 * @param string $base Scheme and host.
	 * @param string $date YYYY-MM-DD.
	 * @return string
	 */
	public static function archive_dated_url( $path, $base, $date ) {
		return 'https://web.archive.org/web/' . str_replace( '-', '', $date ) . '000000/' . self::absolute( $path, $base );
	}

	/**
	 * An old path made absolute on a base, for archive lookups.
	 *
	 * @param string $path Path or full URL.
	 * @param string $base Scheme and host.
	 * @return string
	 */
	public static function absolute( $path, $base ) {
		if ( preg_match( '#^https?://#i', $path ) ) {
			return $path;
		}
		return rtrim( $base, '/' ) . '/' . ltrim( $path, '/' );
	}
}
