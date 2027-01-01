<?php
/**
 * Shared registration policy — the single decision point for every signup door.
 *
 * BuddyNext has four ways into the community: the BuddyNext signup form, its
 * REST endpoint (which the native app uses), social login, and — when the owner
 * allows it — the WordPress core registration form. Historically only the first
 * two knew the owner's registration policy existed, so a configured allowlist,
 * a required profile field, or a terms gate simply did not apply to the others.
 *
 * This class is that policy, in one place, so a door cannot forget it.
 *
 * PURE: it never creates a user, never writes an option, never sets a cookie.
 * Creation lives in RegistrationService; sessions live in SessionIssuer.
 *
 * @package BuddyNext\Auth
 */

declare( strict_types=1 );

namespace BuddyNext\Auth;

use BuddyNext\Onboarding\InviteService;
use BuddyNext\Moderation\SafeguardService;
use BuddyNext\Profile\FieldType;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Decides whether a signup may proceed, and what data it still owes.
 */
class RegistrationPolicy {

	/**
	 * The BuddyNext signup form (renders guard tokens).
	 */
	public const SOURCE_FORM = 'form';

	/**
	 * A native app via REST (fetches guard tokens from /auth/register/config).
	 */
	public const SOURCE_APP = 'app';

	/**
	 * Social login — no form, therefore no honeypot / time-trap / human check.
	 */
	public const SOURCE_SOCIAL = 'social';

	/**
	 * The WordPress core registration form at wp-login.php.
	 */
	public const SOURCE_CORE = 'core';

	/**
	 * Sources that render a BuddyNext form and can therefore carry guard tokens.
	 *
	 * @var string[]
	 */
	public const FORM_SOURCES = array( self::SOURCE_FORM, self::SOURCE_APP );

	/**
	 * May a signup for this email proceed at all?
	 *
	 * Runs for EVERY source. This is the owner's access policy: registration
	 * mode, the invite requirement, and the allowed-domain allowlist. None of
	 * these are spam heuristics — they are decisions the owner made, and they
	 * bind on every door equally.
	 *
	 * @param string      $email        Candidate email address.
	 * @param string|null $invite_token Invite token, when one was presented.
	 * @param string      $source       One of the SOURCE_* constants.
	 * @return true|WP_Error True to proceed, WP_Error with a user-safe message.
	 */
	public function check_access( string $email, ?string $invite_token, string $source ): bool|WP_Error {
		unset( $source ); // Reserved: every source is currently gated identically.

		$mode = self::signup_mode();

		if ( 'closed' === $mode ) {
			return new WP_Error(
				'bn_reg_closed',
				__( 'Registration is closed on this community.', 'buddynext' )
			);
		}

		if ( 'invite' === $mode ) {
			$invites = new InviteService();
			$invite  = ( null !== $invite_token && '' !== $invite_token )
				? $invites->get_by_token( $invite_token )
				: null;

			if ( ! $invite ) {
				return new WP_Error(
					'bn_reg_invite',
					__( 'This community is invite-only. You need an invitation to join.', 'buddynext' )
				);
			}

			// AN INVITE IS BOUND TO THE ADDRESS IT WAS SENT TO (owner decision,
			// 2026-07-13). Refuse here, BEFORE the account exists, so a mismatch
			// leaves the invite `pending` and the real invitee can still use it.
			// Burning someone else's invite is the half of this bug that locked
			// the invitee out permanently.
			if ( ! $invites->is_for_email( $invite, $email ) ) {
				return new WP_Error(
					'bn_reg_invite_email',
					__( 'This invitation was sent to a different email address. Sign up with the address it was sent to, or ask for a new invitation.', 'buddynext' )
				);
			}
		}

		return ( new RegistrationGuard() )->check_domain( $email );
	}

