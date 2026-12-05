<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing -- concise, self-describing test methods.
/**
 * An Explore card leads with what the member wrote (card 10435762058). A link
 * preview's page title used to replace the member's words on every post that
 * carried one, so a shared link read as the linked site's own headline.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Core\Installer;
use BuddyNext\Feed\PostService;

/**
 * @coversNothing Template partial: templates/partials/explore-card.php.
 */
class ExploreCardHeadlineTest extends \WP_UnitTestCase {

	private int $author;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->author = self::factory()->user->create( array( 'role' => 'administrator' ) );
	}

	private function card_for( string $type, string $content, string $kind ): string {
		$posts = new PostService();
		$id    = (int) $posts->create( $this->author, array( 'content' => $content, 'type' => 'discussion' === $type ? 'text' : $type ) );
		global $wpdb;
		$wpdb->update(
			$wpdb->prefix . 'bn_posts',
			array(
				'type'      => $type,
				'link_url'  => 'https://example.org/',
				'link_meta' => wp_json_encode(
					array(
						'url'   => 'https://example.org/',
						'title' => 'Linked Site Page Title',
					)
				),
			),
			array( 'id' => $id )
		);
		wp_cache_flush();

		ob_start();
		buddynext_get_template(
			'partials/explore-card.php',
			array(
				'card'            => array(
					'kind' => $kind,
					'post' => $posts->get( $id ),
				),
				'current_user_id' => $this->author,
			)
		);
		$html = (string) ob_get_clean();
		preg_match( '#class="ec-title"[^>]*>(.*?)</#s', $html, $m );
		return trim( html_entity_decode( $m[1] ?? '' ) );
	}

	public function test_member_text_leads_over_the_link_title(): void {
		$this->assertSame( 'Worth a read for anyone new here https://example.org', $this->card_for( 'text', 'Worth a read for anyone new here https://example.org', 'post-text' ) );
	}

	public function test_a_bare_url_post_shows_the_link_title(): void {
		$this->assertSame( 'Linked Site Page Title', $this->card_for( 'link', 'https://example.org', 'post-text' ) );
	}

	public function test_a_synced_discussion_keeps_its_topic_title(): void {
		// The forum bridge confirms the topic can still be opened; the test stands in for it.
		remove_all_filters( 'buddynext_discussion_card_url' );
		add_filter( 'buddynext_discussion_card_url', static fn( $url ) => $url, 10, 2 );
		$this->assertSame( 'Linked Site Page Title', $this->card_for( 'discussion', 'started a discussion', 'post-forum' ) );
	}

	private function raw_card( array $post, string $kind ): string {
		ob_start();
		buddynext_get_template( 'partials/explore-card.php', array( 'card' => array( 'kind' => $kind, 'post' => $post ), 'current_user_id' => $this->author ) );
		return (string) ob_get_clean();
	}

	public function test_an_integration_card_title_keeps_what_sits_between_angle_brackets(): void {
		add_filter( 'buddynext_integration_card_types', static fn( $t ) => $t + array( 'event' => array( 'label' => 'Event', 'icon' => 'calendar' ) ) );
		$html = $this->raw_card(
			array( 'id' => 9, 'type' => 'event', 'content' => 'I <3 this -> party', 'link_url' => 'https://example.test/e/', 'link_meta' => array( 'url' => 'https://example.test/e/' ) ),
			'post-integration'
		);
		$this->assertStringContainsString( 'I &lt;3 this -&gt; party', $html );
	}

	public function test_a_typed_entity_reads_as_typed_on_the_explore_card(): void {
		$posts = new PostService();
		$id    = (int) $posts->create( $this->author, array( 'content' => 'Q&amp;A night, R&D', 'type' => 'text' ) );
		$html  = $this->raw_card( $posts->get( $id ), 'post-text' );
		$this->assertStringContainsString( 'Q&amp;amp;A night, R&amp;D', $html, 'Escaped once, the way the feed card shows it.' );
	}
}
