<?php
/**
 * Only a bridge publish writes a partner card or its id keys.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Core\Installer;
use BuddyNext\Feed\BlogPostListener;
use BuddyNext\Feed\IntegrationActivity;
use BuddyNext\Feed\PostService;

/**
 * A member's post cannot claim to be a partner card, through the service or REST.
 *
 * @covers \BuddyNext\Feed\PostService::create
 */
class PartnerCardWriteTest extends \WP_UnitTestCase {

	/**
	 * Member id.
	 *
	 * @var int
	 */
	private int $member;

	/**
	 * Install the schema and seed a member.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
	}

	/**
	 * Every built-in partner card type is refused for a member, on the REST door too.
	 *
	 * @return void
	 */
	public function test_member_cannot_create_a_partner_card_type(): void {
		wp_set_current_user( $this->member );
		foreach ( array( 'article', 'discussion', 'job', 'resume', 'event', 'listing', 'course', 'badge' ) as $type ) {
			$service = ( new PostService() )->create(
				$this->member,
				array(
					'type'      => $type,
					'content'   => 'forged',
					'link_url'  => 'https://example.test/' . $type,
					'link_meta' => array( 'post_id' => 1 ),
				)
			);
			$this->assertWPError( $service, $type . ' through the service' );
			$this->assertSame( 'partner_card_type', $service->get_error_code() );

			$req = new \WP_REST_Request( 'POST', '/buddynext/v1/posts' );
			$req->set_param( 'type', $type );
			$req->set_param( 'content', 'forged' );
			$req->set_param( 'link_meta', array( 'source_post_id' => 1 ) );
			$this->assertSame( 403, rest_do_request( $req )->get_status(), $type . ' through REST' );
		}
	}

	/**
	 * A type a bridge registers at runtime is refused too.
	 *
	 * @return void
	 */
	public function test_registered_integration_type_is_refused(): void {
		$allow    = static fn( $t ) => array_merge( (array) $t, array( 'qa_partner' ) );
		$register = static function ( $t ) {
			$t['qa_partner'] = array( 'label' => 'QA' );
			return $t;
		};
		add_filter( 'buddynext_feed_allowed_post_types', $allow );
		add_filter( 'buddynext_integration_card_types', $register );
		$res = ( new PostService() )->create( $this->member, array( 'type' => 'qa_partner', 'content' => 'x' ) );
		remove_filter( 'buddynext_feed_allowed_post_types', $allow );
		remove_filter( 'buddynext_integration_card_types', $register );
		$this->assertWPError( $res );
	}

