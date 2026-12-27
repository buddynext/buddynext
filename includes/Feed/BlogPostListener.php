<?php
/**
 * Site tracking: publish a feed card when a WordPress post is published.
 *
 * WordPress is a blogging platform first, and a community running on it expects
 * a member's published article to show up in the feed - BuddyPress has shipped
 * this as a core component (Site Tracking) for years. BuddyNext reacted to no
 * post transition at all, so publishing an article put nothing in the feed.
 *
 * It also mattered for migration: the importer brings historical BuddyPress
 * `new_blog_post` activity across, so a migrated community had blog cards in
 * its feed and then silently stopped producing new ones.
 *
 * @package BuddyNext\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Feed;

use BuddyNext\Bridges\MemberBlogBridge;
use BuddyNext\Contracts\ListenerInterface;
use BuddyNext\Core\CronScheduler;

/**
 * Publishes and retracts activity cards for published site content.
 */
class BlogPostListener implements ListenerInterface {

	/**
	 * The feed card type these activities are stored as.
	 *
	 * Its OWN type, not the generic 'link'. The bridge contract requires a real
	 * PostService type per integration so Explore and the feed can classify and
	 * filter it, and so it gets its own renderer seam - which is what lets a
	 * blog post render as an article card rather than a bare URL row.
	 */
	public const TYPE = 'article';

	/**
	 * Meta key carrying the source post id on the activity card.
	 *
	 * Keyed on the ID rather than the URL because a permalink can change (slug
	 * edits, a permalink-structure change), and a card that can no longer be
	 * found is a card that can never be retracted.
	 */
	public const META_POST_ID = 'source_post_id';

	/**
	 * Post meta on the WordPress post: the BuddyNext space its author wrote it for.
	 *
	 * Written by MemberBlogBridge from Member Blog's form. The same key is used on
	 * MediaVerse albums (Media\Galleries::SPACE_META), so it is only ever read from
	 * a post of type 'post', never queried by key alone.
	 *
	 * @since 1.3.0
	 */
	public const SPACE_META = '_bn_space_id';

	/**
	 * Action Scheduler hook that re-places article cards after the "Articles in
	 * Spaces" switch changes.
	 *
	 * @since 1.3.0
	 */
	public const RESYNC_HOOK = 'buddynext_resync_article_spaces';

	/**
	 * Articles per resync batch.
	 *
	 * @since 1.3.0
	 */
	private const RESYNC_BATCH = 25;

	/**
	 * Posts per batch of the one-time article crop pass.
	 *
	 * @since 1.3.0
	 */
	private const CROP_BATCH = 20;

