<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Member visibility matrix: content, writes and notifications (1.3.1).
 *
 * One rule decides whether member A is hidden from viewer V on a read: a block
 * either way, or A's hide-posts suspension or shadow ban; never for A themself or
 * for site staff, and a plain suspension changes nothing. Every surface asks it
 * through the three PrivacyService helpers, so the first row proves the three
 * agree on every cell before any surface relies on them.
 *
 * @package BuddyNext\Tests\Privacy
 * @since 1.3.1
 */

declare(strict_types=1);

namespace BuddyNext\Tests\Privacy;

use BuddyNext\Moderation\ModerationService;
use BuddyNext\SocialGraph\PrivacyService;
use WP_UnitTestCase;

/**
 * Table-driven: states of author A to viewer V, by viewer.
 */
class MemberVisibilityContentMatrixTest extends WP_UnitTestCase {

	private const STATES  = array( 'none', 'viewer_blocks_author', 'author_blocks_viewer', 'plain_suspension', 'hide_posts', 'shadow_ban' );
	private const VIEWERS = array( 'viewer', 'guest', 'author', 'moderator', 'administrator' );

	/**
	 * A member holding a community role.
	 *
	 * @param string $role Community role.
	 * @return int
	 */
	private function member( string $role = 'member' ): int {
		$id = self::factory()->user->create( array( 'role' => 'administrator' === $role ? 'administrator' : 'subscriber' ) );
		if ( 'administrator' !== $role ) {
			update_user_meta( $id, 'bn_community_role', $role );
		}
		update_user_meta( $id, 'bn_email_verified', '1' );
		return $id;
	}

	/**
	 * Put author A into one state towards viewer V.
	 *
	 * @param string $state  State name.
	 * @param int    $author Author A.
	 * @param int    $viewer Viewer V.
	 * @return void
	 */
	private function apply_state( string $state, int $author, int $viewer ): void {
		$blocks     = buddynext_service( 'blocks' );
		$moderation = new ModerationService();
		switch ( $state ) {
			case 'viewer_blocks_author':
				$this->assertTrue( $blocks->block( $viewer, $author ) );
				break;
			case 'author_blocks_viewer':
				$this->assertTrue( $blocks->block( $author, $viewer ) );
				break;
			case 'plain_suspension':
				$this->assertTrue( $moderation->suspend( $author, 'Spam links in comments.', 7, false ) );
				break;
			case 'hide_posts':
				$this->assertTrue( $moderation->suspend( $author, 'Repeated harassment.', 7, true ) );
				break;
			case 'shadow_ban':
				update_user_meta( $author, 'bn_shadow_banned', '1' );
				break;
		}
	}

	/**
	 * The read rule, written out once for the table.
	 *
	 * @param string $state  State name.
	 * @param string $viewer Viewer role in the table.
	 * @return bool
	 */
	private function expected_hidden( string $state, string $viewer ): bool {
		if ( in_array( $state, array( 'viewer_blocks_author', 'author_blocks_viewer' ), true ) ) {
			return 'viewer' === $viewer;
		}
		if ( in_array( $state, array( 'hide_posts', 'shadow_ban' ), true ) ) {
			return in_array( $viewer, array( 'viewer', 'guest' ), true );
		}
		return false;
	}

