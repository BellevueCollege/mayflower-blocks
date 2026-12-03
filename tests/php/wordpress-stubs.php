<?php
/**
 * Stand-ins for the WordPress functions the course block calls.
 *
 * HTTP helpers return the queued body unchanged. That matches
 * WordPress 6.7.2, where WP_HTTP_Requests_Response::get_data() returns
 * the transport body and wp_remote_retrieve_body() returns that string.
 * esc_html() and esc_attr() match formatting.php for valid UTF-8 that
 * contains no existing entities and no escape filters: htmlspecialchars()
 * with ENT_QUOTES. esc_url() follows the display cleaning in
 * formatting.php far enough to keep the https links this block builds.
 */

if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}

$GLOBALS['mfblocks_test_transients']    = array();
$GLOBALS['mfblocks_test_responses']     = array();
$GLOBALS['mfblocks_test_requested_urls'] = array();

/**
 * Drop cached HTTP responses and queued bodies.
 */
function mfblocks_test_reset_http_state() {
	$GLOBALS['mfblocks_test_transients']     = array();
	$GLOBALS['mfblocks_test_responses']      = array();
	$GLOBALS['mfblocks_test_requested_urls'] = array();
}

/**
 * Queue the raw response body for one exact request URL.
 *
 * @param string $url  Request URL the block will build.
 * @param string $body Raw response body. Not HTML-encoded.
 */
function mfblocks_test_queue_response( $url, $body ) {
	$GLOBALS['mfblocks_test_responses'][ $url ] = $body;
}

/**
 * @param string $url Request URL.
 * @return array<string, mixed> WordPress HTTP response shape.
 */
function mfblocks_test_dispatch_http( $url ) {
	$GLOBALS['mfblocks_test_requested_urls'][] = $url;

	$body = '';
	$code = 404;
	if ( isset( $GLOBALS['mfblocks_test_responses'][ $url ] ) ) {
		$body = $GLOBALS['mfblocks_test_responses'][ $url ];
		$code = 200;
	} elseif ( str_contains( $url, 'method=getCatalogs' ) && isset( $GLOBALS['mfblocks_test_catalog_xml'] ) ) {
		$body = $GLOBALS['mfblocks_test_catalog_xml'];
		$code = 200;
	} elseif ( str_contains( $url, 'method=search' ) && isset( $GLOBALS['mfblocks_test_search_xml'] ) ) {
		$body = $GLOBALS['mfblocks_test_search_xml'];
		$code = 200;
	}

	return array(
		'headers'  => array(),
		'body'     => $body,
		'response' => array(
			'code'    => $code,
			'message' => 200 === $code ? 'OK' : 'Not Found',
		),
		'cookies'  => array(),
	);
}

if ( ! function_exists( 'get_site_transient' ) ) {
	/**
	 * @param string $key Transient name.
	 * @return mixed Stored value, or false when missing.
	 */
	function get_site_transient( $key ) {
		if ( ! isset( $GLOBALS['mfblocks_test_transients'][ $key ] ) ) {
			return false;
		}

		return $GLOBALS['mfblocks_test_transients'][ $key ];
	}
}

if ( ! function_exists( 'set_site_transient' ) ) {
	/**
	 * @param string $key        Transient name.
	 * @param mixed  $value      Value stored as given.
	 * @param int    $expiration Lifetime in seconds. Unused by the stand-in.
	 * @return bool
	 */
	function set_site_transient( $key, $value, $expiration ) {
		unset( $expiration );
		$GLOBALS['mfblocks_test_transients'][ $key ] = $value;
		return true;
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	/**
	 * @param mixed $thing Value returned by an HTTP helper.
	 * @return bool
	 */
	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
}

if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	/**
	 * @param array<string, mixed> $response HTTP response.
	 * @return string
	 */
	function wp_remote_retrieve_body( $response ) {
		if ( is_wp_error( $response ) || ! isset( $response['body'] ) ) {
			return '';
		}

		return $response['body'];
	}
}

if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	/**
	 * @param array<string, mixed> $response HTTP response.
	 * @return int|string
	 */
	function wp_remote_retrieve_response_code( $response ) {
		if ( is_wp_error( $response ) || ! isset( $response['response'] ) || ! is_array( $response['response'] ) ) {
			return '';
		}

		return $response['response']['code'];
	}
}

if ( ! function_exists( 'wp_remote_get' ) ) {
	/**
	 * @param string               $url  Request URL.
	 * @param array<string, mixed> $args Request arguments. Unused.
	 * @return array<string, mixed>
	 */
	function wp_remote_get( $url, $args = array() ) {
		unset( $args );
		return mfblocks_test_dispatch_http( $url );
	}
}

if ( ! function_exists( 'wp_safe_remote_get' ) ) {
	/**
	 * @param string               $url  Request URL.
	 * @param array<string, mixed> $args Request arguments. Unused.
	 * @return array<string, mixed>
	 */
	function wp_safe_remote_get( $url, $args = array() ) {
		unset( $args );
		return mfblocks_test_dispatch_http( $url );
	}
}

