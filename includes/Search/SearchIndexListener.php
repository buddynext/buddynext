<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Search index event listener.
 *
 * Hooks BuddyNext lifecycle actions and schedules (or runs inline) search
 * index updates. Uses Action Scheduler when available, falls back to
 * synchronous inline indexing when it is absent.
 *
 * @package BuddyNext\Search
 */

declare( strict_types=1 );

namespace BuddyNext\Search;

use BuddyNext\Feed\BlogPostListener;

use BuddyNext\Contracts\ListenerInterface;
use BuddyNext\Spaces\SpaceFieldRegistry;

/**
 * Wires lifecycle hooks to search index writes via Action Scheduler or inline.
 */
class SearchIndexListener implements ListenerInterface {

	/**
	 * Background job that re-indexes one batch of an integration's content.
	 */
	public const INTEGRATION_REINDEX_HOOK = 'buddynext_integration_reindex';

	/**
	 * Items re-indexed per batch.
	 */
	private const INTEGRATION_REINDEX_BATCH = 200;

	/**
	 * Rows per keyset page when re-dispatching a member's own posts.
	 */
	private const REINDEX_BATCH = 200;

	/**
	 * Register all action hooks for index maintenance.
	 *
	 * Also registers the synchronous fallback handlers that run when Action
	 * Scheduler is not available. The fallback hooks target the async action
	 * names so the same code path executes in both environments.
	 *
	 * @return void
	 */
	public function register(): void {
		// Lifecycle hooks — dispatch to async or inline.
		add_action( 'buddynext_index_user', array( $this, 'on_index_user' ), 10, 1 );
		// Index a member at registration. Profile edits fire buddynext_index_user,
		// but a member who never edits their profile would otherwise never be
		// indexed and stay unsearchable in the members directory / global search.
		add_action( 'user_register', array( $this, 'on_index_user' ), 20, 1 );
		add_action( 'buddynext_network_user_joined', array( $this, 'on_index_user' ), 20, 1 );
		add_action( 'buddynext_post_created', array( $this, 'on_post_created' ), 10, 3 );
		// Re-index on edit: a post's content OR its privacy can change, and the
		// index must follow — otherwise an edited post keeps its stale text and a
		// post flipped public->private stays publicly searchable (a privacy leak).
		add_action( 'buddynext_post_updated', array( $this, 'on_post_updated' ), 10, 3 );
		add_action( 'buddynext_post_deleted', array( $this, 'on_post_deleted' ), 10, 1 );
		// When a member flips an account-level search-visibility setting, reindex
		// their EXISTING posts so their public/private search state follows suit.
		add_action( 'buddynext_user_search_visibility_changed', array( $this, 'on_user_search_visibility_changed' ), 10, 1 );
		add_action( 'buddynext_privacy_preference_changed', array( $this, 'on_privacy_preference_changed' ), 10, 2 );
		add_action( 'buddynext_space_created', array( $this, 'on_space_created' ), 10, 2 );
		add_action( 'buddynext_space_updated', array( $this, 'on_space_updated' ), 10, 1 );
		add_action( 'buddynext_space_archived', array( $this, 'on_space_archive_changed' ), 10, 1 );
		add_action( 'buddynext_space_unarchived', array( $this, 'on_space_archive_changed' ), 10, 1 );
		add_action( 'buddynext_space_deleted', array( $this, 'on_space_deleted' ), 10, 1 );

		// Workers: called inline for one post or space, and by queued bulk jobs.
		add_action( 'buddynext_async_index_user', array( $this, 'async_index_user' ), 10, 1 );
		add_action( 'buddynext_async_index_users', array( $this, 'async_index_users' ), 10, 3 );
		add_action( 'buddynext_async_reindex_user_posts', array( $this, 'async_reindex_user_posts' ), 10, 2 );
		add_action( 'buddynext_async_index_post', array( $this, 'async_index_post' ), 10, 2 );
		add_action( 'buddynext_async_deindex_post', array( $this, 'async_deindex_post' ), 10, 1 );
		add_action( 'buddynext_async_index_space', array( $this, 'async_index_space' ), 10, 1 );
		add_action( 'buddynext_async_reindex_space_posts', array( $this, 'async_reindex_space_posts' ), 10, 2 );
		add_action( 'buddynext_async_deindex_space', array( $this, 'async_deindex_space' ), 10, 1 );

		// Batch re-index handler (triggered by activation or manual schedule).
		add_action( 'buddynext_reindex_all', array( $this, 'handle_reindex_all' ) );

		// An integration's "Include in search" was switched back on: bring its
		// existing content back into the index, in the background.
		add_action( 'buddynext_integration_search_enabled', array( $this, 'schedule_integration_reindex' ), 10, 1 );
		add_action( self::INTEGRATION_REINDEX_HOOK, array( $this, 'handle_integration_reindex' ), 10, 2 );
		// Content a partner already had is not in the index when the partner, or the Pro bridges, are switched on later.
		add_action( 'activated_plugin', array( $this, 'on_plugin_activated' ), 10, 1 );
	}

