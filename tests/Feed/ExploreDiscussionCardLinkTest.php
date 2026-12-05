<?php
/**
 * An Explore discussion card opens the forum topic page, like the feed card.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Core\Installer;
use BuddyNext\Feed\IntegrationActivity;
use BuddyNext\Feed\PostService;

/**
 * @covers \BuddyNext\Feed\PostService::is_orphaned_card
 */
class ExploreDiscussionCardLinkTest extends \WP_UnitTestCase {

	private const TOPIC = 'https://example.test/community/t/hello-topic/';

	private int $post_id;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$author = self::factory()->user->create();
		// The forum bridge owns this filter in production; the test stands in for it.
		remove_all_filters( 'buddynext_discussion_card_url' );
		add_filter( 'buddynext_discussion_card_url', static fn( $url ) => $url, 10, 2 );
		$this->post_id = (int) IntegrationActivity::publish( $author, 'started a discussion', self::TOPIC, 'Hello topic', 'discussion', 'First words', 0, array( 'topic_id' => 5 ) );
	}

	private function explore_html(): string {
		ob_start();
		buddynext_get_template(
			'partials/explore-card.php',
			array(
				'card'            => array(
					'kind' => 'post-forum',
					'post' => ( new PostService() )->get( $this->post_id ),
				),
				'current_user_id' => 0,
			)
		);
		return (string) ob_get_clean();
	}

	public function test_the_card_links_to_the_topic_page_not_the_activity_post(): void {
		$html = $this->explore_html();
		$this->assertStringContainsString( 'href="' . self::TOPIC . '"', $html );
		$this->assertStringContainsString( 'Open discussion', $html );
		$this->assertStringNotContainsString( 'no longer available', $html );
	}

	public function test_the_href_is_the_one_the_feed_card_uses(): void {
		$seen = array();
		add_filter(
			'buddynext_discussion_card_url',
			static function ( $url ) use ( &$seen ) {
				$seen[] = $url;
				return $url;
			}
		);
		$this->explore_html();
		$this->assertContains( self::TOPIC, $seen, 'Asked the same filter with the stored link.' );
	}

	public function test_when_the_bridge_says_gone_the_card_shows_the_unavailable_line_and_no_link(): void {
		remove_all_filters( 'buddynext_discussion_card_url' );
		add_filter( 'buddynext_discussion_card_url', static fn() => '', 10, 2 );
		$html = $this->explore_html();
		$this->assertStringContainsString( 'This discussion is no longer available.', $html );
		$this->assertStringNotContainsString( 'ec-open', $html, 'A gone topic leaves no link to it.' );
		$this->assertStringNotContainsString( 'Open discussion', $html );
		$this->assertStringNotContainsString( self::TOPIC, $html );
	}
}
