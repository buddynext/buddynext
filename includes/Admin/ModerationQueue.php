<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Admin Moderation queue (Moderation section).
 *
 * BuddyNext already has a full moderation engine (reports, strikes,
 * suspensions, appeals) exposed over REST and on the per-space front-end
 * manage screens — but there was no central wp-admin surface, so site admins
 * could not triage everything in one place. This class fills the reserved
 * `moderation` AdminHub section with three tabs:
 *
 *   Reports     — the pending/escalated report queue, with per-report actions
 *                 (dismiss, resolve, resolve + remove content, escalate) plus
 *                 author actions (strike, suspend).
 *   Suspensions — every active suspension, with one-click lift.
 *   Appeals     — pending appeals awaiting a decision (approve / deny).
 *
 * Everything routes through ModerationService (the same engine the REST
 * controller uses); this is purely an admin UI over it. Actions post to
 * admin-post.php, run synchronously, and redirect back with a notice —
 * matching the Members admin convention.
 *
 * @package BuddyNext\Admin
 */

declare( strict_types=1 );

namespace BuddyNext\Admin;

use BuddyNext\Spaces\SpaceVisibility;
use BuddyNext\Moderation\ModerationService;

/**
 * Renders the admin moderation queue and handles its actions.
 */
class ModerationQueue {

	/**
	 * The capability that opens the daily moderation tabs (Pending, Reports,
	 * Suspensions, Log). Private to this screen and never stored on a role:
	 * grant_moderate_cap() answers it from the community ability layer, so a
	 * BuddyNext moderator works these tabs without holding manage_options.
	 */
	public const CAP = 'buddynext_moderate';

	/**
	 * Per-request answers to CAP, keyed by user id.
	 *
	 * @var array<int, bool>
	 */
	private static array $moderate_answers = array();

	/**
	 * Register hooks + the three moderation tabs.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_post_bn_mod_report_action', array( $this, 'handle_report_action' ) );
		add_action( 'admin_post_bn_mod_user_action', array( $this, 'handle_user_action' ) );
		add_action( 'admin_post_bn_mod_appeal_action', array( $this, 'handle_appeal_action' ) );
		add_action( 'admin_post_bn_mod_premod_action', array( $this, 'handle_premod_action' ) );
		add_action( 'admin_post_bn_mod_log_export', array( $this, 'handle_export_log' ) );
		add_action( 'admin_post_bn_mod_run_now', array( $this, 'handle_run_now' ) );
		add_filter( 'user_has_cap', array( $this, 'grant_moderate_cap' ), 10, 4 );

		// Pending approval queue first — it is proactive (clear held posts so they
		// go live) rather than reactive like reports. Hidden by AdminHub when the
		// pre-moderation feature is off, but the tab itself always registers so a
		// held post is never stranded.
		AdminHub::register_tab(
			'moderation',
			'pending',
			__( 'Pending', 'buddynext' ),
			array( $this, 'render_pending' ),
			array(
				'position' => 5,
				'cap'      => self::CAP,
				'subtitle' => __( 'Posts held for approval. Approve them to publish, or reject to remove.', 'buddynext' ),
				// Counter pill on the tab so the owner sees at a glance how many
				// posts are held for approval without opening the tab.
				'badge'    => static fn(): int => ( new \BuddyNext\Feed\PostService() )->count_pending(),
			)
		);
		AdminHub::register_tab(
			'moderation',
			'reports',
			__( 'Reports', 'buddynext' ),
			array( $this, 'render_reports' ),
			array(
				'position' => 10,
				'cap'      => self::CAP,
				'subtitle' => __( 'Content members flagged. Review each report, then act or dismiss it.', 'buddynext' ),
			)
		);
		AdminHub::register_tab(
			'moderation',
			'suspensions',
			__( 'Suspensions', 'buddynext' ),
			array( $this, 'render_suspensions' ),
			array(
				'position' => 20,
				'cap'      => self::CAP,
				'subtitle' => __( 'Members currently suspended, with the reason and when it ends.', 'buddynext' ),
			)
		);
		AdminHub::register_tab(
			'moderation',
			'appeals',
			__( 'Appeals', 'buddynext' ),
			array( $this, 'render_appeals' ),
			array(
				'position' => 30,
				// No CAP: deciding an appeal reviews a moderator's own call, so it
				// stays with site admins (separation of duties, resolve-appeals).
				'subtitle' => __( 'Members asking for a moderation decision to be reviewed.', 'buddynext' ),
			)
		);
		AdminHub::register_tab(
			'moderation',
			'log',
			__( 'Moderation Log', 'buddynext' ),
			array( $this, 'render_log' ),
			array(
				'position' => 40,
				'cap'      => self::CAP,
				'subtitle' => __( 'A record of every moderation action, who took it and when.', 'buddynext' ),
			)
		);
	}

	/**
	 * Answer CAP from the community ability layer.
	 *
	 * Only answers when CAP itself is asked, so every other capability check
	 * passes straight through (and the manage_options check inside
	 * can_moderate_site() cannot loop back here). Same pattern as
	 * WPMediaVerseBridge::grant_media_moderation().
	 *
	 * @param array<string, bool> $allcaps Capabilities the user holds.
	 * @param string[]            $caps    Primitive capabilities being checked.
	 * @param array<int, mixed>   $args    Original has_cap() arguments.
	 * @param \WP_User|null       $user    The user.
	 * @return array<string, bool>
	 */
	public function grant_moderate_cap( $allcaps, $caps, $args, $user = null ): array {
		$allcaps = (array) $allcaps;
		if ( ! in_array( self::CAP, (array) $caps, true ) || ! $user instanceof \WP_User || $user->ID <= 0 ) {
			return $allcaps;
		}

		// The hub asks once per tab and per menu entry; answer once per member per request.
		$uid = (int) $user->ID;
		if ( ! isset( self::$moderate_answers[ $uid ] ) ) {
			self::$moderate_answers[ $uid ] = buddynext_service( 'roles' )->can_moderate_site( $uid );
		}
		$allcaps[ self::CAP ] = self::$moderate_answers[ $uid ];

		return $allcaps;
	}

