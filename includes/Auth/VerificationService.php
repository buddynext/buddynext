<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Email verification token management.
 *
 * Handles token creation, verification, and status checks for the
 * buddynext_email_verify feature gate.
 *
 * @package BuddyNext\Auth
 */

declare( strict_types=1 );

namespace BuddyNext\Auth;

use WP_Error;

/**
 * Manages email verification tokens stored in bn_verify_tokens.
 */
class VerificationService {

	/**
	 * Create a verification token for a user and fire the send action.
	 *
	 * Generates a 32-byte hex token, persists it to bn_verify_tokens with a
	 * 48-hour expiry, then fires the buddynext_send_verification_email action
	 * so that the listener can dispatch the email.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return string The generated token (hex, 64 chars).
	 */
	public function create_token( int $user_id ): string {
		global $wpdb;

		$token = bin2hex( random_bytes( 32 ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			$wpdb->prefix . 'bn_verify_tokens',
			array(
				'user_id'    => $user_id,
				'token'      => $token,
				'type'       => 'email_verify',
				'expires_at' => gmdate( 'Y-m-d H:i:s', strtotime( '+48 hours' ) ),
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%s', '%s' )
		);

		$token_url = add_query_arg( array( 'bn_verify' => $token ), home_url( '/' ) );

		/**
		 * Fires after a verification token is created.
		 *
		 * Listeners should send the verification email to the user.
		 *
		 * @param int    $user_id   WordPress user ID.
		 * @param string $token_url Full verification URL with token parameter.
		 */
		do_action( 'buddynext_send_verification_email', $user_id, $token_url );

		return $token;
	}

	/**
	 * Verify a token submitted by the user.
	 *
	 * Looks up the token in bn_verify_tokens, marks the user as verified via
	 * usermeta, deletes the token row, and returns the verified user ID.
	 * Returns a WP_Error when the token is not found or has expired.
	 *
	 * @param string $token The raw token string from the query parameter.
	 * @return int|WP_Error Verified user ID on success, WP_Error on failure.
	 */
	public function verify( string $token ): int|WP_Error {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, user_id, expires_at FROM {$wpdb->prefix}bn_verify_tokens
				 WHERE token = %s AND type = 'email_verify'
				 LIMIT 1",
				$token
			)
		);

		if ( null === $row ) {
			return new WP_Error(
				'invalid_token',
				__( 'The verification token is invalid.', 'buddynext' ),
				array( 'status' => 400 )
			);
		}

		if ( strtotime( (string) $row->expires_at ) <= time() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->delete(
				$wpdb->prefix . 'bn_verify_tokens',
				array( 'id' => (int) $row->id ),
				array( '%d' )
			);

			return new WP_Error(
				'expired_token',
				__( 'The verification token has expired. Please request a new one.', 'buddynext' ),
				array( 'status' => 400 )
			);
		}

		$user_id = (int) $row->user_id;

		$this->mark_verified( $user_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$wpdb->prefix . 'bn_verify_tokens',
			array( 'id' => (int) $row->id ),
			array( '%d' )
		);

		return $user_id;
	}

	/**
	 * Record that a user's email address is verified.
	 *
	 * The one place the verified state is granted, so every route into it leaves
	 * identical state and fires the same action — token redemption above, and an
	 * administrator confirming their own address without one.
	 *
	 * Capability-free on purpose: this is the primitive, and every caller is
	 * responsible for having earned the right to call it. The token path earns it by
	 * redeeming a token; the admin path earns it with `manage_options`.
	 *
	 * @since 1.1.5
	 *
	 * @param int $user_id User whose address is now verified.
	 * @return void
	 */
	public function mark_verified( int $user_id ): void {
		update_user_meta( $user_id, 'buddynext_email_verified', 1 );
		// Cleared so the account is no longer a purge candidate.
		delete_user_meta( $user_id, 'buddynext_signup_awaiting_verify' );

		/**
		 * Fires after a user's email address becomes verified.
		 *
		 * @param int $user_id Verified user ID.
		 */
		do_action( 'buddynext_user_verified', $user_id );
	}

	/**
	 * Whether this member should be shown the "Verified account" badge.
	 *
	 * Deliberately NOT `is_verified()`, which answers a different question. That one
	 * is an ACCESS gate and is generous on purpose: it returns true for everybody
	 * when the setting is off, and it grandfathers members who registered before
	 * verification was switched on, so that enabling the setting on an existing
	 * community does not lock out the community. Both of those are right for access
	 * and wrong for a badge — wiring the badge to it would put a blue check on every
	 * profile on a site that does not run verification at all.
	 *
	 * The badge is a claim of EVIDENCE, so it needs both halves to be true:
	 *
	 *   1. the site actually runs verification — the feature and its setting, which
	 *      is exactly what `VerificationListener::enforcement()` already resolves, so
	 *      the badge cannot drift from the thing that enforces it;
	 *   2. this member explicitly proved their address, i.e. carries the meta.
	 *
	 * Without (1) the badge outlives the feature: the usermeta is permanent, so every
	 * member who ever verified kept a check forever after an owner switched
	 * verification off — a claim about a test the site no longer performs, and one
	 * nobody else can earn any more.
	 *
	 * @since 1.1.5
	 *
	 * @param int $user_id WordPress user ID.
	 * @return bool
	 */
	public function has_verified_badge( int $user_id ): bool {
		if ( 'off' === VerificationListener::enforcement() ) {
			return false;
		}

		return (bool) get_user_meta( $user_id, 'buddynext_email_verified', true );
	}

