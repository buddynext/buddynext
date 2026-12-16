<?php
/**
 * The document <title> has one writer: the page's descriptor, through HeadMeta.
 *
 * It used to have five (the hub render, HeadMeta, the community-name pass, the Member Blog bridge and the
 * members directory template), coordinated by a "title claimed" flag. Now the hub render puts its title in the
 * descriptor and HeadMeta writes it once.
 *
 * Two titles still answer to two readers. The descriptor's `title` is the SOCIAL CARD title; messages and
 * notifications describe themselves with the bare community name so a personal inbox cannot leak
 * "Notifications (99+)" into a shared preview, while the browser tab says "Notifications (99+)". That one is
 * `document_title`.
 *
 * @package BuddyNext\Tests\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Core;

use BuddyNext\Core\HeadMeta;

/**
 * @covers \BuddyNext\Core\HeadMeta::emit
 */
class DocumentTitleOwnershipTest extends \WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		HeadMeta::reset();
		remove_all_filters( 'document_title_parts' );
	}

	public function tear_down(): void {
		HeadMeta::reset();
		parent::tear_down();
	}

	/**
	 * Run the registered filters over a starting set of parts.
	 *
	 * @param array<string,string> $parts Starting parts.
	 * @return array<string,string> Filtered parts.
	 */
	private function resolve( array $parts = array( 'title' => 'Original', 'site' => 'Site' ) ): array {
		return (array) apply_filters( 'document_title_parts', $parts );
	}

	/**
	 * The tab carries the hub title; the shared card keeps the generic one.
	 *
	 * @return void
	 */
	public function test_the_tab_and_the_card_each_get_their_own_title(): void {
		ob_start();
		HeadMeta::emit(
			array(
				'url'            => home_url( '/notifications/' ),
				'title'          => 'buddynext',
				'document_title' => 'Notifications (99+)',
				'hub'            => 'notifications',
			)
		);
		do_action( 'wp_head' );
		$head = (string) ob_get_clean();

		$this->assertSame( 'Notifications (99+)', $this->resolve()['title'] );
		$this->assertMatchesRegularExpression( '/og:title"\s+content="buddynext"/', $head, 'an inbox must not leak its contents into a preview' );
		$this->assertStringNotContainsString( 'noindex', $head, 'an inbox answers a guest with a login redirect, so it needs no robots rule' );
	}

	/**
	 * With no separate tab title, the descriptor's title is the tab title (a single-post permalink).
	 *
	 * @return void
	 */
	public function test_the_title_is_the_tab_title_when_no_other_is_given(): void {
		HeadMeta::emit(
			array(
				'url'   => home_url( '/p/123/' ),
				'title' => 'A shared post',
			)
		);

		$this->assertSame( 'A shared post', $this->resolve()['title'] );
	}

	/**
	 * One filter, one call: buddynext_document_title runs once with the hub key as its context.
	 *
	 * @return void
	 */
	public function test_the_title_filter_runs_once_with_the_hub_key(): void {
		$calls = array();
		add_filter(
			'buddynext_document_title',
			static function ( string $title, string $context ) use ( &$calls ): string {
				$calls[] = $context;
				return 'events' === $context ? 'Events' : $title;
			},
			10,
			2
		);

		HeadMeta::emit(
			array(
				'url'   => home_url( '/events/' ),
				'title' => 'Events-hub',
				'hub'   => 'events',
			)
		);

		$this->assertSame( array( 'events' ), $calls );
		$this->assertSame( 'Events', $this->resolve()['title'] );
	}

	/**
	 * BuddyNext sets the title after a plugin that relabels the page it lends to a hub.
	 *
	 * @return void
	 */
	public function test_the_title_survives_a_later_relabel_of_the_page(): void {
		add_filter(
			'document_title_parts',
			static function ( array $parts ): array {
				$parts['title'] = 'Edit post';
				return $parts;
			},
			99
		);
		HeadMeta::emit(
			array(
				'url'   => home_url( '/write/' ),
				'title' => 'Write an article',
			)
		);

		$this->assertSame( 'Write an article', $this->resolve()['title'] );
	}

	/**
	 * An SEO plugin owns the document title: BuddyNext adds no document_title_parts filter at all.
	 *
	 * @return void
	 */
	public function test_an_seo_plugin_keeps_the_document_title(): void {
		add_filter( 'buddynext_seo_plugin_active', '__return_true' );
		HeadMeta::emit(
			array(
				'url'   => home_url( '/members/amina/' ),
				'title' => 'Amina',
				'item'  => true,
			)
		);

		$this->assertFalse( has_filter( 'document_title_parts' ) );
	}
}