	/**
	 * Whether terms consent is ON when the owner has never said either way.
	 *
	 * Derived from whether a Terms page actually exists, rather than being a fixed
	 * `true`. Both of the fixed answers are wrong in a different direction:
	 *
	 *   - Fixed ON is what shipped, and it put a permanent admin notice on EVERY
	 *     BuddyNext screen of EVERY fresh install - "consent is switched on, but no
	 *     Terms page is set" - for a feature the owner never turned on. A warning
	 *     that is present on day one, before the owner has done anything, is not a
	 *     warning; it is furniture, and it teaches people to ignore the notices that
	 *     do matter.
	 *   - Fixed OFF would silently stop collecting consent on an existing site that
	 *     HAS a Terms page and simply never touched this setting. It has been
	 *     enforcing all along on the ON default; flipping it would quietly drop a
	 *     legal gate the owner believes is up. That is far worse than a nag.
	 *
	 * Deriving it satisfies both: a fresh install has no page, so consent is off and
	 * silent; a site with a page keeps enforcing exactly as before. The two settings
	 * can no longer contradict each other in the default state, which is what the
	 * notice existed to report.
	 *
	 * An explicit choice always wins - get_option() only falls back to this when the
	 * row is absent.
	 *
	 * @since 1.1.6
	 *
	 * @return bool
	 */
	public static function terms_default(): bool {
		return (int) get_option( 'buddynext_terms_page_id', 0 ) > 0;
	}

	/**
	 * How a visitor can join: open, approval, invite or closed.
	 *
	 * The one reading of the owner's two switches. Turning WordPress registration
	 * off closes sign-up whatever the BuddyNext mode says, so enforcement
	 * (check_access) and every display of a sign-up offer agree.
	 *
	 * @since 1.3.4
	 *
	 * @return string
	 */
	public static function signup_mode(): string {
		$mode = (string) get_option( 'buddynext_reg_mode', buddynext_default_reg_mode() );
		return ( 'closed' === $mode || ! get_option( 'users_can_register' ) ) ? 'closed' : $mode;
	}

	/**
	 * Whether a visitor with no invitation can create an account here.
	 *
	 * Every guest "Sign up" offer (header Register link, guest cards, hashtag
	 * buttons, the login page link, app Sign up button) asks this, so nothing
	 * advertises a door that would answer "Registration is closed". Invite-only
	 * is false: invitees arrive through their invitation link, which still works.
	 *
	 * @since 1.3.4
	 *
	 * @return bool
	 */
	public static function public_signup_open(): bool {
		/**
		 * Filters whether guests are offered a way to sign up.
		 *
		 * @since 1.3.4
		 *
		 * @param bool   $open Whether strangers can sign up (mode open or approval).
		 * @param string $mode Signup mode from RegistrationPolicy::signup_mode().
		 */
		return (bool) apply_filters( 'buddynext_public_signup_open', in_array( self::signup_mode(), array( 'open', 'approval' ), true ), self::signup_mode() );
	}

	/**
	 * The public URL of a legal page, or '' when a visitor could not read it.
	 *
	 * "Set" is not the same as "readable". WordPress ships its Privacy Policy
	 * page as a DRAFT, and a draft (or pending, or private, or password-walled)
	 * page returns HTTP 404 to the logged-out visitor being asked to agree to it
	 * — verified with curl against a fresh install: the consent line linked
	 * "Privacy Policy" to ?page_id=3 and that URL 404s.
	 *
	 * Consent is collected from people who are not logged in, so readability is
	 * judged from their position, never from an editor's.
	 *
	 * @since 1.1.6
	 *
	 * @param int $page_id Page id, 0 when unset.
	 * @return string Permalink, or '' when the page cannot be read by a visitor.
	 */
	public static function legal_page_url( int $page_id ): string {
		$page = $page_id > 0 ? get_post( $page_id ) : null;

		// Every path returns through the filter at the bottom, including the
		// not-readable ones — otherwise a site serving its terms from somewhere
		// other than a WordPress page could never supply them.
		if ( ! $page instanceof \WP_Post || 'publish' !== $page->post_status ) {
			/** This filter is documented at the end of this method. */
			return (string) apply_filters( 'buddynext_legal_page_url', '', $page_id );
		}

		// A password-walled document is not readable before consent either.
		if ( '' !== (string) $page->post_password ) {
			/** This filter is documented at the end of this method. */
			return (string) apply_filters( 'buddynext_legal_page_url', '', $page_id );
		}

		$url = (string) get_permalink( $page );

		/**
		 * Filters the resolved URL of a legal document shown at signup.
		 *
		 * Return '' to withhold the link (the consent line then omits that
		 * document entirely and the terms gate stops binding), or a URL of your
		 * own — a site hosting its terms off-site, or behind a membership-aware
		 * router, can answer here rather than mapping a WordPress page.
		 *
		 * @since 1.1.6
		 *
		 * @param string $url     Resolved permalink, '' when not readable.
		 * @param int    $page_id The page id that was resolved.
		 */
		return (string) apply_filters( 'buddynext_legal_page_url', $url, $page_id );
	}

