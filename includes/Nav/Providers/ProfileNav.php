<?php
/**
 * BuddyNext — Profile nav provider.
 *
 * Registers the built-in navigation for the member-profile surface into the
 * NavRegistry: the relationship metric row (Followers / Following / Connections)
 * and the primary content tabs (Posts / Scheduled / About / Replies / Media /
 * Likes) plus the Network sub-nav. Integration-owned items (Jetonomy Discussions,
 * Gamification Achievements) are registered by their own bridges through the same
 * `buddynext_register_nav` seam, so this provider owns ONLY the core surface.
 *
 * Each tab is a clean URL (`/members/{slug}/{tab}/`) + a `render` callable that
 * SSRs that one panel — the same content seam the space surface uses. Counts and
 * visibility are lazy callables resolved against the live NavContext, so one
 * declaration serves every profile (self or viewer) and only the active panel
 * queries (each render self-fetches).
 *
 * @package BuddyNext\Nav\Providers
 */

declare( strict_types=1 );

namespace BuddyNext\Nav\Providers;

use BuddyNext\Core\PageRouter;
use BuddyNext\Feed\FeedWindow;
use BuddyNext\Media\Galleries;
use BuddyNext\Media\MediaClient;
use BuddyNext\Nav\NavContext;
use BuddyNext\Nav\NavRegistry;
use BuddyNext\Profile\FieldType;
use BuddyNext\Profile\ProfileService;

/**
 * Core nav provider for the `profile` surface.
 */
final class ProfileNav {

	use RendersDriveFiles;

	/**
	 * Hook the provider onto the one-time registration action.
	 */
	public function register(): void {
		add_action( 'buddynext_register_nav', array( $this, 'register_items' ) );
	}

	/**
	 * Register the core profile metrics + primary tabs + network sub-nav.
	 *
	 * @param NavRegistry $registry The shared registry.
	 */
	public function register_items( NavRegistry $registry ): void {
		foreach ( $this->metrics() as $item ) {
			$registry->register( $item );
		}
		foreach ( $this->primary_tabs() as $item ) {
			$registry->register( $item );
		}
		foreach ( $this->network() as $item ) {
			$registry->register( $item );
		}
	}

	/**
	 * Clean-URL builder for a profile tab — /members/{slug}/{tab}/.
	 *
	 * Every tab, Posts included, has its own address; the bare profile URL is
	 * the profile's landing view (Posts today).
	 *
	 * @param int    $uid Profile user ID.
	 * @param string $tab Tab slug ('' = the base URL).
	 * @return string
	 */
	private function tab_url( int $uid, string $tab ): string {
		$base = trailingslashit( PageRouter::profile_url( $uid ) );
		return '' === $tab ? $base : $base . $tab . '/';
	}

