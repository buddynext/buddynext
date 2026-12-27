<?php
/**
 * Template: Space Moderation Panel
 *
 * Shows open reports, pending member requests, removed content, and the
 * moderation activity log scoped to a single space. Composes from v2
 * primitives (.bn-card, .bn-tabs, .bn-stat, .bn-badge, .bn-avatar,
 * .bn-btn) — no bespoke design language.
 *
 * Expected context var (set by template loader):
 *   $space_id (int) — the current space's primary key.
 *
 * @package BuddyNext
 * @since   1.0.0
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use BuddyNext\Moderation\ModerationService;
use BuddyNext\Moderation\ModerationLogService;
use BuddyNext\Profile\AvatarService;
use BuddyNext\Spaces\SpaceMemberService;
use BuddyNext\Spaces\SpaceService;

// ── Resolve space ─────────────────────────────────────────────────────────────

$space_id = isset( $space_id ) ? absint( $space_id ) : 0;

if ( ! $space_id ) {
	wp_die( esc_html__( 'Space not found.', 'buddynext' ), '', array( 'response' => 404 ) );
}

// ── Permission gate ───────────────────────────────────────────────────────────

if ( ! buddynext_can( get_current_user_id(), 'buddynext-spaces/moderate', array( 'space_id' => $space_id ) ) ) {
	buddynext_get_template(
		'parts/space-no-access.php',
		array(
			'space_id' => $space_id,
			'surface'  => 'moderate',
		)
	);
	return;
}

// Canonical hydrate via SpaceService (no SQL here); cast to object for the
// header markup below which reads $space->name / ->slug / ->type / ->member_count.
$bn_mod_svc     = new ModerationService();
$bn_mod_log_svc = new ModerationLogService();
$bn_member_svc  = new SpaceMemberService();
// A site moderator may warn anyone; a space-only moderator only this space's members.
$bn_mod_site_mod = buddynext_can( get_current_user_id(), 'buddynext-moderation/review-queue' );
$bn_space_row    = ( new SpaceService() )->get( $space_id );

if ( null === $bn_space_row ) {
	wp_die( esc_html__( 'Space not found.', 'buddynext' ), '', array( 'response' => 404 ) );
}
$space = (object) $bn_space_row;

// ── Active filter tab ─────────────────────────────────────────────────────────

$mod_tab = isset( $_GET['bn_mtab'] ) ? sanitize_key( wp_unslash( $_GET['bn_mtab'] ) ) : 'reports'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

$allowed_mod_tabs = array( 'reports', 'pending', 'log' );
if ( ! in_array( $mod_tab, $allowed_mod_tabs, true ) ) {
	$mod_tab = 'reports';
}

// ── Stats ─────────────────────────────────────────────────────────────────────
// All counts come from the moderation services so the template holds no SQL.

// Open reports for this space (distinct reported-content groups — matches the list).
$open_reports_count = $bn_mod_svc->count_open_reports_for_space( $space_id );

// Pending member requests for this space.
$pending_count = $bn_member_svc->count_pending_requests( $space_id );

// Members warned this week — scoped, action-filtered, dated log read.
$warned_this_week = (int) ( $bn_mod_log_svc->get_log(
	array(
		'space_id' => $space_id,
		'action'   => 'warn',
		'since'    => '-7 days',
		'per_page' => 1,
	)
)['total'] ?? 0 );

// Total actions all time for this space.
$total_actions = (int) ( $bn_mod_log_svc->get_log(
	array(
		'space_id' => $space_id,
		'per_page' => 1,
	)
)['total'] ?? 0 );

// ── Fetch the active tab's page ───────────────────────────────────────────────
// Each tab pages by ?mpage= like the Community Admin queue, from the totals above
// (COUNT queries, never row counts). The page is clamped so a moderator who clears
// the last page lands on the new last one instead of an empty list.
$bn_mod_per_page = 20;
$bn_mod_totals   = array(
	'reports' => $open_reports_count,
	'pending' => $pending_count,
	'log'     => $total_actions,
);
$bn_mod_pages    = (int) max( 1, ceil( $bn_mod_totals[ $mod_tab ] / $bn_mod_per_page ) );
$bn_mod_page     = isset( $_GET['mpage'] ) ? min( $bn_mod_pages, max( 1, (int) $_GET['mpage'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

// get_queue() consolidates per-content reports, enriches user reports with
// strike count / offender name, and scopes by space_ids — replacing the
// hand-rolled aggregation + strike subqueries this template used to assemble.
$open_reports = 'reports' === $mod_tab
	? $bn_mod_svc->get_queue(
		array(
			'space_ids' => array( $space_id ),
			'enrich'    => true,
			'per_page'  => $bn_mod_per_page,
			'page'      => $bn_mod_page,
		)
	)['items']
	: array();

// get_pending_requests() returns user_id + requested_at; resolve display names
// via WP core get_userdata() (no SQL) for the bounded list.
$pending_members = 'pending' === $mod_tab
	? $bn_member_svc->get_pending_requests( $space_id, $bn_mod_per_page, ( $bn_mod_page - 1 ) * $bn_mod_per_page )
	: array();

$mod_log = 'log' === $mod_tab
	? $bn_mod_log_svc->get_log(
		array(
			'space_id' => $space_id,
			'per_page' => $bn_mod_per_page,
			'page'     => $bn_mod_page,
		)
	)['items']
	: array();

// ── Helpers ───────────────────────────────────────────────────────────────────

if ( ! function_exists( 'bn_report_priority' ) ) {
	/**
	 * Return a report priority tone based on reporter count.
	 *
	 * @param int $count Number of reporters.
	 * @return string Tone slug ('danger', 'warn', or 'info').
	 */
	function bn_report_priority( int $count ): string {
		if ( $count >= 3 ) {
			return 'danger';
		} elseif ( $count >= 2 ) {
			return 'warn';
		}
		return 'info';
	}
}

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

