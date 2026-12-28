<?php
/**
 * Template: Community Admin Panel
 *
 * Site-wide admin overview for community managers. Shows platform stats,
 * recent signups, pending join requests, open reports, and the activity
 * log. Accessible to users with manage_options or buddynext_community_admin.
 *
 * No context vars required — all data is fetched here.
 *
 * @package BuddyNext
 * @since   1.0.0
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// ── Permission gate ───────────────────────────────────────────────────────────

if ( ! buddynext_can( get_current_user_id(), 'buddynext-moderation/review-queue' ) ) {
	wp_die( esc_html__( 'You do not have permission to access the Community Admin Panel.', 'buddynext' ) );
}

$current_user_id = get_current_user_id();
$bn_admin_user   = get_userdata( $current_user_id );

// ── Active section ────────────────────────────────────────────────────────────

// As the routed hub the active section is the /{slug}/{section}/ path segment,
// exposed as the bn_ca_section query var; the [buddynext_community_admin] shortcode
// embed (which never runs through the hub router) still uses the legacy ?bn_admin=
// param, so fall back to it. Default 'overview' renders at the bare /{slug}/.
$bn_ca_route_section = sanitize_key( (string) get_query_var( 'bn_ca_section', '' ) );
$admin_section       = '' !== $bn_ca_route_section
	? $bn_ca_route_section
	: ( isset( $_GET['bn_admin'] ) ? sanitize_key( wp_unslash( $_GET['bn_admin'] ) ) : 'overview' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
// The sidebar tabs are add_query_arg( 'bn_admin', ..., $admin_base ) links, so
// $admin_base MUST be the URL this panel is actually being viewed at. As the routed
// hub that is buddynext_community_admin_url(); but via the [buddynext_community_admin]
// shortcode the panel lives on whatever page the owner placed it on, so the caller
// passes that page's permalink. Hardcoding the hub slug sent every tab to
// /bn-community-admin/, which 404s when no page exists there.
$admin_base = ( isset( $admin_base ) && '' !== (string) $admin_base ) ? (string) $admin_base : buddynext_community_admin_url();

// ── Members section data (only when that section is active) ────────────────────
// Reuses Admin\Members::list_members() — already paginated (LIMIT/OFFSET), search
// and total-count aware — so the list is big-site safe. Roles come from the
// RoleService community-role layer (bn_community_role user meta).
$bn_ca_members  = null;
$bn_ca_m_page   = 1;
$bn_ca_m_search = '';
// Role changes are admin-only: a WordPress admin, or a member holding the
// community 'admin' role. Moderators can view the panel but not reassign roles.
// Granting the top Admin role stays site-administrator-only (mirrors the REST gate).
// Computed section-independently: the sidebar note (rendered on every section)
// needs the same admin-vs-moderator distinction as the Members role controls.
$bn_ca_roles           = buddynext_service( 'roles' );
$bn_ca_can_assign      = buddynext_can( get_current_user_id(), 'buddynext-community/assign-roles' );
$bn_ca_can_grant_admin = current_user_can( 'manage_options' );
if ( 'members' === $admin_section ) {
	$bn_ca_m_page   = isset( $_GET['mpage'] ) ? max( 1, (int) $_GET['mpage'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$bn_ca_m_search = isset( $_GET['ms'] ) ? sanitize_text_field( wp_unslash( $_GET['ms'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	// All members, or only the suspended or shadow-banned ones (filtered in SQL by list_members()).
	$bn_ca_m_status      = isset( $_GET['mstatus'] ) ? sanitize_key( wp_unslash( $_GET['mstatus'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$bn_ca_m_status      = in_array( $bn_ca_m_status, array( 'suspended', 'shadow_banned' ), true ) ? $bn_ca_m_status : '';
	$bn_ca_admin_members = buddynext_service( 'admin_members' );
	$bn_ca_members       = ( is_object( $bn_ca_admin_members ) && method_exists( $bn_ca_admin_members, 'list_members' ) )
		? $bn_ca_admin_members->list_members(
			array(
				'page'     => $bn_ca_m_page,
				'per_page' => 20,
				'search'   => $bn_ca_m_search,
				'status'   => '' !== $bn_ca_m_status ? $bn_ca_m_status : 'all',
				'orderby'  => 'registered',
				'order'    => 'DESC',
			)
		)
		: array(
			'members' => array(),
			'total'   => 0,
			'pages'   => 1,
		);
	// Which rows can offer a Space ban / lift control: one batch for the page, no per-row query.
	$bn_ca_space_members = buddynext_service( 'space_members' );
	$bn_ca_ban_reach     = $bn_ca_space_members->space_ban_reach( array_column( (array) $bn_ca_members['members'], 'id' ), get_current_user_id() );
	$bn_ca_mod_svc       = buddynext_service( 'moderation' );
	$bn_ca_rest_url      = esc_url_raw( rest_url( 'buddynext/v1' ) );
	$bn_ca_rest_nonce    = wp_create_nonce( 'wp_rest' );
}

// ── Spaces section data (only when that section is active) ────────────────────
// SpaceService::list_spaces_with_total() is LIMIT/OFFSET + COUNT-aware and cached,
// so the management list is big-site safe. is_admin => true surfaces secret and
// archived spaces to a site manager.
$bn_ca_spaces_list = null;
$bn_ca_sp_page     = 1;
$bn_ca_sp_total    = 0;
if ( 'spaces' === $admin_section ) {
	$bn_ca_sp_page = isset( $_GET['mpage'] ) ? max( 1, (int) $_GET['mpage'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$bn_ca_sp_svc  = buddynext_service( 'spaces' );
	if ( is_object( $bn_ca_sp_svc ) && method_exists( $bn_ca_sp_svc, 'list_spaces_with_total' ) ) {
		$bn_ca_sp_res      = $bn_ca_sp_svc->list_spaces_with_total(
			array(
				'page'     => $bn_ca_sp_page,
				'per_page' => 20,
				'is_admin' => true,
				'orderby'  => 'created_at',
				'order'    => 'DESC',
			)
		);
		$bn_ca_spaces_list = (array) ( $bn_ca_sp_res['items'] ?? array() );
		$bn_ca_sp_total    = (int) ( $bn_ca_sp_res['total'] ?? 0 );
	} else {
		$bn_ca_spaces_list = array();
	}
}

// ── Invites section data (only when that section is active) ───────────────────
// InviteService::get_invites()/count_invites() are LIMIT/OFFSET + COUNT-aware.
// The panel lists pending invites read-only; bulk sending stays in wp-admin.
$bn_ca_invites   = null;
$bn_ca_inv_page  = 1;
$bn_ca_inv_total = 0;
if ( 'invites' === $admin_section ) {
	$bn_ca_inv_page = isset( $_GET['mpage'] ) ? max( 1, (int) $_GET['mpage'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$bn_ca_inv_svc  = buddynext_service( 'invite' );
	if ( is_object( $bn_ca_inv_svc ) && method_exists( $bn_ca_inv_svc, 'get_invites' ) ) {
		$bn_ca_invites   = (array) $bn_ca_inv_svc->get_invites( 'pending', $bn_ca_inv_page, 20 );
		$bn_ca_inv_total = (int) $bn_ca_inv_svc->count_invites( 'pending' );
	} else {
		$bn_ca_invites = array();
	}
}

// ── Platform stats (consolidated via AdminHub::overview_stats) ─────────────────

$bn_ca_stats         = \BuddyNext\Admin\AdminHub::overview_stats();
$total_members       = (int) $bn_ca_stats['members_total'];
$new_today           = (int) $bn_ca_stats['members_new_today'];
$active_spaces       = (int) $bn_ca_stats['active_spaces'];
$open_reports        = (int) $bn_ca_stats['open_reports'];
$urgent_reports      = (int) $bn_ca_stats['urgent_reports'];
$posts_today         = (int) $bn_ca_stats['posts_today'];
$posts_pct           = (int) $bn_ca_stats['posts_pct'];
$total_pending_joins = (int) $bn_ca_stats['pending_joins'];

// ── Recent signups (WP-native, registration-ordered) ──────────────────────────

$recent_signups = get_users(
	array(
		'orderby' => 'registered',
		'order'   => 'DESC',
		'number'  => 10,
		'fields'  => array( 'ID', 'display_name', 'user_email', 'user_registered' ),
	)
);

// ── Pending space join requests (cross-space) ─────────────────────────────────

$bn_ca_spaces  = buddynext_service( 'spaces' );
$pending_joins = $bn_ca_spaces->get_pending_join_requests_all( 10 );

// ── Pending moderation appeals (suspension appeals awaiting review) ───────────

$bn_ca_mod             = buddynext_service( 'moderation' );
$pending_appeals       = $bn_ca_mod->get_pending_appeals( 25 );
$total_pending_appeals = $bn_ca_mod->count_pending_appeals();

// Batch-resolve appellant display names, so the review surface shows them in one
// query, never one per row.
$bn_appeal_user_ids = array();
foreach ( $pending_appeals as $bn_ca_ap ) {
	$bn_appeal_user_ids[] = (int) $bn_ca_ap['user_id'];
}
$bn_appeal_names = array();
if ( ! empty( $bn_appeal_user_ids ) ) {
	foreach ( get_users(
		array(
			'include' => array_values( array_unique( $bn_appeal_user_ids ) ),
			'fields'  => array( 'ID', 'display_name' ),
		)
	) as $bn_ca_u ) {
		$bn_appeal_names[ (int) $bn_ca_u->ID ] = (string) $bn_ca_u->display_name;
	}
}

// ── Open reports (cross-space, consolidated per content group) ─────────────────

// Paged on the Moderation section (the only full front-end report queue: the
// wp-admin one is administrator-only). Same ?mpage= param as the other tabs.
$bn_ca_rp_page  = ( 'moderation' === $admin_section && isset( $_GET['mpage'] ) ) ? max( 1, (int) $_GET['mpage'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
$bn_ca_rp_types = array( '' => __( 'All types', 'buddynext' ) ) + \BuddyNext\Core\ObjectLabels::report_type_labels();
$bn_ca_rp_type  = isset( $_GET['rtype'] ) ? sanitize_key( wp_unslash( $_GET['rtype'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
$bn_ca_rp_type  = isset( $bn_ca_rp_types[ $bn_ca_rp_type ] ) ? $bn_ca_rp_type : '';
$bn_ca_rp_sort  = ( isset( $_GET['rsort'] ) && 'reported' === $_GET['rsort'] ) ? 'reported' : 'newest'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
// The queue is for whoever holds "Review the report queue". The panel itself
// opens on space moderation, so a moderator can be here with that row raised to
// Admins only: they get the other tabs, not the reports.
$bn_ca_can_queue = buddynext_can( $current_user_id, 'buddynext-moderation/review-queue' );
if ( ! $bn_ca_can_queue ) {
	$open_reports = 0;
}
$bn_ca_queue    = ! $bn_ca_can_queue ? array(
	'items' => array(),
	'total' => 0,
) : $bn_ca_mod->get_queue(
	array(
		'per_page'    => 20,
		'page'        => $bn_ca_rp_page,
		'object_type' => $bn_ca_rp_type,
		'sort'        => $bn_ca_rp_sort,
		// Batches the offender lookup (post/comment/message author, or the
		// reported user directly) plus their strike count and suspension state
		// in one pass — the row actions below need offender_id for Strike/Suspend.
		'enrich'      => true,
	)
);
$report_rows    = $bn_ca_queue['items'];
$bn_ca_rp_pages = (int) ceil( (int) $bn_ca_queue['total'] / 20 );

// ── Recent actions: the moderation log (site-wide) ─────────────────────────────
// The latest moderator actions, from the same ModerationLogService the space
// Moderation tab, REST /moderation/log and wp-admin Moderation Log read.

$activity_rows = ( new \BuddyNext\Moderation\ModerationLogService() )->get_log( array( 'per_page' => 20 ) )['items'];

// ── Helpers ───────────────────────────────────────────────────────────────────

if ( ! function_exists( 'bn_time_diff' ) ) {
	/**
	 * Human-readable time diff label (e.g. "3h ago").
	 *
	 * @param string $datetime MySQL datetime string.
	 * @return string Localized time diff.
	 */
	function bn_time_diff( string $datetime ): string {
		return \BuddyNext\Core\Dates::relative( $datetime );
	}
}

