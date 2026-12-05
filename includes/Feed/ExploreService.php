<?php
/**
 * Explore discovery service — the community "heartbeat" deck.
 *
 * Explore is not a post feed: it is a single "what's going on" surface that
 * blends everything new across the community — new members, new spaces, hot
 * discussions, popular posts and shared media — into one masonry grid, with a
 * filter row that narrows the same grid by entity type.
 *
 * This service is the single source of truth for that deck. Both the SSR
 * template (templates/feed/explore.php) and the REST pagination endpoint
 * (FeedController::explore_feed_page) call deck(), so the first paint and every
 * appended page render from identical data and ordering.
 *
 * Post querying (privacy, suspension/shadow-ban exclusion, viewer block/mute,
 * cursor pagination, impression events) is delegated to FeedService so there is
 * one post-feed implementation; ExploreService adds the member + space queries
 * and the blended ordering on top.
 *
 * @package BuddyNext
 * @since   1.6.0
 */

declare( strict_types=1 );

namespace BuddyNext\Feed;

use BuddyNext\Core\CacheService;
use BuddyNext\SocialGraph\FollowService;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the unified Explore discovery deck and its per-type filtered views.
 */
class ExploreService {

	/**
	 * Valid filter facets for the Explore grid.
	 *
	 * @var string[]
	 */
	public const FILTERS = array( 'all', 'members', 'spaces', 'posts', 'discussions', 'media' );

	/**
	 * The filters this site can actually serve.
	 *
	 * Discussions need Jetonomy with its feed integration on; without them the
	 * facet only ever shows an empty state that invites a post nobody can make.
	 *
	 * @return string[]
	 */
	public static function available_filters(): array {
		if ( \BuddyNext\Bridges\JetonomyBridge::usable() && buddynext_integration_enabled( 'jetonomy', 'feed' ) ) {
			return self::FILTERS;
		}
		return array_values( array_diff( self::FILTERS, array( 'discussions' ) ) );
	}

	/**
	 * Object-cache group for the Explore decks.
	 */
	private const CACHE_GROUP = 'buddynext_explore';

	/**
	 * Deck TTL. A backstop — the events that matter (a block, a new post) bust explicitly.
	 */
	private const CACHE_TTL = 300;

	/**
	 * How many new members to weave into the blended "all" first page.
	 */
	private const DISCOVERY_MEMBERS = 4;

	/**
	 * How many new spaces to weave into the blended "all" first page.
	 */
	private const DISCOVERY_SPACES = 2;

	/**
	 * Post-feed engine (delegated for all post querying).
	 *
	 * @var FeedService
	 */
	private FeedService $feed;

	/**
	 * Constructor.
	 *
	 * @param FeedService|null $feed Optional feed service; resolved from the
	 *                               container when omitted so any Pro rebind
	 *                               (AI-ranked feed) is honoured.
	 */
	public function __construct( ?FeedService $feed = null ) {
		if ( $feed instanceof FeedService ) {
			$this->feed = $feed;
			return;
		}

		if ( function_exists( 'buddynext_service' ) ) {
			$resolved = buddynext_service( 'feed' );
			if ( $resolved instanceof FeedService ) {
				$this->feed = $resolved;
				return;
			}
		}

		$this->feed = new FeedService( new FollowService(), new PostService() );
	}

