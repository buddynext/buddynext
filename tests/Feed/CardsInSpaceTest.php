<?php
/**
 * Tests for reading a Space's cards of one type in pages.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Feed\IntegrationActivity;

/**
 * A bridge re-placing its cards after a Space type change reaches every card, not the newest 500.
 *
 * @covers \BuddyNext\Feed\PostService::cards_in_space
 * @covers \BuddyNext\Feed\IntegrationActivity::cards_in_space
 * @covers \BuddyNext\Feed\IntegrationActivity::walk_cards_in_space
 */
class CardsInSpaceTest extends \WP_UnitTestCase {

	/**
	 * 600 cards in a Space are all read, a page at a time, newest first, each once.
	 *
	 * @return void
	 */
	public function test_cursor_pages_past_the_page_size(): void {
		global $wpdb;

		$space  = 990001;
		$author = self::factory()->user->create();
		$values = array();
		for ( $i = 1; $i <= 600; $i++ ) {
			$values[] = $wpdb->prepare( '(%d, %s, %s, %s, %s, %d, %s, %s)', $author, 'listing', '', 'published', 'public', $space, 'https://example.test/l/' . $i . '/', current_time( 'mysql', true ) );
		}
		// Another type in the same Space and the same type elsewhere stay out of the read.
		$values[] = $wpdb->prepare( '(%d, %s, %s, %s, %s, %d, %s, %s)', $author, 'event', '', 'published', 'public', $space, 'https://example.test/e/1/', current_time( 'mysql', true ) );
		$values[] = $wpdb->prepare( '(%d, %s, %s, %s, %s, %d, %s, %s)', $author, 'listing', '', 'published', 'public', $space + 1, 'https://example.test/other/', current_time( 'mysql', true ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- each row prepared above.
		$wpdb->query( "INSERT INTO {$wpdb->prefix}bn_posts (user_id, type, content, status, privacy, space_id, link_url, created_at) VALUES " . implode( ',', $values ) );

		$this->assertCount( 500, IntegrationActivity::cards_in_space( $space, 'listing' ), 'one read stays bounded' );

		$seen  = array();
		$pages = 0;
		IntegrationActivity::walk_cards_in_space(
			$space,
			'listing',
			function ( array $page ) use ( &$seen, &$pages ): void {
				++$pages;
				$this->assertLessThan( 4, $pages, 'the walk ends' );
				foreach ( $page as $card ) {
					$seen[ $card['link_url'] ] = ( $seen[ $card['link_url'] ] ?? 0 ) + 1;
				}
			}
		);
		$this->assertSame( 2, $pages );

		$this->assertCount( 600, $seen, 'every card in the Space is read' );
		$this->assertSame( array( 1 ), array_values( array_unique( $seen ) ), 'no card is read twice' );
		$this->assertArrayNotHasKey( 'https://example.test/other/', $seen );
		$this->assertArrayNotHasKey( 'https://example.test/e/1/', $seen );
	}
}
