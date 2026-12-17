<?php
/**
 * Shape of a proposal: validates what an import or the CLI hands in.
 * Pure PHP, no WordPress calls, so the unit tests can run it.
 *
 * @package BOL_Redirect_Triage
 */

defined( 'ABSPATH' ) || exit;

/**
 * Validates and normalises proposals and their actions.
 *
 * A proposal is a question for a reviewer, some context to judge it by, and
 * one or more actions to run if they agree:
 *
 *     {
 *       "key": "metadesc-1234",              optional; re-importing the same key skips it
 *       "group": "Descriptions: same address",
 *       "confidence": "high",                high | medium | low, optional
 *       "question": "Use the old description for About us?",
 *       "context": {
 *         "text": "Matched by Drupal node id.",
 *         "before": "...", "after": "...",
 *         "links": [ { "label": "Old page", "url": "https://..." } ]
 *       },
 *       "actions": [ { "type": "post_meta", "post_id": 12, "key": "...", "value": "...", "editable": true } ]
 *     }
 */
class BOL_Redirect_Triage_Proposal_Schema {

	/**
	 * Action types and the fields each one requires (besides "type").
	 * Value types: int = positive integer, str = non-empty string (trimmed),
	 * raw = non-blank string kept exactly (spaces matter in a search),
	 * any = string, number, boolean, or array of those.
	 */
	const ACTIONS = array(
		'post_meta'   => array(
			'post_id' => 'int',
			'key'     => 'str',
			'value'   => 'any',
		),
		'post_field'  => array(
			'post_id' => 'int',
			'field'   => 'str',
			'value'   => 'any',
		),
		'post_status' => array(
			'post_id' => 'int',
			'value'   => 'str',
		),
		'option'      => array(
			'name'  => 'str',
			'value' => 'any',
		),
		'replace'     => array(
			'post_id' => 'int',
			'search'  => 'raw',
			'value'   => 'any',
		),
		'alt_text'    => array(
			'post_id' => 'int',
			'value'   => 'any',
		),
		'redirect'    => array(
			'source' => 'str',
			'value'  => 'str',
		),
	);

	/** Post fields an action may set. */
	const POST_FIELDS = array( 'post_title', 'post_excerpt', 'post_content', 'post_name', 'menu_order', 'comment_status', 'ping_status' );

	/** Statuses a post_status action may set. */
	const POST_STATUSES = array( 'publish', 'draft', 'pending', 'private' );

	/** Confidence labels. */
	const CONFIDENCE = array( 'high', 'medium', 'low' );

	/**
	 * Validate one proposal.
	 *
	 * @param mixed $raw Decoded JSON for one proposal.
	 * @return array{0:array|null,1:string} The clean proposal and '' or null and an error.
	 */
	public static function proposal( $raw ) {
		if ( ! is_array( $raw ) ) {
			return array( null, 'not an object' );
		}
		$question = isset( $raw['question'] ) && is_string( $raw['question'] ) ? trim( $raw['question'] ) : '';
		if ( '' === $question ) {
			return array( null, 'missing "question"' );
		}
		$key = isset( $raw['key'] ) && is_scalar( $raw['key'] ) ? trim( (string) $raw['key'] ) : '';
		if ( strlen( $key ) > 191 ) {
			return array( null, '"key" is longer than 191 characters' );
		}
		$group = isset( $raw['group'] ) && is_scalar( $raw['group'] ) ? trim( (string) $raw['group'] ) : '';
		if ( strlen( $group ) > 191 ) {
			return array( null, '"group" is longer than 191 characters' );
		}
		$confidence = isset( $raw['confidence'] ) && is_string( $raw['confidence'] ) ? strtolower( trim( $raw['confidence'] ) ) : '';
		if ( '' !== $confidence && ! in_array( $confidence, self::CONFIDENCE, true ) ) {
			return array( null, '"confidence" must be high, medium or low' );
		}

		if ( empty( $raw['actions'] ) || ! is_array( $raw['actions'] ) || ! self::is_list( $raw['actions'] ) ) {
			return array( null, '"actions" must be a non-empty list' );
		}
		$actions = array();
		foreach ( $raw['actions'] as $i => $action ) {
			list( $clean, $error ) = self::action( $action );
			if ( null === $clean ) {
				return array( null, sprintf( 'action %d: %s', $i + 1, $error ) );
			}
			$actions[] = $clean;
		}

		return array(
			array(
				'key'        => $key,
				'group'      => $group,
				'confidence' => $confidence,
				'question'   => $question,
				'context'    => self::context( isset( $raw['context'] ) ? $raw['context'] : array() ),
				'actions'    => $actions,
			),
			'',
		);
	}

	/**
	 * Validate one action.
	 *
	 * @param mixed $raw Decoded JSON for one action.
	 * @return array{0:array|null,1:string}
	 */
	public static function action( $raw ) {
		if ( ! is_array( $raw ) ) {
			return array( null, 'not an object' );
		}
		$type = isset( $raw['type'] ) && is_string( $raw['type'] ) ? $raw['type'] : '';
		if ( ! isset( self::ACTIONS[ $type ] ) ) {
			return array( null, sprintf( 'unknown type "%s"; use one of %s', $type, implode( ', ', array_keys( self::ACTIONS ) ) ) );
		}
		$clean = array( 'type' => $type );
		foreach ( self::ACTIONS[ $type ] as $field => $kind ) {
			if ( ! array_key_exists( $field, $raw ) ) {
				return array( null, sprintf( 'missing "%s"', $field ) );
			}
			$value = $raw[ $field ];
			if ( 'int' === $kind ) {
				if ( ! ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) || (int) $value < 1 ) {
					return array( null, sprintf( '"%s" must be a positive integer', $field ) );
				}
				$value = (int) $value;
			} elseif ( 'str' === $kind || 'raw' === $kind ) {
				if ( ! is_string( $value ) || '' === trim( $value ) ) {
					return array( null, sprintf( '"%s" must be a non-empty string', $field ) );
				}
				$value = 'str' === $kind ? trim( $value ) : $value;
			} elseif ( ! self::is_value( $value ) ) {
				return array( null, sprintf( '"%s" must be a string, number, boolean or array', $field ) );
			}
			$clean[ $field ] = $value;
		}

