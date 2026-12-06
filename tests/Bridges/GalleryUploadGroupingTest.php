<?php
/**
 * A WPMediaVerse gallery upload makes ONE photo post, in gallery order, public
 * files only; a late upload joins that post; the composer path is untouched.
 *
 * @package BuddyNext\Tests\Bridges
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Bridges;

use BuddyNext\Bridges\WPMediaVerseBridge;
use BuddyNext\Core\Installer;
use BuddyNext\Feed\PostService;

/**
 * @covers \BuddyNext\Bridges\WPMediaVerseBridge
 */
class GalleryUploadGroupingTest extends \WP_UnitTestCase {

	/** @var array<int,array<string,mixed>> Fake MediaVerse index: id => author, privacy, group, pos. */
	public static array $media = array();

	private WPMediaVerseBridge $bridge;
	private int $owner = 0;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->owner = self::factory()->user->create();
		self::$media = array();

		add_filter(
			'buddynext_media_service',
			static function ( $service, string $key ) {
				if ( 'media_repository' !== $key ) {
					return $service;
				}
				return new class() {
					public function exists( $id ): bool {
						return isset( GalleryUploadGroupingTest::$media[ (int) $id ] );
					}
					public function get_author( $id ): int {
						return (int) ( GalleryUploadGroupingTest::$media[ (int) $id ]['author'] ?? 0 );
					}
					public function get( $id, string $field = '' ) {
						return GalleryUploadGroupingTest::$media[ (int) $id ][ $field ] ?? '';
					}
					public function get_permalink( $id ): string {
						return home_url( '/media/' . (int) $id . '/' );
					}
					public function get_group_media_ids( string $group, string $status = 'publish' ): array {
						$ids = array_keys( array_filter( GalleryUploadGroupingTest::$media, static fn( $m ) => ( $m['media_group'] ?? '' ) === $group ) );
						usort( $ids, static fn( $a, $b ) => (int) GalleryUploadGroupingTest::$media[ $a ]['group_position'] <=> (int) GalleryUploadGroupingTest::$media[ $b ]['group_position'] );
						return $ids;
					}
				};
			},
			10,
			2
		);
		$this->bridge = new WPMediaVerseBridge();
	}

	private function upload( int $id, string $group, int $pos, string $privacy = 'public' ): void {
		self::$media[ $id ] = array(
			'author'         => $this->owner,
			'privacy'        => $privacy,
			'media_group'    => $group,
			'group_position' => $pos,
		);
	}

	/** @return int[] Posts carrying any of these media, de-duplicated. */
	private function posts_for( array $ids ): array {
		$svc = new PostService();
		$out = array();
		foreach ( $ids as $id ) {
			$out = array_merge( $out, $svc->ids_with_media( $id, 'published' ) );
		}
		return array_values( array_unique( $out ) );
	}

	/** The job each upload schedules, run the way Action Scheduler would. */
	private function run_jobs_for( array $ids ): void {
		foreach ( $ids as $id ) {
			$this->bridge->publish_media_activity( $id, $this->owner, 'photo' );
		}
	}

	public function test_three_grouped_uploads_make_one_post_in_gallery_order(): void {
		$this->upload( 9003, 'g1', 2 );
		$this->upload( 9001, 'g1', 0 );
		$this->upload( 9002, 'g1', 1 );
		$this->run_jobs_for( array( 9001, 9002, 9003 ) );

		$posts = $this->posts_for( array( 9001, 9002, 9003 ) );
		$this->assertCount( 1, $posts, 'old code: one post per file (3)' );
		$post = ( new PostService() )->get( $posts[0] );
		$this->assertSame( array( 9001, 9002, 9003 ), array_map( 'intval', $post['media_ids'] ) );
	}

	public function test_ungrouped_uploads_still_make_one_post_each(): void {
		foreach ( array( 9011, 9012, 9013 ) as $id ) {
			self::$media[ $id ] = array( 'author' => $this->owner, 'privacy' => 'public' );
		}
		$this->run_jobs_for( array( 9011, 9012, 9013 ) );
		$this->assertCount( 3, $this->posts_for( array( 9011, 9012, 9013 ) ) );
	}

	public function test_a_private_sibling_is_left_out(): void {
		$this->upload( 9021, 'g2', 0 );
		$this->upload( 9022, 'g2', 1, 'private' );
		$this->upload( 9023, 'g2', 2 );
		$this->run_jobs_for( array( 9021, 9022, 9023 ) );

		$posts = $this->posts_for( array( 9021, 9023 ) );
		$this->assertCount( 1, $posts );
		$this->assertSame( array( 9021, 9023 ), array_map( 'intval', ( new PostService() )->get( $posts[0] )['media_ids'] ) );
		$this->assertSame( array(), $this->posts_for( array( 9022 ) ) );
	}

	public function test_a_late_upload_is_appended_to_the_earlier_post(): void {
		$this->upload( 9031, 'g3', 0 );
		$this->upload( 9032, 'g3', 1 );
		$this->upload( 9033, 'g3', 2 );
		$this->run_jobs_for( array( 9031 ) );
		$first = $this->posts_for( array( 9031, 9032, 9033 ) );
		$this->assertCount( 1, $first );

		$this->upload( 9034, 'g3', 3 );
		// Long after the member's edit window: the system still finishes the upload.
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'bn_posts', array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ), array( 'id' => $first[0] ) );
		wp_cache_flush();
		$this->run_jobs_for( array( 9034 ) );

		$posts = $this->posts_for( array( 9031, 9034 ) );
		$this->assertSame( $first, $posts, 'no second post' );
		$this->assertSame( array( 9031, 9032, 9033, 9034 ), array_map( 'intval', ( new PostService() )->get( $first[0] )['media_ids'] ) );
	}

	public function test_back_to_back_jobs_make_one_post(): void {
		$this->upload( 9041, 'g4', 0 );
		$this->upload( 9042, 'g4', 1 );
		$this->bridge->publish_group_activity( 'g4', $this->owner );
		$this->bridge->publish_group_activity( 'g4', $this->owner );
		$this->bridge->publish_media_activity( 9042, $this->owner, 'photo' );
		$this->assertCount( 1, $this->posts_for( array( 9041, 9042 ) ) );
	}

	public function test_one_job_per_gallery_is_scheduled(): void {
		if ( ! function_exists( 'as_next_scheduled_action' ) ) {
			$this->markTestSkipped( 'Action Scheduler not loaded.' );
		}
		$this->upload( 9051, 'g5', 0 );
		$this->upload( 9052, 'g5', 1 );
		$this->bridge->on_media_uploaded( 9051, array( 'privacy' => 'public' ), $this->owner, 'photo' );
		$this->bridge->on_media_uploaded( 9052, array( 'privacy' => 'public' ), $this->owner, 'photo' );
		$pending = as_get_scheduled_actions( array( 'hook' => 'buddynext_mvs_group_activity', 'args' => array( 'g5', $this->owner ), 'status' => \ActionScheduler_Store::STATUS_PENDING ), 'ids' );
		$this->assertCount( 1, $pending );
		$this->assertFalse( as_next_scheduled_action( 'buddynext_mvs_media_activity', array( 9051, $this->owner, 'photo' ), 'buddynext' ) );
	}

	public function test_the_composer_multi_photo_path_is_untouched(): void {
		foreach ( array( 9061, 9062 ) as $id ) {
			self::$media[ $id ] = array( 'author' => $this->owner, 'privacy' => 'public' );
		}
		$id = ( new PostService() )->create( $this->owner, array( 'type' => 'photo', 'content' => 'two', 'media_ids' => array( 9061, 9062 ) ) );
		$this->assertIsInt( $id );
		$this->assertSame( array( $id ), $this->posts_for( array( 9061, 9062 ) ) );
	}

	public function test_photos_that_arrived_through_a_public_album_get_no_post(): void {
		$album = (int) wp_insert_post( array( 'post_type' => 'mvs_album', 'post_status' => 'publish', 'post_author' => $this->owner ) );
		add_filter(
			'buddynext_media_service',
			static function ( $service, string $key ) {
				return 'albums' === $key ? new class() {
					public function album_of( int $id ): int {
						return (int) ( GalleryUploadGroupingTest::$media[ $id ]['album'] ?? 0 );
					}
					public function get_privacy( int $id ): string {
						return 'public';
					}
				} : $service;
			},
			10,
			2
		);
		foreach ( array( 9071, 9072 ) as $id ) {
			self::$media[ $id ] = array( 'author' => $this->owner, 'privacy' => 'public', 'album' => $album );
		}
		self::$media[9073] = array( 'author' => $this->owner, 'privacy' => 'public' );
		$this->run_jobs_for( array( 9071, 9072, 9073 ) );
		$this->assertSame( array(), $this->posts_for( array( 9071, 9072 ) ), 'the album stands for them' );
		$this->assertCount( 1, $this->posts_for( array( 9073 ) ), 'a loose photo is unchanged' );
	}
}
