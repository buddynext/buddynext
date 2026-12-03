<?php
/**
 * Every string a bridge or integration shows is translated in every shipped language.
 *
 * Bridge labels land on member profiles and Space tabs next to fully translated
 * BuddyNext copy, so an empty msgstr there reads as a half-translated page (card
 * 10552316033: Career Board tab labels in English on a German site). The strings
 * are found through the catalogue's own source references, so a new bridge file is
 * covered without editing this test.
 *
 * @package BuddyNext\Tests\I18n
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\I18n;

use WP_UnitTestCase;

/**
 * Checks the shipped .po catalogues for untranslated bridge strings.
 */
class BridgeStringsTranslationsTest extends WP_UnitTestCase {

	/**
	 * Each shipped catalogue, keyed by locale.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function locale_provider(): array {
		$out = array();
		foreach ( (array) glob( dirname( __DIR__, 2 ) . '/languages/*.po' ) as $file ) {
			$out[ basename( (string) $file, '.po' ) ] = array( (string) $file );
		}
		return $out;
	}

	/**
	 * No entry referenced from includes/Bridges/ or includes/Integrations/ has an empty msgstr.
	 *
	 * @dataProvider locale_provider
	 *
	 * @param string $po_file Path of the .po file.
	 */
	public function test_bridge_strings_are_translated( string $po_file ): void {
		$checked  = 0;
		$missing  = array();
		$contents = str_replace( "\r\n", "\n", (string) file_get_contents( $po_file ) );

		foreach ( explode( "\n\n", $contents ) as $block ) {
			// Obsolete (#~) entries carry no source reference, so they never match.
			if ( ! preg_match( '/^#: .*\bincludes\/(?:Bridges|Integrations)\//m', $block ) ) {
				continue;
			}
			if ( ! preg_match( '/^msgid ((?:"[^\n]*"\n?)+)/m', $block, $id ) ) {
				continue;
			}

			++$checked;
			preg_match_all( '/^msgstr(?:\[\d+\])? ((?:"[^\n]*"\n?)+)/m', $block, $strs );
			foreach ( $strs[1] as $str ) {
				if ( '' === $this->unquote_all( $str ) ) {
					$missing[] = $this->unquote_all( $id[1] );
					break;
				}
			}
		}

		$this->assertGreaterThan( 20, $checked, 'No bridge strings were found in ' . basename( $po_file ) . '.' );
		$this->assertSame( array(), $missing, basename( $po_file ) . ' has untranslated bridge strings.' );
	}

	/**
	 * Decode a run of quoted .po lines into one string.
	 *
	 * @param string $lines Quoted lines.
	 * @return string
	 */
	private function unquote_all( string $lines ): string {
		$out = '';
		foreach ( explode( "\n", trim( $lines ) ) as $line ) {
			$out .= stripcslashes( substr( trim( $line ), 1, -1 ) );
		}
		return $out;
	}
}
