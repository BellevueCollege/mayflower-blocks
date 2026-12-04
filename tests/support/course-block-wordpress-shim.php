<?php
/**
 * Stand-in for the WordPress functions the course block calls.
 *
 * The plugin does not ship WordPress. These functions follow the steps in
 * WordPress 7.1.5 that decide the cache key, whether an HTTP result is stored,
 * and whether a later render receives that stored result. Default filters that
 * have no callbacks in wp-includes/default-filters.php are omitted; they would
 * return the value unchanged.
 *
 * @package Mayflower_Blocks
 */

/**
 * In-memory network options. Site transients are stored here once for the
 * whole network, which is the store get_network_option() reads.
 *
 * @var array<string, mixed>
 */
$mayflower_test_site_options = array();

/**
 * Unix time used for transient expiry checks.
 *
 * @var int
 */
$mayflower_test_now = 1700000000;

/**
 * URLs passed to wp_remote_get(), in order.
 *
 * @var string[]
 */
$mayflower_test_requested_urls = array();

/**
 * Map of absolute course API URL to a response code and body.
 *
 * @var array<string, array{code: int, body: string}>
 */
$mayflower_test_http_fixtures = array();

/**
 * Minimal transport failure, so is_array() is false the way a WP_Error is.
 */
class Mayflower_Test_WP_Error {
	/**
	 * @param string $code    Error code.
	 * @param string $message Error message.
	 */
	public function __construct( public string $code, public string $message ) {
	}
}

/**
 * Clear cached responses and recorded requests.
 */
function mayflower_test_reset_site_state(): void {
	global $mayflower_test_site_options, $mayflower_test_requested_urls, $mayflower_test_http_fixtures, $mayflower_test_now;

	$mayflower_test_site_options   = array();
	$mayflower_test_requested_urls = array();
	$mayflower_test_http_fixtures  = array();
	$mayflower_test_now            = 1700000000;
}

/**
 * Move the transient clock forward.
 *
 * @param int $seconds Seconds to add.
 */
function mayflower_test_advance_clock( int $seconds ): void {
	global $mayflower_test_now;

	$mayflower_test_now += $seconds;
}

/**
 * Count how many times a URL was requested.
 *
 * @param string $url Absolute URL.
 */
function mayflower_test_request_count( string $url ): int {
	global $mayflower_test_requested_urls;

	return count(
		array_filter(
			$mayflower_test_requested_urls,
			static function ( string $requested ) use ( $url ): bool {
				return $requested === $url;
			}
		)
	);
}

/**
 * Translation stand-in. WordPress returns the source string when no translation is loaded.
 *
 * @param string $text   Text to translate.
 * @param string $domain Text domain.
 */
function __( string $text, string $domain = 'default' ): string {
	unset( $domain );
	return $text;
}

/**
 * Decode the entities WordPress decodes before the course block builds its cache key.
 *
 * Mirrors wp_specialchars_decode() in wp-includes/formatting.php. With the default
 * ENT_NOQUOTES quote style, a string that contains no "&" is returned unchanged.
 *
 * @param string     $text        Text that may contain entities.
 * @param int|string $quote_style Quote style. Default ENT_NOQUOTES.
 */
function wp_specialchars_decode( string $text, int|string $quote_style = ENT_NOQUOTES ): string {
	if ( strlen( $text ) === 0 || ! str_contains( $text, '&' ) ) {
		return $text;
	}

	$others = array(
		'&lt;'   => '<',
		'&#060;' => '<',
		'&gt;'   => '>',
		'&#062;' => '>',
		'&amp;'  => '&',
		'&#038;' => '&',
		'&#x26;' => '&',
	);

	if ( $quote_style === ENT_NOQUOTES || $quote_style === 0 ) {
		return strtr( $text, $others );
	}

	return $text;
}

/**
 * Escape a cache key the way esc_attr() does for this block.
 *
 * Valid UTF-8 is kept (wp_check_invalid_utf8()). Strings with no &, <, >, ", or '
 * are returned unchanged (_wp_specialchars()). Other strings are escaped with
 * htmlspecialchars() and ENT_QUOTES, which is the encoding esc_attr() applies.
 *
 * @param string $text Cache key text.
 */
