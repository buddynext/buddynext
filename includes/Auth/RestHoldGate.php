<?php
/**
 * REST mirror of the account holds that keep a member off the community.
 *
 * @package BuddyNext
 */

declare(strict_types=1);

namespace BuddyNext\Auth;

use BuddyNext\Contracts\ListenerInterface;
use BuddyNext\Core\RestRoute;
use WP_Error;
use WP_REST_Request;

/**
 * Holds a member out of buddynext(-pro)/v1 while an account hold applies.
 *
 * Two holds exist, and both were WEB-ONLY:
 *
 *   Email verification, enforcement "full" — VerificationListener::maybe_gate_unverified()
 *   Forced 2FA enrolment                   — TwoFactorService::enforce_enrolment()
 *
 * Both hang off `template_redirect`, which does not fire on a REST request. So a
 * hold the owner switched on was not merely weaker over REST; it did not exist.
 * A site that requires 2FA of its administrators was bypassed by any REST client,
 * and "full" verification — whose own setting text promises the member "cannot use
 * the community until they verify" — let an unverified member react and follow.
 * Verified before this class existed:
 *
 *     enforcement = full ; unverified member:
 *       create post     GATED (email_unverified)
 *       create comment  GATED (email_unverified)
 *       react           ALLOWED
 *       follow          ALLOWED
 *
 * Posts and comments were caught only because PostService and CommentService each
 * happen to call is_verified() themselves. That is the "restricted" tier doing its
 * job, and it works over REST precisely because it lives in the service rather
 * than in a redirect. Everything without such a call — reactions, follows,
 * connections, space joins, bookmarks, shares, media, profile edits — was open.
 *
 * ── Why here, and not on each service ────────────────────────────────────────
 *
 * A hold is not a per-feature rule; it is "this member may not use the community
 * yet". Pushing it into every service means every future service has to remember
 * it, which is the failure this class exists to end. rest_pre_dispatch is the one
 * place that sees every route before any callback runs, and PrivateCommunity
 * already proves the seam works under Application Passwords.
 *
 * Priority 11: after PrivateCommunity's anonymous gate at 10. A logged-out visitor
 * to a private community should be told to log in, not told to verify.
 *
 * ── Scope ────────────────────────────────────────────────────────────────────
 *
 * This mirrors the web holds exactly, including their escape hatches: admins are
 * never trapped, the /auth surface stays reachable so the member can verify or
 * resend, the 2FA account routes stay reachable so they can enrol, and both
 * existing filters (buddynext_gate_unverified, buddynext_enforce_2fa_enrolment)
 * are honoured so a site that opted out on web is not suddenly gated on REST.
 *
 * It deliberately does NOT gate the "restricted" verification tier. That tier
 * means "cannot post or comment", it is already enforced in the services, and it
 * already behaves identically on web and REST. Gating it here would take away
 * reactions and follows that a restricted member is entitled to.
 *
 * @since 1.0.9
 */
final class RestHoldGate implements ListenerInterface {

	/**
	 * Bind the gate ahead of every BuddyNext REST callback.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'rest_pre_dispatch', array( $this, 'gate' ), 11, 3 );

		/*
		 * Extend the same holds to a partner's REST surface through the contract
		 * that partner publishes, rather than by pattern-matching their routes.
		 *
		 * gate() above only ever inspects buddynext(-pro)/v1, so every hold was
		 * simply absent on any namespace we do not own. The card reported it for
		 * DMs; the hole is the whole mvs/v1 surface, so an unverified member under
		 * "full" enforcement could also upload media, write tags and edit their
		 * MediaVerse profile.
		 *
		 * PrivateCommunity already solved this exact problem twenty lines away and
		 * its comment invites reuse: drive the partner's OWN gate through the two
		 * filters it exposes. Widening our regex to '#^/mvs/v1/#' would mean
		 * guessing at another plugin's routing and going stale the moment they add
		 * a namespace; the filter contract is their supported seam and tracks their
		 * own coverage (they extend it to mvs-pro/v1 themselves).
		 *
		 * require_auth engages their gate at all; can_access is the verdict. Both
		 * are needed — the gate short-circuits when require_auth is false, so
		 * answering only can_access would never be consulted.
		 */
		add_filter( 'mvs_rest_require_auth', array( $this, 'partner_gate_engaged' ) );
		add_filter( 'mvs_rest_can_access', array( $this, 'partner_gate_allows' ), 10, 2 );

