<?php
/**
 * Course block cache isolation.
 *
 * A render with one subject and course number must not change what a later
 * render, for a different subject and number, shows to visitors. An upstream
 * response that is not a course must not be reused for that course either.
 *
 * These tests fail until both of those are true. Run them with:
 *
 *     php tests/course-cache-poisoning.php
 *
 * The block callback is the same function WordPress runs for the editor
 * preview and for a published page. The HTTP fixtures stand in for
 * wp_remote_get(); nothing in this file contacts the network.
 *
 * catalog_course_id() is not covered. It quotes the subject and number before
 * encoding them into its transient name, so the pairs below do not share that
 * key, and it does not supply the title, credits, or description.
 *
 * @package Mayflower_Blocks
 */

declare( strict_types=1 );

require __DIR__ . '/support/course-block-wordpress-shim.php';
require dirname( __DIR__ ) . '/src/course/block.php';

const MAYFLOWER_TEST_DATA_API_BASE = 'https://www2.bellevuecollege.edu/data/api/v1/course/';

/**
 * Seconds the course block currently passes to set_site_transient().
 */
const MAYFLOWER_TEST_CACHE_WINDOW_SECONDS = 15 * 60;

/**
 * Stop the run on a failed expectation.
 *
 * @param bool   $condition Condition that must hold.
 * @param string $message   What failed.
 */