	/**
	 * The relationship metric row — display counts that deep-link (clean URL) to
	 * their people panel. The panel itself is owned by the matching Network sub-nav
	 * child's `render`; PanelRenderer resolves the active id to that child (or this
	 * metric) so the hero pill and the sub-nav reach the same screen.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function metrics(): array {
		return array(
			array(
				'id'          => 'followers',
				'surface'     => 'profile',
				'layer'       => 'metric',
				'label'       => __( 'Followers', 'buddynext' ),
				'count_label' => static fn( int $n ): string => _n( 'Follower', 'Followers', $n, 'buddynext' ),
				'url'         => fn( NavContext $c ): string => $this->tab_url( $c->subject_id, 'followers' ),
				'priority'    => 10,
				'count'       => static fn( NavContext $c ): int => (int) buddynext_service( 'follows' )->follower_count( $c->subject_id ),
			),
			array(
				'id'       => 'following',
				'surface'  => 'profile',
				'layer'    => 'metric',
				'label'    => __( 'Following', 'buddynext' ),
				'url'      => fn( NavContext $c ): string => $this->tab_url( $c->subject_id, 'following' ),
				'priority' => 20,
				'count'    => static fn( NavContext $c ): int => (int) buddynext_service( 'follows' )->following_count( $c->subject_id ),
			),
			array(
				'id'          => 'connections',
				'surface'     => 'profile',
				'layer'       => 'metric',
				'label'       => __( 'Connections', 'buddynext' ),
				'count_label' => static fn( int $n ): string => _n( 'Connection', 'Connections', $n, 'buddynext' ),
				'url'         => fn( NavContext $c ): string => $this->tab_url( $c->subject_id, 'connections' ),
				'priority'    => 30,
				'count'       => static fn( NavContext $c ): int => (int) buddynext_service( 'connections' )->connection_count( $c->subject_id ),
			),
		);
	}

	/**
	 * The primary content tabs. Posts owns the post count (so the dedupe rule drops
	 * any metric that would duplicate it). Scheduled is owner-only; Media is gated
	 * on the media engine; About registers only when there is about content.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function primary_tabs(): array {
		$tabs = array(
			array(
				'id'       => 'posts',
				'surface'  => 'profile',
				'layer'    => 'primary',
				'label'    => __( 'Posts', 'buddynext' ),
				'priority' => 10,
				'url'      => fn( NavContext $c ): string => $this->tab_url( $c->subject_id, 'posts' ),
				'count'    => static fn( NavContext $c ): int => (int) buddynext_service( 'post_service' )->user_post_count( $c->subject_id ),
				'render'   => fn( NavContext $c ) => $this->render_posts( $c ),
			),
			array(
				'id'        => 'scheduled',
				'surface'   => 'profile',
				'layer'     => 'primary',
				'label'     => __( 'Scheduled', 'buddynext' ),
				'priority'  => 15,
				'after'     => 'posts',
				'condition' => static fn( NavContext $c ): bool => self::scheduled_tab_shown( $c ),
				'url'       => fn( NavContext $c ): string => $this->tab_url( $c->subject_id, 'scheduled' ),
				'count'     => static fn( NavContext $c ): int => (int) buddynext_service( 'post_service' )->user_scheduled_count( $c->subject_id ),
				'render'    => fn( NavContext $c ) => $this->render_scheduled( $c ),
			),
			// Posts held for moderator approval. Owner-only, exactly like Scheduled
			// — both are the member's own not-yet-public posts, and neither is
			// anyone else's business. Without this tab a held post was invisible
			// to the person who wrote it: the only signal was the composer toast
			// at submission time, and GET /me/pending-posts had no consumer at all
			// (Basecamp 10239861865).
			//
			// hide_empty, so a site with pre-moderation off never shows the tab.
			// Scheduled deliberately does NOT do this — it is a feature the member
			// reaches for and expects to find empty — whereas a Pending tab on a
			// site that never holds anything is a permanent question with no
			// answer. hide_empty is also what earns the badge: NavRegistry skips
			// content COUNT(*) badges by default at scale, and resolves the count
			// for a hide_empty item because it needs the number anyway.
			//
			// Consequence: the panel is never empty, so posts-panel.php carries no
			// 'pending' empty state, and a stale /pending/ URL falls back to the
			// profile's default tab the same way any unavailable tab does.
			array(
				'id'         => 'pending',
				'surface'    => 'profile',
				'layer'      => 'primary',
				'label'      => __( 'Pending', 'buddynext' ),
				'priority'   => 16,
				'after'      => 'scheduled',
				'condition'  => static fn( NavContext $c ): bool => $c->is_self(),
				'hide_empty' => true,
				'url'        => fn( NavContext $c ): string => $this->tab_url( $c->subject_id, 'pending' ),
				'count'      => static fn( NavContext $c ): int => (int) buddynext_service( 'post_service' )->user_pending_count( $c->subject_id ),
				'render'     => fn( NavContext $c ) => $this->render_pending( $c ),
			),
			array(
				'id'        => 'about',
				'surface'   => 'profile',
				'layer'     => 'primary',
				'label'     => __( 'About', 'buddynext' ),
				'priority'  => 12,
				'after'     => 'posts',
				'condition' => fn( NavContext $c ): bool => $this->has_about_content( $c ),
				'url'       => fn( NavContext $c ): string => $this->tab_url( $c->subject_id, 'about' ),
				'render'    => fn( NavContext $c ) => $this->render_about( $c ),
			),
			array(
				'id'       => 'replies',
				'surface'  => 'profile',
				'layer'    => 'primary',
				'label'    => __( 'Replies', 'buddynext' ),
				'priority' => 30,
				'url'      => fn( NavContext $c ): string => $this->tab_url( $c->subject_id, 'replies' ),
				'count'    => static fn( NavContext $c ): int => (int) buddynext_service( 'post_service' )->reply_count( $c->subject_id ),
				'render'   => fn( NavContext $c ) => $this->render_replies( $c ),
			),
			array(
				'id'          => 'media',
				'surface'     => 'profile',
				'integration' => 'media',
				'layer'       => 'primary',
				'label'       => __( 'Media', 'buddynext' ),
				'priority'    => 40,
				'condition'   => static fn(): bool => MediaClient::available() && buddynext_integration_enabled( 'media', 'nav' ),
				'url'         => fn( NavContext $c ): string => $this->tab_url( $c->subject_id, 'media' ),
				'count'       => static fn( NavContext $c ): int => (int) Galleries::user_media_count( $c->subject_id, $c->viewer_id ),
				'render'      => fn( NavContext $c ) => $this->render_media( $c ),
			),
			array(
				'id'          => 'files',
				'surface'     => 'profile',
				'integration' => 'media',
				'layer'       => 'primary',
				'label'       => __( 'Files', 'buddynext' ),
				'priority'    => 45,
				// Owner-only: the member's own document drive ('user:N'), rendered
				// by BuddyNext's own Files UI. A stranger sees nothing, so the tab
				// only shows on your own profile; it shows whenever the documents
				// feature is available, with its own empty state when the drive is
				// empty (the owner adds to it by attaching a document to a post).
				'condition'   => static fn( NavContext $c ): bool => $c->is_self()
					&& buddynext_integration_enabled( 'media', 'nav' )
					&& \BuddyNext\Bridges\WPMediaVerseBridge::documents_available(),
				'url'         => fn( NavContext $c ): string => $this->tab_url( $c->subject_id, 'files' ),
				'render'      => fn( NavContext $c ) => $this->render_files( $c ),
			),
			array(
				'id'       => 'likes',
				'surface'  => 'profile',
				'layer'    => 'primary',
				'label'    => __( 'Likes', 'buddynext' ),
				'priority' => 50,
				'url'      => fn( NavContext $c ): string => $this->tab_url( $c->subject_id, 'likes' ),
				'count'    => static fn( NavContext $c ): int => (int) buddynext_service( 'post_service' )->reaction_count( $c->subject_id ),
				'render'   => fn( NavContext $c ) => $this->render_likes( $c ),
			),
		);

		// With reactions switched off there is nothing to like, so there is no
		// Likes tab either (the notifications page drops its Reactions filter on
		// the same switch).
		if ( ! buddynext_feature_enabled( 'reactions' ) ) {
			$tabs = array_values( array_filter( $tabs, static fn( array $tab ): bool => 'likes' !== $tab['id'] ) );
		}

		return $tabs;
	}

	/**
	 * The "Network" primary tab and its one-level sub-nav (Connections / Followers
	 * / Following). The parent owns no panel — landing on it deep-links to the first
	 * child (Connections). Each child carries the clean URL + the people-panel
	 * render; the hero metric pills deep-link to the same child URLs.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function network(): array {
		return array(
			array(
				'id'       => 'network',
				'surface'  => 'profile',
				'layer'    => 'primary',
				'label'    => __( 'Network', 'buddynext' ),
				'priority' => 55,
				'url'      => fn( NavContext $c ): string => $this->tab_url( $c->subject_id, 'connections' ),
			),
			array(
				'id'                => 'connections',
				'surface'           => 'profile',
				'layer'             => 'primary',
				'parent'            => 'network',
				'label'             => __( 'Connections', 'buddynext' ),
				'url'               => fn( NavContext $c ): string => $this->tab_url( $c->subject_id, 'connections' ),
				'priority'          => 10,
				// Small, indexed people-count worth showing (network size); kept on at scale.
				'lightweight_count' => true,
				'count'             => static fn( NavContext $c ): int => (int) buddynext_service( 'connections' )->connection_count( $c->subject_id ),
				'render'            => fn( NavContext $c ) => $this->render_people( $c, 'connections' ),
			),
			array(
				'id'                => 'followers',
				'surface'           => 'profile',
				'layer'             => 'primary',
				'parent'            => 'network',
				'label'             => __( 'Followers', 'buddynext' ),
				'url'               => fn( NavContext $c ): string => $this->tab_url( $c->subject_id, 'followers' ),
				'priority'          => 20,
				'lightweight_count' => true,
				'count'             => static fn( NavContext $c ): int => (int) buddynext_service( 'follows' )->follower_count( $c->subject_id ),
				'render'            => fn( NavContext $c ) => $this->render_people( $c, 'followers' ),
			),
			array(
				'id'                => 'following',
				'surface'           => 'profile',
				'layer'             => 'primary',
				'parent'            => 'network',
				'label'             => __( 'Following', 'buddynext' ),
				'url'               => fn( NavContext $c ): string => $this->tab_url( $c->subject_id, 'following' ),
				'priority'          => 30,
				'lightweight_count' => true,
				'count'             => static fn( NavContext $c ): int => (int) buddynext_service( 'follows' )->following_count( $c->subject_id ),
				'render'            => fn( NavContext $c ) => $this->render_people( $c, 'following' ),
			),
		);
	}

	/**
	 * Items per page on the profile's post-card tabs (Posts, Likes, Scheduled,
	 * Pending) - the home feed's page size.
	 */
	private const POSTS_PAGE = 15;

