<?php
/**
 * Editing a post's media: add, remove, ownership and the type that follows.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Core\Installer;
use BuddyNext\Feed\PostService;

/**
 * PostService::update() takes media_ids as the post's full new media list. Media
 * id 100 belongs to $owner (fake repository via the media-boundary seam); every
 * other id resolves to no author, as the real repository answers a missing row.
 *
 * @covers \BuddyNext\Feed\PostService::update
 */
class PostEditMediaTest extends \WP_UnitTestCase {

	/**
	 * Service under test.
	 *
	 * @var PostService
	 */
	private PostService $service;

	/**
	 * Author who owns media 100.
	 *
	 * @var int
	 */
	private int $owner = 0;

	/**
	 * Another member.
	 *
	 * @var int
	 */
	private int $other = 0;

	/**
	 * Fresh schema, two members and a fake media repository.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Installer::run();
		update_option( 'buddynext_post_edit_window', 0 );

		$this->service = new PostService();
		$this->owner   = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->other   = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		$owner_id = $this->owner;
		add_filter(
			'buddynext_media_service',
			static function ( $service, string $key ) use ( $owner_id ) {
				if ( 'media_repository' !== $key ) {
					return $service;
				}
				return new class( $owner_id ) {
					/**
					 * Author of media id 100.
					 *
					 * @var int
					 */
					private $owner;

					/**
					 * @param int $owner Author of media id 100.
					 */
					public function __construct( int $owner ) {
						$this->owner = $owner;
					}

					/**
					 * Mirror MediaRepository::get_author(): 0 when the id resolves to nothing.
					 *
					 * @param int $media_id Media id.
					 * @return int
					 */
					public function get_author( $media_id ): int {
						return (int) $media_id >= 100 && (int) $media_id < 200 ? $this->owner : 0;
					}

