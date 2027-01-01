<?php
/**
 * BuddyNext — Space nav provider.
 *
 * Registers the built-in navigation for the space surface into the NavRegistry,
 * the SAME way ProfileNav does — so member + space share one nav system, one
 * renderer, one active convention. Each tab carries a reactive `tab` slug AND a
 * lazy clean-URL `url` (e.g. /spaces/{slug}/members/) as the deep-link + no-JS
 * fallback, so spaces are consistent with profiles (clean URLs, no ?bn_tab=).
 *
 * Role-gated items (Moderation) resolve against NavContext->role, which the
 * caller (spaces/home.php) populates with the viewer's space role.
 *
 * @package BuddyNext\Nav\Providers
 */

declare( strict_types=1 );

namespace BuddyNext\Nav\Providers;

use BuddyNext\Core\PageRouter;
use BuddyNext\Media\MediaClient;
use BuddyNext\Feed\FeedWindow;
use BuddyNext\Nav\NavContext;
use BuddyNext\Nav\NavRegistry;
use BuddyNext\Spaces\SpaceFieldRegistry;
use BuddyNext\Spaces\SpaceMemberService;
use BuddyNext\Spaces\SpacePostGuard;
use BuddyNext\Spaces\SpaceService;

/**
 * Core nav provider for the `space` surface.
 */
final class SpaceNav {

	use RendersDriveFiles;

	/**
	 * Matches per page for in-space search.
	 *
	 * @var int
	 */
	private const SEARCH_PER_PAGE = 20;

	/**
	 * Posts per page in the Space feed (Load more adds one page at a time).
	 *
	 * @var int
	 */
	private const FEED_PER_PAGE = 20;

	/**
	 * Hook the provider onto the one-time registration action.
	 */
	public function register(): void {
		add_action( 'buddynext_register_nav', array( $this, 'register_items' ) );
		// Owner-promoted custom fields become first-class space tabs. The promotion
		// set is per-space, so they are injected per nav build (which carries the
		// space context) via the registry's contextual filter, not at registration.
		add_filter( 'buddynext_nav_items', array( $this, 'inject_field_tabs' ), 20, 2 );
	}

	/**
	 * Inject a tab for each custom field an owner has promoted on THIS space.
	 *
	 * Hooked on `buddynext_nav_items` (runs per nav build with the live context).
	 * A field tab is visibility-gated like its field; an empty tab is hidden from
	 * regular members but shown to managers (with an "add content" nudge) so they
	 * can tell it is promoted. Reuses the clean-URL tab seam (/spaces/{slug}/field-{key}/).
	 *
	 * @param array<int,array<string,mixed>> $items   Raw nav-item definitions.
	 * @param NavContext                     $context Active nav context.
	 * @return array<int,array<string,mixed>>
	 */
	public function inject_field_tabs( array $items, NavContext $context ): array {
		if ( 'space' !== $context->surface || $context->subject_id <= 0 ) {
			return $items;
		}

		$fields = SpaceFieldRegistry::instance()->promoted_tab_fields( $context->subject_id );
		if ( empty( $fields ) ) {
			return $items;
		}

		// Slot promoted tabs in the content band (after About 28 / the opt-in
		// content tabs), before Moderation (50).
		$priority = 41;
		foreach ( $fields as $field ) {
			$key        = (string) $field['key'];
			$visibility = (string) ( $field['visibility'] ?? 'public' );
			$is_url     = 'url' === ( $field['type'] ?? '' );

			$items[] = array(
				'id'        => 'field-' . $key,
				'surface'   => 'space',
				'layer'     => 'primary',
				'label'     => (string) $field['label'],
				'icon'      => $is_url ? 'link' : 'file-text',
				'priority'  => $priority++,
				'url'       => fn( NavContext $c ): string => $this->tab_url( $c->subject_id, 'field-' . $key ),
				'condition' => static function ( NavContext $c ) use ( $key, $visibility ): bool {
					// buddynext-moderate-space IS "owner or moderator, admins aside".
					// Hand-rolling it here is what let the nav and the capability
					// layer answer differently; ask the canonical gate instead.
					$can_manage = buddynext_can(
						get_current_user_id(),
						'buddynext-moderate-space',
						array( 'space_id' => (int) $c->subject_id )
					);
					// Members-only fields are hidden from non-members (managers aside).
					if ( 'members' === $visibility && ! $c->role_at_least( 'member' ) && ! $can_manage ) {
						return false;
					}
					// Hide an empty tab from regular members; managers still see it.
					$has_value = '' !== (string) get_space_meta( $c->subject_id, $key, true );
					return $has_value || $can_manage;
				},
				'render'    => function ( NavContext $c ) use ( $field ): void {
					$this->render_field_tab_panel( $c->subject_id, $field );
				},
			);
		}

		return $items;
	}