	/**
	 * Queue the content of a partner that was just activated. The job runs in a later request, with its bridge loaded.
	 *
	 * @since 1.3.5
	 *
	 * @param string $basename Plugin file.
	 * @return void
	 */
	public function on_plugin_activated( $basename ): void {
		foreach ( \BuddyNext\Integrations\CompanionRegistry::all() as $entry ) {
			// Pro brings the bridges of several partners at once.
			$own = ( $entry['free']['basename'] ?? '' ) === $basename || ( 'buddynext-pro/buddynext-pro.php' === $basename && ! empty( $entry['needs_pro'] ) );
			if ( $own && ! empty( $entry['integration'] ) ) {
				self::queue_integration_reindex( (string) $entry['integration'], 0 );
			}
		}
	}

	/**
	 * Queue the first batch of an integration's search re-index.
	 *
	 * Switching an integration's search off removes its rows from the index.
	 * Switching it back on used to restore nothing: each item only came back the
	 * next time it was saved (card 10393225561).
	 *
	 * @param string $key Integration key (e.g. 'jetonomy').
	 * @return void
	 */
	public function schedule_integration_reindex( string $key ): void {
		self::queue_integration_reindex( $key, 0 );
	}

	/**
	 * Queue one batch of an integration's re-index.
	 *
	 * @param string $key      Integration key.
	 * @param int    $after_id Only items with a greater id are handled.
	 * @return void
	 */
	private static function queue_integration_reindex( string $key, int $after_id ): void {
		$args = array( $key, $after_id );

		if ( function_exists( 'as_enqueue_async_action' ) ) {
			\BuddyNext\Core\CronScheduler::enqueue_once( self::INTEGRATION_REINDEX_HOOK, $args, 'buddynext' );
			return;
		}

		if ( ! wp_next_scheduled( self::INTEGRATION_REINDEX_HOOK, $args ) ) {
			wp_schedule_single_event( time() + 1, self::INTEGRATION_REINDEX_HOOK, $args );
		}
	}

	/**
	 * Re-index one batch of an integration's content and queue the next.
	 *
	 * Free never learns which table or post type an integration owns. The bridge
	 * answers two hooks: the ids of its next items, and "index this one". Each
	 * item runs with new activity cards switched off, so re-indexing old content
	 * does not post it to the feed again.
	 *
	 * @param string $key      Integration key.
	 * @param int    $after_id Only items with a greater id are handled.
	 * @return void
	 */
	public function handle_integration_reindex( string $key, int $after_id = 0 ): void {
		if ( ! buddynext_integration_enabled( $key, 'search' ) ) {
			return; // Switched off again before the job ran.
		}

		/**
		 * The next items of an integration to re-index for search, in id order.
		 *
		 * @since 1.2.5
		 *
		 * @param int[]  $ids      Item ids. Default none.
		 * @param string $key      Integration key.
		 * @param int    $after_id Return only ids greater than this.
		 * @param int    $limit    Most ids to return.
		 */
		$ids = array_map( 'intval', (array) apply_filters( 'buddynext_integration_reindex_ids', array(), $key, $after_id, self::INTEGRATION_REINDEX_BATCH ) );
		$ids = array_values( array_filter( $ids, static fn( int $id ): bool => $id > $after_id ) );
		if ( ! $ids ) {
			return;
		}

		foreach ( $ids as $id ) {
			\BuddyNext\Feed\IntegrationActivity::search_only(
				static function () use ( $key, $id ): void {
					/**
					 * Index one of an integration's items for search.
					 *
					 * @since 1.2.5
					 *
					 * @param string $key Integration key.
					 * @param int    $id  Item id, as returned on buddynext_integration_reindex_ids.
					 */
					do_action( 'buddynext_integration_reindex_item', $key, $id );
				}
			);
		}

		// A full batch means there may be more. The cursor only moves forward, so
		// the chain ends on the first short batch.
		if ( count( $ids ) >= self::INTEGRATION_REINDEX_BATCH ) {
			self::queue_integration_reindex( $key, (int) max( $ids ) );
		}
	}

