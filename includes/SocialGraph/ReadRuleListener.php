<?php
/**
 * BuddyNext — bumps the read-rule version when who is hidden from whom changes.
 *
 * Lists that leave out members hidden from the viewer (Space rosters, mutual
 * connections) key their caches by PrivacyService::rule_version(). The rule
 * changes on a shadow ban, a suspension, a block and an approval hold, none of
 * which is a write to those lists, so without this bump a spammer stayed listed
 * until the cache expired.
 *
 * @package BuddyNext\SocialGraph
 */

declare( strict_types=1 );

namespace BuddyNext\SocialGraph;

use BuddyNext\Auth\ApprovalGuard;
use BuddyNext\Contracts\ListenerInterface;

/**
 * One version bump per read-rule write, however many lists it touches.
 */
final class ReadRuleListener implements ListenerInterface {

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
			'buddynext_account_paused',
			'buddynext_account_unpaused',
		);
		foreach ( $hooks as $hook ) {
			add_action( $hook, array( PrivacyService::class, 'rule_changed' ), 10, 0 );
		}

		// The approval hold (ApprovalGuard::held_where) is user meta: every writer (registration,
		// network join, approve, a partner's own hold key) goes through these and fires no hook of its own.
		foreach ( array( 'added_user_meta', 'updated_user_meta', 'deleted_user_meta' ) as $hook ) {
			add_action( $hook, array( $this, 'hold_changed' ), 10, 3 );
		}
	}

	/**
	 * Bump the version when a hold meta key is written.
	 *
	 * @param int|int[] $meta_id  Meta row id(s).
	 * @param int       $user_id  Member.
	 * @param string    $meta_key Meta key.
	 * @return void
	 */
	public function hold_changed( $meta_id, $user_id, $meta_key ): void {
		if ( in_array( (string) $meta_key, ApprovalGuard::hold_meta_keys(), true ) ) {
			PrivacyService::rule_changed();
		}
	}
}
