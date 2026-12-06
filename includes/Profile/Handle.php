<?php
/**
 * BuddyNext — the public member handle.
 *
 * The handle is the string members type after an `@` to mention someone. It is
 * NOT a BuddyNext concept: it is WordPress's `user_nicename`, the field core
 * designates as a user's public slug. This class does not invent an alphabet — it
 * states the one `sanitize_title()` already produces, so that a handle is
 * mentionable exactly when WordPress itself would have written it.
 *
 * That matters because the contract is shared. The feed parser, the comment
 * parser, the composer typeahead, and every partner that renders mentions
 * (Jetonomy, Learnomy, Eventonomy) must agree on where a handle ends, or the
 * client offers a mention the server cannot resolve. Standardising on core's own
 * nicename rules means a partner needs nothing from BuddyNext to agree: it reads
 * `user_nicename` like everyone else and is correct by construction.
 *
 * The set is deliberately NARROW — no `@`, no `.`, no `+` — and that is core's
 * choice, not ours. Widening it to admit an `@` would make every email address in
 * a post a mention attempt ("email me at name@example.com"), a site-wide failure
 * far worse than the imported-data problem such a change would try to solve.
 *
 * A nicename outside this set cannot be produced by WordPress or by BuddyNext;
 * it only arrives by a direct database write, which is what a migration from
 * another platform does. Such a member is silently unmentionable until their
 * nicename is normalised — see the `handles` WP-CLI command.
 *
 * @package BuddyNext\Profile
 */

declare( strict_types=1 );

namespace BuddyNext\Profile;

/**
 * The handle character contract, shared by every producer and consumer.
 */
final class Handle {

	/**
	 * Characters a handle may contain, as a regex character-class body.
	 *
	 * The output alphabet of `sanitize_title()` minus `%`: core percent-encodes
	 * some input, and a `%` in a nicename stops every mention parser just as an
	 * `@` does. Keeping `%` out of the set is what makes "safe" mean "mentionable"
	 * rather than merely "core-produced".
	 *
	 * @var string
	 */
	public const CHARSET = 'a-zA-Z0-9_-';

	/**
	 * The mention-matching pattern: an `@` followed by a handle.
	 *
	 * The single definition. Every PHP parser calls this; the composer typeahead
	 * receives {@see self::CHARSET} from PHP rather than repeating it in JS.
	 *
	 * The leading look-behind is what separates a mention from an email address.
	 * A mention's `@` always opens a token, so it is preceded by the start of the
	 * string or by something that is not part of a word; an email address's `@`
	 * is always preceded by its local part. Without this, `support@example.com`
	 * was read as a mention of `example` — which broke in BOTH directions at
	 * once, because this pattern has four consumers:
	 *
	 *   - the renderer, which sliced the address into three pieces and linked the
	 *     middle one to a member profile that does not exist (a 404 in the most
	 *     -read posts on a site, since addresses live in welcome/FAQ copy);
	 *   - the post, comment and Jetonomy mention parsers, which NOTIFIED whoever
	 *     owns that local-part that they had been mentioned in a post that never
	 *     mentioned them.
	 *
	 * The second half is the one nobody reported and the reason this fix belongs
	 * here rather than in the renderer: one pattern, one place, all four callers.
	 *
	 * A `.` is excluded alongside word characters so a dotted local part
	 * (`first.last@example.com`) is not mistaken for a mention either.
	 *
	 * @return string A PCRE pattern with the unicode flag.
	 */
	public static function mention_regex(): string {
		return '/(?<![\w.])@([' . self::CHARSET . ']+)/u';
	}

	/**
	 * Shortest handle a member may claim.
	 *
	 * Three, which is what the shortest real handles need (`ana`, `bob`) and what
	 * LinkedIn allows. Twitter is 4 and Facebook 5; WordPress itself enforces no
	 * minimum at all, which is how a one-character handle gets in. Measured on a
	 * live install before choosing: zero members were under 3, so the floor costs
	 * nobody their existing handle.
	 *
	 * @since 1.1.6
	 * @var int
	 */
	public const MIN_LENGTH = 3;

	/**
	 * Longest handle a member may claim.
	 *
	 * Thirty — Instagram and Mastodon's limit, and comfortably inside the hard
	 * ceiling that actually matters: `wp_users.user_nicename` is varchar(50), so
	 * anything longer is truncated by MySQL rather than refused, which would leave
	 * the handle and the URL disagreeing. The longest nicename on the install this
	 * was measured against is 23.
	 *
	 * Not set to 50: a handle that long is unreadable in a mention, wraps in the
	 * directory, and makes a URL nobody can share by voice. The column is the
	 * ceiling, not the target.
	 *
	 * @since 1.1.6
	 * @var int
	 */
	public const MAX_LENGTH = 30;