	/**
	 * An import replaying the site's own blog posts keeps the article card and its id.
	 *
	 * @return void
	 */
	public function test_import_mode_writes_an_article_card(): void {
		add_filter( 'buddynext_is_importing', '__return_true' );
		$id = ( new PostService() )->create(
			$this->member,
			array(
				'type'      => BlogPostListener::TYPE,
				'content'   => 'imported',
				'link_url'  => 'https://example.test/imported',
				'link_meta' => array(
					BlogPostListener::META_POST_ID => 77,
					'title'                        => 'Imported',
				),
			)
		);
		remove_filter( 'buddynext_is_importing', '__return_true' );
		$this->assertIsInt( $id );
		$meta = json_decode( (string) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT link_meta FROM {$GLOBALS['wpdb']->prefix}bn_posts WHERE id = %d", $id ) ), true );
		$this->assertSame( 77, $meta[ BlogPostListener::META_POST_ID ] ?? null );
		$this->assertSame( $id, BlogPostListener::card_id_for_post( 77 ) );
	}

	/**
	 * A member's link post keeps only its preview; partner id keys are dropped.
	 *
	 * @return void
	 */
	public function test_member_link_meta_keeps_only_the_preview(): void {
		$this->setExpectedIncorrectUsage( PostService::class . '::create' );
		$id = ( new PostService() )->create(
			$this->member,
			array(
				'type'      => 'link',
				'content'   => 'look',
				'link_url'  => 'https://example.test/a',
				'link_meta' => array(
					'title'          => 'A title',
					'thumbnail'      => 'https://example.test/t.png',
					'url'            => 'https://example.test/a',
					'source_post_id' => 5,
					'job_id'         => 6,
					// The preview the composer got from /link-preview carries its signature.
					'sig'            => PostService::preview_signature( 'https://example.test/a', array( 'title' => 'A title', 'thumbnail' => 'https://example.test/t.png' ) ),
				),
			)
		);
		$this->assertIsInt( $id );
		$meta = json_decode( (string) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT link_meta FROM {$GLOBALS['wpdb']->prefix}bn_posts WHERE id = %d", $id ) ), true );
		$this->assertSame(
			array(
				'title'     => 'A title',
				'thumbnail' => 'https://example.test/t.png',
			),
			$meta
		);
	}

	/**
	 * An add-on keeps its own link_meta keys through buddynext_member_link_meta_keys; a reserved key
	 * stays refused even when an add-on names it, and an unnamed key is reported, not dropped silently.
	 *
	 * @return void
	 */
	public function test_member_link_meta_keeps_keys_an_addon_names(): void {
		$this->setExpectedIncorrectUsage( 'buddynext_member_link_meta_keys' );
		$this->setExpectedIncorrectUsage( PostService::class . '::create' );
		$keys = static fn(): array => array( 'acme_video_id', 'acme_transcript', 'acme_minutes', 'post_id' );
		add_filter( 'buddynext_member_link_meta_keys', $keys );
		$read = static fn( int $id ): ?array => json_decode( (string) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT link_meta FROM {$GLOBALS['wpdb']->prefix}bn_posts WHERE id = %d", $id ) ), true );

		$text = ( new PostService() )->create(
			$this->member,
			array(
				'type'      => 'text',
				'content'   => 'Episode notes',
				'link_meta' => array(
					'acme_video_id'   => 'abc123',
					'acme_transcript' => "Line one\nLine two<script>x</script>",
					'acme_minutes'    => 42,
					'post_id'         => 9,
					'acme_other'      => 'not named',
				),
			)
		);
		$this->assertIsInt( $text );
		$stored = (array) $read( $text );
		ksort( $stored );
		$this->assertSame(
			array(
				'acme_minutes'    => 42,
				'acme_transcript' => "Line one\nLine two",
				'acme_video_id'   => 'abc123',
			),
			$stored,
			'Named keys are kept as plain text; the reserved post_id and the unnamed key are not.'
		);

		// On a link with no signed preview, the typed preview text goes and the add-on's keys stay.
		$link = ( new PostService() )->create(
			$this->member,
			array(
				'type'      => 'link',
				'content'   => 'look',
				'link_url'  => 'https://example.test/b',
				'link_meta' => array(
					'title'         => 'Typed headline',
					'acme_video_id' => 'xyz',
				),
			)
		);
		$this->assertSame( array( 'acme_video_id' => 'xyz' ), $read( $link ) );

		// The add-on's text meets the same content rules as the post itself.
		update_option( 'buddynext_banned_words', "forbiddenword\n" );
		$banned = ( new PostService() )->create(
			$this->member,
			array(
				'type'      => 'text',
				'content'   => 'Clean words',
				'link_meta' => array( 'acme_transcript' => 'a forbiddenword here' ),
			)
		);
		$this->assertWPError( $banned, 'A banned word in an add-on key was saved.' );
		delete_option( 'buddynext_banned_words' );
		remove_filter( 'buddynext_member_link_meta_keys', $keys );
	}

	/**
	 * A forged article id never pairs a member card with a post; the real card still does.
	 *
	 * @return void
	 */
	public function test_article_pairing_comes_only_from_the_bridge(): void {
		$this->setExpectedIncorrectUsage( PostService::class . '::create' );
		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$private = self::factory()->post->create(
			array(
				'post_status' => 'private',
				'post_author' => $admin,
			)
		);
		$link    = ( new PostService() )->create(
			$this->member,
			array(
				'type'      => 'link',
				'content'   => 'x',
				'link_url'  => 'https://example.test/p',
				'link_meta' => array( BlogPostListener::META_POST_ID => $private ),
			)
		);
		$this->assertIsInt( $link );
		$this->assertSame( 0, BlogPostListener::card_id_for_post( $private ) );

		$real = IntegrationActivity::publish( $admin, 'published', 'https://example.test/real', 'Real', BlogPostListener::TYPE, '', 0, array( BlogPostListener::META_POST_ID => $private ) );
		$this->assertIsInt( $real );
		$this->assertSame( $real, BlogPostListener::card_id_for_post( $private ) );
	}
	/**
	 * A member's link card whose title or description reads "url" is never adopted as a
	 * partner card, by any bridge door; a genuine pre-1.1.0 integration card still is.
	 *
	 * @covers \BuddyNext\Feed\PostService::adopt_legacy_link_cards
	 * @return void
	 */
	public function test_legacy_adoption_matches_the_url_key_not_text(): void {
		$doors = array(
			'refresh'  => static fn( string $u ) => IntegrationActivity::refresh( $u, 'job', array( 'title' => 'Real job' ) ),
			'withdraw' => static fn( string $u ) => IntegrationActivity::withdraw( $u, 'job' ),
			'restore'  => static fn( string $u ) => IntegrationActivity::restore( $u, 'job' ),
			'remove'   => static fn( string $u ) => IntegrationActivity::remove( $u, 'job' ),
			'rewrite'  => static fn( string $u ) => IntegrationActivity::rewrite( $u, 'job', 'Real job', $u . 'v2/', 'Real job' ),
		);
		foreach ( $doors as $door => $call ) {
			foreach ( array( 'title', 'description' ) as $field ) {
				$url = 'https://example.test/jobs/' . $door . '-' . $field . '/';
				$id  = ( new PostService() )->create(
					$this->member,
					array(
						'type'      => 'link',
						'content'   => 'Apply here: send your CV to me',
						'link_url'  => $url,
						'link_meta' => array( $field => 'url' ),
					)
				);
				$this->assertIsInt( $id );
				$call( $url );
				$row = $GLOBALS['wpdb']->get_row( $GLOBALS['wpdb']->prepare( "SELECT type, status FROM {$GLOBALS['wpdb']->prefix}bn_posts WHERE id = %d", $id ), ARRAY_A );
				$this->assertSame( 'link', $row['type'], $door . ' adopted a member card by its ' . $field );
				$this->assertSame( 'published', $row['status'], $door . ' changed a member card by its ' . $field );
			}
		}

		// A genuine old card: written by an integration with url equal to its link.
		$old_url = 'https://example.test/jobs/legacy/';
		$GLOBALS['wpdb']->insert(
			$GLOBALS['wpdb']->prefix . 'bn_posts',
			array(
				'user_id'    => $this->member,
				'type'       => 'link',
				'content'    => 'posted a job',
				'link_url'   => $old_url,
				'link_meta'  => wp_json_encode( array( 'url' => $old_url, 'title' => 'Legacy job' ) ),
				'status'     => 'published',
				'privacy'    => 'public',
				'created_at' => current_time( 'mysql', true ),
				'updated_at' => current_time( 'mysql', true ),
			)
		);
		$legacy = (int) $GLOBALS['wpdb']->insert_id;
		$this->assertSame( 1, ( new PostService() )->adopt_legacy_link_cards( 'job', $old_url ) );
		$this->assertSame( 'job', $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT type FROM {$GLOBALS['wpdb']->prefix}bn_posts WHERE id = %d", $legacy ) ) );
	}
}
