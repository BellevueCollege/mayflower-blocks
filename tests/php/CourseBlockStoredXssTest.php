<?php
/**
 * Spec for encoding course-record fields before they are printed.
 *
 * The course block's render callback loads a course JSON body and
 * concatenates title, subject, number, credits, and description into
 * the public HTML. The same subject and number are concatenated into
 * the catalog link text and the ctcLink link text. Each of those
 * strings has to be HTML-encoded first.
 *
 * Not covered here:
 * - headingTag is a block attribute limited by the editor toolbar to
 *   h2-h6 and p. It is not a course-record field.
 * - The classes schedule URL is built from the API subject and number
 *   and is not printed.
 * - isVariableCredits and isCommonCourse are used as booleans. When
 *   variable credits is true, the block prints the word "variable"
 *   instead of the credits field.
 */

use PHPUnit\Framework\TestCase;

/**
 * Stored markup in course API fields must not become live HTML.
 */
class CourseBlockStoredXssTest extends TestCase {
	private const COURSE_API_URL = 'https://www2.bellevuecollege.edu/data/api/v1/course/ACCT/101';

	private const SUBJECT_WITHOUT_CATALOG = 2;

	private const SUBJECT_WITH_CATALOG = 3;

	private const NUMBER_WITHOUT_CATALOG = 1;

	private const NUMBER_WITH_CATALOG = 2;

	private const SINGLE_PLACE = 1;

	/**
	 * Markup in every printed course field is encoded on a cache miss,
	 * again when the cached API body is rendered, and in the catalog link.
	 */
	public function testCourseRecordMarkupIsEncodedInEveryPublicSlot(): void {
		$fields = $this->courseFieldsWithMarkup();
		mfblocks_test_reset_http_state();
		mfblocks_test_queue_response( self::COURSE_API_URL, $this->courseJson( $fields ) );

		$first_html  = $this->renderPublishedCourse();
		$second_html = $this->renderPublishedCourse();

		$problems = $this->encodingProblems( $first_html, $fields, false );
		$problems = array_merge( $problems, $this->encodingProblems( $second_html, $fields, false ) );
		$problems = array_merge( $problems, $this->cachedBodyProblems() );

		$this->enableCatalogLookup();
		$catalog_html = $this->renderPublishedCourse();
		$problems     = array_merge( $problems, $this->encodingProblems( $catalog_html, $fields, true ) );

		$this->assertSame( array(), $problems, implode( "\n", $problems ) );
	}

	/**
	 * Course record strings as the data API returns them: plain JSON strings.
	 *
	 * @return array<string, string>
	 */
	private function courseFieldsWithMarkup(): array {
		return array(
			'subject'     => 'SUBJ<script id="xss-subject">alert(1)</script>',
			'number'      => '101<script id="xss-number">alert(1)</script>',
			'title'       => 'Title<script id="xss-title">alert(1)</script>',
			'credits'     => '5<script id="xss-credits">alert(1)</script>',
			'description' => 'Quoted "desc" it\'s <img src=x onerror=alert(1)>',
		);
	}

	/**
	 * @param array<string, string> $fields Course fields.
	 * @return string JSON object body.
	 */
	private function courseJson( array $fields ): string {
		$encoded = json_encode(
			array(
				'course' => array(
					'title'             => $fields['title'],
					'subject'           => $fields['subject'],
					'courseNumber'      => $fields['number'],
					'credits'           => $fields['credits'],
					'isVariableCredits' => false,
					'isCommonCourse'    => false,
					'description'       => $fields['description'],
				),
			)
		);

		$this->assertIsString( $encoded );
		return $encoded;
	}

	/**
	 * Render the dynamic block the way a published page does.
	 *
	 * Subject and item are the editor's course selection. The markup
	 * under test is in the API body, not in these attributes.
	 */
	private function renderPublishedCourse(): string {
		return mbg4_course_callback(
			array(
				'subject'    => 'ACCT',
				'item'       => '101',
				'headingTag' => 'h2',
			)
		);
	}

