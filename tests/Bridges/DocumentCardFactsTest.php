<?php
/**
 * A document card says what kind of file it is and how big.
 *
 * @package BuddyNext\Tests\Bridges
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Bridges;

use BuddyNext\Bridges\WPMediaVerseBridge;

/**
 * @covers \BuddyNext\Bridges\WPMediaVerseBridge::document_facts
 */
class DocumentCardFactsTest extends \WP_UnitTestCase {

	public function test_office_and_pdf_files_get_a_plain_kind_and_a_size(): void {
		$sheet = WPMediaVerseBridge::document_facts( array( 'mime_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' ), 2048 );
		$pdf   = WPMediaVerseBridge::document_facts( array( 'mime_type' => 'application/pdf' ), 0 );

		$this->assertSame( 'Excel', $sheet[0]['text'] );
		$this->assertSame( '2 KB', $sheet[1]['text'] );
		$this->assertSame( 'PDF', $pdf[0]['text'] );
		$this->assertSame( '', $pdf[1]['text'], 'No size means the fact is left out by the card.' );
	}

	public function test_an_unknown_type_falls_back_to_the_document_type(): void {
		$facts = WPMediaVerseBridge::document_facts(
			array(
				'mime_type' => 'application/x-thing',
				'doc_type'  => 'archive',
			),
			10
		);
		$this->assertSame( 'Archive', $facts[0]['text'] );
	}

	/**
	 * The API answered a document post with an empty card, so the app showed no file at all.
	 */
	public function test_the_api_card_names_the_file_only_for_a_viewer_who_may_open_it(): void {
		$bridge = new WPMediaVerseBridge();
		$memo   = new \ReflectionProperty( WPMediaVerseBridge::class, 'document_memo' );
		$memo->setValue(
			null,
			array(
				'0:7' => array(
					'title'     => 'Q3 report',
					'mime_type' => 'application/pdf',
					'file_size' => 2048,
					'links'     => array( 'download' => 'https://example.org/wp-json/mvs-pro/v1/documents/7/download' ),
				),
				'0:8' => null,
			)
		);
		$post = array(
			'id'        => 5,
			'type'      => 'document',
			'link_meta' => array( 'doc_id' => 7 ),
			'card'      => array( 'title' => '' ),
		);

		$card = $bridge->fill_document_card( $post )['card'];
		$this->assertSame( 'Q3 report', $card['title'] );
		$this->assertSame( array( 'document', 7 ), array( $card['object_type'], $card['object_id'] ) );
		$this->assertSame( array( 'PDF', '2 KB' ), array_column( $card['facts'], 'text' ) );
		$this->assertStringContainsString( 'documents/7/download', $card['url'] );

		$locked = array( 'is_locked' => true ) + $post;
		$this->assertSame( $locked, $bridge->fill_document_card( $locked ), 'A members-only post never names its file.' );
		$refused = array( 'link_meta' => array( 'doc_id' => 8 ) ) + $post;
		$this->assertSame( $refused, $bridge->fill_document_card( $refused ), 'Nor does a file the viewer may not open.' );
		$other = array( 'type' => 'text' ) + $post;
		$this->assertSame( $other, $bridge->fill_document_card( $other ) );
		$memo->setValue( null, array() );
	}
}