	/**
	 * Build the discovery deck for a filter facet.
	 *
	 * @param string      $filter   One of self::FILTERS.
	 * @param string|null $cursor   Opaque pagination cursor.
	 * @param int         $per_page Cards per page.
	 * @return array{items: array<int,array<string,mixed>>, next_cursor: string|null, filter: string}
	 */
	public function deck( string $filter, ?string $cursor = null, int $per_page = 12 ): array {
		$filter   = in_array( $filter, self::available_filters(), true ) ? $filter : 'all';
		$per_page = max( 1, min( $per_page, FeedService::MAX_PER_PAGE ) );

		// The deck IS viewer-dependent, even though nothing in the signature says so: it
		// drops users the viewer has blocked (in either direction) and it garnishes the
		// "all" deck with spaces picked from the viewer's own interests. A cache key
		// without the viewer in it would show a member the content of somebody they
		// blocked — the one thing a block is for. Logged-out viewers all share key 0,
		// which is correct: no blocks, no interests, one identical deck.
		$viewer    = get_current_user_id();
		$cache_key = sprintf(
			'deck_v%s_%s_%s_%d_u%d',
			CacheService::last_changed( self::CACHE_GROUP, 'explore_decks' ),
			$filter,
			null === $cursor ? '' : md5( $cursor ),
			$per_page,
			$viewer
		);

		$cached = wp_cache_get( $cache_key, self::CACHE_GROUP );

		if ( is_array( $cached ) ) {
			$cached['items'] = $this->fit_partner_cards( (array) ( $cached['items'] ?? array() ), $viewer );
			self::prime_card_users( (array) $cached['items'], $viewer );
			return $cached;
		}

		switch ( $filter ) {
			case 'members':
				$result = $this->members_deck( $cursor, $per_page );
				break;
			case 'spaces':
				$result = $this->spaces_deck( $cursor, $per_page );
				break;
			case 'posts':
			case 'discussions':
			case 'media':
				$result = $this->posts_deck( $filter, $cursor, $per_page );
				break;
			default:
				$result = $this->all_deck( $cursor, $per_page );
				break;
		}

		$result['filter'] = $filter;

		wp_cache_set( $cache_key, $result, self::CACHE_GROUP, self::CACHE_TTL );
		// After the cache write: a partner card is judged for the viewer at read time, so joining a Space or an
		// edit in the partner shows at once instead of when the cached deck expires.
		$result['items'] = $this->fit_partner_cards( (array) ( $result['items'] ?? array() ), $viewer );
		self::prime_card_users( (array) $result['items'], $viewer );

		return $result;
	}

	/**
	 * Let each partner own what its cards say to THIS viewer.
	 *
	 * A typed card (an event) is stored with a snapshot of the partner's item taken when the card was made. For
	 * a viewer the partner would not show the item to (an event of a Space they are not in), that snapshot is
	 * more than they may see, so the partner can swap it for what it allows (a teaser). The same answer feeds the
	 * REST feed item, so the Explore page and the app agree. Called once per page with every typed card.
	 *
	 * @param array<int,array<string,mixed>> $cards  Deck cards.
	 * @param int                            $viewer Viewer (0 = guest).
	 * @return array<int,array<string,mixed>>
	 */
	private function fit_partner_cards( array $cards, int $viewer ): array {
		if ( ! has_filter( 'buddynext_explore_deck_posts' ) ) {
			return $cards;
		}
		$types = array_keys( IntegrationActivity::card_types() );
		$posts = array();
		foreach ( $cards as $i => $card ) {
			if ( is_array( $card['post'] ?? null ) && in_array( (string) ( $card['post']['type'] ?? '' ), $types, true ) ) {
				$posts[ $i ] = $card['post'];
			}
		}
		if ( ! $posts ) {
			return $cards;
		}

		/**
		 * Filter the typed (partner) post rows of an Explore page for the viewer.
		 *
		 * Keyed by position in the page; return the same keys. A partner replaces `link_meta` of its own cards with
		 * what the viewer may see, and leaves a key out to drop a card that should say nothing to this viewer (the
		 * item is gone). Called once per page, after the deck cache, so it is viewer-fresh.
		 *
		 * @since 1.3.1
		 *
		 * @param array<int,array<string,mixed>> $posts  Post rows (type is a registered card type).
		 * @param int                            $viewer Viewer (0 = guest).
		 */
		$fitted = (array) apply_filters( 'buddynext_explore_deck_posts', $posts, $viewer );
		foreach ( $posts as $i => $unused ) {
			if ( is_array( $fitted[ $i ] ?? null ) ) {
				$cards[ $i ]['post'] = $fitted[ $i ];
			} else {
				unset( $cards[ $i ] );
			}
		}
		return array_values( $cards );
	}