	/**
	 * The signup contract: everything a door must collect before creating a member.
	 *
	 * This is the same payload served by GET /auth/register/config, so a native
	 * app learns exactly the contract the web form renders — rather than guessing
	 * and being rejected as a bot.
	 *
	 * @return array{terms:bool,terms_url:string,mode:string,fields:array<int,array<string,mixed>>}
	 */
	public function requirements(): array {
		$terms_page = (int) get_option( 'buddynext_terms_page_id', 0 );

		// A TERMS GATE WITH NO TERMS IS NOT A GATE.
		//
		// `buddynext_require_terms` defaults ON and `buddynext_terms_page_id` defaults to 0,
		// so on a FRESH INSTALL — the default state of every new site — every member was
		// made to tick "I agree to the Terms of Service" where the Terms of Service was a
		// link to nothing. The template renders the checkbox with no href at all when no
		// page is set. We were demanding consent to a document that did not exist: legally
		// worthless, and insulting to the member being asked.
		//
		// So the requirement binds only when there is something to agree TO. This is the
		// same rule this wave already settled for monetization — the entitlement gates bind
		// only when a default plan exists, because an unconfigured system must not take
		// anything away. An unconfigured terms gate must not either.
		//
		// The owner is not left guessing: TermsNotice puts an admin notice on screen when
		// consent is switched on with no page behind it, so "we are not enforcing this" is
		// stated out loud rather than discovered.
		//
		// READABLE, not merely set — the same rule one step further. A terms page
		// left as a draft is exactly the "document that did not exist" this block
		// is about: the visitor asked to agree to it gets a 404. Binding the gate
		// to readability keeps the server and the signup form in lockstep, so the
		// form never drops a document the server still demands consent for.
		$terms_url     = self::legal_page_url( $terms_page );
		$require_terms = (bool) get_option( 'buddynext_require_terms', self::terms_default() ) && '' !== $terms_url;

		return array(
			'terms'        => $require_terms,
			'terms_url'    => $terms_url,
			'mode'         => (string) get_option( 'buddynext_reg_mode', buddynext_default_reg_mode() ),
			'fields'       => buddynext_service( 'profiles' )->get_registration_fields(),

			// ── What the signup form asks for ────────────────────────────────────────
			//
			// Two owner levers, and deliberately only two. This is a plugin for a site
			// owner, not a SaaS: the owner decides what their front door asks, and the
			// member is never offered a choice that fragments the product.
			//
			// The defaults are the fast door, because the member's goal is to get INTO the
			// community, not to fill in a form:
			//
			// ask_name     ON  — a community shows people's names. Facebook and LinkedIn
			// ask for this and nothing else identity-shaped.
			// ask_username OFF — nobody should have to invent a handle to join. It is
			// derived from the email, exactly as social signup already
			// does, and can be changed later in settings.
			//
			// An owner who wants the classic WordPress-shaped form (pick a username, no
			// name) turns one off and the other on. Anything BEYOND these two — extra
			// fields the owner's community actually needs — goes through the profile-field
			// system's `show_on_register`, which already works and is where that
			// flexibility belongs. We are not building a second form builder next to it.
			'ask_name'     => (bool) get_option( 'buddynext_reg_ask_name', true ),
			'ask_username' => (bool) get_option( 'buddynext_reg_ask_username', false ),
		);
	}