	/**
	 * Enqueue the shared row "more" (kebab) dropdown wiring on the Moderation
	 * page only — the Reports tab's row-actions overflow menu depends on it
	 * (same component as Members/Spaces, see assets/js/admin/more-menu.js).
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( false === strpos( $hook_suffix, 'buddynext-moderation' ) ) {
			return;
		}

		$plugin_url = defined( 'BUDDYNEXT_URL' ) ? BUDDYNEXT_URL : plugin_dir_url( dirname( __DIR__, 2 ) . '/buddynext.php' );
		$version    = defined( 'BUDDYNEXT_VERSION' ) ? BUDDYNEXT_VERSION : '1.0.0';

		wp_enqueue_script(
			'bn-admin-more-menu',
			$plugin_url . 'assets/js/admin/more-menu.js',
			array(),
			$version,
			true
		);

		// Suspend asks for a reason, length and hide-posts in the same confirm modal
		// the Members screen uses (one dialog, one reader: Members::suspension_from_request()).
		wp_enqueue_style( 'bn-admin-members', $plugin_url . 'assets/css/bn-admin-members.css', array( 'bn-admin' ), $version );
		wp_enqueue_script( 'bn-admin-members', $plugin_url . 'assets/js/admin/members.js', array( 'wp-i18n', 'bn-admin-more-menu' ), $version, true );
		wp_set_script_translations( 'bn-admin-members', 'buddynext', BUDDYNEXT_DIR . 'languages' );
		add_action( 'admin_footer', array( Members::class, 'render_confirm_modal' ) );
	}

	// ── Renderers ───────────────────────────────────────────────────────────

	/**
	 * Render the report queue tab.
	 *
	 * @return void
	 */
	public function render_reports(): void {
		$this->maybe_notice();

		// Filters + pagination. The queue can hold thousands of reports; the old
		// hardcoded per_page=50 with no paging capped the admin at 50 groups and
		// gave no way to narrow by type/reason or reorder (big-site checklist).
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only GET filters on an admin screen.
		$page   = isset( $_GET['mod_page'] ) ? max( 1, absint( wp_unslash( $_GET['mod_page'] ) ) ) : 1;
		$type   = isset( $_GET['mod_type'] ) ? sanitize_key( wp_unslash( (string) $_GET['mod_type'] ) ) : '';
		$reason = isset( $_GET['mod_reason'] ) ? sanitize_key( wp_unslash( (string) $_GET['mod_reason'] ) ) : '';
		$sort   = ( isset( $_GET['mod_sort'] ) && 'reported' === $_GET['mod_sort'] ) ? 'reported' : 'recent';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$per_page = 20;
		$service  = new ModerationService();
		$queue    = $service->get_queue(
			array(
				'per_page'    => $per_page,
				'page'        => $page,
				'object_type' => $type,
				'reason'      => $reason,
				'sort'        => $sort,
			)
		);
		$items    = $queue['items'] ?? array();
		$total    = (int) ( $queue['total'] ?? 0 );
		$pages    = (int) ceil( $total / max( 1, $per_page ) );
		$filtered = ( '' !== $type || '' !== $reason );
		?>
		<div class="bn-settings-section bn-mod-queue" data-mod-queue>
			<div class="bn-ss-header">
				<span class="bn-ss-title"><?php esc_html_e( 'Report queue', 'buddynext' ); ?></span>
				<span class="bn-ss-count"><?php echo esc_html( (string) $total ); ?></span>
			</div>
			<div class="bn-ss-body">
				<?php $this->render_queue_filters( $type, $reason, $sort ); ?>
				<?php if ( empty( $items ) && $filtered ) : ?>
					<p><?php esc_html_e( 'No reports match these filters.', 'buddynext' ); ?></p>
				<?php elseif ( empty( $items ) ) : ?>
					<?php
					AdminPageBase::render_empty_state(
						__( 'Nothing to review. The queue is clear.', 'buddynext' ),
						__( 'Reports from members appear here with the content, the reason and who reported it.', 'buddynext' )
					);
					?>
				<?php else : ?>
				<div class="bn-table-wrap__scroll">
				<table class="widefat">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Reported content', 'buddynext' ); ?></th>
							<th><?php esc_html_e( 'Reason', 'buddynext' ); ?></th>
							<th><?php esc_html_e( 'Reporter', 'buddynext' ); ?></th>
							<th><?php esc_html_e( 'When', 'buddynext' ); ?></th>
							<th><?php esc_html_e( 'Actions', 'buddynext' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php
						// Resolve every reported object's label in one pass per type
						// before printing any row. Resolving them row by row is the
						// N+1 a queue this size exists to avoid.
						buddynext_prime_object_labels(
							array_map(
								static function ( array $bn_report ): array {
									return array(
										(string) ( $bn_report['object_type'] ?? '' ),
										(int) ( $bn_report['object_id'] ?? 0 ),
									);
								},
								$items
							)
						);
						?>
						<?php foreach ( $items as $report ) : ?>
							<?php $this->render_report_row( $report ); ?>
						<?php endforeach; ?>
					</tbody>
				</table>
				</div>
					<?php
					// Shared paginator, preserving the active filter/sort across pages.
					AdminPageBase::render_pagination(
						$page,
						$pages,
						$total,
						$per_page,
						static function ( int $p ) use ( $type, $reason, $sort ): string {
							$query = array( 'mod_page' => $p );
							if ( '' !== $type ) {
								$query['mod_type'] = $type;
							}
							if ( '' !== $reason ) {
								$query['mod_reason'] = $reason;
							}
							if ( 'recent' !== $sort ) {
								$query['mod_sort'] = $sort;
							}
							return add_query_arg( $query, remove_query_arg( array( 'mod_page', 'mod_type', 'mod_reason', 'mod_sort' ) ) );
						},
						__( 'Report queue pagination', 'buddynext' )
					);
					?>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the report-queue filter/sort bar (GET form). Resets to page 1 on apply.
	 *
	 * @param string $type   Active object-type filter ('' = all).
	 * @param string $reason Active reason filter ('' = all).
	 * @param string $sort   Active sort ('recent' | 'reported').
	 * @return void
	 */
	private function render_queue_filters( string $type, string $reason, string $sort ): void {
		$types = \BuddyNext\Core\ObjectLabels::report_type_labels();
		?>
		<form method="get" class="bn-mod-queue-filters">
			<?php
			// Preserve the admin page/tab routing params in the GET form.
			foreach ( array( 'page', 'tab' ) as $bn_keep ) {
				// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only GET filter/notice params on an admin screen; every value is sanitized here and escaped at output.
				$bn_val = isset( $_GET[ $bn_keep ] ) ? sanitize_key( wp_unslash( (string) $_GET[ $bn_keep ] ) ) : '';
				// phpcs:enable WordPress.Security.NonceVerification.Recommended
				if ( '' !== $bn_val ) {
					printf( '<input type="hidden" name="%s" value="%s">', esc_attr( $bn_keep ), esc_attr( $bn_val ) );
				}
			}
			?>
			<label class="screen-reader-text" for="bn-mod-type"><?php esc_html_e( 'Filter by content type', 'buddynext' ); ?></label>
			<select name="mod_type" id="bn-mod-type">
				<option value=""><?php esc_html_e( 'All content types', 'buddynext' ); ?></option>
				<?php foreach ( $types as $bn_key => $bn_label ) : ?>
					<option value="<?php echo esc_attr( $bn_key ); ?>" <?php selected( $type, $bn_key ); ?>><?php echo esc_html( $bn_label ); ?></option>
				<?php endforeach; ?>
			</select>

			<label class="screen-reader-text" for="bn-mod-reason"><?php esc_html_e( 'Filter by reason', 'buddynext' ); ?></label>
			<select name="mod_reason" id="bn-mod-reason">
				<option value=""><?php esc_html_e( 'All reasons', 'buddynext' ); ?></option>
				<?php foreach ( \BuddyNext\Moderation\ModerationService::reason_labels() as $bn_key => $bn_label ) : ?>
					<option value="<?php echo esc_attr( $bn_key ); ?>" <?php selected( $reason, $bn_key ); ?>><?php echo esc_html( $bn_label ); ?></option>
				<?php endforeach; ?>
			</select>

			<label class="screen-reader-text" for="bn-mod-sort"><?php esc_html_e( 'Sort', 'buddynext' ); ?></label>
			<select name="mod_sort" id="bn-mod-sort">
				<option value="recent" <?php selected( $sort, 'recent' ); ?>><?php esc_html_e( 'Newest first', 'buddynext' ); ?></option>
				<option value="reported" <?php selected( $sort, 'reported' ); ?>><?php esc_html_e( 'Most reported', 'buddynext' ); ?></option>
			</select>

			<button type="submit" class="bn-btn" data-variant="secondary"><?php esc_html_e( 'Apply', 'buddynext' ); ?></button>
		</form>
		<?php
	}

	/**
	 * Render the pre-moderation Pending tab: posts held for approval, oldest
	 * first, each with Approve / Reject. When the feature is off and the queue is
	 * empty, it tells the owner where to switch it on.
	 *
	 * @return void
	 */
	public function render_pending(): void {
		$this->maybe_notice();
		$service = new \BuddyNext\Feed\PostService();
		$total   = $service->count_pending();
		$items   = $total > 0 ? $service->get_pending_for_review( 50 ) : array();
		$mode    = \BuddyNext\Moderation\PreModerationService::mode();
		?>
		<div class="bn-settings-section bn-mod-queue" data-mod-queue>
			<div class="bn-ss-header">
				<span class="bn-ss-title"><?php esc_html_e( 'Posts awaiting approval', 'buddynext' ); ?></span>
				<span class="bn-ss-count"><?php echo esc_html( (string) $total ); ?></span>
			</div>
			<div class="bn-ss-body">
				<?php if ( empty( $items ) ) : ?>
					<?php
					// No "turn it on under Settings" any more - there is no setting to point
					// at. Pre-moderation is developer-only (see PreModerationService), so
					// telling an owner to go looking for a switch would send them nowhere.
					AdminPageBase::render_empty_state(
						__( 'Nothing waiting', 'buddynext' ),
						'off' === $mode
							? __( 'Posts go live as soon as they are written, unless a photo or file in them waits for approval. Reported content is handled under Reports.', 'buddynext' )
							: __( 'All held posts have been reviewed.', 'buddynext' )
					);
					?>
				<?php else : ?>
				<div class="bn-table-wrap__scroll">
				<table class="widefat">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Post', 'buddynext' ); ?></th>
							<th><?php esc_html_e( 'Author', 'buddynext' ); ?></th>
							<th><?php esc_html_e( 'Space', 'buddynext' ); ?></th>
							<th><?php esc_html_e( 'Held', 'buddynext' ); ?></th>
							<th><?php esc_html_e( 'Actions', 'buddynext' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $items as $row ) : ?>
							<?php $this->render_pending_row( $row ); ?>
						<?php endforeach; ?>
					</tbody>
				</table>
				</div>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render one held-post row with Approve / Reject controls.
	 *
	 * @param array<string,mixed> $row Hydrated pending post.
	 * @return void
	 */
	private function render_pending_row( array $row ): void {
		$post_id = (int) ( $row['id'] ?? 0 );
		$author  = (string) ( $row['author_name'] ?? '' );
		$space   = (string) ( $row['space_name'] ?? '' );
		$excerpt = buddynext_trim_words( buddynext_member_text( 'post', $post_id, (string) ( $row['content'] ?? '' ) ), 24, '…' );
		if ( '' === $excerpt && ! empty( $row['link_url'] ) ) {
			$excerpt = (string) $row['link_url'];
		}
		$bn_full_text = trim( buddynext_member_text( 'post', $post_id, (string) ( $row['content'] ?? '' ) ) );
		$bn_link      = (string) ( $row['link_url'] ?? '' );
		// A held post is hidden from the front end, so there is no public URL to
		// "view" it — the moderator must read the full text here to decide. The
		// cell shows the excerpt; when the content was trimmed (or carries a link),
		// it expands inline to the full content so they are not approving blind.
		$bn_has_more = ( '' !== $bn_full_text && str_word_count( $bn_full_text ) > 24 ) || '' !== $bn_link;
		$bn_label    = '' !== $excerpt ? $excerpt : sprintf( '%s #%d', esc_html__( 'Post', 'buddynext' ), $post_id );
		?>
		<tr>
			<td>
				<?php if ( $bn_has_more ) : ?>
					<details class="bn-mod-pending-content">
						<summary><?php echo buddynext_text_to_html( $bn_label ); ?></summary>
						<?php if ( '' !== $bn_full_text ) : ?>
							<div class="bn-mod-pending-content__full"><?php echo buddynext_text_to_html( $bn_full_text ); ?></div>
						<?php endif; ?>
						<?php if ( '' !== $bn_link ) : ?>
							<p class="bn-mod-pending-content__link">
								<a href="<?php echo esc_url( $bn_link ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $bn_link ); ?></a>
							</p>
						<?php endif; ?>
					</details>
				<?php else : ?>
					<?php echo buddynext_text_to_html( $bn_label ); ?>
				<?php endif; ?>
				<?php $this->render_pending_files( \BuddyNext\Feed\PostService::file_ids( $row ) ); ?>
			</td>
			<td><?php echo esc_html( '' !== $author ? $author : __( 'Unknown', 'buddynext' ) ); ?></td>
			<td><?php echo esc_html( '' !== $space ? $space : __( 'Main feed', 'buddynext' ) ); ?></td>
			<td><?php echo esc_html( $this->ago( (string) ( $row['created_at'] ?? '' ) ) ); ?></td>
			<td>
				<div class="bn-row-actions">
				<?php
				$this->action_form(
					'bn_mod_premod_action',
					array(
						'post_id' => $post_id,
						'op'      => 'approve',
					),
					__( 'Approve', 'buddynext' ),
					'primary',
					''
				);
				$this->action_form(
					'bn_mod_premod_action',
					array(
						'post_id' => $post_id,
						'op'      => 'reject',
					),
					__( 'Reject', 'buddynext' ),
					'delete',
					__( 'Reject and delete this post?', 'buddynext' )
				);
				?>
				</div>
			</td>
		</tr>
		<?php
	}

	/**
	 * The files of a waiting post, so nobody approves a photo without seeing it.
	 *
	 * @param int[] $file_ids Files.
	 * @return void
	 */
	private function render_pending_files( array $file_ids ): void {
		$repo = $file_ids ? \BuddyNext\Media\MediaClient::repo() : null;
		if ( ! is_object( $repo ) ) {
			return;
		}
		echo '<div class="bn-mod-pending-files">';
		foreach ( $file_ids as $file_id ) {
			$file  = (array) \BuddyNext\Media\MediaUrlResolver::descriptor( $file_id );
			$title = (string) $repo->get( $file_id, 'title' );
			$title = '' !== $title ? $title : __( 'Untitled file', 'buddynext' );
			$thumb = (string) ( $file['thumb'] ?? '' );
			$url   = (string) ( $file['url'] ?? '' );
			$url   = '' !== $url ? $url : (string) $repo->get_permalink( $file_id );
			printf(
				'<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
				esc_url( $url ),
				'' !== $thumb ? '<img src="' . esc_url( $thumb ) . '" alt="' . esc_attr( $title ) . '" width="64" height="64" loading="lazy">' : esc_html( $title )
			);
		}
		echo '</div>';
	}

	/**
	 * Render one report row with its action controls.
	 *
	 * @param array<string,mixed> $report Hydrated report.
	 * @return void
	 */
	private function render_report_row( array $report ): void {
		$report_id   = (int) ( $report['id'] ?? 0 );
		$object_type = (string) ( $report['object_type'] ?? '' );
		$object_id   = (int) ( $report['object_id'] ?? 0 );
		$reason      = (string) ( $report['reason'] ?? 'other' );
		$reporter    = get_userdata( (int) ( $report['reporter_id'] ?? 0 ) );
		$author_id   = $this->object_author( $object_type, $object_id );
		$escalated   = 'escalated' === ( $report['status'] ?? '' );
		?>
		<tr>
			<td>
				<?php
				// A moderator deciding whether to strike or suspend cannot act on
				// "User #519". Resolved through the same helper the log uses, so a
				// deleted target is named as deleted on both surfaces.
				$bn_label = buddynext_object_label( $object_type, $object_id );

				// The worklist has to be workable FROM THE ROW: show the first line of
				// the reported content and the author's name, so a moderator can judge
				// remove/strike/suspend without opening "View content" for every row
				// (card 10297106255). The id is kept for the developer, demoted to a
				// muted reference below — never the only thing on screen. Falls back to
				// the id label for types with no text body (a reported member, a
				// media-only post).
				$bn_excerpt = \BuddyNext\Core\ObjectLabels::excerpt( $object_type, $object_id );
				$bn_author  = $author_id > 0 ? get_userdata( $author_id ) : null;

				// false = we checked and it is gone; null = not ours to answer (a
				// message, or a type an add-on claimed). Only a definite false
				// suppresses anything, so an unknowable type keeps every control.
				$bn_missing = ( false === buddynext_object_exists( $object_type, $object_id ) );

				// A "View content" link to something that no longer exists is a
				// promise the page cannot keep — it lands on a 404 or, worse, on
				// whatever now occupies that id.
				$bn_view_url = $bn_missing ? '' : \BuddyNext\Core\ObjectLabels::view_url( $object_type, $object_id );
				?>
				<strong><?php echo esc_html( '' !== $bn_excerpt ? $bn_excerpt : $bn_label ); ?></strong>
				<?php if ( $bn_author instanceof \WP_User ) : ?>
					<span class="bn-mod-author">
						<?php
						printf(
							/* translators: %s: display name of the person who wrote or uploaded it. */
							esc_html__( 'by %s', 'buddynext' ),
							esc_html( $bn_author->display_name )
						);
						?>
					</span>
				<?php endif; ?>
				<?php if ( '' !== $bn_view_url ) : ?>
					<a class="bn-mod-view-link" href="<?php echo esc_url( $bn_view_url ); ?>" target="_blank" rel="noopener">
						<?php esc_html_e( 'View content', 'buddynext' ); ?>
					</a>
				<?php endif; ?>
				<?php if ( '' !== $bn_excerpt ) : ?>
					<span class="description bn-mod-object-ref"><?php echo esc_html( $bn_label ); ?></span>
				<?php endif; ?>
				<?php if ( $escalated ) : ?>
					<span class="bn-badge" data-tone="warn"><?php esc_html_e( 'Escalated', 'buddynext' ); ?></span>
				<?php endif; ?>
				<?php if ( ! empty( $report['notes'] ) ) : ?>
					<p class="description"><?php echo esc_html( (string) $report['notes'] ); ?></p>
				<?php endif; ?>
			</td>
			<td>
				<?php
				// Consolidated rows carry every distinct reason; fall back to the
				// single reason for legacy/single-row reads.
				$bn_reasons = ( ! empty( $report['reasons'] ) && is_array( $report['reasons'] ) ) ? $report['reasons'] : array( $reason );
				$bn_labels  = array_map(
					static function ( $r ) {
						return \BuddyNext\Moderation\ModerationService::reason_label( (string) $r );
					},
					$bn_reasons
				);
				echo esc_html( implode( ', ', $bn_labels ) );
				?>
			</td>
			<td>
				<?php
				$bn_report_count = (int) ( $report['report_count'] ?? 1 );
				if ( $bn_report_count > 1 ) {
					printf(
						/* translators: %d: number of users who reported this content */
						esc_html( _n( 'Reported by %d member', 'Reported by %d members', $bn_report_count, 'buddynext' ) ),
						(int) $bn_report_count
					);
				} elseif ( $reporter ) {
					echo esc_html( $reporter->display_name );
				} elseif ( 0 === (int) ( $report['reporter_id'] ?? 0 ) ) {
					// reporter_id 0 is the system: an auto-moderation rule flagged this,
					// nobody reported it. Rendering that as "(unknown)" told the moderator
					// the reporter had been deleted, which is a different and worrying
					// story. Auto-flags now reach the queue from five surfaces, not one,
					// so this is the common case rather than a curiosity.
					echo esc_html__( 'System (auto-flagged)', 'buddynext' );
				} else {
					echo esc_html__( '(deleted member)', 'buddynext' );
				}
				?>
			</td>
			<td class="bn-nowrap"><?php echo esc_html( $this->ago( (string) ( $report['created_at'] ?? '' ) ) ); ?></td>
			<td>
				<div class="bn-row-actions">
					<?php
					// Primary, inline: the two actions a moderator reaches for most —
					// dismiss the report, or take the content down. Everything else
					// (card 10331285055: 8-10 flat buttons was unscannable) folds into
					// the row's "... More" overflow below.
					// Report actions render from the same ability guard() checks, so a
					// regraded role never sees a button that would 403.
					$bn_can_act = buddynext_can( get_current_user_id(), 'buddynext-moderation/dismiss' );
					if ( $bn_can_act ) {
						$this->report_button( $report_id, 'dismiss', __( 'Dismiss', 'buddynext' ), 'secondary' );
					}
					// "Remove content" only applies to removable objects — remove_object()
					// returns a 422 (bn_removal_unsupported) for user/space reports. Gate
					// the button on the same object types Community Admin does
					// (templates/community-admin.php), so a moderator is never shown an
					// action that always fails.
					//
					// Existence is the second half of the same rule. A report whose
					// target has since been deleted fails the same way and with the
					// same 422 — remove_object() finds nothing to take down — and a
					// queue accumulates those: this surfaced with six of them sitting
					// in the seeded queue, each still offering the button.
					if ( $bn_can_act && in_array( $object_type, ModerationService::removable_types(), true ) && ! $bn_missing ) {
						$this->report_button( $report_id, 'remove', __( 'Remove content', 'buddynext' ), 'delete', __( 'Remove the reported content? It is hidden, not hard-deleted.', 'buddynext' ) );
					}
					?>
					<div class="bn-more-menu" data-uid="<?php echo absint( $report_id ); ?>">
						<button type="button" class="bn-more-btn" aria-label="<?php /* translators: %d: report id. */ echo esc_attr( sprintf( __( 'More actions for report #%d', 'buddynext' ), $report_id ) ); ?>">
							<?php echo \BuddyNext\Core\IconService::render( 'more-horizontal' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						</button>
						<div class="bn-more-dropdown">
							<?php
							if ( $bn_can_act ) {
								$this->report_button( $report_id, 'resolve', __( 'Resolve', 'buddynext' ), 'secondary', '', true );
							}
							// Content warning: a softer alternative to removal, post-only (the
							// blur/reveal overlay renders on posts). Without this the warning
							// could only be set via a raw REST call (card 10325560448).
							if ( $bn_can_act && 'post' === $object_type && ! $bn_missing ) {
								$this->content_warning_controls( $report_id, $object_id );
							}
							if ( $bn_can_act && ! $escalated ) {
								$this->report_button( $report_id, 'escalate', __( 'Escalate', 'buddynext' ), 'secondary', '', true );
							}
							if ( $author_id > 0 && 'user' !== $object_type ) {
								$this->user_inline_actions( $author_id, 'author' );
							} elseif ( 'user' === $object_type && $object_id > 0 ) {
								$this->user_inline_actions( $object_id, 'member' );
							}
							?>
						</div>
					</div>
				</div>
			</td>
		</tr>
		<?php
	}

	/**
	 * Render the active-suspensions tab.
	 *
	 * @return void
	 */
	public function render_suspensions(): void {
		$this->maybe_notice();
		$service  = new ModerationService();
		$per_page = 50;
		$total    = $service->count_active_suspensions();
		$pages    = max( 1, (int) ceil( $total / $per_page ) );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only page number.
		$page = min( $pages, max( 1, absint( wp_unslash( $_GET['sus_page'] ?? 1 ) ) ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$suspensions = $service->get_active_suspensions( $per_page, ( $page - 1 ) * $per_page );

		// Prime both members per row in one pass - the suspended member and whoever
		// suspended them - so a long suspension list stays two queries rather than
		// two per row.
		$bn_sus_pairs = array();
		foreach ( $suspensions as $bn_sus_row ) {
			$bn_sus_pairs[] = array( 'user', (int) $bn_sus_row['user_id'] );
			if ( (int) ( $bn_sus_row['suspended_by'] ?? 0 ) > 0 ) {
				$bn_sus_pairs[] = array( 'user', (int) $bn_sus_row['suspended_by'] );
			}
		}
		buddynext_prime_object_labels( $bn_sus_pairs );
		$bn_viewer = get_current_user_id();
		?>
		<div class="bn-settings-section">
			<div class="bn-ss-header">
				<span class="bn-ss-title"><?php esc_html_e( 'Active suspensions', 'buddynext' ); ?></span>
				<span class="bn-ss-count"><?php echo esc_html( number_format_i18n( $total ) ); ?></span>
			</div>
			<div class="bn-ss-body">
				<?php if ( empty( $suspensions ) ) : ?>
					<?php
					AdminPageBase::render_empty_state(
						__( 'No members are currently suspended.', 'buddynext' ),
						__( 'A suspended member appears here with the reason, who suspended them and when it ends.', 'buddynext' )
					);
					?>
				<?php else : ?>
				<div class="bn-table-wrap__scroll">
				<table class="widefat">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Member', 'buddynext' ); ?></th>
							<th><?php esc_html_e( 'Reason', 'buddynext' ); ?></th>
							<th><?php esc_html_e( 'Suspended by', 'buddynext' ); ?></th>
							<th><?php esc_html_e( 'Expires', 'buddynext' ); ?></th>
							<th><?php esc_html_e( 'Actions', 'buddynext' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $suspensions as $s ) : ?>
							<tr>
								<td><?php echo esc_html( buddynext_member_label( (int) $s['user_id'] ) ); ?></td>
								<td><?php echo esc_html( (string) ( ! empty( $s['reason'] ) ? $s['reason'] : __( '(no reason given)', 'buddynext' ) ) ); ?></td>
								<?php
								// suspended_by is 0 for an automatic strike-threshold sanction and a
								// moderator id otherwise. Until 1.1.6 automated suspensions never
								// applied, so every row here was necessarily a person; now that they
								// do, "who decided this" is the first question an appeal raises and
								// the table could not answer it. The value was already stored - this
								// is a column, not new plumbing. Matches the moderation log's own
								// treatment, including "Deleted member (#id)" for a removed account.
								?>
								<td><?php echo esc_html( buddynext_member_label( (int) ( $s['suspended_by'] ?? 0 ), __( 'System', 'buddynext' ) ) ); ?></td>
								<td><?php echo esc_html( $s['expires_at'] ? $this->ago( (string) $s['expires_at'] ) : __( 'Permanent', 'buddynext' ) ); ?></td>
								<td>
									<?php
									// The rule unsuspend_user() enforces, from the one predicate.
									if ( $service->can_lift_suspension( $bn_viewer, (int) $s['user_id'], (int) ( $s['suspended_by'] ?? 0 ) ) ) {
										$this->user_button( (int) $s['user_id'], 'unsuspend', __( 'Lift suspension', 'buddynext' ), 'secondary' );
									}
									?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				</div>
					<?php
					AdminPageBase::render_pagination(
						$page,
						$pages,
						$total,
						$per_page,
						static fn( int $p ): string => add_query_arg( 'sus_page', $p > 1 ? $p : false ),
						__( 'Suspensions pagination', 'buddynext' )
					);
					?>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the pending-appeals tab.
	 *
	 * @return void
	 */
	public function render_appeals(): void {
		$this->maybe_notice();
		$service = new ModerationService();
		$appeals = $service->get_pending_appeals();
		?>
		<div class="bn-settings-section">
			<div class="bn-ss-header">
				<span class="bn-ss-title"><?php esc_html_e( 'Pending appeals', 'buddynext' ); ?></span>
				<span class="bn-ss-count"><?php echo esc_html( (string) count( $appeals ) ); ?></span>
			</div>
			<div class="bn-ss-body">
				<?php if ( empty( $appeals ) ) : ?>
					<?php
					AdminPageBase::render_empty_state(
						__( 'No appeals are waiting for review.', 'buddynext' ),
						__( 'When a suspended member appeals, the request appears here for you to decide.', 'buddynext' )
					);
					?>
				<?php else : ?>
				<div class="bn-table-wrap__scroll">
				<table class="widefat">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Member', 'buddynext' ); ?></th>
							<th><?php esc_html_e( 'Appeal', 'buddynext' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $appeals as $a ) : ?>
							<tr>
								<td>
									<?php echo esc_html( buddynext_member_label( (int) $a['user_id'] ) ); ?>
									<span class="bn-appeal-when"><?php echo esc_html( $this->ago( (string) ( $a['created_at'] ?? '' ) ) ); ?></span>
								</td>
								<td>
									<?php // The decision sits under the words it answers, so both show on a phone without scrolling sideways. ?>
									<?php if ( '' !== $a['suspension'] ) : ?>
										<p class="bn-appeal-when"><?php echo esc_html( $a['suspension'] ); ?></p>
									<?php endif; ?>
									<p class="bn-appeal-message"><?php echo esc_html( (string) $a['message'] ); ?></p>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bn-appeal-decision">
										<input type="hidden" name="action" value="bn_mod_appeal_action">
										<input type="hidden" name="appeal_id" value="<?php echo esc_attr( (string) (int) $a['id'] ); ?>">
										<?php wp_nonce_field( 'bn_mod_appeal_action' ); ?>
										<input type="text" class="bn-input" name="reviewer_note" maxlength="500"
											placeholder="<?php esc_attr_e( 'Optional note', 'buddynext' ); ?>"
											aria-label="<?php esc_attr_e( 'Note for the member (optional)', 'buddynext' ); ?>">
										<button type="submit" name="decision" value="approved" class="bn-btn" data-variant="primary" data-size="sm"><?php esc_html_e( 'Approve', 'buddynext' ); ?></button>
										<button type="submit" name="decision" value="denied" class="bn-btn" data-variant="secondary" data-size="sm"><?php esc_html_e( 'Deny', 'buddynext' ); ?></button>
									</form>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				</div>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the Moderation Log (audit trail) tab — a paginated, read-only view
	 * of bn_mod_log so site owners can review every moderator action.
	 *
	 * @return void
	 */
	public function render_log(): void {
		$filters  = self::log_filters();
		$page     = $filters['page'];
		$per_page = 30;
		$result   = ( new \BuddyNext\Moderation\ModerationLogService() )->get_log(
			array_merge(
				$filters['query'],
				array(
					'page'     => $page,
					'per_page' => $per_page,
				)
			)
		);
		$items    = (array) ( $result['items'] ?? array() );
		$total    = (int) ( $result['total'] ?? 0 );
		$pages    = (int) ceil( $total / $per_page );

		// Notices for the Run-now / export flow.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only notice flag; the actions themselves are nonce-checked.
		$bn_flag = isset( $_GET['bn_modlog'] ) ? sanitize_key( wp_unslash( $_GET['bn_modlog'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( 'ran' === $bn_flag ) {
			AdminPageBase::render_notice( __( 'Moderation jobs queued to run now.', 'buddynext' ), 'success' );
		}
		?>
		<div class="bn-settings-section">
			<div class="bn-ss-header">
				<span class="bn-ss-title"><?php esc_html_e( 'Moderation log', 'buddynext' ); ?></span>
				<span class="bn-ss-count"><?php echo esc_html( (string) $total ); ?></span>
			</div>
			<div class="bn-ss-body">
				<?php $this->render_log_toolbar( $filters ); ?>
				<?php if ( empty( $items ) ) : ?>
					<div class="bn-empty">
						<p class="bn-empty__title"><?php echo esc_html( $filters['query'] ? __( 'No actions match these filters', 'buddynext' ) : __( 'No moderator actions have been recorded yet', 'buddynext' ) ); ?></p>
					</div>
				<?php else : ?>
				<div class="bn-table-wrap__scroll">
				<table class="widefat">
					<thead>
						<tr>
							<th><?php esc_html_e( 'When', 'buddynext' ); ?></th>
							<th><?php esc_html_e( 'Moderator', 'buddynext' ); ?></th>
							<th><?php esc_html_e( 'Action', 'buddynext' ); ?></th>
							<th><?php esc_html_e( 'Target member', 'buddynext' ); ?></th>
							<th><?php esc_html_e( 'Object', 'buddynext' ); ?></th>
							<th><?php esc_html_e( 'Note', 'buddynext' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php
						// Same one-pass resolve as the report queue above.
						buddynext_prime_object_labels(
							array_map(
								static function ( array $bn_row ): array {
									return array(
										(string) ( $bn_row['object_type'] ?? '' ),
										(int) ( $bn_row['object_id'] ?? 0 ),
									);
								},
								$items
							)
						);

						foreach ( $items as $row ) :
							// The object column used to print "post #4046" whether or not
							// that post still existed, while the member columns already
							// said "Deleted member (#2204)". Since bn_mod_log rows now
							// deliberately outlive their targets, that asymmetry applies
							// to every deleted post and space: a moderator reading the
							// audit trail could not tell a live target from a destroyed
							// one, which matters most in exactly the audit case.
							//
							// The two get_userdata() calls that stood here were dead —
							// both cells render through buddynext_member_label() — so they
							// were two wasted lookups per row.
							$object = buddynext_object_label(
								(string) ( $row['object_type'] ?? '' ),
								(int) ( $row['object_id'] ?? 0 )
							);
							?>
							<tr>
								<td><?php echo esc_html( $this->ago( (string) ( $row['created_at'] ?? '' ) ) ); ?></td>
								<td><?php echo esc_html( buddynext_member_label( (int) ( $row['actor_id'] ?? 0 ), __( 'System', 'buddynext' ) ) ); ?></td>
								<td>
								<?php $bn_action_slug = (string) ( $row['action'] ?? '' ); ?>
								<span class="bn-badge" data-tone="neutral" title="<?php echo esc_attr( $bn_action_slug ); ?>"><?php echo esc_html( \BuddyNext\Moderation\ModerationLogService::action_label( $bn_action_slug ) ); ?></span>
							</td>
								<td><?php echo esc_html( buddynext_member_label( (int) ( $row['target_user_id'] ?? 0 ) ) ); ?></td>
								<td>
								<?php
								$bn_media_url = 'media' === ( $row['object_type'] ?? '' ) ? \BuddyNext\Core\ObjectLabels::view_url( 'media', (int) $row['object_id'] ) : '';
								if ( '' !== $bn_media_url ) {
									$bn_media_title = \BuddyNext\Core\ObjectLabels::excerpt( 'media', (int) $row['object_id'] );
									printf( '<a href="%s">%s</a>', esc_url( $bn_media_url ), esc_html( '' !== $bn_media_title ? $bn_media_title : $object ) );
								} else {
									echo esc_html( $object );
								}
								?>
								</td>
								<td class="bn-modlog-note"><?php echo esc_html( (string) ( $row['note'] ?? '' ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				</div>
					<?php
					// Shared paginator — numbered links PLUS Prev/Next and the nav/aria
					// a11y wrapper, matching the rest of the admin. Self-guards at one page.
					AdminPageBase::render_pagination(
						$page,
						(int) $pages,
						(int) $total,
						$per_page,
						static function ( int $p ): string {
							return add_query_arg( 'log_page', $p, remove_query_arg( 'log_page' ) );
						},
						__( 'Moderation log pagination', 'buddynext' )
					);
					?>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Parse the moderation-log filter GET params into get_log() args + a page.
	 *
	 * Read-only screen params; the destructive actions (export, run-now) are
	 * nonce-checked in their own handlers.
	 *
	 * @return array{page:int, query:array<string,mixed>}
	 */
	private static function log_filters(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only GET filters on an admin screen, sanitized here and escaped at output.
		$page   = isset( $_GET['log_page'] ) ? max( 1, absint( wp_unslash( $_GET['log_page'] ) ) ) : 1;
		$action = isset( $_GET['log_action'] ) ? sanitize_key( wp_unslash( $_GET['log_action'] ) ) : '';
		// Three distinct member/space filters. The old single 'log_actor' input was
		// LABELLED as a member filter but silently filtered by TARGET, so "what has
		// moderator X done?" returned rows where X was the victim. Now: log_target
		// filters the target member, log_actor filters the moderator (actor), and
		// log_space filters the space — each with its own visible label below.
		// Each takes a name, a username, an email or an ID; "0" and "System" are the automated actions, a valid
		// moderator filter that an empty field is not (card 10264294456).
		$target = isset( $_GET['log_target'] ) ? sanitize_text_field( wp_unslash( $_GET['log_target'] ) ) : '';
		$actor  = isset( $_GET['log_actor'] ) ? sanitize_text_field( wp_unslash( $_GET['log_actor'] ) ) : '';
		$space  = isset( $_GET['log_space'] ) ? sanitize_text_field( wp_unslash( $_GET['log_space'] ) ) : '';
		$since  = isset( $_GET['log_since'] ) ? sanitize_text_field( wp_unslash( $_GET['log_since'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$query = array();
		if ( '' !== $action ) {
			$query['action'] = $action;
		}
		// A name nobody has must list nothing, not everything: PHP_INT_MAX is an ID no row carries.
		if ( '' !== $target && '0' !== $target ) {
			$query['user_id'] = self::find_member( $target ) ?? PHP_INT_MAX; // get_log() filters on target_user_id.
		}
		if ( '' !== $actor ) {
			$is_system         = '0' === $actor || 0 === strcasecmp( $actor, __( 'System', 'buddynext' ) );
			$query['actor_id'] = $is_system ? 0 : ( self::find_member( $actor ) ?? PHP_INT_MAX );
		}
		if ( '' !== $space && '0' !== $space ) {
			$query['space_id'] = self::find_space( $space ) ?? PHP_INT_MAX;
		}
		if ( '' !== $since ) {
			$query['since'] = $since;
		}

		return array(
			'page'  => $page,
			'query' => $query,
		);
	}

	/**
	 * The member someone typed: an ID, a handle or a display name. A username or an
	 * email matches only for a viewer who may list users, so a moderator cannot tie one to an account.
	 *
	 * @param string $text What was typed; "Name (@username)" is how the field shows a found member.
	 * @return int|null User ID, null when nobody matches.
	 */
	private static function find_member( string $text ): ?int {
		if ( \BuddyNext\Support\Text::is_digits( $text ) ) {
			return (int) $text; // Kept unchecked: the log outlives deleted members.
		}
		$login = preg_match( '/\(@(.+)\)$/', $text, $m ) ? $m[1] : ltrim( $text, '@' );
		$user  = get_user_by( 'slug', $login );
		if ( ! $user && current_user_can( 'list_users' ) ) {
			$user = get_user_by( 'login', $login );
			$user = $user ? $user : get_user_by( 'email', $text );
		}
		if ( $user ) {
			return (int) $user->ID;
		}
		foreach ( array( $text, '*' . $text . '*' ) as $search ) {
			$ids = get_users(
				array(
					'search'         => wp_kses_normalize_entities( $search ),
					'search_columns' => array( 'display_name' ),
					'number'         => 1,
					'fields'         => 'ID',
				)
			);
			if ( $ids ) {
				return (int) $ids[0];
			}
		}
		return null;
	}

	/**
	 * The Space someone typed: an ID, its web address, or its name. A Space hidden from the viewer matches nothing.
	 *
	 * @param string $text What was typed.
	 * @return int|null Space ID, null when none matches.
	 */
	private static function find_space( string $text ): ?int {
		if ( \BuddyNext\Support\Text::is_digits( $text ) ) {
			return (int) $text;
		}
		$spaces = buddynext_service( 'spaces' );
		$found  = $spaces->list_spaces(
			array(
				'search'   => $text,
				'is_admin' => true,
				'per_page' => 20,
			)
		);
		foreach ( array_merge( array( $spaces->get_by_slug( sanitize_title( $text ) ) ), $found ) as $space ) {
			if ( SpaceVisibility::can_view_space( $space, get_current_user_id() ) ) {
				return (int) $space['id'];
			}
		}
		return null;
	}

	/**
	 * What a log filter field shows: the member or Space found, or the text that matched nothing.
	 *
	 * @param string   $param GET parameter.
	 * @param int|null $id    Resolved ID, null when the filter is off.
	 * @return string
	 */
	private static function log_field_value( string $param, ?int $id ): string {
		if ( null === $id ) {
			return '';
		}
		if ( 0 === $id ) {
			return __( 'System', 'buddynext' );
		}
		if ( 'log_space' === $param ) {
			$space = buddynext_service( 'spaces' )->get( $id );
			$found = SpaceVisibility::can_view_space( $space, get_current_user_id() ) ? (string) $space['name'] : '';
		} else {
			$user  = get_userdata( $id );
			$found = $user ? sprintf( '%1$s (@%2$s)', $user->display_name, $user->user_nicename ) : '';
		}
		if ( '' !== $found ) {
			return $found;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filter echoed back into its own field, escaped at output.
		return isset( $_GET[ $param ] ) ? sanitize_text_field( wp_unslash( $_GET[ $param ] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * The moderation-log toolbar: action/member/date filters, CSV export of the
	 * filtered set, and a Run-now button for the background moderation jobs.
	 *
	 * @param array{page:int, query:array<string,mixed>} $filters Active filters.
	 * @return void
	 */

	/**
	 * Render the moderation-log filter toolbar: action dropdown, moderator / target
	 * / space id inputs, a since-date, and the CSV export + run-now controls.
	 *
	 * @param array $filters Resolved filter state (the 'query' key holds the
	 *                       current action / user_id / actor_id / space_id / since).
	 * @return void
	 */
	private function render_log_toolbar( array $filters ): void {
		$q          = $filters['query'];
		$actions    = \BuddyNext\Moderation\ModerationLogService::action_labels();
		$cur_action = (string) ( $q['action'] ?? '' );

		// Legacy slugs folded into a canonical option (e.g. 'warned' -> 'warn')
		// are dropped from the dropdown so it shows ONE "Warning issued" rather
		// than two identical entries that each silently hide the other's rows. The
		// column badge still labels every slug via action_labels(); get_log()
		// expands the canonical slug to match every folded one (card 10284912236
		// item 1).
		$aliased_out = array();
		foreach ( \BuddyNext\Moderation\ModerationLogService::action_aliases() as $bn_canonical => $bn_slugs ) {
			foreach ( $bn_slugs as $bn_alias ) {
				if ( $bn_alias !== $bn_canonical ) {
					$aliased_out[ $bn_alias ] = true;
				}
			}
		}

		$cur_target = self::log_field_value( 'log_target', $q['user_id'] ?? null );
		$cur_actor  = self::log_field_value( 'log_actor', $q['actor_id'] ?? null );
		$cur_space  = self::log_field_value( 'log_space', $q['space_id'] ?? null );
		$cur_since  = (string) ( $q['since'] ?? '' );
		$export_url = wp_nonce_url(
			add_query_arg(
				// IDs, so the file holds the rows on screen; 0 (System) is a filter, so only '' is dropped.
				array_filter(
					array(
						'action'     => 'bn_mod_log_export',
						'log_action' => $cur_action,
						'log_target' => (string) ( $q['user_id'] ?? '' ),
						'log_actor'  => (string) ( $q['actor_id'] ?? '' ),
						'log_space'  => (string) ( $q['space_id'] ?? '' ),
						'log_since'  => $cur_since,
					),
					static fn( string $value ): bool => '' !== $value
				),
				admin_url( 'admin-post.php' )
			),
			'bn_mod_log_export'
		);
		?>
		<div class="bn-toolbar bn-modlog-toolbar">
			<form method="get" class="bn-modlog-filters bn-filter-bar">
				<?php // Preserve the admin page/tab routing so the filtered view stays on this tab. ?>
				<?php // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only routing params, sanitized here and escaped at output. ?>
				<?php foreach ( array( 'page', 'tab' ) as $bn_keep ) : ?>
					<?php if ( isset( $_GET[ $bn_keep ] ) ) : ?>
						<input type="hidden" name="<?php echo esc_attr( $bn_keep ); ?>" value="<?php echo esc_attr( sanitize_text_field( wp_unslash( $_GET[ $bn_keep ] ) ) ); ?>">
					<?php endif; ?>
				<?php endforeach; ?>
				<?php // phpcs:enable WordPress.Security.NonceVerification.Recommended ?>
				<?php // Each filter has a visible label: placeholders vanish once typed into and clipped at narrow widths. ?>
				<label class="bn-modlog-field">
					<span class="bn-label"><?php esc_html_e( 'Action', 'buddynext' ); ?></span>
				<select name="log_action" class="bn-select">
					<option value=""><?php esc_html_e( 'All actions', 'buddynext' ); ?></option>
					<?php foreach ( $actions as $bn_slug => $bn_label ) : ?>
						<?php if ( isset( $aliased_out[ $bn_slug ] ) ) : ?>
							<?php continue; ?>
						<?php endif; ?>
						<option value="<?php echo esc_attr( $bn_slug ); ?>" <?php selected( $cur_action, $bn_slug ); ?>><?php echo esc_html( $bn_label ); ?></option>
					<?php endforeach; ?>
				</select>
				</label>
				<label class="bn-modlog-field">
					<span class="bn-label"><?php esc_html_e( 'Moderator', 'buddynext' ); ?></span>
					<input type="text" name="log_actor" class="bn-input" value="<?php echo esc_attr( $cur_actor ); ?>" placeholder="<?php esc_attr_e( 'Name, username or System', 'buddynext' ); ?>">
				</label>
				<label class="bn-modlog-field">
					<span class="bn-label"><?php esc_html_e( 'Target member', 'buddynext' ); ?></span>
					<input type="text" name="log_target" class="bn-input" value="<?php echo esc_attr( $cur_target ); ?>" placeholder="<?php esc_attr_e( 'Name, username or email', 'buddynext' ); ?>">
				</label>
				<label class="bn-modlog-field">
					<span class="bn-label"><?php esc_html_e( 'Space', 'buddynext' ); ?></span>
					<input type="text" name="log_space" class="bn-input" value="<?php echo esc_attr( $cur_space ); ?>" placeholder="<?php esc_attr_e( 'Name', 'buddynext' ); ?>">
				</label>
				<label class="bn-modlog-field">
					<span class="bn-label"><?php esc_html_e( 'Show entries since', 'buddynext' ); ?></span>
					<input type="date" name="log_since" class="bn-input" value="<?php echo esc_attr( $cur_since ); ?>">
				</label>
				<button type="submit" class="bn-btn" data-variant="secondary"><?php esc_html_e( 'Filter', 'buddynext' ); ?></button>
			</form>
			<?php
			// Export (member data) and running the site background jobs stay with
			// site admins; a community moderator reads the log only.
			if ( current_user_can( 'manage_options' ) ) :
				?>
			<div class="bn-modlog-actions">
				<a class="bn-btn" data-variant="ghost" href="<?php echo esc_url( $export_url ); ?>"><?php esc_html_e( 'Export CSV', 'buddynext' ); ?></a>
				<?php if ( has_action( 'buddynext_run_moderation_jobs' ) ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bn-modlog-runnow">
					<input type="hidden" name="action" value="bn_mod_run_now">
					<?php wp_nonce_field( 'bn_mod_run_now' ); ?>
					<button type="submit" class="bn-btn" data-variant="secondary"><?php esc_html_e( 'Run scheduled moderation jobs now', 'buddynext' ); ?></button>
				</form>
				<?php endif; ?>
			</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Stream the filtered moderation log as a CSV download (admin only).
	 *
	 * @return void
	 */
	public function handle_export_log(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'buddynext' ), 403 );
		}
		check_admin_referer( 'bn_mod_log_export' );

		$filters = self::log_filters();
		$log     = new \BuddyNext\Moderation\ModerationLogService();

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=moderation-log-' . gmdate( 'Ymd-His' ) . '.csv' );

		$out = fopen( 'php://output', 'w' );
		// Core\Csv::row() defuses member labels and the free-text note.
		\BuddyNext\Core\Csv::row( $out, array( 'When (UTC)', 'Moderator', 'Action', 'Target member', 'Object type', 'Object ID', 'Space ID', 'Note' ) );

		// Page through so a large log never loads whole into memory.
		$page = 1;
		do {
			$result = $log->get_log(
				array_merge(
					$filters['query'],
					array(
						'page'     => $page,
						'per_page' => 100,
					)
				)
			);
			$items  = (array) ( $result['items'] ?? array() );
			foreach ( $items as $row ) {
				\BuddyNext\Core\Csv::row(
					$out,
					array(
						(string) ( $row['created_at'] ?? '' ),
						buddynext_member_label( (int) ( $row['actor_id'] ?? 0 ), __( 'System', 'buddynext' ) ),
						\BuddyNext\Moderation\ModerationLogService::action_label( (string) ( $row['action'] ?? '' ) ),
						buddynext_member_label( (int) ( $row['target_user_id'] ?? 0 ) ),
						(string) ( $row['object_type'] ?? '' ),
						(int) ( $row['object_id'] ?? 0 ),
						(int) ( $row['space_id'] ?? 0 ),
						(string) ( $row['note'] ?? '' ),
					)
				);
			}
			++$page;
		} while ( ! empty( $items ) && (int) ( $result['total'] ?? 0 ) > ( $page - 1 ) * 100 );

		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- php://output stream, not a filesystem path.
		exit;
	}

	/**
	 * Run the background moderation jobs now (admin only): fires
	 * buddynext_run_moderation_jobs, which the AI sweep (Pro) and retention
	 * cleanup hook into, then returns to the log with a notice.
	 *
	 * @return void
	 */
	public function handle_run_now(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'buddynext' ), 403 );
		}
		check_admin_referer( 'bn_mod_run_now' );

		ToolsTab::run( 'run-moderation-jobs' );

		wp_safe_redirect( add_query_arg( 'bn_modlog', 'ran', AdminHub::tab_url( 'moderation', 'log' ) ) );
		exit;
	}

	// ── Action handlers ─────────────────────────────────────────────────────

	/**
	 * Handle a per-report action (dismiss / resolve / remove / escalate).
	 *
	 * @return void
	 */
	public function handle_report_action(): void {
		$this->guard( 'bn_mod_report_action' );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified in guard() via check_admin_referer().
		$report_id = isset( $_POST['report_id'] ) ? absint( wp_unslash( $_POST['report_id'] ) ) : 0;
		$op        = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( (string) $_POST['op'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$actor   = get_current_user_id();
		$service = new ModerationService();

		// Read the report's space_id BEFORE running the action. An action can remove
		// the reported content and, in future, the report row itself; reading after
		// the switch then returns null and the log row defaults space_id to 0, so the
		// action vanishes from that space's Moderation tab (which filters on
		// space_id). Each report mutator now writes its own bn_mod_log row at the
		// set_status() seam, resolving space_id from the report itself, so a space
		// report actioned from wp-admin reaches that space's Moderation tab without a
		// separate log() here (card 10264294456).
		$result = true;
		switch ( $op ) {
			case 'dismiss':
				$result = $service->dismiss( $report_id, $actor );
				break;
			case 'resolve':
				$result = $service->resolve( $report_id, $actor );
				break;
			case 'remove':
				$result = $service->remove_content( $report_id, $actor );
				break;
			case 'escalate':
				$result = $service->escalate( $report_id, $actor );
				break;
			case 'cw_set':
			case 'cw_clear':
				// Apply / clear a content warning on the reported post. The warning
				// feature is otherwise reachable only by a raw PUT to
				// /posts/{id}/content-warning; this is the moderator control for it
				// (card 10325560448). object_id of a post report IS the post id.
				// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified in guard() above.
				$cw_post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
				$cw_type    = isset( $_POST['cw_type'] ) ? sanitize_key( wp_unslash( (string) $_POST['cw_type'] ) ) : 'nsfw';
				// phpcs:enable WordPress.Security.NonceVerification.Missing
				// Success is true only. The service answers false for a refusal or a
				// failed write and null for a missing post; counting anything but
				// null as success reported "Content warning added" for both.
				$result = true === $service->set_post_content_warning( $cw_post_id, 'cw_set' === $op, $cw_type, $actor );
				break;
		}

		$this->redirect_back( 'reports', $result, $op );
	}

	/**
	 * Handle a per-user action (strike / suspend / unsuspend).
	 *
	 * @return void
	 */
	public function handle_user_action(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified in guard() via check_admin_referer() before anything acts on the request.
		$op = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( (string) $_POST['op'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$this->guard( 'bn_mod_user_action', $op ); // The op picks the ability: strike or suspend.

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified in guard() via check_admin_referer().
		$user_id = isset( $_POST['user_id'] ) ? absint( wp_unslash( $_POST['user_id'] ) ) : 0;
		$actor   = get_current_user_id();
		$service = new ModerationService();
		$tab     = isset( $_POST['return_tab'] ) ? sanitize_key( wp_unslash( (string) $_POST['return_tab'] ) ) : 'reports';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$result = true;
		switch ( $op ) {
			case 'strike':
				$result = $service->issue_strike( $user_id, $actor, __( 'Issued from the moderation queue.', 'buddynext' ) );
				break;
			case 'suspend':
				$bn_req = Members::suspension_from_request();
				$result = is_wp_error( $bn_req )
					? $bn_req
					: $service->suspend_user(
						$user_id,
						$actor,
						$bn_req['reason'],
						array_filter(
							array(
								'duration_days' => $bn_req['duration_days'],
								'hide_posts'    => $bn_req['hide_posts'],
							)
						)
					);
				break;
			case 'unsuspend':
				$result = $service->unsuspend_user( $user_id, $actor );
				break;
		}

		// issue_strike() / suspend_user() / unsuspend_user() each write their own
		// bn_mod_log row now (card 10264294456), so no log() call here.

		$this->redirect_back( $tab, $result, $op );
	}

	/**
	 * Handle an appeal decision (approve / deny).
	 *
	 * @return void
	 */
	public function handle_appeal_action(): void {
		$this->guard( 'bn_mod_appeal_action' );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified in guard() via check_admin_referer().
		$appeal_id = isset( $_POST['appeal_id'] ) ? absint( wp_unslash( $_POST['appeal_id'] ) ) : 0;
		$decision  = isset( $_POST['decision'] ) ? sanitize_key( wp_unslash( (string) $_POST['decision'] ) ) : '';
		$note      = isset( $_POST['reviewer_note'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['reviewer_note'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$actor = get_current_user_id();

		$result = in_array( $decision, array( 'approved', 'denied' ), true )
			? ( new ModerationService() )->resolve_appeal( $appeal_id, $actor, $decision, $note )
			: new \WP_Error( 'bn_invalid_decision', __( 'Choose approve or deny.', 'buddynext' ) );

		$this->redirect_back( 'appeals', $result, 'appeal' );
	}

	/**
	 * Approve or reject a held ('pending') post from the Pending queue.
	 *
	 * @return void
	 */
	public function handle_premod_action(): void {
		$this->guard( 'bn_mod_premod_action' ); // Verifies the nonce via check_admin_referer().

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified in guard() via check_admin_referer().
		$post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
		$op      = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( (string) $_POST['op'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$service = new \BuddyNext\Feed\PostService();

		// Capture the pending post's space BEFORE the action (reject removes the row),
		// so a space's premod action is logged against THAT space's Moderation tab,
		// not only the site log — the tab filters on space_id and this writer
		// defaulted it to 0 (card 10264294456 RFT round 4). Status-agnostic PK read.
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$bn_pending_space_id = $post_id > 0
			? (int) $wpdb->get_var( $wpdb->prepare( "SELECT space_id FROM {$wpdb->prefix}bn_posts WHERE id = %d", $post_id ) )
			: 0;

		$result    = true;
		$op_action = '';
		if ( 'approve' === $op ) {
			$result    = $service->approve_pending( $post_id );
			$op_action = 'approve_pending';
		} elseif ( 'reject' === $op ) {
			$result    = $service->reject_pending( $post_id );
			$op_action = 'reject_pending';
		}

		// approve_pending()/reject_pending() return a bool, not a WP_Error — so a
		// false (post already handled / not found) must surface as a failure
		// instead of being logged and redirected as a phantom success.
		if ( false === $result ) {
			$result = 'approve' === $op && $service->in_archived_space( $post_id )
				? new \WP_Error( 'space_archived', __( 'This space is archived. Restore it before approving its posts.', 'buddynext' ) )
				: new \WP_Error( 'premod_action_failed', __( 'Could not update that post. It may already have been handled.', 'buddynext' ) );
		}

		if ( ! is_wp_error( $result ) && '' !== $op_action ) {
			( new \BuddyNext\Moderation\ModerationLogService() )->log(
				get_current_user_id(),
				$op_action,
				array(
					'post_id'  => $post_id,
					'space_id' => $bn_pending_space_id,
				)
			);
		}

		$this->redirect_back( 'pending', $result, $op_action );
	}

	// ── Small render + flow helpers ─────────────────────────────────────────

	/**
	 * Render a single-button report-action form.
	 *
	 * @param int    $report_id  Report ID.
	 * @param string $op         Operation key.
	 * @param string $label      Button label.
	 * @param string $variant    WP button class hint (secondary|delete|primary).
	 * @param string $confirm    Optional confirm() prompt.
	 * @param bool   $in_dropdown Render as a `.bn-dropdown-item` for the row's overflow
	 *                            menu instead of an inline `.bn-btn`.
	 * @return void
	 */
	private function report_button( int $report_id, string $op, string $label, string $variant, string $confirm = '', bool $in_dropdown = false ): void {
		$this->action_form(
			'bn_mod_report_action',
			array(
				'report_id' => $report_id,
				'op'        => $op,
			),
			$label,
			$variant,
			$confirm,
			$in_dropdown
		);
	}

	/**
	 * Content-warning controls for a reported post: pick a type and apply, or clear.
	 *
	 * The warning blurs the post behind a "Show anyway" overlay for viewers. It was
	 * fully wired end-to-end (DB + REST + front-end reveal) but had no moderator
	 * control - a warning could only be set by a raw PUT to
	 * /posts/{id}/content-warning (card 10325560448). This is that control, on the
	 * same form-POST pattern as report_button() (dispatched by handle_report_action).
	 * The type select needs its own form, so it is not routed through action_form().
	 * Lives in the row's overflow menu (card 10331285055), not inline.
	 *
	 * @param int $report_id The report being actioned (kept so the redirect returns here).
	 * @param int $post_id   The reported post.
	 * @return void
	 */
	private function content_warning_controls( int $report_id, int $post_id ): void {
		$types   = array(
			'nsfw'     => __( 'NSFW', 'buddynext' ),
			'spoilers' => __( 'Spoilers', 'buddynext' ),
			'violence' => __( 'Violence', 'buddynext' ),
			'language' => __( 'Strong language', 'buddynext' ),
		);
		$current = ( new ModerationService() )->get_post_content_warning( $post_id );
		$has     = (bool) ( $current['has_warning'] ?? false );
		$type    = (string) ( $current['warning_type'] ?? '' );
		$field   = 'bn-cw-type-' . $report_id;
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bn-dropdown-item-form bn-cw-form">
			<input type="hidden" name="action" value="bn_mod_report_action">
			<?php wp_nonce_field( 'bn_mod_report_action' ); ?>
			<input type="hidden" name="report_id" value="<?php echo esc_attr( (string) $report_id ); ?>">
			<input type="hidden" name="post_id" value="<?php echo esc_attr( (string) $post_id ); ?>">
			<input type="hidden" name="op" value="cw_set">
			<label class="screen-reader-text" for="<?php echo esc_attr( $field ); ?>"><?php esc_html_e( 'Content warning type', 'buddynext' ); ?></label>
			<div class="bn-cw-form__row">
				<select name="cw_type" id="<?php echo esc_attr( $field ); ?>" class="bn-cw-form__type">
					<?php foreach ( $types as $bn_cw_key => $bn_cw_label ) : ?>
						<option value="<?php echo esc_attr( $bn_cw_key ); ?>" <?php selected( $type, $bn_cw_key ); ?>><?php echo esc_html( $bn_cw_label ); ?></option>
					<?php endforeach; ?>
				</select>
				<button type="submit" class="bn-dropdown-item bn-cw-form__submit">
					<?php echo $has ? esc_html__( 'Update warning', 'buddynext' ) : esc_html__( 'Add warning', 'buddynext' ); ?>
				</button>
			</div>
		</form>
		<?php
		if ( $has ) {
			$this->action_form(
				'bn_mod_report_action',
				array(
					'report_id' => $report_id,
					'post_id'   => $post_id,
					'op'        => 'cw_clear',
				),
				__( 'Clear warning', 'buddynext' ),
				'secondary',
				'',
				true
			);
		}
	}

	/**
	 * Render strike + suspend buttons for the person a report is about.
	 *
	 * @param int    $user_id User ID.
	 * @param string $who     'author' for a content report, 'member' for a profile report,
	 *                        so the label names the right person (the front-end queue does the same).
	 * @return void
	 */
	private function user_inline_actions( int $user_id, string $who = 'author' ): void {
		// Someone who outranks the viewer cannot be sanctioned by them, so offer no controls.
		if ( buddynext_service( 'roles' )->outranks( $user_id, get_current_user_id() ) ) {
			return;
		}
		$is_member = 'member' === $who;
		$viewer    = get_current_user_id();
		if ( buddynext_can( $viewer, 'buddynext-moderation/issue-strike' ) ) {
			$this->user_button( $user_id, 'strike', $is_member ? __( 'Strike member', 'buddynext' ) : __( 'Strike author', 'buddynext' ), 'secondary', '', true );
		}

		// Already suspended: show the state, not a Suspend button. Re-suspending is
		// a server-side no-op (suspend_user() returns the existing active
		// suspension), so offering it told the moderator nothing and hid the one
		// fact they needed — that this account is already out. The lift lives on
		// this screen's Suspensions tab (the front-end queue offers Unsuspend inline).
		if ( buddynext_service( 'moderation' )->is_suspended( $user_id ) ) {
			echo '<span class="bn-badge" data-tone="warn">' . esc_html__( 'Already suspended', 'buddynext' ) . '</span>';
			return;
		}
		if ( ! buddynext_can( $viewer, 'buddynext-moderation/suspend-user' ) ) {
			return;
		}

		$bn_user = get_userdata( $user_id );
		$this->action_form(
			'bn_mod_user_action',
			array(
				'user_id'    => $user_id,
				'op'         => 'suspend',
				'return_tab' => 'reports',
			),
			$is_member ? __( 'Suspend member', 'buddynext' ) : __( 'Suspend author', 'buddynext' ),
			'delete',
			'',
			true,
			array(
				'data-bn-confirm'         => '1',
				'data-bn-confirm-suspend' => '1',
				'data-bn-confirm-title'   => __( 'Suspend this member?', 'buddynext' ),
				'data-bn-confirm-body'    => sprintf(
					/* translators: %s: member display name. */
					__( 'Suspend %s? They lose posting access and see the reason you choose on their account page and in the suspension email.', 'buddynext' ),
					$bn_user ? $bn_user->display_name : '#' . $user_id
				),
				'data-bn-confirm-label'   => __( 'Suspend member', 'buddynext' ),
			)
		);
	}

	/**
	 * Render a single-button user-action form.
	 *
	 * @param int    $user_id     User ID.
	 * @param string $op          Operation key.
	 * @param string $label       Button label.
	 * @param string $variant     Button class hint.
	 * @param string $confirm     Optional confirm() prompt.
	 * @param bool   $in_dropdown Render as a `.bn-dropdown-item` for the row's overflow
	 *                            menu instead of an inline `.bn-btn`.
	 * @return void
	 */
	private function user_button( int $user_id, string $op, string $label, string $variant, string $confirm = '', bool $in_dropdown = false ): void {
		$this->action_form(
			'bn_mod_user_action',
			array(
				'user_id'    => $user_id,
				'op'         => $op,
				'return_tab' => $this->current_tab(),
			),
			$label,
			$variant,
			$confirm,
			$in_dropdown
		);
	}

	/**
	 * Render a tiny inline admin-post form carrying one action.
	 *
	 * @param string               $action      admin-post action (also the nonce).
	 * @param array<string,mixed>  $fields      Hidden field name => value.
	 * @param string               $label       Button label.
	 * @param string               $variant     Button class hint.
	 * @param string               $confirm     Optional confirm() prompt.
	 * @param bool                 $in_dropdown Render the submit as a `.bn-dropdown-item`
	 *                                          (for a `.bn-more-dropdown` overflow menu,
	 *                                          see assets/js/admin/more-menu.js) instead
	 *                                          of an inline `.bn-btn`.
	 * @param array<string,string> $attrs      Extra form attributes, e.g. the Members
	 *                                         confirm-modal flags for suspend.
	 * @return void
	 */
	private function action_form( string $action, array $fields, string $label, string $variant, string $confirm, bool $in_dropdown = false, array $attrs = array() ): void {
		$data_variant = 'secondary';
		if ( 'primary' === $variant ) {
			$data_variant = 'primary';
		} elseif ( 'delete' === $variant ) {
			$data_variant = 'danger';
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="<?php echo esc_attr( $in_dropdown ? 'bn-dropdown-item-form' : 'bn-row-actions__form' ); ?>"
			<?php
			// Declarative confirm via the shared bn-admin-dialogs modal (enqueued on
			// every buddynext-* admin page); replaces the native browser confirm().
			if ( '' !== $confirm ) :
				?>
				data-bn-confirm="<?php echo esc_attr( $confirm ); ?>" data-bn-confirm-tone="<?php echo esc_attr( 'delete' === $variant ? 'danger' : 'neutral' ); ?>"<?php endif; ?>
			<?php foreach ( $attrs as $bn_attr => $bn_value ) : ?>
				<?php echo esc_attr( (string) $bn_attr ); ?>="<?php echo esc_attr( (string) $bn_value ); ?>"
			<?php endforeach; ?>>
			<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
			<?php wp_nonce_field( $action ); ?>
			<?php foreach ( $fields as $name => $value ) : ?>
				<input type="hidden" name="<?php echo esc_attr( (string) $name ); ?>" value="<?php echo esc_attr( (string) $value ); ?>">
			<?php endforeach; ?>
			<?php if ( $in_dropdown ) : ?>
				<button type="submit" class="bn-dropdown-item<?php echo 'delete' === $variant ? ' bn-dropdown-danger' : ''; ?>"><?php echo esc_html( $label ); ?></button>
			<?php else : ?>
				<button type="submit" class="bn-btn" data-variant="<?php echo esc_attr( $data_variant ); ?>" data-size="sm"><?php echo esc_html( $label ); ?></button>
			<?php endif; ?>
		</form>
		<?php
	}

	/**
	 * Shared handler guard: the action's own community ability + nonce.
	 *
	 * Checks the same ability the button was rendered from (see
	 * action_ability()), so a role the owner regrades on Roles & Capabilities
	 * loses the action and its button together. A site admin passes every
	 * ability through buddynext_can().
	 *
	 * @param string $action Nonce/action name.
	 * @param string $op     Operation, for actions whose ability depends on it.
	 * @return void
	 */
	private function guard( string $action, string $op = '' ): void {
		if ( ! buddynext_can( get_current_user_id(), self::action_ability( $action, $op ) ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'buddynext' ), 403 );
		}
		check_admin_referer( $action );
	}

	/**
	 * The community ability a queue action needs.
	 *
	 * @param string $action admin-post action.
	 * @param string $op     Operation within it.
	 * @return string Ability slug.
	 */
	private static function action_ability( string $action, string $op = '' ): string {
		switch ( $action ) {
			case 'bn_mod_report_action':
				return 'buddynext-moderation/dismiss';
			case 'bn_mod_user_action':
				return 'strike' === $op ? 'buddynext-moderation/issue-strike' : 'buddynext-moderation/suspend-user';
			case 'bn_mod_premod_action':
				return 'buddynext-moderation/review-queue';
			default:
				return 'buddynext-moderation/resolve-appeals';
		}
	}

	/**
	 * What a moderation action did, in the words the moderator expects to read.
	 *
	 * @param string $done Op key from redirect_back().
	 * @return string
	 */
	private static function done_message( string $done ): string {
		$messages = array(
			'dismiss'         => __( 'Report dismissed.', 'buddynext' ),
			'resolve'         => __( 'Report resolved.', 'buddynext' ),
			'remove'          => __( 'Content removed.', 'buddynext' ),
			'escalate'        => __( 'Report escalated.', 'buddynext' ),
			'cw_set'          => __( 'Content warning added.', 'buddynext' ),
			'cw_clear'        => __( 'Content warning removed.', 'buddynext' ),
			'strike'          => __( 'Strike issued.', 'buddynext' ),
			'suspend'         => __( 'Member suspended.', 'buddynext' ),
			'unsuspend'       => __( 'Suspension lifted.', 'buddynext' ),
			'appeal'          => __( 'Appeal decided.', 'buddynext' ),
			'approve_pending' => __( 'Post approved.', 'buddynext' ),
			'reject_pending'  => __( 'Post rejected.', 'buddynext' ),
		);
		return $messages[ $done ] ?? __( 'Done.', 'buddynext' );
	}

	/**
	 * Redirect back to a moderation tab, reflecting the action's outcome.
	 *
	 * A WP_Error result (e.g. unsuspending a user who is not suspended, or acting
	 * on a missing appeal/report) redirects with the error message so the
	 * moderator sees a real failure notice instead of a false "Done." — every
	 * handler must pass the service return value here.
	 *
	 * @param string          $tab    Tab slug.
	 * @param mixed|\WP_Error $result Service return value; WP_Error means failure.
	 * @param string          $done   What succeeded (an op key, see done_message()).
	 * @return void
	 */
	private function redirect_back( string $tab, $result = true, string $done = '' ): void {
		$args = array(
			'page' => 'buddynext-moderation',
			'tab'  => $tab,
		);

		if ( is_wp_error( $result ) ) {
			$args['bn_error'] = rawurlencode( $result->get_error_message() );
		} else {
			$args['bn_done'] = '' !== $done ? sanitize_key( $done ) : '1';
		}

		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Print the post-action success or error notice when present.
	 *
	 * @return void
	 */
	private function maybe_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only GET filter/notice params on an admin screen; every value is sanitized here and escaped at output.
		if ( ! empty( $_GET['bn_done'] ) ) {
			AdminPageBase::render_notice( self::done_message( sanitize_key( wp_unslash( (string) $_GET['bn_done'] ) ) ), 'success', false, array( 'data-bn-clear-param' => 'bn_done bn_error' ) );
		}

		if ( ! empty( $_GET['bn_error'] ) ) {
			$bn_err = sanitize_text_field( wp_unslash( (string) $_GET['bn_error'] ) );
			AdminPageBase::render_notice( (string) $bn_err, 'error', false, array( 'data-bn-clear-param' => 'bn_done bn_error' ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * The current moderation tab slug (defaults to reports).
	 *
	 * @return string
	 */
	private function current_tab(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only GET filter/notice params on an admin screen; every value is sanitized here and escaped at output.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : 'reports';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return in_array( $tab, array( 'pending', 'reports', 'suspensions', 'appeals', 'log' ), true ) ? $tab : 'reports';
	}

	/**
	 * Best-effort author of a reported object (post, comment, message sender). 0 when unknown.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object ID.
	 * @return int
	 */
	private function object_author( string $object_type, int $object_id ): int {
		if ( $object_id <= 0 ) {
			return 0;
		}
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( 'post' === $object_type ) {
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT user_id FROM {$wpdb->prefix}bn_posts WHERE id = %d", $object_id ) );
		}
		if ( 'comment' === $object_type ) {
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT user_id FROM {$wpdb->prefix}bn_comments WHERE id = %d", $object_id ) );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( 'message' === $object_type ) {
			return (int) ( buddynext_service( 'moderation' )->get_message_sender_ids( array( $object_id ) )[ $object_id ] ?? 0 );
		}
		// A kind an integration owns (media): the same author seam the front queue
		// and the takedown notice use, so Strike and Suspend reach the right member.
		if ( ! in_array( $object_type, array( 'user', 'space' ), true ) ) {
			return (int) apply_filters( 'buddynext_removed_content_author', 0, $object_type, $object_id );
		}
		return 0;
	}

	/**
	 * Human "x ago" / "in x" for a stored UTC datetime, or '' when empty.
	 *
	 * @param string $datetime UTC MySQL datetime.
	 * @return string
	 */
	private function ago( string $datetime ): string {
		return \BuddyNext\Core\Dates::relative( $datetime );
	}
}
