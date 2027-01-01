<?php
/**
 * Gamification leaderboard template (v2 design system).
 *
 * Requires wb-gamification to be active. If the plugin is absent, renders a
 * friendly notice instead of an empty page.
 *
 * Data source: wb-gamification PUBLIC read API only — no BuddyNext-side SQL.
 *  - wb_gam_get_leaderboard( $period, $limit )  → ranked rows
 *  - wb_gam_get_user_points( $user_id )         → points balance
 *  - wb_gam_get_user_badges( $user_id )         → earned badges
 *  - wb_gam_get_user_streak( $user_id )         → streak data
 * BuddyNext ships zero gamification logic; it only renders these reads.
 *
 * Layout:
 *  - Hero strip: .bn-stat-grid with your-rank / points / level tiles.
 *  - Level meter: .bn-progress[data-tone="accent"] toward the next level.
 *  - Filter strip: .bn-tabs (period) + .bn-select (rank-window).
 *  - Leaderboard list: .bn-card[data-interactive] rows with rank pill,
 *    avatar, name/handle, points, badge ribbon, follow CTA. The current
 *    user's row carries [data-self] + "You" pill.
 *  - Sidebar widgets: Your Badges, Your Streak, Next Milestone.
 *
 * All visual styling lives in assets/css/bn-gamification.css —
 * no inline <style>, no inline <script>.
 *
 * Space mode: rendered by a space's Leaderboard tab with `space_id` set. The same
 * board, limited to that space's members (GamificationBridge answers the engine's
 * `bn_space` scope), still ranked by site-wide points. It drops the site-wide
 * "your stats" strip and the page-level heading, which belong to the hub page.
 *
 * @package BuddyNext
 *
 * @var int $space_id Optional. Space whose members the board is limited to.
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Declares this fine-grained surface for the sidebar registry (SidebarRegistry
// reads it via Surface::current()) before the shell renders the right column.
$bn_lb_space = isset( $space_id ) ? (int) $space_id : 0;
if ( 0 === $bn_lb_space ) {
	\BuddyNext\Sidebar\Surface::set( 'leaderboard' );
}

// Guard: wb-gamification must be active (public API present).
if ( ! function_exists( 'wb_gam_get_leaderboard' ) ) {
	?>
	<div class="bn-lb-shell">
		<div class="bn-lb-notice" role="status">
			<span class="bn-lb-notice__icon" aria-hidden="true"><?php buddynext_icon( 'award' ); ?></span>
			<h2><?php esc_html_e( 'Leaderboard', 'buddynext' ); ?></h2>
			<p>
				<?php esc_html_e( 'The leaderboard requires the gamification plugin to be active. Install and activate it to start earning points and see where you rank in the community.', 'buddynext' ); ?>
			</p>
		</div>
	</div>
	<?php
	return;
}

$current_user_id = get_current_user_id();

// Period tab — week | month | alltime (UI) mapped to wb-gamification periods.
$allowed_periods = array( 'week', 'month', 'alltime' );
$period          = isset( $_GET['period'] ) ? sanitize_key( wp_unslash( $_GET['period'] ) ) : 'month'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
if ( ! in_array( $period, $allowed_periods, true ) ) {
	$period = 'month';
}

// Map the UI period label to the value the gamification read API expects.
$api_period = ( 'alltime' === $period ) ? 'all' : $period;

// Rank window — how many top members to show. GET-driven like the period. The
// engine caps the size internally, so the UI only offers a few sane presets.
$allowed_windows = array( 10, 25, 50, 100 );
$window          = isset( $_GET['window'] ) ? absint( wp_unslash( $_GET['window'] ) ) : 10; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
if ( ! in_array( $window, $allowed_windows, true ) ) {
	$window = 10;
}

// Fetch the ranked members via the plugin read API.
// Each entry: ['rank'=>int,'user_id'=>int,'display_name'=>string,'avatar_url'=>string,'points'=>int,'rank_change'=>int,'is_new'=>bool].
//
// Members browse the whole board one page at a time (wb-gamification 1.6.5+,
// wb_gam_get_leaderboard_page()). Paging is forward-only by keyset cursor, on
// purpose: a jump to page 3,000 of a 100k board would read every row before it.
// "Back" is the browser's back button plus a Top link. Visitors see the first
// page only: deep paging would let anyone read every member's name and points.
// Older wb-gamification keeps the top-N view with no pager.
$bn_lb_paging = $current_user_id > 0 && function_exists( 'wb_gam_get_leaderboard_page' );
// A space board reads the engine directly: the public helper has no scope argument.
// Its availability (engine 1.6.5+) is already checked before the tab renders.
$bn_lb_fetch    = static function ( string $cursor ) use ( $bn_lb_space, $api_period, $window ): array {
	if ( $bn_lb_space > 0 && ! \BuddyNext\Bridges\GamificationBridge::viewer_can_see_space_board( $bn_lb_space ) ) {
		return array(); // The engine's caches are per board, so never ask it for a board this viewer may not read.
	}
	return $bn_lb_space > 0
		? (array) \WBGam\Engine\LeaderboardEngine::get_leaderboard_page( $api_period, $window, \BuddyNext\Bridges\GamificationBridge::SPACE_SCOPE, $bn_lb_space, '', $cursor )
		: (array) wb_gam_get_leaderboard_page( $api_period, $window, $cursor );
};
$bn_lb_cursor   = $bn_lb_paging && isset( $_GET['cursor'] ) ? sanitize_text_field( wp_unslash( $_GET['cursor'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
$bn_lb_has_more = false;
$bn_lb_next     = '';
$bn_lb_offset   = 0;
$bn_lb_total    = 0;
if ( $bn_lb_paging || $bn_lb_space > 0 ) {
	$bn_lb_page = $bn_lb_fetch( $bn_lb_cursor );
	// A cursor from another board or a stale link: start from the top rather
	// than show an empty page.
	if ( ! empty( $bn_lb_page['invalid_cursor'] ) ) {
		$bn_lb_cursor = '';
		$bn_lb_page   = $bn_lb_fetch( '' );
	}
	$leaderboard    = (array) ( $bn_lb_page['rows'] ?? array() );
	$bn_lb_has_more = ! empty( $bn_lb_page['has_more'] );
	$bn_lb_next     = (string) ( $bn_lb_page['next_cursor'] ?? '' );
	$bn_lb_offset   = (int) ( $bn_lb_page['offset'] ?? 0 );
	$bn_lb_total    = (int) ( $bn_lb_page['total'] ?? 0 );
} else {
	$leaderboard = wb_gam_get_leaderboard( $api_period, $window );
}
if ( ! is_array( $leaderboard ) ) {
	$leaderboard = array();
}

// The engine's board is cached for every viewer, so it carries only the guest form
// of the read rule. A member also loses the rows of anyone in a block with them,
// either way; staff see everyone. Ranks stay the engine's (a gap is accepted).
$bn_lb_staff = $current_user_id > 0 && buddynext_service( 'moderation' )->sees_hidden_authors( $current_user_id );
if ( $current_user_id > 0 && ! $bn_lb_staff && ! empty( $leaderboard ) ) {
	$bn_lb_hidden = array_flip( buddynext_service( 'privacy' )->hidden_member_ids( $current_user_id, array_map( 'intval', array_column( $leaderboard, 'user_id' ) ) ) );
	if ( array() !== $bn_lb_hidden ) {
		$leaderboard = array_values(
			array_filter(
				$leaderboard,
				static fn( $bn_lb_row ): bool => ! isset( $bn_lb_hidden[ (int) ( $bn_lb_row['user_id'] ?? 0 ) ] )
			)
		);
	}
}

/*
 * Prime the user + usermeta caches for the whole window in one pass before any
 * row renders. This screen draws up to 100 avatars in a single request - far
 * more than any other BuddyNext page - so a per-row user lookup that is
 * invisible elsewhere compounds here: measured at 402 queries for 100 rows,
 * of which 101 hit wp_users and 100 hit wp_usermeta. \BuddyNext\Profile\AvatarService::prime() takes that
 * to one query each, 402 -> 203.
 *
 * The remaining 200 are two per row from OTHER plugins hooking the avatar
 * filter chain (Jetonomy's jt_user_profiles and WP Sell Services'
 * wpss_vendor_profiles, one unbatched lookup each). Those belong to their own
 * plugins and are filed there; nothing here can prime a table this plugin does
 * not own.
 *
 * Deliberately NOT bypassing the avatar filter chain for bulk contexts, which
 * was the suggested fix on the card. get_avatar() IS the extension point for
 * custom avatars - going around it would silently break every avatar plugin a
 * site owner has installed, on the one screen showing the most avatars. Priming
 * the cache fixes our half without taking anything away.
 */
