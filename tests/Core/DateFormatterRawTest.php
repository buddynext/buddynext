<?php
/**
 * The one date formatter returns raw text; callers escape at output.
 *
 * buddynext_date_local() used to esc_html() its result, so a month name with an
 * apostrophe (Catalan "d'octubre", French "avr.") reached emails, CSV exports and
 * JSON as "d&#039;octubre". WordPress escapes late, at output, so the formatter
 * now returns the plain string and every HTML caller wraps it in esc_html().
 *
 * @package BuddyNext\Tests\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Core;

/**
 * Raw output and timezone handling of the one date formatter.
 *
 * @covers ::buddynext_date_local
 */
class DateFormatterRawTest extends \WP_UnitTestCase {

	/**
	 * A month name with an apostrophe comes back as typed, not HTML-encoded.
	 *
	 * @return void
	 */
	public function test_apostrophe_month_name_is_not_escaped(): void {
		global $wp_locale;
		$saved                  = $wp_locale->month['10'];
		$wp_locale->month['10'] = "d'octubre";

		try {
			$out = buddynext_date_local( '2026-10-07 12:00:00', 'j F Y', new \DateTimeZone( 'UTC' ) );
		} finally {
			$wp_locale->month['10'] = $saved;
		}

		$this->assertSame( "7 d'octubre 2026", $out );
	}

	/**
	 * A timestamp and the same moment as a UTC string format identically, and the
	 * timezone argument moves the calendar day.
	 *
	 * @return void
	 */
	public function test_timestamp_string_and_timezone(): void {
		$ts = (int) strtotime( '2026-12-31 23:50:00 UTC' );

		$this->assertSame( buddynext_date_local( '2026-12-31 23:50:00', 'Y-m-d', new \DateTimeZone( 'UTC' ) ), buddynext_date_local( $ts, 'Y-m-d', new \DateTimeZone( 'UTC' ) ) );
		$this->assertSame( '2027-01-01', buddynext_date_local( $ts, 'Y-m-d', new \DateTimeZone( 'Asia/Kolkata' ) ) );
		$this->assertSame( '', buddynext_date_local( '', 'Y-m-d' ) );
	}
}
