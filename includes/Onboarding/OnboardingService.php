<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Member onboarding wizard service.
 *
 * Tracks the five-step new-member onboarding flow. Wizard state is stored in
 * user meta. Calling finish() fires buddynext_onboarding_completed — but only
 * on the first completion so downstream hooks (nudge email cancellation,
 * WBGam points) do not fire twice.
 *
 * Steps:
 *   1. Profile — display name, handle, avatar, bio
 *   2. Interests — pick space categories (auto-skipped when the owner has
 *      defined no categories; step_list() drops it and the wizard renders
 *      four steps with contiguous numbering)
 *   3. Spaces — join recommended spaces (handled by caller)
 *   4. People — follow suggested members (handled by caller)
 *   5. Notifications — pick delivery channels (handled by caller)
 *
 * @package BuddyNext\Onboarding
 */

declare( strict_types=1 );

namespace BuddyNext\Onboarding;

/**
 * Per-user member onboarding wizard state machine.
 */
class OnboardingService {

	/**
	 * Suggestions computed this request, by member: one computation shared by the
	 * step list, the template and REST.
	 *
	 * @var array<int, array{spaces: array<int, array<string, mixed>>, people: int[]}>
	 */
	private static array $suggestions = array();

	/**
	 * Total number of onboarding steps (with the Interests step present —
	 * step_list() is the per-site truth and drops Interests when the owner
	 * has no categories).
	 */
	public const TOTAL_STEPS = 5;

	/**
	 * Object-cache group for onboarding reads.
	 */
	private const CACHE_GROUP = 'buddynext_onboarding';

	/**
	 * TTL for a member's cached interest ids. A backstop — every write busts explicitly.
	 */
	private const CACHE_TTL = HOUR_IN_SECONDS;

	/**
	 * Cache-key prefix for a member's interest ids.
	 */
	private const INTERESTS_KEY_PREFIX = 'interests_';

	/**
	 * Option holding the Unix time onboarding went live (stamp_gate_since()).
	 */
	public const GATE_SINCE_OPTION = 'buddynext_onboarding_gate_since';

	/**
	 * User meta key for the current step.
	 */
	private const META_STEP = 'bn_onboarding_step';

	/**
	 * User meta key for completion flag.
	 */
	private const META_COMPLETE = 'bn_onboarding_complete';

	/**
	 * Whether the user has completed onboarding.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return bool
	 */
	public function is_complete( int $user_id ): bool {
		return '1' === (string) get_user_meta( $user_id, self::META_COMPLETE, true );
	}

	/**
	 * Whether the onboarding wizard is REQUIRED for this member right now.
	 *
	 * The single source of truth for "would onboarding gate this member",
	 * shared by the front-end redirect gate (OnboardingListener) and the REST
	 * join gate, so web and app enforce it identically. Covers the three
	 * substantive conditions: the feature is enabled, the member has not
	 * completed onboarding, and the member is not grandfathered (registered
	 * before onboarding first went live). Navigation-only concerns (loop
	 * guards, hub exemptions, 2FA holds) stay in the listener.
	 *
	 * @param int $user_id WordPress user ID (0 is never required).
	 * @return bool
	 */
	public function is_required_for( int $user_id ): bool {
		if ( $user_id <= 0 || ! function_exists( 'buddynext_service' ) ) {
			return false;
		}

		if ( ! buddynext_service( 'features' )->is_enabled( 'onboarding' ) ) {
			return false;
		}

		if ( $this->is_complete( $user_id ) ) {
			return false;
		}

		// A suspended member is not sent to the wizard: it refuses them (403), and it would hide the
		// account-status page where they read the reason and appeal. A moderation state outranks the welcome wizard.
		if ( buddynext_service( 'moderation' )->is_suspended( $user_id ) ) {
			return false;
		}

		// A member waiting for deletion can only read and Cancel: the wizard's writes are refused, so it would trap them.
		if ( \BuddyNext\Profile\AccountDeletionService::is_paused( $user_id ) ) {
			return false;
		}

		$user_obj = get_userdata( $user_id );
		if ( ! $user_obj ) {
			return false;
		}

		// Grandfather the existing community: the wizard is for *new* members and
		// must never retroactively trap members who registered before onboarding
		// was switched on. The cut-off is stamped when onboarding goes live
		// (activation, the Features save, at the latest a member's registration:
		// stamp_gate_since()), so the first new member can never land before it.
		// Stamping here is the last resort for a site whose stamp went missing;
		// no member has registered since then, or registration would have stamped it.
		self::stamp_gate_since( time() );
		$gate_since = (int) get_option( self::GATE_SINCE_OPTION, 0 );

		$registered = (int) strtotime( (string) $user_obj->user_registered . ' UTC' );
		if ( $registered > 0 && $registered < $gate_since ) {
			return false;
		}

		return true;
	}

