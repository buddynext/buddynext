<?php
/**
 * Template: Spaces Directory (v2 inner).
 *
 * Renders the spaces directory inside the shell main column
 * (`<main class="bn-app__main">` — see templates/shell/hub-shell.php).
 * This inner template does NOT own the rail or the
 * 2-column page grid. Sidebar widgets (suggested, your spaces, popular)
 * are registered via SpacesDirectorySidebarProvider on the
 * `buddynext_sidebar_widgets` filter, scoped to the `spaces` surface
 * (Surface::set() below); the shell auto-renders the right column when
 * descriptors are present.
 *
 * Composition:
 *   - parts/section-head.php   Heading + Create-space CTA.
 *   - parts/filter-strip.php   Search + category/type/sort selects.
 *   - bn-tabs                  Category chip strip (All + each category).
 *   - .bn-sd-grid              Space-card grid (auto-fill).
 *   - parts/pagination.php     Page links.
 *
 * Overridable: copy to {theme}/buddynext/spaces/directory.php.
 *
 * @package BuddyNext
 * @since   1.0.0
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

use BuddyNext\Sidebar\Surface;

// Fine-grained sidebar surface for the registry (SpacesDirectorySidebarProvider)
// — the shell's bn_hub is too coarse to distinguish this directory from other
// surfaces that might share a hub.
Surface::set( 'spaces' );

// ── Query parameters ─────────────────────────────────────────────────────────
$current_user_id  = get_current_user_id();
$bn_is_site_admin = current_user_can( 'manage_options' );
$bn_space_service = new \BuddyNext\Spaces\SpaceService();

// Parsed by the service, the same call PageRouter makes to answer 404 for a page
// past the end, so the two can never disagree.
$bn_request           = $bn_space_service->directory_request(
	$current_user_id,
	$bn_is_site_admin,
	\BuddyNext\Spaces\SpaceService::directory_request_input(),
	max( 1, absint( get_query_var( 'paged', 1 ) ) )
);
$bn_search            = $bn_request['search'];
$bn_cat_slug          = $bn_request['cat_slug'];
$bn_visibility        = $bn_request['visibility'];
$bn_orderby           = $bn_request['orderby'];
$bn_paged             = $bn_request['page'];
$bn_per_page          = $bn_request['per_page'];
$bn_include_subspaces = $bn_request['include_subspaces'];
$bn_scope             = $bn_request['scope'];
$bn_membership        = $bn_request['membership'];
$bn_is_mine           = $bn_request['is_mine'];
$bn_query_args        = $bn_request['query_args'];
$bn_render_sections   = 'sections' === $bn_request['mode'];
$rest_nonce           = wp_create_nonce( 'wp_rest' );

// ── Categories (chip row + per-card category label resolution) ────────────────
// Single source: the same service the category controller uses. Each row carries
// id / name / slug; we build an id→row map so per-card category_name/slug are
// resolved in PHP without a join (list_spaces() rows expose category_id only).
// visible_only: a category the owner switched OFF must not appear in the member-facing chip
// row. The admin category screen still lists every category - it passes no flag.
$bn_categories  = $bn_space_service->categories_with_counts( 0, true );
$bn_cat_by_id   = array();
$bn_cat_by_slug = array();
foreach ( $bn_categories as $bn_cat_row ) {
	$bn_cat_by_id[ (int) $bn_cat_row['id'] ]        = $bn_cat_row;
	$bn_cat_by_slug[ (string) $bn_cat_row['slug'] ] = $bn_cat_row;
}

// My Spaces sections show at most this many per group; "View all" pages the rest.
$bn_section_cap = 12;

// ── Fetch spaces + total via the service layer ────────────────────────────────
$bn_managed_spaces = array();
$bn_joined_spaces  = array();
$bn_managed_total  = 0;
$bn_joined_total   = 0;
if ( $bn_render_sections ) {
	// My Spaces, two sections: each bucket is a separate bounded query (capped),
	// so pagination never straddles the groups. Totals drive the "View all" links.
	$bn_managed_listing = $bn_space_service->list_spaces_with_total(
		array_merge(
			$bn_query_args,
			array(
				'member_role' => 'manage',
				'per_page'    => $bn_section_cap,
				'page'        => 1,
			)
		)
	);
	$bn_joined_listing  = $bn_space_service->list_spaces_with_total(
		array_merge(
			$bn_query_args,
			array(
				'member_role' => 'joined',
				'per_page'    => $bn_section_cap,
				'page'        => 1,
			)
		)
	);
	$bn_managed_spaces  = $bn_managed_listing['items'];
	$bn_joined_spaces   = $bn_joined_listing['items'];
	$bn_managed_total   = (int) $bn_managed_listing['total'];
	$bn_joined_total    = (int) $bn_joined_listing['total'];
	$bn_spaces          = array_merge( $bn_managed_spaces, $bn_joined_spaces );
	$total_spaces       = $bn_managed_total + $bn_joined_total;
} elseif ( '' !== $bn_search ) {
	$bn_listing   = $bn_space_service->search_with_total( $bn_search, $bn_query_args );
	$bn_spaces    = $bn_listing['items'];
	$total_spaces = (int) $bn_listing['total'];
} else {
	// Featured spaces pin to the top of page 1 of the plain, unfiltered "All
	// Spaces" view — the one thing every new member actually lands on,
	// regardless of which sort they have chosen (sort still governs the
	// regular spaces below the pin). Only page 1, no active category/type
	// filter: a featured space that does not match the filter has no
	// business appearing in it.
	//
	// ponytail: page 2+ do not exclude the pinned ids from their own
	// (unmodified) query, so a featured space can in principle appear a
	// second time in its natural rank on a later page — acceptable because a
	// featured space is, by definition, a low-traffic pick an owner just
	// curated, so under every sort but "Newest" its natural rank sinks to the
	// LAST page, not page 2. Upgrade path if that stops holding: thread
	// exclude_space_ids through every page and shift the offset by the
	// pinned count, not just page 1.
	$bn_featured_pinned = array();
	if ( 1 === $bn_paged && '' === $bn_visibility && '' === $bn_cat_slug && ! isset( $bn_query_args['member'] ) ) {
		$bn_featured_pinned = $bn_space_service->featured_spaces( $current_user_id, 6, 'directory_grid' );
	}

	$bn_rest_args = $bn_query_args;
	if ( $bn_featured_pinned ) {
		$bn_rest_args['exclude_space_ids'] = array_map( static fn( $s ) => (int) $s['id'], $bn_featured_pinned );
		$bn_rest_args['per_page']          = max( 0, $bn_per_page - count( $bn_featured_pinned ) );
	}

	$bn_listing   = $bn_space_service->list_spaces_with_total( $bn_rest_args );
	$bn_spaces    = array_merge( $bn_featured_pinned, $bn_listing['items'] );
	$total_spaces = (int) $bn_listing['total'] + count( $bn_featured_pinned );
}

$total_pages = (int) ceil( $total_spaces / $bn_per_page );

// ── Current user's membership across the returned spaces (one query) ──────────
$membership_map = array();
if ( $current_user_id && ! empty( $bn_spaces ) ) {
	$bn_space_ids   = array_map( static fn( $s ) => (int) $s['id'], $bn_spaces );
	$membership_map = ( new \BuddyNext\Spaces\SpaceMemberService() )->membership_map( $current_user_id, $bn_space_ids );
	// Each card's Join gate asks about a space ban: one query for the page instead.
	buddynext_service( 'permissions' )->prime_space_bans( $current_user_id, $bn_space_ids );
}

// ── Visibility-scoped sub-space count for every rendered card (one query) ─────
// Lets each card show "N sub-spaces" for pre-join discovery. Covers the main
// listing and the managed/joined sections — every set that renders the card.
$bn_subspace_counts = array();
$bn_count_ids       = array();
foreach ( array( $bn_spaces, $bn_managed_spaces, $bn_joined_spaces ) as $bn_count_set ) {
	foreach ( (array) $bn_count_set as $bn_count_row ) {
		if ( isset( $bn_count_row['id'] ) ) {
			$bn_count_ids[] = (int) $bn_count_row['id'];
		}
	}
}
$bn_count_ids = array_values( array_unique( array_filter( $bn_count_ids ) ) );
if ( ! empty( $bn_count_ids ) ) {
	$bn_subspace_counts = ( new \BuddyNext\Spaces\SpaceService() )->count_visible_subspaces_for(
		$bn_count_ids,
		(int) $current_user_id,
		current_user_can( 'manage_options' )
	);
}

// The filter-chip row (the create-space form reads category_choices() below).
// colour / text_color / icon_svg travel too: the chip row renders the
// category's own colour + icon, and dropping them here was why the frontend
// chips showed a plain grey pill while the admin showed the styled one.
$categories = array_map(
	static fn( $c ) => (object) array(
		'id'         => (int) $c['id'],
		'name'       => (string) $c['name'],
		'slug'       => (string) $c['slug'],
		'color'      => (string) ( $c['color'] ?? '' ),
		'text_color' => (string) ( $c['text_color'] ?? '' ),
		'icon_svg'   => (string) ( $c['icon_svg'] ?? '' ),
	),
	$bn_space_service->directory_categories()
);

// ── Per-space tone palette (deterministic by id) ──────────────────────────────

// bn_space_cover_tone() is a global helper (buddynext.php), beside
// bn_space_category_icon(), so every caller of the shared space-card part —
// this directory, the My Spaces sections and the featured-space block — reads
// one definition.

// bn_space_side_emblem() (avatar-or-category-icon row glyph) formerly lived
// here; the spaces-directory sidebar it served now renders via
// SpacesDirectorySidebarProvider, which carries its own private copy
// (side_emblem()) — this template no longer needs the helper.

/**
 * Fires before the spaces-directory inner content.
 *
 * @param int $current_user_id Current user ID.
 */