function mayflower_test_expect( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

/**
 * Build the course API URL the block requests for a subject and number.
 *
 * @param string $subject Course subject.
 * @param string $number  Course number.
 */
function mayflower_test_course_url( string $subject, string $number ): string {
	return MAYFLOWER_TEST_DATA_API_BASE . urlencode( $subject ) . '/' . urlencode( $number );
}

/**
 * JSON body shaped like a course record the block reads.
 *
 * @param string $subject     Subject code returned by the API.
 * @param string $number      Course number returned by the API.
 * @param string $title       Course title.
 * @param string $credits     Credit string.
 * @param string $description Course description.
 */
function mayflower_test_course_json( string $subject, string $number, string $title, string $credits, string $description ): string {
	$payload = array(
		'course' => array(
			'title'             => $title,
			'subject'           => $subject,
			'courseNumber'      => $number,
			'credits'           => $credits,
			'isVariableCredits' => false,
			'isCommonCourse'    => false,
			'description'       => $description,
		),
	);

	$encoded = json_encode( $payload );
	if ( ! is_string( $encoded ) ) {
		throw new RuntimeException( 'Could not encode the course fixture.' );
	}

	return $encoded;
}

/**
 * Register the next response for a course URL.
 *
 * @param string $subject Course subject.
 * @param string $number  Course number.
 * @param int    $status  HTTP status code.
 * @param string $body    Response body.
 */
function mayflower_test_set_response( string $subject, string $number, int $status, string $body ): void {
	global $mayflower_test_http_fixtures;

	$mayflower_test_http_fixtures[ mayflower_test_course_url( $subject, $number ) ] = array(
		'code' => $status,
		'body' => $body,
	);
}

/**
 * Render the course block the way its dynamic render callback does.
 *
 * Attributes are the strings a contributor can submit. The block schema types
 * them as strings and does not restrict their contents.
 *
 * @param string $subject Course subject attribute.
 * @param string $number  Course number attribute (`item` in the block).
 */
function mayflower_test_render_course( string $subject, string $number ): string {
	return mbg4_course_callback(
		array(
			'subject'    => $subject,
			'item'       => $number,
			'headingTag' => 'h2',
		)
	);
}

/**
 * Published ENGL 201 must keep its own title, credits, and description after
 * a different subject and number that join to the same characters are rendered,
 * including after the cache window has elapsed and that other block is rendered again.
 */
function mayflower_test_concatenated_subject_and_number_do_not_replace_another_course(): void {
	mayflower_test_reset_site_state();

	$published_description = 'Learn to write.';
	$other_description     = 'Not the published course.';

	mayflower_test_set_response(
		'ENGL',
		'201',
		200,
		mayflower_test_course_json( 'ENGL', '201', 'College Writing', '5', $published_description )
	);
	mayflower_test_set_response(
		'ENGL2',
		'01',
		200,
		mayflower_test_course_json( 'ENGL2', '01', 'Poisoned Seminar', '1', $other_description )
	);

	mayflower_test_render_course( 'ENGL2', '01' );
	$published_html = mayflower_test_render_course( 'ENGL', '201' );

	mayflower_test_expect_published_course( $published_html, $published_description, $other_description );
	mayflower_test_expect(
		mayflower_test_request_count( mayflower_test_course_url( 'ENGL', '201' ) ) === 1,
		'The published ENGL 201 page reused the response fetched for ENGL2 01.'
	);

	mayflower_test_advance_clock( MAYFLOWER_TEST_CACHE_WINDOW_SECONDS + 1 );
	mayflower_test_render_course( 'ENGL2', '01' );
	$published_after_expiry = mayflower_test_render_course( 'ENGL', '201' );

	mayflower_test_expect_published_course( $published_after_expiry, $published_description, $other_description );
}

/**
 * A normal HTTP error page for one pair must not become the cached body for the pair it concatenates with.
 */
function mayflower_test_http_error_for_colliding_pair_does_not_blank_published_course(): void {
	mayflower_test_reset_site_state();

	$published_description = 'Learn to write.';

	mayflower_test_set_response(
		'ENGL',
		'201',
		200,
		mayflower_test_course_json( 'ENGL', '201', 'College Writing', '5', $published_description )
	);
	mayflower_test_set_response( 'ENGL2', '01', 404, '<html><title>Not found</title></html>' );

	mayflower_test_render_course( 'ENGL2', '01' );
	$published_html = mayflower_test_render_course( 'ENGL', '201' );

	mayflower_test_expect_published_course( $published_html, $published_description, 'Not found' );
	mayflower_test_expect(
		! str_contains( $published_html, '<!-- Notice: courses are available. -->' ),
		'The published course rendered the empty notice from a cached HTTP error.'
	);
}

/**
 * An error, or a success body that is not a course, must not stick for the same course.
 */
function mayflower_test_non_course_response_is_not_reused_for_that_course(): void {
	mayflower_test_expect_fresh_course_after_bad_response( 404, '<html>Not found</html>' );
	mayflower_test_expect_fresh_course_after_bad_response( 200, '{"notice":"missing"}' );
}

/**
 * Render once with a bad upstream body, then with a real course, and require the real course.
 *
 * @param int    $status HTTP status of the first response.
 * @param string $body   Body of the first response.
 */
function mayflower_test_expect_fresh_course_after_bad_response( int $status, string $body ): void {
	mayflower_test_reset_site_state();

	$published_description = 'Learn to write.';
	$course_url            = mayflower_test_course_url( 'ENGL', '201' );

	mayflower_test_set_response( 'ENGL', '201', $status, $body );
	mayflower_test_render_course( 'ENGL', '201' );

	mayflower_test_set_response(
		'ENGL',
		'201',
		200,
		mayflower_test_course_json( 'ENGL', '201', 'College Writing', '5', $published_description )
	);
	$rendered = mayflower_test_render_course( 'ENGL', '201' );

	mayflower_test_expect(
		mayflower_test_request_count( $course_url ) === 2,
		'A non-course response was reused for ENGL 201, so the course API was not requested again. First status: ' . $status
	);
	mayflower_test_expect_published_course( $rendered, $published_description, 'Not found' );
}

/**
 * Assert the published course markup, not another course's copy.
 *
 * @param string $html                    Rendered block HTML.
 * @param string $published_description   Description that must be present.
 * @param string $rejected_text           Text from the other response that must be absent.
 */
function mayflower_test_expect_published_course( string $html, string $published_description, string $rejected_text ): void {
	mayflower_test_expect(
		str_contains( $html, 'College Writing' ),
		"Published course title was missing.\n" . $html
	);
	mayflower_test_expect(
		str_contains( $html, '5 <abbr title="credits">cr</abbr>.' ),
		"Published course credits were missing.\n" . $html
	);
	mayflower_test_expect(
		str_contains( $html, $published_description ),
		"Published course description was missing.\n" . $html
	);
	mayflower_test_expect(
		! str_contains( $html, 'Poisoned Seminar' ),
		"Another course title was shown for the published course.\n" . $html
	);
	mayflower_test_expect(
		! str_contains( $html, $rejected_text ) || $rejected_text === $published_description,
		"Another course's text was shown for the published course.\n" . $html
	);
}

$mayflower_test_cases = array(
	'mayflower_test_concatenated_subject_and_number_do_not_replace_another_course',
	'mayflower_test_http_error_for_colliding_pair_does_not_blank_published_course',
	'mayflower_test_non_course_response_is_not_reused_for_that_course',
);

$mayflower_test_failures = 0;

foreach ( $mayflower_test_cases as $mayflower_test_case ) {
	try {
		$mayflower_test_case();
		fwrite( STDOUT, 'PASS ' . $mayflower_test_case . PHP_EOL );
	} catch ( RuntimeException $failure ) {
		++$mayflower_test_failures;
		fwrite( STDERR, 'FAIL ' . $mayflower_test_case . PHP_EOL . $failure->getMessage() . PHP_EOL );
	}
}

if ( $mayflower_test_failures > 0 ) {
	fwrite( STDERR, $mayflower_test_failures . " course cache test(s) failed." . PHP_EOL );
	exit( 1 );
}

fwrite( STDOUT, 'All course cache tests passed.' . PHP_EOL );