	/**
	 * Render a promoted custom field as a space tab body.
	 *
	 * @param int                 $space_id Space ID.
	 * @param array<string,mixed> $field    Field definition.
	 * @return void
	 */
	private function render_field_tab_panel( int $space_id, array $field ): void {
		// Same canonical gate as the tab-visibility condition above, so what the
		// panel offers and what the tab shows can never disagree.
		$can_manage = buddynext_can( get_current_user_id(), 'buddynext-moderate-space', array( 'space_id' => $space_id ) );
		$space      = ( new SpaceService() )->get( $space_id );

		buddynext_get_template(
			'parts/space-field-tab.php',
			array(
				'field'      => $field,
				'value'      => get_space_meta( $space_id, (string) $field['key'], true ),
				'space_id'   => $space_id,
				'space_slug' => (string) ( $space['slug'] ?? '' ),
				'can_manage' => $can_manage,
			)
		);
	}

	/**
	 * Register the core space primary tabs.
	 *
	 * @param NavRegistry $registry The shared registry.
	 */
	public function register_items( NavRegistry $registry ): void {
		foreach ( $this->primary_tabs() as $item ) {
			$registry->register( $item );
		}
	}

	/**
	 * Whether the current viewer gets this space's Files tab.
	 *
	 * The tab's own condition, shared so anything that links INTO the tab (the
	 * feed's document card) only does so when the page will actually be there.
	 *
	 * @param int $space_id Space ID.
	 * @return bool
	 */
	public static function files_tab_visible( int $space_id ): bool {
		return \BuddyNext\Bridges\WPMediaVerseBridge::documents_available()
			&& buddynext_integration_enabled( 'media', 'nav' )
			&& (bool) buddynext_get_space_field( $space_id, 'mvs_documents_tab' )
			/**
			 * Whether the space Files tab shows to a logged-out visitor.
			 *
			 * Default false: MediaVerse refuses anonymous document reads, so
			 * the tab would render empty on a public space. Return true if
			 * your MediaVerse serves them.
			 *
			 * @since 1.1.6
			 *
			 * @param bool $show     Whether to show the tab when logged out.
			 * @param int  $space_id The space.
			 */
			&& ( is_user_logged_in() || (bool) apply_filters( 'buddynext_space_files_tab_for_guests', false, $space_id ) );
	}

	/**
	 * Clean-URL builder for a space tab — /spaces/{slug}/{tab}/.
	 *
	 * Every tab, Feed included, has its own address. The bare space URL renders
	 * the space's landing tab (resolve_default_landing_tab()), which is not always
	 * the feed, so Feed linking to the base sent members to About instead.
	 *
	 * @param int    $space_id Space ID.
	 * @param string $tab      Tab slug ('' = the base URL, i.e. the landing tab).
	 * @return string
	 */
	private function tab_url( int $space_id, string $tab ): string {
		$base = trailingslashit( PageRouter::space_url( $space_id ) );
		return '' === $tab ? $base : $base . $tab . '/';
	}

