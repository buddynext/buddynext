<?php
/**
 * A media comment notifies the owner once, whether or not the photo has a feed
 * card yet, and the card created later carries the comment (card 10344509261).
 *
 * @package BuddyNext\Tests\Bridges
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Bridges;

use BuddyNext\Bridges\WPMediaVerseBridge;
use BuddyNext\Core\Installer;

/**
 * @covers \BuddyNext\Bridges\WPMediaVerseBridge
 */
class MediaCommentNotificationTest extends \WP_UnitTestCase {

	private const MEDIA = 1501;

	private WPMediaVerseBridge $bridge;
	private int $owner     = 0;
	private int $commenter = 0;

	/** @var array<int,array{id:int}> Comments the fake comment service returns. */
	private static array $comments = array();

	/** Privacy the fake repository reports for the media. */
	public static string $privacy = 'public';

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->owner     = self::factory()->user->create();
		$this->commenter = self::factory()->user->create();
		self::$comments  = array();
		self::$privacy   = 'public';

		$owner = $this->owner;
		add_filter(
			'buddynext_media_service',
			static function ( $service, string $key ) use ( $owner ) {
				if ( 'media_repository' === $key ) {
					return new class( $owner ) {
						public function __construct( private int $owner ) {}
						public function get_author( $media_id ): int {
							return $this->owner;
						}
						public function get( $media_id, string $field = '' ) {
							if ( 'privacy' === $field ) {
								return MediaCommentNotificationTest::$privacy;
							}
							return 'post_author' === $field ? $this->owner : null;
						}
						public function get_permalink( $media_id ): string {
							return home_url( '/media/' . (int) $media_id . '/' );
						}
					};
				}
				if ( 'privacy' === $key ) {
					return null; // The fake media is no real MediaVerse item, so a loaded MediaVerse would hide it from its owner.
				}
				if ( 'comments' === $key ) {
					return new class() {
						public function get_for_media( int $media_id, int $per_page = 20, int $page = 1 ): array {
							return array( 'comments' => MediaCommentNotificationTest::comments(), 'total' => count( MediaCommentNotificationTest::comments() ) );
						}
					};
				}
				return $service;
			},
			10,
			2
		);

