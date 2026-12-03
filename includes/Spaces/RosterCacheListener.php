<?php
/**
 * BuddyNext — Space roster cache invalidation on read-rule changes.
 *
 * A Space roster leaves out members hidden from the viewer (PrivacyService read
 * rule). The rule changes on a shadow ban, a suspension and a block, none of
 * which is a membership write, so without these busts a spammer stayed on every
 * roster until the cache expired.
 *
 * @package BuddyNext\Spaces
 */

declare( strict_types=1 );

namespace BuddyNext\Spaces;

use BuddyNext\Contracts\ListenerInterface;

/**
 * Retires the cached rosters of every Space a member belongs to when the read
 * rule about them changes.
 */
final class RosterCacheListener implements ListenerInterface {

	/**
	 * Hook the read-rule writes.
	 *
	 * @return void
	 */
	public function register(): void {
		// Each fires the member id first. Both suspension hook families: a path may fire only one.
		$hooks = array(
			'buddynext_member_suspended',
			'buddynext_member_unsuspended',
			'buddynext_user_suspended',
			'buddynext_user_unsuspended',
			'buddynext_user_shadow_banned',
			'buddynext_user_shadow_ban_removed',
		);
		foreach ( $hooks as $hook ) {
			add_action( $hook, array( $this, 'forget' ), 10, 1 );
		}

		// buddynext_block / buddynext_unblock fire ( blocker_id, blocked_id ): both sides' rosters change.
		add_action( 'buddynext_block', array( $this, 'forget_pair' ), 10, 2 );
		add_action( 'buddynext_unblock', array( $this, 'forget_pair' ), 10, 2 );
	}

	/**
	 * Retire the rosters of the member's Spaces.
	 *
	 * @param int $user_id Member.
	 * @return void
	 */
	public function forget( $user_id ): void {
		( new SpaceMemberService() )->forget_rosters_of( (int) $user_id );
	}

	/**
	 * Retire the rosters of both members in a block.
	 *
	 * @param int $blocker_id Blocker.
	 * @param int $blocked_id Blocked.
	 * @return void
	 */
	public function forget_pair( $blocker_id, $blocked_id ): void {
		$this->forget( (int) $blocker_id );
		$this->forget( (int) $blocked_id );
	}
}