if ( ! empty( $leaderboard ) ) {
	$bn_lb_user_ids = array_values(
		array_unique(
			array_filter(
				array_map(
					static function ( $bn_lb_row ): int {
						return (int) ( $bn_lb_row['user_id'] ?? 0 );
					},
					$leaderboard
				)
			)
		)
	);
	if ( ! empty( $bn_lb_user_ids ) ) {
		\BuddyNext\Profile\AvatarService::prime( $bn_lb_user_ids );
	}
}

/*
 * Follow-button state for the whole window, batched instead of per row.
 * partials/follow-button.php asks is_blocking_either(), is_following() and
 * has_pending_request() on every render; across 50 rows that measured 147
 * queries (50 + 50 + 47). Each has a batched twin, so the list resolves them
 * up front and passes the answers into the partial. Only staff still see a row
 * in a block with them, so only staff need the block map.
 */
$bn_lb_blocked_map   = array();
$bn_lb_following_map = array();
$bn_lb_pending_map   = array();
if ( $current_user_id > 0 && ! empty( $bn_lb_user_ids ) ) {
	$bn_lb_blocked_map   = $bn_lb_staff ? buddynext_service( 'blocks' )->blocking_either_map( $current_user_id, $bn_lb_user_ids ) : array();
	$bn_lb_following_map = buddynext_service( 'follows' )->following_map( $current_user_id, $bn_lb_user_ids );
	$bn_lb_pending_map   = buddynext_service( 'follows' )->pending_map( $current_user_id, $bn_lb_user_ids );
}

// Current user stats from the read API.
$current_user_pts  = $current_user_id ? (int) wb_gam_get_user_points( $current_user_id ) : 0;
$bn_points_label   = \BuddyNext\Bridges\GamificationBridge::points_label();
$current_user_rank = 0;
// Whether the viewer's own row is on the visible page. When it is not (they rank
// below the window), a pinned "You" row is shown after the list so everyone can
// see where they stand — the core of the large-community "your position" need.
$bn_self_in_list = false;
// The viewer's period-scoped points, for the pinned row (matches the list rows).
$bn_self_pts = 0;