	/**
	 * Turn on the catalog link. The link text repeats subject and number.
	 */
	private function enableCatalogLookup(): void {
		if ( ! defined( 'ACALOG_BASE_URL' ) ) {
			define( 'ACALOG_BASE_URL', 'https://catalog.example.test' );
		}
		if ( ! defined( 'ACALOG_BASE_API_URL' ) ) {
			define( 'ACALOG_BASE_API_URL', 'https://catalog-api.example.test' );
		}
		if ( ! defined( 'ACALOG_API_KEY' ) ) {
			define( 'ACALOG_API_KEY', 'test-catalog-key' );
		}

		$GLOBALS['mfblocks_test_catalog_xml'] = '<catalogs><catalog id="acalog-catalog-42">'
			. '<state><published>Yes</published><archived>No</archived></state>'
			. '</catalog></catalogs>';
		$GLOBALS['mfblocks_test_search_xml']  = '<resultset><search><results><result><id>99</id>'
			. '</result></results></search></resultset>';
	}

	/**
	 * @return string[] Problems found in one render. Empty when the HTML is safe.
	 */
	private function encodingProblems( string $html, array $fields, bool $catalog_enabled ): array {
		$problems = $this->liveMarkupProblems( $html );
		$counts   = array(
			'subject'     => $catalog_enabled ? self::SUBJECT_WITH_CATALOG : self::SUBJECT_WITHOUT_CATALOG,
			'number'      => $catalog_enabled ? self::NUMBER_WITH_CATALOG : self::NUMBER_WITHOUT_CATALOG,
			'title'       => self::SINGLE_PLACE,
			'credits'     => self::SINGLE_PLACE,
			'description' => self::SINGLE_PLACE,
		);

		foreach ( $counts as $field_name => $minimum_count ) {
			$encoded = htmlspecialchars( $fields[ $field_name ], ENT_QUOTES, 'UTF-8' );
			$found   = substr_count( $html, $encoded );
			if ( $found < $minimum_count ) {
				$problems[] = $field_name . ' was HTML-encoded ' . $found
					. ' time(s); expected at least ' . $minimum_count . '.';
			}
		}

		if ( str_contains( $html, '<!-- Notice: courses are available. -->' ) ) {
			$problems[] = 'The block did not render the queued course body.';
		}

		return $problems;
	}

	/**
	 * @return string[] Parser findings. Empty when the fields stayed text.
	 */
	private function liveMarkupProblems( string $html ): array {
		$document = new DOMDocument();
		$loaded   = $document->loadHTML(
			'<?xml encoding="UTF-8">' . $html,
			LIBXML_NOERROR | LIBXML_NOWARNING
		);
		if ( ! $loaded ) {
			return array( 'The block HTML could not be parsed.' );
		}

		$problems = array();
		$scripts  = $document->getElementsByTagName( 'script' );
		if ( $scripts->length > 0 ) {
			$problems[] = 'The HTML parser created ' . $scripts->length . ' script element(s) from course fields.';
		}

		$images = $document->getElementsByTagName( 'img' );
		foreach ( $images as $image ) {
			if ( $image->hasAttribute( 'onerror' ) ) {
				$problems[] = 'The HTML parser created an img element with an onerror handler from the description.';
				break;
			}
		}

		return $problems;
	}

	/**
	 * The second render has to print the body stored on the first fetch.
	 *
	 * @return string[]
	 */
	private function cachedBodyProblems(): array {
		$course_requests = array();
		foreach ( $GLOBALS['mfblocks_test_requested_urls'] as $url ) {
			if ( str_contains( $url, '/data/api/v1/course/' ) ) {
				$course_requests[] = $url;
			}
		}

		if ( array( self::COURSE_API_URL ) !== $course_requests ) {
			return array(
				'The second render did not reuse the cached course response. Requests: '
				. implode( ', ', $course_requests ),
			);
		}

		return array();
	}
}