	/**
	 * Check whether a user's email address is verified.
	 *
	 * Returns true immediately when verification is not required (is_required()),
	 * treating all users as verified in that mode.
	 *
	 * This is the ACCESS question. For "should this member be shown as verified",
	 * use `has_verified_badge()` — see the note there for why they differ.
	 *
	 * Site administrators always pass: an owner is never held out of their own
	 * site by a setting they control. Every gate (posting, commenting, blog
	 * activity, the full-enforcement hold, the app's /auth/status) asks this one
	 * method, so the exemption lives here once.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return bool
	 */
	public function is_verified( int $user_id ): bool {
		if ( ! self::is_required() ) {
			return true;
		}

		if ( $user_id > 0 && user_can( $user_id, 'manage_options' ) ) {
			return true;
		}

		// Explicitly verified (clicked the link, or verified during registration).
		if ( (bool) get_user_meta( $user_id, 'buddynext_email_verified', true ) ) {
			return true;
		}

		// Grandfather accounts that predate email verification being required.
		// A member who registered BEFORE the admin turned this setting on never
		// had the chance to verify and must not be retroactively locked out of
		// posting (the exact failure a BuddyBoss/BuddyPress migration hits: turn
		// the option on and every one of the imported members is blocked).
		//
		// We compare WordPress's own `user_registered` date against the moment
		// verification was enabled (buddynext_email_verify_enabled_at). Using the
		// native registration date means there is NO per-user meta to backfill,
		// so this scales to a site with any number of existing members - a
		// single O(1) option read, no mass write, no batched job.
		$enabled_at = (int) get_option( 'buddynext_email_verify_enabled_at', 0 );
		if ( $enabled_at > 0 ) {
			$user = get_userdata( $user_id );
			if ( $user instanceof \WP_User && '' !== (string) $user->user_registered ) {
				$registered = (int) strtotime( $user->user_registered . ' UTC' );
				if ( $registered > 0 && $registered < $enabled_at ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Whether this site requires new members to verify their email address.
	 *
	 * The one answer every reader asks: the Email Verification feature is the master
	 * switch, and the "Require email verification" setting stays stored while it is
	 * off, so reading the setting alone sent members to an inbox nothing was mailed to.
	 *
	 * @return bool
	 */
	public static function is_required(): bool {
		return buddynext_feature_enabled( 'verification' ) && (bool) get_option( 'buddynext_email_verify', false );
	}

	/**
	 * Forget every "signed up, still waiting to verify" marker.
	 *
	 * The markers only mean something while verification is required. When it is
	 * switched off, members carry on using the site; if it is switched on again
	 * later, markers left from the earlier period would make the stale-account
	 * cleanup treat those members as never-verified sign-ups. One bulk delete, no
	 * per-user loop.
	 *
	 * @return void
	 */
	public static function clear_awaiting_markers(): void {
		delete_metadata( 'user', 0, 'buddynext_signup_awaiting_verify', '', true );
	}

	/**
	 * Record the moment email verification was switched on.
	 *
	 * Stamps buddynext_email_verify_enabled_at once (first-write-wins) so
	 * is_verified() can grandfather every member who registered before this
	 * point. Called when the option transitions off->on and, for sites that
	 * already had it on before this release, once from Installer::maybe_upgrade().
	 *
	 * @return void
	 */
	public static function mark_verification_enabled(): void {
		if ( (int) get_option( 'buddynext_email_verify_enabled_at', 0 ) > 0 ) {
			return;
		}
		// Non-autoloaded: read only inside is_verified(), not on every request.
		update_option( 'buddynext_email_verify_enabled_at', time(), false );
	}

	/**
	 * Send (or re-send) a verification email for a user.
	 *
	 * Deletes any existing pending token for the user, then calls create_token()
	 * to generate a fresh one and trigger the send action.
	 *
	 * Refuses only a member who has GENUINELY verified — the usermeta — and
	 * deliberately not `is_verified()`, which was the check here and was the wrong
	 * question. `is_verified()` is the ACCESS gate: it grandfathers everyone who
	 * registered before verification was switched on, so that enabling the setting
	 * on an existing community does not lock that community out.
	 *
	 * Asking it here meant that on any site which turned verification on after
	 * launch, the entire existing membership — the owner and every admin included —
	 * was told "your email address is already verified" and refused a link. They had
	 * proved nothing, could not earn the verified badge, and there was no route to
	 * it: the only thing that grants the meta is clicking a token, and the only
	 * thing that issues a token declined.
	 *
	 * The grandfather rule is about access, not about who proved what. This method
	 * answers "do you still need to prove your address?", so it reads the evidence —
	 * the same distinction `has_verified_badge()` draws.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return string|WP_Error The new token on success, WP_Error when already verified.
	 */
	public function resend( int $user_id ): string|WP_Error {
		if ( (bool) get_user_meta( $user_id, 'buddynext_email_verified', true ) ) {
			return new WP_Error(
				'already_verified',
				__( 'Your email address is already verified.', 'buddynext' ),
				array( 'status' => 400 )
			);
		}

		$this->drop_tokens( $user_id );

		return $this->create_token( $user_id );
	}

	/**
	 * Delete the confirmation links a member still has open.
	 *
	 * @since 1.3.5
	 *
	 * @param int $user_id WordPress user ID.
	 * @return void
	 */
	public function drop_tokens( int $user_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$wpdb->prefix . 'bn_verify_tokens',
			array(
				'user_id' => $user_id,
				'type'    => 'email_verify',
			),
			array( '%d', '%s' )
		);
	}
}