do_action( 'buddynext_spaces_directory_before', $current_user_id );

// ── Render ───────────────────────────────────────────────────────────────────

// Primary filter chips are scope + category, not visibility type. A member
// browses by "all / mine / a topic", the way Facebook, X, and LinkedIn group
// spaces — open/private/secret is a creator concern, surfaced on each card and
// in space settings, never as a directory filter. The chips render from
// $categories (fetched above); the row is built inline below.
// Every sort is index-backed and filesort-free at scale: dir_popular (member_count),
// dir_recent (created_at), dir_name (name) and dir_active (last_active_at). "Active"
// orders by last_active_at — kept current by a new space post AND, throttled, by a new
// comment on a space post — so the directory can surface where the conversation is
// happening now, not just where the most members joined.
$bn_sort_options = array(
	'popular'      => __( 'Sort: Popular', 'buddynext' ),
	'active'       => __( 'Active', 'buddynext' ),
	'newest'       => __( 'Newest', 'buddynext' ),
	'alphabetical' => __( 'A → Z', 'buddynext' ),
);

// Section-head actions slot — Create-space CTA (only for users allowed to create spaces).
// A member whose PLAN withholds it (not their role) gets the way forward in its place:
// the plan-upgrade link the refusal carries, never a button that ends in a refusal.
$bn_can_create     = buddynext_can( get_current_user_id(), 'buddynext-spaces/create' );
$bn_create_upgrade = ( $bn_can_create || ! is_user_logged_in() ) ? ''
	: (string) ( ( (array) \BuddyNext\Core\PermissionService::denied_error( get_current_user_id(), 'buddynext-spaces/create' )->get_error_data() )['upgrade_url'] ?? '' );
