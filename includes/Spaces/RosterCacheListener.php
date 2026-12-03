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
 * Retires every cached Space roster when the read rule changes (one version bump).
 */
final class RosterCacheListener implements ListenerInterface {

	/**
	 * Hook the read-rule writes.
	 *
	 * @return void
	 */
	public function register(): void {
		// Both suspension hook families: a path may fire only one. A doubled bump is one extra cache write.
		$hooks = array(
			'buddynext_member_suspended',
			'buddynext_member_unsuspended',
			'buddynext_user_suspended',
			'buddynext_user_unsuspended',
			'buddynext_user_shadow_banned',
			'buddynext_user_shadow_ban_removed',
			'buddynext_block',
			'buddynext_unblock',
		);
		foreach ( $hooks as $hook ) {
			add_action( $hook, array( SpaceMemberService::class, 'forget_visible_rosters' ), 10, 0 );
		}
	}
}
