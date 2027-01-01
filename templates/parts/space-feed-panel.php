<?php
/**
 * BuddyNext template part: space-feed-panel.
 *
 * Renders the feed tab body of the space-home template: composer (members),
 * guest / open-space join CTAs (non-members), pinned announcement card,
 * and either the empty state or the post-card feed itself.
 *
 * Used by: templates/spaces/home.php.
 *
 * @package BuddyNext
 * @since   1.1.0
 *
 * @var object      $space          Required. Space row (slug, type).
 * @var int         $space_id       Required. Current space ID.
 * @var int         $viewer_id      Optional. Current user ID. Default 0.
 * @var bool        $is_member      Optional. Viewer is an active member. Default false.
 * @var bool        $can_post       Optional. Viewer's role satisfies the "Who can post" gate. Default = is_member.
 * @var bool        $is_guest       Optional. Viewer is logged out. Default false.
 * @var bool        $is_pending     Optional. Viewer has pending join request. Default false.
 * @var bool        $is_archived    Optional. Space is archived (read-only) — shows a notice. Default false.
 * @var array       $posts          Optional. List of post arrays for the feed. Default [].
 * @var array       $pager          Optional. FeedWindow::links() result plus show_end, for parts/feed-load-more.php. Default [].
 * @var WP_User|null $current_user  Optional. Current WP_User object (for composer guard).
 * @var string       $search_query  Optional. Active in-space search term. When non-empty, $posts holds matches, not the feed. Default ''.
 * @var int          $search_total  Optional. Number of visible matches for $search_query. Default 0.
 * @var bool         $can_search    Optional. Viewer may read this space's content, so the search box is offered. Default true.
 * @var int          $search_page   Optional. 1-based page of search results being shown. Default 1.
 * @var bool         $has_prev      Optional. A previous page of matches exists. Default false.
 * @var bool         $has_next      Optional. A further page of matches exists. Default false.
 * @var array       $classes        Optional. Extra CSS classes appended to the wrapper.
 *
 * Fires:
 *   - do_action( 'buddynext_part_space_feed_panel_before', $args )
 *   - do_action( 'buddynext_part_space_feed_panel_after',  $args )
 *
 * Filters:
 *   - apply_filters( 'buddynext_part_space_feed_panel_args',    array $args )
 *   - apply_filters( 'buddynext_part_space_feed_panel_classes', array $classes, array $args )
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

use BuddyNext\Core\PageRouter;

$args = array(
	'space'        => isset( $space ) ? $space : null,
	'space_id'     => isset( $space_id ) ? (int) $space_id : 0,
	'viewer_id'    => isset( $viewer_id ) ? (int) $viewer_id : 0,
	'is_member'    => isset( $is_member ) ? (bool) $is_member : false,
	// Default can_post to is_member so callers that don't pass it keep the
	// pre-existing behaviour (every active member sees the composer).
	'can_post'     => isset( $can_post ) ? (bool) $can_post : ( isset( $is_member ) ? (bool) $is_member : false ),
	'is_guest'     => isset( $is_guest ) ? (bool) $is_guest : false,
	'is_pending'   => isset( $is_pending ) ? (bool) $is_pending : false,
	'is_archived'  => isset( $is_archived ) ? (bool) $is_archived : false,
	'posts'        => isset( $posts ) && is_array( $posts ) ? $posts : array(),
	'pager'        => isset( $pager ) && is_array( $pager ) ? $pager : array(),
	'current_user' => isset( $current_user ) ? $current_user : null,
	'classes'      => isset( $classes ) ? (array) $classes : array(),
	// In-space search. When non-empty, $posts holds the matches for this term
	// rather than the chronological feed, and the panel says so.
	'search_query' => isset( $search_query ) ? sanitize_text_field( (string) $search_query ) : '',
	'search_total' => isset( $search_total ) ? (int) $search_total : 0,
	// Whether the viewer may read this space's content at all. False on a
	// private space the viewer has not joined, where the panel renders a join
	// CTA and a search box would be a control that can only answer "0 results".
	'can_search'   => isset( $can_search ) ? (bool) $can_search : true,
	'search_page'  => isset( $search_page ) ? max( 1, (int) $search_page ) : 1,
	'has_prev'     => isset( $has_prev ) ? (bool) $has_prev : false,
	'has_next'     => isset( $has_next ) ? (bool) $has_next : false,
);

/** Sanitized partial arguments. @var array<string,mixed> $args */
$args = (array) apply_filters( 'buddynext_part_space_feed_panel_args', $args );