	/**
	 * Map a space's `type` to a search-index `visibility`.
	 *
	 * Space type is enum('open','private','secret'); only 'open' spaces are
	 * publicly searchable. Both 'private' and 'secret' must index as private so
	 * SearchService's `visibility = 'public'` filter excludes them from guest /
	 * non-member results. Centralised here so the indexing call sites cannot
	 * drift out of sync again.
	 *
	 * @param string $type Space type.
	 * @return string 'public' or 'private'.
	 */
	private static function space_visibility( string $type ): string {
		// Registry-derived, not a literal type list: content_requires_membership()
		// is true for every type whose visibility is not 'public', so a custom
		// registered type is gated without editing this method.
		return \BuddyNext\Spaces\SpaceTypeRegistry::instance()->content_requires_membership( $type )
			? 'private'
			: 'public';
	}

	/**
	 * Closing or opening a profile changes which of its text may be searched.
	 *
	 * @param int    $user_id User whose preference changed.
	 * @param string $key     Preference key.
	 * @return void
	 */
	public function on_privacy_preference_changed( int $user_id, string $key ): void {
		if ( 'profile_visibility' === $key ) {
			$this->on_index_user( $user_id );
		}
	}

	/**
	 * Handle buddynext_index_user — index or re-index a single user.
	 *
	 * @param int $user_id User ID to index.
	 * @return void
	 */
	public function on_index_user( int $user_id ): void {
		if ( buddynext_is_network_provisioning() ) {
			return;
		}
		// Inline, not queued: indexing ONE member is a single-row upsert, and
		// queuing it makes member searchability depend on Action Scheduler
		// actually running. On hosts with broken loopback (wp-cron/AS runner
		// unreachable - found on the 1.0.4 dist-zip QA install) every member
		// stayed unsearchable forever: directory search, DM recipient search,
		// and unified search all returned nothing. Bulk paths (reindex_all,
		// posts, spaces) stay on the queue - they are the bursty work.
		$this->async_index_user( $user_id );
	}

	/**
	 * Handle buddynext_post_created — index a newly created post.
	 *
	 * The $type parameter is received from the hook but not used here because
	 * the post type is read from the database row inside async_index_post.
	 *
	 * @param int    $post_id Post ID.
	 * @param int    $user_id Author user ID.
	 * @param string $type    Post type slug (received from hook, unused here).
	 * @return void
	 */
	public function on_post_created( int $post_id, int $user_id = 0, string $type = '' ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		// Inline, like a member (on_index_user()): one post is one SELECT and one
		// upsert, and a queued job made post search depend on Action Scheduler
		// running. On a host whose queue never runs, no new post was ever
		// searchable (card 10501591033). Bulk work stays on the queue.
		$this->async_index_post( $post_id, $user_id );
	}