	/**
	 * Warm the users and avatars a deck renders: member cards and post authors,
	 * and the viewer's follow / pending / block state toward the member cards
	 * (each card's Follow button asked those three, one query each per card).
	 *
	 * Runs on a cache hit too, because the deck cache holds rows, not the user
	 * and avatar caches the cards read.
	 *
	 * @param array<int,array<string,mixed>> $items  Deck cards.
	 * @param int                            $viewer Current user (0 = guest).
	 * @return void
	 */
	private static function prime_card_users( array $items, int $viewer = 0 ): void {
		$ids     = array();
		$members = array();
		foreach ( $items as $card ) {
			$ids[] = (int) ( $card['user_id'] ?? 0 );
			$ids[] = (int) ( $card['post']['user_id'] ?? 0 );
			if ( (int) ( $card['user_id'] ?? 0 ) > 0 ) {
				$members[] = (int) $card['user_id'];
			}
		}
		\BuddyNext\Profile\AvatarService::prime( $ids );

		// One live-answer call per partner card type for the whole page, as the feed does: facts, buttons and an album's
		// cover and count come from the owning plugin, never one lookup per card.
		IntegrationActivity::prime_live( array_values( array_filter( array_column( $items, 'post' ), 'is_array' ) ), $viewer );

		$peers = array_values( array_diff( array_unique( $members ), array( $viewer ) ) );
		if ( $viewer > 0 && $peers ) {
			buddynext_service( 'follows' )->following_map( $viewer, $peers );
			buddynext_service( 'follows' )->pending_map( $viewer, $peers );
			buddynext_service( 'blocks' )->blocking_either_map( $viewer, $peers );
		}
	}

	/**
	 * Invalidate every cached Explore deck, for every viewer, in O(1).
	 *
	 * Explore is a discovery surface, so a short TTL would mostly do — but not for the two
	 * things that must never lag:
	 *
	 *   - a BLOCK. Blocking someone and still being shown their posts for the next five
	 *     minutes is the block failing at the only job it has.
	 *   - a member's OWN new post. Posting and not seeing it on the landing surface reads
	 *     as the post having been lost.
	 *
	 * So the deck is busted on those events rather than left to expire. It is a global
	 * bump (every viewer's decks) rather than a per-viewer one: blocks are rare, and a
	 * bump costs one cache write.
	 *
	 * @return void
	 */
	public static function flush_decks(): void {
		CacheService::set_last_changed( self::CACHE_GROUP, 'explore_decks' );
	}