if ( null === $args['space'] || $args['space_id'] <= 0 ) {
	return;
}

$bn_classes = array_filter( (array) $args['classes'], 'is_string' );
/** Computed root-class list. @var array<int,string> $bn_classes */
$bn_classes = (array) apply_filters( 'buddynext_part_space_feed_panel_classes', $bn_classes, $args );

$bn_space        = $args['space'];
$bn_space_id     = (int) $args['space_id'];
$bn_viewer_id    = (int) $args['viewer_id'];
$bn_is_member    = (bool) $args['is_member'];
$bn_can_post     = (bool) $args['can_post'];
$bn_is_guest     = (bool) $args['is_guest'];
$bn_is_pending   = (bool) $args['is_pending'];
$bn_is_archived  = (bool) $args['is_archived'];
$bn_posts        = (array) $args['posts'];
$bn_pager        = (array) $args['pager'];
$bn_user         = $args['current_user'];
$bn_search_query = (string) $args['search_query'];
$bn_search_total = (int) $args['search_total'];
$bn_is_searching = '' !== $bn_search_query;
$bn_can_search   = (bool) $args['can_search'];
$bn_search_page  = max( 1, (int) $args['search_page'] );
$bn_has_prev     = (bool) $args['has_prev'];
$bn_has_next     = (bool) $args['has_next'];

// Base URL for the search form and the clear link: the current space tab with
// our own params stripped, so submitting never stacks duplicates and clearing
// returns to the plain feed rather than to a differently-filtered one.
$bn_search_base = remove_query_arg( array( 'bn_sf_q', 'paged' ) );

$bn_wrap_class = trim(
	implode(
		' ',
		array_unique(
			array_filter(
				$bn_classes,
				static function ( $c ) {
					return is_string( $c ) && '' !== $c;
				}
			)
		)
	)
);

do_action( 'buddynext_part_space_feed_panel_before', $args );

// Declare the Interactivity region on the panel itself, not only on the page
// wrapper (spaces/home.php). render_feed() renders this part on non-space embed
// pages that have no wrapper, so without this every buddynext/spaces control —
// join / leave, the in-space search, the notification-level control — got the
// markup and the script but nothing to bind them, and did nothing when clicked
// (card 10297748056). On a native space page this nests inside the wrapper's
// identical region, which the Interactivity API resolves by letting the inner
// declaration win for its subtree. restNonce/restUrl are the exact context the
// store's resolveNonce() / restFetch() read, mirroring the wrapper.
$bn_panel_context = (string) wp_json_encode(
	array(
		'restNonce' => wp_create_nonce( 'wp_rest' ),
		'restUrl'   => rest_url( 'buddynext/v1' ),
	)
);
// The "N new posts" pill: a signed-in viewer's open Space feed polls this Space's own count, from the newest post
// the page already shows. Off when the site turned the indicator off.
$bn_pill_attrs = '';
if ( $bn_viewer_id > 0 && ! $bn_is_archived && (bool) get_option( 'buddynext_feed_new_posts_indicator', true ) ) {
	$bn_pill_attrs = sprintf(
		' data-bn-space-pill="1" data-bn-new-poll-ms="%d" data-bn-watermark="%d"',
		max( 0, (int) apply_filters( 'buddynext_feed_new_count_interval', 60 ) ) * 1000,
		buddynext_service( 'feed' )->space_feed_watermark( $bn_space_id )
	);
}
printf(
	'<div class="%s" data-wp-interactive="buddynext/spaces" data-space-id="%s" data-wp-context=\'%s\'%s>',
	esc_attr( trim( 'bn-space-feed-panel ' . $bn_wrap_class ) ),
	esc_attr( (string) $bn_space_id ),
	esc_attr( $bn_panel_context ),
	$bn_pill_attrs // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from integers above.
);
?>