	/**
	 * The core space tabs: Feed, Members, Media (gated), About, Moderation (gated).
	 *
	 * Space tabs are URL-only (clean /spaces/{slug}/{tab}/ links, rendered by
	 * nav-bar.php as real `<a>` tabs with aria-current), NOT reactive in-page tabs:
	 * the space panels (feed stream, member grid, media gallery, mod queue) are
	 * heavy, so each tab server-renders only its own panel per clean URL rather
	 * than pre-rendering all of them. Same shared components as profile; the URL
	 * is a lazy callable so it resolves against the live space.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function primary_tabs(): array {
		return array(
			array(
				'id'       => 'feed',
				'surface'  => 'space',
				'layer'    => 'primary',
				'label'    => __( 'Feed', 'buddynext' ),
				'priority' => 10,
				'url'      => fn( NavContext $c ): string => $this->tab_url( $c->subject_id, 'feed' ),
				'count'    => static fn( NavContext $c ): int => (int) buddynext_service( 'feed' )->space_post_count( $c->subject_id, $c->viewer_id ),
				'render'   => function ( NavContext $c ): void {
					$this->render_feed_panel( $c->subject_id, $c->viewer_id );
				},
			),
			array(
				'id'                => 'members',
				'surface'           => 'space',
				'layer'             => 'primary',
				'label'             => __( 'Members', 'buddynext' ),
				'priority'          => 20,
				'url'               => fn( NavContext $c ): string => $this->tab_url( $c->subject_id, 'members' ),
				// Denormalized member_count column — inexpensive to read, and a space's member
				// count is worth surfacing, so keep this badge on at scale.
				'lightweight_count' => true,
				'count'             => static fn( NavContext $c ): int => (int) ( ( new SpaceService() )->get( $c->subject_id )['member_count'] ?? 0 ),
			),
			// Sub-spaces got a first-class tab because their ONLY navigation used to be
			// a card in the right sidebar — and the sidebar is `display: none` below
			// 1024px. On every phone AND every tablet a parent space therefore offered
			// no path at all to its own children, and a manager could not even create
			// one (the "Add sub-space" CTA lives in that same hidden card). The
			// directory does not rescue it either: it is roots-only by default.
			array(
				'id'                => 'subspaces',
				'surface'           => 'space',
				'layer'             => 'primary',
				'label'             => __( 'Sub-spaces', 'buddynext' ),
				'priority'          => 25,
				'url'               => fn( NavContext $c ): string => $this->tab_url( $c->subject_id, 'subspaces' ),
				// Shown when there is something to see, or someone able to add the
				// first one. A leaf space (depth is capped at 2) never shows it.
				'condition'         => fn( NavContext $c ): bool => $this->shows_subspaces( $c ),
				'lightweight_count' => true,
				'count'             => fn( NavContext $c ): int => $this->subspace_count( $c ),
				'render'            => function ( NavContext $c ): void {
					$this->render_subspaces_panel( $c->subject_id, $c->viewer_id );
				},
			),
			array(
				'id'          => 'media',
				'surface'     => 'space',
				'integration' => 'media',
				'layer'       => 'primary',
				'label'       => __( 'Media', 'buddynext' ),
				'priority'    => 30,
				'url'         => fn( NavContext $c ): string => $this->tab_url( $c->subject_id, 'media' ),
				'condition'   => static fn( NavContext $c ): bool => MediaClient::available()
					&& buddynext_integration_enabled( 'media', 'nav' )
					&& (bool) buddynext_get_space_field( (int) $c->subject_id, 'mvs_media_tab' ),
				'render'      => function ( NavContext $c ): void {
					$this->render_media_panel( $c->subject_id );
				},
			),
			array(
				'id'        => 'leaderboard',
				'surface'   => 'space',
				'layer'     => 'primary',
				'label'     => __( 'Leaderboard', 'buddynext' ),
				'priority'  => 46,
				'url'       => fn( NavContext $c ): string => $this->tab_url( $c->subject_id, 'leaderboard' ),
				// The space owner's switch (on by default) on top of the site-wide
				// Gamification switch, like every space integration tab. The board ranks
				// site-wide points and lists this space's members only.
				'condition' => static fn( NavContext $c ): bool => \BuddyNext\Bridges\GamificationBridge::space_leaderboard_on( (int) $c->subject_id ),
				'render'    => static function ( NavContext $c ): void {
					buddynext_get_template( 'gamification/leaderboard.php', array( 'space_id' => (int) $c->subject_id ) );
				},
			),
			array(
				'id'          => 'files',
				'surface'     => 'space',
				'integration' => 'media',
				'layer'       => 'primary',
				'label'       => __( 'Files', 'buddynext' ),
				'priority'    => 35,
				'url'         => fn( NavContext $c ): string => $this->tab_url( $c->subject_id, 'files' ),
				// Same integration gate as Media (both are WPMediaVerse surfaces),
				// but keyed on the documents feature + the per-space Files toggle.
				// Per-viewer drive access (read/none, 403 vs 404) is settled by the
				// drive filters when the panel asks MVS, so the tab shows for any
				// space member and the panel renders the right state.
				//
				// Signed-in only, and that is MediaVerse's boundary rather than a
				// policy of ours: `/mvs-pro/v1/documents` answers 401
				// `mvs_unauthorized` to a logged-out request whatever the drive
				// ladder granted — so on a PUBLIC space, where our own ladder gives
				// a visitor `read`, the tab could only ever render "No files to
				// show". A tab that structurally cannot hold content is worse than
				// no tab. Filter it back on for a site whose MediaVerse serves
				// anonymous reads.
				'condition'   => static fn( NavContext $c ): bool => self::files_tab_visible( (int) $c->subject_id ),
				'render'      => function ( NavContext $c ): void {
					$this->render_files_panel( $c->subject_id );
				},
			),
			array(
				'id'       => 'about',
				'surface'  => 'space',
				'layer'    => 'primary',
				'label'    => __( 'About', 'buddynext' ),
				// Sits with the space-identity group (Feed, Members, Sub-spaces, About)
				// BEFORE the opt-in content tabs (Media 30, Files 35, Events 40,
				// Businesses 45), so "what this space is" reads before its contents and
				// About is not wedged mid-list (it also used to collide with Events at 40).
				'priority' => 28,
				'url'      => fn( NavContext $c ): string => $this->tab_url( $c->subject_id, 'about' ),
				'render'   => function ( NavContext $c ): void {
					$this->render_about_panel( $c->subject_id );
				},
			),
			array(
				'id'        => 'moderation',
				'surface'   => 'space',
				'layer'     => 'primary',
				'label'     => __( 'Moderation', 'buddynext' ),
				'priority'  => 50,
				'url'       => fn( NavContext $c ): string => $this->tab_url( $c->subject_id, 'moderation' ),
				// The page's own check, so a site admin who is a plain member here gets the tab too.
				'condition' => static fn( NavContext $c ): bool => buddynext_can( $c->viewer_id, 'buddynext-spaces/moderate', array( 'space_id' => $c->subject_id ) ),
				'count'     => static function ( NavContext $c ): int {
					$reports = (int) buddynext_service( 'moderation' )->count_open_reports_for_space( $c->subject_id );
					$pending = (int) ( new SpaceMemberService() )->count_pending_requests( $c->subject_id );
					return $reports + $pending;
				},
			),
		);
	}

	/**
	 * PUBLIC entry: render a Space's feed panel (composer + stream) for a given
	 * space, for an EXTERNAL surface (e.g. a Pro theme's own space homepage, such
	 * as the Wellbee Circles Community tab).
	 *
	 * The render_feed_panel() below is the internal seam and assumes its caller
	 * (spaces/home.php) already ran the private/secret read gate. An arbitrary
	 * consumer has not, so this wrapper enforces the SAME two gates home.php does
	 * before delegating — it can therefore never leak a private space's stream to
	 * a viewer who may not read it:
	 *
	 *   - can_view_space():   unknown or secret-to-this-viewer -> render nothing.
	 *   - can_view_content(): private / plan-gated for this viewer -> the same
	 *                         informational gate card the space-home tab shows,
	 *                         via the shared partial (no duplicated markup).
	 *
	 * When the viewer may read the content it delegates to render_feed_panel(),
	 * which already suppresses the composer for a guest / non-poster and shows a
	 * join CTA in its place, honouring the space's who-can-post rule.
	 *
	 * @param int      $space_id  Space ID.
	 * @param int|null $viewer_id Viewer user ID; defaults to the current user.
	 * @return void
	 */
	public function render_feed( int $space_id, ?int $viewer_id = null ): void {
		$viewer_id = null === $viewer_id ? get_current_user_id() : $viewer_id;
		$space_row = ( new SpaceService() )->get( $space_id );

		if ( null === $space_row || ! \BuddyNext\Spaces\SpaceVisibility::can_view_space( $space_row, $viewer_id ) ) {
			return;
		}

		// Presentation-grade everywhere. This wrapper is the public embed seam — a
		// space feed rendered on a NON-space surface (a dashboard, another plugin's
		// Activity tab). Those pages never hit the space route's asset enqueue, so
		// .bn-sh-feed (the card gap) and .bn-sh-guest-cta (the join card) rendered
		// unstyled — cards flush together and the CTA read as an empty box
		// (card 10297213961). Enqueue the feed + spaces styles the panel needs, the
		// same way ProfileNav does for the profile activity embed. bn-spaces pulls
		// bn-members via its declared dependency; a native space page already has
		// these, so this is a no-op there.
		$bn_assets = buddynext_service( 'assets' );
		if ( $bn_assets instanceof \BuddyNext\Core\AssetService ) {
			$bn_assets->enqueue( 'feed' );
			$bn_assets->enqueue( 'spaces' );
		}

		if ( \BuddyNext\Spaces\SpaceVisibility::can_view_content( $space_row, $viewer_id ) ) {
			$this->render_feed_panel( $space_id, $viewer_id );
			return;
		}

		// Content-gated for this viewer. The partial asks Pro for the plan name; this entry has no hero, so
		// an open plan-gated Space keeps its own card here (naming the plan), not the private-space copy.
		$role       = $viewer_id > 0 ? ( new SpaceMemberService() )->get_role( $space_id, $viewer_id ) : null;
		$is_invited = $viewer_id > 0 && 'invited' === (string) ( new SpaceMemberService() )->get_status( $space_id, $viewer_id );

		buddynext_get_template(
			'partials/space-content-gate.php',
			array(
				'gate_space'     => $space_row,
				'gate_is_member' => null !== $role,
				'is_invited'     => $is_invited,
				'space_id'       => $space_id,
			)
		);
	}