	/**
	 * Whether a handle is one a member may claim — safe AND correctly sized.
	 *
	 * Charset and length in one answer. is_safe() covers the first — can the
	 * mention parsers round-trip this — and this adds the bounds, so every writer
	 * asks one question instead of two and cannot answer them differently.
	 *
	 * @since 1.1.6
	 *
	 * @param string $handle Handle without a leading `@`.
	 * @return true|\WP_Error True, or the reason it cannot be used.
	 */
	public static function validate( string $handle ): bool|\WP_Error {
		$length            = strlen( $handle );
		list( $min, $max ) = self::bounds();

		if ( $length < (int) $min ) {
			return new \WP_Error(
				'handle_too_short',
				sprintf(
					/* translators: %d: minimum number of characters. */
					_n( 'Your handle must be at least %d character.', 'Your handle must be at least %d characters.', (int) $min, 'buddynext' ),
					(int) $min
				),
				array( 'status' => 422 )
			);
		}

		if ( $length > (int) $max ) {
			return new \WP_Error(
				'handle_too_long',
				sprintf(
					/* translators: %d: maximum number of characters. */
					_n( 'Your handle can be at most %d character.', 'Your handle can be at most %d characters.', (int) $max, 'buddynext' ),
					(int) $max
				),
				array( 'status' => 422 )
			);
		}

		if ( ! self::is_safe( $handle ) ) {
			return new \WP_Error(
				'handle_unusable_characters',
				__( 'Handles can use letters, numbers, hyphens and underscores only.', 'buddynext' ),
				array( 'status' => 422 )
			);
		}

		return true;
	}

	/**
	 * The handle length bounds, [ min, max ], after the owner's filter.
	 *
	 * @return array{0:int,1:int}
	 */
	public static function bounds(): array {
		/**
		 * Filter the handle length bounds.
		 *
		 * The CHARSET is deliberately not filterable — it is the mention parser's
		 * contract, and widening it produces handles nobody can @mention. Length
		 * is a judgement call, so it is the owner's.
		 *
		 * @since 1.1.6
		 *
		 * @param array{0:int,1:int} $bounds [ min, max ].
		 */
		list( $min, $max ) = (array) apply_filters(
			'buddynext_handle_length_bounds',
			array( self::MIN_LENGTH, self::MAX_LENGTH )
		);
		return array( (int) $min, (int) $max );
	}

	/**
	 * The one sentence every handle field shows: the real bounds and CHARSET.
	 *
	 * @return string Translated hint.
	 */
	public static function hint(): string {
		list( $min, $max ) = self::bounds();
		return sprintf(
			/* translators: 1: minimum characters, 2: maximum characters. */
			__( '%1$d-%2$d characters: letters, numbers, hyphens and underscores.', 'buddynext' ),
			$min,
			$max
		);
	}

	/**
	 * Whether a handle can survive a round trip through the mention parsers.
	 *
	 * An empty handle is NOT safe: there is nothing to type after the `@`.
	 *
	 * @param string $handle Handle to test, without a leading `@`.
	 * @return bool
	 */
	public static function is_safe( string $handle ): bool {
		if ( '' === $handle ) {
			return false;
		}

		return 1 === preg_match( '/\A[' . self::CHARSET . ']+\z/', $handle );
	}

	/**
	 * The mentionable form of a handle.
	 *
	 * `sanitize_title()` is the same function core runs on every nicename it
	 * writes, so a repaired handle is indistinguishable from one WordPress would
	 * have made itself — which is the point: the repair returns the row to the
	 * standard rather than layering a BuddyNext-specific override on top of it.
	 *
	 * Returns an empty string when nothing usable survives (a handle of only
	 * foreign characters) — callers must treat that as "cannot repair
	 * automatically" rather than writing an empty nicename, which would break the
	 * member's profile URL entirely.
	 *
	 * @param string $handle Handle to repair, without a leading `@`.
	 * @return string A safe handle, or '' when none can be derived.
	 */
	/**
	 * The account a typed identifier names (invite, media lookup): an email, a username, or
	 * anything resolve() accepts, old handles and user-{id} included. Sign-in uses the narrower
	 * user_for_sign_in().
	 *
	 * A real username wins over a handle. A leading @ is ignored. Null when nothing matches.
	 *
	 * @param string $identifier What the member typed.
	 * @return \WP_User|null
	 */
	public static function user_for_identifier( string $identifier ): ?\WP_User {
		if ( is_email( $identifier ) ) {
			$user = get_user_by( 'email', $identifier );
		} else {
			$user = get_user_by( 'login', $identifier ) ?: self::resolve( ltrim( $identifier, '@' ) );
		}
		return $user instanceof \WP_User ? $user : null;
	}