	/**
	 * Replies per page; reply rows are compact, so a page holds more.
	 */
	private const REPLIES_PAGE = 20;

	/**
	 * Links below a profile list: Load more, then a fresh page past the ceiling.
	 *
	 * @param NavContext           $c           Context.
	 * @param string               $tab         Tab id, for the tab's own URL.
	 * @param array<string, mixed> $window      FeedWindow::read() result.
	 * @param string|null          $next_cursor Cursor after the last item shown.
	 * @return array{more_url: string, next_url: string}
	 */
	private function pager( NavContext $c, string $tab, array $window, ?string $next_cursor ): array {
		return FeedWindow::links( $this->tab_url( $c->subject_id, $tab ), $window, $next_cursor );
	}

	/**
	 * The window's cursor as a service argument (null on the first page).
	 *
	 * @param array<string, mixed> $window FeedWindow::read() result.
	 * @return string|null
	 */
	private static function window_cursor( array $window ): ?string {
		return '' !== (string) $window['cursor'] ? (string) $window['cursor'] : null;
	}

	/**
	 * Posts panel — the viewer-gated profile feed (canonically hydrated), with the
	 * owner composer. Only the active panel runs this, so the feed query is paid
	 * only on the Posts tab. Pages like the home feed: Load more grows the page,
	 * then "Older posts" continues from the cursor.
	 *
	 * @param NavContext $c Context.
	 * @return void
	 */
	private function render_posts( NavContext $c ): void {
		$card_type    = \BuddyNext\Feed\IntegrationActivity::requested_type();
		$feed_service = buddynext_service( 'feed' )->only( $card_type );
		$window       = FeedWindow::read( self::POSTS_PAGE );
		$cursor       = self::window_cursor( $window );
		$feed         = $feed_service->profile_feed( $c->subject_id, $c->viewer_id, $cursor, $window['shown'] );
		$posts        = is_array( $feed ) && isset( $feed['items'] ) ? (array) $feed['items'] : array();

		// The owner's own pinned posts (space_id NULL) are excluded from the
		// chronological profile_feed query and float to the top of the Posts tab as
		// their own cards, so a pin shows in exactly one place and never doubles up
		// on load-more. Skipped when the account is private to the viewer (the feed
		// wrapper already denied activity, so pins must not leak either), and on a
		// continuation page, which starts below them. One card type has no pinned section.
		if ( empty( $feed['private'] ) && null === $cursor && '' === $card_type ) {
			$bn_pins = array_values(
				array_filter(
					(array) $feed_service->profile_pinned_posts( $c->subject_id, $c->viewer_id ),
					'is_array'
				)
			);
			if ( ! empty( $bn_pins ) ) {
				$bn_pin_ids = array_map( static fn( $p ): int => (int) ( $p['id'] ?? 0 ), $bn_pins );
				$posts      = array_values(
					array_filter( $posts, static fn( $p ): bool => ! in_array( (int) ( $p['id'] ?? 0 ), $bn_pin_ids, true ) )
				);
				$posts      = array_merge( $bn_pins, $posts );
			}
		}

		buddynext_get_template(
			'parts/profile/posts-panel.php',
			array(
				'kind'         => 'posts',
				'subject_id'   => $c->subject_id,
				'posts'        => $posts,
				'pager'        => FeedWindow::links(
					add_query_arg( array_filter( array( 'card_type' => $card_type ) ), $this->tab_url( $c->subject_id, 'posts' ) ),
					$window,
					$feed['next_cursor'] ?? null
				),
				'viewer_id'    => $c->viewer_id,
				'is_owner'     => $c->is_self(),
				'display_name' => $this->display_name( $c->subject_id ),
				'current_user' => $c->viewer_id > 0 ? get_userdata( $c->viewer_id ) : null,
			)
		);
	}

