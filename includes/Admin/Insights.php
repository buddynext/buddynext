<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Community insights (Growth section + dashboard widget).
 *
 * Core BuddyNext shipped no at-a-glance reporting — admins couldn't see how
 * many members, posts, or spaces the community had, or whether it was growing.
 * This fills the reserved `growth` AdminHub section with an Insights tab and
 * adds a wp-admin dashboard widget, both reading the same cached metrics
 * (5-minute transient so a busy dashboard doesn't re-run the aggregates).
 *
 * Everything is computed from BuddyNext's own tables — no external analytics
 * dependency. (Deep event-level analytics remains a buddynext-pro concern; this
 * is the free at-a-glance overview.)
 *
 * @package BuddyNext\Admin
 */

declare( strict_types=1 );

namespace BuddyNext\Admin;

/**
 * Computes and renders community insight metrics.
 */
class Insights {

	/**
	 * Transient holding the computed metrics bundle.
	 */
	private const CACHE_KEY = 'bn_insights_metrics';

	/**
	 * Register the tab + dashboard widget.
	 *
	 * @return void
	 */
	public function register(): void {
		AdminHub::register_tab(
			'growth',
			'insights',
			__( 'Insights', 'buddynext' ),
			array( $this, 'render_page' ),
			array(
				'position' => 10,
				'subtitle' => __( 'At-a-glance community metrics, computed from your own data.', 'buddynext' ),
			)
		);

		add_action(
			'wp_dashboard_setup',
			function (): void {
				if ( current_user_can( 'manage_options' ) ) {
					wp_add_dashboard_widget( 'bn_insights_widget', __( 'BuddyNext community', 'buddynext' ), array( $this, 'render_widget' ) );
				}
			}
		);
	}

	/**
	 * Render the full Insights tab: headline cards + a 14-day signup strip.
	 *
	 * @return void
	 */
	public function render_page(): void {
		$m = $this->metrics();
		?>
		<div class="bn-settings-section">
			<div class="bn-ss-header">
				<span class="bn-ss-title"><?php esc_html_e( 'At a glance', 'buddynext' ); ?></span>
			</div>
			<div class="bn-ss-body">
				<?php
				// One stat-tile component everywhere: the shared stat-strip part
				// (`.bn-stat-grid > .bn-stat`) also renders the Members / Spaces
				// directory tiles and the Pro analytics strip, so Insights tiles
				// look identical to every other admin stat surface.
				buddynext_get_template(
					'parts/stat-strip.php',
					array(
						'stats' => array(
							array(
								'label' => __( 'Members', 'buddynext' ),
								'value' => number_format_i18n( $m['members_total'] ),
								/* translators: %d: count */
								'delta' => sprintf( __( '+%d this week', 'buddynext' ), $m['members_new_7d'] ),
								'trend' => $m['members_new_7d'] > 0 ? 'up' : 'flat',
							),
							// Rolling-30-day active count. When Pro Analytics is on it
							// renders a DAU/WAU/MAU strip below (on buddynext_insights_after)
							// with its own defined windows, so drop this tile rather than
							// show two undefined "active" numbers for one idea on one
							// screen (card 10294398101 item 2). Window named in the label
							// so it never reads as an undefined figure when it does show.
							...( buddynext_feature_enabled( 'analytics' ) ? array() : array(
								array(
									'label' => __( 'Active, last 30 days', 'buddynext' ),
									'value' => number_format_i18n( $m['members_active_30d'] ),
									'delta' => $this->percent_label( $m['members_active_30d'], $m['members_total'] ),
								),
							) ),
							array(
								'label' => __( 'Posts', 'buddynext' ),
								'value' => number_format_i18n( $m['posts_total'] ),
								/* translators: %d: count */
								'delta' => sprintf( __( '+%d this week', 'buddynext' ), $m['posts_7d'] ),
								'trend' => $m['posts_7d'] > 0 ? 'up' : 'flat',
							),
							array(
								'label' => __( 'Spaces', 'buddynext' ),
								'value' => number_format_i18n( $m['spaces_total'] ),
							),
							array(
								'label' => __( 'Comments', 'buddynext' ),
								'value' => number_format_i18n( $m['comments_total'] ),
							),
							array(
								'label' => __( 'Reactions', 'buddynext' ),
								'value' => number_format_i18n( $m['reactions_total'] ),
							),
							array(
								'label' => __( 'Connections', 'buddynext' ),
								'value' => number_format_i18n( $m['connections_total'] ),
							),
							array(
								'label' => __( 'Follows', 'buddynext' ),
								'value' => number_format_i18n( $m['follows_total'] ),
							),
						),
					)
				);
				?>
			</div>
		</div>

		<div class="bn-settings-section">
			<div class="bn-ss-header">
				<span class="bn-ss-title"><?php esc_html_e( 'New members · last 14 days', 'buddynext' ); ?></span>
			</div>
			<div class="bn-ss-body">
				<?php $this->render_spark( $m['signups_14d'] ); ?>
			</div>
		</div>

		<?php
		/**
		 * Fires at the end of the Insights tab body. Pro hooks this to render its
		 * full analytics suite (Overview / Cohorts / Funnel / Profile views) below
		 * the Free at-a-glance summary, so the two live in one tab instead of a
		 * separate Analytics tab plus a ghost legacy page.
		 */
		do_action( 'buddynext_insights_after' );
	}

	/**
	 * Render the compact dashboard widget.
	 *
	 * @return void
	 */
	public function render_widget(): void {
		$m = $this->metrics();
		?>
		<ul class="bn-insights-widget">
			<li><strong><?php echo esc_html( number_format_i18n( $m['members_total'] ) ); ?></strong> <?php esc_html_e( 'members', 'buddynext' ); ?>
				<span class="bn-insights-delta">+<?php echo esc_html( number_format_i18n( $m['members_new_7d'] ) ); ?> <?php esc_html_e( 'this week', 'buddynext' ); ?></span></li>
			<li><strong><?php echo esc_html( number_format_i18n( $m['members_active_30d'] ) ); ?></strong> <?php esc_html_e( 'active in 30 days', 'buddynext' ); ?></li>
			<li><strong><?php echo esc_html( number_format_i18n( $m['posts_total'] ) ); ?></strong> <?php esc_html_e( 'posts', 'buddynext' ); ?>
				<span class="bn-insights-delta">+<?php echo esc_html( number_format_i18n( $m['posts_7d'] ) ); ?> <?php esc_html_e( 'this week', 'buddynext' ); ?></span></li>
			<li><strong><?php echo esc_html( number_format_i18n( $m['spaces_total'] ) ); ?></strong> <?php esc_html_e( 'spaces', 'buddynext' ); ?></li>
		</ul>
		<p>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=buddynext-engagement&tab=insights' ) ); ?>">
				<?php esc_html_e( 'View all insights →', 'buddynext' ); ?>
			</a>
		</p>
		<?php
	}

	/**
	 * Compute (and cache) the metrics bundle.
	 *
	 * @return array<string,mixed>
	 */
	public function metrics(): array {
		$cached = get_transient( self::CACHE_KEY );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;
		$now   = time();
		$d7    = gmdate( 'Y-m-d H:i:s', $now - 7 * DAY_IN_SECONDS );
		$d30ts = $now - 30 * DAY_IN_SECONDS;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		$members_total  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" . buddynext_member_scope_sql( $wpdb->users . '.ID', ' WHERE ' ) );
		$members_new_7d = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_registered >= %s" . buddynext_member_scope_sql( $wpdb->users . '.ID', ' AND ' ), $d7 ) );
		$active_30d     = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_presence WHERE last_active >= %d",
				$d30ts
			)
		);

		$posts_total     = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts" );
		$posts_7d        = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts WHERE created_at >= %s", $d7 ) );
		$spaces_total    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_spaces" );
		$comments_total  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_comments" );
		$reactions_total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_reactions" );
		$connections_tot = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_connections WHERE status = 'accepted'" );
		$follows_total   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_follows WHERE status = 'approved'" );

		// 14-day signup histogram (oldest → newest), zero-filled, bucketed by the site's day.
		$site_tz = wp_timezone();
		$offset  = ( new \DateTimeImmutable( 'now', $site_tz ) )->format( 'P' );
		$d14     = ( new \DateTimeImmutable( '-13 days midnight', $site_tz ) )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DATE(CONVERT_TZ(user_registered, '+00:00', %s)) AS d, COUNT(*) AS c
				 FROM {$wpdb->users} WHERE user_registered >= %s" . buddynext_member_scope_sql( $wpdb->users . '.ID', ' AND ' ) . ' GROUP BY d',
				$offset,
				$d14
			),
			OBJECT_K
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

		$signups = array();
		for ( $i = 13; $i >= 0; $i-- ) {
			$day             = buddynext_date_local( $now - $i * DAY_IN_SECONDS, 'Y-m-d' );
			$signups[ $day ] = isset( $rows[ $day ] ) ? (int) $rows[ $day ]->c : 0;
		}

		$metrics = array(
			'members_total'      => $members_total,
			'members_new_7d'     => $members_new_7d,
			'members_active_30d' => $active_30d,
			'posts_total'        => $posts_total,
			'posts_7d'           => $posts_7d,
			'spaces_total'       => $spaces_total,
			'comments_total'     => $comments_total,
			'reactions_total'    => $reactions_total,
			'connections_total'  => $connections_tot,
			'follows_total'      => $follows_total,
			'signups_14d'        => $signups,
		);

		set_transient( self::CACHE_KEY, $metrics, 5 * MINUTE_IN_SECONDS );
		return $metrics;
	}

	/**
	 * Invalidate the cached metrics (call after bulk demo seed/cleanup, etc.).
	 *
	 * @return void
	 */
	public static function flush(): void {
		delete_transient( self::CACHE_KEY );
	}

	// ── Render helpers ──────────────────────────────────────────────────────

	/**
	 * Render the 14-day signup columns (pure CSS, no chart library).
	 *
	 * Every column shows its count above the bar and its day of the month below,
	 * with the first and last dates under the strip, so the chart reads without
	 * hover on touch and keyboard. Each column also carries the full sentence for
	 * screen readers. The keys are site-local calendar days, so they are
	 * formatted in UTC to keep the same date.
	 *
	 * @param array<string,int> $signups day => count.
	 * @return void
	 */
	private function render_spark( array $signups ): void {
		$max  = max( 1, max( $signups ) );
		$utc  = new \DateTimeZone( 'UTC' );
		$days = array_keys( $signups );
		$date = static fn( string $day, string $format ): string => buddynext_date_local( $day . ' 12:00:00', $format, $utc );

		echo '<ol class="bn-spark">';
		foreach ( $signups as $day => $count ) {
			$height = (int) round( ( $count / $max ) * 100 );
			$height = max( $count > 0 ? 6 : 2, $height ); // keep tiny/zero bars visible.
			printf(
				'<li class="bn-spark__col"><span class="bn-spark__value" aria-hidden="true">%1$s</span><span class="bn-spark__track" aria-hidden="true"><span class="bn-spark__bar" style="height:%2$d%%"></span></span><span class="bn-spark__day" aria-hidden="true">%3$s</span><span class="screen-reader-text">%4$s</span></li>',
				esc_html( number_format_i18n( $count ) ),
				(int) $height,
				esc_html( $date( $day, 'j' ) ),
				esc_html( sprintf( /* translators: 1: count, 2: date */ _n( '%1$d signup on %2$s', '%1$d signups on %2$s', $count, 'buddynext' ), $count, $date( $day, (string) get_option( 'date_format', 'F j, Y' ) ) ) )
			);
		}
		echo '</ol>';
		printf(
			'<p class="bn-spark__range" aria-hidden="true"><span>%1$s</span><span>%2$s</span></p>',
			esc_html( $date( (string) reset( $days ), 'M j' ) ),
			esc_html( $date( (string) end( $days ), 'M j' ) )
		);
	}

	/**
	 * "x% of members" sub-label, or '' when total is zero.
	 *
	 * @param int $part  Numerator.
	 * @param int $total Denominator.
	 * @return string
	 */
	private function percent_label( int $part, int $total ): string {
		if ( $total <= 0 ) {
			return '';
		}
		/* translators: %d: percentage of members */
		return sprintf( __( '%d%% of members', 'buddynext' ), (int) round( ( $part / $total ) * 100 ) );
	}
}