<?php
// A member a moderator removed from this space is told so, rather than left with a feed and no way in.
// Same reader as the REST membership_status, so the page and the app agree on who is banned.
if ( $bn_viewer_id > 0 && ! $bn_is_archived && 'banned' === buddynext_service( 'space_members' )->get_status( $bn_space_id, $bn_viewer_id ) ) :
	?>
	<div class="bn-notice bn-notice--error" role="status">
		<span><?php echo esc_html( \BuddyNext\Core\PermissionService::space_ban_message() ); ?></span>
	</div>
<?php endif; ?>

<?php if ( $bn_is_archived ) : ?>
	<?php
	/*
	 * Someone who can reopen the space should be told so here, at the point they
	 * notice it is frozen — not left to hunt for it. Archive is reversible, and
	 * the notice used to read like a dead end. Restoring is the owner's, as
	 * SpaceService::unarchive() rules.
	 */
	$bn_can_restore = $bn_viewer_id > 0 && buddynext_can(
		$bn_viewer_id,
		'buddynext-own-space',
		array( 'space_id' => $bn_space_id )
	);
	?>
	<div class="bn-notice" role="status">
		<?php esc_html_e( 'This space is archived. You can still read past activity, but new posts, comments, reactions, votes and joins are off.', 'buddynext' ); ?>
		<?php if ( $bn_can_restore ) : ?>
			<?php
			$bn_space_slug = is_array( $args['space'] )
				? (string) ( $args['space']['slug'] ?? '' )
				: (string) ( $args['space']->slug ?? '' );
			?>
			<?php if ( '' !== $bn_space_slug ) : ?>
				<?php
				// The settings screen picks its tab from the `bn_stab` QUERY PARAM (settings.php:111),
				// not from a hash. `settings/#danger` therefore selected nothing and dropped the owner
				// on the General tab, with no Restore button anywhere in sight - on the one CTA whose
				// entire job is to get them to it. Same helper + param every other tab link uses.
				?>
				<a class="bn-notice__cta" href="<?php echo esc_url( buddynext_space_settings_url( $bn_space_slug ) . '?bn_stab=danger' ); ?>">
					<?php esc_html_e( 'Restore this space', 'buddynext' ); ?>
				</a>
			<?php endif; ?>
		<?php endif; ?>
	</div>
<?php endif; ?>

<?php
/*
 * In-space search. A plain GET form, deliberately: it is the same pattern the
 * space Members tab already uses (bn_sm_q), it survives with JavaScript off, the
 * result is a real URL a member can share or bookmark, and the back button
 * returns to the feed. No typeahead in v1 — a keystroke-per-request search over
 * a space's whole history is a load profile to take on once, on purpose, not as
 * a side effect of adding a box.
 *
 * Rendered above the feed so it is reachable without scrolling past it, and only
 * where there is something to search: a viewer who cannot read the feed sees the
 * join CTA below instead.
 */
