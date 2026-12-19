<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing -- concise, self-describing test methods.
/**
 * Explore cards (card 10578509846): one frame for every type, the feed's own body text, the shared link
 * picture rule, and a content warning that keeps a post's words out of every page that has no "Show anyway".
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Core\Installer;
use BuddyNext\Feed\FeedController;
use BuddyNext\Feed\IntegrationActivity;
use BuddyNext\Feed\PostService;
use BuddyNext\Search\SearchIndexListener;
use BuddyNext\Search\SearchService;

/**
 * @coversNothing Template partial: templates/partials/explore-card.php.
 */
class ExploreCardFrameTest extends \WP_UnitTestCase {

	private int $author;
	private int $viewer;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->author = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->viewer = self::factory()->user->create();
	}

	/**
	 * Create a post, patch its row, and return its id.
	 *
	 * @param array<string,mixed> $row Columns to set after create (type, link_url, link_meta ...).
	 */
	private function make_post( string $content, array $row = array(), array $data = array() ): int {
		$id = (int) ( new PostService() )->create( $this->author, array( 'content' => $content, 'type' => 'text' ) + $data );
		if ( $row ) {
			global $wpdb;
			$wpdb->update( $wpdb->prefix . 'bn_posts', $row, array( 'id' => $id ) );
			wp_cache_flush();
		}
		return $id;
	}

	private function card( int $id, string $kind, ?int $viewer = null ): string {
		ob_start();
		buddynext_get_template(
			'partials/explore-card.php',
			array(
				'card'            => array(
					'kind' => $kind,
					'post' => ( new PostService() )->get( $id ),
				),
				'current_user_id' => $viewer ?? $this->viewer,
			)
		);
		return (string) ob_get_clean();
	}

	// ── Content warning ─────────────────────────────────────────────────────

	public function test_a_content_warning_post_keeps_its_words_out_of_the_explore_card(): void {
		$id   = $this->make_post( 'The butler did it zebra-spoiler', array(), array( 'content_warning' => true, 'content_warning_type' => 'spoilers' ) );
		$html = $this->card( $id, 'post-text' );
		$this->assertStringNotContainsString( 'zebra-spoiler', $html );
		$this->assertStringContainsString( 'Spoilers', $html );
		$this->assertStringContainsString( 'Show anyway', $html );
		$this->assertStringContainsString( 'ec-foot-author', $html, 'The author footer stays.' );
		// A guest gets the same cover.
		$this->assertStringNotContainsString( 'zebra-spoiler', $this->card( $id, 'post-text', 0 ) );
	}

	public function test_a_content_warning_covers_every_kind_of_card(): void {
		$id = $this->make_post( 'zebra-title started a discussion', array( 'type' => 'discussion', 'link_meta' => wp_json_encode( array( 'title' => 'zebra-title topic' ) ) ), array( 'content_warning' => true ) );
		$this->assertStringNotContainsString( 'zebra-title', $this->card( $id, 'post-forum' ) );
	}

	public function test_search_returns_no_words_of_a_content_warning_post(): void {
		$id = $this->make_post( 'quokka-spoiler ending', array(), array( 'content_warning' => true, 'content_warning_type' => 'spoilers' ) );
		( new SearchIndexListener() )->async_index_post( $id, $this->author );
		$result = ( new SearchService() )->search( 'quokka', 'post', 10, 1, $this->viewer );
		$this->assertNotEmpty( $result['items'] );
		$this->assertSame( '', $result['items'][0]['content'] );
		$this->assertSame( 'Spoilers', $result['items'][0]['cover_label'] );
		$rows = ( new SearchService() )->enrich_results( $result['items'], 'post', $this->viewer );
		$this->assertSame( '', $rows[0]['snippet_source'] );
		$this->assertSame( 'Spoilers', $rows[0]['cover_label'] );
	}

	public function test_a_reply_line_and_the_label_helper_cover_the_parent_post(): void {
		$row = array(
			'object_id'                 => 1,
			'post_content'              => 'wombat-secret',
			'post_content_warning'      => 1,
			'post_content_warning_type' => 'nsfw',
		);
		$this->assertSame( 'NSFW', FeedController::reply_post_excerpt( $row ) );
		$row['post_content_warning'] = 0;
		$this->assertSame( 'wombat-secret', FeedController::reply_post_excerpt( $row ) );
		$this->assertSame( '', buddynext_content_warning_label( array( 'content_warning' => 0 ) ) );
		$this->assertSame( 'Sensitive content', buddynext_content_warning_label( array( 'content_warning' => 1 ) ) );
	}

	public function test_the_recent_activity_widget_shows_the_label_not_the_words(): void {
		$this->make_post( 'numbat-secret words', array(), array( 'content_warning' => true, 'content_warning_type' => 'violence' ) );
		wp_set_current_user( 0 );
		ob_start();
		( new \BuddyNext\Widgets\RecentActivityWidget() )->widget( array( 'before_widget' => '', 'after_widget' => '', 'before_title' => '', 'after_title' => '' ), array( 'limit' => 5 ) );
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString( 'numbat-secret', $html );
		$this->assertStringContainsString( 'Violence', $html );
	}

	public function test_the_hashtag_feed_covers_a_content_warning_post_like_the_post_page(): void {
		$id   = $this->make_post( 'tag post #cwtag', array(), array( 'content_warning' => true, 'content_warning_type' => 'nsfw' ) );
		$post = ( new PostService() )->get( $id );
		ob_start();
		buddynext_get_template( 'partials/post-card.php', array( 'post' => $post, 'current_user_id' => $this->viewer, 'context' => 'home' ) );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'bn-post-card__cw-overlay', $html );
		$this->assertStringContainsString( 'NSFW', $html );
	}

	// ── One frame ───────────────────────────────────────────────────────────

	public function test_every_card_type_uses_one_frame_with_the_author_footer(): void {
		add_filter(
			'buddynext_integration_card_types',
			static function ( array $types ): array {
				$types['event'] = array( 'label' => 'Event', 'icon' => 'calendar' );
				$types['job']   = array( 'label' => 'Job Listing', 'icon' => 'briefcase' );
				return $types;
			}
		);
		$meta  = wp_json_encode( array( 'url' => 'https://example.org/x', 'title' => 'A named thing' ) );
		$cases = array(
			'text'         => array( 'post-text', array() ),
			'announcement' => array( 'post-text', array( 'type' => 'announcement' ) ),
			'link'         => array( 'post-text', array( 'type' => 'link', 'link_url' => 'https://example.org/x', 'link_meta' => $meta ) ),
			'poll'         => array( 'post-poll', array( 'type' => 'poll' ) ),
			'discussion'   => array( 'post-forum', array( 'type' => 'discussion', 'link_url' => 'https://example.org/t', 'link_meta' => $meta ) ),
			'article'      => array( 'post-article', array( 'type' => 'article', 'link_url' => 'https://example.org/x', 'link_meta' => $meta ) ),
			'event'        => array( 'post-integration', array( 'type' => 'event', 'link_url' => 'https://example.org/e', 'link_meta' => $meta ) ),
			'job'          => array( 'post-integration', array( 'type' => 'job', 'link_url' => 'https://example.org/j', 'link_meta' => $meta ) ),
		);
		remove_all_filters( 'buddynext_discussion_card_url' );
		add_filter( 'buddynext_discussion_card_url', static fn( $url ) => $url, 10, 2 );
		foreach ( $cases as $name => $case ) {
			$html = $this->card( $this->make_post( 'Some words here', $case[1] ), $case[0] );
			$this->assertSame( 1, substr_count( $html, 'class="ec-foot"' ), "$name: one author footer." );
			$this->assertStringContainsString( 'ec-foot-author', $html, "$name: author." );
			$this->assertStringContainsString( 'class="ec-card ec-card--post', $html, "$name: one frame." );
			$this->assertStringNotContainsString( 'ec-thread-meta', $html, "$name: no second footer style." );
			$this->assertStringNotContainsString( 'ec-foot--', $html, "$name: no second footer style." );
		}
		$this->assertStringContainsString( 'Announcement', $this->card( $this->make_post( 'Notice', array( 'type' => 'announcement' ) ), 'post-text' ) );
		$this->assertStringContainsString( 'Open discussion', $this->card( $this->make_post( 'x', $cases['discussion'][1] ), 'post-forum' ) );
	}

	public function test_a_shared_video_reads_video_not_media(): void {
		add_filter(
			'buddynext_integration_card_types',
			static function ( array $types ): array {
				$types['media'] = array( 'label' => 'Media', 'icon' => 'image' );
				return $types;
			}
		);
		add_filter(
			'buddynext_integration_card_preview',
			static fn( $meta, $type ) => 'media' === $type ? $meta + array( 'label' => 'Video', 'icon' => 'play' ) : $meta,
			10,
			2
		);
		$id   = $this->make_post( 'shared a video', array( 'type' => 'media', 'link_url' => 'https://example.org/m', 'link_meta' => wp_json_encode( array( 'url' => 'https://example.org/m', 'title' => 'Garden stage' ) ) ) );
		$html = $this->card( $id, 'post-integration' );
		$this->assertStringContainsString( '<span>Video</span>', $html );
		$this->assertStringNotContainsString( '<span>Media</span>', $html );
	}

	public function test_a_video_or_audio_card_with_no_cover_shows_the_play_row_with_its_length(): void {
		add_filter(
			'buddynext_integration_card_types',
			static function ( array $types ): array {
				$types['media'] = array( 'label' => 'Media', 'icon' => 'image' );
				return $types;
			}
		);
		foreach ( array( 'play' => 'Play video', 'music' => 'Play audio' ) as $icon => $label ) {
			$meta = array(
				'url'   => 'https://example.org/m',
				'title' => 'Garden stage',
				'icon'  => $icon,
				'facts' => array( array( 'icon' => 'clock', 'text' => '2:05' ) ),
			);
			$id   = $this->make_post( 'x', array( 'type' => 'media', 'link_url' => 'https://example.org/m', 'link_meta' => wp_json_encode( $meta ) ) );
			$html = $this->card( $id, 'post-integration' );
			$this->assertStringContainsString( 'class="ec-playrow"', $html, "$icon: the play row." );
			$this->assertStringContainsString( $label, $html );
			$this->assertStringContainsString( '<span class="ec-playrow__time">2:05</span>', $html );
			$this->assertSame( 1, substr_count( $html, '2:05' ), "$icon: the length is said once." );
			$this->assertMatchesRegularExpression( '#<a class="ec-playrow__btn" href="[^"]+"#', $html, "$icon: the row links to the post." );
		}
	}

	public function test_a_photo_post_whose_media_cannot_be_shown_says_so(): void {
		$id   = $this->make_post( 'x', array( 'type' => 'photo', 'content' => '', 'media_ids' => wp_json_encode( array( 999999 ) ) ) );
		$html = $this->card( $id, 'post-media' );
		$this->assertStringContainsString( 'This media isn’t available right now.', $html, 'Media that resolves to nothing (provider off, file gone) is named, not an empty card.' );
	}

	// ── Body text ───────────────────────────────────────────────────────────

	public function test_a_three_line_update_keeps_its_lines_and_its_tags_are_links(): void {
		$id   = $this->make_post( "Great turnout today.\nThanks to everyone.\nSame time next week? #walking #community" );
		$html = $this->card( $id, 'post-text' );
		$this->assertMatchesRegularExpression( '#<p class="ec-text">.*<br\s*/?>.*<br\s*/?>.*<a [^>]*href="[^"]*walking[^"]*"#s', $html );
		$this->assertStringContainsString( 'Same time next week?', $html );
		$this->assertStringNotContainsString( 'class="ec-title"', $html, 'An untitled update has no heading.' );
		$this->assertDoesNotMatchRegularExpression( '#ec-kicker[^>]*>.*Post\s*·#s', $html, 'The label does not repeat a tag.' );
		$this->assertStringNotContainsString( 'Read more', $html );
	}

	public function test_a_tags_only_post_is_body_text_with_links(): void {
		$html = $this->card( $this->make_post( '#walking #weekend' ), 'post-text' );
		$this->assertStringContainsString( '<p class="ec-text">', $html );
		$this->assertStringNotContainsString( 'ec-title', $html );
	}

	public function test_a_long_update_gets_read_more(): void {
		$html = $this->card( $this->make_post( str_repeat( 'Long words go here. ', 40 ) ), 'post-text' );
		$this->assertStringContainsString( 'Read more', $html );
	}

	public function test_the_comment_count_follows_the_comments_switch(): void {
		$id = $this->make_post( 'Counted post', array( 'comment_count' => 3 ) );
		$this->assertStringContainsString( 'title="Comments"', $this->card( $id, 'post-text' ) );

		update_option( 'buddynext_features', array( 'comments' => 0 ) );
		$this->assertStringNotContainsString( 'title="Comments"', $this->card( $id, 'post-text' ), 'Comments off: no comment count on the card.' );
		delete_option( 'buddynext_features' );
	}

	public function test_a_poll_shows_its_options_and_its_author(): void {
		$id   = (int) ( new PostService() )->create( $this->author, array( 'content' => 'Which day?', 'type' => 'poll', 'options' => array( 'Saturday', 'Sunday', 'Friday', 'Monday' ) ) );
		$html = $this->card( $id, 'post-poll' );
		$this->assertStringContainsString( 'Saturday', $html );
		$this->assertStringContainsString( '1 more option', $html );
		$this->assertStringContainsString( 'ec-foot-author', $html );
	}

	// ── Named items: the title is shown whole ──────────────────────────────

	public function test_a_long_article_title_is_not_trimmed_on_the_server(): void {
		foreach ( array( 60, 127 ) as $len ) {
			$title = trim( substr( str_repeat( 'Rebuilding the neighbourhood community garden ', 6 ), 0, $len ) );
			$id    = $this->make_post( 'published an article', array( 'type' => 'article', 'link_url' => 'https://example.org/a', 'link_meta' => wp_json_encode( array( 'url' => 'https://example.org/a', 'title' => $title, 'description' => 'An excerpt.' ) ) ) );
			$html  = $this->card( $id, 'post-article' );
			$this->assertStringContainsString( '>' . esc_html( $title ) . '</a>', $html, "$len chars shown whole." );
			$this->assertStringNotContainsString( '…', $html );
			$this->assertStringContainsString( 'Read article', $html );
			$this->assertStringNotContainsString( 'class="ec-img"', $html, 'No picture, no picture box.' );
		}
	}

	// ── Link card ───────────────────────────────────────────────────────────

	private function link_card( array $meta ): string {
		$meta = $meta + array( 'url' => 'https://example.org/page', 'title' => 'A guide to walking routes' );
		return $this->card( $this->make_post( 'Worth a read.', array( 'type' => 'link', 'link_url' => 'https://example.org/page', 'link_meta' => wp_json_encode( $meta ) ) ), 'post-text' );
	}

	public function test_a_link_card_shows_its_title_and_domain(): void {
		$html = $this->link_card( array() );
		$this->assertStringContainsString( 'A guide to walking routes', $html );
		$this->assertStringContainsString( 'example.org', $html );
	}

	public function test_a_recorded_small_picture_renders_as_text(): void {
		$html = $this->link_card( array( 'thumbnail' => 'https://example.org/t.jpg', 'thumb_w' => 48, 'thumb_h' => 48 ) );
		$this->assertStringNotContainsString( 'ec-link__pic', $html );
		$this->assertStringContainsString( 'A guide to walking routes', $html );
	}

	public function test_a_big_landscape_picture_is_shown(): void {
		$html = $this->link_card( array( 'thumbnail' => 'https://example.org/t.jpg', 'thumb_w' => 1200, 'thumb_h' => 630 ) );
		$this->assertStringContainsString( 'ec-link__pic', $html );
		$this->assertStringNotContainsString( 'data-bn-pic', $html );
	}

	public function test_a_picture_with_no_recorded_size_is_shown_with_the_fallback_hook(): void {
		$html = $this->link_card( array( 'thumbnail' => 'https://example.org/t.jpg' ) );
		$this->assertStringContainsString( 'ec-link__pic', $html );
		$this->assertStringContainsString( 'data-bn-pic', $html );
	}

	public function test_the_picture_rule_is_one_helper(): void {
		$this->assertSame( 'none', buddynext_link_picture_state( array() ) );
		$this->assertSame( 'text', buddynext_link_picture_state( array( 'thumbnail' => 'u', 'thumb_w' => 600, 'thumb_h' => 700 ) ) );
		$this->assertSame( 'text', buddynext_link_picture_state( array( 'thumbnail' => 'u', 'thumb_w' => 499, 'thumb_h' => 300 ) ) );
		$this->assertSame( 'show', buddynext_link_picture_state( array( 'thumbnail' => 'u', 'thumb_w' => 500, 'thumb_h' => 260 ) ) );
		$this->assertSame( 'unmeasured', buddynext_link_picture_state( array( 'thumbnail' => 'u' ) ) );
	}

	// ── Following empty state ───────────────────────────────────────────────

	private function following_html( int $viewer ): string {
		wp_set_current_user( $viewer );
		$_GET['filter'] = 'following';
		ob_start();
		buddynext_get_template( 'feed/home.php', array() );
		$html = (string) ob_get_clean();
		unset( $_GET['filter'] );
		return $html;
	}

	public function test_the_following_empty_state_tells_the_two_cases_apart(): void {
		$this->assertStringContainsString( esc_html( "You aren't following anyone yet" ), $this->following_html( $this->viewer ) );
		$this->assertStringNotContainsString( 'Nothing new from the people you follow', $this->following_html( $this->viewer ) );

		$other = self::factory()->user->create();
		buddynext_service( 'follows' )->follow( $this->viewer, $other );
		$html = $this->following_html( $this->viewer );
		$this->assertStringContainsString( 'Nothing new from the people you follow.', $html );
		$this->assertStringNotContainsString( esc_html( "You aren't following anyone yet" ), $html );
	}
}