	/**
	 * The account a sign-in name belongs to: an email, a username, or the member's current
	 * handle. Not user-{id} and not an old handle, which only mentions and URLs still answer to.
	 * The one rule for every sign-in path: BuddyNext's form, the app and wp-login.php.
	 *
	 * A real username wins over a handle, so signing in never depends on another member's
	 * handle. A leading @ is ignored. Null when nothing matches.
	 *
	 * @param string $identifier What the member typed.
	 * @return \WP_User|null
	 */
	public static function user_for_sign_in( string $identifier ): ?\WP_User {
		if ( is_email( $identifier ) ) {
			$user = get_user_by( 'email', $identifier );
		} else {
			$user = get_user_by( 'login', $identifier ) ?: self::current_holder( ltrim( $identifier, '@' ) );
		}
		return $user instanceof \WP_User ? $user : null;
	}

	/**
	 * The member whose handle this is right now: a custom profile slug, or a nicename.
	 *
	 * @param string $handle Handle, without a leading @.
	 * @return \WP_User|null
	 */
	private static function current_holder( string $handle ): ?\WP_User {
		$handle = sanitize_title( $handle );
		if ( '' === $handle ) {
			return null;
		}
		// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		$by_meta = get_users(
			array(
				'meta_key'   => 'bn_profile_slug',
				'meta_value' => $handle,
				'number'     => 1,
			)
		);
		// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		if ( ! empty( $by_meta ) ) {
			return $by_meta[0];
		}
		$by_slug = get_user_by( 'slug', $handle );
		return $by_slug instanceof \WP_User ? $by_slug : null;
	}

	/**
	 * Let a member sign in anywhere with the handle the community shows them.
	 *
	 * A login with a dot (qa.dot.check) has the handle qa-dot-check, because
	 * WordPress builds the nicename with sanitize_title(). BuddyNext's own sign-in
	 * already resolves a handle (user_for_sign_in()); this `authenticate` filter
	 * covers wp-login.php, wp_authenticate() and theme or third-party forms. It
	 * runs after core's username and email checks (priority 20), only when they
	 * found no such user, and checks the password through core for the member the
	 * handle names, so every later gate (blocked IP, approval, 2FA) still applies.
	 *
	 * Only the member's current handle signs in - not user-{id} or an
	 * old handle - and any failure returns core's original error, because core's
	 * wrong-password message names the login and would reveal it for a handle.
	 *
	 * @param \WP_User|\WP_Error|null $user     Result so far.
	 * @param string                  $username As typed.
	 * @param string                  $password As typed.
	 * @return \WP_User|\WP_Error|null
	 */
	public static function authenticate( $user, $username, $password ) {
		if ( ! is_wp_error( $user ) || 'invalid_username' !== $user->get_error_code() || is_email( (string) $username ) ) {
			return $user;
		}
		$member = self::current_holder( ltrim( (string) $username, '@' ) );
		if ( ! $member instanceof \WP_User ) {
			return $user;
		}
		$signed_in = wp_authenticate_username_password( null, $member->user_login, (string) $password );
		return $signed_in instanceof \WP_User ? $signed_in : $user;
	}

	/**
	 * The member a handle refers to, or null.
	 *
	 * The exact inverse of {@see \BuddyNext\Core\PageRouter::member_handle()}, and
	 * it has to be: that method decides the handle every surface DISPLAYS and the
	 * typeahead OFFERS, so anything resolving a typed handle must ask the same
	 * question in reverse. The three mention parsers each used
	 * `get_user_by( 'login', ... )` instead, which silently disagrees whenever a
	 * login differs from a nicename — a space, a capital, a dot, an email, or any
	 * member with a custom slug. WordPress permits all of those in a login.
	 *
	 * The failure was invisible: the linkifier resolves through PageRouter and so
	 * produced a WORKING profile link, while the notification lookup found nobody
	 * and the mentioned member was simply never told.
	 *
	 * Order mirrors PageRouter::resolve_user() — custom slug, reserved user-{id},
	 * then nicename — with a final user_login attempt so any mention that resolved
	 * before this change still resolves.
	 *
	 * @param string $handle Handle as typed, without a leading `@`.
	 * @return \WP_User|null
	 */
	public static function resolve( string $handle ): ?\WP_User {
		if ( '' === $handle ) {
			return null;
		}

		// 1. Custom slug set by the member — takes precedence exactly as it does
		// when the handle is rendered.
		// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		$by_meta = get_users(
			array(
				'meta_key'   => 'bn_profile_slug',
				'meta_value' => $handle,
				'number'     => 1,
			)
		);
		// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		if ( ! empty( $by_meta ) && $by_meta[0] instanceof \WP_User ) {
			return $by_meta[0];
		}

		// 2. Reserved "user-{id}" pattern.
		if ( 1 === preg_match( '/\Auser-(\d+)\z/', $handle, $m ) ) {
			$by_id = get_user_by( 'ID', (int) $m[1] );
			if ( $by_id instanceof \WP_User ) {
				return $by_id;
			}
		}

		// 3. user_nicename — what member_handle() falls back to.
		$by_slug = get_user_by( 'slug', $handle );
		if ( $by_slug instanceof \WP_User ) {
			return $by_slug;
		}

		// 4. A handle this member USED to hold. Renaming must not silently break
		// every mention and link written before the rename — and because
		// is_slug_available() refuses a used handle to everyone else, an old
		// mention can never start pointing at a different person.
		$previous_owner = self::linked_previous_owner( $handle );
		if ( $previous_owner instanceof \WP_User ) {
			return $previous_owner;
		}

		// 5. user_login, so a mention that worked before this change still does.
		// Never reached for a handle any BuddyNext surface displayed.
		$login = sanitize_user( $handle, true );
		if ( '' === $login ) {
			return null;
		}

		$by_login = get_user_by( 'login', $login );

		return $by_login instanceof \WP_User ? $by_login : null;
	}

	/**
	 * The mentionable form of a handle.
	 *
	 * `sanitize_title()` is the same function core runs on every nicename it
	 * writes, so a repaired handle is indistinguishable from one WordPress would
	 * have made itself — which is the point: the repair returns the row to the
	 * standard rather than layering a BuddyNext-specific override on top of it.
	 *
	 * Returns an empty string when nothing usable survives (a handle of only
	 * foreign characters) — callers must treat that as "cannot repair
	 * automatically" rather than writing an empty nicename, which would break the
	 * member's profile URL entirely.
	 *
	 * @param string $handle Handle to repair, without a leading `@`.
	 * @return string A safe handle, or '' when none can be derived.
	 */
	public static function make_safe( string $handle ): string {
		$safe = (string) preg_replace(
			'/[^' . self::CHARSET . ']/',
			'',
			sanitize_title( $handle )
		);

		return self::is_safe( $safe ) ? $safe : '';
	}

	/**
	 * User meta holding every handle this member has previously used.
	 *
	 * @since 1.1.6
	 * @var string
	 */
	public const HISTORY_META = 'bn_previous_handles';

	/**
	 * Set a member's handle — the ONE place a handle is written.
	 *
	 * A handle is one value with two homes. `bn_profile_slug` is what BuddyNext
	 * reads; `user_nicename` is what WordPress reads — author archives, the REST
	 * `slug` field, the admin Users list. They used to be written independently,
	 * so a member with a custom slug had TWO live public identities and the two
	 * screens disagreed about who they were: BuddyNext showed @simmy while
	 * wp-admin showed sim_member. Writing both here is what makes them one.
	 *
	 * The old handle is recorded before it is replaced. Until now, old mentions
	 * and shared links survived a rename only because user_nicename happened to
	 * stay put — moving it removes that accident, so the history replaces it with
	 * something deliberate: resolve() reads it, and is_slug_available() refuses
	 * it to everyone else, which also closes the case where Alice renames, Bob
	 * takes @alice, and every old mention of Alice silently becomes a mention of
	 * Bob.
	 *
	 * Callers must have already checked availability — this writes, it does not
	 * adjudicate. It re-validates the handle itself because a write path that
	 * trusts its callers is one refactor away from being wrong.
	 *
	 * The reserved-names list is re-checked here for the same reason, but only
	 * for a handle the member does not already hold: the list gates claims, so
	 * a legacy @support keeps their handle (and HandleRepair can reconcile it).
	 *
	 * @since 1.1.6
	 * @since 1.3.0 Added $is_admin_actor; refuses a newly claimed reserved handle.
	 *
	 * @param int    $user_id        Member.
	 * @param string $handle         New handle, already sanitized.
	 * @param bool   $is_admin_actor True when a site administrator assigns it
	 *                               (impersonation words allowed).
	 * @return true|\WP_Error
	 */
	public static function set( int $user_id, string $handle, bool $is_admin_actor = false ): bool|\WP_Error {
		$handle = sanitize_title( $handle );
		$valid  = self::validate( $handle );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User ) {
			return new \WP_Error( 'no_user', __( 'No account found.', 'buddynext' ), array( 'status' => 404 ) );
		}

		// Both identities the member is leaving behind. They are normally the same
		// string, but a row written before 1.1.6 has a bn_profile_slug that never
		// reached user_nicename — and that nicename has been a working profile and
		// author-archive URL the whole time. Overwriting it without recording it
		// would break links this class exists to keep alive.
		$previous = array( self::current( $user_id ), (string) $user->user_nicename );

		if ( ! in_array( $handle, $previous, true )
			&& \BuddyNext\Core\PageRouter::is_reserved_profile_slug( $handle, $is_admin_actor ) ) {
			return self::reserved_error();
		}

		// Refuse a handle that is spoken for BEFORE writing anything. Detecting the
		// clash afterwards was not enough: wp_update_user() had already stored
		// `taken-2` by the time the guard below saw it, so a member who lost a race
		// - or any legacy row the reconcile pass touches - was left wearing a handle
		// nobody chose, on a URL they had been sharing, with the two fields further
		// apart than when we started.
		$owner = get_user_by( 'slug', $handle );
		if ( $owner instanceof \WP_User && (int) $owner->ID !== $user_id ) {
			return self::taken_error();
		}

		// Another member's username, as PageRouter::slug_refusal() refuses it.
		$login_owner = get_user_by( 'login', $handle );
		if ( $login_owner instanceof \WP_User && (int) $login_owner->ID !== $user_id ) {
			return self::taken_error();
		}

		$reserved = self::previous_owner( $handle );
		if ( $reserved instanceof \WP_User && (int) $reserved->ID !== $user_id ) {
			return self::taken_error();
		}

		update_user_meta( $user_id, 'bn_profile_slug', $handle );

		// Keep WordPress's own idea of this member in step. wp_update_user()
		// de-duplicates a nicename by appending -2, which would silently hand the
		// member a handle they did not choose — availability was already checked,
		// so that path means something is wrong and the caller should hear about
		// it rather than have it papered over.
		if ( $user->user_nicename !== $handle ) {
			$updated = wp_update_user(
				array(
					'ID'            => $user_id,
					'user_nicename' => $handle,
				)
			);

			if ( is_wp_error( $updated ) ) {
				return $updated;
			}

			$fresh = get_userdata( $user_id );
			if ( $fresh instanceof \WP_User && $fresh->user_nicename !== $handle ) {
				// Something claimed the handle between the check above and this write.
				// Put the member back exactly as they were rather than leaving them on
				// core's `-2` suffix with a meta row that disagrees with it.
				wp_update_user(
					array(
						'ID'            => $user_id,
						'user_nicename' => $user->user_nicename,
					)
				);
				update_user_meta( $user_id, 'bn_profile_slug', $previous[0] );
				clean_user_cache( $user_id );

				return new \WP_Error(
					'handle_not_applied',
					__( 'That handle could not be applied. Please try another.', 'buddynext' ),
					array( 'status' => 409 )
				);
			}
		}

		self::remember( $user_id, $previous, $handle );
		clean_user_cache( $user_id );

		return true;
	}

	/**
	 * The refusal for a handle another member holds (or held).
	 *
	 * @since 1.3.0
	 *
	 * @return \WP_Error
	 */
	public static function taken_error(): \WP_Error {
		return new \WP_Error(
			'handle_taken',
			__( 'That handle is already taken.', 'buddynext' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * The refusal for a reserved word (a route or a staff-sounding name).
	 *
	 * Says it is reserved, not taken: "taken" sends a member looking for a free
	 * variant of a name nobody may use. The list itself is not named.
	 *
	 * @since 1.3.0
	 *
	 * @return \WP_Error
	 */
	public static function reserved_error(): \WP_Error {
		return new \WP_Error(
			'handle_reserved',
			__( 'That handle is reserved. Please choose another.', 'buddynext' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * The handle a member gets when no one has chosen one: their username, made
	 * URL-safe the way WordPress makes a nicename, or user-{id} when nothing of
	 * the username survives (a username in a non-Latin script).
	 *
	 * A username that is an email address is never used: core would publish
	 * jane-doeexample-com in every profile URL and mention, which is the address.
	 * Such a member gets name_handle() instead.
	 *
	 * @since 1.3.0
	 * @since 1.3.1 Email usernames get a name-based handle.
	 *
	 * @param \WP_User $user Member.
	 * @return string
	 */
	public static function default_for( \WP_User $user ): string {
		$login = (string) $user->user_login;
		if ( ! is_email( $login ) ) {
			// The way core derives a nicename: strict ASCII username, then a slug.
			$safe = sanitize_title( sanitize_user( mb_substr( $login, 0, 50 ), true ) );
			return true === self::validate( $safe ) ? $safe : 'user-' . (int) $user->ID;
		}

		return self::name_default( $user );
	}

	/**
	 * The name-based handle for a member: name_handle() over their display name,
	 * then first and last name.
	 *
	 * @since 1.3.1
	 *
	 * @param \WP_User $user Member.
	 * @return string
	 */
	public static function name_default( \WP_User $user ): string {
		$user_id = (int) $user->ID;

		return self::name_handle(
			array(
				(string) $user->display_name,
				trim( get_user_meta( $user_id, 'first_name', true ) . ' ' . get_user_meta( $user_id, 'last_name', true ) ),
			),
			(string) $user->user_login,
			(string) $user->user_email,
			$user_id
		);
	}

	/**
	 * A free handle built from the first usable name, or user-{id}.
	 *
	 * A name is skipped when it holds an `@`, when it is just the username (core
	 * copies the login into display_name when no name is given), or when its slug
	 * is the whole address. A name that happens to equal the address's local part
	 * is still the member's own name and is used (owner decision, 2026-12-03).
	 *
	 * @since 1.3.1
	 *
	 * @param string[] $names   Candidate names, best first.
	 * @param string   $login   Username.
	 * @param string   $email   Email address.
	 * @param int      $user_id Member the handle is for.
	 * @return string
	 */
	public static function name_handle( array $names, string $login, string $email, int $user_id ): string {
		foreach ( $names as $name ) {
			$name = trim( (string) $name );
			if ( '' === $name || str_contains( $name, '@' ) || $name === $login ) {
				continue;
			}
			$base = trim( substr( sanitize_title( sanitize_user( $name, true ) ), 0, self::MAX_LENGTH - 4 ), '-' );
			if ( true !== self::validate( $base ) || self::is_email_derived( $base, '', $email ) || ( is_email( $login ) && self::is_email_derived( $base, '', $login ) ) ) {
				continue;
			}
			// shortcut: tries -2 to -20 only; a twenty-first same-name member gets user-{id}.
			for ( $n = 1; $n <= 20; $n++ ) {
				$candidate = 1 === $n ? $base : $base . '-' . $n;
				if ( \BuddyNext\Core\PageRouter::is_slug_available( $candidate, $user_id ) ) {
					return $candidate;
				}
			}
		}

		return 'user-' . $user_id;
	}

	/**
	 * Whether a handle was built from the member's email address.
	 *
	 * True for a handle holding an `@`, and for the slug core makes of the address
	 * (or, when the username is an address, of the username and its local part),
	 * with or without core's -2 de-duplication suffix. The local part counts only
	 * when the username is an email: a username like `bob` is the member's own
	 * choice even when their address happens to start the same way.
	 *
	 * @since 1.3.1
	 *
	 * @param string $handle Handle to test.
	 * @param string $login  The member's username.
	 * @param string $email  The member's email address.
	 * @return bool
	 */
	public static function is_email_derived( string $handle, string $login, string $email ): bool {
		if ( '' === $handle ) {
			return false;
		}
		if ( str_contains( $handle, '@' ) ) {
			return true;
		}

		$sources = array( $email );
		if ( is_email( $login ) ) {
			$sources[] = $login;
			$sources[] = (string) strstr( $login, '@', true );
		}
		$unsuffixed = (string) preg_replace( '/-\d+\z/', '', $handle );
		foreach ( $sources as $source ) {
			$slug = '' === $source ? '' : sanitize_title( mb_substr( $source, 0, 50 ) );
			if ( '' !== $slug && ( $slug === $handle || $slug === $unsuffixed ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Give a new account with an email username its name-based default handle,
	 * and never an email address as its display name.
	 *
	 * Runs first on `user_register`, so no listener (welcome email, search index)
	 * sees the address-shaped nicename or name core wrote. Goes through
	 * apply_default(), the same write as the upgrade step. The address-shaped
	 * value stays in the history, so nobody else can take it, and
	 * linked_previous_owner() never answers a lookup for it, so an address cannot
	 * be tested for membership.
	 *
	 * @since 1.3.1
	 *
	 * @param int $user_id New member.
	 * @return void
	 */
	public static function on_user_register( int $user_id ): void {
		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User ) {
			return;
		}
		if ( '' === (string) get_user_meta( $user_id, 'bn_profile_slug', true )
			&& self::is_email_derived( (string) $user->user_nicename, (string) $user->user_login, (string) $user->user_email ) ) {
			self::apply_default( $user_id, self::default_for( $user ) );
		}
		self::hide_email_name( $user_id );
	}

	/**
	 * Replace a display name that is an email address.
	 *
	 * Core copies the username into display_name when no name is given, so an
	 * email username becomes the public name on every surface that prints one
	 * (directory, profile, author page, REST, mentions, emails). The name becomes
	 * the member's first and last name, or their handle until they set one
	 * (card 10571499654). A display name that is not an address is left alone.
	 * The search index follows through reindex_on_identity_change().
	 *
	 * @since 1.3.1
	 *
	 * @param int $user_id Member.
	 * @return bool True when the name was replaced.
	 */
	public static function hide_email_name( int $user_id ): bool {
		clean_user_cache( $user_id );
		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User || ! is_email( trim( (string) $user->display_name ) ) ) {
			return false;
		}

		$updated = wp_update_user(
			array(
				'ID'           => $user_id,
				'display_name' => self::name_instead_of_email( $user_id, $user->to_array() ),
			)
		);
		clean_user_cache( $user_id );

		return ! is_wp_error( $updated );
	}

	/**
	 * Refresh a member's search index entry whenever a save changes their name
	 * or handle, whichever path made the save (profile edit, wp-admin, an import,
	 * keep_email_out_of_name() during a handle move, the upgrade step).
	 *
	 * Hooked to `profile_update`, so it follows the stored values, not the return
	 * value of whichever helper asked for the save: the index title is the
	 * display name, and a stale one keeps answering searches for the old name.
	 *
	 * @since 1.3.1
	 *
	 * @param int   $user_id  Member.
	 * @param mixed $old_user The account as it was before the save.
	 * @return void
	 */
	public static function reindex_on_identity_change( $user_id, $old_user = null ): void {
		$user_id = (int) $user_id;
		$user    = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User || ! $old_user instanceof \WP_User ) {
			return;
		}
		if ( $user->display_name === $old_user->display_name && $user->user_nicename === $old_user->user_nicename ) {
			return;
		}

		/** This action is documented in includes/Profile/ProfileService.php */
		do_action( 'buddynext_index_user', $user_id );
	}

	/**
	 * Keep an email address out of a display name saved on an existing account.
	 *
	 * The write-side half of hide_email_name(): profile.php offers the username
	 * (an address, for these members) as a "display name publicly as" choice, and
	 * imports or shop plugins update accounts with it. New accounts are handled on
	 * user_register, once their handle is final.
	 *
	 * @since 1.3.1
	 *
	 * @param array<string,mixed>      $data     User row about to be written.
	 * @param bool                     $update   Whether an existing account is updated.
	 * @param int|null                 $user_id  Member, on update.
	 * @param array<string,mixed>|null $userdata Raw data passed to wp_insert_user().
	 * @return array<string,mixed>
	 */
	public static function keep_email_out_of_name( $data, $update = false, $user_id = null, $userdata = null ) {
		if ( ! is_array( $data ) || ! $update || ! is_email( trim( (string) ( $data['display_name'] ?? '' ) ) ) ) {
			return $data;
		}

		$data['display_name'] = self::name_instead_of_email( (int) $user_id, array_merge( (array) $userdata, $data ) );

		return $data;
	}

	/**
	 * The public name for a member whose display name is an email address: their
	 * first and last name, else their handle, else user-{id} when the handle is
	 * still built from the address.
	 *
	 * @param int                 $user_id Member.
	 * @param array<string,mixed> $fields  user_nicename, user_login, user_email, optionally first_name and last_name.
	 * @return string
	 */
	private static function name_instead_of_email( int $user_id, array $fields ): string {
		$first = $fields['first_name'] ?? get_user_meta( $user_id, 'first_name', true );
		$last  = $fields['last_name'] ?? get_user_meta( $user_id, 'last_name', true );
		$name  = trim( (string) $first . ' ' . (string) $last );
		if ( '' !== $name && ! str_contains( $name, '@' ) ) {
			return $name;
		}

		$handle = (string) ( $fields['user_nicename'] ?? '' );
		if ( '' === $handle || self::is_email_derived( $handle, (string) ( $fields['user_login'] ?? '' ), (string) ( $fields['user_email'] ?? '' ) ) ) {
			return 'user-' . $user_id;
		}

		return $handle;
	}

	/**
	 * Put a member on a handle nobody chose: $handle, or user-{id} when $handle
	 * cannot be had (taken in a race, reserved since). The member reads as "on
	 * the default" afterwards; the old handle stays in the history.
	 *
	 * The one write behind new accounts, BuddyNext's own signup and the 1.3.1
	 * upgrade step.
	 *
	 * @since 1.3.1
	 *
	 * @param int    $user_id  Member.
	 * @param string $handle   Handle to try first.
	 * @param bool   $keep_old False when the old nicename was never shown (an
	 *                         account being created): it is left out of the
	 *                         history, so it never resolves. It stays reserved
	 *                         because it is the member's login, and
	 *                         PageRouter::slug_refusal() refuses another member's
	 *                         login.
	 * @return true|\WP_Error
	 */
	public static function apply_default( int $user_id, string $handle, bool $keep_old = true ): bool|\WP_Error {
		$user = get_userdata( $user_id );
		$old  = $user instanceof \WP_User ? (string) $user->user_nicename : '';

		$set = self::set( $user_id, $handle, true );
		if ( is_wp_error( $set ) ) {
			$set = self::set( $user_id, 'user-' . $user_id, true );
		}
		if ( is_wp_error( $set ) ) {
			return $set;
		}

		delete_user_meta( $user_id, 'bn_profile_slug' );
		if ( ! $keep_old ) {
			$history = array_values( array_diff( self::history( $user_id ), array( $old ) ) );
			if ( array() === $history ) {
				delete_user_meta( $user_id, self::HISTORY_META );
			} else {
				update_user_meta( $user_id, self::HISTORY_META, $history );
			}
		}
		clean_user_cache( $user_id );

		return true;
	}

	/**
	 * Put a member back on their default handle (see default_for()).
	 *
	 * Goes through set(), so availability is checked, user_nicename follows and
	 * the custom handle is kept in the history (old links and mentions still
	 * reach them). Then the custom-handle meta is removed, so the member reads
	 * as "using the default" again.
	 *
	 * @since 1.3.0
	 *
	 * @param int $user_id Member.
	 * @return true|\WP_Error
	 */
	public static function reset( int $user_id ): bool|\WP_Error {
		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User ) {
			return new \WP_Error( 'no_user', __( 'No account found.', 'buddynext' ), array( 'status' => 404 ) );
		}

		$default = self::default_for( $user );
		if ( $default !== $user->user_nicename || '' !== (string) get_user_meta( $user_id, 'bn_profile_slug', true ) ) {
			$set = self::set( $user_id, $default, true );
			if ( is_wp_error( $set ) ) {
				return $set;
			}
		}

		delete_user_meta( $user_id, 'bn_profile_slug' );
		clean_user_cache( $user_id );

		return true;
	}

	/**
	 * The handle a member is using right now.
	 *
	 * @since 1.1.6
	 *
	 * @param int $user_id Member.
	 * @return string
	 */
	public static function current( int $user_id ): string {
		$custom = (string) get_user_meta( $user_id, 'bn_profile_slug', true );
		if ( '' !== $custom ) {
			return $custom;
		}

		$user = get_userdata( $user_id );

		return $user instanceof \WP_User ? (string) $user->user_nicename : '';
	}

	/**
	 * Record a handle the member has stopped using.
	 *
	 * Never records the handle they have just taken, so a member who renames and
	 * renames back does not end up owning their current handle twice.
	 *
	 * @since 1.1.6
	 *
	 * @param int      $user_id  Member.
	 * @param string[] $previous Handles being left behind - the BN handle and the
	 *                           nicename, which diverge on rows written before 1.1.6.
	 * @param string   $current  Handle being taken.
	 * @return void
	 */
	private static function remember( int $user_id, array $previous, string $current ): void {
		$history = self::history( $user_id );
		$before  = $history;

		// Taking back a handle you used before removes it from the history: it is
		// current again, and a member should not own the same handle twice. A->B->A
		// otherwise left A in both places, which reads as a bug to the next person
		// and would confuse any future "release a handle" flow.
		$history = array_values( array_diff( $history, array( $current ) ) );

		foreach ( $previous as $handle ) {
			$handle = (string) $handle;

			if ( '' === $handle || $handle === $current || in_array( $handle, $history, true ) ) {
				continue;
			}

			$history[] = $handle;
		}

		if ( $history === $before ) {
			return;
		}

		/**
		 * Filter how many previous handles are kept per member.
		 *
		 * Kept forever by default: the point is that a link written years ago
		 * still reaches the right person. A site may cap it.
		 *
		 * @since 1.1.6
		 *
		 * @param int $limit 0 for unlimited.
		 */
		$limit = (int) apply_filters( 'buddynext_handle_history_limit', 0 );
		if ( $limit > 0 && count( $history ) > $limit ) {
			$history = array_slice( $history, -$limit );
		}

		update_user_meta( $user_id, self::HISTORY_META, array_values( $history ) );
	}

	/**
	 * Handles this member has previously used.
	 *
	 * @since 1.1.6
	 *
	 * @param int $user_id Member.
	 * @return string[]
	 */
	public static function history( int $user_id ): array {
		$stored = get_user_meta( $user_id, self::HISTORY_META, true );

		return is_array( $stored ) ? array_values( array_filter( array_map( 'strval', $stored ) ) ) : array();
	}

	/**
	 * The member who used this handle before, for a lookup (a profile URL or a
	 * mention).
	 *
	 * An old handle built from the member's address stays reserved through
	 * previous_owner() but never answers here: typing an address must not reveal
	 * who holds it. A username the member chose stays linkable even when it
	 * matches their local part, so their old links keep working.
	 *
	 * @since 1.3.1
	 *
	 * @param string $handle Handle without a leading `@`.
	 * @return \WP_User|null
	 */
	public static function linked_previous_owner( string $handle ): ?\WP_User {
		$owner = self::previous_owner( $handle );
		if ( $owner instanceof \WP_User && self::is_email_derived( $handle, (string) $owner->user_login, (string) $owner->user_email ) ) {
			return null;
		}

		return $owner;
	}

	/**
	 * The member who used this handle before, if anyone.
	 *
	 * @since 1.1.6
	 *
	 * @param string $handle Handle without a leading `@`.
	 * @return \WP_User|null
	 */
	public static function previous_owner( string $handle ): ?\WP_User {
		if ( '' === $handle ) {
			return null;
		}

		// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		$users = get_users(
			array(
				'meta_key'     => self::HISTORY_META,
				'meta_value'   => '"' . $handle . '"',
				'meta_compare' => 'LIKE',
				'number'       => 1,
			)
		);
		// phpcs:enable WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value

		foreach ( $users as $user ) {
			if ( $user instanceof \WP_User && in_array( $handle, self::history( (int) $user->ID ), true ) ) {
				return $user;
			}
		}

		return null;
	}
}