function esc_attr( string $text ): string {
	if ( preg_match( '//u', $text ) !== 1 ) {
		return '';
	}

	if ( ! preg_match( '/[&<>"\']/', $text ) ) {
		return $text;
	}

	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}

/**
 * Allow the https catalog link the block builds. The course title does not come from this URL.
 *
 * The character filter is the one in esc_url() (wp-includes/formatting.php).
 *
 * @param string   $url       URL to clean.
 * @param string[] $protocols Unused. https is the only protocol this block builds.
 * @param string   $context   Display context. Unused for URLs without quotes or ampersands.
 */
function esc_url( string $url, ?array $protocols = null, string $context = 'display' ): string {
	unset( $protocols, $context );

	$url = str_replace( ' ', '%20', ltrim( $url ) );
	$url = preg_replace( '|[^a-z0-9-~+_.?#=!&;,/:%@$\|*\'()\[\]\\x80-\\xff]|i', '', $url );
	if ( ! is_string( $url ) || ! preg_match( '#^https://#i', $url ) ) {
		return '';
	}

	return $url;
}

/**
 * Read a site transient from the shared network store.
 *
 * The option names and the timeout comparison follow get_site_transient()
 * in wp-includes/option.php: a timed-out `_site_transient_` value is deleted
 * and the caller is told the cache is empty.
 *
 * @param string $transient Transient name.
 * @return mixed Stored value, or false when missing or expired.
 */
function get_site_transient( string $transient ): mixed {
	global $mayflower_test_site_options, $mayflower_test_now;

	$option_name  = '_site_transient_' . $transient;
	$timeout_name = '_site_transient_timeout_' . $transient;

	if ( isset( $mayflower_test_site_options[ $timeout_name ] ) && $mayflower_test_site_options[ $timeout_name ] < $mayflower_test_now ) {
		unset( $mayflower_test_site_options[ $option_name ], $mayflower_test_site_options[ $timeout_name ] );
		return false;
	}

	if ( ! array_key_exists( $option_name, $mayflower_test_site_options ) ) {
		return false;
	}

	return $mayflower_test_site_options[ $option_name ];
}

/**
 * Store a site transient in the shared network store.
 *
 * Expiration is added to the current clock, matching set_site_transient()
 * when it writes `_site_transient_timeout_` via add_site_option(). An
 * expiration of 0 does not expire. The value is stored as given, including
 * an HTTP response array for an error status.
 *
 * @param string $transient  Transient name.
 * @param mixed  $value      Value to store.
 * @param int    $expiration Seconds until expiry. 0 means it does not expire.
 */
function set_site_transient( string $transient, mixed $value, int $expiration = 0 ): bool {
	global $mayflower_test_site_options, $mayflower_test_now;

	$option_name = '_site_transient_' . $transient;
	if ( $expiration > 0 ) {
		$mayflower_test_site_options[ '_site_transient_timeout_' . $transient ] = $mayflower_test_now + $expiration;
	}

	$mayflower_test_site_options[ $option_name ] = $value;
	return true;
}

/**
 * Return a fixture HTTP response in the array shape WP_Http::request() returns.
 *
 * Requests throws on transport failure, not on an HTTP error status, and
 * WP_HTTP_Requests_Response::to_array() still returns an array whose response
 * code is that status. Only a missing fixture is reported as a transport error.
 *
 * @param string $url  Requested URL.
 * @param array  $args Request arguments. The course block does not pass any.
 * @return array<string, mixed>|Mayflower_Test_WP_Error
 */
function wp_remote_get( string $url, array $args = array() ): array|Mayflower_Test_WP_Error {
	global $mayflower_test_requested_urls, $mayflower_test_http_fixtures;

	unset( $args );
	$mayflower_test_requested_urls[] = $url;

	if ( ! isset( $mayflower_test_http_fixtures[ $url ] ) ) {
		return new Mayflower_Test_WP_Error( 'http_request_failed', 'No fixture for this URL.' );
	}

	$fixture = $mayflower_test_http_fixtures[ $url ];

	return array(
		'headers'  => array(),
		'body'     => $fixture['body'],
		'response' => array(
			'code'    => $fixture['code'],
			'message' => ( $fixture['code'] >= 200 && $fixture['code'] < 300 ) ? 'OK' : 'Error',
		),
		'cookies'  => array(),
		'filename' => null,
	);
}