if ( ! function_exists( 'esc_html' ) ) {
	/**
	 * @param mixed $text Text placed in HTML.
	 * @return string
	 */
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_attr' ) ) {
	/**
	 * @param mixed $text Text placed in an attribute or cache key.
	 * @return string
	 */
	function esc_attr( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_url' ) ) {
	/**
	 * @param string   $url       URL to clean for display.
	 * @param string[] $protocols Accepted schemes. Unused; http and https are kept.
	 * @param string   $context   display or another context.
	 * @return string
	 */
	function esc_url( $url, $protocols = null, $context = 'display' ) {
		unset( $protocols );
		$url = str_replace( ' ', '%20', ltrim( (string) $url ) );
		$url = preg_replace( '|[^a-z0-9-~+_.?#=!&;,/:%@$\|*\'()\[\]\\x80-\\xff]|i', '', $url );
		if ( ! is_string( $url ) || '' === $url ) {
			return '';
		}

		if ( 0 !== stripos( $url, 'mailto:' ) ) {
			$url = str_ireplace( array( '%0d', '%0a' ), '', $url );
		}
		$url = str_replace( ';//', '://', $url );

		$scheme = strtolower( (string) parse_url( $url, PHP_URL_SCHEME ) );
		if ( 'http' !== $scheme && 'https' !== $scheme ) {
			return '';
		}

		if ( 'display' === $context ) {
			$url = str_replace( '&', '&#038;', $url );
			$url = str_replace( "'", '&#039;', $url );
		}

		return $url;
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	/**
	 * @param mixed $key Key to sanitize.
	 * @return string
	 */
	function sanitize_key( $key ) {
		if ( ! is_scalar( $key ) ) {
			return '';
		}

		$sanitized = strtolower( (string) $key );
		return preg_replace( '/[^a-z0-9_\-]/', '', $sanitized );
	}
}

if ( ! function_exists( 'wp_specialchars_decode' ) ) {
	/**
	 * Decode the entities WordPress escapes. Default quote style is ENT_NOQUOTES.
	 *
	 * Copied in behavior from WordPress 6.7.2 formatting.php. The course block
	 * decodes the subject attribute before it builds the data API URL.
	 *
	 * @param string     $text        Text that may contain entities.
	 * @param string|int $quote_style ENT_NOQUOTES, ENT_COMPAT, or ENT_QUOTES.
	 * @return string
	 */
	function wp_specialchars_decode( $text, $quote_style = ENT_NOQUOTES ) {
		$text = (string) $text;
		if ( 0 === strlen( $text ) || ! str_contains( $text, '&' ) ) {
			return $text;
		}

		$quote_style = mfblocks_test_decode_quote_style( $quote_style );
		$tables      = mfblocks_test_decode_tables( $quote_style );
		$text        = preg_replace( array_keys( $tables['patterns'] ), array_values( $tables['patterns'] ), $text );
		return strtr( $text, $tables['entities'] );
	}
}

/**
 * @param string|int $quote_style Requested quote style.
 * @return string|int
 */
function mfblocks_test_decode_quote_style( $quote_style ) {
	if ( empty( $quote_style ) ) {
		return ENT_NOQUOTES;
	}
	if ( ! in_array( $quote_style, array( 0, 2, 3, 'single', 'double' ), true ) ) {
		return ENT_QUOTES;
	}

	return $quote_style;
}

/**
 * Entity tables for one quote style. Same pairs as WordPress 6.7.2.
 *
 * @param string|int $quote_style Quote style.
 * @return array{entities: array<string, string>, patterns: array<string, string>}
 */
function mfblocks_test_decode_tables( $quote_style ) {
	$single      = array(
		'&#039;' => '\'',
		'&#x27;' => '\'',
	);
	$single_preg = array(
		'/&#0*39;/'   => '&#039;',
		'/&#x0*27;/i' => '&#x27;',
	);
	$double      = array(
		'&quot;' => '"',
		'&#034;' => '"',
		'&#x22;' => '"',
	);
	$double_preg = array(
		'/&#0*34;/'   => '&#034;',
		'/&#x0*22;/i' => '&#x22;',
	);
	$others      = array(
		'&lt;'   => '<',
		'&#060;' => '<',
		'&gt;'   => '>',
		'&#062;' => '>',
		'&amp;'  => '&',
		'&#038;' => '&',
		'&#x26;' => '&',
	);
	$others_preg = array(
		'/&#0*60;/'   => '&#060;',
		'/&#0*62;/'   => '&#062;',
		'/&#0*38;/'   => '&#038;',
		'/&#x0*26;/i' => '&#x26;',
	);

	if ( ENT_QUOTES === $quote_style ) {
		return array(
			'entities' => array_merge( $single, $double, $others ),
			'patterns' => array_merge( $single_preg, $double_preg, $others_preg ),
		);
	}
	if ( ENT_COMPAT === $quote_style || 'double' === $quote_style ) {
		return array(
			'entities' => array_merge( $double, $others ),
			'patterns' => array_merge( $double_preg, $others_preg ),
		);
	}
	if ( 'single' === $quote_style ) {
		return array(
			'entities' => array_merge( $single, $others ),
			'patterns' => array_merge( $single_preg, $others_preg ),
		);
	}

	return array(
		'entities' => $others,
		'patterns' => $others_preg,
	);
}

if ( ! function_exists( '__' ) ) {
	/**
	 * @param string $text   Text to translate.
	 * @param string $domain Text domain. Unused.
	 * @return string
	 */
	function __( $text, $domain = 'default' ) {
		unset( $domain );
		return $text;
	}
}
