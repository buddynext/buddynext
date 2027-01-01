<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Privacy preference service.
 *
 * Controls who can follow, connect with, or view the profile of a given user.
 * Preferences are stored as user meta (key: bn_privacy_{$key}). All permission
 * checks consult the block graph first — a block always denies access.
 *
 * Supported preference keys and their valid values:
 *   who_can_follow      — 'everyone' | 'nobody'
 *   who_can_connect     — 'everyone' | 'followers' | 'nobody'
 *   profile_visibility  — 'public' | 'followers' | 'connections' | 'private'
 *
 * @package BuddyNext\SocialGraph
 */

declare( strict_types=1 );

namespace BuddyNext\SocialGraph;

/**
 * Resolves privacy preferences and enforces them on social-graph actions.
 */
class PrivacyService {

	/**
	 * User meta key prefix for all BuddyNext privacy settings.
	 */
	private const META_PREFIX = 'bn_privacy_';

	/**
	 * Cache group of the read-rule version (rule_version()).
	 *
	 * @var string
	 */
	private const CACHE_GROUP = 'buddynext_privacy';

	/**
	 * Default preference values applied when no user meta is set.
	 *
	 * @var array<string, string>
	 */
	private const DEFAULTS = array(
		'who_can_follow'     => 'everyone',
		'who_can_connect'    => 'everyone',
		'profile_visibility' => 'public',
	);

	/**
	 * A viewer's answer for a member they cannot act on: a guest, themselves, or a
	 * viewer whose account may not write.
	 *
	 * @var array<string, mixed>
	 */
	public const NO_SOCIAL_STATE = array(
		'may_interact'  => false,
		'is_blocked'    => false,
		'is_following'  => false,
		'is_pending'    => false,
		'connection'    => null,
		'can_follow'    => false,
		'can_connect'   => false,
		'can_report'    => false,
		'can_unfollow'  => false,
		'upgrade_url'   => '',
		'upgrade_label' => '',
	);

	/**
	 * Follow-graph service.
	 *
	 * @var FollowService
	 */
	private FollowService $follows;

	/**
	 * Connection-graph service.
	 *
	 * @var ConnectionService
	 */
	private ConnectionService $connections;

	/**
	 * Block/mute service.
	 *
	 * @var BlockService
	 */
	private BlockService $blocks;

	/**
	 * Version of the read rule: changes whenever who is hidden from whom may have
	 * changed (a block, a suspension, a shadow ban, an approval hold). Caches of
	 * hidden-aware lists put it in their key; ReadRuleListener bumps it.
	 *
	 * @since 1.3.1
	 *
	 * @return string
	 */
	public static function rule_version(): string {
		return \BuddyNext\Core\CacheService::last_changed( self::CACHE_GROUP, 'read_rule' );
	}

	/**
	 * Retire every cache keyed by rule_version(). One cache write.
	 *
	 * @since 1.3.1
	 *
	 * @return void
	 */
	public static function rule_changed(): void {
		\BuddyNext\Core\CacheService::set_last_changed( self::CACHE_GROUP, 'read_rule' );
	}

	/**
	 * Inject the social-graph services.
	 *
	 * @param FollowService     $follows     Follow-graph service.
	 * @param ConnectionService $connections Connection-graph service.
	 * @param BlockService      $blocks      Block/mute service.
	 */
	public function __construct(
		FollowService $follows,
		ConnectionService $connections,
		BlockService $blocks
	) {
		$this->follows     = $follows;
		$this->connections = $connections;
		$this->blocks      = $blocks;
	}

	/**
	 * Return a privacy preference value for a user.
	 *
	 * Falls back to the built-in default when no value has been stored.
	 *
	 * @param int    $user_id User ID.
	 * @param string $key     Preference key (e.g. 'who_can_follow').
	 * @return string
	 */
	public function get_preference( int $user_id, string $key ): string {
		$stored = get_user_meta( $user_id, self::META_PREFIX . $key, true );

		if ( '' !== $stored && false !== $stored ) {
			return (string) $stored;
		}

		return self::DEFAULTS[ $key ] ?? 'everyone';
	}