	/**
	 * Render the Feed panel for a space — the registry content seam for the Feed
	 * tab (the space's home panel). Self-contained: it resolves the viewer's
	 * membership, posting permission and archived state, then the pinned
	 * announcement + the hydrated feed posts (the same FeedService path the space
	 * feed REST controller uses), and renders the shared feed part. The caller
	 * (spaces/home.php, or the public render_feed() wrapper above) still owns the
	 * private/secret access gate, so this only runs for a viewer allowed to read
	 * the feed.
	 *
	 * @param int $space_id  Space ID.
	 * @param int $viewer_id Current viewer user ID (0 = logged out).
	 * @return void
	 */
	private function render_feed_panel( int $space_id, int $viewer_id ): void {
		$space = ( new SpaceService() )->get_object( $space_id );
		if ( null === $space ) {
			return;
		}

		$status     = $viewer_id > 0 ? (string) ( new SpaceMemberService() )->get_status( $space_id, $viewer_id ) : '';
		$is_member  = 'active' === $status;
		$is_pending = 'pending' === $status;
		$is_guest   = 0 === $viewer_id;
		$archived   = buddynext_service( 'spaces' )->is_archived( $space_id );
		// The rule POST /posts applies (ban, suspension, archived, who can post), the
		// same answer REST gives as can_post.
		$can_post = $is_member && SpacePostGuard::can_create_post( $space_id, $viewer_id );

		$feed = buddynext_service( 'feed' );

		/*
		 * ── In-space search ──────────────────────────────────────────────────
		 * A space's own posts become unfindable exactly as the space succeeds:
		 * past the first screenful the only options were scrolling or a
		 * community-wide search whose results are mostly other spaces. `bn_sf_q`
		 * swaps the chronological list for matches inside THIS space, keeping the
		 * same post cards, the same panel and the same tab.
		 *
		 * Two gates, both pre-existing, and deliberately no third:
		 *
		 *   1. SearchService's own visibility gate scopes the index query — a
		 *      viewer who is not an active member of a private space matches no
		 *      rows in it, so an unauthorised scope returns empty rather than
		 *      leaking.
		 *   2. PostService::filter_visible() — the feed's per-post gate — then
		 *      re-checks every hit. Belt and braces, and it earns its keep: on the
		 *      dev site 186 of 332 indexed post rows pointed at posts that no
		 *      longer existed, so without this the panel would have counted and
		 *      promised results that cannot be rendered.
		 *
		 * Hand-rolling a third rule here is what shipped the leak on the sibling
		 * card; the scope narrows what the gates already allow, it never widens.
		 */
		// Offered only to a viewer who can actually READ this space's content. On a
		// private space a non-member still reaches this panel — it renders their
		// join CTA — and a search box there would be a control that can only ever
		// answer "0 results": it advertises a capability the viewer does not have
		// and, worse, invites them to read the count as evidence about what the
		// space contains. Short-circuited before the query, not just hidden in the
		// template, so an appended ?bn_sf_q= costs nothing either.
		$can_search = \BuddyNext\Spaces\SpaceVisibility::can_view_content(
			(array) $space,
			$viewer_id
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only search over a public GET form, no state change.
		$search_query = ( $can_search && isset( $_GET['bn_sf_q'] ) ) ? sanitize_text_field( wp_unslash( $_GET['bn_sf_q'] ) ) : '';
		$search_total = 0;

		// Page number for the paged search. A space that is big enough to need
		// search is big enough to overflow one page of it, so the twentieth match
		// cannot be the last one a member can reach.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination on a GET form.
		// /spaces/{slug}/feed/page/N/?bn_sf_q= (an old ?paged=N link redirects there).
		$search_page = max( 1, absint( get_query_var( 'paged', 0 ) ), isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page number.
		$has_prev    = false;
		$has_next    = false;

		if ( '' !== $search_query ) {
			$scope = static function ( array $args ) use ( $space_id ): array {
				$args['scope_space_id'] = $space_id;
				return $args;
			};

			add_filter( 'buddynext_search_query_args', $scope, 5 );
			$hits = buddynext_service( 'search' )->search( $search_query, 'post', self::SEARCH_PER_PAGE, $search_page, $viewer_id );
			remove_filter( 'buddynext_search_query_args', $scope, 5 );

			$hit_ids = array_values(
				array_filter(
					array_map(
						static fn( $row ): int => (int) ( $row['object_id'] ?? 0 ),
						(array) ( $hits['items'] ?? array() )
					)
				)
			);

			$posts_service = buddynext_service( 'post_service' );
			$visible_ids   = $posts_service->filter_visible( $hit_ids, $viewer_id );
			$results       = $posts_service->get_many( $visible_ids );

			// The reported total is what the viewer can actually see on THIS page,
			// not what the index matched. Showing the index count would promise
			// rows that gate 2 then removed, and "12 results" above 9 cards reads
			// as a bug — which on this data it would, constantly: a majority of
			// indexed post rows can point at posts that no longer exist.
			$search_total = count( $results );

			// Prev/next rather than a page count, and for the same reason the total
			// is per-page: gate 2 removes an unknown number of rows per page, so any
			// "page 3 of 9" we printed would be a guess. What IS knowable is whether
			// the INDEX had a full page — if it did, there is another page to fetch.
			// The service's own 1000-row ceiling ends the sequence naturally, since
			// a bounded page past it comes back short.
			$has_prev = $search_page > 1;
			$has_next = count( (array) ( $hits['items'] ?? array() ) ) >= self::SEARCH_PER_PAGE;

			$feed->prime_viewer_state( $results, $viewer_id );

			buddynext_get_template(
				'parts/space-feed-panel.php',
				array(
					'space'        => $space,
					'space_id'     => $space_id,
					'viewer_id'    => $viewer_id,
					'is_member'    => $is_member,
					'can_post'     => $can_post,
					'is_guest'     => $is_guest,
					'is_pending'   => $is_pending,
					'is_archived'  => $archived,
					'posts'        => $results,
					'pinned_posts' => array(),
					'current_user' => $viewer_id > 0 ? get_userdata( $viewer_id ) : null,
					'search_query' => $search_query,
					'search_total' => $search_total,
					'can_search'   => $can_search,
					'search_page'  => $search_page,
					'has_prev'     => $has_prev,
					'has_next'     => $has_next,
				)
			);

			return;
		}

		// Regular feed (hydrated arrays). Spaces no longer have pins — important
		// content is surfaced through Announcements — so nothing is pulled out of
		// the chronological list. A legacy is_pinned flag on an old space post is
		// ignored here; the post simply shows in date order like any other.
		$window     = FeedWindow::read( self::FEED_PER_PAGE );
		$card_type  = \BuddyNext\Feed\IntegrationActivity::requested_type();
		$cursor     = '' !== $window['cursor'] ? $window['cursor'] : null;
		$space_feed = $feed->only( $card_type )->space_feed( $space_id, $viewer_id, $cursor, $window['shown'] );
		$posts      = array_values( (array) ( $space_feed['items'] ?? array() ) );

		// A space announcement leads the first page as its own (dismissible) card and is
		// dropped from the chronological list, on every page, to avoid showing twice.
		$space_ann    = $feed->space_announcement( $space_id, $viewer_id );
		$space_ann_id = is_array( $space_ann ) ? (int) ( $space_ann['id'] ?? 0 ) : 0;
		if ( $space_ann_id > 0 ) {
			$posts = array_values(
				array_filter( $posts, static fn( $p ): bool => (int) ( $p['id'] ?? 0 ) !== $space_ann_id )
			);
			if ( null === $cursor && '' === $card_type ) {
				array_unshift( $posts, $space_ann );
			}
		}

		// The page's own address: this panel also renders outside a Space page (render_feed()).
		$pager = FeedWindow::links( remove_query_arg( array( 'shown', 'cursor' ) ), $window, $space_feed['next_cursor'] ?? null );
		// Past the first page an empty list is the end, not a Space without posts.
		$pager['show_end'] = array() !== $posts || null !== $cursor;

		// Batch-prime per-viewer state for the chronological post-cards before the
		// SSR loop renders them (C8.3). The pinned strip is a compact title/author
		// card with no reaction/vote/report state, so it needs no priming.
		$feed->prime_viewer_state( $posts, $viewer_id );

		buddynext_get_template(
			'parts/space-feed-panel.php',
			array(
				'space'        => $space,
				'space_id'     => $space_id,
				'viewer_id'    => $viewer_id,
				'is_member'    => $is_member,
				'can_post'     => $can_post,
				'is_guest'     => $is_guest,
				'is_pending'   => $is_pending,
				'is_archived'  => $archived,
				'posts'        => $posts,
				'pager'        => $pager,
				'current_user' => $viewer_id > 0 ? get_userdata( $viewer_id ) : null,
				'search_query' => '',
				'search_total' => 0,
				'can_search'   => $can_search,
				'search_page'  => 1,
				'has_prev'     => false,
				'has_next'     => false,
			)
		);
	}

	/**
	 * Whether a manager may add a sub-space to this space.
	 *
	 * Mirrors the sidebar CTA gate: only a ROOT space can hold children (depth is
	 * capped at two levels), the community-level toggle must allow them, and the
	 * viewer must hold manage rights on the parent.
	 *
	 * @param NavContext $context Nav context for the space being viewed.
	 * @return bool True when the viewer may add a sub-space here.
	 */
	private function can_add_subspace( NavContext $context ): bool {
		return self::can_add_subspace_to( $context->subject_id, $context->viewer_id );
	}

	/**
	 * Whether a viewer may add a sub-space under a space right now.
	 *
	 * The one rule every "Add sub-space" control reads (the Sub-spaces tab and the
	 * space sidebar), so they can never disagree with each other or with
	 * SpaceService::create().
	 *
	 * @param int $space_id  Parent space.
	 * @param int $viewer_id Viewer.
	 * @return bool
	 */
	public static function can_add_subspace_to( int $space_id, int $viewer_id ): bool {
		$space = ( new SpaceService() )->get( $space_id );

		// An archived space takes no new sub-spaces (SpaceService::create refuses).
		if ( null === $space || ! empty( $space['parent_id'] ) || ! empty( $space['is_archived'] ) ) {
			return false;
		}

		if ( ! \BuddyNext\Spaces\SpaceService::sub_spaces_enabled() ) {
			return false;
		}

		/*
		 * BOTH rights are required, and this checked only the first.
		 *
		 *   buddynext-manage-space   per-space: are you this space's owner or a moderator?
		 *   buddynext-spaces/create  site-wide: are you allowed to create a space at all?
		 *
		 * The create route enforces the SECOND (SpaceController: require_cap( 'buddynext-spaces/create' )),
		 * and an owner can restrict that capability to admins in Settings -> Roles. On such a site a
		 * space owner who is not a site admin was shown "Add sub-space", clicked it, and got a 403.
		 * The UI promised what the endpoint refuses.
		 */
		return $viewer_id > 0
			&& buddynext_can(
				$viewer_id,
				'buddynext-manage-space',
				array( 'space_id' => $space_id )
			)
			&& buddynext_can( $viewer_id, 'buddynext-spaces/create' );
	}

	/**
	 * Number of sub-spaces this viewer may actually see.
	 *
	 * Visibility-scoped, so a secret child never shows up in the badge for someone
	 * who cannot see it.
	 *
	 * @param NavContext $context Nav context for the space being viewed.
	 * @return int Count of visible children.
	 */
	private function subspace_count( NavContext $context ): int {
		return ( new SpaceService() )->count_visible_subspaces(
			$context->subject_id,
			$context->viewer_id,
			user_can( $context->viewer_id, 'manage_options' )
		);
	}

	/**
	 * Whether the Sub-spaces tab should appear at all.
	 *
	 * Visible when the viewer can see at least one child, or when they are able to
	 * create the first one — so a childless space does not show an empty tab to an
	 * ordinary member, but its manager can still find the entry point.
	 *
	 * @param NavContext $context Nav context for the space being viewed.
	 * @return bool True when the tab should render.
	 */
	private function shows_subspaces( NavContext $context ): bool {
		return $this->subspace_count( $context ) > 0 || $this->can_add_subspace( $context );
	}

	/**
	 * Render the Sub-spaces panel.
	 *
	 * The viewport-independent home for a space's children. The sidebar card that
	 * used to be their only entry point is hidden below 1024px, which made
	 * sub-spaces unreachable — and uncreatable — on phones and tablets.
	 *
	 * @param int $space_id Parent space id.
	 * @param int $viewer_id Viewer user id (0 = logged out).
	 * @return void
	 */
	private function render_subspaces_panel( int $space_id, int $viewer_id ): void {
		$context = new NavContext( 'space', $space_id, $viewer_id );
		$sub_max = (int) get_option( 'buddynext_space_max_sub_spaces', 0 );

		$service   = new SpaceService();
		$subspaces = $service->get_subspaces(
			$space_id,
			24,
			0,
			$viewer_id,
			user_can( $viewer_id, 'manage_options' )
		);

		// Sub-spaces render the SAME card as the top-level directory (compact
		// variant) rather than a bespoke minimal list, so a child carries the same
		// privacy badge and Join / Request / Member control the directory does. That
		// needs two lookups the directory already does per card: the viewer's
		// membership in each child (batched into ONE query, so it stays O(1) on a
		// space with the maximum sub-spaces), and the category map for the badge.
		$sub_ids        = array_values( array_filter( array_map( static fn ( $s ): int => (int) ( $s['id'] ?? 0 ), $subspaces ) ) );
		$membership_map = ( $viewer_id > 0 && $sub_ids )
			? ( new SpaceMemberService() )->membership_map( $viewer_id, $sub_ids )
			: array();

		$cat_by_id = array();
		foreach ( $service->categories_with_counts( 0, true ) as $bn_cat_row ) {
			$cat_by_id[ (int) $bn_cat_row['id'] ] = $bn_cat_row;
		}

		buddynext_get_template(
			'parts/space-subspaces-panel.php',
			array(
				'space_id'       => $space_id,
				'viewer_id'      => $viewer_id,
				'subspaces'      => $subspaces,
				'membership_map' => $membership_map,
				'cat_by_id'      => $cat_by_id,
				'can_manage'     => $this->can_add_subspace( $context ),
				// The per-parent cap, so the panel can say "2 of 3 used" and disable the
				// button AT the limit instead of letting the manager fill in the whole
				// modal and then be refused by the server. Counted with count_subspaces()
				// (every child), never the visibility-scoped list, so a secret child the
				// viewer cannot see still counts against the cap - exactly as the create
				// path enforces it.
				'sub_max'        => $sub_max,
				'sub_used'       => $sub_max > 0 ? $service->count_subspaces( $space_id ) : 0,
			)
		);
	}

	/**
	 * Render the About panel for a space — the registry content seam for the
	 * About tab. Self-contained: it loads the space object + its display meta
	 * through SpaceService (the shared loaders the hub shell also uses) and
	 * renders the existing about part, so the panel owns its data and the hub
	 * template no longer special-cases About.
	 *
	 * @param int $space_id Space ID.
	 * @return void
	 */
	private function render_about_panel( int $space_id ): void {
		$space = ( new SpaceService() )->get_object( $space_id );
		if ( null === $space ) {
			return;
		}

		// Custom (non-core) field values to surface on About: visibility-filtered
		// for the viewer, with a value, and NOT already promoted to their own tab
		// (those render on the tab instead, so About never duplicates them).
		$viewer_id  = get_current_user_id();
		$see_member = ( $viewer_id > 0 && ( new SpaceMemberService() )->is_member( $space_id, $viewer_id ) )
			|| current_user_can( 'manage_options' );
		$registry   = SpaceFieldRegistry::instance();
		$promoted   = array();
		foreach ( $registry->promoted_tab_fields( $space_id ) as $bn_pf ) {
			$promoted[] = (string) $bn_pf['key'];
		}
		$about_fields = array();
		foreach ( $registry->resolve_for_space( $space_id, $see_member ) as $bn_field ) {
			if ( empty( $bn_field['core'] )
				&& '' !== (string) $bn_field['display']
				&& ! in_array( (string) $bn_field['key'], $promoted, true ) ) {
				$about_fields[] = $bn_field;
			}
		}

		buddynext_get_template(
			'parts/space-about-panel.php',
			array(
				'space'         => $space,
				'meta'          => SpaceService::display_meta( $space ),
				'custom_fields' => $about_fields,
			)
		);
	}

	/**
	 * Render the Media panel for a space — the space's own shared media, gathered
	 * from its posts (FeedService::space_media_ids) and shown through MediaRenderer,
	 * with an empty state when there is none. The content seam for the Media tab.
	 *
	 * @param int $space_id Space ID.
	 * @return void
	 */
	private function render_media_panel( int $space_id ): void {
		if ( ! MediaClient::available() ) {
			buddynext_get_template(
				'parts/empty-state.php',
				array(
					'icon'  => 'camera',
					'title' => __( 'No media in this space yet', 'buddynext' ),
					'body'  => __( 'Share a photo to get started.', 'buddynext' ),
				)
			);
			return;
		}

		$viewer = get_current_user_id();

		// A page of posts at a time: Load more grows the page, then Older media continues from the cursor, like every
		// other list (FeedWindow). Without this the tab stopped at the newest 24 with no way to older media.
		$window = FeedWindow::read( 24 );
		$media  = buddynext_service( 'feed' )->space_media_page( $space_id, $viewer, (int) $window['shown'], '' !== (string) $window['cursor'] ? (string) $window['cursor'] : null );

		// The same gallery the profile uses, scoped to this space: one template
		// and one Interactivity store for both, so the two cannot drift.
		// space_media_ids() supplies the flat grid (media shared in posts here);
		// the Albums view loads itself from /spaces/{id}/albums.
		buddynext_get_template(
			'partials/media-tab.php',
			array(
				'bn_mt_space_id'       => $space_id,
				'bn_mt_owner_id'       => 0,
				'bn_mt_is_owner'       => \BuddyNext\Media\Galleries::can_create_space_album( $space_id, $viewer ),
				'bn_mt_media_ids'      => $media['ids'],
				'bn_mt_pager'          => FeedWindow::links( $this->tab_url( $space_id, 'media' ), $window, $media['next_cursor'] ),
				// Honour the Albums integration toggle here like ProfileNav does. Without
				// this, media-tab.php defaults the flag to true when it is absent, so the
				// Albums sub-tab rendered on Spaces even with the toggle off (card
				// 10268330095) — the shared resolver that ProfileNav consumes, skipped.
				'bn_mt_albums_enabled' => buddynext_integration_enabled( 'media', 'nav', 'albums' ),
			)
		);
	}

	/**
	 * Render the Files panel for a space — the space's document drive, browsed +
	 * downloaded through BuddyNext's own UI (WPMediaVerse ships no space-drive UI;
	 * we own the tabs and views). The bridge asks MVS's REST internally for this
	 * drive + folder, so every access decision routes through our drive filters.
	 * A null view means the viewer may not see this drive (MVS answered 403/404)
	 * or the feature is gone — show the neutral empty state, never a broken shell.
	 *
	 * Read-only view controls (folder, page) come off the GET query, mirroring
	 * MediaVerse's own drive; nothing is written, so no nonce is involved.
	 *
	 * @param int $space_id Space ID.
	 * @return void
	 */
	private function render_files_panel( int $space_id ): void {
		// A document has a clean URL — /spaces/{slug}/files/{id}/ — carried in the
		// bn_space_sub path segment; ?bn_doc= stays a working alias.
		$doc_id = (int) get_query_var( 'bn_space_sub', 0 );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only GET alias for the clean-URL doc id.
		if ( $doc_id <= 0 && isset( $_GET['bn_doc'] ) ) {
			$doc_id = absint( wp_unslash( $_GET['bn_doc'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}

		// The whole Files tab — list, search, single document — is the shared
		// drive renderer (RendersDriveFiles), pointed at this space's drive.
		$this->render_drive_files( 'space', $space_id, $this->tab_url( $space_id, 'files' ), $doc_id );
	}
}