?>
<?php if ( $bn_can_search ) : ?>
	<form method="get" action="<?php echo esc_url( $bn_search_base ); ?>" class="bn-card bn-space-search" role="search">
		<?php
		// Preserve the path-routing query vars this form does not own, so
		// submitting from a filtered/paged view does not silently drop them.
		foreach ( $_GET as $bn_q_key => $bn_q_val ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( in_array( $bn_q_key, array( 'bn_sf_q', 'paged' ), true ) || ! is_scalar( $bn_q_val ) ) {
				continue;
			}
			printf(
				'<input type="hidden" name="%s" value="%s">',
				esc_attr( sanitize_key( $bn_q_key ) ),
				esc_attr( sanitize_text_field( wp_unslash( (string) $bn_q_val ) ) )
			);
		}
		?>
		<label class="bn-sr-only" for="bn_sf_q"><?php esc_html_e( 'Search posts in this space', 'buddynext' ); ?></label>
		<span class="bn-space-search__icon" aria-hidden="true"><?php buddynext_icon( 'search' ); ?></span>
		<input
			type="search"
			id="bn_sf_q"
			name="bn_sf_q"
			class="bn-input bn-space-search__input"
			placeholder="<?php esc_attr_e( 'Search posts in this space…', 'buddynext' ); ?>"
			value="<?php echo esc_attr( $bn_search_query ); ?>"
		>
		<button type="submit" class="bn-btn" data-variant="primary" data-size="md">
			<?php esc_html_e( 'Search', 'buddynext' ); ?>
		</button>
		<?php if ( $bn_is_searching ) : ?>
			<a href="<?php echo esc_url( $bn_search_base ); ?>" class="bn-btn" data-variant="ghost" data-size="md">
				<?php esc_html_e( 'Clear', 'buddynext' ); ?>
			</a>
		<?php endif; ?>
	</form>
<?php endif; ?>

<?php if ( $bn_is_searching ) : ?>
	<p class="bn-space-search__summary" role="status">
		<?php
		printf(
			/* translators: 1: number of matching posts, 2: the search term. */
			esc_html( _n( '%1$s post matching “%2$s”', '%1$s posts matching “%2$s”', $bn_search_total, 'buddynext' ) ),
			esc_html( number_format_i18n( $bn_search_total ) ),
			esc_html( $bn_search_query )
		);
		?>
	</p>
<?php endif; ?>

<?php if ( $bn_is_member && $bn_user && $bn_can_post && ! $bn_is_searching ) : ?>
	<?php
	buddynext_get_template(
		'partials/composer.php',
		array(
			'space_id'        => $bn_space_id,
			'current_user_id' => $bn_viewer_id,
		)
	);
	?>
<?php elseif ( $bn_is_member && ! $bn_can_post && ! $bn_is_archived && ! buddynext_service( 'moderation' )->is_suspended( $bn_viewer_id ) ) : // The archive notice and the suspended banner already explain posting is off. ?>
	<div class="bn-card bn-sh-guest-cta">
		<div class="bn-sh-guest-cta__icon" aria-hidden="true"><?php buddynext_icon( 'lock' ); ?></div>
		<div class="bn-sh-guest-cta__copy">
			<p class="bn-sh-guest-cta__title"><?php esc_html_e( 'Posting is restricted', 'buddynext' ); ?></p>
			<?php
			// Same wording the REST `can_post_reason` carries.
			$bn_post_rule = \BuddyNext\Spaces\SpacePostGuard::refusal_reason( $bn_space_id, $bn_viewer_id ) ?? __( 'You cannot post here right now. You can still react and reply.', 'buddynext' );
			?>
			<p class="bn-sh-guest-cta__lede"><?php echo esc_html( $bn_post_rule ); ?></p>
		</div>
	</div>
<?php elseif ( $bn_is_guest && ! $bn_is_archived && (bool) apply_filters( 'buddynext_space_feed_show_guest_cta', true, $bn_space_id ) ) : // Archived: the notice explains; nothing to join. ?>
	<?php
	/**
	 * Filter whether the logged-out "Join to participate / Log in" card shows in
	 * the space feed. Defaults to true (the native space page wants it). An
	 * embedder rendering the feed on a page that already carries its own login /
	 * join affordance can return false for a clean, read-only guest feed with no
	 * redundant action box (card 10297213961).
	 *
	 * @since 1.2.0
	 * @param bool $show     Whether to render the guest CTA.
	 * @param int  $space_id The space being rendered.
	 */
	?>
	<div class="bn-card bn-sh-guest-cta">
		<div class="bn-sh-guest-cta__icon" aria-hidden="true"><?php buddynext_icon( 'log-in' ); ?></div>
		<div class="bn-sh-guest-cta__copy">
			<p class="bn-sh-guest-cta__title"><?php esc_html_e( 'Join to participate', 'buddynext' ); ?></p>
			<p class="bn-sh-guest-cta__lede"><?php esc_html_e( 'Sign in to post, react, and reply in this space.', 'buddynext' ); ?></p>
		</div>
		<a
			href="<?php echo esc_url( PageRouter::login_url( buddynext_space_url( $bn_space->slug ) ) ); ?>"
			class="bn-btn"
			data-variant="primary"
			data-size="md"
		><?php esc_html_e( 'Log in', 'buddynext' ); ?></a>
	</div>
