<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Cache-bust hooks for the Explore decks.
 *
 * @package BuddyNext\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Feed;

use BuddyNext\Contracts\ListenerInterface;

/**
 * Keeps the Explore decks from lying about the things that matter.
 *
 * The decks are cached per viewer with a short TTL, which is fine for a discovery
 * surface — except for a few events, where waiting out a TTL is not a delay, it is a bug:
 *
 *   A BLOCK. Blocking somebody and then being shown their posts for the next five
 *   minutes is the block failing at the only job it has. This is a safety control, not a
 *   preference, and it has to bite on the very next page load.
 *
 *   A MEMBER'S OWN NEW POST. Posting and not seeing it on the landing surface reads as
 *   the post having been lost, and the member posts it again.
 *
 *   CONTENT THAT WAS TAKEN AWAY. A post made private, deleted or hidden, a Space made
 *   private, a member suspended: the deck holds the text itself, so until it is busted
 *   it still shows people what they may no longer read.
 *
 * Space creation and new members bust it too, for the same reason in a milder form: a
 * discovery surface that does not show the thing that was just created is not
 * discovering anything.
 */
class ExploreListener implements ListenerInterface {

	/**
	 * Register the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		foreach (
			array(
				'buddynext_block',
				'buddynext_unblock',
				'buddynext_post_created',
				'buddynext_space_created',
				'user_register',
				// A Private account switch changes whose posts discovery may show.
				'buddynext_user_search_visibility_changed',
				// Content, a Space or a member that may no longer be shown (or may be shown again).
				'buddynext_post_updated',
				'buddynext_post_deleted',
				'buddynext_post_auto_hidden',
				'buddynext_post_restored',
				'buddynext_post_approved',
				'buddynext_post_rejected',
				'buddynext_space_updated',
				'buddynext_space_archived',
				'buddynext_space_unarchived',
				'buddynext_space_deleted',
				'buddynext_user_suspended',
				'buddynext_user_unsuspended',
				'buddynext_user_shadow_banned',
				'buddynext_user_shadow_ban_removed',
				'buddynext_account_paused',
				'buddynext_account_unpaused',
				'deleted_user',
			) as $hook
		) {
			add_action( $hook, array( $this, 'flush' ), 10, 0 );
		}
	}

	/**
	 * Bust every cached Explore deck.
	 *
	 * @return void
	 */
	public function flush(): void {
		ExploreService::flush_decks();
	}
}