	/**
	 * A member's privacy settings as stored, with their defaults.
	 *
	 * The one read behind Settings > Privacy and GET /me/profile, keyed by the
	 * same names PUT /me/profile accepts, so a client reads and writes one shape.
	 *
	 * @param int $user_id User ID.
	 * @return array<string,string|bool>
	 */
	public function member_settings( int $user_id ): array {
		$mention = (string) get_user_meta( $user_id, 'bn_privacy_mention', true );

		return array(
			'bn_privacy_profile_visibility' => $this->get_preference( $user_id, 'profile_visibility' ),
			'bn_privacy_who_can_follow'     => $this->get_preference( $user_id, 'who_can_follow' ),
			'bn_privacy_who_can_connect'    => $this->get_preference( $user_id, 'who_can_connect' ),
			'bn_privacy_mention'            => '' === $mention ? 'everyone' : $mention,
			'bn_account_private'            => (bool) get_user_meta( $user_id, 'bn_account_private', true ),
			'bn_privacy_show_in_directory'  => '0' !== (string) get_user_meta( $user_id, 'bn_privacy_show_in_directory', true ),
			'bn_privacy_search_indexable'   => '0' !== (string) get_user_meta( $user_id, 'bn_privacy_search_indexable', true ),
			'bn_privacy_show_online'        => ! \BuddyNext\Realtime\PresenceService::is_hidden( $user_id ),
			// The canonical Pro-shared key (Pro reads it for who-viewed-your-profile).
			'bn_pro_hide_profile_views'     => '1' === (string) get_user_meta( $user_id, 'bn_pro_hide_profile_views', true ),
		);
	}

	/**
	 * Persist a privacy preference value for a user.
	 *
	 * @param int    $user_id User ID.
	 * @param string $key     Preference key.
	 * @param string $value   Preference value.
	 */
	public function set_preference( int $user_id, string $key, string $value ): void {
		// Re-saving the same value (settings form resubmit) is not a change —
		// the hook promises one, so consumers may treat it as a member action.
		if ( $this->get_preference( $user_id, $key ) === $value ) {
			return;
		}

		update_user_meta( $user_id, self::META_PREFIX . $key, $value );

		/**
		 * Fires after a user's privacy preference actually changes value.
		 *
		 * @param int    $user_id User whose preference changed.
		 * @param string $key     Preference key (e.g. 'who_can_follow', 'who_can_connect', 'profile_visibility').
		 * @param string $value   New preference value.
		 */
		do_action( 'buddynext_privacy_preference_changed', $user_id, $key, $value );
	}

	/**
	 * Check whether an actor can follow a target user.
	 *
	 * Denied when:
	 *   - The target has blocked the actor.
	 *   - The target's who_can_follow preference is 'nobody'.
	 *
	 * @param int $actor_id  ID of the user wanting to follow.
	 * @param int $target_id ID of the user to be followed.
	 * @return bool
	 */
	public function can_follow( int $actor_id, int $target_id ): bool {
		// The owner's role permission first: one check for every surface and write path.
		if ( ! buddynext_can( $actor_id, 'buddynext-connections/follow' ) || $this->blocks->is_blocked( $target_id, $actor_id ) ) {
			return false;
		}

		/**
		 * Filter whether an actor may follow a target.
		 *
		 * Default is the target's who_can_follow preference ('everyone'). Use this
		 * to add eligibility rules (members-only, mutuals-only, …) without forking.
		 *
		 * @param bool $can       Whether the follow is allowed by default.
		 * @param int  $target_id The user being followed.
		 * @param int  $actor_id  The user attempting to follow.
		 */
		return (bool) apply_filters( 'buddynext_can_follow', 'everyone' === $this->get_preference( $target_id, 'who_can_follow' ), $target_id, $actor_id );
	}

	/**
	 * Check whether an actor can send a connection request to a target user.
	 *
	 * Denied when:
	 *   - The target has blocked the actor.
	 *   - The target's who_can_connect preference is 'nobody'.
	 *   - The preference is 'followers' and the actor does not follow the target.
	 *
	 * @param int $actor_id  ID of the user sending the request.
	 * @param int $target_id ID of the user receiving the request.
	 * @return bool
	 */
	public function can_connect( int $actor_id, int $target_id ): bool {
		// The owner's role permission first: one check for every surface and write path.
		if ( ! buddynext_can( $actor_id, 'buddynext-connections/connect' ) || $this->blocks->is_blocked( $target_id, $actor_id ) ) {
			return false;
		}

		/**
		 * Filter whether an actor may send a connection request to a target.
		 *
		 * Default is the target's who_can_connect preference. Mirrors the
		 * `buddynext_can_follow` seam fired by can_follow() so both halves of the
		 * social graph can be gated the same way — Pro hooks this to enforce the
		 * `social.follow_connect` plan entitlement. Free ships no plans, so
		 * standalone behaviour is the unfiltered preference.
		 *
		 * @since 1.0.8
		 *
		 * @param bool $can       Whether the connection request is allowed by default.
		 * @param int  $target_id The user receiving the request.
		 * @param int  $actor_id  The user attempting to connect.
		 */
		return (bool) apply_filters( 'buddynext_can_connect', $this->connect_preference_allows( $actor_id, $target_id ), $target_id, $actor_id );
	}