<?php elseif ( ! $bn_is_guest && ! $bn_is_member && ! $bn_is_pending && 'direct' === \BuddyNext\Spaces\SpaceTypeRegistry::instance()->join_method( (string) $bn_space->type ) && buddynext_service( 'space_members' )->can_join( $bn_space, get_current_user_id() ) ) : ?>
	<?php
	// Logged-in non-members only. A guest is already handled by the $bn_is_guest
	// branch above, whose "Log in" link carries the auth redirect. Without the
	// ! $bn_is_guest guard, a logged-out visitor fell through to here and got a
	// "Join space" button wired to actions.joinSpace with no login redirect — a
	// dead button that does nothing when clicked. It also meant the
	// buddynext_space_feed_show_guest_cta filter could not deliver its promised
	// "no CTA for guests": suppressing the guest branch just fell through to this
	// one (card 10297213961, QA round 2).
	// can_join() asks the same gate the join itself runs, so this card is only
	// offered when the invitation is real. See space-hero.php.
	?>
	<div class="bn-card bn-sh-guest-cta">
		<div class="bn-sh-guest-cta__icon" aria-hidden="true"><?php buddynext_icon( 'users' ); ?></div>
		<div class="bn-sh-guest-cta__copy">
			<p class="bn-sh-guest-cta__title"><?php esc_html_e( 'Join the conversation', 'buddynext' ); ?></p>
			<p class="bn-sh-guest-cta__lede"><?php esc_html_e( 'Join the space to post and reply.', 'buddynext' ); ?></p>
		</div>
		<button
			class="bn-btn"
			data-variant="primary"
			data-size="md"
			data-current-state="join"
			data-wp-on--click="actions.joinSpace"
		><?php esc_html_e( 'Join space', 'buddynext' ); ?></button>
	</div>
<?php endif; ?>

<?php
// Router region around the list (empty state included), as on the home feed and the
// profile: a post made here is drawn on top without a reload (feed/store.js bnShowPosted).
$bn_sf_region = (bool) apply_filters( 'buddynext_feed_client_pagination', true )
	? ' data-wp-interactive="buddynext/feed" data-wp-router-region="buddynext/feed"'
	: '';
?>
<div class="bn-feed-region"<?php echo $bn_sf_region; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- internal static attribute string, no user data ?>>
<?php
$bn_card_type = '';
if ( $bn_can_search && ! $bn_is_searching ) {
	$bn_card_type = \BuddyNext\Feed\IntegrationActivity::requested_type();
	buddynext_get_template( 'parts/feed-card-filter.php', array( 'is_empty' => empty( $bn_posts ) ) );
}
?>
<?php if ( empty( $bn_posts ) && $bn_is_searching ) : ?>
	<?php
	// A search that matched nothing is not an empty space. Telling a member to
	// "be the first to post" when the space has 3000 posts they simply could not
	// match reads as broken, so the no-results state is its own.
	buddynext_get_template(
		'parts/empty-state.php',
		array(
			'icon'  => 'search',
			'title' => __( 'No matching posts', 'buddynext' ),
			'body'  => __( 'Nothing in this space matches that search. Try a different or shorter term.', 'buddynext' ),
		)
	);
	?>