		// The plugin's own bridge is already hooked; this instance only makes the
		// direct calls (the Action Scheduler job), so it is not hooked a second time.
		$this->bridge = new WPMediaVerseBridge();
	}

	/**
	 * @return array<int,array{id:int}>
	 */
	public static function comments(): array {
		return self::$comments;
	}

	private function comment( string $text ): int {
		$id               = (int) wp_insert_comment(
			array(
				'comment_post_ID'  => 0,
				'user_id'          => $this->commenter,
				'comment_content'  => $text,
				'comment_type'     => 'mvs_comment',
				'comment_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - 60 ),
				'comment_approved' => 1,
			)
		);
		self::$comments[] = array( 'id' => $id );
		do_action( 'mvs_comment_created', self::MEDIA, $this->commenter, $id, $text, 'lightbox' );
		return $id;
	}

	private function bell( string $type ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(group_count),0) FROM {$wpdb->prefix}bn_notifications WHERE recipient_id = %d AND type = %s", $this->owner, $type ) );
	}

	public function test_comment_before_the_card_notifies_and_is_carried_onto_it(): void {
		global $wpdb;
		$this->comment( 'Lovely light' );
		$this->assertSame( 1, $this->bell( 'bn.media_commented' ), 'the owner hears about a comment on a photo with no card yet' );

		// The Action Scheduler job creates the card two minutes after the upload.
		$this->bridge->publish_media_activity( self::MEDIA, $this->owner, 'photo' );
		$card = (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->prefix}bn_post_media WHERE media_id = %d", self::MEDIA ) );
		$this->assertGreaterThan( 0, $card );
		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_comments WHERE object_type = 'post' AND object_id = %d AND media_id = %d", $card, self::MEDIA ) ), 'the earlier comment is on the card' );
		$this->assertSame( 0, $this->bell( 'bn.post_commented' ), 'the copy on the card notifies nobody' );
		$this->assertSame( 1, $this->bell( 'bn.media_commented' ), 'still exactly one notification' );
	}

	public function test_a_photo_made_private_before_the_job_gets_no_card(): void {
		global $wpdb;
		self::$privacy = 'private';
		$this->bridge->publish_media_activity( self::MEDIA, $this->owner, 'photo' );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_post_media WHERE media_id = %d", self::MEDIA ) ), 'no public card, so the file is never widened' );
	}

	public function test_comment_after_the_card_notifies_once(): void {
		$this->bridge->publish_media_activity( self::MEDIA, $this->owner, 'photo' );
		$this->comment( 'Second look' );
		$this->assertSame( 1, $this->bell( 'bn.media_commented' ) );
		$this->assertSame( 0, $this->bell( 'bn.post_commented' ), 'mirroring onto the card does not notify again' );
	}

	/**
	 * Deleting, trashing or spamming the MediaVerse comment withdraws its copy on the card.
	 *
	 * @return void
	 */
	public function test_removing_the_lightbox_comment_withdraws_its_copy(): void {
		global $wpdb;
		$this->bridge->publish_media_activity( self::MEDIA, $this->owner, 'photo' );
		$live = static function ( string $text ) use ( $wpdb ): int {
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_comments WHERE media_id = %d AND content = %s AND is_deleted = 0", self::MEDIA, $text ) );
		};

		foreach ( array( 'deleted' => 'Gone soon', 'trashed' => 'Trash me', 'spammed' => 'Spam me' ) as $how => $text ) {
			$id = $this->comment( $text );
			add_comment_meta( $id, 'mvs_media_id', self::MEDIA );
			$this->assertSame( 1, $live( $text ), "the copy of '$text' is on the card" );

			if ( 'deleted' === $how ) {
				wp_delete_comment( $id, true ); // MediaVerse's own delete.
			} elseif ( 'trashed' === $how ) {
				wp_trash_comment( $id );
			} else {
				wp_spam_comment( $id );
			}
			$this->assertSame( 0, $live( $text ), "a $how comment leaves no copy" );
		}

		// A comment with no MediaVerse meta (any other site comment) is left alone.
		$keep = $this->comment( 'Not from MediaVerse' );
		wp_delete_comment( $keep, true );
		$this->assertSame( 1, $live( 'Not from MediaVerse' ) );
	}

	/**
	 * The owner's bell rows for media comments, as the bell lists them.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function media_bell(): array {
		$items = ( new \BuddyNext\Notifications\NotificationService() )->list_for_user( $this->owner, null, 50 )['items'];
		return array_values( array_filter( $items, static fn( $i ) => 'bn.media_commented' === $i['type'] ) );
	}

	/**
	 * A removed media comment leaves the owner's bell, and a restored one comes back
	 * (card 10613170098). Two people: removing one keeps the row for the other.
	 *
	 * @return void
	 */
	public function test_removed_comment_leaves_the_bell_and_a_restored_one_returns(): void {
		// MediaVerse's rule, as WPMediaVerse\Social\CommentService applies it: a comment
		// query that does not name mvs_comment never returns one.
		add_action(
			'pre_get_comments',
			static function ( \WP_Comment_Query $query ): void {
				if ( 'mvs_comment' !== ( $query->query_vars['type'] ?? '' ) ) {
					$query->query_vars['type__not_in'] = array_merge( (array) ( $query->query_vars['type__not_in'] ?? array() ), array( 'mvs_comment' ) );
				}
			}
		);
		$first  = $this->comment( 'First word' );
		$second = self::factory()->user->create();
		$this->commenter = $second;
		$other  = $this->comment( 'Second word' );
		$service = new \BuddyNext\Notifications\NotificationService();

		$bell = $this->media_bell();
		$this->assertCount( 1, $bell, 'one merged row' );
		$this->assertSame( 2, (int) $bell[0]['group_count'] );

		add_comment_meta( $first, 'mvs_media_id', self::MEDIA );
		add_comment_meta( $other, 'mvs_media_id', self::MEDIA );
		$this->assertSame( 1, $service->unread_count( $this->owner ), 'one unread row, counted (and cached)' );

		wp_trash_comment( $other );
		$bell = $this->media_bell();
		$this->assertCount( 1, $bell, 'the row stays for the comment still there' );
		$this->assertSame( 1, (int) $bell[0]['group_count'], 'it counts only the live comment' );

		wp_delete_comment( $first, true );
		$this->assertSame( array(), $this->media_bell(), 'no live comment: no row' );
		$this->assertSame( 0, $service->unread_count( $this->owner ), 'the badge agrees with the list' );

		wp_untrash_comment( $other );
		$this->assertSame( 1, $service->unread_count( $this->owner ), 'the badge counts the restored row at once' );
		$bell = $this->media_bell();
		$this->assertCount( 1, $bell, 'a restored comment brings the row back' );
		$this->assertSame( $second, (int) $bell[0]['sender_id'] );
	}

	public function test_own_comment_and_blocked_commenter_notify_nobody(): void {
		buddynext_service( 'blocks' )->block( $this->owner, $this->commenter );
		$this->comment( 'Blocked' );
		$this->assertSame( 0, $this->bell( 'bn.media_commented' ) );
	}

	public function test_media_notification_opens_the_post_or_the_media_page(): void {
		$this->assertStringContainsString( 'bn_media=' . self::MEDIA, (string) apply_filters( 'buddynext_media_notification_url', '', self::MEDIA ), 'no card yet: the item on the Media tab' );
		$this->bridge->publish_media_activity( self::MEDIA, $this->owner, 'photo' );
		$this->assertStringContainsString( '/p/', (string) apply_filters( 'buddynext_media_notification_url', '', self::MEDIA ), 'with a card: the post' );
	}

	/**
	 * MediaVerse's own notice about a photo (a reaction) opens the post too, not its
	 * /media/ page (card 10630379077). A notice about something else keeps its link.
	 *
	 * @return void
	 */
	public function test_a_mediaverse_notice_about_a_photo_opens_the_post(): void {
		$this->bridge->publish_media_activity( self::MEDIA, $this->owner, 'photo' );
		$link = home_url( '/media/slug/' );
		$open = static fn( string $type, string $context ): string => (string) apply_filters(
			'buddynext_notification_url',
			$link,
			$type,
			0,
			self::MEDIA,
			array(
				'url'     => $link,
				'context' => array(
					'type' => $context,
					'id'   => self::MEDIA,
				),
			),
			0
		);
		$this->assertStringContainsString( '/p/', $open( 'mediaverse.media_reaction', 'media' ) );
		$this->assertSame( $link, $open( 'mediaverse.battle_result', 'battle' ) );
		$this->assertSame( $link, $open( 'listora.review_reply', 'media' ) );
	}

	/**
	 * A media item with no post opens on its owner's Media tab with the item open,
	 * from the notification and from its /media/ link alike. With the Media tab
	 * switched off (a 404) both go to the Explore feed instead.
	 *
	 * @return void
	 */
	public function test_media_without_a_post_opens_on_the_media_tab_and_never_a_switched_off_one(): void {
		$item = add_query_arg( 'bn_media', self::MEDIA, trailingslashit( \BuddyNext\Core\PageRouter::profile_url( $this->owner ) ) . 'media/' );
		$this->assertSame( $item, apply_filters( 'buddynext_media_notification_url', '', self::MEDIA ), 'notification: the item on the tab' );
		$this->assertSame( $item, $this->bridge->redirect_single_media( '', self::MEDIA, 'slug' ), '/media/ link: the item on the tab' );

		$explore = self::factory()->post->create( array( 'post_type' => 'page' ) );
		update_option( 'mvs_page_explore', $explore );
		update_option( 'buddynext_integration_media_nav', '0' );
		$this->assertSame( get_permalink( $explore ), apply_filters( 'buddynext_media_notification_url', '', self::MEDIA ), 'tab off: notification goes to Explore' );
		$this->assertSame( get_permalink( $explore ), $this->bridge->redirect_single_media( '', self::MEDIA, 'slug' ), 'tab off: /media/ link goes to Explore' );
	}

	/**
	 * The owner chose "Open a dedicated media page": the notification opens it too
	 * (card 10515576377).
	 *
	 * @return void
	 */
	public function test_media_notification_follows_the_dedicated_media_page_setting(): void {
		$this->bridge->publish_media_activity( self::MEDIA, $this->owner, 'photo' );
		update_option( 'buddynext_media_single_pages', 'dedicated' );
		$this->assertSame( home_url( '/media/' . self::MEDIA . '/' ), apply_filters( 'buddynext_media_notification_url', '', self::MEDIA ) );
	}

	/**
	 * The media card of a video upload (found by its /media/ link, not the photo index).
	 *
	 * @return int
	 */
	private function video_card(): int {
		return ( new \BuddyNext\Feed\PostService() )->get_id_by_link( 'media', home_url( '/media/' . self::MEDIA . '/' ) );
	}

	private function comments_on( int $post_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_comments WHERE object_type = 'post' AND object_id = %d AND is_deleted = 0", $post_id ) );
	}

	private function comment_count( int $post_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT comment_count FROM {$wpdb->prefix}bn_posts WHERE id = %d", $post_id ) );
	}

	/**
	 * A comment on a video reaches the media card the redirect and the
	 * notification send the member to, once (card 10515576377).
	 *
	 * @return void
	 */
	public function test_a_video_comment_reaches_its_media_card_once(): void {
		$this->bridge->publish_media_activity( self::MEDIA, $this->owner, 'video' );
		$card = $this->video_card();
		$this->assertGreaterThan( 0, $card, 'the video got a media card' );

		$id = $this->comment( 'Great clip' );
		$this->assertSame( 1, $this->comments_on( $card ), 'the comment is on the card' );
		$this->assertSame( 1, $this->comment_count( $card ) );

		do_action( 'mvs_comment_created', self::MEDIA, $this->commenter, $id, 'Great clip', 'lightbox' );
		$this->assertSame( 1, $this->comments_on( $card ), 'a repeat fire adds nothing' );
		$this->assertSame( 1, $this->comment_count( $card ) );
		$this->assertSame( 0, $this->bell( 'bn.post_commented' ), 'the copy notifies nobody' );
	}

	public function test_comment_before_the_video_card_is_carried_onto_it(): void {
		$this->comment( 'Early word' );
		$this->bridge->publish_media_activity( self::MEDIA, $this->owner, 'audio' );
		$this->assertSame( 1, $this->comments_on( $this->video_card() ) );
	}

	/**
	 * A video card made before 1.3.0 never got its comments. The next comment
	 * brings the earlier ones with it, without a background job.
	 *
	 * @return void
	 */
	public function test_an_older_video_card_heals_on_the_next_comment(): void {
		// The old card: published without carrying the comments over.
		\BuddyNext\Feed\IntegrationActivity::publish( $this->owner, 'shared a video', home_url( '/media/' . self::MEDIA . '/' ), '', 'media', '', 0, array( 'media_id' => self::MEDIA ) );
		$card = $this->video_card();
		// A comment written while the old code dropped it.
		$old              = (int) wp_insert_comment(
			array(
				'user_id'          => $this->commenter,
				'comment_content'  => 'Lost comment',
				'comment_approved' => 1,
			)
		);
		self::$comments[] = array( 'id' => $old );
		$this->assertSame( 0, $this->comments_on( $card ) );

		$this->comment( 'New comment' );
		$this->assertSame( 2, $this->comments_on( $card ), 'the earlier comment came with the new one' );
		$this->assertSame( 2, $this->comment_count( $card ) );
	}
}