		// After the partner's gate (priority 10): its contract is a boolean, so it
		// can only answer a held member with its own guest wording.
		add_filter( 'rest_pre_dispatch', array( $this, 'explain_partner_refusal' ), 12, 3 );

		// Learnomy's own enrolment seam: every enrolment runs through it, including the GET enrol link.
		add_filter( 'learnomy_pre_enroll', array( $this, 'refuse_suspended_enrolment' ), 10, 4 );
		// Learnomy Pro's join seam: join links and invitations, page and REST alike.
		add_filter( 'learnomy_pro_pre_space_join', array( $this, 'refuse_suspended_space_join' ), 10, 2 );
	}

	/**
	 * Refuse a suspended member's own join through a Learnomy space link or
	 * invitation, whether or not the community is private.
	 *
	 * @param true|\WP_Error $allowed True, or an earlier refusal.
	 * @param int            $user_id Member joining.
	 * @return true|\WP_Error
	 */
	public function refuse_suspended_space_join( $allowed, $user_id = 0 ) {
		$user_id = (int) $user_id;
		if ( is_wp_error( $allowed ) || true !== $allowed || $user_id <= 0 || get_current_user_id() !== $user_id
			|| $this->is_site_admin( $user_id ) || ! $this->is_suspended( $user_id ) ) {
			return $allowed;
		}

		return \BuddyNext\Moderation\ModerationService::suspension_error( __( 'Your account is suspended, so you cannot join right now.', 'buddynext' ) );
	}

	/**
	 * Refuse a suspended member enrolling themselves in a Learnomy course.
	 *
	 * Deny by default once the enrollee is the person acting and is suspended:
	 * every source is refused except the trusted ones an admin or integration
	 * uses (manual, grant, provision, lti), and a purchase, subscription or plan membership that
	 * Learnomy recorded as paid (refusing after payment is worse; the order and
	 * refund flow owns money). A free checkout records a zero-amount purchase, so
	 * it counts as self-service. Suspension is checked directly, not through
	 * current_member_is_held(): Learnomy's enrol link is a GET, which that
	 * write-only rule lets through. Someone else acting (an instructor, an admin,
	 * a gateway webhook with no session) is never refused here.
	 *
	 * @param mixed  $can_enroll True, or an earlier WP_Error refusal (kept).
	 * @param int    $user_id    The member being enrolled.
	 * @param int    $course_id  Course.
	 * @param string $source     Learnomy enrolment source.
	 * @return mixed
	 */
	public function refuse_suspended_enrolment( $can_enroll, $user_id = 0, $course_id = 0, $source = '' ) {
		$user_id = (int) $user_id;
		if ( is_wp_error( $can_enroll ) || ! $can_enroll || $user_id <= 0 || get_current_user_id() !== $user_id
			|| $this->is_site_admin( $user_id ) || ! $this->is_suspended( $user_id )
			|| in_array( (string) $source, array( 'manual', 'grant', 'provision', 'lti' ), true )
			|| $this->learnomy_recorded_payment( $user_id, (int) $course_id, (string) $source ) ) {
			return $can_enroll;
		}

		return \BuddyNext\Moderation\ModerationService::suspension_error( __( 'Your account is suspended, so you cannot enrol in courses right now.', 'buddynext' ) );
	}

	/**
	 * Whether Learnomy holds a paid record for this enrolment: the latest completed
	 * course sale for a purchase; for a subscription, an active (not trialing or
	 * past due) charged subscription to the course; for a membership, the same to a
	 * plan that covers it (Learnomy's own plan-course map).
	 *
	 * @param int    $user_id   Member.
	 * @param int    $course_id Course.
	 * @param string $source    Enrolment source.
	 * @return bool
	 */
	private function learnomy_recorded_payment( int $user_id, int $course_id, string $source ): bool {
		if ( 'purchase' === $source && class_exists( '\Learnomy\Models\Transaction' ) ) {
			// The latest completed sale for the course: a pending order is not paid, a free checkout is 0.
			foreach ( \Learnomy\Models\Transaction::get_for_user_courses( $user_id, array( $course_id ), 5 ) as $txn ) {
				if ( 'completed' === (string) ( $txn->status ?? '' ) && empty( $txn->refund_of ) ) {
					return (float) ( $txn->amount ?? 0 ) > 0;
				}
			}
			return false;
		}
		if ( in_array( $source, array( 'subscription', 'membership' ), true ) && class_exists( '\Learnomy\Models\Subscription' ) ) {
			foreach ( \Learnomy\Models\Subscription::get_active_for_user( $user_id ) as $sub ) {
				// Paid means active and charged: a trial or a failed renewal is not a payment.
				if ( 'active' !== (string) ( $sub->status ?? '' ) || (float) ( $sub->amount ?? 0 ) <= 0
					|| \Learnomy\Models\Subscription::is_free_tier( $sub ) ) {
					continue;
				}
				// A course subscription answers 'subscription'; a paid plan enrols each covered course as 'membership'.
				$covers = 'subscription' === $source
					? (int) ( $sub->course_id ?? 0 ) === $course_id
					: (int) ( $sub->plan_id ?? 0 ) > 0 && class_exists( '\Learnomy\Models\MembershipPlanCourse' )
						&& \Learnomy\Models\MembershipPlanCourse::has_course( (int) $sub->plan_id, $course_id );
				if ( $covers && $this->learnomy_subscription_charged( (int) ( $sub->id ?? 0 ) ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Whether a subscription's payments, where Learnomy records any, include a completed charge.
	 *
	 * @param int $subscription_id Learnomy subscription.
	 * @return bool
	 */
	private function learnomy_subscription_charged( int $subscription_id ): bool {
		if ( $subscription_id <= 0 || ! class_exists( '\Learnomy\Models\Transaction' ) ) {
			return true;
		}
		$txns = \Learnomy\Models\Transaction::get_for_subscription( $subscription_id, 20 );
		foreach ( $txns as $txn ) {
			if ( 'completed' === (string) ( $txn->status ?? '' ) && empty( $txn->refund_of ) && (float) ( $txn->amount ?? 0 ) > 0 ) {
				return true;
			}
		}
		return array() === $txns; // Nothing recorded for it: the subscription row is the only record.
	}

	/**
	 * Give a held member the real reason when a partner's gate refuses them.
	 *
	 * The partner (MediaVerse) learns only "no" from partner_gate_allows(), so it
	 * answered a suspended member's DM with 401 "This community is private. Please
	 * log in" - on a public community too - and the member thought they had been
	 * signed out, with no appeal link. Its own coverage and exemptions still decide
	 * which routes are refused; this only swaps the wording for the member's hold.
	 *
	 * @param mixed           $result  Pre-dispatch result so far.
	 * @param mixed           $server  REST server (unused; part of the signature).
	 * @param WP_REST_Request $request Current request.
	 * @return mixed
	 */
	public function explain_partner_refusal( $result, $server, $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- $server is part of the rest_pre_dispatch signature.
		if ( ! $result instanceof WP_Error || 'mvs_community_private' !== $result->get_error_code()
			|| ! $request instanceof WP_REST_Request || ! $this->current_member_is_held() ) {
			return $result;
		}

		// A suspended member is held here only on a write (current_member_is_held() read the
		// real HTTP method), so a write dressed as a read (?_method=GET, a batch) still gets the notice.
		$user_id = get_current_user_id();
		return $this->suspension_refusal( $user_id, 'POST' )
			?? $this->hold_for( $user_id, RestRoute::normalize( $request ) )
			?? $result;
	}

	/**
	 * The refusal a suspended member gets on a write, or null.
	 *
	 * @param int    $user_id Member.
	 * @param string $method  HTTP method.
	 * @return WP_Error|null
	 */
	private function suspension_refusal( int $user_id, string $method ): ?WP_Error {
		if ( ! in_array( strtoupper( $method ), array( 'POST', 'PUT', 'PATCH', 'DELETE' ), true ) || ! $this->is_suspended( $user_id ) ) {
			return null;
		}

		// The established suspension error shape (code 'forbidden' + appeal_url),
		// the same one the three original service surfaces return, so a client
		// keying on appeal_url gets the link and the code does not vary by surface.
		return \BuddyNext\Moderation\ModerationService::suspension_error(
			__( 'Your account is suspended, so you cannot do that right now. You can appeal from your account.', 'buddynext' )
		);
	}

	/**
	 * Whether a partner's REST gate should engage for the current member.
	 *
	 * True as soon as any hold applies, so the partner consults can_access below.
	 * Left untouched otherwise, which keeps the partner's standalone behaviour and
	 * any other integration's answer intact.
	 *
	 * @param bool $partner_value Current value from the partner (or a prior filter).
	 * @return bool
	 */
	public function partner_gate_engaged( $partner_value ): bool {
		return $this->current_member_is_held() ? true : (bool) $partner_value;
	}

	/**
	 * Whether the current member may use a partner's REST surface.
	 *
	 * Only ever removes access — a held member is refused; everyone else keeps
	 * whatever the partner or a prior filter decided. Never widens access, so this
	 * cannot turn a private community public.
	 *
	 * @param bool  $can     Current value from the partner (or a prior filter).
	 * @param mixed $request Current REST request, or null outside one.
	 * @return bool
	 */
	public function partner_gate_allows( $can, $request = null ): bool {
		return $this->current_member_is_held() && ! self::removes_own_device( $request ) ? false : (bool) $can;
	}

	/**
	 * Whether a request only removes the member's own phone or browser from push.
	 *
	 * Signing out does this first and then drops the app's password, so a refusal here
	 * could never be repeated: the signed-out phone would go on showing the member's
	 * notifications. Each route removes the caller's own device only.
	 *
	 * @since 1.3.5
	 *
	 * @param mixed $request Current REST request, or null outside one.
	 * @return bool
	 */
	public static function removes_own_device( $request ): bool {
		return $request instanceof WP_REST_Request && 'DELETE' === $request->get_method()
			&& 1 === preg_match( '#^/(?:buddynext-pro/v1/me/push-tokens/\d+|mvs-pro/v1/push/register-device|mvs/v1/me/devices|jetonomy/v1/push/(?:register-device|subscribe))/?$#', RestRoute::normalize( $request ) );
	}

	/**
	 * Whether a hold applies to the member making this request.
	 *
	 * Route-independent, unlike hold_for(): a partner's gate asks "may this member
	 * use our surface", not "may they use this route". The auth and 2FA-enrolment
	 * carve-outs are BuddyNext routes, so they cannot apply to a partner namespace
	 * and are correctly absent here.
	 *
	 * Public so every partner wall asks the SAME question (an unverified email, a forced 2FA enrolment, an add-on's
	 * plan hold, a suspension on a write), never a second copy of it.
	 *
	 * @return bool
	 */
	public function current_member_is_held(): bool {
		if ( ! is_user_logged_in() ) {
			return false;
		}

		$user_id = get_current_user_id();

		// Same administrator carve-out gate() makes — never trap an owner out of
		// their own site.
		if ( $this->is_site_admin( $user_id ) ) {
			return false;
		}

		// Unverified email / 2FA-enrolment hold the WHOLE partner surface — a member
		// who has not finished onboarding should not read partner content either.
		// An add-on's hold (MemberHold) is a community hold too: partner content
		// (DMs, media) is community, never account or billing.
		if ( $this->has_community_hold( $user_id ) ) {
			return true;
		}

		// Suspension is a WRITE freeze — reads stay open (owner decision 3). The
		// partner gate is boolean, so scope by the actual HTTP method here: a
		// suspended member is held from a partner WRITE (a DM send, a media upload)
		// but not from a partner READ (browsing media, reading a thread). Without
		// this a suspension wrongly blocked the entire mvs/v1 surface, GETs included.
		// Only a plain GET, HEAD or OPTIONS is a read: core turns ?_method= and
		// X-HTTP-Method-Override into the real method after this point, so any
		// override counts as a write.
		if ( $this->is_suspended( $user_id ) ) {
			$method = isset( $_SERVER['REQUEST_METHOD'] )
				? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) )
				: 'GET';
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence check only.
			$override = isset( $_GET['_method'] ) || isset( $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] );

			return $override || ! in_array( $method, array( 'GET', 'HEAD', 'OPTIONS' ), true );
		}

		return false;
	}

	/**
	 * Whether a community hold applies to the member: an unverified email under "full"
	 * enforcement, a forced 2FA enrolment, or an add-on's hold. Facts only, never a
	 * display URL a filter can blank, so the gate cannot fail open.
	 *
	 * @param int $user_id Member.
	 * @return bool
	 */
	private function has_community_hold( int $user_id ): bool {
		return $this->is_unverified_under_full_enforcement( $user_id )
			|| $this->needs_2fa_enrolment( $user_id )
			|| null !== MemberHold::get( $user_id );
	}

	/**
	 * Where to send the current member to clear their community hold, or '' when none applies.
	 *
	 * Only chooses the redirect: whether a hold applies is has_community_hold(). The
	 * pages are the ones the web gates use (verify, account settings, the add-on's
	 * page); a filter that blanks one falls back to the auth hub. A suspension is not
	 * a hold here: it freezes writes only, and reading stays open (owner decision).
	 *
	 * @return string
	 */
	public function hold_page_url(): string {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 || $this->is_site_admin( $user_id ) || ! $this->has_community_hold( $user_id ) ) {
			return '';
		}
		if ( $this->is_unverified_under_full_enforcement( $user_id ) ) {
			$url = \BuddyNext\Core\PageRouter::verify_url();
		} elseif ( $this->needs_2fa_enrolment( $user_id ) ) {
			$url = \BuddyNext\Core\PageRouter::settings_url( 'account' );
		} else {
			$url = (string) ( MemberHold::get( $user_id )['url'] ?? '' );
		}

		return '' !== $url ? $url : \BuddyNext\Core\PageRouter::auth_url();
	}

	/**
	 * Whether this user runs the site. Administrators are never held, so an
	 * owner cannot be locked out of their own site; one place for the rule.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private function is_site_admin( int $user_id ): bool {
		return user_can( $user_id, 'manage_options' );
	}

	/**
	 * Whether the member is under an action-blocking suspension.
	 *
	 * Reads the canonical bn_user_suspensions table via ModerationService, the
	 * same source the web gates and moderation queue use.
	 *
	 * @param int $user_id Member.
	 * @return bool
	 */
	private function is_suspended( int $user_id ): bool {
		if ( $user_id <= 0 || ! function_exists( 'buddynext_service' ) ) {
			return false;
		}
		$moderation = buddynext_service( 'moderation' );
		return is_object( $moderation )
			&& method_exists( $moderation, 'is_suspended' )
			&& $moderation->is_suspended( $user_id );
	}

	/**
	 * Refuse a BuddyNext REST route while an account hold applies.
	 *
	 * @param mixed           $result  Pre-dispatch short-circuit, or null.
	 * @param mixed           $server  REST server (unused; part of the signature).
	 * @param WP_REST_Request $request Current request.
	 * @return mixed Unchanged result, or a 403 WP_Error.
	 */
	public function gate( $result, $server, $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- $server is part of the rest_pre_dispatch signature.
		if ( null !== $result || ! is_user_logged_in() || ! $request instanceof WP_REST_Request ) {
			return $result;
		}

		// Normalise once: WordPress dispatches routes case-insensitively, so without
		// this a held/suspended member could bypass the hold (and the write block
		// below) by changing the route's case — the same class as the private-
		// community bypass (Zoho #41763). Every lower-cased pattern below, and
		// hold_for(), then match the normalised route.
		$route = RestRoute::normalize( $request );
		if ( ! preg_match( '#^/buddynext(?:-pro)?/v1/#', $route ) ) {
			return $result;
		}

		$user_id = get_current_user_id();

		// Never trap an administrator out of their own site — the same carve-out
		// both web gates make.
		if ( $this->is_site_admin( $user_id ) ) {
			return $result;
		}

		// The auth surface is how a held member gets un-held: verify, resend,
		// check status, sign out. Refusing it would be a locked room with the key
		// inside.
		if ( preg_match( '#^/buddynext/v1/auth(?:/|$)#', $route ) ) {
			return $result;
		}

		if ( self::removes_own_device( $request ) ) {
			return $result;
		}

		// A suspended member keeps read access and the appeal flow, but is blocked
		// from every write action (follow / connect / join / create space / edit
		// profile / report / vote). Enforced here at the single REST chokepoint so
		// no write path can miss it, rather than in each service. Reads (GET) and
		// two carve-outs stay open. First, the appeal routes: the web UI posts to
		// /buddynext/v1/appeals (NOT /me/appeals — that mismatch made the appeal
		// UNREACHABLE, the locked room this class exists to avoid), so both forms
		// are allowed. Second, the 2FA-enrolment routes, so a suspended member the
		// site is also forcing into 2FA can still complete it (same reason /auth is
		// open). DM lives on the partner (MVS) surface and is held separately via
		// current_member_is_held(), which now scopes the suspension hold to writes.
		if ( ! preg_match( '#^/buddynext/v1/(?:me/)?appeals(?:/|$)#', $route )
			&& ! preg_match( '#^/buddynext/v1/account/2fa(?:/|$)#', $route ) ) {
			$suspended = $this->suspension_refusal( $user_id, $request->get_method() );
			if ( null !== $suspended ) {
				return $suspended;
			}
		}

		$hold = $this->hold_for( $user_id, $route );

		return null === $hold ? $result : $hold;
	}

	/**
	 * The hold refusal for the current member on a partner's REST route.
	 *
	 * For a partner that publishes no access filter of its own (Jetonomy), its
	 * bridge calls this from rest_pre_dispatch so the partner namespace answers
	 * a held member exactly as buddynext/v1 does: same error code, message and
	 * hold_url. The BuddyNext carve-outs (auth, 2FA enrolment, the hold's own
	 * routes) never match a partner route, so the whole partner surface is held.
	 * Suspension is not applied here: it is a write freeze the partner already
	 * honours through its own silenced-member check.
	 *
	 * @since 1.3.0
	 *
	 * @param string $route Normalised (lower-cased) partner route.
	 * @return WP_Error|null Refusal, or null when no hold applies.
	 */
	public function partner_route_refusal( string $route ): ?WP_Error {
		if ( ! is_user_logged_in() ) {
			return null;
		}

		$user_id = get_current_user_id();
		if ( $this->is_site_admin( $user_id ) ) {
			return null;
		}

		return $this->hold_for( $user_id, $route );
	}

	/**
	 * The hold that applies to this member on this route, if any.
	 *
	 * @param int    $user_id Member.
	 * @param string $route   REST route.
	 * @return WP_Error|null
	 */
	private function hold_for( int $user_id, string $route ): ?WP_Error {
		if ( $this->is_unverified_under_full_enforcement( $user_id ) ) {
			return new WP_Error(
				'buddynext_email_unverified',
				__( 'Please confirm your email address to use the community.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		if ( $this->needs_2fa_enrolment( $user_id ) ) {
			// The account 2FA routes are the enrolment flow itself — holding a
			// member out of them is the locked-room problem again.
			if ( preg_match( '#^/buddynext/v1/account/2fa(?:/|$)#', $route ) ) {
				return null;
			}

			return new WP_Error(
				'buddynext_2fa_required',
				__( 'Your role requires two-factor authentication. Set it up to continue.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		// An add-on's hold, after Free's own: identity and enrolment come first.
		$hold = MemberHold::get( $user_id );
		if ( null !== $hold && ! MemberHold::allows_route( $hold, $route ) ) {
			return new WP_Error(
				$hold['code'],
				$hold['message'],
				array(
					'status'   => 403,
					'hold_url' => $hold['url'],
				)
			);
		}

		return null;
	}

	/**
	 * Whether the member is held by "full" email-verification enforcement.
	 *
	 * @param int $user_id Member.
	 * @return bool
	 */
	private function is_unverified_under_full_enforcement( int $user_id ): bool {
		if ( 'full' !== VerificationListener::enforcement() ) {
			return false;
		}

		$verification = buddynext_service( 'verification' );
		if ( ! $verification instanceof VerificationService || $verification->is_verified( $user_id ) ) {
			return false;
		}

		/** This filter is documented in includes/Auth/VerificationListener.php */
		return (bool) apply_filters( 'buddynext_gate_unverified', true, $user_id );
	}

	/**
	 * Whether the member's role requires 2FA they have not enrolled in.
	 *
	 * @param int $user_id Member.
	 * @return bool
	 */
	private function needs_2fa_enrolment( int $user_id ): bool {
		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User
			|| ! TwoFactorService::is_required_for( $user )
			|| TwoFactorService::is_enabled( $user_id ) ) {
			return false;
		}

		/** This filter is documented in includes/Auth/TwoFactorService.php */
		return (bool) apply_filters( 'buddynext_enforce_2fa_enrolment', true, $user_id );
	}
}