	/**
	 * Helper agreement: is_hidden_from(), both hidden_members_where() forms and
	 * hidden_member_ids() (with and without a candidate list) give the same answer
	 * on every cell; the viewer is never in their own hidden set; a plain
	 * suspension hides nothing.
	 *
	 * @return void
	 */
	public function test_helpers_agree_on_every_cell(): void {
		global $wpdb;

		/** @var PrivacyService $privacy */
		$privacy = buddynext_service( 'privacy' );
		$staff   = array(
			'moderator'     => $this->member( 'moderator' ),
			'administrator' => $this->member( 'administrator' ),
		);

		foreach ( self::STATES as $state ) {
			$author = $this->member();
			$viewer = $this->member();
			$this->apply_state( $state, $author, $viewer );

			foreach ( self::VIEWERS as $who ) {
				$viewer_id = match ( $who ) {
					'viewer' => $viewer,
					'guest'  => 0,
					'author' => $author,
					default  => $staff[ $who ],
				};
				$cell     = "{$state} / {$who}";
				$expected = $this->expected_hidden( $state, $who );

				$this->assertSame( $expected, $privacy->is_hidden_from( $author, $viewer_id ), "is_hidden_from: {$cell}" );

				$where = $privacy->hidden_members_where( "{$wpdb->users}.ID", $viewer_id );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$listed = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} WHERE {$wpdb->users}.ID = %d {$where}", $author ) );
				$this->assertSame( $expected ? 0 : 1, $listed, "hidden_members_where (NOT IN): {$cell}" );

				$bare = $privacy->hidden_members_where( 'u.ID', $viewer_id, true );
				$this->assertStringStartsNotWith( 'AND', ltrim( $bare ), "NOT EXISTS form is a bare predicate: {$cell}" );
				$bare = '' === $bare ? '1 = 1' : $bare;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$listed = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} u WHERE u.ID = %d AND {$bare}", $author ) );
				$this->assertSame( $expected ? 0 : 1, $listed, "hidden_members_where (NOT EXISTS): {$cell}" );

				$among = $privacy->hidden_member_ids( $viewer_id, array( $author, $viewer_id, $viewer ) );
				$this->assertSame( $expected, in_array( $author, $among, true ), "hidden_member_ids among: {$cell}" );
				$this->assertNotContains( $viewer_id, $among, "viewer never in their own set: {$cell}" );

				$site = $privacy->hidden_member_ids( $viewer_id );
				$this->assertSame( $expected, in_array( $author, $site, true ), "hidden_member_ids site set: {$cell}" );
				$this->assertNotContains( $viewer_id, $site, "viewer never in their own site set: {$cell}" );
			}
		}
	}

	/**
	 * Staff get an empty answer from every helper, whatever the site holds.
	 *
	 * @return void
	 */
	public function test_staff_get_empty_answers(): void {
		$privacy = buddynext_service( 'privacy' );
		$hidden  = $this->member();
		update_user_meta( $hidden, 'bn_shadow_banned', '1' );

		foreach ( array( $this->member( 'moderator' ), $this->member( 'administrator' ) ) as $staff ) {
			$this->assertSame( '', $privacy->hidden_members_where( 'user_id', $staff ) );
			$this->assertSame( '', $privacy->hidden_members_where( 'u.ID', $staff, true ) );
			$this->assertSame( array(), $privacy->hidden_member_ids( $staff ) );
			$this->assertSame( array(), $privacy->hidden_member_ids( $staff, array( $hidden ) ) );
		}
	}

	/**
	 * A suspension written in the same request is seen at once: the hide-posts
	 * memo is cleared by suspend() and unsuspend().
	 *
	 * @return void
	 */
	public function test_hide_posts_memo_follows_suspension_writes(): void {
		$privacy    = buddynext_service( 'privacy' );
		$moderation = new ModerationService();
		$author     = $this->member();
		$viewer     = $this->member();

		$this->assertFalse( $privacy->is_hidden_from( $author, $viewer ) );
		$moderation->suspend( $author, 'Repeated harassment.', 7, true );
		$this->assertTrue( $privacy->is_hidden_from( $author, $viewer ) );
		$moderation->unsuspend( $author );
		$this->assertFalse( $privacy->is_hidden_from( $author, $viewer ) );
	}

	/**
	 * ModerationService::hidden_author_ids() returns hide-posts and shadow-banned
	 * members, never a plain suspension, over a set or the whole site.
	 *
	 * @return void
	 */
	public function test_hidden_author_ids(): void {
		$moderation = new ModerationService();
		$plain      = $this->member();
		$hide       = $this->member();
		$shadow     = $this->member();
		$clean      = $this->member();
		$moderation->suspend( $plain, 'Spam links in comments.', 7, false );
		$moderation->suspend( $hide, 'Repeated harassment.', 7, true );
		update_user_meta( $shadow, 'bn_shadow_banned', '1' );

		$among = $moderation->hidden_author_ids( array( $plain, $hide, $shadow, $clean ) );
		sort( $among );
		$this->assertSame( array( $hide, $shadow ), $among );

		$site = $moderation->hidden_author_ids();
		$this->assertContains( $hide, $site );
		$this->assertContains( $shadow, $site );
		$this->assertNotContains( $plain, $site );
		$this->assertNotContains( $clean, $site );
		$this->assertSame( array(), $moderation->hidden_author_ids( array() ) );
	}

	/**
	 * The NOT EXISTS form and held_where() refuse a bare column that the inner
	 * tables also carry: `user_id` would bind to the subquery's own column and
	 * hide everyone, so the helpers fail closed and say why.
	 *
	 * @return void
	 */
	public function test_correlated_forms_need_a_qualified_column(): void {
		$this->setExpectedIncorrectUsage( 'BuddyNext\SocialGraph\PrivacyService::hidden_members_where' );
		$this->setExpectedIncorrectUsage( 'BuddyNext\Auth\ApprovalGuard::held_where' );

		$this->assertSame( '0 = 1', buddynext_service( 'privacy' )->hidden_members_where( 'user_id', $this->member(), true ) );
		$this->assertSame( '0 = 1', \BuddyNext\Auth\ApprovalGuard::held_where( 'user_id' ) );
	}

	/**
	 * held_where() keeps held members out and lets everyone else through.
	 *
	 * @return void
	 */
	public function test_held_where(): void {
		global $wpdb;
		$held = $this->member();
		$free = $this->member();
		update_user_meta( $held, \BuddyNext\Auth\ApprovalGuard::hold_meta_keys()[0], '1' );

		$where = \BuddyNext\Auth\ApprovalGuard::held_where( 'u.ID' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT u.ID FROM {$wpdb->users} u WHERE u.ID IN ( %d, %d ) AND {$where}", $held, $free ) ) );
		$this->assertSame( array( $free ), $ids );
	}

	/**
	 * BlockService::silenced_ids(): a block either way, or the recipient's own
	 * mute or restrict of the sender; the sender's mute of a recipient does not
	 * silence that recipient.
	 *
	 * @return void
	 */
	public function test_silenced_ids(): void {
		$blocks    = buddynext_service( 'blocks' );
		$sender    = $this->member();
		$blocked   = $this->member();
		$blocker   = $this->member();
		$muter     = $this->member();
		$restrict  = $this->member();
		$muted_by  = $this->member();
		$untouched = $this->member();
		$blocks->block( $sender, $blocked );
		$blocks->block( $blocker, $sender );
		$blocks->mute( $muter, $sender );
		$blocks->restrict( $restrict, $sender );
		$blocks->mute( $sender, $muted_by );

		$ids = $blocks->silenced_ids( $sender, array( $blocked, $blocker, $muter, $restrict, $muted_by, $untouched ) );
		sort( $ids );
		$expected = array( $blocked, $blocker, $muter, $restrict );
		sort( $expected );
		$this->assertSame( $expected, $ids );
	}

	/**
	 * Moderation notices are one list.
	 *
	 * @return void
	 */
	public function test_moderation_types_constant(): void {
		$types = \BuddyNext\Notifications\NotificationService::MODERATION_TYPES;
		foreach ( array( 'bn.strike_issued', 'bn.member_suspended', 'bn.user_warned', 'bn.new_report', 'bn.content_removed' ) as $type ) {
			$this->assertContains( $type, $types );
		}
		$this->assertNotContains( 'bn.reaction', $types );
	}
}