	/**
	 * Own profile only, and only while Scheduled posts is on or the member still
	 * has a queued post to manage (the publisher keeps publishing when it is off).
	 *
	 * @param NavContext $c Nav context.
	 * @return bool
	 */
	private static function scheduled_tab_shown( NavContext $c ): bool {
		return $c->is_self()
			&& ( buddynext_feature_enabled( 'scheduled-posts' )
				|| (int) buddynext_service( 'post_service' )->user_scheduled_count( $c->subject_id ) > 0 );
	}

	/**
	 * Scheduled panel — owner-only queued future posts.
	 *
	 * @param NavContext $c Context.
	 * @return void
	 */
	private function render_scheduled( NavContext $c ): void {
		if ( ! self::scheduled_tab_shown( $c ) ) {
			return;
		}
		$window = FeedWindow::read( self::POSTS_PAGE );
		$page   = buddynext_service( 'post_service' )->user_scheduled_posts( $c->subject_id, $window['shown'], self::window_cursor( $window ) );
		buddynext_get_template(
			'parts/profile/posts-panel.php',
			array(
				'kind'         => 'scheduled',
				'subject_id'   => $c->subject_id,
				'posts'        => $page['items'],
				'pager'        => $this->pager( $c, 'scheduled', $window, $page['next_cursor'] ),
				'viewer_id'    => $c->viewer_id,
				'is_owner'     => true,
				'display_name' => $this->display_name( $c->subject_id ),
			)
		);
	}