		$error = self::check_type( $clean );
		if ( '' !== $error ) {
			return array( null, $error );
		}

		// Only plain-text values can be edited before approving.
		$clean['editable'] = ! empty( $raw['editable'] ) && is_string( $clean['value'] ) && in_array( $type, array( 'post_meta', 'post_field', 'option', 'replace', 'alt_text', 'redirect' ), true );
		if ( isset( $raw['label'] ) && is_string( $raw['label'] ) && '' !== trim( $raw['label'] ) ) {
			$clean['label'] = trim( $raw['label'] );
		}
		return array( $clean, '' );
	}

	/**
	 * Rules particular to one action type.
	 *
	 * @param array $action Action with its required fields present.
	 * @return string Error, or ''.
	 */
	private static function check_type( array $action ) {
		switch ( $action['type'] ) {
			case 'post_meta':
				if ( strlen( $action['key'] ) > 255 ) {
					return '"key" is longer than 255 characters';
				}
				break;
			case 'post_field':
				if ( ! in_array( $action['field'], self::POST_FIELDS, true ) ) {
					return sprintf( '"field" must be one of %s', implode( ', ', self::POST_FIELDS ) );
				}
				if ( ! is_scalar( $action['value'] ) ) {
					return '"value" must be a string or number for a post field';
				}
				break;
			case 'post_status':
				if ( ! in_array( $action['value'], self::POST_STATUSES, true ) ) {
					return sprintf( '"value" must be one of %s', implode( ', ', self::POST_STATUSES ) );
				}
				break;
			case 'option':
				if ( strlen( $action['name'] ) > 191 ) {
					return '"name" is longer than 191 characters';
				}
				break;
			case 'replace':
			case 'alt_text':
				if ( ! is_string( $action['value'] ) ) {
					return '"value" must be a string';
				}
				break;
			case 'redirect':
				if ( '/' !== substr( $action['source'], 0, 1 ) ) {
					return '"source" must be a path starting with /';
				}
				break;
		}
		return '';
	}

	/**
	 * Clean the context block. Anything malformed is dropped, not refused:
	 * context only helps the reviewer, it never changes what is applied.
	 *
	 * @param mixed $raw Context.
	 * @return array{text:string,before:string,after:string,links:array}
	 */
	public static function context( $raw ) {
		$raw   = is_array( $raw ) ? $raw : array();
		$clean = array(
			'text'   => '',
			'before' => '',
			'after'  => '',
			'links'  => array(),
		);
		foreach ( array( 'text', 'before', 'after' ) as $field ) {
			if ( isset( $raw[ $field ] ) && is_scalar( $raw[ $field ] ) ) {
				$clean[ $field ] = trim( (string) $raw[ $field ] );
			}
		}
		if ( isset( $raw['links'] ) && is_array( $raw['links'] ) ) {
			foreach ( $raw['links'] as $link ) {
				if ( ! is_array( $link ) || empty( $link['url'] ) || ! is_string( $link['url'] ) ) {
					continue;
				}
				$url = trim( $link['url'] );
				if ( ! preg_match( '#^(https?://|/)#i', $url ) ) {
					continue;
				}
				$label            = isset( $link['label'] ) && is_scalar( $link['label'] ) ? trim( (string) $link['label'] ) : '';
				$clean['links'][] = array(
					'label' => '' !== $label ? $label : $url,
					'url'   => $url,
				);
			}
		}
		return $clean;
	}

	/**
	 * The proposals in an import file: either a list, or { "proposals": [...] }.
	 *
	 * @param mixed $decoded Decoded JSON.
	 * @return array|null Null when it is neither.
	 */
	public static function file_items( $decoded ) {
		if ( is_array( $decoded ) && isset( $decoded['proposals'] ) && is_array( $decoded['proposals'] ) ) {
			$decoded = $decoded['proposals'];
		}
		return is_array( $decoded ) && self::is_list( $decoded ) ? $decoded : null;
	}

	/**
	 * Whether two stored values are the same, allowing for WordPress handing
	 * numbers and booleans back as strings.
	 *
	 * @param mixed $a One value.
	 * @param mixed $b The other.
	 * @return bool
	 */
	public static function same( $a, $b ) {
		if ( is_array( $a ) || is_array( $b ) ) {
			return json_encode( $a ) === json_encode( $b ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- pure class, no WordPress here.
		}
		if ( is_bool( $a ) ) {
			$a = $a ? '1' : '';
		}
		if ( is_bool( $b ) ) {
			$b = $b ? '1' : '';
		}
		return (string) $a === (string) $b;
	}

	/**
	 * Whether a value may be stored: scalars, or arrays of them (nested).
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function is_value( $value ) {
		if ( is_string( $value ) || is_int( $value ) || is_float( $value ) || is_bool( $value ) ) {
			return true;
		}
		if ( ! is_array( $value ) ) {
			return false;
		}
		foreach ( $value as $inner ) {
			if ( ! self::is_value( $inner ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether an array is a list (0..n-1 keys).
	 *
	 * @param array $value Array.
	 * @return bool
	 */
	private static function is_list( array $value ) {
		return array_keys( $value ) === range( 0, count( $value ) - 1 ) || array() === $value;
	}
}
