<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Feed cache-bust hook registrar.
 *
 * Layer 2 Listener per docs/specs/MODULAR-ARCHITECTURE.md: hooks domain
 * events that mutate the feed and busts the corresponding cache keys
 * via FeedCache.
 *
 * @package BuddyNext\Feed
 * @since 1.2.0
 */

declare( strict_types=1 );

namespace BuddyNext\Feed;

use BuddyNext\Contracts\ListenerInterface;

/**
 * Wires cache-bust hooks for the home-feed page-1 cache.
 */
class FeedListener implements ListenerInterface {

	/**
	 * Cache layer.
	 *
	 * @var FeedCache
	 */
	private FeedCache $cache;

	/**
	 * Inject dependencies.
	 *
	 * @param FeedCache $cache Cache layer.
	 */
	public function __construct( FeedCache $cache ) {
		$this->cache = $cache;
	}

	/**
	 * Register the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		// One live read per card type for the whole page, on the web feed and on REST alike.
		add_action( 'buddynext_feed_items_primed', array( IntegrationActivity::class, 'prime_live' ), 5, 2 );
		add_filter( 'buddynext_feed_item_enriched', array( IntegrationActivity::class, 'enrich_item' ), 20, 2 );
		// The preview comment under each card, for the page, before cards are enriched: the REST feed and the
		// post card template read the same primed answer.
		add_action( 'buddynext_feed_items_primed', array( $this, 'prime_preview_comments' ), 6, 2 );

		add_action( 'buddynext_post_created', array( $this, 'bust_writer' ), 10, 2 );
		add_action( 'buddynext_post_deleted', array( $this, 'bust_writer' ), 10, 2 );

		// A post created in or deleted from a space changes that space's feed for every
		// viewer (A9). buddynext_space_posts_changed carries the space id on BOTH events --
		// the delete path reads space_id before the row is gone, precisely so this can fire.
		add_action( 'buddynext_space_posts_changed', array( $this, 'bust_space' ), 10, 1 );

		// Reporting something hides it from the reporter (FeedService::viewer_hidden_where),
		// and the UI removes the card on the spot. Without this the promise lasts until the
		// 30s page-1 TTL expires: navigate away and back inside that window and the post the
		// member just reported is sitting there again, which reads as the report not working.
		add_action( 'buddynext_report_created', array( $this, 'bust_reporter' ), 10, 4 );

		// The member who votes, comments, reacts or edits reloads and must see it. Their
		// page-1 feeds (home, space, profile: all carry their version) were served from
		// the 30s cache, so a vote read "0 votes" and a deleted comment came back.
		// Other viewers still catch up within the TTL, as for any count.
		add_action( 'buddynext_poll_voted', fn( $post_id, $option_id, $user_id ) => $this->cache->invalidate_writer( (int) $user_id ), 10, 3 );
		add_action( 'buddynext_comment_created', fn( $comment_id, $object_type, $object_id, $user_id ) => $this->cache->invalidate_writer( (int) $user_id ), 10, 4 );
		add_action( 'buddynext_reaction_added', fn( $object_type, $object_id, $user_id ) => $this->cache->invalidate_writer( (int) $user_id ), 10, 3 );
		add_action( 'buddynext_reaction_removed', fn( $object_type, $object_id, $user_id ) => $this->cache->invalidate_writer( (int) $user_id ), 10, 3 );
		foreach ( array( 'buddynext_comment_deleted', 'buddynext_comment_updated', 'buddynext_comment_restored', 'buddynext_post_updated' ) as $hook ) {
			add_action( $hook, array( $this, 'bust_writer' ), 10, 2 );
		}

		// A changed audience cannot wait out the TTL in other members' feeds: the cached page holds the post's text.
		add_action(
			'buddynext_post_updated',
			function ( $post_id, $user_id, $fields ): void {
				if ( isset( $fields['privacy'] ) ) {
					$this->cache->invalidate_all_users();
				}
			},
			10,
			3
		);

		// A gained or lost ability changes which gated Spaces' posts this member may read, so
		// their cached page-1 feeds must not keep serving the old answer for the 30s TTL.
		foreach ( array( 'buddynext_ability_granted', 'buddynext_ability_revoked' ) as $hook ) {
			add_action( $hook, fn( $user_id ) => $this->cache->invalidate_writer( (int) $user_id ), 10, 1 );
		}
	}

	/**
	 * Invalidate the writer's first-page home feed cache.
	 *
	 * This also busts the writer's PROFILE feed page-1, which is keyed on the profile
	 * owner's user version -- so the owner's new or deleted post shows on their profile for
	 * every viewer at once, with no separate hook.
	 *
	 * @param int $post_id Post that changed (unused — shape only).
	 * @param int $user_id Author / actor.
	 * @return void
	 */
	public function bust_writer( int $post_id, int $user_id ): void {
		unset( $post_id );
		$this->cache->invalidate_writer( $user_id );
	}

	/**
	 * Invalidate the REPORTER's own first-page feed after they report something.
	 *
	 * The call to invalidate_writer() is right despite the name: the salt it
	 * moves (family `home:<id>`) is the same one home_page_1_key() salts the VIEWER's
	 * key with, so bumping it for the reporter rebuilds the reporter's own feed.
	 *
	 * @param int    $report_id   Report row (unused - shape only).
	 * @param string $object_type Reported object type.
	 * @param int    $object_id   Reported object (unused - shape only).
	 * @param int    $reporter_id Member who reported.
	 * @return void
	 */
	public function bust_reporter( int $report_id, string $object_type, int $object_id, int $reporter_id ): void {
		unset( $report_id, $object_id );

		// Only posts are hidden from their reporter, so a comment or member report
		// has nothing to rebuild.
		if ( 'post' !== $object_type ) {
			return;
		}

		$this->cache->invalidate_writer( $reporter_id );
	}

	/**
	 * Invalidate every viewer's cached page-1 feed for a space.
	 *
	 * @param int $space_id Space whose post set changed.
	 * @return void
	 */
	public function bust_space( int $space_id ): void {
		$this->cache->invalidate_space( $space_id );
	}

	/**
	 * The primed preview comments of the page being rendered, by post id (null = nothing to show).
	 *
	 * Filled by prime_preview_comments() and read by the post card template, which never queries: a card the
	 * page did not prime simply has no preview.
	 *
	 * @var array<int,array<string,mixed>|null>
	 */
	private static array $previews = array();

	/**
	 * Warm the preview comments of one page of feed items (one batch, cached per post).
	 *
	 * A failure here leaves the cards without a preview; it never stops the feed.
	 *
	 * @param array<int,array<string,mixed>> $items  Feed items.
	 * @param int                            $viewer Viewer id.
	 * @return void
	 */
	public function prime_preview_comments( $items, $viewer ): void {
		$owners = array();
		foreach ( (array) $items as $item ) {
			// A post with no comments has nothing to preview, so it costs no query.
			if ( ! empty( $item['id'] ) && ( ! isset( $item['comment_count'] ) || (int) $item['comment_count'] > 0 ) ) {
				$owners[ (int) $item['id'] ] = (int) ( $item['user_id'] ?? 0 );
			}
		}
		try {
			self::$previews = buddynext_service( 'comments' )->previews_for_posts( $owners, (int) $viewer ) + self::$previews;
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * The preview comment a card shows under its action bar, from the page's primed batch.
	 *
	 * @since 1.3.1
	 *
	 * @param int $post_id Post id.
	 * @return array<string,mixed>|null Null when the page was not primed for the post or it has no comment to show.
	 */
	public static function preview_for( int $post_id ): ?array {
		return self::$previews[ $post_id ] ?? null;
	}
}