<?php elseif ( empty( $bn_posts ) && '' !== $bn_card_type ) : // Said under the Show menu. ?>
<?php elseif ( empty( $bn_posts ) && empty( $bn_pager['show_end'] ) ) : ?>
	<?php
	buddynext_get_template(
		'parts/empty-state.php',
		array(
			'icon'  => 'message-circle',
			'title' => __( 'No posts yet', 'buddynext' ),
			'body'  => $bn_is_archived
				? __( 'Nothing was posted before this space was archived.', 'buddynext' )
				: ( $bn_can_post ? __( 'Be the first to post in this space.', 'buddynext' ) : '' ),
		)
	);
	?>
<?php else : ?>
	<div class="bn-sh-feed" role="feed" aria-label="<?php esc_attr_e( 'Space feed', 'buddynext' ); ?>">
		<?php
		foreach ( $bn_posts as $post_arr ) {
			if ( isset( $post_arr['media_ids'] ) && is_string( $post_arr['media_ids'] ) ) {
				$post_arr['media_ids'] = json_decode( $post_arr['media_ids'], true );
			}
			buddynext_get_template(
				'partials/post-card.php',
				array(
					'post'            => $post_arr,
					'current_user_id' => $bn_viewer_id,
					'context'         => 'space',
				)
			);
		}
		?>
	</div>
	<?php buddynext_get_template( 'parts/feed-load-more.php', $bn_pager ); ?>
<?php endif; ?>
<?php \BuddyNext\Core\IconService::print_region_sprite(); // Shapes travel with the swapped region. ?>
</div>

<?php
/*
 * Search pager. Prev/next rather than numbered pages: gate 2 (filter_visible)
 * drops an unknown number of rows per page, so a printed "page 3 of 9" would be
 * a guess. `has_next` is driven by whether the INDEX returned a full page, and
 * the search service's own 1000-row ceiling ends the sequence naturally.
 *
 * Rendered outside the results branch on purpose: someone who lands past the
 * last page sees the empty state AND still has a way back.
 */
// Always the Feed tab's own address (/spaces/{slug}/feed/page/N/), never the
// space home: the home renders the space's landing tab, and /spaces/{slug}/page/N/
// would read "page" as a tab.
$bn_pager_url = static function ( int $page ) use ( $bn_search_query, $bn_space_id ): string {
	$bn_feed = trailingslashit( \BuddyNext\Core\PageRouter::space_url( $bn_space_id ) ) . 'feed/';
	return add_query_arg( 'bn_sf_q', $bn_search_query, \BuddyNext\Core\PageRouter::page_url( $bn_feed, $page ) );
};
?>
<?php if ( $bn_is_searching && ( $bn_has_prev || $bn_has_next ) ) : ?>
	<nav class="bn-space-search__pager" aria-label="<?php esc_attr_e( 'Search results pages', 'buddynext' ); ?>">
		<?php if ( $bn_has_prev ) : ?>
			<a class="bn-btn" data-variant="ghost" data-size="md" rel="prev" href="<?php echo esc_url( $bn_pager_url( $bn_search_page - 1 ) ); ?>">
				<?php esc_html_e( 'Previous', 'buddynext' ); ?>
			</a>
		<?php endif; ?>

		<span class="bn-space-search__pager-page">
			<?php
			printf(
				/* translators: %s: current page number. */
				esc_html__( 'Page %s', 'buddynext' ),
				esc_html( number_format_i18n( $bn_search_page ) )
			);
			?>
		</span>

		<?php if ( $bn_has_next ) : ?>
			<a class="bn-btn" data-variant="ghost" data-size="md" rel="next" href="<?php echo esc_url( $bn_pager_url( $bn_search_page + 1 ) ); ?>">
				<?php esc_html_e( 'Next', 'buddynext' ); ?>
			</a>
		<?php endif; ?>
	</nav>
<?php endif; ?>

<?php
echo '</div>'; // Always close the region root opened above.

do_action( 'buddynext_part_space_feed_panel_after', $args );