$space_url    = buddynext_space_url( $space->slug ?? '' );
$mod_base_url = buddynext_space_moderation_url( $space->slug ?? '' );
$member_fmt   = number_format_i18n( (int) $space->member_count );
$current_uid  = get_current_user_id();

// Privacy badge tone + label — single source via the space-type registry.
$mod_type    = (string) ( $space->type ?? 'open' );
$mod_privacy = array(
	'tone'  => \BuddyNext\Spaces\SpaceTypeRegistry::instance()->tone( $mod_type ),
	'label' => \BuddyNext\Spaces\SpaceTypeRegistry::instance()->label( $mod_type ),
);
?>
<div
	class="bn-sh-stack bn-space-mod"
	data-wp-interactive="buddynext/spaces"
	data-wp-context='{"restNonce":"<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>","restUrl":"<?php echo esc_attr( rest_url( 'buddynext/v1/' ) ); ?>"}'
	data-space-id="<?php echo esc_attr( (string) $space_id ); ?>"
>

	<!-- Unified space header + nav bar (same as every other space tab). -->
	<?php
	buddynext_get_template(
		'parts/space-header.php',
		array(
			'space_id'   => $space_id,
			'active_tab' => 'moderation',
		)
	);
	// Uniform right rail (same cards as every other space tab).
	\BuddyNext\Sidebar\Surface::set(
		'space',
		array(
			'space_id'   => $space_id,
			'viewer_id'  => $current_uid,
			'active_tab' => 'moderation',
		)
	);
	?>

	<!-- Moderation sub-filter (Reports / Pending / Activity log) as a sub-nav. -->
	<nav class="bn-subnav bn-space-mod__filter" role="tablist" aria-label="<?php esc_attr_e( 'Moderation filter', 'buddynext' ); ?>">
		<a class="bn-subnav__item" role="tab" href="<?php echo esc_url( add_query_arg( 'bn_mtab', 'reports', $mod_base_url ) ); ?>" aria-selected="<?php echo ( 'reports' === $mod_tab ) ? 'true' : 'false'; ?>">
			<span class="bn-subnav__label"><?php esc_html_e( 'Reports', 'buddynext' ); ?></span>
			<?php
			if ( $open_reports_count > 0 ) :
				?>
				<span class="bn-subnav__count" data-bn-open-reports><?php echo esc_html( (string) $open_reports_count ); ?></span><?php endif; ?>
		</a>
		<a class="bn-subnav__item" role="tab" href="<?php echo esc_url( add_query_arg( 'bn_mtab', 'pending', $mod_base_url ) ); ?>" aria-selected="<?php echo ( 'pending' === $mod_tab ) ? 'true' : 'false'; ?>">
			<span class="bn-subnav__label"><?php esc_html_e( 'Pending members', 'buddynext' ); ?></span>
			<?php
			if ( $pending_count > 0 ) :
				?>
				<span class="bn-subnav__count" data-bn-pending-count="<?php echo esc_attr( (string) $pending_count ); ?>"><?php echo esc_html( (string) $pending_count ); ?></span><?php endif; ?>
		</a>
		<a class="bn-subnav__item" role="tab" href="<?php echo esc_url( add_query_arg( 'bn_mtab', 'log', $mod_base_url ) ); ?>" aria-selected="<?php echo ( 'log' === $mod_tab ) ? 'true' : 'false'; ?>">
			<span class="bn-subnav__label"><?php esc_html_e( 'Activity log', 'buddynext' ); ?></span>
		</a>
	</nav>

	<div class="bn-space-mod__shell">

		<!-- Stat tiles -->
		<div class="bn-stat-grid bn-space-mod__stats" role="list">
			<div class="bn-stat" role="listitem">
				<div class="bn-stat__label"><?php esc_html_e( 'Open reports', 'buddynext' ); ?></div>
				<div class="bn-stat__value" data-bn-open-reports><?php echo esc_html( (string) $open_reports_count ); ?></div>
			</div>
			<div class="bn-stat" role="listitem">
				<div class="bn-stat__label"><?php esc_html_e( 'Pending member requests', 'buddynext' ); ?></div>
				<div class="bn-stat__value" data-bn-pending-count="<?php echo esc_attr( (string) $pending_count ); ?>"><?php echo esc_html( (string) $pending_count ); ?></div>
			</div>
			<div class="bn-stat" role="listitem">
				<div class="bn-stat__label"><?php esc_html_e( 'Members warned (7d)', 'buddynext' ); ?></div>
				<div class="bn-stat__value"><?php echo esc_html( (string) $warned_this_week ); ?></div>
			</div>
			<div class="bn-stat" role="listitem">
				<div class="bn-stat__label"><?php esc_html_e( 'Actions taken (all time)', 'buddynext' ); ?></div>
				<div class="bn-stat__value"><?php echo esc_html( (string) $total_actions ); ?></div>
			</div>
		</div>

		<!-- Content + sidebar -->
		<div class="bn-space-mod__content">

			<div class="bn-space-mod__main">

				<?php if ( 'reports' === $mod_tab ) : ?>

					<?php if ( empty( $open_reports ) ) : ?>
						<div class="bn-card bn-space-mod__empty">
							<span class="bn-space-mod__empty-icon" aria-hidden="true"><?php buddynext_icon( 'check-circle' ); ?></span>
							<p class="bn-space-mod__empty-title"><?php esc_html_e( 'No open reports', 'buddynext' ); ?></p>
							<p class="bn-space-mod__empty-desc"><?php esc_html_e( 'This space has no reports requiring attention.', 'buddynext' ); ?></p>
						</div>

					<?php else : ?>

						<?php // Nested Interactivity root: the report-action buttons below bind to the buddynext/moderation store (enqueued for this sub-route), not the page's buddynext/spaces store. restNonce/restUrl here merge into each report card's context. ?>
						<div
							data-wp-interactive="buddynext/moderation"
							data-wp-context='{"restNonce":"<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>","restUrl":"<?php echo esc_attr( rest_url( 'buddynext/v1/' ) ); ?>"}'
						>
						<?php $bn_space_cw = new \BuddyNext\Moderation\ModerationService(); ?>
						<?php foreach ( $open_reports as $report ) : ?>
							<?php
							// The member the row's user-level actions (Warn, Remove from
							// space) act on: the report's OFFENDER, resolved by the
							// service's enrich pass — the reported user for a 'user'
							// report, the author/sender for reported content. Never
							// object_id: on a post report that is the post's id, which
							// would warn or eject whichever member happens to share it.
							$reported_uid = (int) ( $report['offender_id'] ?? 0 );
							$r_name       = ! empty( $report['offender_name'] )
								? (string) $report['offender_name']
								: __( 'Unknown', 'buddynext' );
							$r_avatar_url = $reported_uid > 0 ? get_avatar_url( $reported_uid, array( 'size' => 80 ) ) : '';
							$r_count      = (int) ( $report['reporter_count'] ?? 1 );
							$r_strikes    = (int) ( $report['strikes_count'] ?? 0 );
							$r_reason     = (string) ( $report['reason'] ?? '' );
							$r_time       = ! empty( $report['created_at'] ) ? bn_time_diff( (string) $report['created_at'] ) : '';
							$r_tone       = bn_report_priority( $r_count );
							$r_id         = (int) ( $report['id'] ?? 0 );
							// Content-warning state (post reports only) for the shared CW control.
							// Member actions only where the server will accept them: a space-only
							// moderator may warn / remove MEMBERS of this space (ModerationService::warn),
							// a site moderator may warn anyone; nobody removes the owner or themselves.
							// ponytail: one role lookup per row, bounded by the 20-report page.
							$r_role      = $reported_uid > 0 ? (string) $bn_member_svc->get_role( $space_id, $reported_uid ) : '';
							$r_is_member = in_array( $r_role, array( 'member', 'moderator' ), true ) && get_current_user_id() !== $reported_uid && ! buddynext_service( 'roles' )->outranks( $reported_uid, get_current_user_id() );
							$r_can_warn  = $reported_uid > 0 && get_current_user_id() !== $reported_uid && ( $r_is_member || 'owner' === $r_role || $bn_mod_site_mod ) && ! buddynext_service( 'roles' )->outranks( $reported_uid, get_current_user_id() );
							$r_obj_type  = (string) ( $report['object_type'] ?? '' );
							$r_obj_id    = (int) ( $report['object_id'] ?? 0 );
							// What was reported, read by the same helpers as the site-wide queues.
							$r_content  = \BuddyNext\Core\ObjectLabels::excerpt( $r_obj_type, $r_obj_id );
							$r_content  = '' !== $r_content ? $r_content : buddynext_object_label( $r_obj_type, $r_obj_id );
							$r_view_url = false === \BuddyNext\Core\ObjectLabels::exists( $r_obj_type, $r_obj_id ) ? '' : \BuddyNext\Core\ObjectLabels::view_url( $r_obj_type, $r_obj_id );
							$r_cw       = ( 'post' === $r_obj_type && $r_obj_id > 0 ) ? $bn_space_cw->get_post_content_warning( $r_obj_id ) : null;
							$r_cw_has   = (bool) ( $r_cw['has_warning'] ?? false );
							$r_cw_type  = (string) ( $r_cw['warning_type'] ?? '' );
							if ( '' === $r_cw_type ) {
								$r_cw_type = 'nsfw';
							}
							?>
							<article
								class="bn-card bn-space-mod__report"
								data-wp-key="report-<?php echo (int) $r_id; ?>"
								data-tone="<?php echo esc_attr( $r_tone ); ?>"
								data-wp-context='{"reportId":<?php echo (int) $r_id; ?>,"userId":<?php echo (int) $reported_uid; ?>,"spaceId":<?php echo (int) $space_id; ?>,"objectId":<?php echo (int) $r_obj_id; ?>,"objectType":"<?php echo esc_js( $r_obj_type ); ?>","cwType":"<?php echo esc_js( $r_cw_type ); ?>","cwHasWarning":<?php echo $r_cw_has ? 'true' : 'false'; ?>,"moreMenuOpen":false}'
							>
								<div class="bn-space-mod__report-head">
									<span class="bn-avatar" data-size="md" aria-hidden="true">
										<?php if ( $r_avatar_url ) : ?>
											<img src="<?php echo esc_url( $r_avatar_url ); ?>" alt="" loading="lazy">
										<?php else : ?>
											<?php echo esc_html( AvatarService::initials_for( $r_name ) ); ?>
										<?php endif; ?>
									</span>

									<div class="bn-space-mod__report-who">
										<div class="bn-space-mod__report-name"><?php echo esc_html( $r_name ); ?></div>
										<div class="bn-space-mod__report-meta">
											<?php if ( $r_strikes > 0 ) : ?>
												<?php
												printf(
													/* translators: %d: number of strikes. */
													esc_html( _n( '%d strike', '%d strikes', $r_strikes, 'buddynext' ) ),
													absint( $r_strikes )
												);
												?>
												<span aria-hidden="true">&middot;</span>
											<?php endif; ?>
											<?php
											// The author's real standing in this space, from the same role lookup the
											// row's actions use - never a blanket "member" (card 10343760182).
											$r_standing = array(
												'owner'  => __( 'owner of this space', 'buddynext' ),
												'moderator' => __( 'moderator of this space', 'buddynext' ),
												'member' => __( 'member of this space', 'buddynext' ),
											);
											?>
											<span><?php echo esc_html( $r_standing[ (string) $r_role ] ?? __( 'not a member', 'buddynext' ) ); ?></span>
											<?php if ( $r_time ) : ?>
												<span aria-hidden="true">&middot;</span>
												<span><?php echo esc_html( $r_time ); ?></span>
											<?php endif; ?>
										</div>
									</div>

									<?php if ( ! empty( $r_reason ) ) : ?>
										<?php
										// One list of report-reason labels, in ModerationService.
										$bn_mod_reason_label = \BuddyNext\Moderation\ModerationService::reason_label( (string) $r_reason );
										?>
										<span class="bn-badge" data-tone="<?php echo esc_attr( $r_tone ); ?>"><?php echo esc_html( $bn_mod_reason_label ); ?></span>
									<?php endif; ?>
									<span class="bn-badge" data-tone="default">
										<?php
										printf(
											/* translators: %d: number of reports. */
											esc_html( _n( '%d report', '%d reports', $r_count, 'buddynext' ) ),
											absint( $r_count )
										);
										?>
									</span>
									<?php if ( 'escalated' === (string) ( $report['status'] ?? '' ) ) : ?>
										<span class="bn-badge" data-tone="warn"><?php esc_html_e( 'Escalated', 'buddynext' ); ?></span>
									<?php endif; ?>
								</div>

								<div class="bn-space-mod__report-body">
									<blockquote class="bn-space-mod__report-quote">
										<?php echo esc_html( buddynext_trim_words( $r_content, 30 ) ); ?>
										<?php if ( '' !== $r_view_url ) : ?>
											<a href="<?php echo esc_url( $r_view_url ); ?>" target="_blank" rel="noopener"><?php echo esc_html( \BuddyNext\Core\ObjectLabels::view_label( $r_obj_type ) ); ?></a>
										<?php endif; ?>
									</blockquote>

									<?php if ( $r_count > 0 ) : ?>
										<p class="bn-space-mod__report-summary">
											<?php
											printf(
												/* translators: %d is the reporter count. */
												esc_html( _n( '%d member from this space reported this.', '%d members from this space reported this.', $r_count, 'buddynext' ) ),
												absint( $r_count )
											);
											?>
										</p>
									<?php endif; ?>

									<div class="bn-space-mod__report-actions">
										<?php // Primary actions inline; the rest in "More" - the same split as Community Admin and wp-admin (card 10331285055). ?>
										<button
											type="button"
											class="bn-btn"
											data-variant="secondary"
											data-size="sm"
											data-wp-on--click="actions.dismissReport"
											data-report-id="<?php echo esc_attr( (string) $r_id ); ?>"
										><?php buddynext_icon( 'check' ); ?> <?php esc_html_e( 'Dismiss', 'buddynext' ); ?></button>

										<?php if ( in_array( $r_obj_type, \BuddyNext\Moderation\ModerationService::removable_types(), true ) ) : ?>
										<button
											type="button"
											class="bn-btn"
											data-variant="danger"
											data-size="sm"
											data-wp-on--click="actions.removeContent"
											data-report-id="<?php echo esc_attr( (string) $r_id ); ?>"
										><?php buddynext_icon( 'trash' ); ?> <?php esc_html_e( 'Remove content', 'buddynext' ); ?></button>
										<?php endif; ?>

										<?php $r_can_cw = 'post' === $r_obj_type && buddynext_can( get_current_user_id(), 'buddynext-moderation/review-queue' ); ?>
										<?php if ( $r_can_warn || $r_can_cw || $r_is_member ) : ?>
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
											><?php buddynext_icon( 'more-horizontal' ); ?></button>
											<div class="bn-ca-more-menu" role="menu">
												<?php // Member-level actions only exist when the report has a resolvable offender - never a control bound to user id 0, where the store's handlers early-return. ?>
												<?php if ( $r_can_warn ) : ?>
													<button type="button" class="bn-ca-more-menu-item" role="menuitem" data-wp-on--click="actions.warnMember" data-report-id="<?php echo esc_attr( (string) $r_id ); ?>" data-user-id="<?php echo esc_attr( (string) $reported_uid ); ?>"><?php esc_html_e( 'Warn', 'buddynext' ); ?></button>
												<?php endif; ?>
												<?php // A content warning is a site moderator's call (the service and the REST route both require it), so the control is not offered to someone who only moderates this space. ?>
												<?php if ( $r_can_cw ) : ?>
													<div class="bn-ca-more-menu-item bn-ca-more-menu-item--cw">
														<?php
														buddynext_get_template(
															'parts/moderation-cw-control.php',
															array(
																'cw_type' => $r_cw_type,
																'cw_has'  => $r_cw_has,
															)
														);
														?>
													</div>
												<?php endif; ?>
												<?php if ( $r_is_member ) : ?>
													<button type="button" class="bn-ca-more-menu-item bn-ca-more-menu-item--danger" role="menuitem"
														data-wp-on--click="actions.removeFromSpace"
														data-report-id="<?php echo esc_attr( (string) $r_id ); ?>"
														data-user-id="<?php echo esc_attr( (string) $reported_uid ); ?>"
														data-space-id="<?php echo esc_attr( (string) $space_id ); ?>"
														data-bn-confirm-title="<?php echo esc_attr( __( 'Remove this member from the space?', 'buddynext' ) ); ?>"
														data-bn-confirm="<?php echo esc_attr( __( 'This does not suspend their platform account.', 'buddynext' ) ); ?>"
														data-bn-confirm-ok="<?php echo esc_attr( __( 'Remove', 'buddynext' ) ); ?>"
													><?php esc_html_e( 'Remove member from space', 'buddynext' ); ?></button>
												<?php endif; ?>
											</div>
										</div>
										<?php endif; ?>
									</div>

									<?php if ( $r_is_member ) : ?>
									<p class="bn-space-mod__report-note">
										<?php
										// Only where "Remove member from space" is actually offered.
										// translators: %s is the space name.
										printf( esc_html__( '"Remove member from space" removes this member from %s only; it does not suspend their platform account.', 'buddynext' ), '<strong>' . esc_html( $space->name ?? '' ) . '</strong>' );
										?>
									</p>
									<?php endif; ?>
								</div>
							</article>
						<?php endforeach; ?>
						</div>

						<?php
						buddynext_get_template(
							'parts/pagination.php',
							array(
								'current'    => $bn_mod_page,
								'total'      => $bn_mod_pages,
								'query_var'  => 'mpage',
								'aria_label' => __( 'Report pages', 'buddynext' ),
							)
						);
						?>

					<?php endif; ?>

				<?php elseif ( 'pending' === $mod_tab ) : ?>

					<?php if ( empty( $pending_members ) ) : ?>
						<div class="bn-card bn-space-mod__empty">
							<span class="bn-space-mod__empty-icon" aria-hidden="true"><?php buddynext_icon( 'users' ); ?></span>
							<p class="bn-space-mod__empty-title"><?php esc_html_e( 'No pending requests', 'buddynext' ); ?></p>
							<p class="bn-space-mod__empty-desc"><?php esc_html_e( 'All join requests have been reviewed.', 'buddynext' ); ?></p>
						</div>

					<?php else : ?>

						<div class="bn-card bn-space-mod__list">
							<header class="bn-space-mod__list-head">
								<h2 class="bn-space-mod__list-title">
									<?php buddynext_icon( 'users' ); ?> <?php esc_html_e( 'Pending member requests', 'buddynext' ); ?>
								</h2>
								<span class="bn-badge" data-tone="default" data-bn-pending-count="<?php echo esc_attr( (string) $pending_count ); ?>" data-bn-pending-label>
									<?php
									printf(
										/* translators: %s is the pending count. */
										esc_html__( '%s awaiting approval', 'buddynext' ),
										esc_html( number_format_i18n( $pending_count ) )
									);
									?>
								</span>
							</header>

							<ul class="bn-space-mod__pending-list" role="list">
								<?php foreach ( $pending_members as $pm ) : ?>
									<?php
									$pm_uid    = (int) ( $pm['user_id'] ?? 0 );
									$pm_user   = $pm_uid ? get_userdata( $pm_uid ) : false;
									$pm_name   = ( $pm_user instanceof WP_User ) ? $pm_user->display_name : __( 'Member', 'buddynext' );
									$pm_avatar = get_avatar_url( $pm_uid, array( 'size' => 80 ) );
									$pm_time   = ! empty( $pm['requested_at'] ) ? bn_time_diff( (string) $pm['requested_at'] ) : '';
									?>
									<li class="bn-space-mod__pending-row" role="listitem">
										<span class="bn-avatar" data-size="md" aria-hidden="true">
											<?php if ( $pm_avatar ) : ?>
												<img src="<?php echo esc_url( $pm_avatar ); ?>" alt="" loading="lazy">
											<?php else : ?>
												<?php echo esc_html( AvatarService::initials_for( (string) $pm_name ) ); ?>
											<?php endif; ?>
										</span>
										<div class="bn-space-mod__pending-info">
											<div class="bn-space-mod__pending-name"><?php echo esc_html( $pm_name ); ?></div>
											<div class="bn-space-mod__pending-meta"><?php esc_html_e( 'Requested', 'buddynext' ); ?> <?php echo esc_html( $pm_time ); ?></div>
										</div>
										<div class="bn-space-mod__pending-actions">
											<button
												type="button"
												class="bn-btn"
												data-variant="primary"
												data-size="sm"
												data-wp-on--click="actions.approveJoinRequest"
												data-user-id="<?php echo esc_attr( (string) $pm_uid ); ?>"
												data-space-id="<?php echo esc_attr( (string) $space_id ); ?>"
											><?php esc_html_e( 'Approve', 'buddynext' ); ?></button>
											<button
												type="button"
												class="bn-btn"
												data-variant="ghost"
												data-size="sm"
												data-wp-on--click="actions.declineJoinRequest"
												data-user-id="<?php echo esc_attr( (string) $pm_uid ); ?>"
												data-space-id="<?php echo esc_attr( (string) $space_id ); ?>"
											><?php esc_html_e( 'Decline', 'buddynext' ); ?></button>
										</div>
									</li>
								<?php endforeach; ?>
							</ul>
						</div>

						<?php
						buddynext_get_template(
							'parts/pagination.php',
							array(
								'current'    => $bn_mod_page,
								'total'      => $bn_mod_pages,
								'query_var'  => 'mpage',
								'aria_label' => __( 'Join request pages', 'buddynext' ),
							)
						);
						?>

					<?php endif; ?>

				<?php elseif ( 'log' === $mod_tab ) : ?>

					<?php if ( empty( $mod_log ) ) : ?>
						<div class="bn-card bn-space-mod__empty">
							<span class="bn-space-mod__empty-icon" aria-hidden="true"><?php buddynext_icon( 'copy' ); ?></span>
							<p class="bn-space-mod__empty-title"><?php esc_html_e( 'No activity yet', 'buddynext' ); ?></p>
							<p class="bn-space-mod__empty-desc"><?php esc_html_e( 'Moderation activity will appear here as it happens.', 'buddynext' ); ?></p>
						</div>
					<?php else : ?>
						<div class="bn-card bn-space-mod__list">
							<header class="bn-space-mod__list-head">
								<h2 class="bn-space-mod__list-title">
									<?php buddynext_icon( 'copy' ); ?>
									<?php
									// translators: %s is the space name.
									printf( esc_html__( 'Recent moderation activity: %s', 'buddynext' ), esc_html( $space->name ?? '' ) );
									?>
								</h2>
							</header>
							<ul class="bn-space-mod__log-list" role="list">
								<?php foreach ( $mod_log as $log ) : ?>
									<?php
									$log_action     = (string) ( $log['action'] ?? '' );
									$log_note       = trim( (string) ( $log['note'] ?? '' ) );
									$log_time       = ! empty( $log['created_at'] ) ? bn_time_diff( (string) $log['created_at'] ) : '';
									$log_actor_id   = (int) ( $log['actor_id'] ?? 0 );
									$log_is_me      = ( $log_actor_id === $current_uid );
									$log_actor      = ( ! $log_is_me && $log_actor_id ) ? get_userdata( $log_actor_id ) : false;
									$log_actor_name = ( $log_actor instanceof WP_User ) ? $log_actor->display_name : '';
									?>
									<li class="bn-space-mod__log-row" role="listitem">
										<span class="bn-space-mod__log-icon" aria-hidden="true"><?php buddynext_icon( \BuddyNext\Moderation\ModerationLogService::action_icon( $log_action ) ); ?></span>
										<span class="bn-space-mod__log-desc"><?php echo esc_html( '' !== $log_note ? $log_note : \BuddyNext\Moderation\ModerationLogService::action_label( $log_action ) ); ?></span>
										<?php if ( $log_is_me ) : ?>
											<span class="bn-space-mod__log-actor"><?php esc_html_e( 'by You', 'buddynext' ); ?></span>
										<?php elseif ( '' !== $log_actor_name ) : ?>
											<span class="bn-space-mod__log-actor"><?php echo esc_html( $log_actor_name ); ?></span>
										<?php endif; ?>
										<span class="bn-space-mod__log-time"><?php echo esc_html( $log_time ); ?></span>
									</li>
								<?php endforeach; ?>
							</ul>
						</div>

						<?php
						buddynext_get_template(
							'parts/pagination.php',
							array(
								'current'    => $bn_mod_page,
								'total'      => $bn_mod_pages,
								'query_var'  => 'mpage',
								'aria_label' => __( 'Activity log pages', 'buddynext' ),
							)
						);
						?>
					<?php endif; ?>

				<?php endif; ?>

			</div>

			<!-- Sidebar: scope info card -->
			<aside class="bn-space-mod__aside" aria-label="<?php esc_attr_e( 'Moderation scope', 'buddynext' ); ?>">
				<div class="bn-card bn-space-mod__scope">
					<header class="bn-space-mod__scope-head">
						<?php buddynext_icon( 'shield' ); ?> <?php esc_html_e( 'Your moderation scope', 'buddynext' ); ?>
					</header>
					<ul class="bn-space-mod__scope-list" role="list">
						<li class="bn-space-mod__scope-item" role="listitem">
							<span class="bn-space-mod__scope-icon bn-space-mod__scope-icon--ok" aria-hidden="true"><?php buddynext_icon( 'check' ); ?></span>
							<span><?php esc_html_e( 'Moderate posts and comments in this space', 'buddynext' ); ?></span>
						</li>
						<li class="bn-space-mod__scope-item" role="listitem">
							<span class="bn-space-mod__scope-icon bn-space-mod__scope-icon--ok" aria-hidden="true"><?php buddynext_icon( 'check' ); ?></span>
							<span><?php esc_html_e( 'Approve / decline join requests', 'buddynext' ); ?></span>
						</li>
						<li class="bn-space-mod__scope-item" role="listitem">
							<span class="bn-space-mod__scope-icon bn-space-mod__scope-icon--ok" aria-hidden="true"><?php buddynext_icon( 'check' ); ?></span>
							<span><?php esc_html_e( 'Warn or remove members from this space', 'buddynext' ); ?></span>
						</li>
						<li class="bn-space-mod__scope-item" role="listitem">
							<span class="bn-space-mod__scope-icon bn-space-mod__scope-icon--no" aria-hidden="true"><?php buddynext_icon( 'x' ); ?></span>
							<span>
								<?php esc_html_e( 'Suspend accounts platform-wide', 'buddynext' ); ?>
								<span class="bn-space-mod__scope-note"><?php esc_html_e( '(requires Community admin)', 'buddynext' ); ?></span>
							</span>
						</li>
						<li class="bn-space-mod__scope-item" role="listitem">
							<span class="bn-space-mod__scope-icon bn-space-mod__scope-icon--no" aria-hidden="true"><?php buddynext_icon( 'x' ); ?></span>
							<span><?php esc_html_e( 'See reports from other spaces', 'buddynext' ); ?></span>
						</li>
					</ul>
					<footer class="bn-space-mod__scope-foot">
						<?php
						/*
						 * Only link the hub to someone who can open it.
						 *
						 * This panel exists to tell a SPACE moderator what they cannot do,
						 * and the hub it linked to is gated on the site-wide ability
						 * buddynext-moderation/review-queue (PageRouter). So the link 404d
						 * for its entire audience: a site admin never reads this panel, and
						 * nobody else can open the destination. Found alongside the report
						 * notification with the same cause (Basecamp 10264117698).
						 *
						 * A site moderator who does land here still gets the link. Everyone
						 * else gets the sentence without a dead end attached.
						 */
						if ( buddynext_can( get_current_user_id(), 'buddynext-moderation/review-queue' ) ) :
							?>
							<a href="<?php echo esc_url( buddynext_community_admin_url() ); ?>" class="bn-space-mod__scope-link">
								<?php esc_html_e( 'Open Community admin', 'buddynext' ); ?>
								<?php buddynext_icon( 'arrow-right' ); ?>
							</a>
						<?php else : ?>
							<p class="bn-space-mod__scope-note">
								<?php esc_html_e( 'A site administrator can grant platform-wide moderation.', 'buddynext' ); ?>
							</p>
						<?php endif; ?>
					</footer>
				</div>
			</aside>

		</div>
	</div>
</div>