	/**
	 * Record the moment onboarding went live, once, when onboarding is on.
	 *
	 * Members registered before the stamp are the existing community and never
	 * meet the wizard; members registered at or after it must finish it. The
	 * first stamp wins and is never moved.
	 *
	 * @since 1.3.3
	 *
	 * @param int $since Unix time onboarding went live.
	 * @return void
	 */
	public static function stamp_gate_since( int $since ): void {
		if ( $since > 0 && ( new \BuddyNext\Core\FeatureRegistry() )->is_enabled( 'onboarding' ) ) {
			add_option( self::GATE_SINCE_OPTION, $since );
		}
	}

	/**
	 * Get the current wizard step for a user (1-based).
	 *
	 * Clamped to the number of steps this SITE renders (step_list(), which drops
	 * the Interests step when the owner has no space categories) — not to the
	 * TOTAL_STEPS ceiling, which would let the pointer report a step that does
	 * not exist on a four-step site.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return int
	 */
	public function get_step( int $user_id ): int {
		$raw  = get_user_meta( $user_id, self::META_STEP, true );
		$step = '' === $raw ? 1 : (int) $raw;
		return max( 1, min( count( $this->step_list( $user_id ) ), $step ) );
	}

	/**
	 * The ordered wizard step list for this site (1-based positions).
	 *
	 * The Interests step ("What are you into?") is included only when the
	 * owner has authored at least one space category — with an empty
	 * taxonomy the chip grid would be an empty shell, so the step drops out
	 * server-side and the wizard renders four steps with contiguous
	 * numbering. Each step carries key / label / icon; the template derives
	 * positions and the total from this list.
	 *
	 * Spaces and Follows are included only when there is something to pick: a
	 * step that can only say "nothing here yet" is not a step.
	 *
	 * @param int $user_id Member the wizard is for; 0 for the current user.
	 * @return array<int, array{key:string, label:string, icon:string}> Steps keyed 1..N.
	 */
	public function step_list( int $user_id = 0 ): array {
		$user_id = $user_id > 0 ? $user_id : get_current_user_id();
		$steps   = array();
		$steps[] = array(
			'key'   => 'profile',
			'label' => __( 'Profile', 'buddynext' ),
			'icon'  => 'user',
		);

		// Interests Off (the owner hid the field) drops the step like having no categories.
		if ( array() !== \BuddyNext\Profile\FieldType::category_options( true )
			&& ! buddynext_service( 'profiles' )->field_is_off( 'interests' ) ) {
			$steps[] = array(
				'key'   => 'interests',
				'label' => __( 'Interests', 'buddynext' ),
				'icon'  => 'sparkles',
			);
		}

		if ( array() !== $this->recommended_spaces( $user_id ) ) {
			$steps[] = array(
				'key'   => 'spaces',
				'label' => __( 'Spaces', 'buddynext' ),
				'icon'  => 'building',
			);
		}
		if ( array() !== $this->suggested_member_ids( $user_id ) ) {
			$steps[] = array(
				'key'   => 'people',
				'label' => __( 'Follows', 'buddynext' ),
				'icon'  => 'users',
			);
		}
		$steps[] = array(
			'key'   => 'notifications',
			'label' => __( 'Notifications', 'buddynext' ),
			'icon'  => 'bell',
		);

		// The core list, kept so a filter that strips everything falls back to a
		// working wizard rather than an empty shell.
		$default = $steps;

		/**
		 * Filter the onboarding wizard's step list.
		 *
		 * Two things are supported: APPENDING an addon step (e.g. Pro's
		 * membership plan step, whose section renders via the
		 * `buddynext_onboarding_render_extra_steps` action), and REMOVING any of
		 * the three OPTIONAL core steps - Interests, Spaces, People (Follows) -
		 * each of which the template renders behind an isset() position guard.
		 * Profile and Notifications are identity and delivery choices and are
		 * expected to stay; if a filter removes every step the core list is used
		 * instead. REORDERING is not supported: each section's markup and save
		 * handler pair by position. Entries missing key/label/icon, or
		 * duplicating an existing key, are dropped.
		 *
		 * @since 1.1.0
		 *
		 * @param array<int, array{key:string, label:string, icon:string}> $steps Zero-indexed step list.
		 */
		$steps = (array) apply_filters( 'buddynext_onboarding_steps', $steps );

		$seen  = array();
		$clean = array();
		foreach ( $steps as $step ) {
			if ( ! is_array( $step ) ) {
				continue;
			}
			$key = (string) ( $step['key'] ?? '' );
			if ( '' === $key || isset( $seen[ $key ] ) || '' === (string) ( $step['label'] ?? '' ) || '' === (string) ( $step['icon'] ?? '' ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$clean[]      = $step;
		}

		// A filter that removed every core step (or left nothing renderable) must
		// not produce an empty wizard - fall back to the core list. This also
		// keeps range() below well-formed (range( 1, 0 ) is not a valid 1..N).
		if ( empty( $clean ) ) {
			$clean = $default;
		}

		// 1-based positions — the template binds each section to its position.
		return array_combine( range( 1, count( $clean ) ), $clean );
	}

	/**
	 * Open spaces to offer on the Spaces step: the owner's featured spaces first,
	 * then ranked suggestions, without any the member is already in, at most six.
	 * When the member is already in every one, their spaces are listed (as
	 * joined) so the step does not disappear between page loads.
	 *
	 * Only direct-join (open) spaces: the step promises one-click join, and a
	 * private space's request flow needs its own page.
	 *
	 * @param int $user_id Member.
	 * @return array<int, array<string, mixed>> Space rows.
	 */
	public function recommended_spaces( int $user_id ): array {
		return $this->suggestions( $user_id )['spaces'];
	}

	/**
	 * Members to offer on the Follows step: the ranked engine (interest overlap,
	 * friends of friends), newest members when it has no signal, at most five,
	 * never the member themselves.
	 *
	 * @param int $user_id Member.
	 * @return int[] User IDs.
	 */
	public function suggested_member_ids( int $user_id ): array {
		return $this->suggestions( $user_id )['people'];
	}

	/**
	 * Which step-1 fields the wizard asks for: only what sign-up did not collect.
	 *
	 * The name is asked when the account has no real one yet (empty, or the login,
	 * which is what WordPress stores when none was given) or sign-up did not ask
	 * for it. The username is asked when sign-up generated it rather than letting
	 * the member choose it.
	 *
	 * @param int $user_id Member.
	 * @return array{display_name: bool, username: bool}
	 */
	public function profile_fields( int $user_id ): array {
		$user         = get_userdata( $user_id );
		$requirements = buddynext_service( 'registration_policy' )->requirements();
		$name         = $user ? trim( (string) $user->display_name ) : '';
		$fields       = array(
			'display_name' => empty( $requirements['ask_name'] ) || '' === $name || ( $user && $name === $user->user_login ),
			'username'     => empty( $requirements['ask_username'] ),
		);

		/**
		 * Filters which step-1 fields the onboarding wizard shows.
		 *
		 * @since 1.3.4
		 *
		 * @param array{display_name: bool, username: bool} $fields  Field => shown.
		 * @param int                                       $user_id Member.
		 */
		$fields = (array) apply_filters( 'buddynext_onboarding_profile_fields', $fields, $user_id );

		return array(
			'display_name' => ! empty( $fields['display_name'] ),
			'username'     => ! empty( $fields['username'] ),
		);
	}

	/**
	 * Compute (once per request and member) the spaces and people to suggest.
	 *
	 * @param int $user_id Member.
	 * @return array{spaces: array<int, array<string, mixed>>, people: int[]}
	 */
	private function suggestions( int $user_id ): array {
		if ( isset( self::$suggestions[ $user_id ] ) ) {
			return self::$suggestions[ $user_id ];
		}

		$space_service = new \BuddyNext\Spaces\SpaceService();
		$types         = \BuddyNext\Spaces\SpaceTypeRegistry::instance();
		$joined        = array_map( 'intval', (array) buddynext_service( 'space_members' )->spaces_for_user( $user_id ) );
		$featured      = $space_service->featured_spaces( $user_id, 6, 'onboarding' );
		// Twice the display count: private and joined spaces drop out below.
		$ranked = ( new \BuddyNext\Spaces\SpaceSuggestionService() )->suggest( $user_id, 12 );

		$spaces = array();
		$seen   = array();
		foreach ( array_merge( $featured, $ranked ) as $space ) {
			$id = (int) ( $space['id'] ?? 0 );
			if ( $id <= 0 || isset( $seen[ $id ] ) || in_array( $id, $joined, true ) ) {
				continue;
			}
			if ( 'direct' !== $types->join_method( (string) ( $space['type'] ?? 'open' ) ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$spaces[]    = $space;
			if ( count( $spaces ) >= 6 ) {
				break;
			}
		}
		// Joined every open space already (on this visit or at sign-up): list the
		// member's spaces as joined, whatever their type now. Without this the step
		// would vanish on the next load and shift every later step under the
		// member's saved position.
		foreach ( array() === $spaces ? $joined : array() as $id ) {
			$space = $space_service->get( $id );
			if ( $space ) {
				$spaces[] = $space;
			}
			if ( count( $spaces ) >= 6 ) {
				break;
			}
		}

		$people = array_slice( buddynext_service( 'follows' )->suggestions( $user_id ), 0, 5 );
		if ( array() === $people ) {
			$people = ( new \BuddyNext\Feed\ExploreService() )->suggested_member_ids( 5 );
		}
		$people = array_values(
			array_filter(
				array_map( 'intval', $people ),
				static fn( int $id ): bool => $id > 0 && $id !== $user_id && false !== get_userdata( $id )
			)
		);

		self::$suggestions[ $user_id ] = array(
			'spaces' => $spaces,
			'people' => $people,
		);
		return self::$suggestions[ $user_id ];
	}

	/**
	 * Save data for a wizard step and advance to the next step.
	 *
	 * @param int                  $user_id WordPress user ID.
	 * @param int                  $step    Step number being submitted (1-based).
	 * @param array<string, mixed> $data    Submitted step data.
	 * @return true|\WP_Error The reason when the profile refused the bio; the step then stays where it is.
	 */
	public function save_step( int $user_id, int $step, array $data ): bool|\WP_Error {
		// Step 1 is the only step whose data lands here (display name +
		// bio). Interests (POST /me/interests), Spaces (join), People
		// (follow), and Notifications (channels) each go through their own
		// dedicated REST endpoints when the affordance is used, so this
		// dispatcher only persists profile data and advances the
		// saved-step pointer.
		if ( 1 === $step ) {
			$saved = $this->save_profile( $user_id, $data );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
		}
		// Clamp to this site's real step count (see get_step()), so the saved
		// pointer can never exceed the number of steps the wizard renders.
		$next = min( count( $this->step_list( $user_id ) ), $step + 1 );
		update_user_meta( $user_id, self::META_STEP, $next );

		return true;
	}

	/**
	 * Persist the member's interest picks (space-category IDs).
	 *
	 * Thin alias over the canonical profile-save path: the picks live in the
	 * system 'interests' profile field (type category_multiselect, one
	 * bn_profile_values row per pick) — never in user meta. The field's
	 * sanitiser absints each ID and validates it against the live category
	 * set, so this passes the raw selection straight through.
	 *
	 * @param int              $user_id WordPress user ID.
	 * @param array<int,mixed> $ids     Space-category IDs.
	 * @return int[] The stored category IDs.
	 */
	public function save_interest_ids( int $user_id, array $ids ): array {
		$clean = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );

		buddynext_service( 'profiles' )->save_profile(
			$user_id,
			array( 'interests' => implode( ',', $clean ) )
		);

		self::flush_interests( $user_id );

		return $this->get_interest_ids( $user_id );
	}

	/**
	 * Read the member's stored interest picks from the profile field.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return int[] Picked space-category IDs (entry order), empty when the
	 *               field is absent or nothing is picked.
	 */
	public function get_interest_ids( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}

		// A two-table join, run on the for-you feed, on Explore, and on the suggestion
		// rails — several times per page for a value that changes when a member edits
		// their interests, which is roughly never.
		$cache_key = self::INTERESTS_KEY_PREFIX . $user_id . '_' . \BuddyNext\Profile\ProfileService::definitions_stamp();
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT v.value
				   FROM {$wpdb->prefix}bn_profile_values v
				   JOIN {$wpdb->prefix}bn_profile_fields f ON f.id = v.field_id
				  WHERE v.user_id = %d
				    AND f.field_key = 'interests'
				    AND f.type = 'category_multiselect'
				    AND f.is_active = 1
				  ORDER BY v.entry_index ASC",
				$user_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$read_failed = '' !== $wpdb->last_error; // A failed read is served but never cached.
		$ids         = array_values( array_filter( array_map( 'absint', (array) $ids ) ) );

		if ( ! $read_failed ) {
			wp_cache_set( $cache_key, $ids, self::CACHE_GROUP, self::CACHE_TTL );
		}

		return $ids;
	}

	/**
	 * Where a member goes when onboarding is done: the one rule for every way out
	 * (the REST finish and skip, and the no-JS skip form).
	 *
	 * A pending Space invite comes first: every Space they opened an invite link
	 * for is joined now (re-validated, the list is single-use) and they land in the
	 * first. Then a specific page they signed up from (a generic one gives way, see
	 * AuthController::take_signup_return()), then the owner's After onboarding
	 * setting, then the activity feed.
	 *
	 * @param int $user_id Member finishing onboarding.
	 * @return string
	 */
	public static function completion_destination( int $user_id ): string {
		$space_id = ( new \BuddyNext\Spaces\SpaceInviteLinkService() )->settle_pending( $user_id );
		$fallback = \BuddyNext\Core\RedirectSettings::onboarding( \BuddyNext\Core\PageRouter::activity_url() );
		$return   = \BuddyNext\Auth\AuthController::take_signup_return( $user_id, $fallback );

		return $space_id > 0 ? \BuddyNext\Core\PageRouter::space_url( $space_id ) : $return;
	}

	/**
	 * Drop a member's cached interest ids.
	 *
	 * Interests live in bn_profile_values, which the onboarding step is NOT the only
	 * writer of — ProfileService writes the same rows whenever a member edits their
	 * profile. So this is called from the profile-cache choke point as well as from the
	 * onboarding save: busting only in save_interest_ids() would leave a member who
	 * changed their interests on the profile screen with the old ones shaping their feed.
	 *
	 * @param int $user_id Member.
	 * @return void
	 */
	public static function flush_interests( int $user_id ): void {
		if ( $user_id > 0 ) {
			wp_cache_delete( self::INTERESTS_KEY_PREFIX . $user_id . '_' . \BuddyNext\Profile\ProfileService::definitions_stamp(), self::CACHE_GROUP );
		}
	}

	/**
	 * Persist the Step 1 profile fields (display name + bio).
	 *
	 * Display name routes through wp_update_user; bio through the profiles
	 * service, the one place it is stored.
	 *
	 * @param int                  $user_id WordPress user ID.
	 * @param array<string, mixed> $data    Profile data (display_name, bio).
	 * @return bool|\WP_Error What the profile answered for the bio; true when none was sent.
	 */
	public function save_profile( int $user_id, array $data ): bool|\WP_Error {
		$display_name = isset( $data['display_name'] ) ? sanitize_text_field( (string) $data['display_name'] ) : '';
		if ( '' !== $display_name ) {
			$allowed = \BuddyNext\Profile\ProfileService::check_name( $user_id, $display_name, (string) get_the_author_meta( 'display_name', $user_id ) );
			if ( is_wp_error( $allowed ) ) {
				$allowed->add_data(
					array(
						'status' => 422,
						'fields' => array( 'display_name' => $allowed->get_error_message() ),
					)
				);
				return $allowed;
			}
			wp_update_user(
				array(
					'ID'           => $user_id,
					'display_name' => $display_name,
				)
			);
		}

		// Bio may arrive as `bio` (REST/profile shape) or `description`
		// (legacy step payload). Accept either.
		$bio = '';
		if ( isset( $data['bio'] ) ) {
			$bio = (string) $data['bio'];
		} elseif ( isset( $data['description'] ) ) {
			$bio = (string) $data['description'];
		}

		return '' === $bio ? true : buddynext_service( 'profiles' )->save_profile( $user_id, array( 'bio' => $bio ) );
	}

	/**
	 * Persist the chosen profile slug ("handle"), if available.
	 *
	 * Returns the slug that was stored, or an empty string when the slug
	 * was blank, or refused (taken or reserved). Callers that must tell the
	 * member why ask slug_refusal() first; the REST finish does.
	 *
	 * @param int    $user_id WordPress user ID.
	 * @param string $slug    Requested slug.
	 * @return string Stored slug, or '' when not persisted.
	 */
	public function save_slug( int $user_id, string $slug ): string {
		$slug = sanitize_title( $slug );
		if ( '' === $slug ) {
			return '';
		}

		$current = (string) get_user_meta( $user_id, 'bn_profile_slug', true );
		if ( $slug === $current ) {
			return $slug;
		}

		if ( null !== $this->slug_refusal( $user_id, $slug ) ) {
			return '';
		}

		if ( is_wp_error( \BuddyNext\Profile\Handle::set( $user_id, $slug ) ) ) {
			return '';
		}
		\BuddyNext\Profile\ProfileService::check_name( $user_id, $slug ); // slug_refusal() refused a blocked one; this reports a flagged one.

		return $slug;
	}

	/**
	 * Why the member cannot have this handle, or null when they can (or already do).
	 *
	 * The onboarding finish asks this first so a refused handle is reported in
	 * the step instead of being dropped while the wizard says it is done.
	 *
	 * @since 1.3.0
	 *
	 * @param int    $user_id WordPress user ID.
	 * @param string $slug    Requested slug.
	 * @return \WP_Error|null
	 */
	public function slug_refusal( int $user_id, string $slug ): ?\WP_Error {
		$slug = sanitize_title( $slug );
		if ( '' === $slug || \BuddyNext\Profile\Handle::current( $user_id ) === $slug ) {
			return null;
		}

		$allowed = \BuddyNext\Profile\ProfileService::check_name( 0, $slug );

		return is_wp_error( $allowed ) ? $allowed : \BuddyNext\Core\PageRouter::slug_refusal( $slug, $user_id );
	}

	/**
	 * Persist notification channel preferences (email / in-app / push).
	 *
	 * Merges into the existing bn_channel_prefs map so per-event toggles set
	 * elsewhere are preserved. Only known channel keys present in the input
	 * are written.
	 *
	 * @param int                  $user_id  WordPress user ID.
	 * @param array<string, mixed> $channels Channel flags keyed email/in_app/push.
	 * @return void
	 */
	public function save_channels( int $user_id, array $channels ): void {
		if ( empty( $channels ) ) {
			return;
		}

		$current = get_user_meta( $user_id, 'bn_channel_prefs', true );
		if ( ! is_array( $current ) ) {
			$current = array();
		}

		foreach ( array( 'in_app', 'email', 'push', 'sound' ) as $key ) {
			if ( array_key_exists( $key, $channels ) ) {
				$current[ $key ] = (bool) $channels[ $key ];
			}
		}

		update_user_meta( $user_id, 'bn_channel_prefs', $current );
	}

	/**
	 * Skip the wizard — marks complete without saving step data.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return void
	 */
	public function skip( int $user_id ): void {
		$this->mark_complete( $user_id );
	}

	/**
	 * Mark the wizard as finished for this user.
	 *
	 * Fires buddynext_onboarding_completed on first call only.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return void
	 */
	public function finish( int $user_id ): void {
		if ( $this->is_complete( $user_id ) ) {
			return;
		}
		$this->mark_complete( $user_id );
		/**
		 * Fires when a member completes the BuddyNext onboarding wizard.
		 *
		 * @param int $user_id The user who completed onboarding.
		 */
		do_action( 'buddynext_onboarding_completed', $user_id );
	}

	// Interests     → save_interest_ids() above, via POST /me/interests on the
	// step's Continue and again (idempotent) in OnboardingController::complete().
	// Spaces        → join handled in OnboardingController::complete()
	// and the inline joinSuggestedSpace REST call.
	// People        → follow handled in OnboardingController::complete()
	// and the inline followSuggestedUser REST call.
	// Notifications → save_channels() above, invoked on complete.

	// -------------------------------------------------------------------------
	// Private helpers
	// -------------------------------------------------------------------------

	/**
	 * Set the completion meta flag.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return void
	 */
	private function mark_complete( int $user_id ): void {
		update_user_meta( $user_id, self::META_COMPLETE, '1' );
	}
}