	/**
	 * Whether the target's who_can_connect preference lets this actor ask.
	 *
	 * @param int $actor_id  ID of the user sending the request.
	 * @param int $target_id ID of the user receiving the request.
	 * @return bool
	 */
	private function connect_preference_allows( int $actor_id, int $target_id ): bool {
		$preference = $this->get_preference( $target_id, 'who_can_connect' );

		// "followers" means: only people who follow the target may connect, so the
		// actor must already follow the target.
		return 'everyone' === $preference
			|| ( 'followers' === $preference && $this->follows->is_following( $actor_id, $target_id ) );
	}

	/**
	 * What one viewer can see and do about each of many members: the single answer
	 * every member card renders (the directory template, GET /members, search rows).
	 *
	 * Both can_follow() and can_connect() run per member, filters included, so a card
	 * offers what the write path would allow. The maps below prime the follow and
	 * block lookups they read, so a page costs a fixed set of queries.
	 *
	 * @param int   $viewer_id Viewer; 0 for a guest.
	 * @param int[] $user_ids  Members on the page.
	 * @return array<int, array<string, mixed>> NO_SOCIAL_STATE's shape, keyed by member ID.
	 */
	public function social_state_for( int $viewer_id, array $user_ids ): array {
		$ids    = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ) ) ) );
		$states = array_fill_keys( $ids, self::NO_SOCIAL_STATE );

		if ( $viewer_id <= 0 || ! $ids ) {
			return $states;
		}
		// Each action reads its own role permission (Roles screen); a suspended
		// member holds none of them and is offered nothing.
		$may_follow  = buddynext_can( $viewer_id, 'buddynext-connections/follow' );
		$may_connect = buddynext_can( $viewer_id, 'buddynext-connections/connect' );
		$may_report  = buddynext_can( $viewer_id, 'buddynext-moderation/report' );
		if ( ! $may_follow && ! $may_connect && ! $may_report ) {
			return $states;
		}

		update_meta_cache( 'user', $ids );
		$following  = $this->follows->following_map( $viewer_id, $ids );
		$pending    = $this->follows->pending_map( $viewer_id, $ids );
		$blocked    = $this->blocks->blocking_either_map( $viewer_id, $ids );
		$connection = $this->connections->statuses_for( $viewer_id, $ids );

		/**
		 * Filter where a member goes to unlock following and connecting.
		 *
		 * Return a URL only when the viewer's own plan is what withholds the action.
		 * Free ships no plans, so its answer is always empty, and an empty answer
		 * means the card simply does not offer the action.
		 *
		 * @since 1.2.8
		 *
		 * @param string $url       Upgrade URL. Default ''.
		 * @param int    $viewer_id Viewer.
		 */
		$upgrade_url = (string) apply_filters( 'buddynext_social_upgrade_url', '', $viewer_id );

		foreach ( $ids as $uid ) {
			if ( $uid === $viewer_id ) {
				continue;
			}

			$states[ $uid ]['may_interact'] = true;
			$states[ $uid ]['can_report']   = $may_report;
			// Unfollow and withdraw need the same permission as follow (FollowController).
			$states[ $uid ]['can_unfollow'] = $may_follow;
			if ( isset( $blocked[ $uid ] ) ) {
				$states[ $uid ]['is_blocked'] = true;
				continue;
			}

			$state = array(
				'is_following' => ! empty( $following[ $uid ] ),
				'is_pending'   => ! empty( $pending[ $uid ] ),
				'connection'   => $connection[ $uid ] ?? null,
				'can_follow'   => $this->can_follow( $viewer_id, $uid ),
				'can_connect'  => $this->can_connect( $viewer_id, $uid ),
			);

			// Upgrade only where the member would otherwise say yes: paying cannot
			// open a who_can_follow of 'nobody'.
			if ( '' !== $upgrade_url ) {
				$label = '';
				// Never for a role the owner denied: paying cannot lift that either.
				if ( $may_follow && ! $state['can_follow'] && ! $state['is_following'] && ! $state['is_pending']
					&& 'everyone' === $this->get_preference( $uid, 'who_can_follow' ) ) {
					$label = __( 'Upgrade to follow', 'buddynext' );
				} elseif ( $may_connect && ! $state['can_connect'] && ! in_array( $state['connection'], array( 'accepted', 'pending-sent', 'pending-received' ), true )
					&& $this->connect_preference_allows( $viewer_id, $uid ) ) {
					$label = __( 'Upgrade to connect', 'buddynext' );
				}
				if ( '' !== $label ) {
					$state['upgrade_url']   = $upgrade_url;
					$state['upgrade_label'] = $label;
				}
			}

			$states[ $uid ] = array_merge( $states[ $uid ], $state );
		}

		return $states;
	}

	/**
	 * Check whether an actor's @mention of a target user sends the target a
	 * notification. It never controls typing the name or the profile link: a
	 * mention links to the profile regardless. Honours the target's `bn_privacy_mention`
	 * audience preference:
	 *   - 'everyone'    — anyone may mention them (default).
	 *   - 'members'     — any logged-in member may (every poster qualifies).
	 *   - 'connections' — only accepted connections may.
	 *   - 'nobody'      — no one may.
	 * Blocked actors are always denied.
	 *
	 * @param int $actor_id  ID of the user writing the mention.
	 * @param int $target_id ID of the mentioned user.
	 * @return bool
	 */
	public function can_mention( int $actor_id, int $target_id ): bool {
		if ( $actor_id === $target_id ) {
			return true;
		}
		if ( \BuddyNext\Profile\AccountDeletionService::is_paused( $target_id ) || $this->blocks->is_blocked( $target_id, $actor_id ) ) {
			return false;
		}

		switch ( $this->get_preference( $target_id, 'mention' ) ) {
			case 'nobody':
				return false;
			case 'connections':
				return $this->connections->are_connected( $actor_id, $target_id );
			case 'members':
			case 'everyone':
			default:
				return true;
		}
	}

	/**
	 * Check whether a viewer can view a user's profile.
	 *
	 * Users can always view their own profile. Otherwise:
	 *   - Denied when the owner is hidden from the viewer (is_hidden_from(): a
	 *     block either way, a hide-posts suspension or a shadow ban; staff see through).
	 *   - 'public'      — always visible.
	 *   - 'followers'   — viewer must follow the owner.
	 *   - 'connections' — viewer must share an accepted connection with the owner.
	 *   - 'private'     — not visible to others.
	 *
	 * @param int $viewer_id ID of the user requesting the profile.
	 * @param int $owner_id  ID of the profile owner.
	 * @return bool
	 */
	public function can_view_profile( int $viewer_id, int $owner_id ): bool {
		if ( $viewer_id === $owner_id ) {
			return true;
		}

		// The read rule: a block either way, or the owner's hide-posts suspension
		// or shadow ban, makes the member not found; never for site staff.
		if ( $this->is_hidden_from( $owner_id, $viewer_id ) ) {
			return false;
		}

		// Closures so a public profile answers without a follow or connection query.
		return $this->profile_audience_allows(
			$owner_id,
			fn(): bool => $this->follows->is_following( $viewer_id, $owner_id ),
			fn(): bool => $this->connections->are_connected( $viewer_id, $owner_id )
		);
	}

	/**
	 * Whether $viewer_id may see who $owner_id follows and is followed by.
	 *
	 * The follower / following lists were public, so a private account that 404s its
	 * profile still leaked its whole graph. They default to the profile's own
	 * visibility (public / followers / connections / private + block), and a site can
	 * narrow it further with a "who can see my connections" preference via the filter.
	 * The REST lists and the who-to-follow "Followed by" reason both read this one rule.
	 *
	 * @param int $viewer_id Who is asking.
	 * @param int $owner_id  Whose connections.
	 * @return bool
	 */
	public function can_view_connections( int $viewer_id, int $owner_id ): bool {
		/**
		 * Filter whether a viewer may see a user's followers / following lists.
		 *
		 * @param bool $can       Default: the viewer can view the profile.
		 * @param int  $owner_id  Whose connections.
		 * @param int  $viewer_id Who is asking.
		 */
		return (bool) apply_filters( 'buddynext_can_view_connections', $this->can_view_profile( $viewer_id, $owner_id ), $owner_id, $viewer_id );
	}

	/**
	 * The can_view_connections() rule for a list of owners, batched: one query each
	 * for follows, connections, blocks/moderation and user meta, however many owners.
	 *
	 * @param int   $viewer_id Who is asking.
	 * @param int[] $owner_ids Whose connections.
	 * @return int[] The owners whose follow lists the viewer may see, in input order.
	 */
	public function connections_visible_ids( int $viewer_id, array $owner_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $owner_ids ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}
		update_meta_cache( 'user', $ids ); // get_preference() reads each owner's meta.
		$hidden      = array_flip( $this->hidden_member_ids( $viewer_id, $ids ) );
		$following   = $viewer_id > 0 ? $this->follows->following_map( $viewer_id, $ids ) : array();
		$connections = $viewer_id > 0 ? $this->connections->statuses_for( $viewer_id, $ids ) : array();

		$out = array();
		foreach ( $ids as $owner_id ) {
			$is_follower  = ! empty( $following[ $owner_id ] );
			$is_connected = 'accepted' === ( $connections[ $owner_id ] ?? '' );
			$can          = $owner_id === $viewer_id || (
				! isset( $hidden[ $owner_id ] )
				&& $this->profile_audience_allows( $owner_id, static fn(): bool => $is_follower, static fn(): bool => $is_connected )
			);
			/** This filter is documented in includes/SocialGraph/PrivacyService.php (can_view_connections). */
			if ( apply_filters( 'buddynext_can_view_connections', $can, $owner_id, $viewer_id ) ) {
				$out[] = $owner_id;
			}
		}
		return $out;
	}

	/**
	 * Whether search engines may index a member's profile.
	 *
	 * Only a profile a logged-out visitor can see, whose owner left "Show my profile
	 * to search engines" on. A profile for followers, connections or only its owner,
	 * or one hidden from guests by moderation, shows a crawler only a lock line
	 * under the member's name, so it is kept out of the index.
	 *
	 * @param int $user_id Profile owner.
	 * @return bool
	 */
	public function profile_is_indexable( int $user_id ): bool {
		return '0' !== (string) get_user_meta( $user_id, 'bn_privacy_search_indexable', true )
			&& $this->can_view_profile( 0, $user_id );
	}

	/**
	 * Whether a viewer's relationship to a member satisfies that member's
	 * profile_visibility. Separate from can_view_profile() so a list can answer it
	 * from batched maps instead of one query per row.
	 *
	 * @param int      $owner_id     Profile owner.
	 * @param callable $is_follower  Returns whether the viewer follows the owner.
	 * @param callable $is_connected Returns whether the viewer is connected to the owner.
	 * @return bool
	 */
	public function profile_audience_allows( int $owner_id, callable $is_follower, callable $is_connected ): bool {
		switch ( $this->get_preference( $owner_id, 'profile_visibility' ) ) {
			case 'public':
				return true;

			case 'followers':
				return (bool) $is_follower();

			case 'connections':
				return (bool) $is_connected();

			default:
				return false;
		}
	}

	/**
	 * Whether a viewer can see the OWNER's posts / activity.
	 *
	 * Layers, evaluated in order:
	 *   - Owner viewing their own content → always yes.
	 *   - Owner hidden from the viewer (is_hidden_from()) → no.
	 *   - Owner has a private account → yes only if viewer is an
	 *     approved follower. Pending requests don't grant access.
	 *   - Otherwise → yes (per-post privacy still applies at the
	 *     PostService layer).
	 *
	 * Callers (FeedService audience build, profile activity tab, search
	 * index visibility) should consult this method instead of duplicating
	 * the rules.
	 *
	 * @param int $viewer_id Viewer.
	 * @param int $owner_id  Profile owner.
	 * @return bool
	 */
	public function can_view_activity( int $viewer_id, int $owner_id ): bool {
		if ( $viewer_id === $owner_id ) {
			return true;
		}

		// The read rule: a block either way, or the owner's hide-posts suspension
		// or shadow ban, makes the member not found; never for site staff.
		if ( $this->is_hidden_from( $owner_id, $viewer_id ) ) {
			return false;
		}

		if ( $this->follows->is_private_account( $owner_id ) ) {
			return $this->follows->is_following( $viewer_id, $owner_id );
		}

		return true;
	}

	/**
	 * Per-request memo: the bn_blocks table was found (a missing table is never memoised).
	 *
	 * @var bool
	 */
	private static bool $blocks_table_exists = false;

	/**
	 * Build a single bn_blocks exclusion SQL fragment for a query surface.
	 *
	 * ONE source of truth for the relationship-exclusion rules that feed, search
	 * and directory each previously hand-wrote in divergent SQL. The per-surface
	 * type semantics stay explicit at the call site through $forward_types /
	 * $reverse_types, so the intentional differences remain visible instead of
	 * being silently re-derived three times:
	 *
	 *   - feed      : forward block|mute, reverse block (mute is a feed-only soft hide)
	 *   - directory : forward block,      reverse block (bidirectional hard stop only)
	 *   - search    : two calls — all types both directions on the item subject,
	 *                 plus forward `restrict` on the author column (search-surface limit)
	 *
	 * Direction argument semantics:
	 *   - `null` → include this direction with NO type filter (all relationship types)
	 *   - `[]`   → omit this direction entirely
	 *   - `[..]` → include this direction filtered to `type IN (...)`
	 *
	 * Returns a bare predicate (no leading `AND`) plus its ordered $wpdb->prepare
	 * params, so directory can drop it into a WHERE-clause list while feed/search
	 * prefix `AND ` themselves. Empty for logged-out viewers and when bn_blocks
	 * is absent, so every surface degrades gracefully on a fresh install or the
	 * isolation harness.
	 *
	 * @param int                $viewer_id     Viewing user (0 = anonymous → empty fragment).
	 * @param string             $column        Column to gate (e.g. 'user_id', 'u.ID', 'si.object_id').
	 * @param array<string>|null $forward_types Types where the viewer is the blocker.
	 * @param array<string>|null $reverse_types Types where the viewer is the blocked.
	 * @return array{0:string,1:array<int|string>} [predicate, ordered params].
	 */
	public function block_exclude_sql( int $viewer_id, string $column, ?array $forward_types, ?array $reverse_types ): array {
		global $wpdb;

		if ( $viewer_id <= 0 ) {
			return array( '', array() );
		}

		$table = $wpdb->prefix . 'bn_blocks';

		if ( ! self::blocks_table_ready() ) {
			return array( '', array() );
		}

		$selects = array();
		$params  = array();

		// Forward: rows where the viewer is the blocker → exclude blocked_id.
		if ( null === $forward_types || array() !== $forward_types ) {
			$cond     = 'blocker_id = %d';
			$params[] = $viewer_id;
			if ( null !== $forward_types ) {
				$cond  .= ' AND type IN (' . implode( ', ', array_fill( 0, count( $forward_types ), '%s' ) ) . ')';
				$params = array_merge( $params, $forward_types );
			}
			$selects[] = "SELECT blocked_id FROM {$table} WHERE {$cond}";
		}

		// Reverse: rows where the viewer is the blocked → exclude blocker_id.
		if ( null === $reverse_types || array() !== $reverse_types ) {
			$cond     = 'blocked_id = %d';
			$params[] = $viewer_id;
			if ( null !== $reverse_types ) {
				$cond  .= ' AND type IN (' . implode( ', ', array_fill( 0, count( $reverse_types ), '%s' ) ) . ')';
				$params = array_merge( $params, $reverse_types );
			}
			$selects[] = "SELECT blocker_id FROM {$table} WHERE {$cond}";
		}

		if ( array() === $selects ) {
			return array( '', array() );
		}

		return array( $column . ' NOT IN ( ' . implode( ' UNION ', $selects ) . ' )', $params );
	}

	/**
	 * Whether bn_blocks exists, so block SQL degrades on a fresh install or the
	 * isolation harness instead of erroring.
	 *
	 * This runs on every feed query, so a FOUND table is memoised. A missing one is
	 * not: the installer can create it later in the same request (activation, then
	 * a seeder), and a memoised "missing" would switch block filtering off for
	 * everything that request renders afterwards.
	 *
	 * @return bool
	 */
	private static function blocks_table_ready(): bool {
		if ( ! self::$blocks_table_exists ) {
			global $wpdb;
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
			self::$blocks_table_exists = ( null !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'bn_blocks' ) ) );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
		}
		return self::$blocks_table_exists;
	}

	/**
	 * The moderation half of the read rule.
	 *
	 * @return \BuddyNext\Moderation\ModerationService
	 */
	private function moderation(): \BuddyNext\Moderation\ModerationService {
		return buddynext_service( 'moderation' );
	}

	/**
	 * Whether a member is hidden from a viewer on a read: THE read rule.
	 *
	 * Hidden when either has blocked the other, or the member has a hide_posts
	 * suspension or a shadow ban. Never for the member themself or for site staff
	 * (ModerationService::sees_hidden_authors()); a guest gets the moderation half
	 * only; a plain suspension changes nothing. Writes use InteractionGuard, where
	 * a block also binds staff.
	 *
	 * @since 1.3.1
	 *
	 * @since 1.3.6 Added `$space_id`.
	 *
	 * @param int  $member_id    Member whose content or profile is being read.
	 * @param int  $viewer_id    Viewer (0 = logged out).
	 * @param int  $space_id     Space the content is in; see runs_space().
	 * @param bool $ignore_pause Leave an account paused for deletion out of the rule (since 1.3.6).
	 * @return bool
	 */
	public function is_hidden_from( int $member_id, int $viewer_id, int $space_id = 0, bool $ignore_pause = false ): bool {
		$moderation = $this->moderation();
		if ( $member_id <= 0 || $member_id === $viewer_id || $moderation->sees_hidden_authors( $viewer_id ) ) {
			return false;
		}
		return ( $viewer_id > 0 && $this->blocks->is_blocking_either( $viewer_id, $member_id ) && ! $this->runs_space( $viewer_id, $space_id ) )
			|| $moderation->hides_author_from( $member_id, $viewer_id, $ignore_pause );
	}

	/**
	 * Whether the viewer is the owner or a moderator of this space.
	 *
	 * A block hides two members from each other everywhere but here: whoever runs a space must see
	 * what every member does in it, or one click on Block escapes its moderation.
	 *
	 * @since 1.3.6
	 *
	 * @param int $viewer_id Viewer.
	 * @param int $space_id  Space, or 0.
	 * @return bool
	 */
	public function runs_space( int $viewer_id, int $space_id ): bool {
		return $viewer_id > 0 && $space_id > 0 && buddynext_can( $viewer_id, 'buddynext-moderate-space', array( 'space_id' => $space_id ) );
	}

	/**
	 * The read rule as SQL over a member ID column.
	 *
	 * Default: ' AND ...' (NOT IN subqueries, the form feeds append), or '' for
	 * staff. With $not_exists: a bare correlated NOT EXISTS predicate (no leading
	 * AND), or '' for staff, for lists that cannot reopen a NOT IN subquery beside
	 * a self-joined one on MySQL 5.7 (the member directory). The NOT EXISTS form
	 * needs a table-qualified column: a bare `user_id` would bind to the
	 * subquery's own column and hide everyone, so it fails closed with a notice.
	 *
	 * Viewer 0 gives the guest form, which is also the form for caches shared
	 * across viewers.
	 *
	 * @since 1.3.1
	 *
	 * @param string $column     Member ID column (code, never user input).
	 * @param int    $viewer_id  Viewer (0 = logged out).
	 * @param bool   $not_exists Return the bare NOT EXISTS predicate.
	 * @param int    $space_id     Space every row is in; see runs_space() (since 1.3.6).
	 * @param bool   $ignore_pause Leave an account paused for deletion out of the rule (since 1.3.6).
	 * @return string SQL fragment, safe to embed.
	 */
	public function hidden_members_where( string $column, int $viewer_id, bool $not_exists = false, int $space_id = 0, bool $ignore_pause = false ): string {
		global $wpdb;

		// The moderation half checks the column (failing closed) and is '' for staff.
		$where = $this->moderation()->hidden_authors_where( $column, $viewer_id, $not_exists, $ignore_pause );
		if ( '' === $where || '0 = 1' === $where ) {
			return $where;
		}

		$column = (string) preg_replace( '/[^a-zA-Z0-9_.]/', '', $column );
		$blocks = $viewer_id > 0 && self::blocks_table_ready() && ! $this->runs_space( $viewer_id, $space_id );

		if ( ! $not_exists ) {
			$where = ' ' . $where;
			if ( $blocks ) {
				$table = $wpdb->prefix . 'bn_blocks';
				// Two plain subqueries, not a UNION: MySQL builds each once, where a UNION inside
				// NOT IN is re-run per row (bell counts scan every row a member has).
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name and a sanitised column.
				$where .= $wpdb->prepare(
					" AND {$column} NOT IN ( SELECT blocked_id FROM {$table} WHERE blocker_id = %d AND type = 'block' )
					  AND {$column} NOT IN ( SELECT blocker_id FROM {$table} WHERE blocked_id = %d AND type = 'block' )",
					$viewer_id,
					$viewer_id
				);
				// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
			return $where;
		}

		if ( $blocks ) {
			$table = $wpdb->prefix . 'bn_blocks';
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name and a sanitised, qualified column.
			$where .= $wpdb->prepare(
				" AND NOT EXISTS ( SELECT 1 FROM {$table} bn_hm_b1 WHERE bn_hm_b1.blocker_id = %d AND bn_hm_b1.blocked_id = {$column} AND bn_hm_b1.type = 'block' )
				  AND NOT EXISTS ( SELECT 1 FROM {$table} bn_hm_b2 WHERE bn_hm_b2.blocker_id = {$column} AND bn_hm_b2.blocked_id = %d AND bn_hm_b2.type = 'block' )",
				$viewer_id,
				$viewer_id
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		return "( {$where} )";
	}

	/**
	 * Members whose profile is "Only me" are unlisted: never FOUND by anyone else.
	 *
	 * The discovery half of profile_visibility, applied by
	 * MemberDirectoryService::exclusion_clauses() (directory, GET /members and its
	 * mention lookup, suggestions, Explore, sidebars, counts) and by member search.
	 * Their posts and comments still follow their own audience: unlisted, not
	 * vanished. Site staff see them (as with the read rule); the member sees
	 * themself.
	 *
	 * @since 1.3.1
	 *
	 * @param string $column    Table-qualified member ID column (code, never user input).
	 * @param int    $viewer_id Viewer (0 = logged out, or a cache shared across viewers).
	 * @return string Bare predicate (no leading AND), or '' when the viewer sees everyone.
	 */
	public function unlisted_where( string $column, int $viewer_id ): string {
		global $wpdb;

		if ( $this->moderation()->sees_hidden_authors( $viewer_id ) ) {
			return '';
		}

		$column = (string) preg_replace( '/[^a-zA-Z0-9_.]/', '', $column );
		$self   = $viewer_id > 0 ? $column . ' = ' . $viewer_id . ' OR ' : '';

		return "( {$self}NOT EXISTS ( SELECT 1 FROM {$wpdb->usermeta} bn_unl
			WHERE bn_unl.user_id = {$column}
			  AND bn_unl.meta_key = '" . self::META_PREFIX . "profile_visibility'
			  AND bn_unl.meta_value = 'private' ) )";
	}

	/**
	 * The read rule as a list of member IDs hidden from a viewer.
	 *
	 * For lists cached across viewers or filtered in PHP. With $among: which of
	 * those candidates are hidden (two queries whatever the size, and it primes the
	 * pair memos is_hidden_from() reads). With null: every member hidden from the
	 * viewer site-wide (their block relations plus the site's hidden members).
	 * Empty for staff; never contains the viewer.
	 *
	 * @since 1.3.1
	 *
	 * @param int        $viewer_id Viewer (0 = logged out).
	 * @param int[]|null $among     Candidate member IDs; null = the whole site.
	 * @param int        $space_id  Space the content is in; see runs_space() (since 1.3.6).
	 * @return int[] Hidden member IDs.
	 */
	public function hidden_member_ids( int $viewer_id, ?array $among = null, int $space_id = 0 ): array {
		$moderation = $this->moderation();
		if ( $moderation->sees_hidden_authors( $viewer_id ) ) {
			return array();
		}

		$runs = $this->runs_space( $viewer_id, $space_id );
		if ( null === $among ) {
			$hidden = array_merge( $runs ? array() : $this->blocks->block_related_ids( $viewer_id ), $moderation->hidden_author_ids() );
		} else {
			$among = array_values( array_diff( array_unique( array_filter( array_map( 'intval', $among ), static fn( int $id ): bool => $id > 0 ) ), array( $viewer_id ) ) );
			if ( array() === $among ) {
				return array();
			}
			$hidden = array_merge( $runs ? array() : array_keys( $this->blocks->blocking_either_map( $viewer_id, $among ) ), $moderation->hidden_author_ids( $among ) );
		}

		return array_values( array_diff( array_unique( array_map( 'intval', $hidden ) ), array( $viewer_id ) ) );
	}
}