	/**
	 * Community "pulse" counts for the Explore hero (members, spaces, posts).
	 *
	 * Cached for five minutes so the hero never adds query load on a busy
	 * discovery surface. The member figure is core's stored user count; the
	 * space + post COUNTs are bundled into the same transient.
	 *
	 * @return array{members:int, spaces:int, posts:int}
	 */
	public function pulse(): array {
		$cached = get_transient( 'buddynext_explore_pulse' );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$spaces = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->prefix}bn_spaces WHERE type IN ('open','private') AND is_archived = 0"
		);
		// Count only the posts the deck would actually surface (same guard as
		// FeedService::explore_feed) so the pulse stat matches the grid: no reshares,
		// no authorless rows, nothing blank. Counted as a logged-out visitor because
		// the figure is cached for every viewer, so it must not depend on who built it.
		$posts = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts
			  WHERE " . $this->feed->explore_space_where( 0 ) . " AND status = 'published'" . $this->feed->explore_renderable_where()
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

		// get_user_count() reads core's stored count instead of count_users(), which LIKE-scans
		// every usermeta row per role. Past 10,000 users (wp_is_large_user_count) core refreshes
		// it daily, so it can lag a day: fine for a display figure. Multisite keeps count_users(),
		// because the stored count is network-wide and this hero shows one site's members.
		$members = is_multisite() ? -1 : get_user_count();
		if ( $members < 0 ) {
			$user_counts = count_users();
			$members     = (int) ( $user_counts['total_users'] ?? 0 );
		}
		$pulse = array(
			'members' => $members,
			'spaces'  => $spaces,
			'posts'   => $posts,
		);

		set_transient( 'buddynext_explore_pulse', $pulse, 5 * MINUTE_IN_SECONDS );
		return $pulse;
	}

	/**
	 * Newest member IDs for the "people to discover" aside.
	 *
	 * Reuses the same exclusion rules as the grid (suspended / shadow-banned /
	 * blocked / self) so the aside never surfaces someone the grid hides.
	 *
	 * @param int $limit Maximum IDs.
	 * @return array<int,int>
	 */
	public function suggested_member_ids( int $limit = 3 ): array {
		$limit     = max( 1, $limit );
		$pool_size = $limit * 4;

		// Cache the wider newest-members POOL (not the display slice) and rotate the
		// shown set each load via buddynext_sample_ranked — the aside stays "newest"
		// but never shows identical faces on every page view within the TTL. The
		// sample runs OUTSIDE the cache, so the pool query runs at most once per TTL
		// yet the display still rotates on every load (matches the who-to-follow and
		// suggested-spaces asides). Without this the viewer saw a static list.
		$cache_key = 'discover-pool-v1:' . $pool_size;
		$pool      = wp_cache_get( $cache_key, self::CACHE_GROUP );
		if ( ! is_array( $pool ) ) {
			// Built in the guest form, because the pool is shared by every viewer; the
			// viewer's own blocks and self are taken out below, after the cache.
			$pool = array();
			foreach ( $this->newest_members( $pool_size, null, 0 )['items'] as $card ) {
				if ( ! empty( $card['user_id'] ) ) {
					$pool[] = (int) $card['user_id'];
				}
			}
			wp_cache_set( $cache_key, $pool, self::CACHE_GROUP, self::CACHE_TTL );
		}

		$viewer_id = get_current_user_id();
		$pool      = array_map( 'intval', $pool );
		$pool      = array_values( array_diff( $pool, buddynext_service( 'privacy' )->hidden_member_ids( $viewer_id, $pool ), array( $viewer_id ) ) );

		return buddynext_sample_ranked( $pool, $limit );
	}

	/**
	 * Blended "all" deck — the heartbeat view.
	 *
	 * Page one weaves a handful of the newest members and spaces into the post
	 * stream so the grid reads as "what's happening" rather than "latest posts".
	 * Subsequent pages (cursor present) return posts only, so cursor pagination
	 * stays anchored to a single backbone.
	 *
	 * @param string|null $cursor   Post cursor (null on the first page).
	 * @param int         $per_page Posts per page.
	 * @return array{items: array<int,array<string,mixed>>, next_cursor: string|null}
	 */
	private function all_deck( ?string $cursor, int $per_page ): array {
		$post_result = $this->feed->explore_feed( $cursor, $per_page, 'all' );
		$post_cards  = $this->wrap_posts( (array) ( $post_result['items'] ?? array() ) );

		// Discovery garnish only on the first page.
		if ( null !== $cursor && '' !== $cursor ) {
			return array(
				'items'       => $post_cards,
				'next_cursor' => $post_result['next_cursor'] ?? null,
			);
		}

		// "Spaces you might like": when the viewer has picked interests, the
		// space garnish is drawn from open spaces in those categories (most
		// members first, minus spaces already joined) instead of plain newest —
		// the Explore listing itself stays chronological by design. Blank
		// interests (or no matches) fall back to newest, so guests and
		// non-pickers see exactly the previous deck (additive signal).
		$discovery     = array();
		$space_garnish = $this->interest_spaces( get_current_user_id(), self::DISCOVERY_SPACES );
		if ( array() === $space_garnish ) {
			$space_garnish = $this->newest_spaces( self::DISCOVERY_SPACES, null )['items'];
		}
		foreach ( $space_garnish as $space_card ) {
			$discovery[] = $space_card;
		}
		foreach ( $this->newest_members( self::DISCOVERY_MEMBERS, null )['items'] as $member_card ) {
			$discovery[] = $member_card;
		}

		$items = $this->interleave( $post_cards, $discovery );

		/**
		 * Filter the blended Explore first-page deck.
		 *
		 * Pro can inject community-pulse / AI-digest cards here (the wireframe's
		 * speculative card types) without the free build fabricating data.
		 *
		 * @since 1.0.0
		 *
		 * @param array<int,array<string,mixed>> $items     Ordered card payloads.
		 * @param array<int,array<string,mixed>> $post_cards Post cards only.
		 */
		$items = (array) apply_filters( 'buddynext_explore_all_deck', $items, $post_cards );

		return array(
			'items'       => $items,
			'next_cursor' => $post_result['next_cursor'] ?? null,
		);
	}

	/**
	 * Homogeneous post deck for the posts / discussions / media facets.
	 *
	 * @param string      $filter   posts|discussions|media.
	 * @param string|null $cursor   Post cursor.
	 * @param int         $per_page Posts per page.
	 * @return array{items: array<int,array<string,mixed>>, next_cursor: string|null}
	 */
	private function posts_deck( string $filter, ?string $cursor, int $per_page ): array {
		$post_filter = 'all';
		if ( 'discussions' === $filter ) {
			$post_filter = 'discussions';
		} elseif ( 'media' === $filter ) {
			$post_filter = 'media';
		} elseif ( 'posts' === $filter ) {
			$post_filter = 'posts';
		}

		$post_result = $this->feed->explore_feed( $cursor, $per_page, $post_filter );

		return array(
			'items'       => $this->wrap_posts( (array) ( $post_result['items'] ?? array() ) ),
			'next_cursor' => $post_result['next_cursor'] ?? null,
		);
	}

	/**
	 * Newest-members deck (keyset paginated on user ID).
	 *
	 * @param string|null $cursor   Keyset cursor ("id:N").
	 * @param int         $per_page Members per page.
	 * @return array{items: array<int,array<string,mixed>>, next_cursor: string|null}
	 */
	private function members_deck( ?string $cursor, int $per_page ): array {
		return $this->newest_members( $per_page, $cursor );
	}

	/**
	 * Newest-spaces deck (offset paginated).
	 *
	 * @param string|null $cursor   Offset cursor ("off:N").
	 * @param int         $per_page Spaces per page.
	 * @return array{items: array<int,array<string,mixed>>, next_cursor: string|null}
	 */
	private function spaces_deck( ?string $cursor, int $per_page ): array {
		return $this->newest_spaces( $per_page, $cursor );
	}

	/**
	 * Resolve the newest members as card payloads.
	 *
	 * Newest = highest user ID, read down the primary key and stopped at the LIMIT
	 * (wp_users has no user_registered index, so sorting by the join date read and
	 * sorted every user). The importer keeps each member's original ID and join
	 * date, so ID order is join order. Paged by keyset: the cursor is the last ID.
	 *
	 * @param int         $limit     Maximum members.
	 * @param string|null $cursor    Keyset cursor (null = first page).
	 * @param int|null    $viewer_id Viewer; null = the current user, 0 = the guest form
	 *                               (a pool shared by every viewer, filtered per viewer after).
	 * @return array{items: array<int,array<string,mixed>>, next_cursor: string|null}
	 */
	private function newest_members( int $limit, ?string $cursor, ?int $viewer_id = null ): array {
		global $wpdb;

		$before    = $this->decode_id_cursor( $cursor );
		$viewer_id = $viewer_id ?? get_current_user_id();

		// Who may be found is the member directory's rule for this viewer (blocks
		// either way, hidden members, directory opt-out, awaiting approval), applied
		// in the query as correlated NOT EXISTS. The newest members are exactly where
		// held sign-ups sit, so this deck needs the hold. The viewer is not their own
		// discovery result.
		$where     = implode( ' AND ', \BuddyNext\Profile\MemberDirectoryService::exclusion_clauses( 'u.ID', $viewer_id ) );
		$skip_sql  = $viewer_id > 0 ? ' AND u.ID <> ' . (int) $viewer_id : '';
		$skip_sql .= $before > 0 ? ' AND u.ID < ' . (int) $before : '';

		// $where is literal SQL from the shared seam; $skip_sql is an int cast.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = (array) $wpdb->get_col(
			$wpdb->prepare(
				"SELECT u.ID FROM {$wpdb->users} u
				  WHERE {$where}{$skip_sql}
				  ORDER BY u.ID DESC
				  LIMIT %d",
				$limit + 1
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$query = new \WP_User_Query(
			array(
				'include'     => empty( $ids ) ? array( 0 ) : array_map( 'intval', $ids ),
				'orderby'     => 'include',
				'fields'      => 'all',
				'count_total' => false,
			)
		);

		$users    = (array) $query->get_results();
		$has_more = count( $users ) > $limit;
		if ( $has_more ) {
			array_pop( $users );
		}

		$items = array();
		foreach ( $users as $user ) {
			if ( ! $user instanceof \WP_User ) {
				continue;
			}
			$items[] = array(
				'kind'       => 'member',
				'user_id'    => (int) $user->ID,
				'registered' => (string) $user->user_registered,
			);
		}

		return array(
			'items'       => $items,
			'next_cursor' => $has_more && $items ? $this->encode_id_cursor( (int) end( $items )['user_id'] ) : null,
		);
	}

	/**
	 * Resolve the newest discoverable spaces as card payloads.
	 *
	 * Open + private spaces are discoverable (secret never appears); archived
	 * spaces are excluded.
	 *
	 * @param int         $limit  Maximum spaces.
	 * @param string|null $cursor Offset cursor (null = first page).
	 * @return array{items: array<int,array<string,mixed>>, next_cursor: string|null}
	 */
	private function newest_spaces( int $limit, ?string $cursor ): array {
		global $wpdb;

		$offset = $this->decode_offset( $cursor );

		// Static columns + bound LIMIT/OFFSET — no user data interpolated.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, name, slug, description, avatar_url, cover_image_url, member_count, type, created_at
				   FROM {$wpdb->prefix}bn_spaces
				  WHERE type IN ('open','private')
				    AND is_archived = 0
				  ORDER BY created_at DESC, id DESC
				  LIMIT %d OFFSET %d",
				$limit + 1,
				$offset
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$rows     = (array) $rows;
		$has_more = count( $rows ) > $limit;
		if ( $has_more ) {
			array_pop( $rows );
		}

		\BuddyNext\Spaces\SpaceService::prime_cover_focal( $rows );
		$items = array();
		foreach ( $rows as $row ) {
			$items[] = self::space_card( $row );
		}

		return array(
			'items'       => $items,
			'next_cursor' => $has_more ? $this->encode_offset( $offset + $limit ) : null,
		);
	}

	/**
	 * "Spaces you might like" — open spaces in the viewer's picked interest
	 * categories, most members first, minus spaces already joined.
	 *
	 * Bounded by the pick cap (10) and the card limit; both subqueries ride
	 * existing indexes (bn_spaces.category, bn_space_members.user_feed).
	 * Returns an empty array for guests, blank interests, or no matches — the
	 * caller falls back to the newest-spaces garnish (additive signal, plan
	 * §4.3 in docs/plans/interests-personalization.md).
	 *
	 * @param int $user_id Viewing user ID (0 = guest).
	 * @param int $limit   Max cards.
	 * @return array<int,array<string,mixed>> Space card payloads.
	 */
	private function interest_spaces( int $user_id, int $limit ): array {
		if ( $user_id <= 0 ) {
			return array();
		}

		$picks = array_slice(
			( new \BuddyNext\Onboarding\OnboardingService() )->get_interest_ids( $user_id ),
			0,
			10
		);
		if ( array() === $picks ) {
			return array();
		}

		global $wpdb;

		$in = implode( ',', array_map( 'absint', $picks ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, name, slug, description, avatar_url, cover_image_url, member_count, type, created_at
				   FROM {$wpdb->prefix}bn_spaces
				  WHERE type = 'open'
				    AND is_archived = 0
				    AND category_id IN ({$in})
				    AND id NOT IN (
						SELECT space_id FROM {$wpdb->prefix}bn_space_members
						 WHERE user_id = %d AND status = 'active'
				    )
				  ORDER BY member_count DESC, id DESC
				  LIMIT %d",
				$user_id,
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		\BuddyNext\Spaces\SpaceService::prime_cover_focal( (array) $rows );
		$items = array();
		foreach ( (array) $rows as $row ) {
			$items[] = self::space_card( $row );
		}

		return $items;
	}

	/**
	 * Wrap raw post rows as classified card payloads, batching the hashtag
	 * lookup so the grid never runs a per-card query.
	 *
	 * @param array<int,array<string,mixed>> $posts Post rows from FeedService.
	 * @return array<int,array<string,mixed>>
	 */
	private function wrap_posts( array $posts ): array {
		if ( empty( $posts ) ) {
			return array();
		}

		$ids = array();

		foreach ( $posts as $post ) {
			$pid = (int) ( $post['id'] ?? 0 );
			if ( $pid > 0 ) {
				$ids[] = $pid;
			}
		}

		$hashtags = $this->first_hashtags_map( $ids );

		$cards = array();
		foreach ( $posts as $post ) {
			if ( ! is_array( $post ) ) {
				continue;
			}
			$pid     = (int) ( $post['id'] ?? 0 );
			$cards[] = array(
				'kind'    => function_exists( 'buddynext_explore_card_kind' )
					? buddynext_explore_card_kind( $post )
					: 'post-text',
				'post'    => $post,
				'hashtag' => $hashtags[ $pid ] ?? '',
			);
		}

		return $cards;
	}

	/**
	 * Map post IDs to their first hashtag slug in one query (no N+1).
	 *
	 * @param array<int,int> $post_ids Post IDs.
	 * @return array<int,string> post_id => slug.
	 */
	private function first_hashtags_map( array $post_ids ): array {
		$post_ids = array_values( array_unique( array_filter( array_map( 'intval', $post_ids ) ) ) );
		if ( empty( $post_ids ) ) {
			return array();
		}

		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );

		// $placeholders is built from a counted %d list — safe to interpolate.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ph.post_id, h.slug
				   FROM {$wpdb->prefix}bn_post_hashtags ph
				   JOIN {$wpdb->prefix}bn_hashtags h ON h.id = ph.hashtag_id
				  WHERE ph.post_id IN ({$placeholders})
				  ORDER BY ph.post_id ASC, ph.created_at ASC, ph.hashtag_id ASC",
				...$post_ids
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		$map = array();
		foreach ( (array) $rows as $row ) {
			$pid = (int) $row['post_id'];
			if ( ! isset( $map[ $pid ] ) ) {
				$map[ $pid ] = (string) $row['slug'];
			}
		}
		return $map;
	}

	/**
	 * Interleave discovery cards (members/spaces) into the post stream.
	 *
	 * Inserts one discovery card after roughly every third post so the mix reads
	 * naturally without burying posts. Any leftover discovery cards are appended.
	 *
	 * @param array<int,array<string,mixed>> $posts     Post cards.
	 * @param array<int,array<string,mixed>> $discovery Member/space cards.
	 * @return array<int,array<string,mixed>>
	 */
	private function interleave( array $posts, array $discovery ): array {
		if ( empty( $discovery ) ) {
			return $posts;
		}
		if ( empty( $posts ) ) {
			return $discovery;
		}

		$out   = array();
		$queue = array_values( $discovery );
		$slot  = 2; // First discovery card lands after the 2nd post.

		foreach ( $posts as $i => $post ) {
			$out[] = $post;
			if ( ( $i + 1 ) >= $slot && ! empty( $queue ) ) {
				$out[] = array_shift( $queue );
				$slot += 3;
			}
		}

		// Append any discovery cards that didn't fit.
		while ( ! empty( $queue ) ) {
			$out[] = array_shift( $queue );
		}

		return $out;
	}

	/**
	 * Encode an offset cursor.
	 *
	 * @param int $offset Row offset.
	 * @return string Opaque cursor.
	 */
	private function encode_offset( int $offset ): string {
		return base64_encode( 'off:' . $offset ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Encode a keyset cursor: the last ID already shown.
	 *
	 * @param int $id Last ID on the page.
	 * @return string Opaque cursor.
	 */
	private function encode_id_cursor( int $id ): string {
		return base64_encode( 'id:' . $id ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Decode a keyset cursor.
	 *
	 * @param string|null $cursor Opaque cursor.
	 * @return int The ID to continue below (0 = from the top, also for an old offset cursor).
	 */
	private function decode_id_cursor( ?string $cursor ): int {
		$raw = null === $cursor ? false : base64_decode( $cursor, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		return ( false !== $raw && 0 === strpos( $raw, 'id:' ) ) ? max( 0, (int) substr( $raw, 3 ) ) : 0;
	}

	/**
	 * Decode an offset cursor.
	 *
	 * @param string|null $cursor Opaque cursor.
	 * @return int Row offset (0 when absent/invalid).
	 */
	private function decode_offset( ?string $cursor ): int {
		if ( null === $cursor || '' === $cursor ) {
			return 0;
		}
		$raw = base64_decode( $cursor, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw || 0 !== strpos( $raw, 'off:' ) ) {
			return 0;
		}
		return max( 0, (int) substr( $raw, 4 ) );
	}

	/**
	 * One Explore space card payload from a bn_spaces row. Both the space deck and
	 * the mixed deck build cards here, so the image band always gets the cover.
	 *
	 * @param array<string,mixed> $row bn_spaces row (id, name, slug, description, avatar_url, cover_image_url, member_count, type, created_at).
	 * @return array<string,mixed>
	 */
	private static function space_card( array $row ): array {
		return array(
			'kind'  => 'space',
			'space' => array(
				'id'              => (int) $row['id'],
				'name'            => (string) $row['name'],
				'slug'            => (string) $row['slug'],
				'description'     => (string) ( $row['description'] ?? '' ),
				'avatar_url'      => (string) ( $row['avatar_url'] ?? '' ),
				'cover_image_url' => (string) ( $row['cover_image_url'] ?? '' ),
				// The owner's framing, as on GET /spaces/{id}, so every client shows the same part of the cover.
				'cover_focal'     => empty( $row['cover_image_url'] ) ? null : \BuddyNext\Spaces\SpaceService::cover_focal( (int) $row['id'] ),
				'member_count'    => (int) ( $row['member_count'] ?? 0 ),
				'type'            => (string) ( $row['type'] ?? 'open' ),
				'created_at'      => (string) ( $row['created_at'] ?? '' ),
			),
		);
	}
}