	/**
	 * The feed card for a post, if one exists.
	 *
	 * The authoritative "is this article already in the feed?" answer, keyed on
	 * the post id held in the card's link_meta rather than on the permalink -
	 * a permalink can change, and a card that cannot be found is a card that
	 * can neither be de-duplicated nor retracted.
	 *
	 * Public and static because the comment sync resolves the same pairing and
	 * must not hold a second opinion about it.
	 *
	 * @param int $post_id WordPress post id.
	 * @return int Feed card id, or 0.
	 */
	public static function card_id_for_post( int $post_id ): int {
		global $wpdb;

		if ( $post_id <= 0 ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}bn_posts
				  WHERE type = %s
				    AND JSON_EXTRACT( link_meta, %s ) = %d
				  ORDER BY id DESC LIMIT 1",
				self::TYPE,
				'$."' . self::META_POST_ID . '"',
				$post_id
			)
		);
	}

	/**
	 * The feed cards of a page of articles, in one query: the same pairing as card_id_for_post().
	 *
	 * @since 1.3.5
	 *
	 * @param int[] $post_ids WordPress post ids.
	 * @return array<int,int> Card id by WordPress post id; a post without a card is absent.
	 */
	public static function card_ids_for_posts( array $post_ids ): array {
		global $wpdb;

		$ids = array_filter( array_map( 'intval', $post_ids ) );
		if ( array() === $ids ) {
			return array();
		}
		$path = '$."' . self::META_POST_ID . '"';
		$in   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- $in is a list of %d.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT MAX( id ) AS card_id, CAST( JSON_EXTRACT( link_meta, %s ) AS UNSIGNED ) AS post_id
				   FROM {$wpdb->prefix}bn_posts
				  WHERE type = %s AND JSON_EXTRACT( link_meta, %s ) IN ( {$in} )
				  GROUP BY post_id",
				array_merge( array( $path, self::TYPE, $path ), $ids )
			)
		);
		// phpcs:enable
		return array_map( 'intval', array_column( (array) $rows, 'card_id', 'post_id' ) );
	}

	/**
	 * SQL that holds when the WordPress post in $column has a card: the same
	 * pairing as card_id_for_post(), for set queries that must not ask per post.
	 *
	 * @since 1.3.1
	 *
	 * @param string $column Table-qualified post id column, e.g. 'c.comment_post_ID'.
	 * @return string Bare EXISTS predicate.
	 */
	public static function carded_where( string $column ): string {
		global $wpdb;

		return $wpdb->prepare(
			"EXISTS ( SELECT 1 FROM {$wpdb->prefix}bn_posts bn_card WHERE bn_card.type = %s AND JSON_EXTRACT( bn_card.link_meta, %s ) = {$column} )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $column is a caller-supplied column name, never input.
			self::TYPE,
			'$."' . self::META_POST_ID . '"'
		);
	}

	/**
	 * Hook into the post lifecycle and the renderer seam.
	 *
	 * @return void
	 */
	public function register(): void {
		// wp_after_insert_post, not transition_post_status, and the difference is
		// visible on the card: transition fires while the post row is being
		// written, BEFORE its meta and terms are saved, so the featured image is
		// not attached yet and every card came out with an empty cover. This
		// hook fires once everything belonging to the post is on disk, and it
		// hands over the previous post object so the publish transition is still
		// detectable.
		add_action( 'wp_after_insert_post', array( $this, 'on_after_insert' ), 10, 4 );
		add_action( 'before_delete_post', array( $this, 'on_delete' ) );
		add_action( 'buddynext_user_verified', array( $this, 'on_user_verified' ) );
		// A deleted space's article cards go back to the site-wide feed before its
		// posts are removed: the big-space path deletes posts in background chunks
		// right after the queued hook, the one-request path right after deleting.
		add_action( 'buddynext_space_delete_queued', array( $this, 'on_space_deleting' ) );
		add_action( 'buddynext_space_deleting', array( $this, 'on_space_deleting' ) );
		add_filter( 'buddynext_render_post_body_' . self::TYPE, array( $this, 'render_card' ), 10, 2 );
		add_filter( 'buddynext_integrations', array( $this, 'register_integration' ) );

		// Article cover and thumbnail crops: cut for a published article's featured
		// image only, never for every upload. The meta hooks catch a featured image
		// set after the post was saved (Member Blog writes _thumbnail_id once
		// wp_insert_post() has returned, so wp_after_insert_post sees none).
		ArticleImage::register();
		add_action( 'added_post_meta', array( $this, 'on_thumbnail_set' ), 10, 4 );
		add_action( 'updated_post_meta', array( $this, 'on_thumbnail_set' ), 10, 4 );
		add_action( ArticleImage::REGEN_HOOK, array( $this, 'regen_crops_batch' ), 10, 2 );

		// The "Articles in Spaces" switch: its flip re-places the cards in batches.
		add_action( 'buddynext_integration_subtab_changed', array( $this, 'on_subtab_changed' ), 10, 3 );
		add_action( self::RESYNC_HOOK, array( $this, 'resync_space_cards' ), 10, 2 );
		add_action( 'buddynext_space_fields_saved', array( $this, 'on_space_fields_saved' ), 10, 3 );

		// The composer and app article counts drop their cache when a post changes.
		ArticleProvider::register();
	}

	/**
	 * Declare the owner-facing toggle.
	 *
	 * Site tracking is the one "integration" whose partner is WordPress itself,
	 * so unlike a bridge there is no plugin to detect - it is always available.
	 * It still declares an entry because an owner whose members publish
	 * constantly needs one switch to stop the feed filling with articles, and
	 * the Integrations screen is where they will look for it.
	 *
	 * @param array<string, array<string, mixed>> $items Registered integrations.
	 * @return array<string, array<string, mixed>>
	 */
	public function register_integration( array $items ): array {
		$items['blog'] = array(
			'label'      => __( 'Articles', 'buddynext' ),
			'version'    => null,
			'has_nav'    => false,
			'has_feed'   => true,
			'has_search' => false,
			// Site blog tracking is core, so its row carries the BuddyNext mark.
			'icon'       => BUDDYNEXT_URL . 'assets/img/companions/buddynext.svg',
		);

		return $items;
	}

	/**
	 * Which post types produce a feed card.
	 *
	 * Only `post` by default. A site with forty custom post types must not have
	 * every one of them flood the community feed the moment this ships, so
	 * adding a type is an explicit opt-in.
	 *
	 * @return string[]
	 */
	private function tracked_types(): array {
		/**
		 * Filter the post types whose publication posts a feed card.
		 *
		 * @param string[] $types Post type slugs. Default: array( 'post' ).
		 */
		return array_map( 'strval', (array) apply_filters( 'buddynext_site_tracking_post_types', array( 'post' ) ) );
	}

	/**
	 * Keep a post's card matching whether the post can be shown to everyone.
	 *
	 * Runs only for a post that is or was published, so draft autosaves cost
	 * nothing. Shareable (published, no password): restore a card an earlier
	 * unpublish withdrew - same card, date, reactions and comments - or, when the
	 * post has just become public, publish the first one. Not shareable (unpublished, trashed, private, or a password
	 * added): withdraw the card, reversibly. A permanent delete removes it
	 * (on_delete()).
	 *
	 * @param int           $post_id     Post id.
	 * @param \WP_Post|null $post        The post after the write.
	 * @param bool          $update      Whether this is an update.
	 * @param \WP_Post|null $post_before The post before the write, null on create.
	 * @return void
	 */
	public function on_after_insert( $post_id, $post, $update, $post_before ): void {
		// Switched to another site of a network: the community tables are not there.
		if ( ! buddynext_is_community_site() ) {
			return;
		}
		if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, $this->tracked_types(), true ) ) {
			return;
		}

		$was_published = $post_before instanceof \WP_Post && 'publish' === $post_before->post_status;
		if ( ! $was_published && 'publish' !== $post->post_status ) {
			return;
		}

		// A new author chosen in the editor takes the card along.
		if ( $post_before instanceof \WP_Post && (int) $post_before->post_author !== (int) $post->post_author ) {
			( new PostService() )->follow_source_authors( (int) $post_before->post_author );
		}

		if ( ! self::is_shareable( $post ) ) {
			IntegrationActivity::withdraw_by_meta( self::TYPE, self::META_POST_ID, (int) $post->ID );
			// The index holds its title and summary, so they leave search with the card.
			do_action( 'buddynext_async_deindex_post', self::card_id_for_post( (int) $post->ID ) );
			return;
		}

		// Before the feed toggle: the profile Articles tab reads the crops too.
		ArticleImage::ensure_crops( (int) get_post_thumbnail_id( $post ) );

		if ( ! buddynext_integration_enabled( 'blog', 'feed' ) ) {
			return;
		}

		// The space first, then the status: a card restored here is never live in a
		// space the post no longer belongs to. Moves the one existing card in place;
		// a no-op when there is none yet or it is already where it belongs.
		IntegrationActivity::set_space_by_meta( self::TYPE, self::META_POST_ID, (int) $post->ID, self::space_for( $post ) );

		$restored = IntegrationActivity::restore_by_meta( self::TYPE, self::META_POST_ID, (int) $post->ID ) > 0;

		// Search finds the card by the article's title and summary, so an edit reaches it too.
		$card_id = self::card_id_for_post( (int) $post->ID );
		if ( $card_id > 0 ) {
			do_action( 'buddynext_async_index_post', $card_id, (int) $post->post_author );
		}
		if ( $restored ) {
			return;
		}

		// A new card only when the post has just become public: that is the news
		// the feed carries. An edit to a post that was already public never posts
		// it as new, whether it never had a card (published before BuddyNext, or
		// while the feed was off) or an admin deleted its card.
		if ( $post_before instanceof \WP_Post && self::is_shareable( $post_before ) ) {
			return;
		}

		$this->publish_card( $post );
	}

	/**
	 * Cut the article crops when a published article's featured image is set or replaced.
	 *
	 * The card reads the image live, so a replaced image's old crop is simply no
	 * longer used; its files are left alone because another post may share them.
	 *
	 * @since 1.3.0
	 *
	 * @param int    $meta_id    Meta row id.
	 * @param int    $object_id  Post id.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value New value (the attachment id for _thumbnail_id).
	 * @return void
	 */
	public function on_thumbnail_set( $meta_id, $object_id, $meta_key, $meta_value ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- the meta hooks pass the row id first.
		if ( '_thumbnail_id' !== $meta_key ) {
			return;
		}
		$post = get_post( (int) $object_id );
		if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, $this->tracked_types(), true ) || ! self::is_shareable( $post ) ) {
			return;
		}
		ArticleImage::ensure_crops( (int) $meta_value );
	}

	/**
	 * One batch of the one-time crop pass over articles published before 1.3.0.
	 *
	 * Walks published, unprotected tracked-type posts that have a featured image,
	 * 20 at a time in post id order (keyset on the primary key, the cursor in the
	 * action args), and cuts the crops each featured image lacks. Images that
	 * already have both are skipped without being loaded, so a re-run or a resumed
	 * chain does no work. Queues the next batch with the last id seen; an empty
	 * batch ends the chain with one full page-cache purge, only if any crop was cut.
	 *
	 * @since 1.3.0
	 *
	 * @param int $cursor  Last post id handled.
	 * @param int $changed 1 once any batch of this chain cut a crop.
	 * @return void
	 */
	public function regen_crops_batch( $cursor = 0, $changed = 0 ): void {
		global $wpdb;

		$cursor  = max( 0, (int) $cursor );
		$changed = (int) $changed;
		$types   = $this->tracked_types();
		if ( array() === $types ) {
			return;
		}

		$in = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $in is a counted list of %s placeholders; every value is bound.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, pm.meta_value AS thumb FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_thumbnail_id'
				 WHERE p.ID > %d AND p.post_status = 'publish' AND p.post_password = '' AND p.post_type IN ( {$in} )
				 ORDER BY p.ID ASC
				 LIMIT %d",
				array_merge( array( $cursor ), $types, array( self::CROP_BATCH ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		if ( array() === $rows ) {
			if ( $changed > 0 ) {
				\BuddyNext\Core\PageCachePurger::purge_all();
			}
			return;
		}

		foreach ( $rows as $row ) {
			if ( ArticleImage::ensure_crops( (int) $row['thumb'] ) ) {
				$changed = 1;
			}
		}

		self::queue_crop_batch( (int) end( $rows )['ID'], $changed );
	}

	/**
	 * Queue a crop batch through Action Scheduler, or WP-Cron where it is absent.
	 *
	 * @since 1.3.0
	 *
	 * @param int $cursor  Last post id handled.
	 * @param int $changed 1 once any crop was cut.
	 * @return void
	 */
	public static function queue_crop_batch( int $cursor, int $changed = 0 ): void {
		$args = array( $cursor, $changed );
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			CronScheduler::enqueue_once( ArticleImage::REGEN_HOOK, $args );
			return;
		}
		if ( ! wp_next_scheduled( ArticleImage::REGEN_HOOK, $args ) ) {
			wp_schedule_single_event( time(), ArticleImage::REGEN_HOOK, $args );
		}
	}

	/**
	 * Whether articles may be written for, and listed in, a Space.
	 *
	 * The owner's "Articles in Spaces" switch (Integration Settings, Blog row; on by
	 * default). It reads the stored switch alone, not the Navigation switch or Member
	 * Blog's presence: those hide the surface, but where an existing card lives must
	 * not shuffle because a partner was deactivated.
	 *
	 * @since 1.3.0
	 *
	 * @return bool
	 */
	public static function spaces_enabled(): bool {
		return '0' !== (string) get_option( 'buddynext_integration_' . MemberBlogBridge::INTEGRATION . '_subtab_spaces', '1' );
	}

	/**
	 * Whether articles may be written for, and listed in, one particular Space.
	 *
	 * The site-wide switch AND the Space owner's "Articles tab" switch (on by default,
	 * stored with the Space's other tab switches).
	 *
	 * @since 1.3.0
	 *
	 * @param int $space_id Space id.
	 * @return bool
	 */
	public static function space_enabled( int $space_id ): bool {
		// A boolean field reads back as a real bool: only an explicit off is false.
		return self::spaces_enabled() && false !== buddynext_get_space_field( $space_id, MemberBlogBridge::SPACE_FIELD );
	}

	/**
	 * Re-place the article cards when "Articles in Spaces" is switched.
	 *
	 * @since 1.3.0
	 *
	 * @param string $key Integration key.
	 * @param string $sub Sub-tab key.
	 * @param bool   $on  New state.
	 * @return void
	 */
	public function on_subtab_changed( $key, $sub, $on ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- hook signature.
		if ( MemberBlogBridge::INTEGRATION !== $key || 'spaces' !== $sub ) {
			return;
		}
		self::queue_resync( 0 );
	}

	/**
	 * Re-place one Space's article cards when its owner switches its Articles tab.
	 *
	 * @since 1.3.0
	 *
	 * @param int                 $space_id Space id.
	 * @param array<string,mixed> $saved    Saved fields (unused).
	 * @param string[]            $changed  Keys whose value changed.
	 * @return void
	 */
	public function on_space_fields_saved( $space_id, $saved = array(), $changed = array() ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- hook signature.
		if ( in_array( MemberBlogBridge::SPACE_FIELD, (array) $changed, true ) ) {
			self::queue_resync( 0, (int) $space_id );
		}
	}

	/**
	 * Queue one resync batch.
	 *
	 * @since 1.3.0
	 *
	 * @param int $cursor   Last postmeta id handled.
	 * @param int $space_id Limit the batch to one Space (0 = every Space).
	 * @return void
	 */
	private static function queue_resync( int $cursor, int $space_id = 0 ): void {
		$args = array( $cursor, $space_id );
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			CronScheduler::enqueue_once( self::RESYNC_HOOK, $args );
			return;
		}
		if ( ! wp_next_scheduled( self::RESYNC_HOOK, $args ) ) {
			wp_schedule_single_event( time(), self::RESYNC_HOOK, $args );
		}
	}

	/**
	 * One batch of the card re-placement.
	 *
	 * Walks the articles that carry a Space on the core meta_key index, in meta_id
	 * order, and moves each one's card to where space_for() now says it belongs: an
	 * open Space's card goes site-wide while the switch is off and back when it is on,
	 * a private or secret Space's card never moves. Idempotent, so a rerun is harmless.
	 * Posts only: MediaVerse albums use the same meta key.
	 *
	 * @since 1.3.0
	 *
	 * @param int $cursor   Last postmeta id handled.
	 * @param int $space_id Limit the batch to one Space (0 = every Space).
	 * @return void
	 */
	public function resync_space_cards( $cursor = 0, $space_id = 0 ): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.meta_id, pm.post_id FROM {$wpdb->postmeta} pm
				 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 WHERE pm.meta_key = %s AND pm.meta_id > %d AND p.post_type = 'post' AND ( %d = 0 OR pm.meta_value = %s )
				 ORDER BY pm.meta_id ASC LIMIT %d",
				self::SPACE_META,
				(int) $cursor,
				(int) $space_id,
				(string) (int) $space_id,
				self::RESYNC_BATCH
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$last = (int) $cursor;
		foreach ( $rows as $row ) {
			$last = (int) $row['meta_id'];
			$post = get_post( (int) $row['post_id'] );
			if ( $post instanceof \WP_Post ) {
				IntegrationActivity::set_space_by_meta( self::TYPE, self::META_POST_ID, (int) $post->ID, self::space_for( $post ) );
			}
		}

		if ( self::RESYNC_BATCH === count( $rows ) ) {
			self::queue_resync( $last, (int) $space_id );
			return;
		}

		// Last batch: the pages that list these cards were cached before they moved.
		\BuddyNext\Core\PageCachePurger::purge_all();
	}

	/**
	 * Whether an article by this author may be newly associated with this space.
	 *
	 * The check for a new or changed association (space_for() decides for one
	 * already stored). Public (open) spaces only: an article is public at its own URL, so it may
	 * only be listed where everyone can read. The space must exist, not be archived
	 * or on its way out, and the author must be allowed to post there (active
	 * member meeting "Who can post"; SpacePostGuard::can_contribute()).
	 *
	 * @since 1.3.0
	 *
	 * @param int  $space_id          Space id.
	 * @param int  $author            Article author.
	 * @param bool $stored            True when re-checking an association already
	 *                                stored: the author's suspension is not applied.
	 * @return bool
	 */
	public static function space_accepts_article( int $space_id, int $author, bool $stored = false ): bool {
		if ( $space_id <= 0 || $author <= 0 || ! self::space_enabled( $space_id ) ) {
			return false;
		}
		$space = buddynext_service( 'spaces' )->get( $space_id );
		if ( null === $space || \BuddyNext\Spaces\SpaceTypeRegistry::instance()->content_requires_membership( (string) ( $space['type'] ?? '' ) ) ) {
			return false;
		}
		return $stored
			? \BuddyNext\Spaces\SpacePostGuard::can_contribute_ignoring_suspension( $space_id, $author )
			: \BuddyNext\Spaces\SpacePostGuard::can_contribute( $space_id, $author );
	}

	/**
	 * The space a post's card belongs in: the stored association while it holds,
	 * else 0 (site-wide).
	 *
	 * The association was validated when it was made (MemberBlogBridge). On every
	 * later save it is only re-checked for an open space: an author who can no
	 * longer post there moves the card site-wide. A space that has since become
	 * private or secret keeps the card, members-only (privacy space_members), even
	 * if the author has left it, so the members who saw it keep seeing it and it
	 * never turns public. A deleted space sends the card site-wide.
	 *
	 * @param \WP_Post $post Source post.
	 * @return int
	 */
	private static function space_for( \WP_Post $post ): int {
		if ( 'post' !== $post->post_type ) {
			return 0;
		}
		$space_id = (int) get_post_meta( (int) $post->ID, self::SPACE_META, true );
		if ( $space_id <= 0 ) {
			return 0;
		}
		$space = buddynext_service( 'spaces' )->get( $space_id );
		if ( null === $space ) {
			return 0;
		}
		if ( \BuddyNext\Spaces\SpaceTypeRegistry::instance()->content_requires_membership( (string) ( $space['type'] ?? '' ) ) ) {
			return $space_id;
		}
		// A suspension blocks new contributions only; it must not move an article
		// already in the space out of it on a re-save (it would stay moved after the
		// lift). Every other rule still applies.
		return self::space_accepts_article( $space_id, (int) $post->post_author, true ) ? $space_id : 0;
	}

	/**
	 * Move a space's article cards to the site-wide feed before the space goes.
	 *
	 * The article stays public at its own URL, so its card outlives the space
	 * rather than being deleted with it. The articles' stale association is
	 * removed too, so a later save cannot point the card at the space again.
	 * Safe to run twice.
	 *
	 * @since 1.3.0
	 *
	 * @param int $space_id Space being deleted.
	 * @return void
	 */
	public function on_space_deleting( $space_id ): void {
		( new PostService() )->move_space_type_to_site( (int) $space_id, self::TYPE );
		self::forget_space( (int) $space_id );
	}

	/**
	 * Remove a space's id from the articles written for it, in one query.
	 *
	 * Scoped to posts of type 'post': MediaVerse albums store the same meta key
	 * (Media\Galleries::SPACE_META) and are handled by their own listener.
	 *
	 * @since 1.3.0
	 *
	 * @param int $space_id Space being deleted.
	 * @return void
	 */
	private static function forget_space( int $space_id ): void {
		global $wpdb;

		if ( $space_id <= 0 ) {
			return;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$post_ids = array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT pm.post_id FROM {$wpdb->postmeta} pm
					 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
					 WHERE p.post_type = 'post' AND pm.meta_key = %s AND pm.meta_value = %s",
					self::SPACE_META,
					(string) $space_id
				)
			)
		);
		if ( array() === $post_ids ) {
			return;
		}

		$wpdb->query(
			$wpdb->prepare(
				"DELETE pm FROM {$wpdb->postmeta} pm
				 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 WHERE p.post_type = 'post' AND pm.meta_key = %s AND pm.meta_value = %s",
				self::SPACE_META,
				(string) $space_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		foreach ( $post_ids as $post_id ) {
			wp_cache_delete( $post_id, 'post_meta' );
		}
	}

	/**
	 * Publish the cards a newly verified member's posts could not get earlier.
	 *
	 * A site that requires email verification holds an unverified member's
	 * activity, so a post they published first got no card, and nothing tried
	 * again: the article never reached the community even after they verified.
	 * Their recent published posts are offered once more here; publish_card()
	 * skips any that already have one.
	 *
	 * @since 1.2.1
	 *
	 * @param int $user_id The member who just verified.
	 * @return void
	 */
	public function on_user_verified( $user_id ): void {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return;
		}

		// ponytail: the 20 most recent posts; older ones stay off the feed, where a
		// weeks-old article would be stale news anyway.
		$posts = get_posts(
			array(
				'author'         => $user_id,
				'post_type'      => $this->tracked_types(),
				'post_status'    => 'publish',
				'posts_per_page' => 20,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'no_found_rows'  => true,
			)
		);

		// Oldest of those first, so the newest article ends up on top of the feed.
		// A replay of held work, not a member posting fast: the post rate limit
		// stands down for it, or only the first few would get a card.
		\BuddyNext\Moderation\SafeguardService::bulk_import(
			function () use ( $posts ): void {
				foreach ( array_reverse( $posts ) as $post ) {
					$this->publish_card( $post );
				}
			}
		);
	}

	/**
	 * Publish the activity card for a public post, once.
	 *
	 * @param \WP_Post $post Source post.
	 * @return void
	 */
	private function publish_card( \WP_Post $post ): void {

		// ...and never a SECOND card for the same article, whatever route the
		// post takes. Keyed on the post id rather than the link, because
		// IntegrationActivity::publish() de-dupes on the URL and an author who
		// edits the slug and re-publishes would otherwise get a second card for
		// the same piece under its new permalink.
		//
		// An unpublished post's card is withdrawn, not deleted, and comes back
		// through on_after_insert() on republish; this check stops a second card.
		if ( self::card_id_for_post( (int) $post->ID ) > 0 ) {
			return;
		}

		if ( ! self::is_shareable( $post ) ) {
			return;
		}

		if ( ! buddynext_integration_enabled( 'blog', 'feed' ) ) {
			return;
		}

		$author = (int) $post->post_author;
		if ( $author <= 0 ) {
			return;
		}

		// A site that requires email verification holds an unverified member's own
		// activity; on_user_verified() offers their posts again once they verify.
		// Checked here because the post service no longer refuses a bridge-driven
		// card: that exemption is for partner plugins, which apply their own rules
		// before content is published, and site tracking is BuddyNext's own.
		if ( ! buddynext_service( 'verification' )->is_verified( $author ) ) {
			return;
		}

		/**
		 * Filter whether a published post posts an activity card.
		 *
		 * The escape hatch for a site that wants site tracking off, or off for
		 * SOME posts, without touching the owner-facing toggle - return false
		 * from a snippet and nothing is published. Runs last, after every other
		 * check, so a snippet always has the final say.
		 *
		 * Example - skip posts in a category:
		 *
		 *     add_filter( 'buddynext_site_tracking_publish', function ( $publish, $post ) {
		 *         return has_category( 'internal', $post ) ? false : $publish;
		 *     }, 10, 2 );
		 *
		 * @param bool     $publish Whether to publish the card. Default true.
		 * @param \WP_Post $post    The post that was just published.
		 * @param int      $author  The post author's user id.
		 */
		if ( ! (bool) apply_filters( 'buddynext_site_tracking_publish', true, $post, $author ) ) {
			return;
		}

		IntegrationActivity::publish(
			$author,
			'',
			IntegrationActivity::published_permalink( $post ),
			self::title_for( $post ),
			self::TYPE,
			self::excerpt_for( $post ),
			self::space_for( $post ),
			array(
				'image'            => (string) ( ArticleImage::for_post( $post, 'cover' )['url'] ?? '' ),
				self::META_POST_ID => (int) $post->ID,
			)
		);
	}

	/**
	 * The card's title, excerpt, cover and link, read from the source post now.
	 *
	 * The card stores a copy taken at publish time, and nothing ever refreshed it:
	 * a featured image added after publishing (the usual order in an editor, and
	 * what front-end post plugins do by calling set_post_thumbnail() right after
	 * wp_insert_post()) never appeared, and an edited title stayed old. The source
	 * post is local and already queried, so every reader - feed card, Explore,
	 * REST, share previews - gets the live values through PostService::hydrate().
	 * The stored copy remains the fallback when the source post is gone.
	 *
	 * @since 1.2.1
	 *
	 * @param array<string, mixed> $meta Stored link_meta of an article card.
	 * @return array<string, mixed>
	 */
	public static function live_link_meta( array $meta ): array {
		$post_id = (int) ( $meta[ self::META_POST_ID ] ?? 0 );
		$post    = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $post instanceof \WP_Post ) {
			return $meta;
		}
		// Private or password protected now: the card is withdrawn, and any reader
		// that still reaches it (a reshare, a cached copy) gets no title, excerpt or
		// cover from the stored snapshot either.
		if ( ! self::is_shareable( $post ) ) {
			unset( $meta['title'], $meta['description'], $meta['image'], $meta['thumbnail'], $meta['cover_image'], $meta['thumb_image'] );
			return $meta;
		}

		// cover_image / thumb_image ({url,width,height} or null) are what a card
		// renders; image and thumbnail stay plain strings carrying the cover URL
		// for every reader that predates them (Explore, reshares, OG, the app).
		$cover = ArticleImage::for_post( $post, 'cover' );

		return array_merge(
			$meta,
			array(
				'url'         => IntegrationActivity::published_permalink( $post ),
				'title'       => self::title_for( $post ),
				'description' => self::excerpt_for( $post ),
				'image'       => (string) ( $cover['url'] ?? '' ),
				'thumbnail'   => (string) ( $cover['url'] ?? '' ),
				'cover_image' => $cover,
				'thumb_image' => ArticleImage::for_post( $post, 'thumb' ),
				'co_writers'  => \BuddyNext\Bridges\MemberBlogBridge::co_writers( $post, (int) $post->post_author ),
			)
		);
	}

	/**
	 * Load the source posts (and their featured images) of a page of rows at once.
	 *
	 * Keeps live_link_meta() from costing queries per card on a feed page.
	 *
	 * @since 1.2.1
	 *
	 * @param array<int, array<string, mixed>> $rows Raw bn_posts rows.
	 * @return void
	 */
	public static function prime_sources( array $rows ): void {
		$ids = array();
		foreach ( $rows as $row ) {
			if ( self::TYPE !== ( $row['type'] ?? '' ) ) {
				continue;
			}
			$meta = is_string( $row['link_meta'] ?? null ) ? json_decode( (string) $row['link_meta'], true ) : ( $row['link_meta'] ?? null );
			if ( is_array( $meta ) && ! empty( $meta[ self::META_POST_ID ] ) ) {
				$ids[] = (int) $meta[ self::META_POST_ID ];
			}
		}
		if ( array() === $ids ) {
			return;
		}

		_prime_post_caches( $ids, false, true );
		$thumbs = array_filter( array_map( 'get_post_thumbnail_id', $ids ) );
		if ( array() !== $thumbs ) {
			_prime_post_caches( array_map( 'intval', $thumbs ), false, true );
		}
	}

	/**
	 * Retract the card when the source post is deleted outright.
	 *
	 * The transition_post_status hook does not fire for a permanent delete from
	 * the trash, so without this a card would outlive the article it points at
	 * and link members to a 404.
	 *
	 * @param int $post_id Post being deleted.
	 * @return void
	 */
	public function on_delete( $post_id ): void {
		// Switched to another site of a network: the community tables are not there.
		if ( ! buddynext_is_community_site() ) {
			return;
		}
		$post = get_post( (int) $post_id );
		if ( $post instanceof \WP_Post && in_array( $post->post_type, $this->tracked_types(), true ) ) {
			$this->retract( $post );
		}
	}

	/**
	 * Remove the activity card for a permanently deleted post.
	 *
	 * @param \WP_Post $post Source post.
	 * @return void
	 */
	private function retract( \WP_Post $post ): void {
		IntegrationActivity::remove_by_meta( self::TYPE, self::META_POST_ID, (int) $post->ID );
	}

	/**
	 * May this post be surfaced to the whole community?
	 *
	 * A private post is visible to its author and editors, and a
	 * password-protected one is deliberately gated - putting either in a public
	 * feed would leak content the owner chose to restrict. Sticky/format state
	 * is irrelevant; only visibility is.
	 *
	 * @param \WP_Post $post Source post.
	 * @return bool
	 */
	private static function is_shareable( \WP_Post $post ): bool {
		if ( '' !== (string) $post->post_password ) {
			return false;
		}

		return 'publish' === get_post_status( $post );
	}

	/**
	 * The card's title.
	 *
	 * @param \WP_Post $post Source post.
	 * @return string
	 */
	private static function title_for( \WP_Post $post ): string {
		return (string) get_the_title( $post );
	}

	/**
	 * A short excerpt, falling back to trimmed content.
	 *
	 * Built from the post itself rather than fetched. PostService::create()
	 * fetches Open Graph metadata over HTTP whenever link_url is set and
	 * link_meta is empty - a blocking wp_remote_get on the editor's save path,
	 * which would stall publishing whenever the site could not reach itself.
	 * The post is LOCAL: everything the card needs is already in memory, so the
	 * meta is always supplied and that fetch never runs.
	 *
	 * @param \WP_Post $post  Source post.
	 * @param int      $words Word limit.
	 * @return string
	 */
	public static function excerpt_for( \WP_Post $post, int $words = 32 ): string {
		$excerpt = wp_strip_all_tags( (string) $post->post_excerpt );

		if ( '' === trim( $excerpt ) ) {
			// A block's end is a word break: a heading must not run into the text after it.
			$excerpt = wp_strip_all_tags( (string) preg_replace( '#</(?:h[1-6]|p|li|div|blockquote|figcaption|td|th)>|<br\s*/?>#i', '$0 ', strip_shortcodes( (string) $post->post_content ) ) );
		}

		return wp_trim_words( $excerpt, $words, '…' );
	}

	/**
	 * Render the article card in the feed: the shared article card, cover variant.
	 *
	 * The image comes from the card's live link_meta (cover_image). A card whose
	 * source post is gone carries only the stored URL, rendered in the same 16:9
	 * box without known dimensions.
	 *
	 * @param string               $html Existing HTML (empty unless another filter ran).
	 * @param array<string, mixed> $args Renderer args from templates/parts/post-body.php.
	 * @return string
	 */
	public function render_card( $html, $args ): string {
		if ( '' !== (string) $html ) {
			return (string) $html;
		}

		$link = isset( $args['link_preview'] ) && is_array( $args['link_preview'] ) ? $args['link_preview'] : array();
		$meta = isset( $args['link_meta'] ) && is_array( $args['link_meta'] ) ? $args['link_meta'] : array();
		$url  = isset( $link['url'] ) ? (string) $link['url'] : '';

		if ( '' === $url ) {
			// Nothing to point at - let the default branch render the plain body.
			return '';
		}

		if ( array_key_exists( 'cover_image', $meta ) ) {
			$image = is_array( $meta['cover_image'] ) ? $meta['cover_image'] : null;
		} else {
			$thumb = isset( $link['thumb'] ) ? (string) $link['thumb'] : '';
			$image = '' !== $thumb ? array( 'url' => $thumb ) : null;
		}

		// A featured image too small for the 16:9 cover still fills the square picture slot; the live thumb_image is {url,width,height} or null.
		$thumb = is_array( $meta['thumb_image'] ?? null ) ? $meta['thumb_image'] : null;

		ob_start();
		buddynext_get_template(
			'parts/article-card.php',
			array(
				'thumb'   => null === $image ? $thumb : null,
				'variant' => 'cover',
				'url'     => $url,
				'title'   => isset( $link['title'] ) ? (string) $link['title'] : '',
				'excerpt' => isset( $link['desc'] ) ? (string) $link['desc'] : '',
				'image'   => $image,
			)
		);

		return (string) ob_get_clean();
	}
}
