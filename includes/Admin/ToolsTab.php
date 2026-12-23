<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Settings → Tools.
 *
 * Site-maintenance utilities every community plugin is expected to ship:
 *
 *   Repair counters — recompute the denormalised counts (space members, member
 *                     follow counts, post reactions/comments) that can drift
 *                     after bulk imports, crashes, or manual DB edits.
 *   Flush caches    — clear the BuddyNext object-cache group.
 *   Export / Import — download every BuddyNext option as JSON and restore it on
 *                     another site (staging → production), whitelisted to known
 *                     keys so an import can't inject arbitrary options.
 *   Demo data       — seed / remove the demo community (shared engine; the
 *                     buttons post to DemoAdmin's handlers).
 *
 * @package BuddyNext\Admin
 */

declare( strict_types=1 );

namespace BuddyNext\Admin;

use BuddyNext\Core\CacheService;
use BuddyNext\Core\CounterService;
use BuddyNext\Core\CronScheduler;
use BuddyNext\Demo\DemoAdmin;
use BuddyNext\Feed\PollService;

/**
 * Renders the Tools tab and handles its maintenance actions.
 */
class ToolsTab {

	/**
	 * Register hooks + the Tools tab.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_post_bn_tools_recount', array( $this, 'handle_recount' ) );
		add_action( 'admin_post_bn_tools_repair_database', array( $this, 'handle_repair_database' ) );
		add_action( 'admin_post_bn_tools_restore_emails', array( $this, 'handle_restore_emails' ) );
		add_action( 'admin_post_bn_tools_flush_cache', array( $this, 'handle_flush_cache' ) );
		add_action( 'admin_post_bn_tools_export', array( $this, 'handle_export' ) );
		add_action( 'admin_post_bn_tools_import', array( $this, 'handle_import' ) );
		add_action( 'admin_post_bn_tools_reindex_search', array( $this, 'handle_reindex_search' ) );
		add_action( 'admin_post_bn_tools_run_queue', array( $this, 'handle_run_queue' ) );
		add_action( 'admin_post_bn_tools_uninstall_policy', array( $this, 'handle_uninstall_policy' ) );

		AdminHub::register_tab(
			'settings',
			'tools',
			__( 'Tools', 'buddynext' ),
			array( $this, 'render_page' ),
			array( 'group' => __( 'Advanced', 'buddynext' ) )
		);
	}

	/**
	 * Render the Tools tab.
	 *
	 * @return void
	 */
	public function render_page(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$done = isset( $_GET['bn_tools'] ) ? sanitize_key( wp_unslash( (string) $_GET['bn_tools'] ) ) : '';
		if ( '' !== $done ) {
			$msg = $this->result_message( $done );
			if ( '' !== $msg ) {
				$is_error = in_array( $done, array( 'import_failed', 'import_empty', 'import_no_fileinfo', 'db_partial', 'uninstall_wipe_unconfirmed' ), true );
				printf(
					'<div class="notice %s is-dismissible"><p>%s</p></div>',
					$is_error ? 'notice-error' : 'notice-success',
					esc_html( $msg )
				);
			}
		}

		$this->render_background_tasks_section();
		$this->render_search_index_section();
		$this->render_database_section();
		$this->render_repair_section();
		$this->render_cache_section();
		$this->render_export_import_section();
		$this->render_uninstall_policy_section();

		// Demo data lives here too — same engine, rendered by its own class.
		( new DemoAdmin() )->render_section();
	}

	// ── Sections ────────────────────────────────────────────────────────────

	/**
	 * Background tasks (Action Scheduler) health + system-cron guidance.
	 *
	 * Background jobs run automatically on a normal install. This surfaces a
	 * clear, actionable note when the runner is stalled (loopback/WP-Cron
	 * disabled with tasks overdue) so the admin can add a server cron, and a
	 * separate warning with an Action Scheduler log link when any task has
	 * failed — a failed count is never left under a reassuring "running
	 * automatically" verdict.
	 *
	 * @return void
	 */
	private function render_background_tasks_section(): void {
		$health   = CronScheduler::health();
		$cron_url = site_url( 'wp-cron.php?doing_wp_cron' );
		$command  = sprintf( "*/5 * * * * wget -q -O - '%s' >/dev/null 2>&1", $cron_url );
		?>
		<div class="bn-settings-section">
			<div class="bn-ss-header">
				<span class="bn-ss-title"><?php esc_html_e( 'Background tasks', 'buddynext' ); ?></span>
			</div>
			<div class="bn-ss-body">
				<p class="bn-av-section-desc">
					<?php esc_html_e( 'Digests, cleanups, scheduled posts, and emails run on Action Scheduler in the background. On a normal site these run automatically: no setup needed.', 'buddynext' ); ?>
				</p>

				<?php if ( $health['stalled'] ) : ?>
					<div class="bn-notice bn-notice-warning">
						<p>
							<strong><?php esc_html_e( 'Background tasks are not running.', 'buddynext' ); ?></strong>
							<?php
							if ( empty( $health['loopback_ok'] ) ) {
								printf(
									/* translators: %d: number of overdue scheduled tasks. */
									esc_html( _n( 'This site cannot make a loopback request to itself, so the background-task runner never starts, and %d scheduled task is overdue. This is usually a firewall, a localhost DNS issue, or HTTP authentication on staging. Add a server-level cron job so the queue is processed regardless:', 'This site cannot make a loopback request to itself, so the background-task runner never starts, and %d scheduled tasks are overdue. This is usually a firewall, a localhost DNS issue, or HTTP authentication on staging. Add a server-level cron job so the queue is processed regardless:', (int) $health['overdue'], 'buddynext' ) ),
									(int) $health['overdue']
								);
							} else {
								printf(
									/* translators: %d: number of overdue scheduled tasks. */
									esc_html( _n( 'WordPress cron is disabled on this site (DISABLE_WP_CRON) and %d scheduled task is overdue. Add a server-level cron job so the queue is processed:', 'WordPress cron is disabled on this site (DISABLE_WP_CRON) and %d scheduled tasks are overdue. Add a server-level cron job so the queue is processed:', (int) $health['overdue'], 'buddynext' ) ),
									(int) $health['overdue']
								);
							}
							?>
						</p>
						<p><code><?php echo esc_html( $command ); ?></code></p>
						<p class="description">
							<?php esc_html_e( 'Run that on your server (or ask your host) to fire WordPress cron every 5 minutes. This is a server change, not a plugin setting: BuddyNext never disables WordPress cron for you.', 'buddynext' ); ?>
						</p>
					</div>
				<?php elseif ( (int) $health['failed'] > 0 ) : ?>
					<?php
					// The queue is running, but some jobs have failed and will not
					// retry on their own. A failed count must never sit under a
					// reassuring "running automatically / no action needed" verdict —
					// surface it with a link to the Action Scheduler log to inspect.
					$bn_as_log_url = admin_url( 'tools.php?page=action-scheduler&status=failed' );
					?>
					<div class="bn-notice bn-notice-warning">
						<p>
							<strong><?php esc_html_e( 'Some background tasks have failed.', 'buddynext' ); ?></strong>
							<?php
							printf(
								/* translators: %d: number of failed scheduled tasks. */
								esc_html( _n( '%d scheduled task failed and will not run again on its own. Review the failures in the Action Scheduler log and retry or clear it:', '%d scheduled tasks failed and will not run again on their own. Review the failures in the Action Scheduler log and retry or clear them:', (int) $health['failed'], 'buddynext' ) ),
								(int) $health['failed']
							);
							?>
						</p>
						<p>
							<a href="<?php echo esc_url( $bn_as_log_url ); ?>"><?php esc_html_e( 'View the Action Scheduler log', 'buddynext' ); ?></a>
						</p>
					</div>
				<?php elseif ( $health['wp_cron_disabled'] ) : ?>
					<p class="bn-av-section-desc">
						<?php esc_html_e( 'WordPress cron is disabled on this site. Background tasks are keeping up, which means a system cron is already driving them. No action needed.', 'buddynext' ); ?>
					</p>
				<?php else : ?>
					<p class="bn-av-section-desc">
						<?php
						if ( $health['overdue'] > 0 ) {
							printf(
								/* translators: %d: number of tasks waiting to run. */
								esc_html( _n( 'Status: running automatically. %d task is waiting and will process on the next site activity.', 'Status: running automatically. %d tasks are waiting and will process on the next site activity.', (int) $health['overdue'], 'buddynext' ) ),
								(int) $health['overdue']
							);
						} else {
							esc_html_e( 'Status: running automatically. No overdue tasks.', 'buddynext' );
						}
						?>
					</p>
				<?php endif; ?>

				<p class="bn-av-section-desc bn-bgjobs-counts">
					<?php
					printf(
						/* translators: 1: pending task count, 2: failed task count. */
						esc_html__( 'Queue: %1$s pending, %2$s failed.', 'buddynext' ),
						'<strong>' . esc_html( number_format_i18n( (int) $health['pending'] ) ) . '</strong>',
						'<strong>' . esc_html( number_format_i18n( (int) $health['failed'] ) ) . '</strong>'
					);
					?>
				</p>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="bn_tools_run_queue">
					<?php wp_nonce_field( 'bn_tools_run_queue' ); ?>
					<button type="submit" class="bn-btn" data-variant="secondary"><?php esc_html_e( 'Run now', 'buddynext' ); ?></button>
					<span class="description"><?php esc_html_e( 'Processes a batch of the queue immediately. Useful to clear a backlog without waiting for the next scheduled run.', 'buddynext' ); ?></span>
				</form>
			</div>
		</div>

		<div class="bn-settings-section">
			<div class="bn-ss-header">
				<span class="bn-ss-title"><?php esc_html_e( 'Object cache', 'buddynext' ); ?></span>
			</div>
			<div class="bn-ss-body">
				<?php
				/**
				 * Filter the member count above which a missing object cache is worth
				 * warning about.
				 *
				 * @since 1.1.2
				 *
				 * @param int $threshold Member count. Default 2000.
				 */
				$bn_oc_threshold = (int) apply_filters( 'buddynext_object_cache_warn_threshold', 2000 );
				$bn_oc_users     = (int) ( count_users()['total_users'] ?? 0 );
				?>
				<?php if ( wp_using_ext_object_cache() ) : ?>
					<p class="bn-av-section-desc">
						<?php esc_html_e( 'Status: a persistent object cache is active. BuddyNext\'s cached values (member directory, counts, lists) survive between requests: this is the recommended setup at scale.', 'buddynext' ); ?>
					</p>
				<?php elseif ( $bn_oc_users >= $bn_oc_threshold ) : ?>
					<div class="bn-notice bn-notice-warning">
						<p>
							<strong><?php esc_html_e( 'No persistent object cache detected.', 'buddynext' ); ?></strong>
							<?php
							printf(
								/* translators: %s: formatted member count. */
								esc_html__( 'This site has %s members. BuddyNext caching still works within a single page load, but cached values are not shared between requests, so unread counts, the member directory and feed page 1 hit the database on every request. Install a persistent object cache: Redis or Memcached: to keep them fast.', 'buddynext' ),
								esc_html( number_format_i18n( $bn_oc_users ) )
							);
							?>
						</p>
					</div>
				<?php else : ?>
					<?php
					// Below the threshold this is information, not a problem.
					//
					// The warning used to fire on every install without a persistent
					// cache, including a 20-member site where it changes nothing
					// measurable. That is the noise the request explicitly asked us not
					// to create: a health check that cries wolf on small sites is a
					// health check people stop reading, and then it fails to land on the
					// site that actually needed it.
					?>
					<p class="bn-av-section-desc">
						<?php
						printf(
							/* translators: 1: formatted member count, 2: formatted threshold. */
							esc_html__( 'No persistent object cache is installed. At %1$s members that is fine: BuddyNext caches within each page load. Past roughly %2$s members a persistent cache (Redis or Memcached) becomes the recommended setup, and this panel will say so.', 'buddynext' ),
							esc_html( number_format_i18n( $bn_oc_users ) ),
							esc_html( number_format_i18n( $bn_oc_threshold ) )
						);
						?>
					</p>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Search index health + manual rebuild.
	 *
	 * Reindex otherwise only runs on activation, cron, or WP-CLI, so a stale or
	 * missing index means search silently returns nothing with no diagnosis path.
	 * This surfaces the row counts, FULLTEXT status, and a rebuild button.
	 *
	 * @return void
	 */
	private function render_search_index_section(): void {
		$search = buddynext_service( 'search' );
		if ( ! $search instanceof \BuddyNext\Search\SearchService ) {
			return;
		}
		$stats = $search->index_stats();
		$empty = 0 === $stats['total'];
		$last  = $stats['last_reindex'] > 0
			? sprintf(
				/* translators: %s: human-readable time difference, e.g. "3 hours". */
				__( '%s ago', 'buddynext' ),
				human_time_diff( $stats['last_reindex'], time() )
			)
			: __( 'never', 'buddynext' );
		?>
		<div class="bn-settings-section">
			<div class="bn-ss-header">
				<span class="bn-ss-title"><?php esc_html_e( 'Search index', 'buddynext' ); ?></span>
			</div>
			<div class="bn-ss-body">
				<p class="bn-av-section-desc">
					<?php esc_html_e( 'Global search reads a unified index of members, posts, and spaces. If it looks empty or out of date: search returns nothing or misses recent content: rebuild it here.', 'buddynext' ); ?>
				</p>

				<?php if ( $empty ) : ?>
					<div class="bn-notice bn-notice-warning">
						<p>
							<strong><?php esc_html_e( 'The search index is empty.', 'buddynext' ); ?></strong>
							<?php esc_html_e( 'Search will return no results until it is built. Click Rebuild below.', 'buddynext' ); ?>
						</p>
					</div>
				<?php elseif ( ! $stats['fulltext'] ) : ?>
					<div class="bn-notice bn-notice-warning">
						<p>
							<strong><?php esc_html_e( 'FULLTEXT index missing.', 'buddynext' ); ?></strong>
							<?php esc_html_e( 'Search is running on the slower LIKE fallback. Rebuilding restores the FULLTEXT index.', 'buddynext' ); ?>
						</p>
					</div>
				<?php endif; ?>

				<ul class="bn-av-section-desc">
					<li>
						<?php
						/* translators: %s: number of indexed rows. */
						printf( esc_html__( 'Indexed rows: %s', 'buddynext' ), '<strong>' . esc_html( number_format_i18n( $stats['total'] ) ) . '</strong>' );
						if ( ! empty( $stats['by_type'] ) ) {
							$parts = array();
							foreach ( $stats['by_type'] as $bn_type => $bn_n ) {
								$parts[] = esc_html( $bn_type ) . ' ' . esc_html( number_format_i18n( $bn_n ) );
							}
							echo ' <span class="description">(' . esc_html( implode( ', ', $parts ) ) . ')</span>';
						}
						?>
					</li>
					<li>
						<?php
						/* translators: %s: "present" or "missing". */
						printf( esc_html__( 'FULLTEXT index: %s', 'buddynext' ), $stats['fulltext'] ? esc_html__( 'present', 'buddynext' ) : esc_html__( 'missing', 'buddynext' ) );
						?>
					</li>
					<li>
						<?php
						/* translators: %s: time since last rebuild, e.g. "2 hours ago". */
						printf( esc_html__( 'Last full rebuild: %s', 'buddynext' ), esc_html( $last ) );
						?>
					</li>
				</ul>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="bn_tools_reindex_search">
					<?php wp_nonce_field( 'bn_tools_reindex_search' ); ?>
					<button type="submit" class="bn-btn" data-variant="secondary"><?php esc_html_e( 'Rebuild search index', 'buddynext' ); ?></button>
				</form>
			</div>
		</div>
		<?php
	}

	/**
	 * Repair / recount counters.
	 *
	 * @return void
	 */
	private function render_repair_section(): void {
		?>
		<div class="bn-settings-section">
			<div class="bn-ss-header">
				<span class="bn-ss-title"><?php esc_html_e( 'Repair counters', 'buddynext' ); ?></span>
			</div>
			<div class="bn-ss-body">
				<p class="bn-av-section-desc">
					<?php esc_html_e( 'Recompute cached counts that can drift after imports or manual database changes. Safe to run any time; may take a moment on large communities.', 'buddynext' ); ?>
				</p>
				<div class="bn-mod-actions">
					<?php
					$this->recount_button( 'space_members', __( 'Recount space members', 'buddynext' ) );
					$this->recount_button( 'follow_counts', __( 'Recount follow counts', 'buddynext' ) );
					$this->recount_button( 'connection_counts', __( 'Recount connection counts', 'buddynext' ) );
					$this->recount_button( 'post_engagement', __( 'Recount post reactions & comments', 'buddynext' ) );
					$this->recount_button( 'poll_votes', __( 'Repair & recount poll votes', 'buddynext' ) );
					?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Database and default emails: show what is missing or outdated, repair on click.
	 *
	 * Both repairs are synchronous and idempotent and share their code with the
	 * upgrade path (Installer::run(), EmailDefaults::refresh_unedited()), so the
	 * button does exactly what an update would have done. Nothing is ever dropped
	 * or changed beyond what is missing or still on an old default.
	 *
	 * @return void
	 */
	private function render_database_section(): void {
		$missing_tables  = \BuddyNext\Core\Installer::missing_tables();
		$missing_columns = \BuddyNext\Core\Installer::missing_columns();
		$missing_count   = count( $missing_tables ) + array_sum( array_map( 'count', $missing_columns ) );
		$outdated_emails = \BuddyNext\Notifications\EmailDefaults::outdated_count();
		$failure         = get_option( \BuddyNext\Core\Installer::SCHEMA_FAILURE_OPTION );
		$failure_errors  = is_array( $failure ) && is_array( $failure['errors'] ?? null ) ? array_slice( $failure['errors'], 0, 5, true ) : array();
		?>
		<div class="bn-settings-section">
			<div class="bn-ss-header">
				<span class="bn-ss-title"><?php esc_html_e( 'Database and default emails', 'buddynext' ); ?></span>
			</div>
			<div class="bn-ss-body">
				<p class="bn-av-section-desc">
					<?php esc_html_e( 'An interrupted update, a restored backup or a moved site can leave a BuddyNext table or column missing. BuddyNext repairs this by itself when you open wp-admin, and if the database refuses it waits an hour before trying again. Once your host has fixed the cause, use this button to retry straight away. Repair only creates what is missing: nothing is deleted or overwritten.', 'buddynext' ); ?>
				</p>
				<?php if ( 0 === $missing_count ) : ?>
					<p><?php esc_html_e( 'Status: every BuddyNext table and column is present.', 'buddynext' ); ?></p>
				<?php else : ?>
					<div class="notice notice-warning inline">
						<p><strong><?php esc_html_e( 'Some database structure is missing:', 'buddynext' ); ?></strong></p>
						<ul>
							<?php foreach ( $missing_tables as $bn_table ) : ?>
								<li>
									<?php
									/* translators: %s: database table name. */
									echo esc_html( sprintf( __( 'Table %s', 'buddynext' ), $bn_table ) );
									?>
								</li>
							<?php endforeach; ?>
							<?php foreach ( $missing_columns as $bn_table => $bn_cols ) : ?>
								<li>
									<?php
									/* translators: 1: database table name, 2: comma-separated column names. */
									echo esc_html( sprintf( __( 'Table %1$s, columns: %2$s', 'buddynext' ), $bn_table, implode( ', ', $bn_cols ) ) );
									?>
								</li>
							<?php endforeach; ?>
						</ul>
						<?php foreach ( $failure_errors as $bn_table => $bn_error ) : ?>
							<p>
								<?php
								/* translators: 1: database table name, 2: error message from the database server. */
								echo esc_html( sprintf( __( 'Last attempt, %1$s: %2$s', 'buddynext' ), (string) $bn_table, (string) $bn_error ) );
								?>
							</p>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
				<div class="bn-mod-actions">
					<?php $this->tool_button( 'bn_tools_repair_database', __( 'Check and repair database', 'buddynext' ) ); ?>
				</div>

				<p class="bn-av-section-desc">
					<?php esc_html_e( 'When BuddyNext improves the wording of a default email, sites update the emails nobody has edited. Use this if your site skipped that step. Emails you have customised are never changed.', 'buddynext' ); ?>
				</p>
				<p>
					<?php
					echo esc_html(
						0 === $outdated_emails
							? __( 'Status: every unedited email uses the latest default wording.', 'buddynext' )
							/* translators: %d: number of email templates. */
							: sprintf( _n( 'Status: %d unedited email is on older wording.', 'Status: %d unedited emails are on older wording.', $outdated_emails, 'buddynext' ), $outdated_emails )
					);
					?>
				</p>
				<div class="bn-mod-actions">
					<?php $this->tool_button( 'bn_tools_restore_emails', __( 'Restore default emails', 'buddynext' ) ); ?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Cache flush.
	 *
	 * @return void
	 */
	private function render_cache_section(): void {
		?>
		<div class="bn-settings-section">
			<div class="bn-ss-header">
				<span class="bn-ss-title"><?php esc_html_e( 'Caches', 'buddynext' ); ?></span>
			</div>
			<div class="bn-ss-body">
				<p class="bn-av-section-desc">
					<?php esc_html_e( 'Clear the BuddyNext object-cache group. Use after changing settings if a stale value persists.', 'buddynext' ); ?>
				</p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="bn_tools_flush_cache">
					<?php wp_nonce_field( 'bn_tools_flush_cache' ); ?>
					<button type="submit" class="bn-btn" data-variant="secondary"><?php esc_html_e( 'Flush BuddyNext cache', 'buddynext' ); ?></button>
				</form>
			</div>
		</div>
		<?php
	}

	/**
	 * Settings export + import.
	 *
	 * @return void
	 */
	private function render_export_import_section(): void {
		?>
		<div class="bn-settings-section">
			<div class="bn-ss-header">
				<span class="bn-ss-title"><?php esc_html_e( 'Export / Import settings', 'buddynext' ); ?></span>
			</div>
			<div class="bn-ss-body">
				<p class="bn-av-section-desc">
					<?php esc_html_e( 'Download all BuddyNext settings as a JSON file, or restore them from a previous export. Only BuddyNext option keys are touched.', 'buddynext' ); ?>
				</p>
				<div class="bn-mod-actions">
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="bn_tools_export">
						<?php wp_nonce_field( 'bn_tools_export' ); ?>
						<button type="submit" class="bn-btn" data-variant="secondary"><?php esc_html_e( 'Export settings', 'buddynext' ); ?></button>
					</form>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
						<input type="hidden" name="action" value="bn_tools_import">
						<?php wp_nonce_field( 'bn_tools_import' ); ?>
						<?php // A bare file input announces as "button" with no name; say what it takes. ?>
						<input type="file" name="bn_settings_file" class="bn-file-input" accept="application/json,.json"
							aria-label="<?php esc_attr_e( 'Settings JSON file to import', 'buddynext' ); ?>" required>
						<button type="submit" class="bn-btn" data-variant="secondary"><?php esc_html_e( 'Import settings', 'buddynext' ); ?></button>
					</form>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Data-on-uninstall policy — one owner-controlled switch (audit Decision 6).
	 *
	 * Off by default: deleting the plugin keeps every community table and member
	 * profile, because an accidental deactivate-then-delete must never be an
	 * irreversible data wipe. Turned on, uninstall removes all BuddyNext content
	 * (free + Pro read the same option) — except financial records (invoices,
	 * subscriptions), which are always retained.
	 *
	 * @return void
	 */
	private function render_uninstall_policy_section(): void {
		$bn_delete = (bool) get_option( 'buddynext_delete_data_on_uninstall', false );
		?>
		<div class="bn-settings-section">
			<div class="bn-ss-header">
				<span class="bn-ss-title"><?php esc_html_e( 'Data on uninstall', 'buddynext' ); ?></span>
			</div>
			<div class="bn-ss-body">
				<p class="bn-av-section-desc">
					<?php esc_html_e( 'Controls what happens to your community data if BuddyNext is ever deleted from the Plugins screen. This is separate from deactivating: deactivating never touches data.', 'buddynext' ); ?>
				</p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="bn_tools_uninstall_policy">
					<?php wp_nonce_field( 'bn_tools_uninstall_policy' ); ?>
					<label class="bn-checkbox-row">
						<input type="checkbox" name="delete_data" value="1" <?php checked( $bn_delete ); ?><?php echo $bn_delete ? ' data-was-on' : ''; ?>>
						<span><?php esc_html_e( 'Delete all BuddyNext data when the plugin is uninstalled', 'buddynext' ); ?></span>
					</label>
					<p class="description">
						<?php esc_html_e( 'Default is off: a delete keeps your spaces, posts, members and settings so a reinstall restores everything. When on, deleting BuddyNext removes every community table, setting and member preference, and the pages BuddyNext created (Activity, Members, Spaces and the other community pages). BuddyNext Pro follows the same choice when you delete it. Financial records (invoices and subscriptions) are always kept.', 'buddynext' ); ?>
					</p>
					<p class="description">
						<?php
						printf(
							/* translators: %s: the site's uploads folder path, e.g. wp-content/uploads */
							esc_html__( 'Uploaded files are never deleted: avatars and covers stay in %s (the bn-avatars, bn-covers, bn-space-avatars and bn-space-covers folders) and photos shared in posts stay where they were uploaded (the Media Library, or MediaVerse when it handles your media), so you can remove them yourself.', 'buddynext' ),
							'<code>' . esc_html( str_replace( ABSPATH, '', (string) wp_upload_dir( null, false )['basedir'] ) ) . '</code>'
						);
						?>
					</p>
					<p class="description"><strong><?php esc_html_e( 'This cannot be undone. Take a database backup before you delete the plugin with this on.', 'buddynext' ); ?></strong>
						<a href="<?php echo esc_url( AdminHub::DOCS_BASE . 'getting-started/08c-uninstall-and-your-data/' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'What a delete removes and keeps', 'buddynext' ); ?></a>
					</p>
					<input type="hidden" name="confirm_wipe" value="" data-bn-confirm-field>
					<noscript>
						<p>
							<label for="bn-confirm-wipe">
								<?php
								/* translators: %s: the word to type, e.g. DELETE */
								echo esc_html( sprintf( __( 'To switch data removal on, type %s', 'buddynext' ), self::confirm_word() ) );
								?>
							</label>
							<input type="text" id="bn-confirm-wipe" name="confirm_wipe" autocomplete="off">
						</p>
					</noscript>
					<?php
					// Switching the wipe ON is the one save that asks: the owner reads what goes and
					// what stays, and types the word, before it is stored. Turning it off never asks.
					?>
					<button type="submit" class="bn-btn" data-variant="primary"
						data-bn-confirm="<?php esc_attr_e( 'Deleting BuddyNext will then permanently remove your members\' community data (profiles, follows, connections, preferences), every space, post, comment and reaction, all BuddyNext settings, and the community pages BuddyNext created. Kept: uploaded files (avatars, covers and post photos) and financial records (invoices and subscriptions).', 'buddynext' ); ?>"
						data-bn-confirm-title="<?php esc_attr_e( 'Delete all community data on uninstall?', 'buddynext' ); ?>"
						data-bn-confirm-tone="danger"
						data-bn-confirm-ok="<?php esc_attr_e( 'Turn on data removal', 'buddynext' ); ?>"
						data-bn-confirm-require="<?php echo esc_attr( self::confirm_word() ); ?>"
						data-bn-confirm-require-label="<?php echo esc_attr( sprintf( /* translators: %s: the word to type, e.g. DELETE */ __( 'Type %s to confirm', 'buddynext' ), self::confirm_word() ) ); ?>"
						data-bn-confirm-when="[name=delete_data]:checked:not([data-was-on])"><?php esc_html_e( 'Save changes', 'buddynext' ); ?></button>
				</form>
			</div>
		</div>
		<?php
	}

	// ── Handlers ────────────────────────────────────────────────────────────

	/**
	 * What each maintenance button does, by the name the REST route and the abilities use.
	 */
	public const TOOLS = array( 'recount', 'repair-database', 'restore-emails', 'reindex-search', 'run-queue', 'flush-cache', 'run-moderation-jobs' );

	/**
	 * The counters recount() can put right.
	 */
	public const COUNTERS = array( 'space_members', 'follow_counts', 'connection_counts', 'post_engagement', 'poll_votes' );

	/**
	 * Run one maintenance tool. The buttons on this tab and POST /admin/tools/{tool} both call it.
	 *
	 * @since 1.3.5
	 *
	 * @param string $tool One of TOOLS.
	 * @param string $what For recount: one of COUNTERS.
	 * @return array{changed:int|null,remaining:int} How many things it put right (null: the tool does not count), and how many are still wrong.
	 */
	public static function run( string $tool, string $what = '' ): array {
		$changed   = null;
		$remaining = 0;
		switch ( $tool ) {
			case 'recount':
				self::recount( $what );
				break;
			case 'repair-database':
				$before = self::missing_schema_count();
				if ( $before > 0 ) {
					\BuddyNext\Core\Installer::run();
					\BuddyNext\Core\Installer::flush_schema_check();
				}
				$remaining = self::missing_schema_count();
				$changed   = $before - $remaining;
				break;
			case 'restore-emails':
				$changed = \BuddyNext\Notifications\EmailDefaults::outdated_count();
				\BuddyNext\Notifications\EmailDefaults::refresh_unedited();
				break;
			case 'reindex-search':
				\BuddyNext\Search\SearchService::schedule_reindex_all();
				break;
			case 'run-queue':
				if ( class_exists( '\ActionScheduler_QueueRunner' ) ) {
					\ActionScheduler_QueueRunner::instance()->run();
				}
				break;
			case 'flush-cache':
				( new CacheService() )->forget_group();
				break;
			case 'run-moderation-jobs':
				/**
				 * Fires when an administrator runs the moderation jobs now, from the moderation
				 * log or through the REST API (the Pro AI sweep, retention cleanup).
				 */
				do_action( 'buddynext_run_moderation_jobs' );
				break;
		}
		return array(
			'changed'   => $changed,
			'remaining' => $remaining,
		);
	}

	/**
	 * Put one family of counters right.
	 *
	 * @param string $what One of COUNTERS.
	 * @return void
	 */
	private static function recount( string $what ): void {
		$counter = new CounterService();

		switch ( $what ) {
			case 'space_members':
				// Set-based reconcile of every space's member_count in one drift-guarded
				// UPDATE ... LEFT JOIN (scale-safe — the old per-space loop ran one COUNT
				// per space and timed out on large sites).
				$counter->recount_all_space_members();
				break;
			case 'follow_counts':
				// Set-based reconcile of every existing counter row (scale-safe — the
				// old per-user get_users() loop ran 2 COUNTs per user and timed out on
				// large sites). Missing rows lazy-populate on first read.
				$counter->recount_all_follow_counts();
				break;
			case 'connection_counts':
				$counter->recount_all_connection_counts();
				break;
			case 'post_engagement':
				// Set-based reconcile of BOTH reaction_count and comment_count across
				// every post in two UPDATE ... LEFT JOIN passes (scale-safe — the old
				// per-post loop ran two COUNTs per post). Empty arg = all posts.
				( new \BuddyNext\Feed\PostService() )->recount_counters();
				break;
			case 'poll_votes':
				// Purge cross-linked votes and reconcile every option's counter in
				// two set-based passes — the owner-facing repair for polls corrupted
				// before the vote() option-ownership guard landed.
				( new PollService() )->recount_all_poll_votes();
				break;
		}
	}

	/**
	 * Recompute a family of counters.
	 *
	 * @return void
	 */
	public function handle_recount(): void {
		$this->guard( 'bn_tools_recount' );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified in guard() via check_admin_referer().
		$what = isset( $_POST['what'] ) ? sanitize_key( wp_unslash( (string) $_POST['what'] ) ) : '';
		self::run( 'recount', $what );

		$this->redirect_back( 'recounted' );
	}

	/**
	 * Create any missing BuddyNext table or column, then report what changed.
	 *
	 * Installer::run() is the activation/upgrade path: dbDelta() creates missing
	 * tables and adds missing columns, never drops or alters data, and its seeders
	 * only INSERT IGNORE. Calling it here skips the hourly back-off maybe_upgrade()
	 * applies after a refused attempt. Synchronous: one click, one result.
	 *
	 * @return void
	 */
	public function handle_repair_database(): void {
		$this->guard( 'bn_tools_repair_database' );
		$result = self::run( 'repair-database' );
		if ( 0 === $result['changed'] && 0 === $result['remaining'] ) {
			$this->redirect_back( 'db_ok' );
		}
		$this->redirect_back( $result['remaining'] > 0 ? 'db_partial' : 'db_repaired', array( 'bn_n' => $result['changed'] ) );
	}

	/**
	 * Missing BuddyNext tables plus missing columns.
	 *
	 * @return int
	 */
	private static function missing_schema_count(): int {
		return count( \BuddyNext\Core\Installer::missing_tables() ) + (int) array_sum( array_map( 'count', \BuddyNext\Core\Installer::missing_columns() ) );
	}

	/**
	 * Move unedited email templates to the current default wording.
	 *
	 * @return void
	 */
	public function handle_restore_emails(): void {
		$this->guard( 'bn_tools_restore_emails' );
		$this->redirect_back( 'emails_restored', array( 'bn_n' => self::run( 'restore-emails' )['changed'] ) );
	}

	/**
	 * Kick off a full search-index rebuild (async via Action Scheduler, or WP-Cron
	 * fallback). Idempotent and safe to run any time.
	 *
	 * @return void
	 */
	public function handle_reindex_search(): void {
		$this->guard( 'bn_tools_reindex_search' );
		self::run( 'reindex-search' );
		$this->redirect_back( 'search_reindexing' );
	}

	/**
	 * Save the data-on-uninstall policy option.
	 *
	 * @return void
	 */
	public function handle_uninstall_policy(): void {
		$this->guard( 'bn_tools_uninstall_policy' );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() verifies the nonce.
		$delete = isset( $_POST['delete_data'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['delete_data'] ) );

		// Switching the wipe ON needs the typed word, whether it came from the dialog
		// (which writes it into the hidden field) or, with JavaScript off, from the
		// field the form shows instead. Turning it off, or re-saving it on, never does.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() verifies the nonce.
		$typed = isset( $_POST['confirm_wipe'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['confirm_wipe'] ) ) ) : '';
		if ( $delete && ! get_option( 'buddynext_delete_data_on_uninstall', false ) && self::confirm_word() !== $typed ) {
			$this->redirect_back( 'uninstall_wipe_unconfirmed' );
		}

		update_option( 'buddynext_delete_data_on_uninstall', $delete ? 1 : 0 );

		$this->redirect_back( $delete ? 'uninstall_wipe_on' : 'uninstall_wipe_off' );
	}

	/**
	 * The word an owner types to switch the data wipe on.
	 *
	 * @return string
	 */
	private static function confirm_word(): string {
		return _x( 'DELETE', 'word typed to confirm data removal', 'buddynext' );
	}

	/**
	 * Process a batch of the background queue immediately.
	 *
	 * Runs Action Scheduler's own bounded queue runner (respects its time and
	 * memory limits, so it cannot run away), letting an owner clear a backlog on
	 * demand instead of waiting for the next scheduled pass. No-op when Action
	 * Scheduler is unavailable.
	 *
	 * @return void
	 */
	public function handle_run_queue(): void {
		$this->guard( 'bn_tools_run_queue' );
		self::run( 'run-queue' );
		$this->redirect_back( 'queue_ran' );
	}

	/**
	 * Flush the BuddyNext cache group.
	 *
	 * @return void
	 */
	public function handle_flush_cache(): void {
		$this->guard( 'bn_tools_flush_cache' );
		self::run( 'flush-cache' );
		$this->redirect_back( 'flushed' );
	}

	/**
	 * Stream a JSON export of every BuddyNext option.
	 *
	 * @return void
	 */
	public function handle_export(): void {
		$this->guard( 'bn_tools_export' );

		$payload = array(
			'plugin'      => 'buddynext',
			'version'     => defined( 'BUDDYNEXT_VERSION' ) ? BUDDYNEXT_VERSION : '',
			'exported_at' => gmdate( 'c' ),
			'options'     => $this->collect_options(),
		);

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="buddynext-settings.json"' );
		echo wp_json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		exit;
	}

	/**
	 * Import settings from an uploaded JSON export.
	 *
	 * Only keys that already exist as BuddyNext options are written, so a
	 * tampered file cannot inject arbitrary options.
	 *
	 * @return void
	 */
	public function handle_import(): void {
		$this->guard( 'bn_tools_import' );

		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.NonceVerification.Missing -- Nonce verified in guard() via check_admin_referer(); tmp_name read as-is for finfo/upload checks.
		$tmp = isset( $_FILES['bn_settings_file']['tmp_name'] ) ? (string) $_FILES['bn_settings_file']['tmp_name'] : '';
		$err = isset( $_FILES['bn_settings_file']['error'] ) ? (int) $_FILES['bn_settings_file']['error'] : UPLOAD_ERR_NO_FILE;
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.NonceVerification.Missing

		if ( UPLOAD_ERR_OK !== $err || '' === $tmp || ! is_uploaded_file( $tmp ) ) {
			$this->redirect_back( 'import_failed' );
		}

		// Validate the upload's MIME type before reading it. finfo inspects the
		// file's own bytes, so a renamed binary cannot pass as a settings export
		// (the browser-sent type is never trusted). The JSON structure is still
		// validated below — this is defence in depth, matching the CSV-invite
		// import guard in InviteController.
		// Without fileinfo the server cannot check the file, so the import is refused
		// with a message naming the missing extension rather than fataling.
		$detected = \BuddyNext\Support\Text::file_mime( $tmp );
		if ( null === $detected ) {
			$this->redirect_back( 'import_no_fileinfo' );
		}
		$allowed_mime = array( 'application/json', 'text/json', 'text/plain' );
		if ( '' !== $detected && ! in_array( $detected, $allowed_mime, true ) ) {
			$this->redirect_back( 'import_failed' );
		}

		$raw  = (string) file_get_contents( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) || empty( $data['options'] ) || ! is_array( $data['options'] ) ) {
			$this->redirect_back( 'import_failed' );
		}

		// Only keys the export itself would carry are written, so a tampered file
		// cannot inject arbitrary options. A key the target has never saved is fine.
		$applied = 0;
		$skipped = 0;
		foreach ( $data['options'] as $key => $value ) {
			if ( $this->is_exportable( (string) $key ) ) {
				update_option( (string) $key, $value );
				++$applied;
			} else {
				++$skipped;
			}
		}

		( new CacheService() )->forget_group();
		$this->redirect_back(
			$applied > 0 ? 'imported' : 'import_empty',
			array(
				'bn_n'       => $applied,
				'bn_skipped' => $skipped,
			)
		);
	}

	// ── Helpers ─────────────────────────────────────────────────────────────

	/**
	 * Options that are the site's own bookkeeping, not settings: schema and
	 * version markers, "already seeded" flags, setup state and the hub page IDs.
	 * Moving them to another site would roll its migrations back or point its hub
	 * pages at pages that do not exist there. Also the uninstall data wipe: only the
	 * Tools form, with the typed word, may switch it on, so a file never carries it.
	 */
	private const INTERNAL_STATE = '/(_version|_v|_seeded|_migrated|_migration|_schema_alters|_sig|setup_complete|_gate_since|_last_reindex|_preset_activated|_email_defaults|_flag_convergence)$|^buddynext_(pro_)?page_|^buddynext_delete_data_on_uninstall$/';

	/**
	 * Whether a settings export carries this option, and an import may write it.
	 * One rule for both directions, so a file can never write what it would not
	 * have exported.
	 *
	 * @param string $name Option name.
	 * @return bool
	 */
	private function is_exportable( string $name ): bool {
		/**
		 * Filter the option-name prefixes the settings export covers. Pro adds its own.
		 *
		 * @param string[] $prefixes Option-name prefixes.
		 */
		$prefixes = (array) apply_filters( 'buddynext_export_option_prefixes', array( 'buddynext_', 'bn_' ) );
		$matches  = false;
		foreach ( $prefixes as $prefix ) {
			if ( str_starts_with( $name, (string) $prefix ) ) {
				$matches = true;
				break;
			}
		}

		return $matches
			&& 'bn_demo_manifest' !== $name
			&& ! preg_match( self::INTERNAL_STATE, $name )
			&& ! $this->is_sensitive_option( $name );
	}

	/**
	 * Every exportable option as key => value.
	 *
	 * @return array<string,mixed>
	 */
	private function collect_options(): array {
		global $wpdb;
		$prefixes = (array) apply_filters( 'buddynext_export_option_prefixes', array( 'buddynext_', 'bn_' ) );
		$likes    = array();
		foreach ( $prefixes as $prefix ) {
			$likes[] = $wpdb->prepare( 'option_name LIKE %s', $wpdb->esc_like( (string) $prefix ) . '%' );
		}
		if ( ! $likes ) {
			return array();
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- each LIKE above went through prepare().
		$names = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE " . implode( ' OR ', $likes ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

		$out = array();
		foreach ( (array) $names as $name ) {
			if ( ! $this->is_exportable( (string) $name ) ) {
				continue;
			}
			$value = get_option( (string) $name );
			// A built-in asset saved as an absolute URL points at THIS site; the importing site
			// falls back to its own copy instead of hot-linking this one.
			if ( is_string( $value ) && str_starts_with( $value, BUDDYNEXT_URL ) ) {
				continue;
			}
			$out[ (string) $name ] = $value;
		}
		return $out;
	}

	/**
	 * Whether an option holds a secret that must never be written to a settings
	 * export (license keys, webhook/Stripe secrets, API keys, push credentials).
	 * Pattern-based so new secret-bearing options are covered automatically.
	 *
	 * @param string $name Option name.
	 * @return bool
	 */
	private function is_sensitive_option( string $name ): bool {
		$needles = array( 'token', 'secret', 'api_key', 'apikey', 'license_key', 'private_key', 'access_token', 'service_account', 'password', '_salt' );
		// Holds each provider's client secret under a name the needles miss.
		$sensitive = 'buddynext_social_login' === $name;
		foreach ( $needles as $needle ) {
			if ( false !== strpos( $name, $needle ) ) {
				$sensitive = true;
				break;
			}
		}

		/**
		 * Filter whether a BuddyNext option is treated as sensitive (excluded from
		 * the settings export).
		 *
		 * @param bool   $sensitive Whether the option is sensitive.
		 * @param string $name      Option name.
		 */
		return (bool) apply_filters( 'buddynext_export_option_is_sensitive', $sensitive, $name );
	}

	/**
	 * Render a single recount button form.
	 *
	 * @param string $what  Recount family key.
	 * @param string $label Button label.
	 * @return void
	 */
	/**
	 * Render a one-click tool form posting to admin-post with its own nonce.
	 *
	 * @param string $action admin-post action (also the nonce action).
	 * @param string $label  Button label.
	 * @return void
	 */
	private function tool_button( string $action, string $label ): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bn-mod-action-form">
			<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
			<?php wp_nonce_field( $action ); ?>
			<button type="submit" class="bn-btn" data-variant="secondary"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	/**
	 * Render a single recount button form.
	 *
	 * @param string $what  Recount family key.
	 * @param string $label Button label.
	 * @return void
	 */
	private function recount_button( string $what, string $label ): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bn-mod-action-form">
			<input type="hidden" name="action" value="bn_tools_recount">
			<input type="hidden" name="what" value="<?php echo esc_attr( $what ); ?>">
			<?php wp_nonce_field( 'bn_tools_recount' ); ?>
			<button type="submit" class="bn-btn" data-variant="secondary"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	/**
	 * Capability + nonce guard for handlers.
	 *
	 * @param string $action Nonce/action name.
	 * @return void
	 */
	private function guard( string $action ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'buddynext' ), 403 );
		}
		check_admin_referer( $action );
	}

	/**
	 * Redirect back to the Tools tab with a result flag.
	 *
	 * @param string               $result Result slug.
	 * @param array<string, mixed> $extra  Extra query args (e.g. bn_n, a count the notice reports).
	 * @return void
	 */
	private function redirect_back( string $result, array $extra = array() ): void {
		// Use the canonical Hub URL builder (origin section 'settings', slug
		// 'tools') so the redirect honours the IA placement map. Hardcoding
		// page=buddynext sent the user to General Settings whenever the Tools tab
		// was relocated to another section's page.
		wp_safe_redirect(
			AdminHub::tab_url( 'settings', 'tools', array_merge( array( 'bn_tools' => $result ), $extra ) )
		);
		exit;
	}

	/**
	 * The count a result notice reports (bn_n on the redirect).
	 *
	 * @return int
	 */
	private function result_count(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice value.
		return isset( $_GET['bn_n'] ) ? absint( wp_unslash( $_GET['bn_n'] ) ) : 0;
	}

	/**
	 * How many import entries were left alone (bn_skipped on the redirect).
	 *
	 * @return int
	 */
	private function skipped_count(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice value.
		return isset( $_GET['bn_skipped'] ) ? absint( wp_unslash( $_GET['bn_skipped'] ) ) : 0;
	}

	/**
	 * Map a result flag to a human message.
	 *
	 * @param string $result Result slug.
	 * @return string
	 */
	private function result_message( string $result ): string {
		switch ( $result ) {
			case 'recounted':
				return __( 'Counters recomputed.', 'buddynext' );
			case 'db_ok':
				return __( 'Database checked: every BuddyNext table and column is present. Nothing to repair.', 'buddynext' );
			case 'db_repaired':
				/* translators: %d: number of tables and columns created. */
				return sprintf( _n( 'Database repaired: %d missing table or column was created.', 'Database repaired: %d missing tables and columns were created.', $this->result_count(), 'buddynext' ), $this->result_count() );
			case 'db_partial':
				return __( 'Some missing database structure could not be created. The reason from the database is shown below. The usual cause is a database user without permission to create or alter tables, which your host can fix.', 'buddynext' );
			case 'emails_restored':
				/* translators: %d: number of email templates. */
				return sprintf( _n( '%d unedited email was updated to the latest default wording.', '%d unedited emails were updated to the latest default wording.', $this->result_count(), 'buddynext' ), $this->result_count() );
			case 'flushed':
				return __( 'Cache flushed.', 'buddynext' );
			case 'search_reindexing':
				return __( 'Search index rebuild started. It runs in the background and may take a few minutes on large communities.', 'buddynext' );
			case 'queue_ran':
				return __( 'Processed a batch of background tasks. Large backlogs clear over several runs.', 'buddynext' );
			case 'uninstall_wipe_on':
				return __( 'Saved. Deleting BuddyNext will now erase all community data (except financial records).', 'buddynext' );
			case 'uninstall_wipe_unconfirmed':
				return sprintf(
					/* translators: %s: the word to type, e.g. DELETE */
					__( 'Not saved. To switch data removal on, tick the box and type %s to confirm.', 'buddynext' ),
					self::confirm_word()
				);
			case 'uninstall_wipe_off':
				return __( 'Saved. Deleting BuddyNext will keep your community data so a reinstall restores it.', 'buddynext' );
			case 'imported':
				/* translators: 1: settings applied, 2: settings skipped. */
				return sprintf( __( 'Settings imported: %1$d applied, %2$d skipped (this site keeps its own version, page and setup state).', 'buddynext' ), $this->result_count(), $this->skipped_count() );
			case 'import_empty':
				return __( 'Import file had no recognised BuddyNext settings.', 'buddynext' );
			case 'import_failed':
				return __( 'Could not read that import file.', 'buddynext' );
			case 'import_no_fileinfo':
				return __( 'This server cannot check uploaded files because the PHP fileinfo extension is missing. Ask your host to enable it, then import again.', 'buddynext' );
			default:
				return '';
		}
	}
}