	/**
	 * Handle buddynext_post_deleted — remove a post from the index.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public function on_post_deleted( int $post_id ): void {
		// Inline for the same reason as on_post_created(): a deleted or removed
		// post must leave search even when the queue does not run.
		$this->async_deindex_post( $post_id );

		// A reshare of this post is now a dead end — the shared original is gone, so a
		// search hit opens to an "unavailable" card. Deindex the reshares at the
		// SOURCE (here), not by filtering them out on every read: the read-time filter
		// left the search count and pager counting rows the list dropped, so the Posts
		// tab read "6" over 4 cards and a page of all-dead reshares rendered empty. The
		// reshare POST still exists and still renders in the feed as unavailable; it
		// only leaves search. Card 10264292524.
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$bn_reshare_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}bn_posts WHERE type = 'share' AND shared_post_id = %d",
				$post_id
			)
		);
		// The reshares are the bulk part (a popular post has thousands), so they
		// stay queued; SearchService also drops a dead reshare from results.
		foreach ( $bn_reshare_ids as $bn_reshare_id ) {
			$this->dispatch( 'buddynext_async_deindex_post', array( (int) $bn_reshare_id ) );
		}
	}

	/**
	 * Handle buddynext_post_updated — re-index an edited post.
	 *
	 * Re-runs the same async indexer as creation: async_index_post() re-reads the
	 * row and recomputes both content and visibility (post privacy AND account
	 * privacy), so an edit or a privacy flip is reflected in the index.
	 *
	 * @param int   $post_id Post ID.
	 * @param int   $user_id Author ID.
	 * @param array $fields  Changed fields (unused; the indexer re-reads the row).
	 * @return void
	 */
	public function on_post_updated( int $post_id, int $user_id = 0, array $fields = array() ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		$this->async_index_post( $post_id, $user_id );
	}

	/**
	 * Handle buddynext_user_search_visibility_changed — reindex a member's posts.
	 *
	 * Fired when a member toggles an account-level setting that governs whether
	 * their posts appear in global search (private account / search-indexable).
	 * Each published post is re-indexed so its stored visibility matches the new
	 * setting. One chained action walks the posts a page at a time.
	 *
	 * This used to queue one action per post: a member with 50k posts put 50k
	 * Action Scheduler rows (and about 150k log rows) in the queue from one
	 * settings save.
	 *
	 * @param int $user_id The member whose search visibility changed.
	 * @return void
	 */
	public function on_user_search_visibility_changed( int $user_id ): void {
		if ( $user_id <= 0 ) {
			return;
		}

		$this->dispatch( 'buddynext_async_reindex_user_posts', array( $user_id, 0 ) );
	}

