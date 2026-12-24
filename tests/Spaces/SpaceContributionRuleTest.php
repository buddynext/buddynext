<?php
/**
 * One rule for putting something into a Space: a post, a photo, an album, a file.
 *
 * @package BuddyNext\Tests\Spaces
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Spaces;

use BuddyNext\Core\Installer;
use BuddyNext\Media\Galleries;
use BuddyNext\Spaces\SpaceMemberService;
use BuddyNext\Spaces\SpacePostGuard;
use BuddyNext\Spaces\SpaceService;

/**
 * Who may contribute to a Space.
 */
class SpaceContributionRuleTest extends \WP_UnitTestCase {

	private int $owner;

	private int $member;

	private int $space_id;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->owner  = self::factory()->user->create();
		$this->member = self::factory()->user->create();

		$this->space_id = (int) ( new SpaceService() )->create(
			$this->owner,
			array(
				'name' => 'Contribution rule',
				'slug' => 'contrib-' . wp_rand( 1000, 9999 ),
				'type' => 'open',
			)
		);
		( new SpaceMemberService() )->join( $this->space_id, $this->member );
	}

	public function test_the_media_drive_closes_to_a_member_who_may_no_longer_read_the_space(): void {
		$member = $this->member;
		$bridge = new \BuddyNext\Bridges\WPMediaVerseBridge();
		$level  = fn( int $user_id ): string => $bridge->space_drive_access( 'none', 'space', $this->space_id, $user_id );
		$this->assertSame( 'write', $level( $member ) );

		$ended = static fn( $can, $space_id, $user_id ) => $user_id === $member ? false : $can;
		add_filter( 'buddynext_can_view_space_content', $ended, 10, 3 );
		$this->assertSame( 'none', $level( $member ), 'on the roster, but the content is closed' );
		$this->assertSame( 'own', $level( $this->owner ) );

		remove_filter( 'buddynext_can_view_space_content', $ended, 10 );
		$this->assertSame( 'write', $level( $member ), 'and open again after renewal' );
	}

	public function test_a_member_contributes_where_members_may_post(): void {
		$this->assertTrue( SpacePostGuard::can_contribute( $this->space_id, $this->member ) );
		$this->assertTrue( Galleries::can_create_space_album( $this->space_id, $this->member ) );
	}

	public function test_an_owner_only_space_is_closed_to_member_albums_and_uploads(): void {
		update_space_meta( $this->space_id, 'who_can_post', 'owner' );
		wp_cache_flush();

		$this->assertFalse( SpacePostGuard::can_contribute( $this->space_id, $this->member ), 'the media drive follows who can post' );
		$this->assertFalse( Galleries::can_create_space_album( $this->space_id, $this->member ) );
		$this->assertTrue( SpacePostGuard::can_contribute( $this->space_id, $this->owner ), 'the owner still may' );
	}

	public function test_an_archived_space_is_read_only_for_everyone_including_the_owner(): void {
		( new SpaceService() )->archive( $this->space_id, $this->owner );
		wp_cache_flush();

		$this->assertFalse( SpacePostGuard::can_contribute( $this->space_id, $this->member ) );
		$this->assertFalse( SpacePostGuard::can_contribute( $this->space_id, $this->owner ) );
		$this->assertFalse( Galleries::can_create_space_album( $this->space_id, $this->owner ) );
	}

	public function test_a_suspended_member_contributes_nothing(): void {
		buddynext_service( 'moderation' )->suspend( $this->member, 'test', 7 );
		wp_cache_flush();

		$this->assertFalse( SpacePostGuard::can_contribute( $this->space_id, $this->member ), 'suspension closes every contribution' );
		$this->assertFalse( Galleries::can_create_space_album( $this->space_id, $this->member ) );
		$this->assertSame(
			'read',
			( new \BuddyNext\Bridges\WPMediaVerseBridge() )->space_drive_access( 'write', 'space', $this->space_id, $this->member ),
			'the space drive is read-only for a suspended member, so Upload / Link / New folder hide'
		);
	}

	public function test_a_suspended_members_upload_is_refused_over_rest(): void {
		if ( ! post_type_exists( 'mvs_album' ) ) {
			register_post_type( 'mvs_album', array( 'public' => true ) );
		}
		$album = (int) wp_insert_post(
			array(
				'post_type'   => 'mvs_album',
				'post_status' => 'publish',
				'post_title'  => 'Space album',
				'post_author' => $this->owner,
			)
		);
		update_post_meta( $album, Galleries::SPACE_META, $this->space_id );
		buddynext_service( 'moderation' )->suspend( $this->member, 'test', 7 );
		wp_set_current_user( $this->member );
		wp_cache_flush();

		$request = new \WP_REST_Request( 'POST', "/buddynext/v1/me/albums/{$album}/items" );
		$request->set_body_params( array( 'media_ids' => array( 1 ) ) );
		$this->assertSame( 403, rest_do_request( $request )->get_status() );
	}

	public function test_a_suspension_does_not_move_an_article_already_in_the_space(): void {
		$post = self::factory()->post->create_and_get( array( 'post_author' => $this->member ) );
		update_post_meta( $post->ID, \BuddyNext\Feed\BlogPostListener::SPACE_META, $this->space_id );
		buddynext_service( 'moderation' )->suspend( $this->member, 'test', 7 );
		wp_cache_flush();

		$space_for = new \ReflectionMethod( \BuddyNext\Feed\BlogPostListener::class, 'space_for' );
		$this->assertSame( $this->space_id, $space_for->invoke( null, $post ) );
	}

	/** space_for() on an article already linked to this space. */
	private function stored_space_for_article( callable $before ): int {
		$post = self::factory()->post->create_and_get( array( 'post_author' => $this->member ) );
		update_post_meta( $post->ID, \BuddyNext\Feed\BlogPostListener::SPACE_META, $this->space_id );
		$before();
		wp_cache_flush();
		$space_for = new \ReflectionMethod( \BuddyNext\Feed\BlogPostListener::class, 'space_for' );
		return (int) $space_for->invoke( null, $post );
	}

	public function test_a_suspended_and_banned_authors_article_leaves_the_space(): void {
		$this->assertSame(
			0,
			$this->stored_space_for_article(
				function (): void {
					buddynext_service( 'moderation' )->suspend( $this->member, 'test', 7 );
					( new SpaceMemberService() )->ban_from_space( $this->space_id, $this->member, $this->owner );
				}
			),
			'a suspension must not shield a ban'
		);
	}

	public function test_a_suspended_authors_article_in_an_archived_space_follows_the_same_rule(): void {
		$archive = function (): void {
			( new SpaceService() )->archive( $this->space_id, $this->owner );
		};
		$not_suspended = $this->stored_space_for_article( $archive );
		( new SpaceService() )->unarchive( $this->space_id, $this->owner );
		$suspended = $this->stored_space_for_article(
			function () use ( $archive ): void {
				buddynext_service( 'moderation' )->suspend( $this->member, 'test', 7 );
				$archive();
			}
		);
		$this->assertSame( 0, $not_suspended );
		$this->assertSame( $not_suspended, $suspended, 'suspended or not, an archived space gives the same answer' );
	}
}