if ( ! function_exists( 'bn_report_severity' ) ) {
	/**
	 * Return a report severity label from reporter count.
	 *
	 * @param int $count Number of reporters.
	 * @return string Severity label: 'high', 'medium', or 'low'.
	 */
	function bn_report_severity( int $count ): string {
		if ( $count >= 3 ) {
			return 'high';
		} elseif ( $count >= 2 ) {
			return 'medium';
		}
		return 'low';
	}
}

/**
 * Fires before the community-admin inner content.
 */
do_action( 'buddynext_community_admin_before' );
?>

<?php
// Active section tab. Default 'reports' as the most action-oriented stream.
$allowed_sections = array( 'reports', 'mod_appeals', 'appeals', 'strikes', 'actions' );

// The Appeals tab is for the people who can decide an appeal (administrators,
// unless the owner widens it). Everyone else who reaches this panel used to get
// the tab and its Approve / Deny buttons, then a refusal on click.
$bn_ca_can_appeals = \BuddyNext\Moderation\ModerationService::can_resolve_appeals( get_current_user_id() );
if ( ! $bn_ca_can_appeals ) {
	$allowed_sections = array_values( array_diff( $allowed_sections, array( 'mod_appeals' ) ) );
}
if ( ! $bn_ca_can_queue ) {
	$allowed_sections = array_values( array_diff( $allowed_sections, array( 'reports' ) ) );
}
$active_section = isset( $_GET['bn_section'] ) ? sanitize_key( wp_unslash( $_GET['bn_section'] ) ) : 'reports'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
if ( ! in_array( $active_section, $allowed_sections, true ) ) {
	$active_section = $allowed_sections[0];
}

$posts_pct_abs = abs( $posts_pct );
?>

