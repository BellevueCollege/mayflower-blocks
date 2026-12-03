<?php
/**
 * Course block heading tag.
 *
 * The render callback must emit only h2, h3, h4, h5, h6, or p as the course
 * title element. Any other headingTag value, including one that adds attributes
 * to the tag, must render as h2.
 *
 * Run: php tests/course-heading-tag-xss.php
 */

$course_heading_failures = array();

/**
 * WordPress APIs the course class calls for caching and the course request.
 * headingTag is not passed to any of them.
 */
function get_site_transient( $key ) {
	unset( $key );
	return false;
}

/**
 * Avoid writing a transient during the test.
 *
 * @param string $key        Transient name.
 * @param mixed  $value      Cached value.
 * @param int    $expiration Lifetime in seconds.
 * @return bool
 */
function set_site_transient( $key, $value, $expiration ) {
	unset( $key, $value, $expiration );
	return true;
}

/**
 * Course payload in the shape read by Mayflower_Blocks_Course::dataapi_load_course().
 *
 * @param string $url Request URL.
 * @return array
 */
function wp_remote_get( $url ) {
	unset( $url );
	return array(
		'body' => wp_json_encode(
			array(
				'course' => array(
					'title'             => 'Introduction to Accounting',
					'subject'           => 'ACCT',
					'courseNumber'      => '101',
					'credits'           => '5',
					'isVariableCredits' => false,
					'isCommonCourse'    => false,
					'description'       => 'Course description from the data API.',
				),
			)
		),
	);
}

/**
 * Subject decoding used by the render callback. The fixture subject has no entities.
 *
 * @param string $text        Text to decode.
 * @param int    $quote_style Quote style. Unused by this fixture.
 * @return string
 */
function wp_specialchars_decode( $text, $quote_style = ENT_NOQUOTES ) {
	unset( $quote_style );
	if ( ! str_contains( (string) $text, '&' ) ) {
		return (string) $text;
	}
	return htmlspecialchars_decode( (string) $text, ENT_NOQUOTES );
}

/**
 * Escape helper used for the transient key and catalog links, not the heading tag.
 *
 * @param string $text Text to escape.
 * @return string
 */
function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

/**
 * Escape helper used for catalog and ctcLink URLs, not the heading tag.
 *
 * @param string $url URL to escape.
 * @return string
 */
function esc_url( $url ) {
	return (string) $url;
}

/**
 * Translation helper. Returns the source string.
 *
 * @param string $text   Text to translate.
 * @param string $domain Text domain.
 * @return string
 */
function __( $text, $domain = 'default' ) {
	unset( $domain );
	return (string) $text;
}

/**
 * JSON encoder matching the WordPress helper used by the course request stub.
 *
 * @param mixed $value Value to encode.
 * @return string
 */
function wp_json_encode( $value ) {
	return (string) json_encode( $value );
}

require_once dirname( __DIR__ ) . '/src/course/block.php';

/**
 * Render the course block the way the dynamic block callback does.
 *
 * @param array $attributes Block attributes. subject and item default to a real course.
 * @return string
 */
function render_course_block( $attributes ) {
	$attributes = array_merge(
		array(
			'subject' => 'ACCT',
			'item'    => '101',
		),
		$attributes
	);

	return mbg4_course_callback( $attributes );
}

/**
 * Record a failed assertion.
 *
 * @param string $name    Case name.
 * @param string $message What was wrong.
 * @return void
 */
function course_heading_fail( $name, $message ) {
	global $course_heading_failures;
	$course_heading_failures[] = $name . ': ' . $message;
}

/**
 * The course title element is the first tag, with no attributes.
 *
 * @param string $name         Case name.
 * @param string $html         Rendered block HTML.
 * @param string $expected_tag Allowed element name.
 * @return void
 */
function assert_heading_tag( $name, $html, $expected_tag ) {
	$pattern = '/^<' . preg_quote( $expected_tag, '/' ) . '>/';
	if ( 1 !== preg_match( $pattern, $html ) ) {
		course_heading_fail( $name, 'expected opening <' . $expected_tag . '>, got ' . substr( $html, 0, 180 ) );
	}

	if ( ! str_contains( $html, '</' . $expected_tag . '>' ) ) {
		course_heading_fail( $name, 'expected closing </' . $expected_tag . '>' );
	}

	if ( ! str_contains( $html, 'Introduction to Accounting' ) ) {
		course_heading_fail( $name, 'course title was not rendered, so the heading branch did not run' );
	}
}

/**
 * Rejected heading values must not be copied into the markup.
 *
 * @param string $name         Case name.
 * @param string $html         Rendered block HTML.
 * @param string $rejected_tag Submitted headingTag.
 * @return void
 */
function assert_heading_rejected( $name, $html, $rejected_tag ) {
	assert_heading_tag( $name, $html, 'h2' );

	if ( '' !== $rejected_tag && str_contains( $html, $rejected_tag ) ) {
		course_heading_fail( $name, 'rejected headingTag was copied into the markup' );
	}

	$document = new DOMDocument();
	$previous = libxml_use_internal_errors( true );
	$document->loadHTML( '<?xml encoding="UTF-8">' . $html );
	libxml_clear_errors();
	libxml_use_internal_errors( $previous );

	foreach ( $document->getElementsByTagName( '*' ) as $element ) {
		if ( ! $element->hasAttributes() ) {
			continue;
		}
		foreach ( $element->attributes as $attribute ) {
			$attribute_name = strtolower( $attribute->nodeName );
			if ( str_starts_with( $attribute_name, 'on' ) || 'tabindex' === $attribute_name ) {
				course_heading_fail(
					$name,
					'rendered a ' . $element->nodeName . ' element with ' . $attribute->nodeName
				);
			}
		}
	}
}

$allowed_tags = array( 'h2', 'h3', 'h4', 'h5', 'h6', 'p' );
foreach ( $allowed_tags as $allowed_tag ) {
	$html = render_course_block( array( 'headingTag' => $allowed_tag ) );
	assert_heading_tag( 'allowed ' . $allowed_tag, $html, $allowed_tag );
}

$missing_heading = render_course_block( array() );
assert_heading_tag( 'missing headingTag', $missing_heading, 'h2' );

$rejected_tags = array(
	'svg onload handler'     => 'svg onload=alert(document.domain)',
	'h2 onfocus handler'     => 'h2 onfocus=alert(1) tabindex=1',
	'img onerror handler'    => 'img src=x onerror=alert(1)',
	'script source'          => 'script src=https://example.invalid/hook.js',
	'uppercase heading'      => 'H2',
	'padded heading'         => ' h2',
	'empty heading'          => '',
	'heading with breakout'  => 'h2><img src=x onerror=alert(1)>',
);

foreach ( $rejected_tags as $case_name => $rejected_tag ) {
	$html = render_course_block( array( 'headingTag' => $rejected_tag ) );
	assert_heading_rejected( $case_name, $html, $rejected_tag );
}

if ( array() !== $course_heading_failures ) {
	fwrite( STDERR, implode( "\n", $course_heading_failures ) . "\n" );
	exit( 1 );
}

fwrite( STDOUT, "course heading tag tests passed\n" );
exit( 0 );