	/**
	 * Which requirements are still unmet by the supplied data?
	 *
	 * Returns keys, not errors. A door then decides what to do about them: a form
	 * that should have collected them rejects the submission, while social login
	 * — which cannot obtain terms consent or a custom field from an OAuth
	 * provider — parks a pending signup and finishes on a real form.
	 *
	 * @param array<string,mixed> $data Submitted signup data.
	 * @return string[] Unmet requirement keys, e.g. array( 'terms', 'bn_field_company' ).
	 */
	public function missing( array $data ): array {
		$missing = array();
		$req     = $this->requirements();

		if ( $req['terms'] && empty( $data['terms_agreed'] ) ) {
			$missing[] = 'terms';
		}

		// The submission keyed by field_key, the shape every other profile save
		// hands `buddynext_profile_field_is_active`.
		$by_field_key = array();
		foreach ( $data as $data_key => $data_value ) {
			if ( is_string( $data_key ) && str_starts_with( $data_key, 'bn_field_' ) ) {
				$by_field_key[ substr( $data_key, strlen( 'bn_field_' ) ) ] = $data_value;
			}
		}

		foreach ( $req['fields'] as $field ) {
			if ( empty( $field['is_required'] ) ) {
				continue;
			}

			// A field that does not apply to this submission (hidden by an add-on's
			// rule, or not available to a prospect) cannot be required of them - the
			// same predicate the profile save paths ask, so signup cannot dead-end on
			// a question the form never showed.
			/** This filter is documented in includes/Profile/ProfileService.php */
			if ( false === apply_filters( 'buddynext_profile_field_is_active', true, $field, $by_field_key, 0 ) ) {
				continue;
			}

			$key   = 'bn_field_' . (string) $field['field_key'];
			$value = $data[ $key ] ?? '';

			// No null branch: the ?? above already collapses a missing key to ''.
			if ( '' === $value || array() === $value ) {
				$missing[] = $key;
			}
		}

		return $missing;
	}

	/**
	 * The human label for a requirement key returned by missing().
	 *
	 * Lets a door render "Company is required." rather than leaking the internal
	 * bn_field_company key at the member.
	 *
	 * @param string $requirement Requirement key, e.g. 'bn_field_company'.
	 * @return string Field label, or the key itself when it has no definition.
	 */
	public function label_for( string $requirement ): string {
		$field_key = str_starts_with( $requirement, 'bn_field_' )
			? substr( $requirement, strlen( 'bn_field_' ) )
			: $requirement;

		foreach ( $this->requirements()['fields'] as $field ) {
			if ( (string) $field['field_key'] === $field_key ) {
				return (string) $field['label'];
			}
		}

		return $requirement;
	}

	/**
	 * Sanitize and validate the custom registration fields.
	 *
	 * @param array<string,mixed> $data Submitted signup data (bn_field_* keys).
	 * @return array<string,mixed>|WP_Error Clean values keyed by field_key, or a
	 *                                      WP_Error whose data carries a `fields`
	 *                                      map for inline display.
	 */
	public function validate_data( array $data ): array|WP_Error {
		$values = array();
		$errors = array();

		foreach ( $this->requirements()['fields'] as $field ) {
			$key = (string) $field['field_key'];
			$raw = $data[ 'bn_field_' . $key ] ?? '';

			$value = FieldType::sanitize( $field, $raw );
			if ( is_wp_error( $value ) ) {
				$errors[ 'bn_field_' . $key ] = $value->get_error_message();
				continue;
			}

			$values[ $key ] = $value;

			// Refused now: save_profile() rejects it after the account exists,
			// and signup could only drop every field the member filled in.
			if ( is_string( $value ) && FieldType::text_cap( $field ) > 0 ) {
				$bn_cap_error = buddynext_service( 'profiles' )->text_cap_errors( 0, array( $key => $value ) );
				if ( isset( $bn_cap_error[ $key ] ) ) {
					$errors[ 'bn_field_' . $key ] = $bn_cap_error[ $key ];
				}
			}
		}

		// Same reason: a blocked word or link is refused while the visitor can still correct it.
		// Before the bot check, which a correct answer passes only once. No account yet (user 0), so Pro runs no AI here.
		$text    = implode( "\n", array_filter( $values, 'is_string' ) );
		$verdict = '' !== trim( $text ) ? buddynext_service( 'safeguard' )->check_content( $text, '', 0, 0, 'create', 'profile' ) : true;
		if ( is_wp_error( $verdict ) && ! SafeguardService::is_flag_verdict( $verdict ) ) {
			$refused = buddynext_service( 'profiles' )->map_save_error_to_fields( $verdict, $values, 0 );
			if ( ! $refused ) {
				// Refused only as a whole: name the first field that has text.
				$refused = array( (string) array_key_first( array_filter( $values, static fn( $value ): bool => is_string( $value ) && '' !== trim( $value ) ) ) => $verdict->get_error_message() );
			}
			foreach ( $refused as $key => $message ) {
				$errors[ 'bn_field_' . $key ] = $message;
			}
		}

		if ( ! empty( $errors ) ) {
			return new WP_Error(
				'bn_reg_invalid_fields',
				__( 'Please correct the highlighted fields.', 'buddynext' ),
				array(
					'status' => 422,
					'fields' => $errors,
				)
			);
		}

		return $values;
	}
}
