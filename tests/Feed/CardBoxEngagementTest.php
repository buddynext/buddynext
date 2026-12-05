<?php
/**
 * The shared card box in 1.3.1: Congratulate, family kickers, the picture slot of a media or achievement card,
 * the button row as a grid child, the gold badge card, and "Be the first to reply".
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Bridges\JetonomyBridge;
use BuddyNext\Core\Installer;
use BuddyNext\Feed\IntegrationActivity;

/**
 * @covers \BuddyNext\Feed\IntegrationActivity
 * @covers \BuddyNext\Bridges\JetonomyBridge::discussion_card
 */
class CardBoxEngagementTest extends \WP_UnitTestCase {

	private int $holder = 0;
	private int $viewer = 0;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		add_filter(
			'buddynext_integration_card_types',
			static function ( array $types ): array {
				$types['badge']  = array( 'label' => 'Badge', 'icon' => 'award', 'congratulate' => true );
				$types['widget'] = array( 'label' => 'Widget', 'icon' => 'link' );
				$types['media']  = array( 'label' => 'Media', 'icon' => 'image' );
				$types['album']  = array( 'label' => 'Album', 'icon' => 'image' );
				return $types;
			}
		);
		$this->holder = self::factory()->user->create( array( 'display_name' => 'Maya Okafor' ) );
		$this->viewer = self::factory()->user->create();
	}

	private function post( string $type = 'badge' ): array {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'bn_posts',
			array(
				'user_id'    => $this->holder,
				'content'    => 'earned a badge',
				'type'       => $type,
				'privacy'    => 'public',
				'status'     => 'published',
				'created_at' => current_time( 'mysql', true ),
			)
		);
		return array(
			'id'       => (int) $wpdb->insert_id,
			'user_id'  => $this->holder,
			'type'     => $type,
			'status'   => 'published',
			'space_id' => 0,
		);
	}

	/** Render a card the way the post body does, for the current user. */
	private function render( array $post, array $link = array(), array $facts = array() ): string {
		IntegrationActivity::prime_live( array( $post ), get_current_user_id() );
		return IntegrationActivity::render_bridge_card(
			array(
				'bn_post'      => $post,
				'bn_post_id'   => $post['id'],
				'bn_post_type' => $post['type'],
				'link_preview' => $link + array( 'url' => 'https://example.test/c/' . $post['id'], 'title' => 'Card title' ),
				'link_meta'    => array( 'facts' => $facts ),
			)
		);
	}

	public function test_congratulate_is_a_plain_secondary_button_with_the_greeting_and_both_labels(): void {
		wp_set_current_user( $this->viewer );
		$html = $this->render( $this->post() );
		$this->assertStringContainsString( 'data-bn-congratulate', $html );
		$this->assertStringContainsString( 'data-variant="secondary"', $html );
		$this->assertStringContainsString( 'data-prefill="Congratulations, Maya! ', $html );
		$this->assertStringContainsString( 'actions.congratulate', $html );
		// Both labels are always laid out, so the done state cannot change the size.
		$this->assertStringContainsString( 'bn-post-card__congratulate-todo">Congratulate<', $html );
		$this->assertStringContainsString( 'bn-post-card__congratulate-done">Congratulated<', $html );
		$this->assertStringNotContainsString( 'is-done', $html );
		$this->assertStringNotContainsString( 'aria-disabled', $html );
		$this->assertStringNotContainsString( 'check', strtolower( $html ), 'No tick on a state toggle.' );
	}

	public function test_congratulated_after_a_comment_exists(): void {
		wp_set_current_user( $this->viewer );
		$post = $this->post();
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'bn_comments',
			array(
				'user_id'     => $this->viewer,
				'object_type' => 'post',
				'object_id'   => $post['id'],
				'content'     => 'Well done',
				'created_at'  => current_time( 'mysql', true ),
				'updated_at'  => current_time( 'mysql', true ),
			)
		);
		$html = $this->render( $post );
		$this->assertStringContainsString( 'bn-post-card__congratulate is-done', $html );
		$this->assertStringContainsString( 'aria-disabled="true"', $html );
	}

	public function test_no_button_on_your_own_card_for_a_guest_or_for_other_card_types(): void {
		wp_set_current_user( $this->holder );
		$this->assertStringNotContainsString( 'data-bn-congratulate', $this->render( $this->post() ), 'Own badge.' );
		wp_set_current_user( 0 );
		$this->assertStringNotContainsString( 'data-bn-congratulate', $this->render( $this->post() ), 'Guest.' );
		wp_set_current_user( $this->viewer );
		$this->assertStringNotContainsString( 'data-bn-congratulate', $this->render( $this->post( 'widget' ) ), 'A type that is not an achievement.' );
	}

	public function test_no_button_when_the_viewer_cannot_comment(): void {
		wp_set_current_user( $this->viewer );
		add_filter( 'buddynext_feature_comments', '__return_false' );
		$this->assertStringNotContainsString( 'data-bn-congratulate', $this->render( $this->post() ) );
	}

	public function test_kicker_family_by_type_and_unknown_is_neutral(): void {
		$this->assertSame( 'reward', IntegrationActivity::family( 'badge' ) );
		$this->assertSame( 'reward', IntegrationActivity::family( 'course' ), 'A course completion shares the gold achievement kicker.' );
		$this->assertSame( 'reward', IntegrationActivity::family( 'certificate' ) );
		$this->assertSame( 'media', IntegrationActivity::family( 'album' ) );
		$this->assertSame( 'talk', IntegrationActivity::family( 'discussion' ) );
		$this->assertSame( 'market', IntegrationActivity::family( 'listing' ) );
		$this->assertSame( 'work', IntegrationActivity::family( 'job' ) );
		$this->assertSame( 'neutral', IntegrationActivity::family( 'something-new' ) );
		wp_set_current_user( $this->viewer );
		$this->assertStringContainsString( 'data-family="reward"', $this->render( $this->post() ) );
	}

	public function test_family_colours_reuse_existing_tokens_and_add_none(): void {
		$css  = (string) file_get_contents( BUDDYNEXT_DIR . 'assets/css/bn-feed.css' );
		$base = (string) file_get_contents( BUDDYNEXT_DIR . 'assets/css/bn-base.css' );
		preg_match_all( '/\[data-family="(\w+)"\]\s*\{\s*--bn-family:\s*color-mix\(in oklab, var\((--bn-[\w-]+)\) 60%, var\(--bn-ink\)\)/', $css, $m, PREG_SET_ORDER );
		$this->assertGreaterThanOrEqual( 6, count( $m ), 'Every family is drawn.' );
		foreach ( $m as $row ) {
			$this->assertMatchesRegularExpression( '/^\s*' . preg_quote( $row[2], '/' ) . ':/m', $base, $row[2] . ' must already exist in bn-base.css.' );
		}
		$this->assertStringNotContainsString( '--bn-reward', $css );
	}

	public function test_an_album_with_no_cover_keeps_the_picture_slot_as_a_tile(): void {
		wp_set_current_user( $this->viewer );
		$tile = $this->render( $this->post( 'album' ) );
		$this->assertStringContainsString( 'bn-post-card__bridge-cover--tile', $tile );
		$this->assertStringContainsString( 'has-cover', $tile );
		$pic = $this->render( $this->post( 'album' ), array( 'thumb' => 'https://example.test/cover.jpg' ) );
		$this->assertStringContainsString( 'cover.jpg', $pic );
		$this->assertStringNotContainsString( 'bn-post-card__bridge-cover--tile', $pic );
		$this->assertStringNotContainsString( 'bn-post-card__bridge-cover--tile', $this->render( $this->post( 'widget' ) ), 'Only an album and an achievement get a tile.' );
		$this->assertStringNotContainsString( 'bn-post-card__bridge-cover--tile', $this->render( $this->post( 'media' ) ), 'A video or audio card is the media card, not this one.' );
	}

	public function test_a_badge_with_no_art_gets_the_gold_medal_slot_and_a_level_chip(): void {
		wp_set_current_user( $this->viewer );
		$html = $this->render( $this->post(), array(), array( array( 'icon' => 'award', 'text' => 'Member' ) ) );
		$this->assertStringContainsString( 'bn-post-card__bridge-cover--tile', $html );
		$this->assertStringContainsString( 'Badge earned', $html );
		$this->assertStringContainsString( 'bn-post-card__bridge-facts--chips', $html );
		$this->assertStringNotContainsString( 'bridge-fact-icon', $html, 'The level has no second icon.' );
	}

	public function test_buttons_are_a_child_of_the_card_after_the_text_not_inside_the_text_column(): void {
		wp_set_current_user( $this->viewer );
		$html = $this->render( $this->post(), array( 'desc' => 'Joined in the first month.' ) );
		$this->assertLessThan( strpos( $html, 'bn-post-card__bridge-actions' ), strpos( $html, 'bn-post-card__bridge-text' ), 'The button row follows the text.' );
		$this->assertSame( 1, preg_match( '#</div><p class="bn-post-card__bridge-text">.*?</p><div class="bn-post-card__bridge-actions">#s', $html ), 'It is a sibling of the text column.' );
	}

	public function test_a_card_with_no_button_has_no_empty_row(): void {
		wp_set_current_user( $this->holder );
		$this->assertStringNotContainsString( 'bn-post-card__bridge-actions', $this->render( $this->post() ) );
	}

	public function test_an_unanswered_discussion_invites_the_first_reply_and_never_says_zero(): void {
		$none = JetonomyBridge::discussion_card( array( 'reply_count' => 0 ), array() );
		$this->assertSame( 'Be the first to reply', $none['facts'][0]['text'] );
		$one = JetonomyBridge::discussion_card( array( 'reply_count' => 1 ), array() );
		$this->assertSame( '1 reply', $one['facts'][0]['text'] );
		$many = JetonomyBridge::discussion_card( array( 'reply_count' => 5, 'vote_score' => 0 ), array() );
		$this->assertSame( '5 replies', $many['facts'][0]['text'] );
		$this->assertCount( 1, $many['facts'], 'A zero vote score is not drawn.' );
	}

	public function test_the_blog_cover_is_capped_and_the_box_is_one_link(): void {
		$css = (string) file_get_contents( BUDDYNEXT_DIR . 'assets/css/bn-feed.css' );
		$this->assertMatchesRegularExpression( '/\.bn-article-card\[data-variant="cover"\] \.bn-article-card__media \{ max-block-size: 360px; \}/', $css );
		$this->assertStringContainsString( 'a.bn-post-card__bridge-title::after', $css );
		$this->assertStringContainsString( 'outline: 2px solid var(--bn-accent)', $css );
	}

	public function test_a_badge_art_is_cropped_to_fill_never_letterboxed(): void {
		$css = (string) file_get_contents( BUDDYNEXT_DIR . 'assets/css/bn-feed.css' );
		$this->assertStringNotContainsString( "bridge-card--badge .bn-post-card__bridge-cover img {\n\tobject-fit: contain", $css );
		$this->assertStringContainsString( "bridge-cover img {\n\tinline-size: 100%;\n\tblock-size: 100%;\n\tobject-fit: cover;", $css );
	}
}
