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
		$this->setExpectedIncorrectUsage( 'BuddyNext\Moderation\ModerationService::hidden_authors_where' );
		$this->setExpectedIncorrectUsage( 'BuddyNext\Auth\ApprovalGuard::held_where' );

		$this->assertSame( '0 = 1', buddynext_service( 'privacy' )->hidden_members_where( 'user_id', $this->member(), true ) );
		$this->assertSame( '0 = 1', buddynext_service( 'moderation' )->hidden_authors_where( 'user_id', $this->member( 'moderator' ), true ), 'checked before the staff exemption' );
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
	/**
	 * Count a recipient's stored notification rows of a type.
	 *
	 * @param int    $recipient Recipient.
	 * @param string $type      Type.
	 * @return int
	 */
	private function stored( int $recipient, string $type ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_notifications WHERE recipient_id = %d AND type = %s", $recipient, $type ) );
	}

	/**
	 * Ids of the rows the bell lists for a member.
	 *
	 * @param int $user_id Recipient.
	 * @return array<int,array<string,mixed>>
	 */
	private function bell( int $user_id ): array {
		return buddynext_service( 'notifications' )->list_for_user( $user_id, null, 50 )['items'];
	}

	/**
	 * S:notif.create - a notice from a sender hidden from the recipient (block
	 * either way, mute by the recipient, hide-posts, shadow ban) is never stored;
	 * staff still get notices from hidden members.
	 *
	 * @return void
	 */
	public function test_notif_create(): void {
		$notifications = buddynext_service( 'notifications' );
		$recipient     = $this->member();
		$send          = fn( int $sender, int $to ): int => $notifications->create(
			array(
				'recipient_id' => $to,
				'sender_id'    => $sender,
				'type'         => 'bn.new_follower',
				'object_type'  => 'user',
				'object_id'    => $sender,
			)
		);

		foreach ( array( 'viewer_blocks_author', 'author_blocks_viewer', 'hide_posts', 'shadow_ban' ) as $state ) {
			$sender = $this->member();
			$this->apply_state( $state, $sender, $recipient );
			$this->assertSame( 0, $send( $sender, $recipient ), "S:notif.create {$state}" );
		}

		$muted = $this->member();
		buddynext_service( 'blocks' )->mute( $recipient, $muted );
		$this->assertSame( 0, $send( $muted, $recipient ), 'S:notif.create mute by recipient' );

		$plain = $this->member();
		$this->apply_state( 'plain_suspension', $plain, $recipient );
		$this->assertGreaterThan( 0, $send( $plain, $recipient ), 'S:notif.create plain suspension still notifies' );

		$shadow = $this->member();
		update_user_meta( $shadow, 'bn_shadow_banned', '1' );
		$this->assertGreaterThan( 0, $send( $shadow, $this->member( 'moderator' ) ), 'S:notif.create staff still hear from hidden members' );
	}

	/**
	 * S:notif.moderation - a member who blocked a moderator still receives the
	 * moderator's suspension and strike notices, in the list and the counts.
	 *
	 * @return void
	 */
	public function test_notif_moderation(): void {
		$notifications = buddynext_service( 'notifications' );
		$member        = $this->member();
		$moderator     = $this->member( 'moderator' );
		buddynext_service( 'blocks' )->block( $member, $moderator );

		foreach ( array( 'bn.member_suspended', 'bn.strike_issued' ) as $type ) {
			$this->assertGreaterThan(
				0,
				$notifications->create(
					array(
						'recipient_id' => $member,
						'sender_id'    => $moderator,
						'type'         => $type,
						'object_type'  => 'user',
						'object_id'    => $member,
					)
				),
				"S:notif.moderation {$type} stored"
			);
		}
		$this->assertCount( 2, $this->bell( $member ), 'S:notif.moderation listed' );
		$this->assertSame( 2, $notifications->count_for_user( $member, 'all' ), 'S:notif.moderation counted' );
		$this->assertSame( 2, $notifications->unread_count( $member ), 'S:notif.moderation unread' );
	}

	/**
	 * S:notif.read + S:notif.counts - an older notice from a member who is later
	 * hidden leaves the list and every total (All, Unread, Read); it comes back
	 * when the hiding is lifted. Nothing is deleted.
	 *
	 * @return void
	 */
	public function test_notif_read_and_counts(): void {
		$notifications = buddynext_service( 'notifications' );
		$recipient     = $this->member();
		$sender        = $this->member();
		$read_sender   = $this->member();
		foreach ( array( $sender, $read_sender ) as $from ) {
			$notifications->create(
				array(
					'recipient_id' => $recipient,
					'sender_id'    => $from,
					'type'         => 'bn.new_follower',
					'object_type'  => 'user',
					'object_id'    => $from,
				)
			);
		}
		$read_row = (int) array_values( array_filter( $this->bell( $recipient ), static fn( $n ) => (int) $n['sender_id'] === $read_sender ) )[0]['id'];
		$notifications->mark_read( $read_row, $recipient );
		$this->assertSame( 2, $notifications->count_for_user( $recipient, 'all' ) );

		update_user_meta( $sender, 'bn_shadow_banned', '1' );
		update_user_meta( $read_sender, 'bn_shadow_banned', '1' );
		$notifications->forget_counts_for( array( $recipient ) );

		$this->assertSame( array(), $this->bell( $recipient ), 'S:notif.read older rows hidden' );
		$this->assertSame( 0, $notifications->count_for_user( $recipient, 'all' ), 'S:notif.counts All' );
		$this->assertSame( 0, $notifications->count_for_user( $recipient, 'read' ), 'S:notif.counts Read' );
		$this->assertSame( 0, $notifications->unread_count( $recipient ), 'S:notif.counts Unread' );
		$this->assertSame( 2, $this->stored( $recipient, 'bn.new_follower' ), 'Nothing is deleted.' );

		delete_user_meta( $sender, 'bn_shadow_banned' );
		delete_user_meta( $read_sender, 'bn_shadow_banned' );
		$notifications->forget_counts_for( array( $recipient ) );
		$this->assertCount( 2, $this->bell( $recipient ), 'Lifting the ban brings them back.' );
	}

	/**
	 * S:notif.grouped - a grouped reaction row with senders {hidden, visible}
	 * shows the visible sender and a count of 1; with only hidden senders, no row.
	 *
	 * @return void
	 */
	public function test_notif_grouped(): void {
		$notifications = buddynext_service( 'notifications' );
		$owner         = $this->member();
		$visible       = $this->member();
		$hidden        = $this->member();
		$react         = fn( int $from, string $key, int $object ): int => $notifications->create(
			array(
				'recipient_id' => $owner,
				'sender_id'    => $from,
				'type'         => 'bn.post_reacted',
				'object_type'  => 'user',
				'object_id'    => $object,
				'group_key'    => $key,
				'item'         => array(
					'type' => 'reaction',
					'id'   => $from,
				),
			)
		);
		$react( $visible, 'grp_mixed', $owner );
		$react( $hidden, 'grp_mixed', $owner );
		$react( $hidden, 'grp_only_hidden', $visible );
		update_user_meta( $hidden, 'bn_shadow_banned', '1' );
		$notifications->forget_counts_for( array( $owner ) );

		$rows = $this->bell( $owner );
		$this->assertCount( 1, $rows, 'S:notif.grouped only-hidden row dropped' );
		$this->assertSame( $visible, (int) $rows[0]['sender_id'], 'S:notif.grouped re-pointed to the visible sender' );
		$this->assertSame( 1, (int) $rows[0]['group_count'], 'S:notif.grouped count reduced' );
		$this->assertSame( 1, $notifications->count_for_user( $owner, 'all' ), 'S:notif.grouped counted once' );

		// A read grouped row whose senders are all hidden is in no total (plan row N4).
		global $wpdb;
		$first  = $this->member();
		$second = $this->member();
		$react( $first, 'grp_read_hidden', $first );
		$react( $second, 'grp_read_hidden', $first );
		update_user_meta( $first, 'bn_shadow_banned', '1' );
		update_user_meta( $second, 'bn_shadow_banned', '1' );
		$read_row = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}bn_notifications WHERE recipient_id = %d AND group_key = 'grp_read_hidden'", $owner ) );
		$this->assertTrue( (bool) $notifications->mark_read( $read_row, $owner ) );
		$notifications->forget_counts_for( array( $owner ) );
		$this->assertCount( 1, $this->bell( $owner ), 'S:notif.grouped read hidden row not listed' );
		$this->assertSame( 0, $notifications->count_for_user( $owner, 'read' ), 'S:notif.counts Read matches the list' );
		$this->assertSame( 1, $notifications->count_for_user( $owner, 'all' ), 'S:notif.counts All matches the list' );
	}

	/**
	 * S:notif.avatars - the bell's avatar stack leaves out hidden senders.
	 *
	 * @return void
	 */
	public function test_notif_avatars(): void {
		global $wpdb;
		$notifications = buddynext_service( 'notifications' );
		$recipient     = $this->member();
		$shown         = $this->member();
		$hidden        = $this->member();
		foreach ( array( $shown, $hidden ) as $from ) {
			$notifications->create(
				array(
					'recipient_id' => $recipient,
					'sender_id'    => $from,
					'type'         => 'bn.new_follower',
					'object_type'  => 'user',
					'object_id'    => $from,
				)
			);
		}
		buddynext_service( 'blocks' )->block( $recipient, $hidden );
		wp_cache_flush_group( 'buddynext_notifications' );
		$this->assertSame( array( $shown ), $notifications->recent_actor_ids( $recipient ), 'S:notif.avatars' );
	}

	/**
	 * S:notif.fanout - a hidden member's Space post notifies nobody.
	 *
	 * @return void
	 */
	public function test_notif_fanout(): void {
		$author  = $this->member();
		$member  = $this->member();
		$space   = (int) buddynext_service( 'spaces' )->create( $author, array( 'name' => 'Allotment swaps', 'slug' => 'allotment-' . wp_rand( 10000, 99999 ), 'type' => 'open' ) );
		( new \BuddyNext\Spaces\SpaceMemberService() )->join( $space, $member );
		update_user_meta( $author, 'bn_shadow_banned', '1' );

		buddynext_service( 'post_service' )->create( $author, array( 'type' => 'text', 'content' => 'Spare courgette seedlings by the shed.', 'space_id' => $space, 'privacy' => 'public' ) );
		$this->assertSame( 0, $this->stored( $member, 'bn.space_new_post' ), 'S:notif.fanout' );
		as_unschedule_all_actions( 'buddynext_async_space_post_fanout' );
	}

	/**
	 * Cells whose answer did not match the rule, collected so one run reports all.
	 *
	 * @var string[]
	 */
	private array $misses = array();

	/**
	 * Record a cell that does not match.
	 *
	 * @param bool   $expected Expected answer.
	 * @param bool   $actual   Actual answer.
	 * @param string $label    Row and cell.
	 * @return void
	 */
	private function cell( bool $expected, bool $actual, string $label ): void {
		if ( $expected !== $actual ) {
			$this->misses[] = $label;
		}
	}

	/**
	 * Ids of a list of rows (array rows with an id key, or plain ints).
	 *
	 * @param array<int,mixed> $rows Rows.
	 * @param string           $key  Id key.
	 * @return int[]
	 */
	private function ids( array $rows, string $key = 'id' ): array {
		return array_map( static fn( $r ): int => (int) ( is_array( $r ) ? ( $r[ $key ] ?? 0 ) : $r ), array_values( $rows ) );
	}

	/**
	 * Every comment id in a thread, at any depth.
	 *
	 * @param array<int,array<string,mixed>> $items Thread items.
	 * @return int[]
	 */
	private function thread_ids( array $items ): array {
		$out = array();
		foreach ( $items as $item ) {
			$out[] = (int) $item['id'];
			$out   = array_merge( $out, $this->thread_ids( (array) ( $item['replies'] ?? array() ) ) );
		}
		return $out;
	}

	/**
	 * Content reads by cell: for every state of author A towards viewer V, and
	 * every viewer, A's post, comment, reply, reaction, tag-page row, bookmark,
	 * space-contributor slot and a third member's Likes row of A's post show
	 * exactly when the read rule says A is visible.
	 *
	 * Rows: S:post.single, S:post.batch, S:feed.home, S:feed.explore,
	 * S:widget.recent, S:hashtag.feed, S:hashtag.contributors, S:bookmarks,
	 * S:comment.list, S:comment.get, S:comment.reply, S:profile.replies,
	 * S:profile.likes, S:reactions.list, S:reactions.top, S:space.contributors.
	 *
	 * @return void
	 */
	public function test_content_reads_by_cell(): void {
		$posts     = buddynext_service( 'post_service' );
		$feed      = buddynext_service( 'feed' );
		$comments  = buddynext_service( 'comments' );
		$reactions = buddynext_service( 'reactions' );
		$hashtags  = buddynext_service( 'hashtags' );
		$spaces    = buddynext_service( 'spaces' );
		$staff     = array(
			'moderator'     => $this->member( 'moderator' ),
			'administrator' => $this->member( 'administrator' ),
		);

		foreach ( self::STATES as $i => $state ) {
			$author = $this->member();
			$viewer = $this->member();
			$other  = $this->member();
			$tag    = 'mvmatrix' . $i;

			$space = $spaces->create(
				$other,
				array(
					'name' => "Matrix space {$i}",
					'slug' => "matrix-space-{$i}",
					'type' => 'open',
				)
			);
			$this->assertIsInt( $space );
			buddynext_service( 'space_members' )->join( $space, $author );

			$post = $posts->create( $author, array( 'content' => "Notes from trail-{$i}-end #{$tag}", 'privacy' => 'public' ) );
			$this->assertIsInt( $post );
			$hashtags->sync( 'post', $post, array( $tag ) );
			$in_space = $posts->create(
				$author,
				array(
					'content'  => 'Space hello',
					'privacy'  => 'public',
					'space_id' => $space,
				)
			);
			$this->assertIsInt( $in_space );
			$host = $posts->create( $other, array( 'content' => 'A neutral post', 'privacy' => 'public' ) );
			$this->assertIsInt( $host );

			$comment = $comments->create( $author, 'post', $host, 'Agreed with this.' );
			$root    = $comments->create( $other, 'post', $host, 'What does everyone think?' );
			$reply   = $comments->create( $author, 'post', $host, 'I think so too.', (int) $root );
			$this->assertIsInt( $reply );
			$this->assertTrue( $reactions->react( $author, 'post', $host, 'like' ) );
			$this->assertTrue( $reactions->react( $other, 'post', $post, 'like' ) );
			buddynext_service( 'bookmarks' )->bookmark( $viewer, $post );
			foreach ( $staff as $staff_id ) {
				buddynext_service( 'bookmarks' )->bookmark( $staff_id, $post );
			}

			$this->apply_state( $state, $author, $viewer );

			foreach ( self::VIEWERS as $who ) {
				$viewer_id = match ( $who ) {
					'viewer' => $viewer,
					'guest'  => 0,
					'author' => $author,
					default  => $staff[ $who ],
				};
				wp_set_current_user( $viewer_id );
				$cell = "{$state} / {$who}";
				$show = ! $this->expected_hidden( $state, $who );

				$this->cell( $show, null === $posts->visibility_error( $post, $viewer_id ), "S:post.single {$cell}" );
				$this->cell( $show, array( $post ) === $posts->filter_visible( array( $post ), $viewer_id ), "S:post.batch {$cell}" );
				$this->cell( $show, in_array( $post, $this->ids( $feed->explore_feed( null, 50, 'all', false )['items'] ), true ), "S:feed.explore {$cell}" );
				// RecentActivityWidget reads this same explore_feed() call (S:widget.recent).
				ob_start();
				( new \BuddyNext\Widgets\RecentActivityWidget() )->widget( array( 'before_widget' => '', 'after_widget' => '', 'before_title' => '', 'after_title' => '' ), array( 'limit' => 50 ) );
				$widget = (string) ob_get_clean();
				$this->cell( $show, str_contains( $widget, "trail-{$i}-end" ), "S:widget.recent {$cell}" );
				if ( $viewer_id > 0 && ! $show ) {
					$this->cell( false, in_array( $post, $this->ids( $feed->home_feed( $viewer_id, null, 50, 'for-you' )['items'] ), true ), "S:feed.home {$cell}" );
				}

				$tag_feed = $hashtags->get_feed( $tag, array( 'viewer_id' => $viewer_id ) );
				$this->cell( $show, in_array( $post, $this->ids( $tag_feed['items'] ), true ), "S:hashtag.feed {$cell}" );
				$tag_row = $hashtags->get_by_slug( $tag );
				$this->cell( $show, in_array( $author, $this->ids( $hashtags->top_contributors( (int) $tag_row['id'], 20 ), 'user_id' ), true ), "S:hashtag.contributors {$cell}" );

				$thread = $comments->list( 'post', $host, array( 'viewer_id' => $viewer_id ) );
				$ids    = $this->thread_ids( $thread['items'] );
				$this->cell( $show, in_array( (int) $comment, $ids, true ), "S:comment.list {$cell}" );
				$this->cell( $show, in_array( (int) $reply, $ids, true ), "S:comment.reply {$cell}" );
				$this->cell( $show, null !== ( new \BuddyNext\Comments\CommentThread() )->visible_one( (int) $comment, $viewer_id ), "S:comment.get {$cell}" );

				$this->cell( $show, array() !== $posts->user_replies( $author, 20, $viewer_id )['items'], "S:profile.replies {$cell}" );
				$this->cell( $show, in_array( $post, $this->ids( $posts->user_liked_posts( $other, 20, $viewer_id )['items'] ), true ), "S:profile.likes {$cell}" );

				$this->cell( $show, in_array( $author, $this->ids( $reactions->get_reactors( 'post', $host, 100, $viewer_id ), 'user_id' ), true ), "S:reactions.list {$cell}" );
				$top = $reactions->top_reactors_map( 'post', array( $host ), array( $host => $other ), 3, $viewer_id );
				$this->cell( $show, in_array( $author, $this->ids( $top[ $host ], 'user_id' ), true ), "S:reactions.top {$cell}" );

				$this->cell( $show, in_array( $author, $this->ids( $spaces->top_contributors( $space, 10 ), 'user_id' ), true ), "S:space.contributors {$cell}" );

				if ( $viewer_id > 0 && 'author' !== $who ) {
					$request = new \WP_REST_Request( 'GET', '/buddynext/v1/me/bookmarks' );
					$request->set_param( 'expand', 'posts' );
					$saved = rest_do_request( $request )->get_data();
					$this->cell( $show, in_array( $post, $this->ids( (array) ( $saved['items'] ?? array() ) ), true ), "S:bookmarks {$cell}" );
				}
			}
			wp_set_current_user( 0 );
		}

		$this->assertSame( array(), $this->misses, implode( "\n", $this->misses ) );
	}

	/**
	 * A published article with a feed card.
	 *
	 * @param int    $author Author.
	 * @param string $title  Title.
	 * @return array{0:int,1:int} WordPress post id, card id.
	 */
	private function article( int $author, string $title ): array {
		( new \WP_User( $author ) )->add_role( 'author' );
		$post_id = (int) wp_insert_post(
			array(
				'post_title'     => $title,
				'post_content'   => 'Body.',
				'post_status'    => 'publish',
				'post_author'    => $author,
				'comment_status' => 'open',
			)
		);
		$card = \BuddyNext\Feed\BlogPostListener::card_id_for_post( $post_id );
		$this->assertGreaterThan( 0, $card );
		return array( $post_id, $card );
	}

	/**
	 * Writes by cell. Author A is put in each state towards the actor, who is a
	 * member (V) or a moderator. A block refuses both, the moderator being party
	 * to it; a hidden author refuses V only. Reporting and inviting follow the
	 * read rule (staff see through); joining refuses only on a block with the
	 * space owner.
	 *
	 * Rows: S:guard.react, S:guard.reply, S:blog.comments.write,
	 * S:report.comment, S:space.invite, S:space.join.
	 *
	 * @return void
	 */
	public function test_writes_by_cell(): void {
		$posts      = buddynext_service( 'post_service' );
		$moderation = buddynext_service( 'moderation' );
		$members    = buddynext_service( 'space_members' );
		$reason     = $moderation::reasons()[0];

		foreach ( self::STATES as $i => $state ) {
			foreach ( array( 'viewer', 'moderator' ) as $who ) {
				$author = $this->member();
				$actor  = 'viewer' === $who ? $this->member() : $this->member( 'moderator' );
				$cell   = "{$state} / {$who}";

				$post = $posts->create( $author, array( 'content' => 'Morning ride', 'privacy' => 'public' ) );
				$this->assertIsInt( $post );
				$comment = buddynext_service( 'comments' )->create( $author, 'post', $post, 'Great weather.' );
				$this->assertIsInt( $comment );
				[ $wp_post ] = $this->article( $author, "Article {$i} {$who}" );

				$own_space = buddynext_service( 'spaces' )->create( $actor, array( 'name' => "Actor space {$i} {$who}", 'slug' => "actor-space-{$i}-{$who}", 'type' => 'open' ) );
				$a_space   = buddynext_service( 'spaces' )->create( $author, array( 'name' => "Author space {$i} {$who}", 'slug' => "author-space-{$i}-{$who}", 'type' => 'open' ) );
				$this->assertIsInt( $own_space );
				$this->assertIsInt( $a_space );

				$this->apply_state( $state, $author, $actor );

				$blocked  = in_array( $state, array( 'viewer_blocks_author', 'author_blocks_viewer' ), true );
				$hidden   = in_array( $state, array( 'hide_posts', 'shadow_ban' ), true );
				$write_no = $blocked || ( $hidden && 'viewer' === $who );
				$read_no  = 'viewer' === $who && ( $blocked || $hidden );

				wp_set_current_user( $actor );
				$this->cell( $write_no, is_wp_error( \BuddyNext\Moderation\InteractionGuard::check( $actor, 'post', $post ) ), "S:guard.react {$cell}" );
				$this->cell( $write_no, is_wp_error( \BuddyNext\Moderation\InteractionGuard::check( $actor, 'comment', (int) $comment ) ), "S:guard.reply {$cell}" );

				$new = wp_new_comment(
					array(
						'comment_post_ID' => $wp_post,
						'comment_content' => "Nice piece {$i}.",
						'user_id'         => $actor,
						'comment_author'  => 'Actor',
						'comment_author_email' => "actor{$i}{$who}@example.org",
						'comment_author_url'   => '',
					),
					true
				);
				// The article stays public when its author is hidden, so only a block refuses its discussion.
				$this->cell( $blocked, is_wp_error( $new ), "S:blog.comments.write {$cell}" );

				$this->cell( $read_no, is_wp_error( $moderation->report( $actor, 'comment', (int) $comment, $reason ) ), "S:report.comment {$cell}" );

				$invite = $members->invite( $own_space, $actor, $author );
				$this->cell( $read_no, is_wp_error( $invite ) && 404 === ( $invite->get_error_data()['status'] ?? 0 ), "S:space.invite {$cell}" );

				$join = $members->join( $a_space, $actor );
				$this->cell( $blocked, is_wp_error( $join ), "S:space.join {$cell}" );
				wp_set_current_user( 0 );
			}
		}

		$this->assertSame( array(), $this->misses, implode( "\n", $this->misses ) );
	}

	/**
	 * Blog comments on an article with a card: a commenter hidden from the
	 * viewer is left out of the post's comment list, as on the card.
	 *
	 * Row: S:blog.comments.read.
	 *
	 * @return void
	 */
	public function test_blog_comments_read_by_cell(): void {
		$staff = array(
			'moderator'     => $this->member( 'moderator' ),
			'administrator' => $this->member( 'administrator' ),
		);

		foreach ( self::STATES as $i => $state ) {
			$author = $this->member();
			$viewer = $this->member();
			[ $wp_post ] = $this->article( $this->member(), "Reading {$i}" );
			$comment = wp_insert_comment(
				array(
					'comment_post_ID'  => $wp_post,
					'comment_content'  => 'Loved it.',
					'user_id'          => $author,
					'comment_approved' => 1,
				)
			);
			$this->apply_state( $state, $author, $viewer );
			wp_cache_flush_group( 'buddynext_request' ); // Each state is read as a new request.

			foreach ( self::VIEWERS as $who ) {
				$viewer_id = match ( $who ) {
					'viewer' => $viewer,
					'guest'  => 0,
					'author' => $author,
					default  => $staff[ $who ],
				};
				wp_set_current_user( $viewer_id );
				$ids = array_map( 'intval', get_comments( array( 'post_id' => $wp_post, 'fields' => 'ids' ) ) );
				$this->cell( ! $this->expected_hidden( $state, $who ), in_array( (int) $comment, $ids, true ), "S:blog.comments.read {$state} / {$who}" );
			}
			wp_set_current_user( 0 );
		}

		$this->assertSame( array(), $this->misses, implode( "\n", $this->misses ) );
	}

	/**
	 * Space roster by cell: the roster page (offset and keyset), the member-id
	 * list and the roster count leave out a member hidden from the viewer, and
	 * a held member for everyone; a plain suspension and a mute hide nothing.
	 *
	 * Row: S:space.roster.
	 *
	 * @return void
	 */
	public function test_space_roster_by_cell(): void {
		$members = buddynext_service( 'space_members' );
		$staff   = array(
			'moderator'     => $this->member( 'moderator' ),
			'administrator' => $this->member( 'administrator' ),
		);

		foreach ( self::STATES as $i => $state ) {
			$owner  = $this->member();
			$author = $this->member();
			$viewer = $this->member();
			$held   = $this->member();
			$space  = buddynext_service( 'spaces' )->create( $owner, array( 'name' => "Roster {$i}", 'slug' => "roster-{$i}", 'type' => 'open' ) );
			$this->assertIsInt( $space );
			foreach ( array( $author, $viewer, $held ) as $id ) {
				$this->assertTrue( $members->join( $space, $id ) );
			}
			update_user_meta( $held, \BuddyNext\Auth\ApprovalGuard::hold_meta_keys()[0], '1' );
			buddynext_service( 'blocks' )->mute( $viewer, $owner );
			$this->apply_state( $state, $author, $viewer );

			foreach ( self::VIEWERS as $who ) {
				$viewer_id = match ( $who ) {
					'viewer' => $viewer,
					'guest'  => 0,
					'author' => $author,
					default  => $staff[ $who ],
				};
				$cell   = "{$state} / {$who}";
				$show   = ! $this->expected_hidden( $state, $who );
				$listed = $this->ids( $members->get_members( $space, $viewer_id ), 'user_id' );
				$keyset = $this->ids( $members->get_members_keyset( $space, $viewer_id, null, 50 )['items'], 'user_id' );
				$ids    = array_map( 'intval', $members->get_member_ids( $space, $viewer_id, 50 ) );

				$this->cell( $show, in_array( $author, $listed, true ), "S:space.roster page {$cell}" );
				$this->cell( $show, in_array( $author, $keyset, true ), "S:space.roster keyset {$cell}" );
				$this->cell( $show, in_array( $author, $ids, true ), "S:space.roster ids {$cell}" );
				$this->cell( true, in_array( $owner, $listed, true ), "S:space.roster muted owner listed {$cell}" );
				$this->cell( false, in_array( $held, $listed, true ) || in_array( $held, $keyset, true ) || in_array( $held, $ids, true ), "S:space.roster held {$cell}" );
				$this->cell( true, count( $listed ) === $members->count_members( $space, $viewer_id ), "S:space.roster count {$cell}" );
			}
		}

		$this->assertSame( array(), $this->misses, implode( "\n", $this->misses ) );
	}

	/**
	 * Every way a member reads an article's comments leaves out a commenter
	 * hidden from them: admin-ajax, REST (post__in), a post_parent scope, and a
	 * Recent Comments style query across posts. The wp-admin comment screens
	 * still list everyone.
	 *
	 * Row: S:blog.comments.read (paths).
	 *
	 * @return void
	 */
	public function test_blog_comments_read_paths(): void {
		$author = $this->member();
		$viewer = $this->member();
		[ $wp_post ] = $this->article( $this->member(), 'Read paths' );
		$comment = (int) wp_insert_comment(
			array(
				'comment_post_ID'  => $wp_post,
				'comment_content'  => 'Loved it.',
				'user_id'          => $author,
				'comment_approved' => 1,
			)
		);
		update_user_meta( $author, 'bn_shadow_banned', '1' );
		wp_set_current_user( $viewer );

		$listed = static fn( array $args ): bool => in_array( $comment, array_map( 'intval', get_comments( $args + array( 'fields' => 'ids' ) ) ), true );

		add_filter( 'wp_doing_ajax', '__return_true' );
		$GLOBALS['current_screen'] = \WP_Screen::get( 'admin-ajax' ); // is_admin() is true on admin-ajax.
		$this->cell( false, $listed( array( 'post_id' => $wp_post ) ), 'S:blog.comments.read admin-ajax' );
		remove_filter( 'wp_doing_ajax', '__return_true' );
		$GLOBALS['current_screen'] = \WP_Screen::get( 'edit-comments' );
		$this->cell( true, $listed( array( 'post_id' => $wp_post ) ), 'S:blog.comments.read wp-admin screen lists everyone' );
		$GLOBALS['current_screen'] = null;

		$this->cell( false, $listed( array( 'post__in' => array( $wp_post ) ) ), 'S:blog.comments.read post__in' );
		$this->cell( false, $listed( array( 'post_parent' => (int) get_post_field( 'post_parent', $wp_post ), 'post__in' => array( $wp_post ) ) ), 'S:blog.comments.read post_parent' );
		$this->cell( false, $listed( array( 'number' => 20, 'status' => 'approve' ) ), 'S:blog.comments.read recent across posts' );

		$request = new \WP_REST_Request( 'GET', '/wp/v2/comments' );
		$request->set_param( 'post', array( $wp_post ) );
		$rest = array_map( static fn( $c ): int => (int) $c['id'], (array) rest_do_request( $request )->get_data() );
		$this->cell( false, in_array( $comment, $rest, true ), 'S:blog.comments.read REST /wp/v2/comments' );

		// The viewer's hidden list is worked out once per request: a repeat read is all cache.
		global $wpdb;
		$listed( array( 'post__in' => array( $wp_post ) ) );
		$before = $wpdb->num_queries;
		$listed( array( 'post__in' => array( $wp_post ) ) );
		$this->cell( true, $before === $wpdb->num_queries, 'S:blog.comments.read repeat read runs no query' );

		// A cron job reads as nobody in particular; it is not a member's read.
		add_filter( 'wp_doing_cron', '__return_true' );
		$this->cell( true, $listed( array( 'post_id' => $wp_post, 'orderby' => 'comment_ID' ) ), 'S:blog.comments.read cron lists everyone' );
		remove_filter( 'wp_doing_cron', '__return_true' );

		wp_set_current_user( 0 );
		$this->assertSame( array(), $this->misses, implode( "\n", $this->misses ) );
	}

	/**
	 * A reply on an article checks the parent comment's author as the card
	 * thread does. A block refuses the reply; a parent author hidden from a non-staff actor
	 * answers as a parent that is not there, so the reply posts unthreaded.
	 *
	 * Row: S:blog.comments.reply.
	 *
	 * @return void
	 */
	public function test_blog_reply_checks_the_parent_author(): void {
		foreach ( self::STATES as $i => $state ) {
			foreach ( array( 'viewer', 'moderator' ) as $who ) {
				$parent_author = $this->member();
				$actor         = 'viewer' === $who ? $this->member() : $this->member( 'moderator' );
				[ $wp_post ]   = $this->article( $this->member(), "Reply {$i} {$who}" );
				$parent        = (int) wp_insert_comment(
					array(
						'comment_post_ID'  => $wp_post,
						'comment_content'  => 'First!',
						'user_id'          => $parent_author,
						'comment_approved' => 1,
					)
				);
				$this->apply_state( $state, $parent_author, $actor );
				wp_set_current_user( $actor );

				$reply = wp_new_comment(
					array(
						'comment_post_ID'      => $wp_post,
						'comment_parent'       => $parent,
						'comment_content'      => "Reply {$i}.",
						'user_id'              => $actor,
						'comment_author'       => 'Actor',
						'comment_author_email' => "reply{$i}{$who}@example.org",
						'comment_author_url'   => '',
					),
					true
				);
				$blocked = in_array( $state, array( 'viewer_blocks_author', 'author_blocks_viewer' ), true );
				$hidden  = in_array( $state, array( 'hide_posts', 'shadow_ban' ), true );
				$this->cell( $blocked, is_wp_error( $reply ), "S:blog.comments.reply {$state} / {$who} refused" );
				// A hidden parent answers like a missing one: the reply posts, unthreaded.
				if ( ! is_wp_error( $reply ) ) {
					$this->cell( $hidden && 'viewer' === $who, 0 === (int) get_comment( (int) $reply )->comment_parent, "S:blog.comments.reply {$state} / {$who} unthreaded" );
				}
				wp_set_current_user( 0 );
			}
		}

		$this->assertSame( array(), $this->misses, implode( "\n", $this->misses ) );
	}

	/**
	 * The bell counts scan every row a member has, so their read-rule arms must
	 * be uncorrelated subqueries MySQL builds once: no NOT EXISTS, and no UNION
	 * (a UNION inside NOT IN is re-run per row). Seeded EXPLAIN in the 1.3.1
	 * visibility notes: 126 ms correlated, 170 ms with the UNION, 16 ms split.
	 *
	 * Row: S:notif.counts cost.
	 *
	 * @return void
	 */
	public function test_bell_count_sql_is_uncorrelated(): void {
		$recipient = $this->member();
		$this->assertStringNotContainsString( 'UNION', buddynext_service( 'privacy' )->hidden_members_where( 'sender_id', $recipient ) );

		$sql  = array();
		$grab = static function ( $query ) use ( &$sql ) {
			if ( false !== stripos( $query, 'COUNT(*)' ) && false !== strpos( $query, 'bn_notifications' ) ) {
				$sql[] = $query;
			}
			return $query;
		};
		add_filter( 'query', $grab );
		buddynext_service( 'notifications' )->count_for_user( $recipient, 'all' );
		remove_filter( 'query', $grab );

		$this->assertNotEmpty( $sql );
		foreach ( $sql as $query ) {
			$this->assertStringNotContainsString( 'NOT EXISTS', $query );
			$this->assertStringNotContainsString( 'UNION', $query );
		}
	}

	/**
	 * A cached roster follows the read rule the moment it changes: a shadow ban,
	 * a hide-posts suspension or a block takes the member off at once, and
	 * lifting it puts them back, without waiting for the cache to expire.
	 *
	 * Row: S:space.roster (cache).
	 *
	 * @return void
	 */
	public function test_roster_follows_moderation_and_block_writes(): void {
		$members    = buddynext_service( 'space_members' );
		$moderation = buddynext_service( 'moderation' );
		$blocks     = buddynext_service( 'blocks' );
		$admin      = $this->member( 'administrator' );
		$owner      = $this->member();
		$viewer     = $this->member();
		$target     = $this->member();
		$space      = buddynext_service( 'spaces' )->create( $owner, array( 'name' => 'Roster cache', 'slug' => 'roster-cache', 'type' => 'open' ) );
		$this->assertIsInt( $space );
		$this->assertTrue( $members->join( $space, $viewer ) );
		$this->assertTrue( $members->join( $space, $target ) );
		$listed = fn(): bool => in_array( $target, $this->ids( $members->get_members( $space, $viewer ), 'user_id' ), true );

		$this->cell( true, $listed(), 'S:space.roster cache primed' );
		$moderation->shadow_ban( $target, $admin, 'spam' );
		$this->cell( false, $listed(), 'S:space.roster cache shadow ban' );
		$moderation->unshadow_ban( $target, $admin );
		$this->cell( true, $listed(), 'S:space.roster cache shadow ban lifted' );
		$moderation->suspend( $target, 'spam', 3, true, $admin );
		$this->cell( false, $listed(), 'S:space.roster cache hide-posts suspension' );
		$moderation->unsuspend( $target );
		$this->cell( true, $listed(), 'S:space.roster cache suspension lifted' );
		$blocks->block( $viewer, $target );
		$this->cell( false, $listed(), 'S:space.roster cache block' );
		$blocks->unblock( $viewer, $target );
		$this->cell( true, $listed(), 'S:space.roster cache unblock' );

		$this->assertSame( array(), $this->misses, implode( "\n", $this->misses ) );
	}

	/**
	 * A read-rule change costs one cache write however many spaces the member is
	 * in, and a cached roster never outlives the hide-posts suspension it hides:
	 * expiry is time-only (no hook), so the roster's lifetime stops at it.
	 *
	 * Row: S:space.roster (cache cost, expiry).
	 *
	 * @return void
	 */
	public function test_roster_bust_is_constant_and_respects_expiry(): void {
		global $wpdb, $wp_object_cache;
		$members    = buddynext_service( 'space_members' );
		$moderation = buddynext_service( 'moderation' );
		$admin      = $this->member( 'administrator' );
		$owner      = $this->member();
		$viewer     = $this->member();
		$target     = $this->member();
		$space      = 0;
		for ( $i = 0; $i < 30; $i++ ) {
			$space = buddynext_service( 'spaces' )->create( $owner, array( 'name' => "Busy {$i}", 'slug' => "busy-{$i}", 'type' => 'open' ) );
			$this->assertIsInt( $space );
			$this->assertTrue( $members->join( $space, $target ) );
		}
		$this->assertTrue( $members->join( $space, $viewer ) );

		$real            = $wp_object_cache;
		$wp_object_cache = new class( $real ) {
			/** @var array<int, array{string, string, int}> Writes as [ key, group, expire ]. */
			public array $sets = array();
			/** @param object $inner Real cache. */
			public function __construct( private object $inner ) {}
			/**
			 * Count writes, forward everything.
			 *
			 * @param string $name Method.
			 * @param array  $args Args.
			 * @return mixed
			 */
			public function __call( string $name, array $args ) {
				if ( 'set' === $name ) {
					$this->sets[] = array( (string) $args[0], (string) ( $args[2] ?? '' ), (int) ( $args[3] ?? 0 ) );
				}
				return $this->inner->$name( ...$args );
			}
		};
		$roster_writes = static fn(): array => array_values(
			array_filter( $wp_object_cache->sets, static fn( array $set ): bool => 'buddynext_space_members' === $set[1] )
		);

		$moderation->shadow_ban( $target, $admin, 'spam' );
		$writes = count( $roster_writes() );
		$this->cell( true, $writes <= 2, "S:space.roster bust cost ({$writes} writes for 30 spaces)" );
		$moderation->unshadow_ban( $target, $admin );

		$moderation->suspend( $target, 'spam', 3, true, $admin );
		// Time passing: the suspension now ends in 90 seconds.
		$wpdb->update( $wpdb->prefix . 'bn_user_suspensions', array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() + 90 ) ), array( 'user_id' => $target ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wp_object_cache->sets = array();
		$members->get_members( $space, $viewer );
		$ttl = array_values( array_filter( $roster_writes(), static fn( array $set ): bool => str_starts_with( $set[0], 'members_v' ) ) )[0][2] ?? -1;
		$this->cell( true, $ttl > 0 && $ttl <= 90, "S:space.roster ttl stops at expiry ({$ttl}s)" );

		$wp_object_cache = $real;
		$this->assertSame( array(), $this->misses, implode( "\n", $this->misses ) );
	}

	/**
	 * The comment feeds and the single-comment REST read follow the read rule:
	 * a hidden member's comment is left out of /comments/feed/ and the article's
	 * own feed, and GET /wp/v2/comments/<id> answers as for an id that is not
	 * there. Staff and the author still see it.
	 *
	 * Rows: S:blog.comments.feed, S:blog.comments.rest-single.
	 *
	 * @return void
	 */
	public function test_comment_feeds_and_single_rest_follow_the_read_rule(): void {
		global $wpdb;
		$shadow      = $this->member();
		$talker      = $this->member();
		$viewer      = $this->member();
		$admin       = $this->member( 'administrator' );
		[ $wp_post ] = $this->article( $this->member(), 'Feed piece' );
		$said        = array();
		foreach ( array( $shadow, $talker ) as $who ) {
			$said[ $who ] = (int) wp_insert_comment(
				array(
					'comment_post_ID'  => $wp_post,
					'comment_content'  => "Said by {$who}.",
					'user_id'          => $who,
					'comment_approved' => 1,
				)
			);
		}
		update_user_meta( $shadow, 'bn_shadow_banned', '1' );
		$feed_authors = function ( string $url ): array {
			$this->go_to( $url );
			return array_map( static fn( $c ): int => (int) $c->user_id, (array) $GLOBALS['wp_query']->comments );
		};
		$single = function ( int $id, int $as ): string {
			wp_set_current_user( $as );
			$response = rest_do_request( new \WP_REST_Request( 'GET', '/wp/v2/comments/' . $id ) );
			$data     = (array) $response->get_data();
			return $response->get_status() . ' ' . ( $data['code'] ?? 'ok' ) . ' ' . ( $data['message'] ?? '' );
		};

		foreach ( array( 'viewer' => $viewer, 'admin' => $admin, 'author' => $shadow ) as $label => $as ) {
			wp_set_current_user( $as );
			$sees = 'viewer' !== $label;
			$this->cell( $sees, in_array( $shadow, $feed_authors( home_url( '/?feed=comments-rss2' ) ), true ), "S:blog.comments.feed site {$label}" );
			wp_set_current_user( $as );
			$this->cell( $sees, in_array( $shadow, $feed_authors( home_url( "/?p={$wp_post}&feed=rss2" ) ), true ), "S:blog.comments.feed article {$label}" );
			wp_set_current_user( $as );
			$this->cell( true, in_array( $talker, $feed_authors( home_url( '/?feed=comments-rss2' ) ), true ), "S:blog.comments.feed site keeps others {$label}" );
		}

		$missing = (int) $wpdb->get_var( "SELECT MAX(comment_ID) FROM {$wpdb->comments}" ) + 1000;
		$absent = $single( $missing, $viewer );
		$this->cell( true, $absent === $single( $said[ $shadow ], $viewer ), 'S:blog.comments.rest-single viewer answers as missing' );
		$this->cell( true, str_starts_with( $single( $said[ $shadow ], $admin ), '200' ), 'S:blog.comments.rest-single admin' );
		$this->cell( true, str_starts_with( $single( $said[ $talker ], $viewer ), '200' ), 'S:blog.comments.rest-single others' );
		$this->assertStringStartsWith( '404 rest_comment_invalid_id', $absent );

		wp_set_current_user( 0 );
		$this->assertSame( array(), $this->misses, implode( "\n", $this->misses ) );
	}

	/**
	 * A member may discuss a public article whose author is hidden from them;
	 * their own suspension and a block with the author still refuse.
	 *
	 * Row: S:blog.comments.write (hidden author).
	 *
	 * @return void
	 */
	public function test_hidden_authors_article_stays_open_to_discussion(): void {
		$moderation  = buddynext_service( 'moderation' );
		$admin       = $this->member( 'administrator' );
		$shadow      = $this->member();
		[ $wp_post ] = $this->article( $shadow, 'Hidden author piece' );
		$moderation->shadow_ban( $shadow, $admin, 'spam' );
		$comment = function ( int $as ): string {
			$new = wp_new_comment(
				array(
					'comment_post_ID'      => $GLOBALS['bn_test_article'],
					'comment_content'      => 'Thoughts ' . wp_generate_password( 6, false ) . '.',
					'user_id'              => $as,
					'comment_author'       => 'Member',
					'comment_author_email' => "m{$as}@example.org",
					'comment_author_url'   => '',
				),
				true
			);
			return is_wp_error( $new ) ? $new->get_error_code() : 'posted';
		};
		$GLOBALS['bn_test_article'] = $wp_post;
		add_filter( 'wp_is_comment_flood', '__return_false', PHP_INT_MAX );

		$this->cell( true, 'posted' === $comment( $this->member() ), 'S:blog.comments.write hidden author: member posts' );
		$suspended = $this->member();
		$moderation->suspend( $suspended, 'spam', 3, false, $admin );
		$this->cell( true, 'posted' !== $comment( $suspended ), 'S:blog.comments.write hidden author: suspended member refused' );
		$blocker = $this->member();
		buddynext_service( 'blocks' )->block( $blocker, $shadow );
		$this->cell( true, 'forbidden' === $comment( $blocker ), 'S:blog.comments.write hidden author: block refused as a block' );

		remove_filter( 'wp_is_comment_flood', '__return_false', PHP_INT_MAX );
		unset( $GLOBALS['bn_test_article'] );
		$this->assertSame( array(), $this->misses, implode( "\n", $this->misses ) );
	}

	/**
	 * Only a hidden author opens a hidden card's article to discussion: a member
	 * the card refuses for any other reason (a private Space they are not in, a
	 * followers-only audience, a withdrawn card) stays refused, hidden author or not.
	 *
	 * Row: S:blog.comments.write (other refusals hold).
	 *
	 * @return void
	 */
	public function test_hidden_author_opening_keeps_every_other_refusal(): void {
		global $wpdb;
		$admin   = $this->member( 'administrator' );
		$owner   = $this->member();
		$space   = buddynext_service( 'spaces' )->create( $owner, array( 'name' => 'Closed room', 'slug' => 'closed-room', 'type' => 'private' ) );
		$this->assertIsInt( $space );
		$comment = static function ( int $wp_post, int $as ): string {
			$new = wp_new_comment(
				array(
					'comment_post_ID'      => $wp_post,
					'comment_content'      => 'Try ' . wp_generate_password( 6, false ) . '.',
					'user_id'              => $as,
					'comment_author'       => 'Member',
					'comment_author_email' => "m{$as}@example.org",
					'comment_author_url'   => '',
				),
				true
			);
			return is_wp_error( $new ) ? $new->get_error_code() : 'posted';
		};
		$cases = array(
			'private space'  => array( 'space_id' => $space, 'privacy' => 'space_members' ),
			'followers only' => array( 'privacy' => 'followers' ),
			'withdrawn card' => array( 'status' => 'draft' ),
		);
		add_filter( 'wp_is_comment_flood', '__return_false', PHP_INT_MAX );
		foreach ( $cases as $label => $row ) {
			foreach ( array( 'visible author', 'hidden author' ) as $who ) {
				$author             = $this->member();
				[ $wp_post, $card ] = $this->article( $author, "{$label} {$who}" );
				$wpdb->update( $wpdb->prefix . 'bn_posts', $row, array( 'id' => $card ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				if ( 'hidden author' === $who ) {
					buddynext_service( 'moderation' )->shadow_ban( $author, $admin, 'spam' );
				}
				wp_cache_flush();
				$this->cell( true, 'posted' !== $comment( $wp_post, $this->member() ), "S:blog.comments.write {$label} / {$who}: refused" );
			}
		}
		remove_filter( 'wp_is_comment_flood', '__return_false', PHP_INT_MAX );
		$this->assertSame( array(), $this->misses, implode( "\n", $this->misses ) );
	}

	/**
	 * A viewer's mutual counts work the hidden set out once per request, not
	 * once per call, and a roster follows the approval hold.
	 *
	 * Rows: S:connections.mutual (cost), S:space.roster (hold).
	 *
	 * @return void
	 */
	public function test_mutual_memo_and_roster_hold(): void {
		global $wpdb;
		$connections = buddynext_service( 'connections' );
		$viewer      = $this->member();
		$first       = $this->member();
		$second      = $this->member();
		$connections->mutual_count( $viewer, $first );
		$before = $wpdb->num_queries;
		$connections->mutual_count( $viewer, $second );
		$queries = $wpdb->num_queries - $before;
		$this->cell( true, 1 === $queries, "S:connections.mutual cost ({$queries} queries for a fresh pair)" );

		$members = buddynext_service( 'space_members' );
		$owner   = $this->member();
		$held    = $this->member();
		$space   = buddynext_service( 'spaces' )->create( $owner, array( 'name' => 'Hold roster', 'slug' => 'hold-roster', 'type' => 'open' ) );
		$this->assertIsInt( $space );
		$this->assertTrue( $members->join( $space, $viewer ) );
		$this->assertTrue( $members->join( $space, $held ) );
		$listed = fn(): bool => in_array( $held, $this->ids( $members->get_members( $space, $viewer ), 'user_id' ), true );
		$this->cell( true, $listed(), 'S:space.roster hold primed' );
		update_user_meta( $held, 'bn_pending_approval', '1' );
		$this->cell( false, $listed(), 'S:space.roster hold placed' );
		delete_user_meta( $held, 'bn_pending_approval' );
		$this->cell( true, $listed(), 'S:space.roster hold lifted' );

		$this->assertSame( array(), $this->misses, implode( "\n", $this->misses ) );
	}

	/**
	 * An article's "N comments" matches the list the viewer sees, and a loop of
	 * articles works the hidden counts out in one grouped query.
	 *
	 * Rows: S:blog.comments.count, S:blog.comments.count (loop cost).
	 *
	 * @return void
	 */
	public function test_comment_total_matches_the_visible_list(): void {
		global $wpdb;
		$shadow = $this->member();
		$talker = $this->member();
		$viewer = $this->member();
		$admin  = $this->member( 'administrator' );
		$posts  = array();
		for ( $i = 0; $i < 20; $i++ ) {
			[ $wp_post ] = $this->article( $this->member(), "Counted {$i}" ); // One author each: cards are throttled per author.
			foreach ( array( $shadow, $shadow, $talker ) as $who ) {
				wp_insert_comment(
					array(
						'comment_post_ID'  => $wp_post,
						'comment_content'  => "From {$who}.",
						'user_id'          => $who,
						'comment_approved' => 1,
					)
				);
			}
			$posts[] = $wp_post;
		}
		update_user_meta( $shadow, 'bn_shadow_banned', '1' );

		foreach ( array( 'viewer' => $viewer, 'admin' => $admin, 'author' => $shadow ) as $label => $as ) {
			wp_set_current_user( $as );
			$listed = (int) get_comments( array( 'post_id' => $posts[0], 'status' => 'approve', 'count' => true ) );
			$this->cell( true, $listed === (int) get_comments_number( $posts[0] ), "S:blog.comments.count {$label} ({$listed} listed)" );
		}

		wp_set_current_user( $viewer );
		wp_cache_flush_group( 'buddynext_request' );
		get_comments( array( 'post_id' => $posts[0] ) ); // Warm the viewer's hidden list.
		$seen    = array();
		$capture = static function ( string $sql ) use ( &$seen, $wpdb ): string {
			if ( str_contains( $sql, $wpdb->comments ) ) {
				$seen[] = $sql;
			}
			return $sql;
		};
		add_filter( 'query', $capture );
		$loop   = new \WP_Query( array( 'post__in' => $posts, 'posts_per_page' => 20, 'orderby' => 'post__in' ) );
		$totals = array_map( static fn( $p ): int => (int) get_comments_number( $p ), $loop->posts );
		remove_filter( 'query', $capture );
		$this->cell( true, array_fill( 0, 20, 1 ) === $totals, 'S:blog.comments.count loop totals' );
		$this->cell( true, 1 === count( $seen ), 'S:blog.comments.count loop cost (' . count( $seen ) . ' comment queries)' );

		wp_set_current_user( 0 );
		$this->assertSame( array(), $this->misses, implode( "\n", $this->misses ) );
	}

	/**
	 * A REST reply (POST /wp/v2/comments) under a hidden member's comment answers
	 * exactly as one under a comment that is not there: it posts, as a top-level
	 * comment, with the same response.
	 *
	 * Row: S:refusal.no-leak REST reply.
	 *
	 * @return void
	 */
	public function test_rest_reply_to_a_hidden_parent_answers_as_missing(): void {
		global $wpdb;
		$shadow      = $this->member();
		$member      = $this->member();
		[ $wp_post ] = $this->article( $this->member(), 'REST reply piece' );
		$parent      = (int) wp_insert_comment(
			array(
				'comment_post_ID'  => $wp_post,
				'comment_content'  => 'Hidden voice.',
				'user_id'          => $shadow,
				'comment_approved' => 1,
			)
		);
		update_user_meta( $shadow, 'bn_shadow_banned', '1' );
		$missing = (int) $wpdb->get_var( "SELECT MAX(comment_ID) FROM {$wpdb->comments}" ) + 1000;
		add_filter( 'wp_is_comment_flood', '__return_false', PHP_INT_MAX );

		$reply = static function ( int $parent_id ) use ( $wp_post, $member ): string {
			wp_set_current_user( $member );
			$request = new \WP_REST_Request( 'POST', '/wp/v2/comments' );
			$request->set_body_params(
				array(
					'post'    => $wp_post,
					'parent'  => $parent_id,
					'content' => 'Reply ' . wp_generate_password( 8, false ) . '.',
				)
			);
			$response = rest_do_request( $request );
			$data     = (array) $response->get_data();
			return $response->get_status() . ' ' . ( $data['code'] ?? 'ok' ) . ' parent=' . ( $data['parent'] ?? '-' );
		};
		$absent = $reply( $missing );
		$this->assertSame( $absent, $reply( $parent ), 'S:refusal.no-leak REST reply' );
		$this->assertSame( '201 ok parent=0', $absent );

		remove_filter( 'wp_is_comment_flood', '__return_false', PHP_INT_MAX );
		wp_set_current_user( 0 );
	}

	/**
	 * A feed thread pages only what the viewer may see: hidden and restricted
	 * authors are left out in the paged query, so the total, the page and the
	 * "View more comments (N)" count agree.
	 *
	 * Row: S:comments.thread.pager.
	 *
	 * @return void
	 */
	public function test_thread_pager_counts_only_visible_roots(): void {
		$comments   = buddynext_service( 'comments' );
		$owner      = $this->member();
		$viewer     = $this->member();
		$shadow     = $this->member();
		$restricted = $this->member();
		$admin      = $this->member( 'administrator' );
		$post       = buddynext_service( 'post_service' )->create( $owner, array( 'content' => 'Pager test', 'privacy' => 'public' ) );
		$this->assertIsInt( $post );
		$at      = time() - 3600;
		$say     = function ( int $who ) use ( $comments, $post, &$at ): int {
			$id = $comments->create( $who, 'post', $post, 'Root ' . wp_generate_password( 6, false ) . '.', null, gmdate( 'Y-m-d H:i:s', ++$at ) );
			$this->assertIsInt( $id );
			return $id;
		};
		$first = $say( $viewer );
		for ( $i = 0; $i < 10; $i++ ) {
			$say( $shadow );
		}
		$say( $restricted );
		$last = $say( $owner );
		buddynext_service( 'blocks' )->restrict( $owner, $restricted );
		update_user_meta( $shadow, 'bn_shadow_banned', '1' );

		$page = $comments->list( 'post', $post, array( 'per_page' => 6, 'page' => 1, 'viewer_id' => $viewer ) );
		$ids  = array_map( static fn( array $c ): int => (int) $c['id'], (array) $page['items'] );
		$this->cell( true, 2 === (int) $page['total'], 'S:comments.thread.pager total (' . (int) $page['total'] . ')' );
		$this->cell( true, array( $first, $last ) === $ids, 'S:comments.thread.pager page holds every visible root (' . count( $ids ) . ')' );

		$staff = $comments->list( 'post', $post, array( 'per_page' => 6, 'page' => 1, 'viewer_id' => $admin ) );
		$this->cell( true, 13 === (int) $staff['total'] && 6 === count( (array) $staff['items'] ), 'S:comments.thread.pager staff see all (' . (int) $staff['total'] . ')' );

		$this->assertSame( array(), $this->misses, implode( "\n", $this->misses ) );
	}

	/**
	 * One REST answer as status, code and message.
	 *
	 * @param string $method HTTP method.
	 * @param string $route  Route under buddynext/v1.
	 * @param array  $params Params.
	 * @param int    $as     Acting user.
	 * @return string
	 */
	private function answer( string $method, string $route, array $params, int $as ): string {
		wp_set_current_user( $as );
		$request = new \WP_REST_Request( $method, '/buddynext/v1' . $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$response = rest_do_request( $request );
		$data     = (array) $response->get_data();
		wp_set_current_user( 0 );
		return $response->get_status() . ' ' . ( $data['code'] ?? 'ok' ) . ' ' . ( $data['message'] ?? '' );
	}

	/**
	 * A refusal never tells a member that a hidden account exists: acting on a
	 * shadow-banned member's comment, account or invite answers exactly as an id
	 * that was never there.
	 *
	 * Row: S:refusal.no-leak.
	 *
	 * @return void
	 */
	public function test_refusals_do_not_reveal_a_hidden_member(): void {
		global $wpdb;
		$owner  = $this->member();
		$member = $this->member();
		$shadow = $this->member();
		$post   = buddynext_service( 'post_service' )->create( $owner, array( 'content' => 'Route notes', 'privacy' => 'public' ) );
		$this->assertIsInt( $post );
		$comment = buddynext_service( 'comments' )->create( $shadow, 'post', $post, 'Cheap shoes here.' );
		$this->assertIsInt( $comment );
		$space = buddynext_service( 'spaces' )->create( $owner, array( 'name' => 'Leak space', 'slug' => 'leak-space', 'type' => 'open' ) );
		$this->assertIsInt( $space );
		update_user_meta( $shadow, 'bn_shadow_banned', '1' );
		$absent_user    = (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->users}" ) + 1000;
		$absent_comment = (int) $comment + 1000;

		$pairs = array(
			'react comment' => array( array( 'POST', '/reactions/toggle', array( 'object_type' => 'comment', 'object_id' => $comment ) ), array( 'object_id' => $absent_comment ) ),
			'reply'         => array( array( 'POST', '/comments', array( 'object_type' => 'post', 'object_id' => $post, 'content' => 'Reply', 'parent_id' => $comment ) ), array( 'parent_id' => $absent_comment ) ),
			'report user'   => array( array( 'POST', '/reports', array( 'object_type' => 'user', 'object_id' => $shadow, 'reason' => 'spam' ) ), array( 'object_id' => $absent_user ) ),
			'invite id'     => array( array( 'POST', "/spaces/{$space}/invite", array( 'user_id' => $shadow ), $owner ), array( 'user_id' => $absent_user ) ),
			'invite handle' => array( array( 'POST', "/spaces/{$space}/invite", array( 'identifier' => get_userdata( $shadow )->user_login ), $owner ), array( 'identifier' => 'nobody-here-' . $absent_user ) ),
		);
		foreach ( $pairs as $label => [ $hidden, $swap ] ) {
			$as     = $hidden[3] ?? $member;
			$absent = $this->answer( $hidden[0], $hidden[1], array_merge( $hidden[2], $swap ), $as );
			$this->cell( true, $absent === $this->answer( $hidden[0], $hidden[1], $hidden[2], $as ), "S:refusal.no-leak {$label}: absent answers {$absent}" );
		}
		$this->assertSame( array(), $this->misses, implode( "\n", $this->misses ) );

		// Staff keep the real reason.
		$this->assertStringStartsWith( '404 member_not_found', $this->answer( 'POST', "/spaces/{$space}/invite", array( 'user_id' => $absent_user ), $this->member( 'administrator' ) ) );
	}

	/**
	 * The classic comment form (wp-comments-post.php) refuses a reply to a parent
	 * that is missing before any plugin hook runs. A reply under a hidden author's
	 * comment must get that same refusal, or a success would reveal the comment.
	 *
	 * Row: S:refusal.no-leak classic reply.
	 *
	 * @return void
	 */
	public function test_classic_reply_to_a_hidden_parent_answers_as_missing(): void {
		global $wpdb;
		$shadow      = $this->member();
		$member      = $this->member();
		[ $wp_post ] = $this->article( $this->member(), 'Classic form' );
		$parent      = (int) wp_insert_comment(
			array(
				'comment_post_ID'  => $wp_post,
				'comment_content'  => 'Hidden voice.',
				'user_id'          => $shadow,
				'comment_approved' => 1,
			)
		);
		update_user_meta( $shadow, 'bn_shadow_banned', '1' );
		$missing = (int) $wpdb->get_var( "SELECT MAX(comment_ID) FROM {$wpdb->comments}" ) + 1000;
		wp_set_current_user( $member );
		add_filter( 'wp_is_comment_flood', '__return_false', PHP_INT_MAX );

		$submit = static function ( int $parent_id, string $text ) use ( $wp_post ): string {
			$result = wp_handle_comment_submission(
				array(
					'comment_post_ID' => $wp_post,
					'comment_parent'  => $parent_id,
					'comment'         => $text,
				)
			);
			return is_wp_error( $result ) ? $result->get_error_code() . ' ' . $result->get_error_data() . ' ' . $result->get_error_message() : 'posted';
		};
		$absent = $submit( $missing, 'Reply one.' );
		$this->assertSame( $absent, $submit( $parent, 'Reply two.' ), 'S:refusal.no-leak classic reply' );
		$this->assertStringStartsWith( 'comment_reply_to_unapproved_comment 403', $absent );

		remove_filter( 'wp_is_comment_flood', '__return_false', PHP_INT_MAX );
		wp_set_current_user( 0 );
	}

	/**
	 * The deprecated discovery_exclude_sql() stand-in returns the guest form of
	 * the read rule plus held members, and warns.
	 *
	 * @return void
	 */
	public function test_discovery_exclude_sql_stand_in(): void {
		global $wpdb;
		$this->setExpectedDeprecated( 'BuddyNext\Moderation\ModerationService::discovery_exclude_sql' );

		$plain  = $this->member();
		$shadow = $this->member();
		$held   = $this->member();
		update_user_meta( $shadow, 'bn_shadow_banned', '1' );
		update_user_meta( $held, \BuddyNext\Auth\ApprovalGuard::hold_meta_keys()[0], '1' );

		$where = buddynext_service( 'moderation' )->discovery_exclude_sql( 'ID' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = array_map( 'intval', $wpdb->get_col( "SELECT ID FROM {$wpdb->users} WHERE ID IN ( {$plain}, {$shadow}, {$held} ) {$where}" ) );
		$this->assertSame( array( $plain ), $ids );
	}
}
