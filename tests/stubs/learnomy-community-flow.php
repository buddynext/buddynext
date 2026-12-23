<?php
/**
 * Stand-in for Learnomy's switch, for a test site without Learnomy.
 *
 * @package BuddyNext\Tests
 */

declare( strict_types=1 );

namespace Learnomy;

if ( ! function_exists( __NAMESPACE__ . '\follows_community_flow' ) ) {
	/**
	 * As Learnomy 2.5.0 ships it: off unless the owner's filter says otherwise.
	 *
	 * @return bool
	 */
	function follows_community_flow(): bool {
		return (bool) apply_filters( 'learnomy_follow_community_flow', false );
	}
}
