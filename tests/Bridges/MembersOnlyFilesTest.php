<?php
/**
 * The files of a members-only post are as closed as the post.
 *
 * @package BuddyNext\Tests\Bridges
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Bridges;

use BuddyNext\Bridges\WPMediaVerseBridge;
use BuddyNext\Core\Installer;
use BuddyNext\Spaces\SpaceService;

/**
 * Who may open and list the files of a paid post.
 *
 * @covers \BuddyNext\Bridges\WPMediaVerseBridge::members_only_refuses_media
 * @covers \BuddyNext\Bridges\WPMediaVerseBridge::members_only_opens_media
 * @covers \BuddyNext\Bridges\WPMediaVerseBridge::media_privacy_for_post
 * @covers \BuddyNext\Feed\FeedService::space_media_rows
 */
class MembersOnlyFilesTest extends \WP_UnitTestCase {

	/** @var int */
	private $author = 0;

	/** @var int Has no access to paid posts. */
	private $reader = 0;

	/** @var int Has access to paid posts. */
	private $paid = 0;

	/** @var int */
	private $space = 0;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->author = self::factory()->user->create();
		$this->reader = self::factory()->user->create();
		$this->paid   = self::factory()->user->create();
		$this->space  = (int) ( new SpaceService() )->create(
			$this->author,
			array(
				'name' => 'Paid files',
				'slug' => 'paid-files',
				'type' => 'open',
			)
		);
		// What Pro answers: only a paying member.
		add_filter( 'buddynext_members_only_has_access', fn( $access, $viewer ): bool => (int) $viewer === $this->paid, 10, 2 );
	}

	/**
	 * Insert a photo post carrying a file.
	 *
	 * @param int $media_id     File.
	 * @param int $members_only Paywall flag.
	 * @return int Post id.
	 */
	private function post_with( int $media_id, int $members_only ): int {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'bn_posts',
			array(
				'user_id'      => $this->author,
				'space_id'     => $this->space,
				'type'         => 'photo',
				'content'      => 'A post with a file',
				'privacy'      => 'public',
				'status'       => 'published',
				'members_only' => $members_only,
				'media_ids'    => wp_json_encode( array( $media_id ) ),
			)
		);
		$post_id = (int) $wpdb->insert_id;
		$wpdb->insert( $wpdb->prefix . 'bn_post_media', array( 'post_id' => $post_id, 'media_id' => $media_id ) );
		return $post_id;
	}

	public function test_a_paid_file_opens_for_those_with_access_only(): void {
		$this->post_with( 9101, 1 );
		$bridge = new WPMediaVerseBridge();

		$this->assertTrue( $bridge->members_only_refuses_media( false, 9101, 0 ), 'a visitor' );
		$this->assertTrue( $bridge->members_only_refuses_media( false, 9101, $this->reader ), 'a member without access' );
		$this->assertFalse( $bridge->members_only_refuses_media( false, 9101, $this->paid ), 'a member with access' );
		$this->assertFalse( $bridge->members_only_refuses_media( false, 9101, $this->author ), 'the author' );
		$this->assertTrue( $bridge->members_only_refuses_media( true, 9101, $this->paid ), 'an earlier refusal stands' );
		$this->assertFalse( $bridge->members_only_refuses_media( false, 9101, $this->reader, array( 'is_media' => false ) ), 'an album that shares the number' );
	}

	public function test_an_ordinary_file_and_one_also_shared_openly_stay_open(): void {
		$this->post_with( 9102, 0 );
		$this->post_with( 9103, 1 );
		$this->post_with( 9103, 0 );
		$bridge = new WPMediaVerseBridge();

		$this->assertFalse( $bridge->members_only_refuses_media( false, 9102, $this->reader ) );
		$this->assertFalse( $bridge->members_only_refuses_media( false, 9103, $this->reader ) );
		$this->assertFalse( $bridge->members_only_refuses_media( false, 9199, $this->reader ), 'a file no post carries' );
	}

	public function test_the_file_of_a_paid_post_is_stored_where_no_general_list_shows_it(): void {
		$this->assertSame( 'public', WPMediaVerseBridge::media_privacy_for_post( 'public', 0, $this->author ) );
		$this->assertSame( 'custom', WPMediaVerseBridge::media_privacy_for_post( 'public', 0, $this->author, true ) );
		$this->assertSame( 'custom', WPMediaVerseBridge::media_privacy_for_post( 'space_members', 0, $this->author, true ), 'nor does a narrower list' );
		$this->assertSame( 'custom', WPMediaVerseBridge::media_privacy_for_post( 'public', $this->space, $this->author, true ), 'an open space' );
		$this->assertSame( 'private', WPMediaVerseBridge::media_privacy_for_post( 'private', 0, $this->author, true ), 'only me stays only me' );
	}

	public function test_the_stored_level_opens_for_those_who_may_read_the_post(): void {
		$paid_post = $this->post_with( 9106, 1 );
		$this->post_with( 9107, 0 );
		$bridge = new WPMediaVerseBridge();

		$this->assertTrue( $bridge->members_only_opens_media( null, 9106, $this->paid, 'custom' ) );
		$this->assertNull( $bridge->members_only_opens_media( null, 9106, $this->reader, 'custom' ) );
		$this->assertNull( $bridge->members_only_opens_media( null, 9106, 0, 'custom' ) );
		$this->assertNull( $bridge->members_only_opens_media( null, 9107, $this->paid, 'custom' ), 'specific people on an ordinary post stay specific people' );
		$this->assertNull( $bridge->members_only_opens_media( null, 9106, $this->paid, 'private' ), 'only me stays only me' );

		// Also shared in an open post: open to its readers, as the refusal check says.
		$this->post_with( 9106, 0 );
		$this->assertTrue( $bridge->members_only_opens_media( null, 9106, $this->reader, 'custom' ) );

		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'bn_posts', array( 'status' => 'removed' ), array( 'user_id' => $this->author ) );
		wp_cache_flush();
		$this->assertNull( $bridge->members_only_opens_media( null, 9106, $this->paid, 'custom' ), "a removed post opens nothing ($paid_post)" );
	}

	public function test_the_space_media_tab_leaves_paid_posts_out(): void {
		$paid_post = $this->post_with( 9104, 1 );
		$open_post = $this->post_with( 9105, 0 );
		$feed      = buddynext_service( 'feed' );

		foreach ( array( 0, $this->reader ) as $viewer ) {
			$this->assertSame( array( $open_post ), array_column( $feed->space_media_rows( $this->space, $viewer ), 'post_id' ) );
			$this->assertSame( 1, $feed->space_media_post_count( $this->space, $viewer ) );
		}
		foreach ( array( $this->paid, $this->author ) as $viewer ) {
			$this->assertEqualsCanonicalizing( array( $open_post, $paid_post ), array_column( $feed->space_media_rows( $this->space, $viewer ), 'post_id' ) );
			$this->assertSame( 2, $feed->space_media_post_count( $this->space, $viewer ) );
		}
	}
}