<div class="bn-ca" data-wp-interactive="buddynext/spaces">

	<!-- Admin subheader -->
	<div class="bn-ca-subheader" role="banner">
		<h1 class="bn-ca-subheader__title">
			<?php buddynext_icon( 'shield' ); ?>
			<?php esc_html_e( 'Community Admin Panel', 'buddynext' ); ?>
		</h1>
		<span class="bn-ca-subheader__role"><?php esc_html_e( 'Community Manager', 'buddynext' ); ?></span>
		<span class="bn-ca-subheader__site">
			<?php
			printf(
				/* translators: %s: site name. */
				esc_html__( 'Managing: %s community', 'buddynext' ),
				esc_html( buddynext_site_name() )
			);
			?>
		</span>
		<div class="bn-ca-subheader__actions">
			<?php // Community Admin is an all-front-end surface — no link back to wp-admin. ?>
			<a href="<?php echo esc_url( home_url( '/' ) ); ?>" class="bn-ca-subheader__link" data-emphasis="primary">
				<?php buddynext_icon( 'chevron-left' ); ?>
				<?php esc_html_e( 'Back to community', 'buddynext' ); ?>
			</a>
		</div>
	</div>

	<div class="bn-ca-wrap">

		<!-- Sidebar -->
		<aside class="bn-ca-sidebar" aria-label="<?php esc_attr_e( 'Admin navigation', 'buddynext' ); ?>">
			<div class="bn-ca-sidebar__card">
				<div class="bn-ca-sidebar__heading"><?php esc_html_e( 'Admin', 'buddynext' ); ?></div>

				<?php
				$nav_items = array(
					'overview'   => array(
						'icon'  => 'bar-chart',
						'label' => __( 'Overview', 'buddynext' ),
					),
					'members'    => array(
						'icon'  => 'users',
						'label' => __( 'Members', 'buddynext' ),
					),
					'spaces'     => array(
						'icon'  => 'home',
						'label' => __( 'Spaces', 'buddynext' ),
					),
					'moderation' => array(
						'icon'  => 'shield',
						'label' => __( 'Moderation', 'buddynext' ),
						'badge' => $open_reports,
					),
					'reports'    => array(
						'icon'  => 'copy',
						'label' => __( 'Reports', 'buddynext' ),
					),
					'invites'    => array(
						'icon'  => 'mail',
						'label' => __( 'Email invites', 'buddynext' ),
					),
					'settings'   => array(
						'icon'  => 'settings',
						'label' => __( 'Settings', 'buddynext' ),
					),
				);
				// On the routed hub the tabs are clean /{slug}/{section}/ paths; via
				// the [buddynext_community_admin] shortcode embed (an arbitrary host
				// page) they stay ?bn_admin= links, since sub-paths of an arbitrary
				// page would not resolve to a route.
				$bn_ca_routed = ( 'community_admin' === (string) get_query_var( 'bn_hub' ) );
				foreach ( $nav_items as $key => $item ) :
					$is_active = ( $admin_section === $key );
					if ( 'reports' === $key ) {
						// This panel has no distinct in-page "reports" section — every
						// $admin_section value that is not members/spaces/settings/invites
						// falls through to the same overview dashboard, so this link used
						// to loop back to the very capped 5-row card it was meant to escape
						// (card 10331285055 follow-up: "View all" on a >5-report queue went
						// nowhere). wp-admin's Moderation > Reports tab is the real full,
						// paginated, filterable list — reuse it instead of building a second
						// one here. Only for someone who can open wp-admin: a community
						// moderator without that access got a 403, so they go to the Open
						// reports card on this page instead (same condition as its "View all").
						$tab_href = current_user_can( 'manage_options' )
							? \BuddyNext\Admin\AdminHub::tab_url( 'moderation', 'reports' )
							: $admin_base . '#bn-ca-reports-title';
					} else {
						$tab_href = $bn_ca_routed
							? ( 'overview' === $key ? $admin_base : trailingslashit( $admin_base . $key ) )
							: add_query_arg( 'bn_admin', $key, $admin_base );
					}
					?>
					<a
						href="<?php echo esc_url( $tab_href ); ?>"
						class="bn-ca-nav-item"
						<?php echo $is_active ? 'aria-current="page"' : ''; ?>
					>
						<span class="bn-ca-nav-item__icon" aria-hidden="true"><?php buddynext_icon( $item['icon'] ); ?></span>
						<?php echo esc_html( $item['label'] ); ?>
						<?php if ( ! empty( $item['badge'] ) && (int) $item['badge'] > 0 ) : ?>
							<span class="bn-ca-nav-item__badge"<?php echo 'moderation' === $key ? ' data-bn-open-reports' : ''; ?>><?php echo esc_html( number_format_i18n( (int) $item['badge'] ) ); ?></span>
						<?php endif; ?>
					</a>
				<?php endforeach; ?>

				<?php // All-front-end surface — no "WordPress admin" link out to the backend. ?>

				<p class="bn-ca-sidebar__note">
					<?php
					// The panel is a community-WIDE manager view: it is reachable only by
					// site owners (manage_options) and community-role moderators/admins,
					// who moderate the whole community — not per-space. So the note states
					// what the viewer can actually do here, which is what a moderator most
					// needs to know: role + community-policy controls are owner-only.
					echo esc_html(
						$bn_ca_can_assign
							? __( 'You manage the whole community, including member roles and settings.', 'buddynext' )
							: __( 'You can moderate the whole community. Member roles and community settings are owner-only.', 'buddynext' )
					);
					?>
				</p>
			</div>
		</aside>

		<!-- Main content -->
		<div class="bn-ca-main">

		<?php
		// Section body router. The Members section renders its own list; every
		// other section still shows the Overview dashboard (their dedicated bodies
		// are separate follow-up work). Kept as one if/else so the large Overview
		// markup below is untouched.
		if ( 'members' === $admin_section && is_array( $bn_ca_members ) ) :
			$bn_ca_sec_url = $bn_ca_routed ? trailingslashit( $admin_base . 'members' ) : $admin_base;
			?>
			<section class="bn-ca-card" aria-labelledby="bn-ca-members-title" data-wp-interactive="buddynext/community-admin">
				<header class="bn-ca-card__head">
					<span id="bn-ca-members-title" class="bn-ca-card__title">
						<?php buddynext_icon( 'users' ); ?>
						<?php esc_html_e( 'Members', 'buddynext' ); ?>
						<span class="bn-ca-card__count"><?php echo esc_html( number_format_i18n( (int) $bn_ca_members['total'] ) ); ?></span>
					</span>
				</header>

				<form class="bn-ca-members-search" method="get" action="<?php echo esc_url( $bn_ca_sec_url ); ?>" role="search">
					<?php if ( ! $bn_ca_routed ) : ?>
						<input type="hidden" name="bn_admin" value="members" />
					<?php endif; ?>
					<input
						type="search"
						name="ms"
						class="bn-input"
						value="<?php echo esc_attr( $bn_ca_m_search ); ?>"
						placeholder="<?php esc_attr_e( 'Search members by name, username or email…', 'buddynext' ); ?>"
						aria-label="<?php esc_attr_e( 'Search members', 'buddynext' ); ?>"
					/>
					<select name="mstatus" class="bn-input bn-ca-members-status" aria-label="<?php esc_attr_e( 'Show members', 'buddynext' ); ?>">
						<option value="" <?php selected( $bn_ca_m_status, '' ); ?>><?php esc_html_e( 'All members', 'buddynext' ); ?></option>
						<option value="suspended" <?php selected( $bn_ca_m_status, 'suspended' ); ?>><?php esc_html_e( 'Suspended', 'buddynext' ); ?></option>
						<option value="shadow_banned" <?php selected( $bn_ca_m_status, 'shadow_banned' ); ?>><?php esc_html_e( 'Shadow-banned', 'buddynext' ); ?></option>
					</select>
					<button type="submit" class="bn-btn" data-variant="secondary" data-size="sm"><?php esc_html_e( 'Search', 'buddynext' ); ?></button>
				</form>

				<div class="bn-ca-card__body">
					<?php if ( empty( $bn_ca_members['members'] ) ) : ?>
						<p class="bn-ca-card__empty">
							<?php
							if ( 'suspended' === $bn_ca_m_status && '' === $bn_ca_m_search ) {
								esc_html_e( 'No members are suspended right now.', 'buddynext' );
							} elseif ( 'shadow_banned' === $bn_ca_m_status && '' === $bn_ca_m_search ) {
								esc_html_e( 'No members are shadow-banned right now.', 'buddynext' );
							} else {
								esc_html_e( 'No members match your search.', 'buddynext' );
							}
							?>
						</p>
					<?php else : ?>
						<?php
						foreach ( $bn_ca_members['members'] as $bn_ca_m ) :
							// list_members() returns associative arrays, not WP_User objects.
							$bn_ca_m_name = '' !== (string) ( $bn_ca_m['display'] ?? '' ) ? (string) $bn_ca_m['display'] : (string) ( $bn_ca_m['login'] ?? '' );
							$bn_ca_m_id   = (int) ( $bn_ca_m['id'] ?? 0 );
							$bn_ca_m_role = ( is_object( $bn_ca_roles ) && method_exists( $bn_ca_roles, 'get_role' ) ) ? $bn_ca_roles->get_role( $bn_ca_m_id ) : 'member';
							$bn_ca_m_init = strtoupper( mb_substr( $bn_ca_m_name, 0, 1 ) );
							$bn_ca_m_reg  = buddynext_date_local( (string) ( $bn_ca_m['registered'] ?? '' ) );
							// Moderator controls, each shown only where the server would allow it.
							$bn_ca_m_susp  = ! empty( $bn_ca_m['suspended'] );
							$bn_ca_m_lift  = $bn_ca_m_susp && $bn_ca_mod_svc->can_lift_suspension( $current_user_id, $bn_ca_m_id, (int) ( $bn_ca_m['suspended_by'] ?? 0 ) );
							$bn_ca_m_hid   = ! empty( $bn_ca_m['shadow_banned'] );
							$bn_ca_m_unhid = $bn_ca_m_hid && $bn_ca_mod_svc->can_lift_shadow_ban( $current_user_id, $bn_ca_m_id );
							$bn_ca_m_hide  = ! $bn_ca_m_hid && null === $bn_ca_mod_svc->shadow_ban_refusal( $bn_ca_m_id, $current_user_id );
							$bn_ca_m_siteb = $bn_ca_space_members->site_ban_allowed( $current_user_id, $bn_ca_m_id );
							$bn_ca_m_ban   = $bn_ca_m_siteb && in_array( $bn_ca_m_id, $bn_ca_ban_reach['member'], true );
							$bn_ca_m_unban = $bn_ca_m_siteb && in_array( $bn_ca_m_id, $bn_ca_ban_reach['banned'], true );
							?>
							<div class="bn-ca-row bn-ca-member-row" data-bn-member-row="<?php echo esc_attr( (string) $bn_ca_m_id ); ?>">
								<span class="bn-avatar" data-size="sm" aria-hidden="true"><?php echo esc_html( $bn_ca_m_init ); ?></span>
								<div class="bn-ca-row__body">
									<span class="bn-ca-row__title">
										<a href="<?php echo esc_url( \BuddyNext\Core\PageRouter::profile_url( $bn_ca_m_id ) ); ?>"><?php echo esc_html( $bn_ca_m_name ); ?></a>
										<?php if ( $bn_ca_m_susp ) : ?>
											<span class="bn-badge" data-tone="warn"><?php esc_html_e( 'Suspended', 'buddynext' ); ?></span>
										<?php endif; ?>
										<?php if ( $bn_ca_m_hid ) : ?>
											<span class="bn-badge" data-tone="warn"><?php esc_html_e( 'Shadow-banned', 'buddynext' ); ?></span>
										<?php endif; ?>
									</span>
									<span class="bn-ca-row__sub">
										<?php
										printf(
											/* translators: 1: username, 2: registration date. */
											esc_html__( '@%1$s · joined %2$s', 'buddynext' ),
											esc_html( (string) ( $bn_ca_m['handle'] ?? ( $bn_ca_m['login'] ?? '' ) ) ),
											esc_html( $bn_ca_m_reg )
										);
										?>
									</span>
								</div>
								<div class="bn-ca-row__actions">
									<?php if ( $bn_ca_m_lift || $bn_ca_m_hide || $bn_ca_m_unhid || $bn_ca_m_ban || $bn_ca_m_unban ) : ?>
										<span
											class="bn-ca-member-row__mod"
											data-wp-interactive="buddynext/moderation"
											data-wp-context="
											<?php
											echo esc_attr(
												(string) wp_json_encode(
													array(
														'userId' => $bn_ca_m_id,
														'name' => $bn_ca_m_name,
														'restUrl' => $bn_ca_rest_url,
														'restNonce' => $bn_ca_rest_nonce,
													)
												)
											);
											?>
																"
										>
											<?php if ( $bn_ca_m_lift ) : ?>
												<button type="button" class="bn-btn" data-variant="secondary" data-size="sm" data-wp-on--click="actions.unsuspendUser"><?php esc_html_e( 'Unsuspend', 'buddynext' ); ?></button>
											<?php endif; ?>
											<?php if ( $bn_ca_m_unhid ) : ?>
												<button type="button" class="bn-btn" data-variant="secondary" data-size="sm" data-wp-on--click="actions.liftShadowBan"><?php esc_html_e( 'Lift shadow ban', 'buddynext' ); ?></button>
											<?php elseif ( $bn_ca_m_hide ) : ?>
												<button type="button" class="bn-btn" data-variant="secondary" data-size="sm" data-wp-on--click="actions.shadowBan"><?php esc_html_e( 'Shadow-ban', 'buddynext' ); ?></button>
											<?php endif; ?>
											<?php if ( $bn_ca_m_ban ) : ?>
												<button type="button" class="bn-btn" data-variant="secondary" data-size="sm" data-wp-on--click="actions.banFromSpace"><?php esc_html_e( 'Ban from a Space', 'buddynext' ); ?></button>
											<?php endif; ?>
											<?php if ( $bn_ca_m_unban ) : ?>
												<button type="button" class="bn-btn" data-variant="secondary" data-size="sm" data-wp-on--click="actions.unbanFromSpace"><?php esc_html_e( 'Lift a Space ban', 'buddynext' ); ?></button>
											<?php endif; ?>
										</span>
									<?php endif; ?>
									<?php
									// Role managers get a live <select> (POSTs to the role endpoint via the
									// buddynext/community-admin store); everyone else sees a read-only badge.
									// The viewer's own row is never editable — no self-demotion lockout.
									$bn_ca_editable = $bn_ca_can_assign && get_current_user_id() !== $bn_ca_m_id;
									if ( $bn_ca_editable ) :
										$bn_ca_ctx_json = (string) wp_json_encode(
											array(
												'userId' => $bn_ca_m_id,
												'role'   => $bn_ca_m_role,
											)
										);
										?>
										<select
											class="bn-input bn-ca-role-select"
											aria-label="<?php echo esc_attr( sprintf( /* translators: %s: member name. */ __( 'Community role for %s', 'buddynext' ), $bn_ca_m_name ) ); ?>"
											data-wp-context='<?php echo esc_attr( $bn_ca_ctx_json ); ?>'
											data-wp-on--change="actions.setRole"
										>
											<option value="member" <?php selected( $bn_ca_m_role, 'member' ); ?>><?php esc_html_e( 'Member', 'buddynext' ); ?></option>
											<option value="moderator" <?php selected( $bn_ca_m_role, 'moderator' ); ?>><?php esc_html_e( 'Moderator', 'buddynext' ); ?></option>
											<?php if ( $bn_ca_can_grant_admin || 'admin' === $bn_ca_m_role ) : ?>
												<option value="admin" <?php selected( $bn_ca_m_role, 'admin' ); ?>><?php esc_html_e( 'Admin', 'buddynext' ); ?></option>
											<?php endif; ?>
										</select>
									<?php elseif ( 'admin' === $bn_ca_m_role ) : ?>
										<span class="bn-badge" data-tone="accent"><?php esc_html_e( 'Admin', 'buddynext' ); ?></span>
									<?php elseif ( 'moderator' === $bn_ca_m_role ) : ?>
										<span class="bn-badge" data-tone="info"><?php esc_html_e( 'Moderator', 'buddynext' ); ?></span>
									<?php endif; ?>
								</div>
							</div>
						<?php endforeach; ?>
					<?php endif; ?>
				</div>

				<?php if ( (int) $bn_ca_members['pages'] > 1 ) : ?>
					<nav class="bn-pagination bn-ca-pagination" aria-label="<?php esc_attr_e( 'Members pages', 'buddynext' ); ?>">
						<?php
						$bn_ca_pg_args = array();
						if ( '' !== $bn_ca_m_search ) {
							$bn_ca_pg_args['ms'] = $bn_ca_m_search;
						}
						if ( '' !== $bn_ca_m_status ) {
							$bn_ca_pg_args['mstatus'] = $bn_ca_m_status;
						}
						if ( ! $bn_ca_routed ) {
							$bn_ca_pg_args['bn_admin'] = 'members';
						}
						if ( $bn_ca_m_page > 1 ) :
							$bn_ca_prev = add_query_arg( array_merge( $bn_ca_pg_args, array( 'mpage' => $bn_ca_m_page - 1 ) ), $bn_ca_sec_url );
							?>
							<a class="bn-btn" data-variant="secondary" data-size="sm" href="<?php echo esc_url( $bn_ca_prev ); ?>"><?php esc_html_e( 'Previous', 'buddynext' ); ?></a>
						<?php endif; ?>
						<span class="bn-ca-pagination__status">
							<?php
							printf(
								/* translators: 1: current page number, 2: total number of pages. */
								esc_html__( 'Page %1$s of %2$s', 'buddynext' ),
								esc_html( number_format_i18n( $bn_ca_m_page ) ),
								esc_html( number_format_i18n( (int) $bn_ca_members['pages'] ) )
							);
							?>
						</span>
						<?php if ( $bn_ca_m_page < (int) $bn_ca_members['pages'] ) : ?>
							<?php $bn_ca_next = add_query_arg( array_merge( $bn_ca_pg_args, array( 'mpage' => $bn_ca_m_page + 1 ) ), $bn_ca_sec_url ); ?>
							<a class="bn-btn" data-variant="secondary" data-size="sm" href="<?php echo esc_url( $bn_ca_next ); ?>"><?php esc_html_e( 'Next', 'buddynext' ); ?></a>
						<?php endif; ?>
					</nav>
				<?php endif; ?>
			</section>

		<?php elseif ( 'spaces' === $admin_section ) : ?>

			<section class="bn-ca-card" aria-labelledby="bn-ca-spaces-title">
				<header class="bn-ca-card__head">
					<span id="bn-ca-spaces-title" class="bn-ca-card__title">
						<?php buddynext_icon( 'home' ); ?>
						<?php esc_html_e( 'Spaces', 'buddynext' ); ?>
						<span class="bn-ca-card__count"><?php echo esc_html( number_format_i18n( (int) $bn_ca_sp_total ) ); ?></span>
					</span>
				</header>
				<div class="bn-ca-card__body">
					<?php if ( empty( $bn_ca_spaces_list ) ) : ?>
						<p class="bn-ca-card__empty"><?php esc_html_e( 'No spaces yet.', 'buddynext' ); ?></p>
					<?php else : ?>
						<?php
						foreach ( $bn_ca_spaces_list as $bn_ca_sp ) :
							$bn_sp_id    = (int) ( $bn_ca_sp['id'] ?? 0 );
							$bn_sp_name  = (string) ( $bn_ca_sp['name'] ?? '' );
							$bn_sp_type  = (string) ( $bn_ca_sp['type'] ?? 'open' );
							$bn_sp_count = (int) ( $bn_ca_sp['member_count'] ?? 0 );
							$bn_sp_init  = \BuddyNext\Profile\AvatarService::initials_for( $bn_sp_name );
							$bn_sp_admin = trailingslashit( \BuddyNext\Core\PageRouter::space_url( $bn_sp_id ) ) . 'admin/';
							$bn_sp_tone  = 'private' === $bn_sp_type ? 'info' : ( 'secret' === $bn_sp_type ? 'amber' : '' );
							?>
							<div class="bn-ca-row">
								<span class="bn-avatar" data-size="sm" aria-hidden="true"><?php echo esc_html( $bn_sp_init ); ?></span>
								<div class="bn-ca-row__body">
									<span class="bn-ca-row__title"><a href="<?php echo esc_url( $bn_sp_admin ); ?>"><?php echo esc_html( $bn_sp_name ); ?></a></span>
									<span class="bn-ca-row__sub">
										<?php
										printf(
											/* translators: %s: formatted member count. */
											esc_html( _n( '%s member', '%s members', $bn_sp_count, 'buddynext' ) ),
											esc_html( number_format_i18n( $bn_sp_count ) )
										);
										?>
									</span>
								</div>
								<div class="bn-ca-row__actions">
									<?php if ( '' !== $bn_sp_tone ) : ?>
										<span class="bn-badge" data-tone="<?php echo esc_attr( $bn_sp_tone ); ?>"><?php echo esc_html( \BuddyNext\Spaces\SpaceService::type_label( $bn_sp_type ) ); ?></span>
									<?php endif; ?>
								</div>
							</div>
						<?php endforeach; ?>
					<?php endif; ?>
				</div>
				<?php
				$bn_ca_sp_pages = (int) ceil( (int) $bn_ca_sp_total / 20 );
				if ( $bn_ca_sp_pages > 1 ) :
					$bn_ca_sp_base = $bn_ca_routed ? trailingslashit( $admin_base . 'spaces' ) : add_query_arg( 'bn_admin', 'spaces', $admin_base );
					?>
					<nav class="bn-pagination bn-ca-pagination" aria-label="<?php esc_attr_e( 'Spaces pages', 'buddynext' ); ?>">
						<?php if ( $bn_ca_sp_page > 1 ) : ?>
							<a class="bn-btn" data-variant="secondary" data-size="sm" href="<?php echo esc_url( add_query_arg( 'mpage', $bn_ca_sp_page - 1, $bn_ca_sp_base ) ); ?>"><?php esc_html_e( 'Previous', 'buddynext' ); ?></a>
						<?php endif; ?>
						<span class="bn-ca-pagination__status">
							<?php
							printf(
								/* translators: 1: current page number, 2: total number of pages. */
								esc_html__( 'Page %1$s of %2$s', 'buddynext' ),
								esc_html( number_format_i18n( $bn_ca_sp_page ) ),
								esc_html( number_format_i18n( $bn_ca_sp_pages ) )
							);
							?>
						</span>
						<?php if ( $bn_ca_sp_page < $bn_ca_sp_pages ) : ?>
							<a class="bn-btn" data-variant="secondary" data-size="sm" href="<?php echo esc_url( add_query_arg( 'mpage', $bn_ca_sp_page + 1, $bn_ca_sp_base ) ); ?>"><?php esc_html_e( 'Next', 'buddynext' ); ?></a>
						<?php endif; ?>
					</nav>
				<?php endif; ?>
			</section>

		<?php elseif ( 'settings' === $admin_section ) : ?>

			<section class="bn-ca-card" aria-labelledby="bn-ca-settings-title">
				<header class="bn-ca-card__head">
					<span id="bn-ca-settings-title" class="bn-ca-card__title">
						<?php buddynext_icon( 'settings' ); ?>
						<?php esc_html_e( 'Community settings', 'buddynext' ); ?>
					</span>
				</header>
				<div class="bn-ca-card__body">
					<?php if ( current_user_can( 'manage_options' ) ) : ?>
						<?php
						// Community-wide policy is a site-owner boundary (manage_options),
						// so this section links out to the wp-admin tabs that own it rather
						// than duplicating a write path on the panel. tab_url() resolves the
						// canonical tab placement (never hardcode admin.php?page=… strings).
						$bn_ca_settings_links = array(
							array(
								'icon'  => 'shield',
								'label' => __( 'Moderation & policy', 'buddynext' ),
								'sub'   => __( 'Auto-hide thresholds, strikes, banned words and rate limits.', 'buddynext' ),
								'url'   => \BuddyNext\Admin\AdminHub::tab_url( 'settings', 'moderation' ),
							),
							array(
								'icon'  => 'users',
								'label' => __( 'Roles & capabilities', 'buddynext' ),
								'sub'   => __( 'Set the minimum role required for each community action.', 'buddynext' ),
								'url'   => \BuddyNext\Admin\AdminHub::tab_url( 'settings', 'roles' ),
							),
							array(
								'icon'  => 'mail',
								'label' => __( 'Bulk email invites (CSV)', 'buddynext' ),
								'sub'   => __( 'Import a CSV of email addresses to invite in bulk.', 'buddynext' ),
								'url'   => \BuddyNext\Admin\AdminHub::tab_url( 'members', 'invites' ),
							),
						);
						foreach ( $bn_ca_settings_links as $bn_ca_sl ) :
							?>
							<a class="bn-ca-row" href="<?php echo esc_url( $bn_ca_sl['url'] ); ?>">
								<span class="bn-avatar" data-size="sm" aria-hidden="true"><?php buddynext_icon( $bn_ca_sl['icon'] ); ?></span>
								<div class="bn-ca-row__body">
									<span class="bn-ca-row__title"><?php echo esc_html( $bn_ca_sl['label'] ); ?></span>
									<span class="bn-ca-row__sub"><?php echo esc_html( $bn_ca_sl['sub'] ); ?></span>
								</div>
								<div class="bn-ca-row__actions"><?php buddynext_icon( 'chevron-right' ); ?></div>
							</a>
						<?php endforeach; ?>
					<?php else : ?>
						<p class="bn-ca-card__empty"><?php esc_html_e( 'Community settings are managed by the site administrator.', 'buddynext' ); ?></p>
					<?php endif; ?>
				</div>
			</section>

		<?php elseif ( 'invites' === $admin_section ) : ?>

			<section class="bn-ca-card" aria-labelledby="bn-ca-invites-title">
				<header class="bn-ca-card__head">
					<span id="bn-ca-invites-title" class="bn-ca-card__title">
						<?php buddynext_icon( 'mail' ); ?>
						<?php esc_html_e( 'Pending email invites', 'buddynext' ); ?>
						<span class="bn-ca-card__count"><?php echo esc_html( number_format_i18n( (int) $bn_ca_inv_total ) ); ?></span>
					</span>
					<?php if ( current_user_can( 'manage_options' ) ) : ?>
						<a class="bn-ca-card__link" href="<?php echo esc_url( \BuddyNext\Admin\AdminHub::tab_url( 'members', 'invites' ) ); ?>"><?php esc_html_e( 'Import CSV', 'buddynext' ); ?></a>
					<?php endif; ?>
				</header>

				<?php
				$bn_ca_inv_status = isset( $_GET['bn_invite'] ) ? sanitize_key( wp_unslash( $_GET['bn_invite'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				if ( '' !== $bn_ca_inv_status ) :
					$bn_ca_inv_msgs  = array(
						'sent'            => __( 'Invite sent.', 'buddynext' ),
						'already_invited' => __( 'Already invited: that email has a pending invite, so no new email was sent.', 'buddynext' ),
						'existing_member' => __( 'That email already belongs to a member, so no invite was sent.', 'buddynext' ),
						'mail_failed'     => __( 'The invite was saved but the email could not be sent.', 'buddynext' ),
						'failed'          => __( 'Could not create the invite. Try again.', 'buddynext' ),
						'invalid'         => __( 'Enter a valid email address.', 'buddynext' ),
						'error'           => __( 'Enter a valid email address.', 'buddynext' ),
					);
					$bn_ca_inv_tones = array(
						'sent'            => 'success',
						'already_invited' => 'info',
						'existing_member' => 'info',
					);
					$bn_ca_inv_tone  = $bn_ca_inv_tones[ $bn_ca_inv_status ] ?? 'danger';
					?>
					<div class="bn-ca-notice" data-tone="<?php echo esc_attr( $bn_ca_inv_tone ); ?>" role="status">
						<?php echo esc_html( $bn_ca_inv_msgs[ $bn_ca_inv_status ] ?? '' ); ?>
					</div>
				<?php endif; ?>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bn-ca-invite-form">
					<input type="hidden" name="action" value="bn_ca_send_invite">
					<?php wp_nonce_field( 'bn_ca_send_invite' ); ?>
					<input type="email" name="invite_email" class="bn-input" required placeholder="<?php esc_attr_e( 'name@example.com', 'buddynext' ); ?>" aria-label="<?php esc_attr_e( 'Email address to invite', 'buddynext' ); ?>" />
					<input type="text" name="invite_first_name" class="bn-input" placeholder="<?php esc_attr_e( 'First name (optional)', 'buddynext' ); ?>" aria-label="<?php esc_attr_e( 'First name', 'buddynext' ); ?>" />
					<button type="submit" class="bn-btn" data-variant="primary"><?php esc_html_e( 'Send invite', 'buddynext' ); ?></button>
				</form>

				<div class="bn-ca-card__body">
					<?php if ( empty( $bn_ca_invites ) ) : ?>
						<p class="bn-ca-card__empty"><?php esc_html_e( 'No pending invites.', 'buddynext' ); ?></p>
					<?php else : ?>
						<?php
						foreach ( $bn_ca_invites as $bn_ca_inv ) :
							$bn_inv_email = (string) ( $bn_ca_inv['email'] ?? '' );
							$bn_inv_exp   = (string) ( $bn_ca_inv['expires_at'] ?? '' );
							$bn_inv_init  = '' !== $bn_inv_email ? strtoupper( mb_substr( $bn_inv_email, 0, 1 ) ) : '?';
							?>
							<div class="bn-ca-row">
								<span class="bn-avatar" data-size="sm" aria-hidden="true"><?php echo esc_html( $bn_inv_init ); ?></span>
								<div class="bn-ca-row__body">
									<span class="bn-ca-row__title"><?php echo esc_html( $bn_inv_email ); ?></span>
									<span class="bn-ca-row__sub">
										<?php
										if ( '' !== $bn_inv_exp ) {
											printf(
												/* translators: %s: formatted expiry date. */
												esc_html__( 'Expires %s', 'buddynext' ),
												esc_html( buddynext_date_local( (string) $bn_inv_exp ) )
											);
										}
										?>
									</span>
								</div>
								<div class="bn-ca-row__actions">
									<span class="bn-badge" data-tone="info"><?php esc_html_e( 'Pending', 'buddynext' ); ?></span>
								</div>
							</div>
						<?php endforeach; ?>
					<?php endif; ?>
				</div>
				<?php
				$bn_ca_inv_pages = (int) ceil( (int) $bn_ca_inv_total / 20 );
				if ( $bn_ca_inv_pages > 1 ) :
					$bn_ca_inv_base = $bn_ca_routed ? trailingslashit( $admin_base . 'invites' ) : add_query_arg( 'bn_admin', 'invites', $admin_base );
					?>
					<nav class="bn-pagination bn-ca-pagination" aria-label="<?php esc_attr_e( 'Invite pages', 'buddynext' ); ?>">
						<?php if ( $bn_ca_inv_page > 1 ) : ?>
							<a class="bn-btn" data-variant="secondary" data-size="sm" href="<?php echo esc_url( add_query_arg( 'mpage', $bn_ca_inv_page - 1, $bn_ca_inv_base ) ); ?>"><?php esc_html_e( 'Previous', 'buddynext' ); ?></a>
						<?php endif; ?>
						<span class="bn-ca-pagination__status">
							<?php
							printf(
								/* translators: 1: current page number, 2: total number of pages. */
								esc_html__( 'Page %1$s of %2$s', 'buddynext' ),
								esc_html( number_format_i18n( $bn_ca_inv_page ) ),
								esc_html( number_format_i18n( $bn_ca_inv_pages ) )
							);
							?>
						</span>
						<?php if ( $bn_ca_inv_page < $bn_ca_inv_pages ) : ?>
							<a class="bn-btn" data-variant="secondary" data-size="sm" href="<?php echo esc_url( add_query_arg( 'mpage', $bn_ca_inv_page + 1, $bn_ca_inv_base ) ); ?>"><?php esc_html_e( 'Next', 'buddynext' ); ?></a>
						<?php endif; ?>
					</nav>
				<?php endif; ?>
			</section>

		<?php else : ?>

			<?php // The Moderation tab is queue-focused; the stats dashboard belongs to Overview. Both share the reports/appeals queue markup below. ?>
			<?php if ( 'moderation' !== $admin_section ) : ?>
			<!-- Stats grid — .bn-stat-grid primitive -->
			<div class="bn-stat-grid" role="list" aria-label="<?php esc_attr_e( 'Community metrics', 'buddynext' ); ?>">

				<div class="bn-stat" role="listitem">
					<div class="bn-stat__label"><?php esc_html_e( 'Members', 'buddynext' ); ?></div>
					<div class="bn-stat__value"><?php echo esc_html( number_format_i18n( $total_members ) ); ?></div>
					<div class="bn-stat__delta" data-trend="<?php echo $new_today > 0 ? 'up' : 'flat'; ?>">
						<?php
						if ( $new_today > 0 ) {
							buddynext_icon( 'arrow-up' );
						}
						?>
						<span>
							<?php
							printf(
								/* translators: %s: number of new members today (already i18n-formatted). */
								esc_html__( '%s new today', 'buddynext' ),
								esc_html( number_format_i18n( $new_today ) )
							);
							?>
						</span>
					</div>
				</div>

				<div class="bn-stat" role="listitem">
					<div class="bn-stat__label"><?php esc_html_e( 'Active spaces', 'buddynext' ); ?></div>
					<div class="bn-stat__value"><?php echo esc_html( number_format_i18n( $active_spaces ) ); ?></div>
					<div class="bn-stat__delta" data-trend="flat"><?php esc_html_e( 'across the community', 'buddynext' ); ?></div>
				</div>

				<div class="bn-stat" role="listitem">
					<div class="bn-stat__label"><?php esc_html_e( 'Open reports', 'buddynext' ); ?></div>
					<div class="bn-stat__value"><?php echo esc_html( number_format_i18n( $open_reports ) ); ?></div>
					<div class="bn-stat__delta" data-trend="<?php echo $urgent_reports > 0 ? 'down' : 'flat'; ?>">
						<span class="bn-ca-status-dot" data-severity="<?php echo $urgent_reports > 0 ? 'high' : 'low'; ?>" aria-hidden="true"></span>
						<span>
							<?php
							printf(
								/* translators: %s: number of urgent reports. */
								esc_html__( '%s urgent', 'buddynext' ),
								esc_html( number_format_i18n( $urgent_reports ) )
							);
							?>
						</span>
					</div>
				</div>

				<div class="bn-stat" role="listitem">
					<div class="bn-stat__label"><?php esc_html_e( 'Posts today', 'buddynext' ); ?></div>
					<div class="bn-stat__value"><?php echo esc_html( number_format_i18n( $posts_today ) ); ?></div>
					<div class="bn-stat__delta" data-trend="<?php echo 0 === (int) $posts_pct ? 'flat' : ( $posts_pct > 0 ? 'up' : 'down' ); ?>">
						<?php
						if ( $posts_pct > 0 ) {
							buddynext_icon( 'arrow-up' );
						} elseif ( $posts_pct < 0 ) {
							buddynext_icon( 'arrow-down' );
						}
						?>
						<span>
							<?php
							printf(
								/* translators: %d: percentage change vs yesterday. */
								esc_html__( '%d%% vs yesterday', 'buddynext' ),
								absint( $posts_pct_abs )
							);
							?>
						</span>
					</div>
				</div>

				<div class="bn-stat" role="listitem">
					<div class="bn-stat__label"><?php esc_html_e( 'Pending joins', 'buddynext' ); ?></div>
					<div class="bn-stat__value"><?php echo esc_html( number_format_i18n( $total_pending_joins ) ); ?></div>
					<div class="bn-stat__delta" data-trend="flat">
						<?php esc_html_e( 'invite-only spaces', 'buddynext' ); ?>
					</div>
				</div>

			</div>
			<?php endif; // stats grid hidden on the Moderation tab. ?>

			<!-- Section tabs — Reports / Pending joins / Recent activity -->
			<nav class="bn-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Admin sections', 'buddynext' ); ?>">
				<?php
				$sections = array(
					'reports'     => array(
						'label' => __( 'Reports', 'buddynext' ),
						'count' => (int) $open_reports,
					),
					'mod_appeals' => array(
						'label' => __( 'Appeals', 'buddynext' ),
						'count' => (int) $total_pending_appeals,
					),
					'appeals'     => array(
						'label' => __( 'Pending joins', 'buddynext' ),
						'count' => (int) $total_pending_joins,
					),
					'strikes'     => array(
						'label' => __( 'Recent signups', 'buddynext' ),
						'count' => is_countable( $recent_signups ) ? count( $recent_signups ) : 0,
					),
					'actions'     => array(
						'label' => __( 'Recent actions', 'buddynext' ),
						'count' => is_countable( $activity_rows ) ? count( $activity_rows ) : 0,
					),
				);
				if ( ! $bn_ca_can_appeals ) {
					unset( $sections['mod_appeals'] );
				}
				if ( ! $bn_ca_can_queue ) {
					unset( $sections['reports'] );
				}
				foreach ( $sections as $skey => $sdata ) :
					$is_active = ( $active_section === $skey );
					$shref     = add_query_arg( 'bn_section', $skey );
					?>
					<a
						href="<?php echo esc_url( $shref ); ?>"
						class="bn-tab"
						role="tab"
						aria-selected="<?php echo $is_active ? 'true' : 'false'; ?>"
					>
						<?php echo esc_html( $sdata['label'] ); ?>
						<span class="bn-tab__count"<?php echo 'reports' === $skey ? ' data-bn-open-reports' : ''; ?>><?php echo esc_html( number_format_i18n( (int) $sdata['count'] ) ); ?></span>
					</a>
				<?php endforeach; ?>
			</nav>

			<?php if ( 'reports' === $active_section ) : ?>

				<!-- Open reports -->
				<section class="bn-ca-card" aria-labelledby="bn-ca-reports-title" data-wp-interactive="buddynext/moderation">
					<header class="bn-ca-card__head">
						<span id="bn-ca-reports-title" class="bn-ca-card__title">
							<?php buddynext_icon( 'shield' ); ?>
							<?php esc_html_e( 'Open reports', 'buddynext' ); ?>
							<span class="bn-ca-card__count" data-bn-open-reports><?php echo esc_html( number_format_i18n( (int) $open_reports ) ); ?></span>
						</span>
						<?php if ( current_user_can( 'manage_options' ) ) : ?>
							<a href="<?php echo esc_url( \BuddyNext\Admin\AdminHub::tab_url( 'moderation', 'reports' ) ); ?>" class="bn-ca-card__link">
								<?php esc_html_e( 'View all', 'buddynext' ); ?>
							</a>
						<?php endif; ?>
					</header>

					<form class="bn-ca-members-search bn-ca-report-filter" method="get" action="<?php echo esc_url( $bn_ca_routed ? trailingslashit( $admin_base . 'moderation' ) : $admin_base ); ?>">
						<?php if ( ! $bn_ca_routed ) : ?>
							<input type="hidden" name="bn_admin" value="moderation" />
						<?php endif; ?>
						<select name="rtype" class="bn-input" aria-label="<?php esc_attr_e( 'Report type', 'buddynext' ); ?>">
							<?php foreach ( $bn_ca_rp_types as $bn_rt_key => $bn_rt_label ) : ?>
								<option value="<?php echo esc_attr( $bn_rt_key ); ?>" <?php selected( $bn_ca_rp_type, $bn_rt_key ); ?>><?php echo esc_html( $bn_rt_label ); ?></option>
							<?php endforeach; ?>
						</select>
						<select name="rsort" class="bn-input" aria-label="<?php esc_attr_e( 'Sort reports', 'buddynext' ); ?>">
							<option value="newest" <?php selected( $bn_ca_rp_sort, 'newest' ); ?>><?php esc_html_e( 'Newest first', 'buddynext' ); ?></option>
							<option value="reported" <?php selected( $bn_ca_rp_sort, 'reported' ); ?>><?php esc_html_e( 'Most reported', 'buddynext' ); ?></option>
						</select>
						<button type="submit" class="bn-btn" data-variant="secondary" data-size="sm"><?php esc_html_e( 'Filter', 'buddynext' ); ?></button>
					</form>

					<?php
					/**
					 * Fires before the moderation report list (Community Admin > Moderation).
					 *
					 * @since 1.1.0
					 */
					do_action( 'buddynext_moderation_queue_before' );
					?>

					<?php if ( empty( $report_rows ) ) : ?>
						<p class="bn-ca-card__empty"><?php echo esc_html( '' !== $bn_ca_rp_type ? __( 'No open reports of this type.', 'buddynext' ) : __( 'No open reports.', 'buddynext' ) ); ?></p>
					<?php else : ?>
						<?php foreach ( $report_rows as $rpt ) : ?>
							<?php
							$rpt_count    = (int) ( $rpt['reporter_count'] ?? 1 );
							$rpt_severity = bn_report_severity( $rpt_count );
							$rpt_reason   = '' !== (string) ( $rpt['reason'] ?? '' )
								? \BuddyNext\Moderation\ModerationService::reason_label( (string) $rpt['reason'] )
								: __( 'Report', 'buddynext' );
							$rpt_ts       = ! empty( $rpt['created_at'] ) ? (int) strtotime( (string) $rpt['created_at'] . ' UTC' ) : 0;
							$rpt_iso      = $rpt_ts ? gmdate( DATE_ATOM, $rpt_ts ) : '';
							$rpt_time     = \BuddyNext\Core\Dates::relative( (string) ( $rpt['created_at'] ?? '' ) );
							// Interactivity context the moderation store's dismiss/removeContent
							// actions read. data-report-id is the selector they use to drop the
							// row on success.
							// Content-warning state for this report (post reports only); the store's
							// set/clear actions read objectId + cwType from the row context below.
							$rpt_obj_type = (string) ( $rpt['object_type'] ?? '' );
							$rpt_obj_id   = (int) ( $rpt['object_id'] ?? 0 );
							$rpt_cw       = ( 'post' === $rpt_obj_type && $rpt_obj_id > 0 ) ? $bn_ca_mod->get_post_content_warning( $rpt_obj_id ) : null;
							$rpt_cw_has   = (bool) ( $rpt_cw['has_warning'] ?? false );
							$rpt_cw_type  = (string) ( $rpt_cw['warning_type'] ?? '' );
							if ( '' === $rpt_cw_type ) {
								$rpt_cw_type = 'nsfw';
							}
							// "Remove content" (removes the object + resolves the report) only
							// applies to removable object types — remove_object() returns a 422
							// (bn_removal_unsupported) for user/space reports, same gate the
							// wp-admin queue uses (includes/Admin/ModerationQueue.php).
							$rpt_removable = in_array( $rpt_obj_type, \BuddyNext\Moderation\ModerationService::removable_types(), true );
							$rpt_escalated = 'escalated' === (string) ( $rpt['status'] ?? '' );
							$rpt_offender  = (int) ( $rpt['offender_id'] ?? 0 );
							$rpt_suspended = ! empty( $rpt['offender_suspended'] );
							$rpt_strikes   = (int) ( $rpt['strikes_count'] ?? 0 );
							// What was reported, so the row is workable without opening it.
							// ponytail: one lookup per row (20 per page), same as the wp-admin queue.
							$rpt_excerpt  = \BuddyNext\Core\ObjectLabels::excerpt( $rpt_obj_type, $rpt_obj_id );
							$rpt_view_url = false === \BuddyNext\Core\ObjectLabels::exists( $rpt_obj_type, $rpt_obj_id ) ? '' : \BuddyNext\Core\ObjectLabels::view_url( $rpt_obj_type, $rpt_obj_id );
							$rpt_ctx      = wp_json_encode(
								array(
									'reportId'     => (int) $rpt['id'],
									'restUrl'      => esc_url_raw( rest_url( 'buddynext/v1' ) ),
									'restNonce'    => wp_create_nonce( 'wp_rest' ),
									'objectId'     => $rpt_obj_id,
									'objectType'   => $rpt_obj_type,
									'cwType'       => $rpt_cw_type,
									'cwHasWarning' => $rpt_cw_has,
									'escalated'    => $rpt_escalated,
									'userId'       => $rpt_offender,
									'spaceId'      => (int) ( $rpt['space_id'] ?? 0 ),
									'strikes'      => $rpt_strikes,
									'moreMenuOpen' => false,
								)
							);
							?>
							<div class="bn-ca-report-row" data-severity="<?php echo esc_attr( $rpt_severity ); ?>" data-report-id="<?php echo esc_attr( (string) (int) $rpt['id'] ); ?>"<?php echo 'user' === $rpt_obj_type ? ' data-bn-reported-member="' . esc_attr( (string) $rpt_obj_id ) . '"' : ''; ?> data-wp-context="<?php echo esc_attr( (string) $rpt_ctx ); ?>">
								<div class="bn-ca-report-row__body">
									<div class="bn-ca-report-row__type">
										<span class="bn-ca-status-dot" data-severity="<?php echo esc_attr( $rpt_severity ); ?>" aria-hidden="true"></span>
										<?php echo esc_html( $rpt_reason ); ?>
										<?php if ( $rpt_escalated ) : ?>
											<span class="bn-badge" data-tone="warn"><?php esc_html_e( 'Escalated', 'buddynext' ); ?></span>
										<?php endif; ?>
									</div>
									<div class="bn-ca-report-row__excerpt"<?php echo 'message' === $rpt_obj_type ? ' data-full' : ''; ?>><?php echo esc_html( '' !== $rpt_excerpt ? $rpt_excerpt : buddynext_object_label( $rpt_obj_type, $rpt_obj_id ) ); ?></div>
									<div class="bn-ca-report-row__meta">
										<?php
										if ( $rpt_offender > 0 && 'user' !== $rpt_obj_type && ! empty( $rpt['offender_name'] ) ) {
											/* translators: %s: display name of the person who wrote or uploaded it. */
											echo esc_html( sprintf( __( 'by %s', 'buddynext' ), $rpt['offender_name'] ) ) . ' - ';
										}
										printf(
											1 === $rpt_count && 0 === (int) ( $rpt['reporter_id'] ?? 0 )
												/* translators: 1: not used, 2: time-ago string. */
												? esc_html__( 'Flagged automatically - %2$s', 'buddynext' )
												/* translators: 1: number of reporters, 2: time-ago string. */
												: esc_html( _n( '%1$s reporter - %2$s', '%1$s reporters - %2$s', (int) $rpt_count, 'buddynext' ) ),
											esc_html( number_format_i18n( $rpt_count ) ),
											'<time datetime="' . esc_attr( $rpt_iso ) . '">' . esc_html( $rpt_time ) . '</time>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped piecewise.
										);
										?>
									</div>
								</div>
								<div class="bn-ca-row__actions">
									<?php
									/**
									 * Fires inside each moderation report row's action cluster,
									 * before the built-in actions (Community Admin > Moderation).
									 *
									 * Output is rendered verbatim inside .bn-ca-row__actions;
									 * handlers must escape on output.
									 *
									 * @since 1.1.0
									 *
									 * @param array<string,mixed> $rpt Hydrated queue item from
									 *                                 ModerationService::get_queue( enrich ).
									 */
									do_action( 'buddynext_mod_queue_row_actions', $rpt );

									// Primary, inline: the two actions reached for most. Everything
									// else (card 10331285055) folds into the "... More" overflow —
									// same split as the wp-admin queue.
									?>
									<button
										type="button"
										class="bn-btn"
										data-variant="secondary"
										data-size="sm"
										data-wp-on--click="actions.dismiss"
									><?php esc_html_e( 'Dismiss', 'buddynext' ); ?></button>
									<?php if ( $rpt_removable ) : ?>
										<button
											type="button"
											class="bn-btn"
											data-variant="danger"
											data-size="sm"
											data-wp-on--click="actions.removeContent"
										><?php esc_html_e( 'Remove', 'buddynext' ); ?></button>
									<?php endif; ?>
									<div class="bn-ca-more-menu-wrap" data-wp-class--is-open="context.moreMenuOpen" data-wp-on-document--click="actions.closeMoreMenuOnOutside">
										<button
											type="button"
											class="bn-btn bn-ca-more-trigger"
											data-variant="secondary"
											data-size="sm"
											aria-haspopup="menu"
											aria-label="<?php esc_attr_e( 'More options', 'buddynext' ); ?>"
											data-wp-on--click="actions.toggleMoreMenu"
											data-wp-bind--aria-expanded="context.moreMenuOpen"
										>
											<?php buddynext_icon( 'more-horizontal' ); ?>
										</button>
										<div class="bn-ca-more-menu" role="menu">
											<?php if ( '' !== $rpt_view_url ) : ?>
												<a class="bn-ca-more-menu-item" role="menuitem" href="<?php echo esc_url( $rpt_view_url ); ?>" target="_blank" rel="noopener">
													<?php echo esc_html( \BuddyNext\Core\ObjectLabels::view_label( $rpt_obj_type ) ); ?>
												</a>
											<?php endif; ?>
											<button type="button" class="bn-ca-more-menu-item" role="menuitem" data-wp-on--click="actions.resolveReport">
												<?php esc_html_e( 'Resolve', 'buddynext' ); ?>
											</button>
											<?php if ( ! $rpt_escalated ) : ?>
												<button type="button" class="bn-ca-more-menu-item" role="menuitem" data-wp-on--click="actions.escalateReport">
													<?php esc_html_e( 'Escalate', 'buddynext' ); ?>
												</button>
											<?php endif; ?>
											<?php // Content warning: post-only softer alternative to removal (blur/reveal overlay). Shared control across all moderation surfaces. Card 10325560448. ?>
											<?php if ( 'post' === $rpt_obj_type ) : ?>
												<div class="bn-ca-more-menu-item bn-ca-more-menu-item--cw">
													<?php
													buddynext_get_template(
														'parts/moderation-cw-control.php',
														array(
															'cw_type' => $rpt_cw_type,
															'cw_has'  => $rpt_cw_has,
														)
													);
													?>
												</div>
											<?php endif; ?>
											<?php // On a profile report the offender IS the reported member (get_queue enrich), as in the wp-admin row. ?>
											<?php if ( $rpt_offender > 0 && ! buddynext_service( 'roles' )->outranks( $rpt_offender, $current_user_id ) ) : ?>
												<?php $rpt_is_profile = 'user' === $rpt_obj_type; ?>
												<button type="button" class="bn-ca-more-menu-item" role="menuitem" data-wp-on--click="actions.warnUser">
													<?php echo esc_html( $rpt_is_profile ? __( 'Warn member', 'buddynext' ) : __( 'Warn author', 'buddynext' ) ); ?>
												</button>
												<button type="button" class="bn-ca-more-menu-item" role="menuitem" data-wp-on--click="actions.strikeUser">
													<?php echo esc_html( $rpt_is_profile ? __( 'Strike member', 'buddynext' ) : __( 'Strike author', 'buddynext' ) ); ?>
												</button>
												<?php if ( buddynext_can( $current_user_id, 'buddynext-moderation/issue-strike' ) ) : ?>
													<?php // Undo a mis-issued strike. Hidden while the record is clean; state.hasStrikes tracks strikeUser() live. ?>
													<button type="button" class="bn-ca-more-menu-item" role="menuitem" data-wp-on--click="actions.reverseStrike" data-wp-bind--hidden="!state.hasStrikes" data-wp-bind--aria-label="state.reverseStrikeAria" <?php echo $rpt_strikes > 0 ? '' : 'hidden'; ?>>
														<?php esc_html_e( 'Reverse last strike', 'buddynext' ); ?>
													</button>
												<?php endif; ?>
												<?php if ( $rpt_suspended && buddynext_service( 'moderation' )->can_lift_suspension( $current_user_id, $rpt_offender, (int) ( $rpt['offender_suspended_by'] ?? 0 ) ) ) : ?>
													<button type="button" class="bn-ca-more-menu-item" role="menuitem" data-wp-on--click="actions.unsuspendUser">
														<?php echo esc_html( $rpt_is_profile ? __( 'Unsuspend member', 'buddynext' ) : __( 'Unsuspend author', 'buddynext' ) ); ?>
													</button>
												<?php elseif ( $rpt_suspended ) : ?>
													<span class="bn-badge" data-tone="warn"><?php esc_html_e( 'Already suspended', 'buddynext' ); ?></span>
												<?php else : ?>
													<button type="button" class="bn-ca-more-menu-item bn-ca-more-menu-item--danger" role="menuitem" data-wp-on--click="actions.suspendUser">
														<?php echo esc_html( $rpt_is_profile ? __( 'Suspend member', 'buddynext' ) : __( 'Suspend author', 'buddynext' ) ); ?>
													</button>
												<?php endif; ?>
											<?php endif; ?>
										</div>
									</div>
								</div>
							</div>
						<?php endforeach; ?>

						<?php if ( $bn_ca_rp_pages > 1 ) : ?>
							<nav class="bn-pagination bn-ca-pagination" aria-label="<?php esc_attr_e( 'Report pages', 'buddynext' ); ?>">
								<?php if ( $bn_ca_rp_page > 1 ) : ?>
									<a class="bn-btn" data-variant="secondary" data-size="sm" href="<?php echo esc_url( add_query_arg( 'mpage', $bn_ca_rp_page - 1 ) ); ?>"><?php esc_html_e( 'Previous', 'buddynext' ); ?></a>
								<?php endif; ?>
								<span class="bn-ca-pagination__status">
									<?php
									printf(
										/* translators: 1: current page number, 2: total number of pages. */
										esc_html__( 'Page %1$s of %2$s', 'buddynext' ),
										esc_html( number_format_i18n( $bn_ca_rp_page ) ),
										esc_html( number_format_i18n( $bn_ca_rp_pages ) )
									);
									?>
								</span>
								<?php if ( $bn_ca_rp_page < $bn_ca_rp_pages ) : ?>
									<a class="bn-btn" data-variant="secondary" data-size="sm" href="<?php echo esc_url( add_query_arg( 'mpage', $bn_ca_rp_page + 1 ) ); ?>"><?php esc_html_e( 'Next', 'buddynext' ); ?></a>
								<?php endif; ?>
							</nav>
						<?php endif; ?>
					<?php endif; ?>
				</section>

			<?php elseif ( 'mod_appeals' === $active_section ) : ?>

				<!-- Suspension appeals awaiting review -->
				<section class="bn-ca-card" aria-labelledby="bn-ca-appeals-title" data-wp-interactive="buddynext/moderation">
					<header class="bn-ca-card__head">
						<span id="bn-ca-appeals-title" class="bn-ca-card__title">
							<?php buddynext_icon( 'message-circle' ); ?>
							<?php esc_html_e( 'Suspension appeals', 'buddynext' ); ?>
							<span class="bn-ca-card__count"><?php echo esc_html( number_format_i18n( (int) $total_pending_appeals ) ); ?></span>
						</span>
					</header>

					<?php if ( empty( $pending_appeals ) ) : ?>
						<p class="bn-ca-card__empty"><?php esc_html_e( 'No appeals are waiting for review.', 'buddynext' ); ?></p>
					<?php else : ?>
						<?php foreach ( $pending_appeals as $bn_ca_ap ) : ?>
							<?php
							$ap_id   = (int) $bn_ca_ap['id'];
							$ap_uid  = (int) $bn_ca_ap['user_id'];
							$ap_name = $bn_appeal_names[ $ap_uid ] ?? __( 'Member', 'buddynext' );
							$ap_msg  = trim( (string) $bn_ca_ap['message'] );
							$ap_when = bn_time_diff( (string) $bn_ca_ap['created_at'] );
							$ap_ctx  = wp_json_encode(
								array(
									'appealId'  => $ap_id,
									'restUrl'   => esc_url_raw( rest_url( 'buddynext/v1' ) ),
									'restNonce' => wp_create_nonce( 'wp_rest' ),
								)
							);
							?>
							<div class="bn-ca-appeal" data-appeal-id="<?php echo esc_attr( (string) $ap_id ); ?>" data-wp-context="<?php echo esc_attr( (string) $ap_ctx ); ?>">
								<div class="bn-ca-appeal__head">
									<span class="bn-avatar" data-size="sm" aria-hidden="true"><?php echo esc_html( \BuddyNext\Profile\AvatarService::initials_for( $ap_name ) ); ?></span>
									<div class="bn-ca-appeal__who">
										<a class="bn-ca-appeal__name" href="<?php echo esc_url( \BuddyNext\Core\PageRouter::profile_url( $ap_uid ) ); ?>"><?php echo esc_html( $ap_name ); ?></a>
										<span class="bn-ca-appeal__meta"><?php echo esc_html( $ap_when ); ?></span>
									</div>
								</div>
								<?php if ( '' !== $bn_ca_ap['suspension'] ) : ?>
									<p class="bn-ca-appeal__contesting"><?php echo esc_html( $bn_ca_ap['suspension'] ); ?></p>
								<?php endif; ?>
								<?php if ( '' !== $ap_msg ) : ?>
									<blockquote class="bn-ca-appeal__msg"><?php echo esc_html( $ap_msg ); ?></blockquote>
								<?php endif; ?>
								<div class="bn-ca-appeal__actions">
									<button
										type="button"
										class="bn-btn"
										data-variant="primary"
										data-size="sm"
										data-wp-on--click="actions.approveAppeal"
									><?php esc_html_e( 'Approve & lift suspension', 'buddynext' ); ?></button>
									<button
										type="button"
										class="bn-btn"
										data-variant="ghost"
										data-size="sm"
										data-wp-on--click="actions.denyAppeal"
									><?php esc_html_e( 'Deny', 'buddynext' ); ?></button>
								</div>
							</div>
						<?php endforeach; ?>
					<?php endif; ?>
				</section>

			<?php elseif ( 'appeals' === $active_section ) : ?>

				<!-- Pending join requests -->
				<section class="bn-ca-card" aria-labelledby="bn-ca-joins-title" data-wp-interactive="buddynext/moderation">
					<header class="bn-ca-card__head">
						<span id="bn-ca-joins-title" class="bn-ca-card__title">
							<?php buddynext_icon( 'mail' ); ?>
							<?php esc_html_e( 'Space join requests', 'buddynext' ); ?>
							<span class="bn-ca-card__count"><?php echo esc_html( number_format_i18n( (int) $total_pending_joins ) ); ?></span>
						</span>
					</header>

					<?php if ( empty( $pending_joins ) ) : ?>
						<p class="bn-ca-card__empty"><?php esc_html_e( 'No pending join requests.', 'buddynext' ); ?></p>
					<?php else : ?>
						<?php foreach ( $pending_joins as $join ) : ?>
							<?php
							$j_uid    = (int) $join['user_id'];
							$j_sid    = (int) $join['space_id'];
							$j_member = '' !== (string) ( $join['member_name'] ?? '' ) ? (string) $join['member_name'] : __( 'Member', 'buddynext' );
							$j_space  = '' !== (string) ( $join['space_name'] ?? '' ) ? (string) $join['space_name'] : __( 'Space', 'buddynext' );
							$j_inits  = \BuddyNext\Profile\AvatarService::initials_for( $j_member );
							// Interactivity context the moderation store's approve/declineJoinRequest
							// actions read via getContext() — the plain data-* attributes below are
							// not visible to getContext(), which is why the buttons did nothing.
							$j_ctx = wp_json_encode(
								array(
									'userId'    => $j_uid,
									'spaceId'   => $j_sid,
									'restUrl'   => esc_url_raw( rest_url( 'buddynext/v1' ) ),
									'restNonce' => wp_create_nonce( 'wp_rest' ),
								)
							);
							?>
							<div class="bn-ca-row" data-wp-context="<?php echo esc_attr( (string) $j_ctx ); ?>">
								<span class="bn-avatar" data-size="sm" aria-hidden="true"><?php echo esc_html( $j_inits ); ?></span>
								<div class="bn-ca-row__body">
									<span class="bn-ca-row__title"><?php echo esc_html( $j_space ); ?></span>
									<span class="bn-ca-row__sub">
										<?php
										printf(
											/* translators: %s: member display name. */
											esc_html__( '%s wants to join', 'buddynext' ),
											esc_html( $j_member )
										);
										?>
									</span>
								</div>
								<div class="bn-ca-row__actions">
									<button
										type="button"
										class="bn-btn"
										data-variant="primary"
										data-size="sm"
										data-wp-on--click="actions.approveJoinRequest"
									><?php esc_html_e( 'Approve', 'buddynext' ); ?></button>
									<button
										type="button"
										class="bn-btn"
										data-variant="ghost"
										data-size="sm"
										data-wp-on--click="actions.declineJoinRequest"
									><?php esc_html_e( 'Decline', 'buddynext' ); ?></button>
								</div>
							</div>
						<?php endforeach; ?>
					<?php endif; ?>
				</section>

			<?php elseif ( 'strikes' === $active_section ) : ?>

				<!-- Recent signups -->
				<section class="bn-ca-card" aria-labelledby="bn-ca-signups-title">
					<header class="bn-ca-card__head">
						<span id="bn-ca-signups-title" class="bn-ca-card__title">
							<?php buddynext_icon( 'users' ); ?>
							<?php esc_html_e( 'Recent signups', 'buddynext' ); ?>
						</span>
						<a href="<?php echo esc_url( add_query_arg( 'bn_admin', 'members', $admin_base ) ); ?>" class="bn-ca-card__link">
							<?php esc_html_e( 'View all members', 'buddynext' ); ?>
						</a>
					</header>

					<?php if ( empty( $recent_signups ) ) : ?>
						<p class="bn-ca-card__empty"><?php esc_html_e( 'No signups yet.', 'buddynext' ); ?></p>
					<?php else : ?>
						<?php foreach ( $recent_signups as $signup ) : ?>
							<?php
							$su_uid   = (int) $signup->ID;
							$su_name  = '' !== (string) ( $signup->display_name ?? '' ) ? (string) $signup->display_name : __( 'Member', 'buddynext' );
							$su_init  = \BuddyNext\Profile\AvatarService::initials_for( $su_name );
							$su_email = (string) ( $signup->user_email ?? '' );
							$su_ts    = \BuddyNext\Core\Dates::utc_timestamp( (string) ( $signup->user_registered ?? '' ) );
							$su_iso   = $su_ts ? gmdate( DATE_ATOM, $su_ts ) : '';
							$su_time  = \BuddyNext\Core\Dates::relative( (string) ( $signup->user_registered ?? '' ) );
							?>
							<div class="bn-ca-row">
								<span class="bn-avatar" data-size="sm" aria-label="<?php echo esc_attr( $su_name ); ?>"><?php echo esc_html( $su_init ); ?></span>
								<div class="bn-ca-row__body">
									<span class="bn-ca-row__title"><?php echo esc_html( $su_name ); ?></span>
									<span class="bn-ca-row__sub"><?php echo esc_html( $su_email ); ?></span>
								</div>
								<?php if ( $su_iso ) : ?>
									<time class="bn-ca-row__time" datetime="<?php echo esc_attr( $su_iso ); ?>"><?php echo esc_html( $su_time ); ?></time>
								<?php endif; ?>
								<div class="bn-ca-row__actions">
									<a
										href="<?php echo esc_url( \BuddyNext\Core\PageRouter::profile_url( $su_uid ) ); ?>"
										class="bn-btn"
										data-variant="ghost"
										data-size="sm"
									><?php esc_html_e( 'View profile', 'buddynext' ); ?></a>
								</div>
							</div>
						<?php endforeach; ?>
					<?php endif; ?>
				</section>

			<?php else : // 'actions' section. ?>

				<!-- Recent actions: the moderation log -->
				<section class="bn-ca-card" aria-labelledby="bn-ca-actions-title">
					<header class="bn-ca-card__head">
						<span id="bn-ca-actions-title" class="bn-ca-card__title">
							<?php buddynext_icon( 'shield' ); ?>
							<?php esc_html_e( 'Recent actions', 'buddynext' ); ?>
						</span>
						<?php if ( current_user_can( 'manage_options' ) ) : // The full log lives in wp-admin. ?>
							<a href="<?php echo esc_url( \BuddyNext\Admin\AdminHub::tab_url( 'moderation', 'log' ) ); ?>" class="bn-ca-card__link">
								<?php esc_html_e( 'View full log', 'buddynext' ); ?>
							</a>
						<?php endif; ?>
					</header>

					<div class="bn-ca-activity-scroll" role="log" aria-label="<?php esc_attr_e( 'Recent moderation actions', 'buddynext' ); ?>">
						<?php if ( empty( $activity_rows ) ) : ?>
							<p class="bn-ca-card__empty"><?php esc_html_e( 'No moderation actions yet.', 'buddynext' ); ?></p>
						<?php else : ?>
							<?php foreach ( $activity_rows as $act ) : ?>
								<?php
								$act_action = (string) ( $act['action'] ?? '' );
								$act_target = (int) ( $act['target_user_id'] ?? 0 );
								$act_note   = trim( (string) ( $act['note'] ?? '' ) );
								$act_desc   = \BuddyNext\Moderation\ModerationLogService::action_label( $act_action )
									. ( $act_target > 0 ? ': ' . buddynext_member_label( $act_target ) : '' );
								$act_ts     = ! empty( $act['created_at'] ) ? (int) strtotime( (string) $act['created_at'] . ' UTC' ) : 0;
								$act_meta   = sprintf(
									/* translators: 1: moderator name, 2: human-readable time difference, e.g. "3 hours". */
									__( 'by %1$s, %2$s ago', 'buddynext' ),
									buddynext_member_label( (int) ( $act['actor_id'] ?? 0 ), __( 'System', 'buddynext' ) ),
									$act_ts ? human_time_diff( $act_ts, time() ) : ''
								);
								?>
								<div class="bn-ca-activity-row">
									<span class="bn-ca-activity-row__icon" aria-hidden="true"><?php buddynext_icon( \BuddyNext\Moderation\ModerationLogService::action_icon( $act_action ) ); ?></span>
									<div class="bn-ca-activity-row__body">
										<div class="bn-ca-activity-row__desc"><?php echo esc_html( $act_desc ); ?></div>
										<?php if ( '' !== $act_note ) : ?>
											<div class="bn-ca-activity-row__meta"><?php echo esc_html( $act_note ); ?></div>
										<?php endif; ?>
										<time class="bn-ca-activity-row__meta" datetime="<?php echo esc_attr( $act_ts ? gmdate( DATE_ATOM, $act_ts ) : '' ); ?>"><?php echo esc_html( $act_meta ); ?></time>
									</div>
								</div>
							<?php endforeach; ?>
						<?php endif; ?>
					</div>
				</section>

			<?php endif; ?>

		<?php endif; // 'members' section body vs the Overview dashboard. ?>

		</div><!-- /.bn-ca-main -->

	</div><!-- /.bn-ca-wrap -->

</div><!-- /.bn-ca -->
<?php
/**
 * Fires after the community-admin inner content.
 */
do_action( 'buddynext_community_admin_after' );
?>