	/**
	 * Pending panel — the member's own posts waiting for moderator approval.
	 *
	 * Owner-only, and guarded here as well as in the tab condition: a render
	 * callable is reachable by URL whether or not its tab was rendered.
	 *
	 * @since 1.1.6
	 *
	 * @param NavContext $c Context.
	 * @return void
	 */
	private function render_pending( NavContext $c ): void {
		if ( ! $c->is_self() ) {
			return;
		}
		$window = FeedWindow::read( self::POSTS_PAGE );
		$page   = buddynext_service( 'post_service' )->user_pending_posts( $c->subject_id, $window['shown'], self::window_cursor( $window ) );
		buddynext_get_template(
			'parts/profile/posts-panel.php',
			array(
				'kind'         => 'pending',
				'subject_id'   => $c->subject_id,
				'posts'        => $page['items'],
				'pager'        => $this->pager( $c, 'pending', $window, $page['next_cursor'] ),
				'viewer_id'    => $c->viewer_id,
				'is_owner'     => true,
				'display_name' => $this->display_name( $c->subject_id ),
			)
		);
	}

	/**
	 * Replies panel — the member's replies, each linking back to its activity.
	 *
	 * @param NavContext $c Context.
	 * @return void
	 */
	private function render_replies( NavContext $c ): void {
		$window  = FeedWindow::read( self::REPLIES_PAGE );
		$page    = buddynext_service( 'post_service' )->user_replies( $c->subject_id, $window['shown'], $c->viewer_id, self::window_cursor( $window ) );
		$replies = array_map( static fn( array $r ): object => (object) $r, $page['items'] );
		buddynext_get_template(
			'parts/profile/replies-panel.php',
			array(
				'replies' => $replies,
				'pager'   => $this->pager( $c, 'replies', $window, $page['next_cursor'] ),
			)
		);
	}