// Resolve the current user's rank from the returned leaderboard rows first
// (cheap — already loaded), then fall back to the engine's true rank when the
// member is outside the visible window, so everyone sees their standing rather
// than "Unranked".
if ( $current_user_id ) {
	foreach ( $leaderboard as $row ) {
		if ( (int) ( $row['user_id'] ?? 0 ) === $current_user_id ) {
			$current_user_rank = (int) ( $row['rank'] ?? 0 );
			$bn_self_pts       = (int) ( $row['points'] ?? 0 );
			$bn_self_in_list   = true;
			break;
		}
	}

	if ( 0 === $current_user_rank ) {
		$rank_data = \BuddyNext\Bridges\GamificationBridge::viewer_rank( $current_user_id, $api_period, $bn_lb_space );
		if ( isset( $rank_data['rank'] ) && $current_user_pts > 0 ) {
			$current_user_rank = (int) $rank_data['rank'];
			$bn_self_pts       = (int) ( $rank_data['points'] ?? 0 );
		}
	}
}

// Current user's badges via the read API.
// Each badge: ['id','name','description','image_url','category','earned_at',...].
$user_badges = $current_user_id ? wb_gam_get_user_badges( $current_user_id ) : array();
if ( ! is_array( $user_badges ) ) {
	$user_badges = array();
}
// Counted before the grid is cut to eight, so 12 badges read as 12.
$user_badge_total = count( $user_badges );
$user_badges      = array_slice( $user_badges, 0, 8 );

// Current user's streak via the read API.
// Shape: ['current_streak'=>int,'longest_streak'=>int,'last_active'=>string].
$user_streak    = $current_user_id ? wb_gam_get_user_streak( $current_user_id ) : array();
$current_streak = is_array( $user_streak ) ? (int) ( $user_streak['current_streak'] ?? 0 ) : 0;
$longest_streak = is_array( $user_streak ) ? (int) ( $user_streak['longest_streak'] ?? 0 ) : 0;

// Build a per-user badge ribbon for the leaderboard rows (top earned badges).
// Sourced exclusively from the read API — no direct table access.
$ribbon_by_user  = array();
$ribbon_total_by = array(); // Full earned count, so "+N" is not capped by the slice.
foreach ( $leaderboard as $row ) {
	$uid = (int) ( $row['user_id'] ?? 0 );
	// Badges are profile data: a member whose profile this viewer cannot see keeps
	// their rank and points on the board but shows no badges (as wb-gamification's
	// own leaderboard does).
	if ( $uid <= 0 || ! \BuddyNext\Bridges\GamificationBridge::can_view_standing( $uid, $current_user_id ) ) {
		continue;
	}
	$badges = wb_gam_get_user_badges( $uid );
	if ( is_array( $badges ) && ! empty( $badges ) ) {
		// The ribbon shows the member's LATEST four (owner decision). Sorted here
		// because wb-gamification 1.6.5 returns ladder order.
		usort( $badges, static fn( $a, $b ) => strcmp( (string) ( $b['earned_at'] ?? '' ), (string) ( $a['earned_at'] ?? '' ) ) );
		$ribbon_by_user[ $uid ]  = array_slice( $badges, 0, 4 );
		$ribbon_total_by[ $uid ] = count( $badges );
	}
}

// Rank change — real trend from the engine snapshot (previous rank vs current).
// Positive = moved up; 0 = no change, a brand-new entrant, or a live read before
// the first two snapshot ticks exist. No more hardwired zeros.
$rank_changes = array();
foreach ( $leaderboard as $row ) {
	$rank_changes[ (int) ( $row['user_id'] ?? 0 ) ] = (int) ( $row['rank_change'] ?? 0 );
}

// Current level + the NEXT level, straight from the engine, so this surface
// agrees with the Achievements tab and shows real level progress (not a made-up
// 100-point boundary). wb_gam_get_user_level() returns { id, name, min_points },
// so read the NAME: the old `(int) wb_gam_get_user_level()` cast the array to 1
// and printed "Lv 1" for everyone — even a Champion.
$current_level_name = '';
$current_level_min  = 0;
if ( function_exists( 'wb_gam_get_user_level' ) ) {
	$bn_lv = wb_gam_get_user_level( $current_user_id );
	if ( is_array( $bn_lv ) ) {
		$current_level_name = (string) ( $bn_lv['name'] ?? '' );
		$current_level_min  = (int) ( $bn_lv['min_points'] ?? 0 );
	}
}

// Next level (null = the member is already at the top level).
$bn_next_level = null;
if ( function_exists( 'wb_gam_get_next_level' ) ) {
	$bn_nl         = wb_gam_get_next_level( $current_user_id );
	$bn_next_level = is_array( $bn_nl ) ? $bn_nl : null;
}
$next_level_name = $bn_next_level ? (string) ( $bn_next_level['name'] ?? '' ) : '';
$next_level_min  = $bn_next_level ? (int) ( $bn_next_level['min_points'] ?? 0 ) : 0;
$is_max_level    = ( null === $bn_next_level );

// Progress WITHIN the current level band (this level's floor → next level's floor).
// A level follows points EARNED, not the spendable balance: redeeming a reward
// must not move the bar backwards (card 10344451935).
$bn_earned_pts   = ( $current_user_id && function_exists( 'wb_gam_get_earned_points' ) ) ? (int) wb_gam_get_earned_points( $current_user_id ) : $current_user_pts;
$level_span      = max( 1, $next_level_min - $current_level_min );
$level_into      = max( 0, $bn_earned_pts - $current_level_min );
$level_progress  = $is_max_level ? 100 : (int) min( 100, round( $level_into / $level_span * 100 ) );
$level_remaining = $is_max_level ? 0 : max( 0, $next_level_min - $bn_earned_pts );