$bn_actions_html   = '';
if ( $bn_can_create ) {
	$bn_actions_html = sprintf(
		'<button type="button" class="bn-btn" data-variant="primary" data-size="md" data-wp-on--click="actions.openCreate" data-bn-create-space-trigger>%s</button>',
		esc_html__( 'Create a space', 'buddynext' )
	);
} elseif ( '' !== $bn_create_upgrade ) {
	$bn_actions_html = sprintf(
		'<a class="bn-btn bn-create-space-upgrade" data-variant="primary" data-size="md" href="%s">%s</a>',
		esc_url( $bn_create_upgrade ),
		esc_html__( 'Upgrade to create a space', 'buddynext' )
	);
}

// Same two wordings and the same test as updateDirectorySubtitle() in the store.
$bn_subtitle = sprintf(
	( '' !== $bn_search || '' !== $bn_cat_slug || $bn_is_mine )
		/* translators: %s: number of spaces matching the filters. */
		? _n( '%s result', '%s results', $total_spaces, 'buddynext' )
		/* translators: %s: total number of spaces. */
		: _n( '%s space available', '%s spaces available', $total_spaces, 'buddynext' ),
	number_format_i18n( $total_spaces )
);
?>
<div class="bn-sd-stack"
	data-wp-interactive="buddynext/spaces"
	data-wp-context='
	<?php
	echo esc_attr(
		wp_json_encode(
			array(
				'restNonce' => $rest_nonce,
				'restUrl'   => rest_url( 'buddynext/v1' ),
			)
		)
	);
	?>
	'