	/**
	 * Likes panel — liked posts rendered through the full post-card.
	 *
	 * @param NavContext $c Context.
	 * @return void
	 */
	private function render_likes( NavContext $c ): void {
		$window = FeedWindow::read( self::POSTS_PAGE );
		$page   = buddynext_service( 'post_service' )->user_liked_posts( $c->subject_id, $window['shown'], $c->viewer_id, self::window_cursor( $window ) );
		buddynext_get_template(
			'parts/profile/posts-panel.php',
			array(
				'kind'         => 'likes',
				'subject_id'   => $c->subject_id,
				'posts'        => $page['items'],
				'pager'        => $this->pager( $c, 'likes', $window, $page['next_cursor'] ),
				'viewer_id'    => $c->viewer_id,
				'is_owner'     => $c->is_self(),
				'display_name' => $this->display_name( $c->subject_id ),
			)
		);
	}

	/**
	 * Media panel — the BN-native media surface (gallery + albums), resolved from
	 * the media engine. Privacy is enforced inside the engine query.
	 *
	 * @param NavContext $c Context.
	 * @return void
	 */
	private function render_media( NavContext $c ): void {
		// Load more grows the page, then Older media continues from an offset, like every other list (FeedWindow). The
		// engine pages a member's media by offset, so the cursor here is that offset.
		$window = FeedWindow::read( 24 );
		$offset = max( 0, (int) $window['cursor'] );
		$ids    = MediaClient::available()
			? (array) Galleries::user_media_ids( $c->subject_id, $c->viewer_id, (int) $window['shown'] + 1, $offset )
			: array();
		$more   = count( $ids ) > (int) $window['shown'];
		$ids    = array_slice( $ids, 0, (int) $window['shown'] );
		// A link that opens one item here (?bn_media=, a media notification) lists it first when it is not on this
		// page, so lightbox.js can open it.
		$open = isset( $_GET['bn_media'] ) ? absint( wp_unslash( $_GET['bn_media'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only GET.
		if ( $open > 0 && ! in_array( $open, $ids, true ) && Galleries::user_media_visible( $c->subject_id, $c->viewer_id, $open ) ) {
			array_unshift( $ids, $open );
		}
		buddynext_get_template(
			'partials/media-tab.php',
			array(
				'bn_mt_owner_id'       => $c->subject_id,
				'bn_mt_is_owner'       => $c->is_self(),
				'bn_mt_media_ids'      => $ids,
				'bn_mt_pager'          => FeedWindow::links( $this->tab_url( $c->subject_id, 'media' ), $window, $more ? (string) ( $offset + (int) $window['shown'] ) : null ),
				'bn_mt_albums_enabled' => buddynext_integration_enabled( 'media', 'nav', 'albums' ),
			)
		);
	}

	/**
	 * Render the member's own document drive (Files tab) — BuddyNext-native.
	 *
	 * The same shared Files UI the space tab uses (RendersDriveFiles), pointed at
	 * the member's own drive (`user:N`). BuddyNext owns the whole surface;
	 * WPMediaVerse only serves the data via REST. Self-only (see the tab
	 * condition), so the drive id is the profile owner.
	 *
	 * @param NavContext $c Nav context.
	 */
	private function render_files( NavContext $c ): void {
		// A document has a clean URL — /members/{slug}/files/{id}/ — carried in the
		// bn_profile_sub path segment; ?bn_doc= stays a working alias.
		$doc_id = (int) get_query_var( 'bn_profile_sub', 0 );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only GET alias for the clean-URL doc id.
		if ( $doc_id <= 0 && isset( $_GET['bn_doc'] ) ) {
			$doc_id = absint( wp_unslash( $_GET['bn_doc'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}

		$this->render_drive_files( 'user', $c->subject_id, $this->tab_url( $c->subject_id, 'files' ), $doc_id );
	}

	/**
	 * About panel — the curated about-cards + every other admin-defined field via
	 * the field-type engine. The part self-fetches the viewer-gated field data.
	 *
	 * @param NavContext $c Context.
	 * @return void
	 */
	private function render_about( NavContext $c ): void {
		buddynext_get_template(
			'parts/profile/about-panel.php',
			array(
				'profile_user_id' => $c->subject_id,
				'viewer_id'       => $c->viewer_id,
			)
		);
	}

	/**
	 * People panel (followers / following / connections) — the keyset-paged member
	 * grid + the owner-only pending-request inbox for that relation.
	 *
	 * Reachability: the grid is a keyset cursor page (bn_after in the URL), reusing
	 * the same load-more model the space roster ships — one seam for all three
	 * relations — so every follower / following / connection is reachable via the
	 * pager, not just the first capped 60 (card 10284805802). The owner-only pending
	 * inbox is shown on the first page only.
	 *
	 * @param NavContext $c        Context.
	 * @param string     $relation followers | following | connections.
	 * @return void
	 */
	private function render_people( NavContext $c, string $relation ): void {
		$uid      = $c->subject_id;
		$is_owner = $c->is_self();
		$follow   = buddynext_service( 'follows' );
		$conn     = buddynext_service( 'connections' );

		// Keyset cursor carried in the URL (?bn_after=), the same param + model the
		// space-members roster uses. Read-only GET, no nonce.
		$per_page = 24;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only GET cursor for keyset pagination.
		$after  = isset( $_GET['bn_after'] ) ? sanitize_text_field( wp_unslash( $_GET['bn_after'] ) ) : '';
		$cursor = '' !== $after ? $after : null;

		$members       = array();
		$pending       = array();
		$pending_notes = array();
		$sent          = array();
		$sent_at       = array();
		$sent_total    = 0;
		$next_cursor   = null;
		if ( 'followers' === $relation ) {
			$page        = $follow->paged_followers_keyset( $uid, $cursor, $per_page );
			$members     = $this->ids_to_users( (array) $page['ids'], $c->viewer_id );
			$next_cursor = $page['next_cursor'];
			if ( $is_owner && null === $cursor ) {
				$pending = $this->ids_to_users( (array) $follow->pending_followers( $uid ), $c->viewer_id );
			}
		} elseif ( 'following' === $relation ) {
			$page        = $follow->paged_following_keyset( $uid, $cursor, $per_page );
			$members     = $this->ids_to_users( (array) $page['ids'], $c->viewer_id );
			$next_cursor = $page['next_cursor'];
		} else {
			$page        = $conn->connections_keyset( $uid, $cursor, $per_page );
			$members     = $this->ids_to_users( (array) $page['ids'], $c->viewer_id );
			$next_cursor = $page['next_cursor'];
			if ( $is_owner && null === $cursor ) {
				$pending_ids = (array) $conn->pending_received( $uid, 60, 0 );
				$pending     = $this->ids_to_users( $pending_ids, $c->viewer_id );

				// The note the requester wrote is what the owner judges the request
				// on, so it travels with the request list — one batched query for the
				// whole page (Basecamp 10244757451).
				$pending_notes = $conn->pending_notes_for( $uid, $pending_ids );

				// The requests the owner sent that still wait, newest first, with when
				// each went out: one indexed query, capped like the inbox above.
				$sent_at    = $conn->pending_sent_rows( $uid, 60, 0 );
				$sent       = $this->ids_to_users( array_keys( $sent_at ), $c->viewer_id );
				$sent_total = $conn->pending_sent_count( $uid );
			}
		}

		// The pager's "Previous" reuses the space-members store's goBack (history-back
		// with a first-page href fallback); enqueue that module so it hydrates here too.
		$bn_assets = buddynext_service( 'assets' );
		if ( $bn_assets instanceof \BuddyNext\Core\AssetService ) {
			$bn_assets->enqueue( 'space-members' );
		}

		buddynext_get_template(
			'parts/profile/people-panel.php',
			array(
				'relation'      => $relation,
				'members'       => $members,
				'pending'       => $pending,
				'pending_notes' => $pending_notes,
				'sent'          => $sent,
				'sent_at'       => $sent_at,
				'sent_total'    => $sent_total,
				'viewer_id'     => $c->viewer_id,
				'is_owner'      => $is_owner,
				'display_name'  => $this->display_name( $uid ),
				'next_cursor'   => $next_cursor,
				'has_prev'      => null !== $cursor,
			)
		);
	}

	/**
	 * Map a list of user ids to WP_User objects, dropping any that don't resolve
	 * and any member hidden from the viewer (PrivacyService read rule, one batch).
	 *
	 * @param array<int,mixed> $ids       User ids.
	 * @param int              $viewer_id Viewer.
	 * @return \WP_User[]
	 */
	private function ids_to_users( array $ids, int $viewer_id ): array {
		$ids = array_map( 'intval', $ids );
		$ids = array_diff( $ids, buddynext_service( 'privacy' )->hidden_member_ids( $viewer_id, $ids ) );
		return array_values(
			array_filter(
				array_map( static fn( $id ) => get_userdata( (int) $id ), $ids )
			)
		);
	}

	/**
	 * A profile's display name (empty string when the user is gone).
	 *
	 * @param int $uid User ID.
	 * @return string
	 */
	private function display_name( int $uid ): string {
		$user = get_userdata( $uid );
		return $user ? (string) $user->display_name : '';
	}

	/**
	 * Whether the profile has any "About" content — gates the About tab so it never
	 * appears empty.
	 *
	 * Asks the About panel's own question (templates/parts/profile/about-panel.php):
	 * the same `buddynext_profile_about_groups` filter over the same viewer-gated
	 * groups, the same hero-key skip in basic_info, and a field counts only when
	 * FieldType::render_display() returns something to show. A stored value the
	 * panel drops (an unticked "current" box stored as '0', an unreadable add-on
	 * payload, an invalid URL) therefore no longer opens a blank tab.
	 *
	 * @param NavContext $c Context.
	 * @return bool
	 */
	private function has_about_content( NavContext $c ): bool {
		$profile = buddynext_service( 'profiles' )->get_profile( $c->subject_id, $c->viewer_id );
		if ( ! is_array( $profile ) ) {
			return false;
		}

		/** This filter is documented in templates/parts/profile/about-panel.php */
		$groups = (array) apply_filters(
			'buddynext_profile_about_groups',
			(array) ( $profile['groups'] ?? array() ),
			$c->subject_id,
			$c->viewer_id
		);

		$hero = ProfileService::hero_field_keys();
		foreach ( $groups as $group ) {
			$gkey = is_array( $group ) ? (string) ( $group['group_key'] ?? '' ) : '';
			// Every group the About panel renders counts, social links included:
			// the header shows a social field only when the owner flags it.
			if ( '' === $gkey ) {
				continue;
			}
			$fields = array();
			foreach ( (array) ( $group['entries'] ?? array() ) as $entry ) {
				foreach ( (array) $entry as $entry_key => $field ) {
					if ( '_visibility' !== $entry_key ) {
						$fields[] = $field;
					}
				}
			}
			foreach ( (array) ( $group['fields'] ?? array() ) as $field ) {
				if ( 'basic_info' !== $gkey || ! is_array( $field ) || ! in_array( (string) ( $field['field_key'] ?? '' ), $hero, true ) ) {
					$fields[] = $field;
				}
			}
			foreach ( $fields as $field ) {
				if ( ! is_array( $field ) || empty( $field['field_key'] ) ) {
					continue;
				}
				$value = $field['value'] ?? '';
				if ( is_array( $value ) ? array() === $value : '' === trim( (string) $value ) ) {
					continue;
				}
				if ( '' !== trim( FieldType::render_display( $field, $value ) ) ) {
					return true;
				}
			}
		}
		return false;
	}
}