// Rank pill tone for a given rank position.
// A member's places won or lost: an arrow that points the way they moved, and the same in words. No move, no arrow.
$bn_show_move = static function ( int $places, bool $words_hidden ): void {
	if ( 0 === $places ) {
		$words = __( 'No change', 'buddynext' );
	} elseif ( $places > 0 ) {
		/* translators: %d: number of places moved up. */
		$words = sprintf( _n( 'Up %d place', 'Up %d places', $places, 'buddynext' ), $places );
	} else {
		/* translators: %d: number of places moved down. */
		$words = sprintf( _n( 'Down %d place', 'Down %d places', -$places, 'buddynext' ), -$places );
	}
	if ( 0 !== $places ) {
		buddynext_icon( $places > 0 ? 'arrow-up' : 'arrow-down' );
	}
	echo '<span' . ( $words_hidden ? ' class="bn-sr-only"' : '' ) . '>' . esc_html( $words ) . '</span>';
};

$rank_tone = static function ( int $rank ): string {
	if ( 1 === $rank ) {
		return 'warn';
	}
	if ( 2 === $rank ) {
		return 'info';
	}
	if ( 3 === $rank ) {
		return 'paid';
	}
	return 'ink';
};

/**
 * Fires before the leaderboard inner content.
 */
do_action( 'buddynext_leaderboard_before' );

$period_tabs = array(
	'alltime' => __( 'All time', 'buddynext' ),
	'month'   => __( 'This month', 'buddynext' ),
	'week'    => __( 'This week', 'buddynext' ),
);

?>