>

	<?php
	buddynext_get_template(
		'parts/section-head.php',
		array(
			'title'         => __( 'Spaces', 'buddynext' ),
			'subtitle'      => $bn_subtitle,
			'heading_level' => 'h1',
			'actions_html'  => $bn_actions_html,
		)
	);
	?>

	<?php if ( 0 === $current_user_id ) : ?>
		<?php
		// A guest can browse every space but was never invited to join (card
		// 10297709530). Show the shared join card once, above the directory.
		buddynext_get_template(
			'parts/guest-cta.php',
			array( 'lede' => __( 'Create an account to join spaces, post, and reply.', 'buddynext' ) )
		);
		?>
	<?php endif; ?>

	<?php
	buddynext_get_template(
		'parts/filter-strip.php',
		array(
			'search'   => array(
				'name'        => 'bn_search',
				'value'       => $bn_search,
				'placeholder' => __( 'Search spaces…', 'buddynext' ),
				'aria_label'  => __( 'Search spaces', 'buddynext' ),
			),
			// Type lives in the pill row below; category lives in the sidebar
			// card. No duplicate select dropdowns here — one home per filter.
			'selects'  => array(),
			'reactive' => true,
		)
	);
	?>

	<?php
	// "in {parent}" on sub-space cards: one query for the page.
	$bn_parent_by_id = buddynext_service( 'spaces' )->parent_labels( array_column( (array) $bn_spaces, 'parent_id' ), (int) $current_user_id );
	?>
	<div class="bn-sd-filter-row">
		<nav class="bn-tabs bn-sd-chips" role="tablist" aria-label="<?php esc_attr_e( 'Filter spaces', 'buddynext' ); ?>" data-bn-scope-chips>
			<?php
			// One single-select row: All Spaces / My Spaces / one chip per
			// category. Exactly one chip is lit at a time — selecting any chip
			// clears the rest (actions.setScope), so the directory never shows two
			// conflicting filters at once. "My Spaces" wins over a stale category
			// in the URL so the initial highlight is always unambiguous.
			$bn_is_mine = ( 'mine' === $bn_scope && $current_user_id > 0 );
			?>
			<?php // All Spaces + My Spaces are pretty-URL links (scope = a view, not a reactive filter); category/search/sort stay reactive within the All view. ?>
			<?php // data-bn-scope-chip="all" puts this link in the single-select row the store clears and resets. ?>
			<a
				class="bn-tab bn-sd-chip"
				role="tab"
				data-bn-scope-chip="all"
				aria-selected="<?php echo ( ! $bn_is_mine && '' === $bn_cat_slug ) ? 'true' : 'false'; ?>"
				href="<?php echo esc_url( \BuddyNext\Core\PageRouter::spaces_url() ); ?>"
			><?php esc_html_e( 'All Spaces', 'buddynext' ); ?></a>
			<?php if ( $current_user_id > 0 ) : ?>
				<?php // My Spaces is a real pretty-URL link (/spaces/mine/), not a reactive filter — it opens the sectioned managed/joined view. ?>
				<a
					class="bn-tab bn-sd-chip"
					role="tab"
					aria-selected="<?php echo ( $bn_is_mine && '' === $bn_cat_slug ) ? 'true' : 'false'; ?>"
					href="<?php echo esc_url( trailingslashit( \BuddyNext\Core\PageRouter::spaces_url() ) . 'mine/' ); ?>"
				><?php esc_html_e( 'My Spaces', 'buddynext' ); ?></a>
			<?php endif; ?>
			<?php
			// Category chips refine the All view reactively. On My Spaces they are
			// links that stay inside it (/spaces/mine/?bn_cat=slug): the sectioned
			// query already takes the category, so a member in many spaces can narrow
			// their own list.
			?>
			<?php foreach ( $categories as $bn_cat_item ) : ?>
					<?php
						// The category's own colour + icon as a small leading swatch — the
						// same signal the admin pill and space-card badge carry, so a
						// category reads consistently everywhere. The swatch is a
						// self-contained bg/fg pair, so it keeps contrast on both the light
						// rest chip and the dark selected chip. Dropping colour + icon from
						// the $categories map above is what left these chips a plain grey
						// pill while the admin showed the styled one.
						$bn_chip_bg     = (string) ( $bn_cat_item->color ?? '' );
						$bn_chip_fg     = (string) ( $bn_cat_item->text_color ?? '' );
						$bn_chip_fg     = '' !== $bn_chip_bg ? buddynext_readable_text_color( $bn_chip_bg, $bn_chip_fg ) : $bn_chip_fg;
						$bn_chip_swatch = ( '' !== $bn_chip_bg && '' !== $bn_chip_fg )
							? ' style="' . esc_attr( sprintf( 'background:%1$s;color:%2$s;', $bn_chip_bg, $bn_chip_fg ) ) . '"'
							: '';
						$bn_chip_icon   = bn_space_category_icon( (string) $bn_cat_item->slug, (string) $bn_cat_item->icon_svg );
					?>
					<?php if ( $bn_is_mine ) : ?>
					<a
						class="bn-tab bn-sd-chip"
						role="tab"
						aria-selected="<?php echo ( $bn_cat_item->slug === $bn_cat_slug ) ? 'true' : 'false'; ?>"
						href="<?php echo esc_url( add_query_arg( 'bn_cat', (string) $bn_cat_item->slug, trailingslashit( \BuddyNext\Core\PageRouter::spaces_url() ) . 'mine/' ) ); ?>"
					>
					<?php else : ?>
					<button
						type="button"
						class="bn-tab bn-sd-chip"
						role="tab"
						aria-selected="<?php echo ( $bn_cat_item->slug === $bn_cat_slug ) ? 'true' : 'false'; ?>"
						data-bn-scope-chip="cat"
						data-bn-cat-id="<?php echo esc_attr( (string) $bn_cat_item->id ); ?>"
						data-bn-cat-slug="<?php echo esc_attr( (string) $bn_cat_item->slug ); ?>"
						data-wp-on--click="actions.setScope"
					>
					<?php endif; ?>
					<span class="bn-sd-chip__icon" aria-hidden="true"<?php echo $bn_chip_swatch; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped attribute string built from esc_attr(). ?>><?php echo $bn_chip_icon; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- bn_space_category_icon() returns a wp_kses'd SVG. ?></span><?php echo esc_html( $bn_cat_item->name ); ?>
					<?php echo $bn_is_mine ? '</a>' : '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static closing tag. ?>
				<?php endforeach; ?>
		</nav>

		<div class="bn-sd-sort" data-bn-sort-popover>
			<button
				type="button"
				class="bn-btn bn-sd-sort__trigger"
				data-variant="secondary"
				data-size="sm"
				aria-haspopup="listbox"
				aria-expanded="false"
				data-bn-sort-trigger
				data-wp-on--click="actions.toggleSortPopover"
			>
				<span data-bn-sort-label>
					<?php echo esc_html( $bn_sort_options[ $bn_orderby ] ?? $bn_sort_options['popular'] ); ?>
				</span>
				<?php buddynext_icon( 'chevron-down' ); ?>
			</button>
			<ul class="bn-sd-sort__list" role="listbox" aria-label="<?php esc_attr_e( 'Sort spaces', 'buddynext' ); ?>" hidden data-bn-sort-list>
				<?php foreach ( $bn_sort_options as $bn_sort_val => $bn_sort_label ) : ?>
					<li>
						<button
							type="button"
							class="bn-sd-sort__option"
							role="option"
							aria-selected="<?php echo ( $bn_orderby === $bn_sort_val ) ? 'true' : 'false'; ?>"
							data-bn-sort-value="<?php echo esc_attr( (string) $bn_sort_val ); ?>"
							data-wp-on--click="actions.setSort"
						><?php echo esc_html( (string) $bn_sort_label ); ?></button>
					</li>
				<?php endforeach; ?>
			</ul>
		</div>

		<?php // Opt-in toggle: include sub-spaces in the flat list and in a search (All view only — My Spaces already shows them). SSR link so it works without JS. ?>
		<?php if ( ! $bn_is_mine && \BuddyNext\Spaces\SpaceService::sub_spaces_enabled() && buddynext_service( 'spaces' )->has_subspaces() ) : ?>
			<a
				class="bn-btn bn-sd-subspaces-toggle"
				data-variant="<?php echo $bn_include_subspaces ? 'primary' : 'secondary'; ?>"
				data-size="sm"
				href="<?php echo esc_url( \BuddyNext\Core\PageRouter::first_page( $bn_include_subspaces ? remove_query_arg( 'bn_subspaces' ) : add_query_arg( 'bn_subspaces', '1' ) ) ); ?>"
				aria-pressed="<?php echo $bn_include_subspaces ? 'true' : 'false'; ?>"
			>
				<?php buddynext_icon( 'layers' ); ?>
				<?php esc_html_e( 'Include sub-spaces', 'buddynext' ); ?>
			</a>
		<?php endif; ?>
	</div>

	<?php
	// Phone-only Featured strip. The right sidebar (which carries the Featured
	// card on desktop/tablet) is display:none at <=640px, so mobile gets its own
	// compact horizontal scroller of the same featured spaces. Hidden above 640px
	// by CSS. Server-rendered; self-hides when nothing is featured.
	$bn_sd_featured = ( new \BuddyNext\Spaces\SpaceService() )->featured_spaces( get_current_user_id(), 6, 'directory_mobile' );
	if ( ! empty( $bn_sd_featured ) ) :
		$bn_sd_featured_map = array();
		if ( $current_user_id ) {
			$bn_sd_featured_ids = array_map( 'intval', array_column( $bn_sd_featured, 'id' ) );
			$bn_sd_featured_map = ( new \BuddyNext\Spaces\SpaceMemberService() )->membership_map( $current_user_id, $bn_sd_featured_ids );
			buddynext_service( 'permissions' )->prime_space_bans( $current_user_id, $bn_sd_featured_ids );
		}
		?>
		<section class="bn-sd-featured-strip" aria-label="<?php esc_attr_e( 'Featured spaces', 'buddynext' ); ?>">
			<h2 class="bn-sd-featured-strip__title"><?php buddynext_icon( 'star' ); ?> <?php esc_html_e( 'Featured spaces', 'buddynext' ); ?></h2>
			<div class="bn-sd-featured-strip__scroll">
				<?php
				foreach ( $bn_sd_featured as $bn_sd_fs ) :
					$bn_sd_fs_id    = (int) ( $bn_sd_fs['id'] ?? 0 );
					$bn_sd_fs_count = (int) ( $bn_sd_fs['member_count'] ?? 0 );
					$bn_sd_fs_av    = (string) ( $bn_sd_fs['avatar_url'] ?? '' );
					?>
					<article class="bn-sd-featured-strip__card" data-space-id="<?php echo esc_attr( (string) $bn_sd_fs_id ); ?>" data-join-method="<?php echo esc_attr( \BuddyNext\Spaces\SpaceTypeRegistry::instance()->join_method( (string) ( $bn_sd_fs['type'] ?? 'open' ) ) ); ?>">
						<a href="<?php echo esc_url( \BuddyNext\Core\PageRouter::space_url( $bn_sd_fs_id ) ); ?>" class="bn-sd-featured-strip__link">
							<span class="bn-avatar bn-sd-featured-strip__avatar" data-size="md" aria-hidden="true">
								<?php if ( '' !== $bn_sd_fs_av ) : ?>
									<img src="<?php echo esc_url( $bn_sd_fs_av ); ?>" alt="" width="48" height="48" loading="lazy" decoding="async">
								<?php endif; ?>
							</span>
							<span class="bn-sd-featured-strip__name"><?php echo esc_html( (string) ( $bn_sd_fs['name'] ?? '' ) ); ?></span>
							<span class="bn-sd-featured-strip__count">
								<?php
								/* translators: %d: number of members. */
								echo esc_html( sprintf( _n( '%d member', '%d members', $bn_sd_fs_count, 'buddynext' ), $bn_sd_fs_count ) );
								?>
							</span>
						</a>
						<?php
						buddynext_get_template(
							'parts/space-join-action.php',
							array(
								'space'           => $bn_sd_fs,
								'membership'      => $bn_sd_featured_map[ $bn_sd_fs_id ] ?? null,
								'current_user_id' => $current_user_id,
							)
						);
						?>
					</article>
				<?php endforeach; ?>
			</div>
		</section>
		<?php
	endif;
	?>

	<div class="bn-sd-loading" data-bn-loading hidden aria-hidden="true">
		<?php for ( $bn_skel_i = 0; $bn_skel_i < 6; $bn_skel_i++ ) : ?>
			<div class="bn-sd-skeleton" aria-hidden="true">
				<div class="bn-sd-skeleton__cover"></div>
				<div class="bn-sd-skeleton__line"></div>
				<div class="bn-sd-skeleton__line bn-sd-skeleton__line--short"></div>
			</div>
		<?php endfor; ?>
	</div>

	<div class="bn-sd-error" data-bn-error hidden role="alert">
		<p class="bn-sd-error__message"><?php esc_html_e( 'Something went wrong loading spaces.', 'buddynext' ); ?></p>
		<button
			type="button"
			class="bn-btn"
			data-variant="secondary"
			data-size="sm"
			data-wp-on--click="actions.applyFilter"
		><?php esc_html_e( 'Retry', 'buddynext' ); ?></button>
	</div>

	<?php // "Suggested for you" now lives in the right sidebar (a discovery aside, not between the filters and the grid) — see SpacesDirectorySidebarProvider. ?>
	<div class="bn-sd-results" data-bn-sd-results>

	<?php
	// Distinguish "no spaces in the system at all" (cold-start state) from
	// "filter returned zero". The cold-start state pitches the Create CTA
	// instead of a Reset-filters CTA that would no-op.
	$bn_filters_active = ( '' !== $bn_search ) || ( '' !== $bn_cat_slug ) || ( 'mine' === $bn_scope ) || ( 'popular' !== $bn_orderby );
	?>

	<?php
	// Always-present "no results" state so a reactive filter that returns zero can
	// reveal it (the spaces store toggles [data-bn-sd-empty] via setDirectoryUiState).
	// Shown on an SSR filtered-empty load; hidden otherwise. NOT rendered on the
	// "My Spaces" sections view: that view owns its own cold-start below, and the
	// store would otherwise reveal this filter-empty on top of it (double state).
	if ( ! $bn_render_sections ) :
		?>
		<div class="bn-sd-empty" data-bn-sd-empty<?php echo ( empty( $bn_spaces ) && $bn_filters_active ) ? '' : ' style="display:none"'; ?>>
			<?php
			buddynext_get_template(
				'parts/empty-state.php',
				array(
					'icon'  => 'search',
					'title' => __( 'No spaces match', 'buddynext' ),
					'body'  => __( 'Try widening your filters.', 'buddynext' ),
				)
			);
			?>
			<button
				type="button"
				class="bn-btn"
				data-variant="secondary"
				data-size="sm"
				data-wp-on--click="actions.resetFilters"
			><?php esc_html_e( 'Reset filters', 'buddynext' ); ?></button>
		</div>
		<?php
	endif;
	?>

	<?php if ( empty( $bn_spaces ) && ! $bn_filters_active ) : ?>

		<div class="bn-sd-empty bn-sd-empty--coldstart">
			<?php
			buddynext_get_template(
				'parts/empty-state.php',
				array(
					'icon'  => 'home',
					'title' => __( 'No spaces yet', 'buddynext' ),
					'body'  => __( 'Create the first space to start a discussion.', 'buddynext' ),
				)
			);
			?>
			<?php if ( $bn_can_create ) : ?>
				<button
					type="button"
					class="bn-btn"
					data-variant="primary"
					data-size="sm"
					data-wp-on--click="actions.openCreate"
					data-bn-create-space-trigger
				><?php esc_html_e( 'Create a space', 'buddynext' ); ?></button>
			<?php elseif ( '' !== $bn_create_upgrade ) : ?>
				<a class="bn-btn bn-create-space-upgrade" data-variant="primary" data-size="sm" href="<?php echo esc_url( $bn_create_upgrade ); ?>"><?php esc_html_e( 'Upgrade to create a space', 'buddynext' ); ?></a>
			<?php endif; ?>
		</div>

	<?php elseif ( $bn_render_sections ) : ?>

		<?php
		// "My Spaces" → two labelled sections (managed first), each rendered from
		// the shared card part. Each is a separate bounded query (capped); a
		// section over the cap links to its own paginated pretty view.
		$bn_sd_cols      = \BuddyNext\Admin\Settings::dir_columns( 'buddynext_spaces_dir_columns' );
		$bn_sd_cols_attr = 'auto' !== $bn_sd_cols ? ' data-cols="' . esc_attr( $bn_sd_cols ) . '"' : '';
		$bn_spaces_base  = trailingslashit( \BuddyNext\Core\PageRouter::spaces_url() );
		$bn_sections     = array(
			array(
				'title'   => __( 'Spaces you manage', 'buddynext' ),
				'spaces'  => $bn_managed_spaces,
				'total'   => $bn_managed_total,
				'viewall' => $bn_spaces_base . 'mine/managed/',
			),
			array(
				'title'   => __( 'Spaces you have joined', 'buddynext' ),
				'spaces'  => $bn_joined_spaces,
				'total'   => $bn_joined_total,
				'viewall' => $bn_spaces_base . 'mine/joined/',
			),
		);
		foreach ( $bn_sections as $bn_sec ) :
			if ( empty( $bn_sec['spaces'] ) ) {
				continue;
			}
			?>
			<section class="bn-sd-section">
				<header class="bn-sd-section__head">
					<h2 class="bn-sd-section__title">
						<?php echo esc_html( (string) $bn_sec['title'] ); ?>
						<span class="bn-sd-section__count"><?php echo esc_html( number_format_i18n( (int) $bn_sec['total'] ) ); ?></span>
					</h2>
					<?php if ( (int) $bn_sec['total'] > $bn_section_cap ) : ?>
						<a class="bn-sd-section__viewall" href="<?php echo esc_url( (string) $bn_sec['viewall'] ); ?>">
							<?php esc_html_e( 'View all', 'buddynext' ); ?>
							<?php buddynext_icon( 'chevron-right' ); ?>
						</a>
					<?php endif; ?>
				</header>
				<div class="bn-sd-grid" role="list" data-bn-sd-grid<?php echo $bn_sd_cols_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped attribute. ?>>
					<?php
					foreach ( (array) $bn_sec['spaces'] as $space ) {
						buddynext_get_template(
							'parts/space-directory-card.php',
							array(
								'space'           => $space,
								'membership'      => $membership_map[ (int) $space['id'] ] ?? null,
								'current_user_id' => $current_user_id,
								'cat_by_id'       => $bn_cat_by_id,
								'parent_by_id'    => $bn_parent_by_id,
								'subspace_count'  => (int) ( $bn_subspace_counts[ (int) $space['id'] ] ?? 0 ),
							)
						);
					}
					?>
				</div>
			</section>
			<?php
		endforeach;

		// Filtered to a category the member has no space in: say that, not "not in
		// any spaces yet", which is untrue for someone in many other spaces.
		if ( empty( $bn_managed_spaces ) && empty( $bn_joined_spaces ) && '' !== $bn_cat_slug ) :
			$bn_mine_cat_name = (string) ( $bn_cat_by_slug[ $bn_cat_slug ]['name'] ?? $bn_cat_slug );
			?>
			<div class="bn-sd-empty">
				<?php
				buddynext_get_template(
					'parts/empty-state.php',
					array(
						'icon'  => 'search',
						/* translators: %s: space category name. */
						'title' => sprintf( __( 'None of your spaces are in %s', 'buddynext' ), $bn_mine_cat_name ),
						'body'  => __( 'Pick another category, or browse every space in this one.', 'buddynext' ),
					)
				);
				?>
				<div class="bn-sd-empty__actions">
					<a class="bn-btn" data-variant="primary" data-size="sm" href="<?php echo esc_url( add_query_arg( 'bn_cat', $bn_cat_slug, \BuddyNext\Core\PageRouter::spaces_url() ) ); ?>">
						<?php
						/* translators: %s: space category name. */
						echo esc_html( sprintf( __( 'Browse %s', 'buddynext' ), $bn_mine_cat_name ) );
						?>
					</a>
					<a class="bn-btn" data-variant="secondary" data-size="sm" href="<?php echo esc_url( trailingslashit( \BuddyNext\Core\PageRouter::spaces_url() ) . 'mine/' ); ?>"><?php esc_html_e( 'Show all my spaces', 'buddynext' ); ?></a>
				</div>
			</div>
			<?php
			// Zero-space member: neither section rendered (both empty), so show a
			// friendly cold-start instead of a blank "My Spaces" page.
		elseif ( empty( $bn_managed_spaces ) && empty( $bn_joined_spaces ) ) :
			?>
			<div class="bn-sd-empty bn-sd-empty--coldstart">
				<?php
				buddynext_get_template(
					'parts/empty-state.php',
					array(
						'icon'  => 'home',
						'title' => __( 'You are not in any spaces yet', 'buddynext' ),
						'body'  => __( 'Browse the community to find spaces to join, or create your own.', 'buddynext' ),
					)
				);
				?>
				<div class="bn-sd-empty__actions">
					<a class="bn-btn" data-variant="primary" data-size="sm" href="<?php echo esc_url( \BuddyNext\Core\PageRouter::spaces_url() ); ?>"><?php esc_html_e( 'Browse spaces', 'buddynext' ); ?></a>
					<?php if ( $bn_can_create ) : ?>
						<button
							type="button"
							class="bn-btn"
							data-variant="secondary"
							data-size="sm"
							data-wp-on--click="actions.openCreate"
							data-bn-create-space-trigger
						><?php esc_html_e( 'Create a space', 'buddynext' ); ?></button>
					<?php elseif ( '' !== $bn_create_upgrade ) : ?>
						<a class="bn-btn bn-create-space-upgrade" data-variant="secondary" data-size="sm" href="<?php echo esc_url( $bn_create_upgrade ); ?>"><?php esc_html_e( 'Upgrade to create a space', 'buddynext' ); ?></a>
					<?php endif; ?>
				</div>
			</div>
			<?php
		endif;
		?>

	<?php else : ?>

		<?php
		// Owner-configurable desktop column count (Settings > Spaces > Directory columns).
		// 'auto' keeps the responsive auto-fill; 2/3/4 cap the desktop row via [data-cols].
		$bn_sd_cols = \BuddyNext\Admin\Settings::dir_columns( 'buddynext_spaces_dir_columns' );
		?>
		<div class="bn-sd-grid" role="list" data-bn-sd-grid<?php echo 'auto' !== $bn_sd_cols ? ' data-cols="' . esc_attr( $bn_sd_cols ) . '"' : ''; ?>>

			<?php foreach ( $bn_spaces as $space ) : ?>
				<?php
				// Only the "Active" sort surfaces the activity time on the card, in the
				// same "%s ago" wording used elsewhere; other sorts leave the card as is.
				$bn_active_label = '';
				if ( 'active' === $bn_orderby ) {
					$bn_last_active  = (string) ( $space['last_active_at'] ?? '' );
					$bn_active_label = ( '' !== $bn_last_active && '0000-00-00 00:00:00' !== $bn_last_active )
						? sprintf(
							/* translators: %s: human-readable time difference, e.g. "2 hours". */
							__( 'Active %s ago', 'buddynext' ),
							human_time_diff( (int) strtotime( $bn_last_active . ' UTC' ), time() )
						)
						: __( 'No activity yet', 'buddynext' );
				}
				buddynext_get_template(
					'parts/space-directory-card.php',
					array(
						'space'           => $space,
						'membership'      => $membership_map[ (int) $space['id'] ] ?? null,
						'current_user_id' => $current_user_id,
						'cat_by_id'       => $bn_cat_by_id,
						'parent_by_id'    => $bn_parent_by_id,
						'subspace_count'  => (int) ( $bn_subspace_counts[ (int) $space['id'] ] ?? 0 ),
						'active_label'    => $bn_active_label,
					)
				);
				?>
			<?php endforeach; ?>

		</div>

		<?php // Always-present wrapper so a reactive filter can rebuild the pager for the filtered set (the store injects SSR page-links here; deeper pages reload server-side via the indexed OFFSET). ?>
		<div class="bn-sd-pager" data-bn-sd-pager>
			<?php
			buddynext_get_template(
				'parts/pagination.php',
				array(
					'current'    => $bn_paged,
					'total'      => $total_pages,
					'aria_label' => __( 'Spaces directory pages', 'buddynext' ),
				)
			);
			?>
		</div>

	<?php endif; ?>

	</div><!-- /.bn-sd-results -->

	<?php if ( $bn_can_create ) : ?>
		<?php
		// Root spaces the viewer owns — the only spaces they may nest a sub-space
		// under. Empty for most users, so the modal's parent field stays hidden.
		// The modal renders objects (->id/->name), so the hydrated rows are cast.
		$bn_create_parent_spaces = array_map(
			static fn( $s ) => (object) array(
				'id'   => (int) $s['id'],
				'name' => (string) $s['name'],
			),
			$bn_space_service->owned_root_spaces( get_current_user_id() )
		);
		buddynext_get_template(
			'partials/create-space-modal.php',
			array(
				// Every category, hidden ones included; the chips above list only visible ones.
				'categories'    => $bn_space_service->category_choices(),
				'parent_spaces' => $bn_create_parent_spaces,
			)
		);
		?>
	<?php endif; ?>

</div>
<?php
/**
 * Fires after the spaces-directory inner content.
 *
 * @param int $current_user_id Current user ID.
 */
do_action( 'buddynext_spaces_directory_after', $current_user_id );