					/**
					 * Mirror MediaRepository::get(): no stored fields here.
					 *
					 * @param int    $media_id Media id.
					 * @param string $key      Field.
					 * @return string
					 */
					public function get( $media_id, $key ): string {
						return '';
					}
				};
			},
			10,
			2
		);
	}

	/**
	 * Restore the edit window.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		remove_all_filters( 'buddynext_media_service' );
		delete_option( 'buddynext_post_edit_window' );
		parent::tear_down();
	}

	/**
	 * A text post by $user_id.
	 *
	 * @param int $user_id Author.
	 * @return int
	 */
	private function text_post( int $user_id ): int {
		wp_set_current_user( $user_id );
		return (int) $this->service->create( $user_id, array( 'type' => 'text', 'content' => 'Edit media test.' ) );
	}

	/**
	 * Raw row, bypassing the post cache.
	 *
	 * @param int $post_id Post id.
	 * @return array<string,mixed>
	 */
	private function row( int $post_id ): array {
		global $wpdb;
		return (array) $wpdb->get_row( $wpdb->prepare( "SELECT type, media_ids, privacy FROM {$wpdb->prefix}bn_posts WHERE id = %d", $post_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Adding a photo to a text post makes it a photo post and indexes the media.
	 *
	 * @return void
	 */
	public function test_adding_own_media_makes_a_text_post_a_photo_post(): void {
		global $wpdb;
		$post = $this->text_post( $this->owner );

		$this->assertTrue( $this->service->update( $post, $this->owner, array( 'media_ids' => array( 100 ) ) ) );

		$row = $this->row( $post );
		$this->assertSame( 'photo', $row['type'] );
		$this->assertSame( '[100]', $row['media_ids'] );
		$this->assertSame( '100', (string) $wpdb->get_var( $wpdb->prepare( "SELECT media_id FROM {$wpdb->prefix}bn_post_media WHERE post_id = %d", $post ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Removing the last photo makes it a text post again and clears the index.
	 *
	 * @return void
	 */
	public function test_removing_all_media_returns_the_post_to_text(): void {
		global $wpdb;
		$post = $this->text_post( $this->owner );
		$this->service->update( $post, $this->owner, array( 'media_ids' => array( 100 ) ) );

		$this->assertTrue( $this->service->update( $post, $this->owner, array( 'media_ids' => array() ) ) );

		$row = $this->row( $post );
		$this->assertSame( 'text', $row['type'] );
		$this->assertNull( $row['media_ids'] );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_post_media WHERE post_id = %d", $post ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Another member's media cannot be attached on edit, exactly as on create.
	 *
	 * @return void
	 */
	public function test_another_members_media_is_refused(): void {
		$post   = $this->text_post( $this->other );
		$result = $this->service->update( $post, $this->other, array( 'media_ids' => array( 100 ) ) );

		$this->assertWPError( $result );
		$this->assertSame( 'media_forbidden', $result->get_error_code() );
		$this->assertSame( 'text', $this->row( $post )['type'] );
	}

	/**
	 * A post cannot be edited down to nothing.
	 *
	 * @return void
	 */
	public function test_a_post_cannot_end_up_empty(): void {
		$post   = $this->text_post( $this->owner );
		$result = $this->service->update(
			$post,
			$this->owner,
			array(
				'content'   => '',
				'media_ids' => array(),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'empty_post', $result->get_error_code() );
	}

	/**
	 * Rescheduling with a privacy change keeps the privacy (the scheduled_at
	 * column used to take no format, shifting every later one: privacy saved '').
	 *
	 * @return void
	 */
	public function test_reschedule_and_privacy_in_one_edit_keeps_the_privacy(): void {
		wp_set_current_user( $this->owner );
		$post = (int) $this->service->create(
			$this->owner,
			array(
				'type'         => 'text',
				'content'      => 'Scheduled.',
				'scheduled_at' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);

		$this->assertTrue(
			$this->service->update(
				$post,
				$this->owner,
				array(
					'scheduled_at' => gmdate( 'Y-m-d H:i:s', time() + 2 * DAY_IN_SECONDS ),
					'privacy'      => 'followers',
				)
			)
		);
		$this->assertSame( 'followers', $this->row( $post )['privacy'] );
	}

	/**
	 * Both write paths hold the composer's cap, and one over it writes nothing.
	 *
	 * @return void
	 */
	public function test_more_media_than_the_cap_is_refused(): void {
		$post = $this->text_post( $this->owner );
		$five = array( 100, 101, 102, 103, 104 );

		$edit = $this->service->update( $post, $this->owner, array( 'media_ids' => $five ) );
		$this->assertSame( 'too_many_media', $edit->get_error_code() );
		$this->assertSame( 422, $edit->get_error_data()['status'] );
		$this->assertNull( $this->row( $post )['media_ids'] );

		$created = $this->service->create(
			$this->owner,
			array(
				'type'      => 'photo',
				'media_ids' => $five,
			)
		);
		$this->assertSame( 'too_many_media', $created->get_error_code() );

		$this->assertTrue( $this->service->update( $post, $this->owner, array( 'media_ids' => array( 100, 101, 102, 103 ) ) ) );
	}

	/**
	 * A site can raise the cap through one filter, and the server check, the
	 * composer and the edit form all read it (Zoho #42456).
	 *
	 * @return void
	 */
	public function test_the_cap_follows_the_filter(): void {
		$this->assertSame( 4, \BuddyNext\Feed\PostService::max_media_per_post(), 'default' );

		$six = static fn() => 6;
		add_filter( 'buddynext_max_media_per_post', $six );
		$post = $this->text_post( $this->owner );

		$this->assertSame( 6, \BuddyNext\Feed\PostService::max_media_per_post() );
		$this->assertTrue( $this->service->update( $post, $this->owner, array( 'media_ids' => array( 100, 101, 102, 103, 104, 105 ) ) ) );
		$seven = $this->service->update( $post, $this->owner, array( 'media_ids' => array( 100, 101, 102, 103, 104, 105, 106 ) ) );
		$this->assertSame( 'too_many_media', $seven->get_error_code() );
		$this->assertStringContainsString( '6', $seven->get_error_message() );
		remove_filter( 'buddynext_max_media_per_post', $six );

		add_filter( 'buddynext_max_media_per_post', '__return_zero' );
		$this->assertSame( 1, \BuddyNext\Feed\PostService::max_media_per_post(), 'never below one' );
		remove_filter( 'buddynext_max_media_per_post', '__return_zero' );
	}

	/**
	 * An older post over the cap stays editable: it may lose files on request, never gain one.
	 *
	 * @return void
	 */
	public function test_post_already_over_the_cap_stays_editable(): void {
		global $wpdb;
		$post = $this->text_post( $this->owner );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $wpdb->prefix . 'bn_posts', array( 'type' => 'photo', 'media_ids' => '[100,101,102,103,104,105]' ), array( 'id' => $post ) );
		wp_cache_flush();

		$this->assertTrue( $this->service->update( $post, $this->owner, array( 'content' => 'New caption' ) ) );
		$this->assertSame( array( 100, 101, 102, 103, 104, 105 ), json_decode( $this->row( $post )['media_ids'] ), 'a caption edit keeps every file' );

		$this->assertTrue( $this->service->update( $post, $this->owner, array( 'media_ids' => array( 100, 101, 102, 103, 104 ) ) ) );
		$this->assertSame( array( 100, 101, 102, 103, 104 ), json_decode( $this->row( $post )['media_ids'] ) );

		$swap = $this->service->update( $post, $this->owner, array( 'media_ids' => array( 100, 101, 102, 103, 199 ) ) );
		$this->assertSame( 'too_many_media', $swap->get_error_code() );
	}

	/**
	 * With the media engine off a media_ids edit neither fails nor wipes the post's files.
	 *
	 * @return void
	 */
	public function test_engine_off_edit_leaves_media_alone(): void {
		global $wpdb;
		$post = $this->text_post( $this->owner );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $wpdb->prefix . 'bn_posts', array( 'type' => 'photo', 'media_ids' => '[100]' ), array( 'id' => $post ) );
		wp_cache_flush();

		remove_all_filters( 'buddynext_media_service' );
		add_filter( 'buddynext_media_service', '__return_null', 10, 2 );

		$this->assertTrue( $this->service->update( $post, $this->owner, array( 'content' => 'x', 'media_ids' => array( 1, 2, 3, 4, 5, 6 ) ) ) );
		$row = $this->row( $post );
		$this->assertSame( array( 100 ), json_decode( $row['media_ids'] ) );
		$this->assertSame( 'photo', $row['type'] );
	}
}