<div class="bn-lb-shell"
	data-wp-interactive="buddynext/gamification"
	data-wp-context='
	<?php
	echo esc_attr(
		wp_json_encode(
			array(
				'period' => $period,
			)
		)
	);
	?>
	'>

	<!-- Page header -->
	<header class="bn-lb-header">
		<?php if ( $bn_lb_space > 0 ) : ?>
		<div class="bn-lb-header__row">
			<h2 class="bn-lb-title"><?php esc_html_e( 'Leaderboard', 'buddynext' ); ?></h2>
		</div>
		<p class="bn-lb-subtitle">
			<?php
			/* translators: %s: the site's name for points, e.g. "Points" or "Coins". */
			echo esc_html( sprintf( __( 'This space\'s members, ranked by their %s across the community.', 'buddynext' ), $bn_points_label ) );
			?>
		</p>
		<?php else : ?>
		<div class="bn-lb-header__row">
			<h1 class="bn-lb-title"><?php esc_html_e( 'Leaderboard', 'buddynext' ); ?></h1>
			<span class="bn-badge" data-tone="success">
				<?php buddynext_icon( 'award' ); ?>
				<?php esc_html_e( 'Gamification', 'buddynext' ); ?>
			</span>
		</div>
		<p class="bn-lb-subtitle"><?php esc_html_e( 'Top contributors across this community.', 'buddynext' ); ?></p>
		<?php endif; ?>
	</header>

	<?php if ( $current_user_id && 0 === $bn_lb_space ) : ?>
		<!-- Hero strip — your-rank / points / level -->
		<section class="bn-lb-hero" aria-label="<?php esc_attr_e( 'Your stats', 'buddynext' ); ?>">
			<div class="bn-stat-grid">
				<div class="bn-stat">
					<span class="bn-stat__label">
						<span class="bn-lb-stat__icon" aria-hidden="true"><?php buddynext_icon( 'crown' ); ?></span>
						<?php
						// The rank comes from the selected tab while the points and level
						// beside it are all-time, so the rank names its period: "#2" next to
						// all-time points read as the member's overall standing.
						if ( 'week' === $period ) {
							esc_html_e( 'Your rank this week', 'buddynext' );
						} elseif ( 'month' === $period ) {
							esc_html_e( 'Your rank this month', 'buddynext' );
						} else {
							esc_html_e( 'Your rank all time', 'buddynext' );
						}
						?>
					</span>
					<span class="bn-stat__value">
						<?php echo $current_user_rank > 0 ? esc_html( '#' . number_format_i18n( $current_user_rank ) ) : esc_html__( 'Unranked', 'buddynext' ); ?>
					</span>
					<?php
					// Real rank movement for the viewer — the same per-row trend the
					// list below shows, not a hardcoded "No change". Falls back to flat
					// only when the viewer isn't in the fetched rows (outside the window).
					$bn_self_delta = (int) ( $rank_changes[ $current_user_id ] ?? 0 );
					$bn_self_trend = ( 0 === $bn_self_delta ) ? 'flat' : ( $bn_self_delta > 0 ? 'up' : 'down' );
					?>
					<span class="bn-stat__delta" data-trend="<?php echo esc_attr( $bn_self_trend ); ?>">
						<?php $bn_show_move( $bn_self_delta, false ); ?>
					</span>
				</div>

				<div class="bn-stat">
					<span class="bn-stat__label">
						<span class="bn-lb-stat__icon" aria-hidden="true"><?php buddynext_icon( 'zap' ); ?></span>
						<?php echo esc_html( \BuddyNext\Bridges\GamificationBridge::points_unit( $current_user_pts ) ); ?>
					</span>
					<span class="bn-stat__value">
						<?php echo esc_html( number_format_i18n( $current_user_pts ) ); ?>
					</span>
					<span class="bn-stat__delta" data-trend="flat">
						<?php
						// $current_user_pts is the member's lifetime total (not the
						// selected period), so the delta must read "All-time" - the old
						// "Earned {period}" label wrongly implied the tab's period value.
						esc_html_e( 'All-time', 'buddynext' );
						?>
					</span>
				</div>

				<div class="bn-stat">
					<span class="bn-stat__label">
						<span class="bn-lb-stat__icon" aria-hidden="true"><?php buddynext_icon( 'star' ); ?></span>
						<?php esc_html_e( 'Level', 'buddynext' ); ?>
					</span>
					<span class="bn-stat__value">
						<?php echo esc_html( '' !== $current_level_name ? $current_level_name : __( 'Unranked', 'buddynext' ) ); ?>
					</span>
					<span class="bn-stat__delta" data-trend="up">
						<?php
						if ( $is_max_level ) {
							esc_html_e( 'Top level reached', 'buddynext' );
						} else {
							/* translators: 1: points remaining with the site's name for points, e.g. "40 Points", 2: next level name. */
							echo esc_html( sprintf( __( '%1$s to %2$s', 'buddynext' ), \BuddyNext\Bridges\GamificationBridge::format_points( $level_remaining ), $next_level_name ) );
						}
						?>
					</span>
				</div>
			</div>

			<!-- Level meter -->
			<div class="bn-lb-level" aria-label="<?php esc_attr_e( 'Level progress', 'buddynext' ); ?>">
				<div class="bn-lb-level__head">
					<span class="bn-lb-level__label">
						<?php
						if ( $is_max_level ) {
							/* translators: 1: level name, 2: current points with the site's name for points, e.g. "1,200 Points". */
							echo esc_html( sprintf( __( '%1$s · %2$s (top level)', 'buddynext' ), $current_level_name, \BuddyNext\Bridges\GamificationBridge::format_points( $current_user_pts ) ) );
						} else {
							/* translators: 1: current level name, 2: next level name, 3: points earned, 4: next-level points with the site's name for points, e.g. "500 Points". */
							echo esc_html( sprintf( __( '%1$s → %2$s: %3$s / %4$s', 'buddynext' ), $current_level_name, $next_level_name, number_format_i18n( $bn_earned_pts ), \BuddyNext\Bridges\GamificationBridge::format_points( $next_level_min ) ) );
						}
						?>
					</span>
				</div>
				<div class="bn-progress" data-tone="accent" role="progressbar"
					aria-valuemin="0"
					aria-valuemax="100"
					aria-valuenow="<?php echo esc_attr( (string) $level_progress ); ?>">
					<div class="bn-progress__fill" style="width:<?php echo esc_attr( (string) $level_progress ); ?>%;"></div>
				</div>
			</div>
		</section>
	<?php endif; ?>

	<!-- Filter strip — period tabs + rank window select -->
	<div class="bn-lb-filters">
		<nav class="bn-lb-filters__tabs" aria-label="<?php esc_attr_e( 'Leaderboard period', 'buddynext' ); ?>">
			<div class="bn-tabs bn-lb-period" role="tablist">
				<?php
				foreach ( $period_tabs as $pkey => $plabel ) :
					// A new period is a new board: start at its top.
					$phref     = esc_url(
						add_query_arg(
							array(
								'period' => $pkey,
							),
							remove_query_arg( 'cursor' )
						)
					);
					$is_active = ( $pkey === $period );
					?>
					<a href="<?php echo $phref; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped via esc_url(). ?>"
						class="bn-tab"
						role="tab"
						aria-selected="<?php echo $is_active ? 'true' : 'false'; ?>">
						<?php echo esc_html( $plabel ); ?>
					</a>
				<?php endforeach; ?>
			</div>
		</nav>

		<div class="bn-lb-filters__select">
			<label class="bn-lb-filters__select-label" for="bn-lb-window">
				<?php esc_html_e( 'Show', 'buddynext' ); ?>
			</label>
			<select id="bn-lb-window" name="window" class="bn-select" data-wp-on--change="actions.setWindow">
				<?php foreach ( $allowed_windows as $bn_win ) : ?>
					<option value="<?php echo esc_attr( (string) $bn_win ); ?>" <?php selected( $window, $bn_win ); ?>>
						<?php
						/* translators: %d: number of top members shown. */
						echo esc_html( sprintf( __( 'Top %d', 'buddynext' ), $bn_win ) );
						?>
					</option>
				<?php endforeach; ?>
			</select>
		</div>
	</div>

	<?php if ( empty( $leaderboard ) ) : ?>
		<div class="bn-lb-empty">
			<span class="bn-lb-empty__icon" aria-hidden="true"><?php buddynext_icon( 'award' ); ?></span>
			<h2 class="bn-lb-empty__title"><?php esc_html_e( 'No leaderboard data yet', 'buddynext' ); ?></h2>
			<p class="bn-lb-empty__desc">
				<?php
				/* translators: %s: the site's name for points. */
				echo esc_html( sprintf( __( 'Start contributing to the community to earn %s and climb the ranks.', 'buddynext' ), $bn_points_label ) );
				?>
			</p>
		</div>
	<?php else : ?>

		<!-- Leaderboard list -->
		<h2 class="bn-sr-only" id="bn-lb-ranks" tabindex="-1"><?php esc_html_e( 'Ranked members', 'buddynext' ); ?></h2>
		<ol class="bn-lb-list" aria-labelledby="bn-lb-ranks" start="<?php echo esc_attr( (string) ( $bn_lb_offset + 1 ) ); ?>">
			<?php
			foreach ( $leaderboard as $idx => $row ) :
				$uid       = (int) ( $row['user_id'] ?? 0 );
				$rank      = (int) ( $row['rank'] ?? ( $idx + 1 ) );
				$is_self   = ( $current_user_id && $uid === $current_user_id );
				$user_data = $uid ? get_userdata( $uid ) : false;
				$display   = '' !== (string) ( $row['display_name'] ?? '' )
					? (string) $row['display_name']
					: ( $user_data ? $user_data->display_name : __( 'Unknown member', 'buddynext' ) );

				/*
				 * The @handle must be the slug the profile URL actually resolves on - the same one
				 * PageRouter::profile_url() uses (bn_profile_slug, else user_nicename). This printed
				 * user_login, which is a different field: it only LOOKS right because the two match
				 * on a fresh install. Change a member's profile slug and the leaderboard shows an
				 * @handle that does not resolve, next to a link that does.
				 */
				$bn_lb_slug    = $user_data ? \BuddyNext\Core\PageRouter::member_handle( (int) $uid ) : '';
				$handle        = '' !== $bn_lb_slug ? '@' . $bn_lb_slug : '';
				$avatar_url    = (string) ( $row['avatar_url'] ?? '' );
				$pts_formatted = number_format_i18n( (int) ( $row['points'] ?? 0 ) );
				$profile_url   = $user_data ? \BuddyNext\Core\PageRouter::profile_url( $uid ) : '#';
				$tone          = $rank_tone( $rank );
				$delta         = (int) ( $rank_changes[ $uid ] ?? 0 );
				$trend         = ( 0 === $delta ) ? 'flat' : ( $delta > 0 ? 'up' : 'down' );
				$ribbon        = $ribbon_by_user[ $uid ] ?? array();
				$ribbon_total  = (int) ( $ribbon_total_by[ $uid ] ?? 0 );
				$initials      = \BuddyNext\Profile\AvatarService::initials_for( $display );
				?>
				<li>
					<article class="bn-card bn-lb-row"
						data-interactive
						<?php echo $is_self ? 'data-self' : ''; ?>>
						<span class="bn-lb-row__rank"
							data-tone="<?php echo esc_attr( $tone ); ?>"
							aria-label="
							<?php
								// translators: %d: numeric rank position.
								echo esc_attr( sprintf( __( 'Rank %d', 'buddynext' ), $rank ) );
							?>
							">
							<?php echo esc_html( (string) $rank ); ?>
						</span>

						<div class="bn-lb-row__who">
							<?php
							// Prefer the avatar URL supplied by the gamification API;
							// fall back to WordPress get_avatar() for the user.
							$avatar_html = '';
							if ( '' !== $avatar_url ) {
								$avatar_html = sprintf(
									'<img src="%1$s" alt="%2$s" class="bn-avatar" width="72" height="72" loading="lazy" decoding="async" data-size="md" />',
									esc_url( $avatar_url ),
									esc_attr( $display )
								);
							} elseif ( $user_data ) {
								$avatar_html = get_avatar(
									$uid,
									72,
									'',
									$display,
									array(
										'class'      => 'bn-avatar',
										'extra_attr' => 'data-size="md"',
									)
								);
							}
							if ( '' !== $avatar_html ) {
								echo wp_kses(
									$avatar_html,
									array(
										'img' => array(
											'src'       => true,
											'srcset'    => true,
											'sizes'     => true,
											'alt'       => true,
											'class'     => true,
											'width'     => true,
											'height'    => true,
											'loading'   => true,
											'decoding'  => true,
											'data-size' => true,
										),
									)
								);
							} else {
								?>
								<span class="bn-avatar" data-size="md" aria-hidden="true"><?php echo esc_html( $initials ); ?></span>
								<?php
							}
							?>
							<div class="bn-lb-row__id">
								<a class="bn-lb-row__name" href="<?php echo esc_url( $profile_url ); ?>">
									<span class="bn-lb-row__name-text"><?php echo esc_html( $display ); ?></span>
									<?php if ( $is_self ) : ?>
										<span class="bn-lb-row__self-pill"><?php esc_html_e( 'You', 'buddynext' ); ?></span>
									<?php endif; ?>
								</a>
								<?php if ( '' !== $handle ) : ?>
									<span class="bn-lb-row__handle"><?php echo esc_html( $handle ); ?></span>
								<?php endif; ?>
							</div>
						</div>

						<?php if ( ! empty( $ribbon ) ) : ?>
							<div class="bn-lb-ribbon" aria-label="<?php esc_attr_e( 'Earned badges', 'buddynext' ); ?>">
								<?php
								$ribbon_shown = array_slice( $ribbon, 0, 3 );
								// From the member's full count: counting the 4-badge slice capped it at +1 (card 10343973232).
								$ribbon_extra = max( 0, $ribbon_total - count( $ribbon_shown ) );
								foreach ( $ribbon_shown as $b ) :
									$bname = isset( $b['name'] ) ? (string) $b['name'] : '';
									?>
									<span class="bn-tooltip-trigger" tabindex="0">
										<span class="bn-lb-ribbon__item" aria-hidden="true">
											<?php if ( ! empty( $b['image_url'] ) ) : ?>
												<img src="<?php echo esc_url( (string) $b['image_url'] ); ?>" alt="" />
											<?php else : ?>
												<?php buddynext_icon( 'award' ); ?>
											<?php endif; ?>
										</span>
										<span class="bn-tooltip" data-pos="top" role="tooltip">
											<?php echo esc_html( $bname ); ?>
										</span>
										<span class="screen-reader-text"><?php echo esc_html( $bname ); ?></span>
									</span>
								<?php endforeach; ?>
								<?php if ( $ribbon_extra > 0 ) : ?>
									<span class="bn-lb-ribbon__more" aria-label="<?php echo esc_attr( sprintf( /* translators: %d: number of badges not shown. */ _n( '%d more badge', '%d more badges', $ribbon_extra, 'buddynext' ), $ribbon_extra ) ); ?>">
										<?php
										// translators: %d: number of further items not shown.
										echo esc_html( sprintf( __( '+%d', 'buddynext' ), $ribbon_extra ) );
										?>
									</span>
								<?php endif; ?>
							</div>
						<?php else : ?>
							<span aria-hidden="true"></span>
						<?php endif; ?>

						<?php
						// A member who hides their level and points stays on the board with their rank; the figure is left off for everyone who may not see it.
						if ( \BuddyNext\Bridges\GamificationBridge::can_view_points( (int) $uid ) ) :
							?>
							<div class="bn-lb-row__points">
								<span class="bn-lb-row__points-val"><?php echo esc_html( $pts_formatted ); ?></span>
								<span class="bn-lb-row__points-unit"><?php echo esc_html( \BuddyNext\Bridges\GamificationBridge::points_unit( (int) ( $row['points'] ?? 0 ) ) ); ?></span>
							</div>
						<?php else : ?>
							<div class="bn-lb-row__points" aria-hidden="true"></div>
						<?php endif; ?>

						<?php if ( $is_self ) : ?>
							<span class="bn-lb-row__delta" data-trend="<?php echo esc_attr( $trend ); ?>">
								<?php $bn_show_move( $delta, true ); ?>
							</span>
							<?php
						else :
							?>
							<span class="bn-lb-row__cta">
								<?php
								// Standalone follow button: self-hydrates follow state and
								// wires to the buddynext/follow-button store (the
								// @buddynext/social-buttons module is enqueued on every BN
								// hub). Renders nothing for self / blocked rows, so the
								// dead hand-rolled button is no longer needed.
								buddynext_get_template(
									'partials/follow-button.php',
									array(
										'user_id'         => $uid,
										// All three resolved for the whole window above, so the
										// button runs no query of its own. Without these it
										// costs three per row.
										'known_blocked'   => (bool) ( $bn_lb_blocked_map[ $uid ] ?? false ),
										'known_following' => (bool) ( $bn_lb_following_map[ $uid ] ?? false ),
										'known_pending'   => (bool) ( $bn_lb_pending_map[ $uid ] ?? false ),
									)
								);
								?>
							</span>
						<?php endif; ?>
					</article>
				</li>
			<?php endforeach; ?>
		</ol>

		<?php
		if ( $bn_lb_paging && ( $bn_lb_has_more || $bn_lb_offset > 0 ) ) :
			$bn_lb_shown = count( $leaderboard );
			$bn_lb_pages = (int) ceil( max( 1, $bn_lb_total ) / $window );
			$bn_lb_pnum  = (int) floor( $bn_lb_offset / $window ) + 1;
			?>
			<nav class="bn-lb-pager" aria-label="<?php esc_attr_e( 'Leaderboard pages', 'buddynext' ); ?>">
				<p class="bn-lb-pager__status">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: first rank shown, 2: last rank shown, 3: total members on the board, 4: page number, 5: total pages. */
							__( 'Showing %1$s to %2$s of %3$s · Page %4$s of %5$s', 'buddynext' ),
							number_format_i18n( $bn_lb_offset + 1 ),
							number_format_i18n( $bn_lb_offset + $bn_lb_shown ),
							number_format_i18n( $bn_lb_total ),
							number_format_i18n( $bn_lb_pnum ),
							number_format_i18n( $bn_lb_pages )
						)
					);
					?>
				</p>
				<div class="bn-lb-pager__actions">
					<?php if ( $bn_lb_offset > 0 ) : ?>
						<a class="bn-btn" data-variant="ghost" href="<?php echo esc_url( remove_query_arg( 'cursor' ) . '#bn-lb-ranks' ); ?>"><?php esc_html_e( 'Top', 'buddynext' ); ?></a>
					<?php endif; ?>
					<?php if ( $bn_lb_has_more && '' !== $bn_lb_next ) : ?>
						<a class="bn-btn" data-variant="secondary" rel="next" href="<?php echo esc_url( add_query_arg( 'cursor', rawurlencode( $bn_lb_next ) ) . '#bn-lb-ranks' ); ?>"><?php esc_html_e( 'Next', 'buddynext' ); ?></a>
					<?php endif; ?>
				</div>
			</nav>
			<?php
		endif;

		// Your position — pinned when the viewer ranks below the visible page, so a
		// member at #5,000 still sees where they stand (and can jump to their
		// profile). Only when they are NOT already listed above, and not when a
		// later page has already passed them (they are above it, on an earlier page).
		$bn_lb_last_rank = empty( $leaderboard ) ? 0 : (int) ( end( $leaderboard )['rank'] ?? 0 );
		if ( $current_user_id && $current_user_rank > 0 && ! $bn_self_in_list && $current_user_rank > $bn_lb_last_rank ) :
			$bn_self_user   = get_userdata( $current_user_id );
			$bn_self_name   = $bn_self_user ? $bn_self_user->display_name : __( 'You', 'buddynext' );
			$bn_self_url    = \BuddyNext\Core\PageRouter::profile_url( $current_user_id );
			$bn_self_avatar = get_avatar(
				$current_user_id,
				72,
				'',
				$bn_self_name,
				array(
					'class'      => 'bn-avatar',
					'extra_attr' => 'data-size="md"',
				)
			);
			?>
			<div class="bn-lb-yourpos">
				<span class="bn-lb-yourpos__label"><?php esc_html_e( 'Your position', 'buddynext' ); ?></span>
				<ol class="bn-lb-list" start="<?php echo esc_attr( (string) $current_user_rank ); ?>">
					<li>
						<article class="bn-card bn-lb-row" data-interactive data-self>
							<span class="bn-lb-row__rank" data-tone="ink">
								<?php echo esc_html( '#' . number_format_i18n( $current_user_rank ) ); ?>
							</span>
							<div class="bn-lb-row__who">
								<?php
								echo wp_kses(
									$bn_self_avatar,
									array(
										'img' => array(
											'src'       => true,
											'srcset'    => true,
											'sizes'     => true,
											'alt'       => true,
											'class'     => true,
											'width'     => true,
											'height'    => true,
											'loading'   => true,
											'decoding'  => true,
											'data-size' => true,
										),
									)
								);
								?>
								<div class="bn-lb-row__id">
									<a class="bn-lb-row__name" href="<?php echo esc_url( $bn_self_url ); ?>">
										<?php echo esc_html( $bn_self_name ); ?>
										<span class="bn-lb-row__self-pill"><?php esc_html_e( 'You', 'buddynext' ); ?></span>
									</a>
								</div>
							</div>
							<span aria-hidden="true"></span>
							<div class="bn-lb-row__points">
								<span class="bn-lb-row__points-val"><?php echo esc_html( number_format_i18n( $bn_self_pts ) ); ?></span>
								<span class="bn-lb-row__points-unit"><?php echo esc_html( \BuddyNext\Bridges\GamificationBridge::points_unit( $bn_self_pts ) ); ?></span>
							</div>
							<span aria-hidden="true"></span>
						</article>
					</li>
				</ol>
			</div>
			<?php
		endif;
		?>

	<?php endif; // End: leaderboard data check. ?>

	<!-- Your-stats widgets: a responsive row (badges · streak) that fills
		the width instead of three full-width blocks with dead space beside them.
		A signed-in member's own stats, on the site board only: a visitor has none,
		and a Space board is about that Space's members. -->
	<?php if ( $current_user_id && 0 === $bn_lb_space ) : ?>
	<aside class="bn-lb-widgets" aria-label="<?php esc_attr_e( 'Your gamification widgets', 'buddynext' ); ?>">

		<!-- Your Badges -->
		<div class="bn-widget">
			<div class="bn-widget-title">
				<?php buddynext_icon( 'award' ); ?>
				<?php esc_html_e( 'Your Badges', 'buddynext' ); ?>
			</div>
			<?php if ( ! empty( $user_badges ) ) : ?>
				<div class="bn-lb-badges-grid">
					<?php
					foreach ( $user_badges as $badge ) :
						$badge_name = isset( $badge['name'] ) ? (string) $badge['name'] : '';
						$badge_img  = isset( $badge['image_url'] ) ? (string) $badge['image_url'] : '';
						?>
						<div class="bn-lb-badge-cell" title="<?php echo esc_attr( $badge_name ); ?>">
							<?php if ( '' !== $badge_img ) : ?>
								<img src="<?php echo esc_url( $badge_img ); ?>" alt="<?php echo esc_attr( $badge_name ); ?>" />
							<?php else : ?>
								<?php buddynext_icon( 'award' ); ?>
							<?php endif; ?>
							<span class="bn-lb-badge-cell__name"><?php echo esc_html( $badge_name ); ?></span>
						</div>
					<?php endforeach; ?>
				</div>
				<div class="bn-lb-badge-hint">
					<?php
					// translators: %d: number of badges earned.
					echo esc_html( sprintf( _n( '%d badge earned', '%d badges earned', $user_badge_total, 'buddynext' ), $user_badge_total ) );
					?>
				</div>
			<?php else : ?>
				<p class="bn-lb-badge-hint">
					<?php esc_html_e( 'Earn your first badge by contributing to the community.', 'buddynext' ); ?>
				</p>
			<?php endif; ?>
		</div>

		<!-- Your Streak -->
		<div class="bn-widget">
			<div class="bn-widget-title">
				<?php buddynext_icon( 'zap' ); ?>
				<?php esc_html_e( 'Your Streak', 'buddynext' ); ?>
			</div>
			<?php if ( $current_streak > 0 || $longest_streak > 0 ) : ?>
				<div class="bn-stat-grid">
					<div class="bn-stat">
						<span class="bn-stat__label"><?php esc_html_e( 'Current', 'buddynext' ); ?></span>
						<span class="bn-stat__value">
							<?php
							// translators: %s: number of days.
							echo esc_html( sprintf( _n( '%s day', '%s days', $current_streak, 'buddynext' ), number_format_i18n( $current_streak ) ) );
							?>
						</span>
					</div>
					<div class="bn-stat">
						<span class="bn-stat__label"><?php esc_html_e( 'Longest', 'buddynext' ); ?></span>
						<span class="bn-stat__value">
							<?php
							// translators: %s: number of days.
							echo esc_html( sprintf( _n( '%s day', '%s days', $longest_streak, 'buddynext' ), number_format_i18n( $longest_streak ) ) );
							?>
						</span>
					</div>
				</div>
			<?php else : ?>
				<p class="bn-lb-badge-hint">
					<?php esc_html_e( 'Stay active each day to build your streak.', 'buddynext' ); ?>
				</p>
			<?php endif; ?>
		</div>

	</aside>
	<?php endif; ?>

</div><!-- /.bn-lb-shell -->

<?php
/**
 * Fires after the leaderboard inner content.
 */
do_action( 'buddynext_leaderboard_after' );
?>