	/**
	 * Re-index one keyset page of a member's published posts, then queue the next.
	 *
	 * @param int $user_id Member.
	 * @param int $after   Keyset cursor: the last post id already done.
	 * @return void
	 */
	public function async_reindex_user_posts( int $user_id, int $after = 0 ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$post_ids = array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT id FROM {$wpdb->prefix}bn_posts
					  WHERE user_id = %d AND status = 'published' AND id > %d
					  ORDER BY id ASC
					  LIMIT %d",
					$user_id,
					$after,
					self::REINDEX_BATCH
				)
			)
		);

		foreach ( $post_ids as $post_id ) {
			$this->async_index_post( $post_id, $user_id );
		}

		if ( self::REINDEX_BATCH === count( $post_ids ) ) {
			$this->dispatch( 'buddynext_async_reindex_user_posts', array( $user_id, (int) end( $post_ids ) ) );
		}
	}

	/**
	 * Handle buddynext_space_created — index a newly created space.
	 *
	 * The $user_id parameter is received from the hook but not used here because
	 * the owner is read from the database row inside async_index_space.
	 *
	 * @param int $space_id Space ID.
	 * @param int $user_id  Owner user ID (received from hook, unused here).
	 * @return void
	 */
	public function on_space_created( int $space_id, int $user_id ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		// Inline: one space row, same reason as on_post_created().
		$this->async_index_space( $space_id );
	}

	/**
	 * A space was archived or restored: it and its sub-spaces leave the search, or come back.
	 *
	 * @since 1.3.6
	 *
	 * @param int $space_id Space ID.
	 * @return void
	 */
	public function on_space_archive_changed( $space_id ): void {
		foreach ( array_merge( array( (int) $space_id ), buddynext_service( 'spaces' )->subspace_ids( (int) $space_id ) ) as $id ) {
			$this->on_space_updated( $id );
		}
	}

	/**
	 * Handle buddynext_space_updated — re-index a space after an update.
	 *
	 * @param int $space_id Space ID.
	 * @return void
	 */
	public function on_space_updated( int $space_id ): void {
		// The space's own row inline; its posts below are the bulk part.
		$this->async_index_space( $space_id );

		// The space row is not the only thing indexed under this space.
		//
		// Re-indexing only the space row left every POST inside it untouched, so
		// an open space full of public posts, switched to private or secret, kept
		// all of those posts at visibility 'public'. The guest search gate is
		// `visibility = 'public'`, so anonymous visitors could still pull their
		// titles and bodies out of a space they have no access to.
		//
		// Forget any ceiling memoised earlier in THIS request before deciding
		// anything: the space's type is what just changed, and a value cached
		// before the change would clamp - or re-open - against the old type.
		\BuddyNext\Search\SearchService::flush_space_ceiling( $space_id );

		// Clamping runs SYNCHRONOUSLY and first. It is the security-critical
		// direction, so it must not wait on a queue worker that may be delayed or
		// absent, and it is a single UPDATE regardless of how many posts the
		// space holds.
		buddynext_service( 'search' )->clamp_space_visibility( $space_id );

		// The opposite direction - a private space re-opened - cannot be resolved
		// from the index alone, because a row's 'private' does not record whether
		// it came from the space ceiling, the post's own privacy, or a private
		// author account. Those posts are re-indexed so each is decided by the
		// same rule that wrote it in the first place. Async and batched: this one
		// is not a leak, and a large space should not block the request.
		// One pending pass per space: saving the space settings again before it
		// starts would only queue the same re-read.
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			\BuddyNext\Core\CronScheduler::enqueue_once( 'buddynext_async_reindex_space_posts', array( $space_id, 0 ) );
			return;
		}
		$this->dispatch( 'buddynext_async_reindex_space_posts', array( $space_id, 0 ) );
	}

	/**
	 * Re-index one batch of a space's posts, then queue the next.
	 *
	 * Walks in batches so a space holding tens of thousands of posts cannot pin a
	 * request or a single queue job. Each post goes back through async_index_post,
	 * which is the same path that indexed it originally - so post privacy, private
	 * author accounts and the space ceiling are all re-evaluated by one rule
	 * rather than a second copy of it living here.
	 *
	 * Walks by post id (id > the last one done), not OFFSET: an OFFSET read skips the rows before it on every batch, so
	 * a space with tens of thousands of posts got slower with each one.
	 *
	 * @param int $space_id Space to walk.
	 * @param int $after_id Last post id already done (0 to start).
	 * @return void
	 */
	public function async_reindex_space_posts( int $space_id, int $after_id = 0 ): void {
		global $wpdb;

		if ( $space_id <= 0 ) {
			return;
		}

		\BuddyNext\Search\SearchService::flush_space_ceiling( $space_id );

		$batch = 200;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, user_id
				   FROM {$wpdb->prefix}bn_posts
				  WHERE space_id = %d
				    AND status = 'published'
				    AND id > %d
				  ORDER BY id ASC
				  LIMIT %d",
				$space_id,
				$after_id,
				$batch
			),
			ARRAY_A
		);

		if ( empty( $rows ) ) {
			return;
		}

		foreach ( $rows as $row ) {
			$this->async_index_post( (int) $row['id'], (int) $row['user_id'] );
		}

		// Only queue another pass when this one was full; a short batch is the end.
		if ( count( $rows ) === $batch ) {
			$this->dispatch( 'buddynext_async_reindex_space_posts', array( $space_id, (int) end( $rows )['id'] ) );
		}
	}

	/**
	 * Handle buddynext_space_deleted — remove a space from the index.
	 *
	 * @param int $space_id Space ID.
	 * @return void
	 */
	public function on_space_deleted( int $space_id ): void {
		$this->async_deindex_space( $space_id );
	}

	/**
	 * Synchronous fallback: index a single user.
	 *
	 * Called either by Action Scheduler or inline when AS is absent.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	public function async_index_user( int $user_id ): void {
		buddynext_service( 'profiles' )->index_user( $user_id );
	}

	/**
	 * Re-index the members holding a value for one profile field, by user-id range.
	 *
	 * Queued once per profile-mirror rebuild batch. The range, not the id list,
	 * travels in the args, so the action stays three ints (Action Scheduler keeps
	 * args under 191 characters in an indexed column and spills longer ones).
	 *
	 * @param int $field_id Profile field whose values changed.
	 * @param int $from_id  First user id of the batch (inclusive).
	 * @param int $to_id    Last user id of the batch (inclusive).
	 * @return void
	 */
	public function async_index_users( $field_id, $from_id = 0, $to_id = 0 ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one bounded background read.
		$user_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT user_id FROM {$wpdb->prefix}bn_profile_values WHERE field_id = %d AND user_id BETWEEN %d AND %d",
				(int) $field_id,
				(int) $from_id,
				(int) $to_id
			)
		);
		foreach ( array_map( 'intval', $user_ids ) as $user_id ) {
			$this->async_index_user( $user_id );
		}
	}

	/**
	 * The search-index visibility for a post row.
	 *
	 * A post is publicly searchable ONLY when its own privacy is 'public', it is
	 * not a members-only post, and its author's account is not followers-only.
	 * The guest search gate is literally `visibility = 'public'`, so anything that
	 * is not visible to a logged-out visitor must be indexed 'private' or its body
	 * leaks: a members-only post (the 1.2.0 audience gate, bn_posts.members_only)
	 * is exactly that - visible to members, never to guests - and was previously
	 * indexed 'public' because this decision read privacy alone. The single seam
	 * both the per-post and bulk indexers call, so the two can never disagree.
	 *
	 * @param array<string,mixed> $row A bn_posts row carrying privacy, members_only, user_id.
	 * @return string 'public' or 'private'.
	 */
	private static function post_index_visibility( array $row ): string {
		$author_id = (int) ( $row['user_id'] ?? 0 );
		$is_public = 'public' === ( $row['privacy'] ?? '' )
			&& empty( $row['members_only'] )
			&& ! buddynext_service( 'follows' )->is_private_account( $author_id );

		return $is_public ? 'public' : 'private';
	}

	/**
	 * Index a single post (inline on create and edit; also the queued worker).
	 *
	 * Reads post data from bn_posts and upserts it into bn_search_index.
	 * Skips posts that are not in published status so the index stays clean.
	 *
	 * The $user_id parameter is accepted to match the hook signature (the
	 * author is read from the database row to ensure accuracy).
	 *
	 * @param int $post_id Post ID.
	 * @param int $user_id Author user ID (hook arg, owner resolved from DB).
	 * @return void
	 */
	public function async_index_post( int $post_id, int $user_id ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, user_id, type, content, link_meta, privacy, members_only, status, space_id
				 FROM {$wpdb->prefix}bn_posts
				 WHERE id = %d",
				$post_id
			),
			ARRAY_A
		);

		if ( ! $row || 'published' !== $row['status'] ) {
			return;
		}

		$author_id  = (int) $row['user_id'];
		$visibility = self::post_index_visibility( $row );
		$content    = self::post_index_text( $row );

		buddynext_service( 'search' )->index(
			'post',
			$post_id,
			'',
			$content,
			$author_id,
			$visibility,
			(int) $row['space_id']
		);
	}

	/**
	 * A post's text as the search index keeps it.
	 *
	 * Posts are plain text, so tags are not stripped (that deleted "<3 this ->").
	 * The text is stored entity-escaped, the form SearchSnippet reads: it strips
	 * real tags, then decodes, so the member's own "<" and ">" come back as typed.
	 *
	 * An article card has no text of its own, so it is found by the article's title and summary,
	 * read from the article itself: the copy on the card is from the day it was published.
	 *
	 * @param array<string,mixed> $row Post row with id, type, content and link_meta.
	 * @return string Index text.
	 */
	private static function post_index_text( array $row ): string {
		$text = buddynext_text_to_html( buddynext_member_text( 'post', (int) $row['id'], (string) $row['content'] ) );
		if ( BlogPostListener::TYPE !== $row['type'] ) {
			return $text;
		}

		$meta  = json_decode( (string) $row['link_meta'], true );
		$meta  = is_array( $meta ) ? BlogPostListener::live_link_meta( $meta ) : array();
		$words = implode( ' ', array_filter( array( $meta['title'] ?? '', $meta['description'] ?? '' ) ) );

		return trim( $text . ' ' . buddynext_text_to_html( html_entity_decode( $words, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ); // decode-ok: escaped again in the same call, stored as text.
	}

	/**
	 * Remove a single post from the index (inline on delete; also the queued worker).
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public function async_deindex_post( int $post_id ): void {
		buddynext_service( 'search' )->deindex( 'post', $post_id );
	}

	/**
	 * Index a single space (inline on create and edit; also the queued worker).
	 *
	 * Reads space data from bn_spaces and upserts it into bn_search_index.
	 * Secret spaces are indexed as private so they do not surface in public results.
	 *
	 * @param int $space_id Space ID.
	 * @return void
	 */
	public function async_index_space( int $space_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$wpdb->prefix}bn_spaces WHERE id = %d", $space_id ),
			ARRAY_A
		);

		if ( $row ) {
			$this->index_space_row( $row );
		}
	}

	/**
	 * Index (or drop) one space's own search row. The single path for the
	 * per-space job and the full reindex, so both index the same content.
	 *
	 * @param array<string,mixed> $row Full bn_spaces row.
	 * @return void
	 */
	private function index_space_row( array $row ): void {
		$space_id = (int) $row['id'];
		$search   = buddynext_service( 'search' );

		// Archived spaces must not stay searchable — drop them from the index.
		// Archiving and restoring run this too, for the space and its sub-spaces.
		// The space's own flag comes from this fresh row, so indexing never caches a row that is still being saved.
		if ( 1 === (int) $row['is_archived'] || buddynext_service( 'spaces' )->is_archived( (int) ( $row['parent_id'] ?? 0 ) ) ) {
			$this->deindex_space_everywhere( $space_id );
			return;
		}

		/**
		 * Filters the search object_type a space is indexed under.
		 *
		 * Returning another slug (e.g. 'circle') lists the space in its own
		 * search section and tab instead of Spaces; name it with the
		 * `buddynext_search_type_labels` filter. Visibility rules are unchanged.
		 *
		 * @since 1.2.2
		 *
		 * @param string              $type Object type. Default 'space'.
		 * @param array<string,mixed> $row  The bn_spaces row (id, name, type, category_id, ...).
		 */
		$type = sanitize_key( (string) apply_filters( 'buddynext_search_space_object_type', 'space', $row ) );
		if ( '' === $type ) {
			$type = 'space';
		}
		if ( 'space' !== $type ) {
			SearchService::remember_space_type( $type );
		}
		// A space whose type changed must not linger under the old one.
		foreach ( SearchService::space_object_types() as $other ) {
			if ( $other !== $type ) {
				$search->deindex( $other, $space_id );
			}
		}

		// Fold the space's searchable + public custom field values into the index
		// content so a developer field (searchable:true, visibility:public) makes
		// the space discoverable. Members-only/private values are never indexed.
		$content       = wp_strip_all_tags( (string) ( $row['description'] ?? '' ) );
		$bn_field_text = SpaceFieldRegistry::instance()->searchable_public_text( $space_id );
		if ( '' !== $bn_field_text ) {
			$content = trim( $content . ' ' . $bn_field_text );
		}

		$search->index(
			$type,
			$space_id,
			(string) $row['name'],
			$content,
			(int) $row['owner_id'],
			self::space_visibility( (string) $row['type'] )
		);
	}

	/**
	 * Remove a space's own row under every type it may have been indexed as.
	 *
	 * @param int $space_id Space ID.
	 * @return void
	 */
	private function deindex_space_everywhere( int $space_id ): void {
		foreach ( SearchService::space_object_types() as $type ) {
			buddynext_service( 'search' )->deindex( $type, $space_id );
		}
	}

	/**
	 * Remove a single space from the index (inline on delete; also the queued worker).
	 *
	 * @param int $space_id Space ID.
	 * @return void
	 */
	public function async_deindex_space( int $space_id ): void {
		$this->deindex_space_everywhere( $space_id );
	}

	/**
	 * Perform the full batch reindex of all posts, users and spaces, and queue each integration's own content.
	 *
	 * This is the handler for the `buddynext_reindex_all` action hook. It does
	 * the actual indexing work in batches of 100 rows per entity type and fires
	 * `buddynext_reindex_complete` when finished. It must never call
	 * SearchService::schedule_reindex_all() — that would re-enqueue the same
	 * action and create an infinite loop.
	 *
	 * @return void
	 */
	public function handle_reindex_all(): void {
		global $wpdb;

		$search_service = buddynext_service( 'search' );
		$batch_size     = 100;

		// Index posts. KEYSET, not OFFSET.
		//
		// This walked the table with LIMIT/OFFSET, which MySQL satisfies by counting rows it
		// then throws away: at 1M posts the last batch is OFFSET 999,900, so the job is
		// O(n^2/batch) and gets slower the further it gets. It is a background job, so nobody
		// waits on it — it just quietly takes hours instead of minutes, and can time out before
		// the tail is ever indexed. Keyset makes every batch cost the same.
		$after_post = 0;
		do {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, user_id, type, content, link_meta, privacy, members_only, status, space_id
					 FROM {$wpdb->prefix}bn_posts
					 WHERE status = 'published' AND id > %d
					 ORDER BY id ASC
					 LIMIT %d",
					$after_post,
					$batch_size
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

			BlogPostListener::prime_sources( (array) $rows );
			foreach ( (array) $rows as $row ) {
				$visibility = self::post_index_visibility( $row );

				$search_service->index(
					'post',
					(int) $row['id'],
					'',
					self::post_index_text( $row ),
					(int) $row['user_id'],
					$visibility,
					(int) $row['space_id']
				);
			}

			$fetched_posts = count( (array) $rows );

			if ( ! empty( $rows ) ) {
				$after_post = (int) end( $rows )['id'];
			}
		} while ( $fetched_posts === $batch_size );

		// Index users.
		$profiles_service = buddynext_service( 'profiles' );
		$after_user       = 0;
		do {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
			$user_ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->users} WHERE ID > %d" . buddynext_member_scope_sql( $wpdb->users . '.ID', ' AND ' ) . ' ORDER BY ID ASC LIMIT %d',
					$after_user,
					$batch_size
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

			foreach ( (array) $user_ids as $uid ) {
				$after_user = (int) $uid;
				$profiles_service->index_user( (int) $uid );
			}
			$fetched_users = count( (array) $user_ids );
		} while ( $fetched_users === $batch_size );

		// Index spaces. Keyset, same reason.
		$after_space = 0;
		do {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$space_rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT *
					 FROM {$wpdb->prefix}bn_spaces
					 WHERE id > %d
					 ORDER BY id ASC
					 LIMIT %d",
					$after_space,
					$batch_size
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

			foreach ( (array) $space_rows as $space_row ) {
				$this->index_space_row( $space_row );
			}

			$fetched_spaces = count( (array) $space_rows );

			if ( ! empty( $space_rows ) ) {
				$after_space = (int) end( $space_rows )['id'];
			}
		} while ( $fetched_spaces === $batch_size );

		// Forum topics, events, jobs and listings live in their own plugins, so each bridge re-indexes its own in the background.
		foreach ( buddynext_integrations() as $key => $entry ) {
			if ( $entry['has_search'] ) {
				self::queue_integration_reindex( (string) $key, 0 );
			}
		}

		// Record completion so the admin Tools screen can show when the index was
		// last fully rebuilt (SearchService::index_stats()).
		update_option( 'buddynext_search_last_reindex', time(), false );

		do_action( 'buddynext_reindex_complete' );
	}

	/**
	 * Dispatch a hook via Action Scheduler or run it inline.
	 *
	 * When Action Scheduler is available the job is queued for async execution,
	 * once: an identical job still pending (a privacy flipped twice) is not
	 * queued again (args are ids, the job reads current state). When it is absent the hook is fired immediately via do_action_ref_array()
	 * so the synchronous fallback handlers registered in init() handle it.
	 *
	 * @param string  $hook Hook name to dispatch.
	 * @param mixed[] $args Arguments to pass to the hook.
	 * @return void
	 */
	private function dispatch( string $hook, array $args ): void {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			\BuddyNext\Core\CronScheduler::enqueue_once( $hook, $args );
		} else {
			do_action_ref_array( $hook, $args );
		}
	}
}
