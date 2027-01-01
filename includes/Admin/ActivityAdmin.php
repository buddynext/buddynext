<?php
/**
 * Admin Activity screen — browse, search, filter, edit and delete community activity.
 *
 * BuddyNext registers many admin screens but none listed the activity feed, so a
 * post that broke the feed (and that nobody reported) was unreachable from
 * wp-admin: the only delete path was the front end, as the author. This screen
 * closes that gap with a time-ordered, paginated, filterable list backed by
 * PostService::admin_query() (big-site: LIMIT/OFFSET + COUNT, indexed filters,
 * batched author/space lookups). Delete reuses the moderation-capable
 * PostService::delete(); edit reuses PostService::update() (which now allows a
 * site admin / space moderator to redact another member's post).
 *
 * @package BuddyNext\Admin
 */

declare( strict_types=1 );

namespace BuddyNext\Admin;

use BuddyNext\Contracts\ListenerInterface;
use BuddyNext\Core\PageRouter;
use BuddyNext\Feed\IntegrationActivity;
use BuddyNext\Feed\PostService;

/**
 * Registers the Engagement > Activity admin tab and its row actions.
 */
class ActivityAdmin implements ListenerInterface {

	/**
	 * Rows per page.
	 */
	private const PER_PAGE = 25;

	/**
	 * Types offered in the filter, in the order they appear. Kept to the ones a
	 * mainstream community actually produces; an unlisted type still lists, it is
	 * just not a filter shortcut. The card types of active partners are added after these.
	 *
	 * @var array<int,string>
	 */
	private const FILTER_TYPES = array( 'text', 'photo', 'media', 'link', 'poll', 'share', 'announcement', 'discussion' );

	/**
	 * Statuses offered in the filter.
	 *
	 * Derived from PostService::STATUSES rather than restated. The hardcoded copy
	 * this replaces was already one status behind the column it filters, which is
	 * how a status ends up storable but unfilterable — invisible to the admin
	 * screen that exists to find it.
	 *
	 * @return array<int,string>
	 */
	private function filter_statuses(): array {
		return array_keys(
			array_filter(
				PostService::STATUSES,
				static fn( array $meta ): bool => (bool) $meta['admin_filter']
			)
		);
	}

	/**
	 * Wire the tab and the row-action handlers.
	 *
	 * @return void
	 */
	public function register(): void {
		AdminHub::register_tab(
			'engagement',
			'activity',
			__( 'Activity', 'buddynext' ),
			array( $this, 'render_page' ),
			array(
				'subtitle' => __( 'Browse, search, and moderate everything posted to the community.', 'buddynext' ),
				'position' => 5,
			)
		);

		add_action( 'admin_post_bn_activity_delete', array( $this, 'handle_delete' ) );
		add_action( 'admin_post_bn_activity_edit', array( $this, 'handle_edit' ) );
		add_action( 'admin_post_bn_activity_bulk', array( $this, 'handle_bulk' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Enqueue the shared bulk-select behaviour plus the Activity confirm helper
	 * on this screen only.
	 *
	 * @return void
	 */
	public function enqueue_assets(): void {
		if ( ! AdminHub::is_active( 'engagement', 'activity' ) ) {
			return;
		}

		$plugin_url = defined( 'BUDDYNEXT_FILE' )
			? plugin_dir_url( (string) constant( 'BUDDYNEXT_FILE' ) )
			: plugins_url( '/', __DIR__ . '/../../buddynext.php' );
		$version    = defined( 'BUDDYNEXT_VERSION' ) ? (string) constant( 'BUDDYNEXT_VERSION' ) : '1.0.0';

		wp_enqueue_script( 'bn-admin-bulk-select', $plugin_url . 'assets/js/admin/bulk-select.js', array( 'wp-i18n' ), $version, true );
		wp_set_script_translations( 'bn-admin-bulk-select', 'buddynext', BUDDYNEXT_DIR . 'languages' );

		// The bulk Delete/Hide confirm (count + action aware) uses the shared
		// bnConfirm() modal from bn-admin-dialogs.js, so depend on both it and i18n.
		wp_enqueue_script( 'bn-activity-bulk', $plugin_url . 'assets/js/admin/activity-bulk.js', array( 'wp-i18n', 'bn-admin-dialogs' ), $version, true );
		wp_set_script_translations( 'bn-activity-bulk', 'buddynext', BUDDYNEXT_DIR . 'languages' );
	}

	/**
	 * Render the tab body: the edit panel when ?edit_post is set, else the list.
	 *
	 * @return void
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Success notices after a redirect from the handlers.
		$done = isset( $_GET['bn_done'] ) ? sanitize_key( wp_unslash( $_GET['bn_done'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 'deleted' === $done ) {
			AdminPageBase::render_notice( __( 'Activity deleted.', 'buddynext' ), 'success', false, array( 'data-bn-clear-param' => 'bn_done bn_msg' ) );
		} elseif ( 'edited' === $done ) {
			AdminPageBase::render_notice( __( 'Activity updated.', 'buddynext' ), 'success', false, array( 'data-bn-clear-param' => 'bn_done bn_msg' ) );
		} elseif ( 'error' === $done ) {
			$msg = isset( $_GET['bn_msg'] ) ? sanitize_text_field( wp_unslash( $_GET['bn_msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			AdminPageBase::render_notice( '' !== $msg ? $msg : __( 'That action could not be completed.', 'buddynext' ), 'error', false, array( 'data-bn-clear-param' => 'bn_done bn_msg' ) );
		}

		// Bulk-action result notice (with a partial-failure count when some failed).
		$bulk = isset( $_GET['bn_bulk'] ) ? sanitize_key( wp_unslash( $_GET['bn_bulk'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( in_array( $bulk, array( 'delete', 'hide', 'restore' ), true ) ) {
			$bulk_done   = isset( $_GET['bn_bulk_done'] ) ? absint( wp_unslash( $_GET['bn_bulk_done'] ) ) : 0;     // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$bulk_failed = isset( $_GET['bn_bulk_failed'] ) ? absint( wp_unslash( $_GET['bn_bulk_failed'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$this->render_bulk_notice( $bulk, $bulk_done, $bulk_failed );
		}

		$edit_id = isset( $_GET['edit_post'] ) ? absint( wp_unslash( $_GET['edit_post'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $edit_id > 0 ) {
			$this->render_edit( $edit_id );
			return;
		}

		$this->render_list();
	}

	/**
	 * Render the filter bar, table and pagination.
	 *
	 * @return void
	 */
	private function render_list(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only GET filters; no state change.
		$search    = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$type      = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : '';
		$status    = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$space_id  = isset( $_GET['space_id'] ) ? absint( wp_unslash( $_GET['space_id'] ) ) : 0;
		$date_from = isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '';
		$date_to   = isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '';
		$paged     = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$posts = buddynext_service( 'post_service' );
		$data  = $posts->admin_query(
			array(
				'search'    => $search,
				'type'      => $type,
				'status'    => $status,
				'space_id'  => $space_id,
				'date_from' => $date_from,
				'date_to'   => $date_to,
				'page'      => $paged,
				'per_page'  => self::PER_PAGE,
			)
		);

		$items = $data['items'];
		$total = $data['total'];
		$pages = (int) ceil( $total / self::PER_PAGE );

		// Batch author + space lookups so the row loop stays query-free.
		$this->prime_authors( $items );
		$space_names = $this->space_names( $items );

		$base_url = AdminHub::tab_url( 'engagement', 'activity' );
		?>
		<div class="bn-activity-toolbar">
			<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="bn-activity-filter bn-admin-hub__form-bare" role="search">
				<input type="hidden" name="page" value="buddynext-engagement">
				<input type="hidden" name="tab" value="activity">
				<label for="bn-activity-search" class="screen-reader-text"><?php esc_html_e( 'Search activity', 'buddynext' ); ?></label>
				<input type="search" id="bn-activity-search" name="s" class="bn-input"
					placeholder="<?php esc_attr_e( 'Search content or author…', 'buddynext' ); ?>"
					value="<?php echo esc_attr( $search ); ?>">

				<label for="bn-activity-type" class="screen-reader-text"><?php esc_html_e( 'Filter by type', 'buddynext' ); ?></label>
				<select id="bn-activity-type" name="type" class="bn-select">
					<option value=""><?php esc_html_e( 'All types', 'buddynext' ); ?></option>
					<?php foreach ( array_unique( array_merge( self::FILTER_TYPES, array_keys( IntegrationActivity::bridge_types() ) ) ) as $t ) : ?>
						<option value="<?php echo esc_attr( $t ); ?>" <?php selected( $type, $t ); ?>><?php echo esc_html( self::type_label( $t ) ); ?></option>
					<?php endforeach; ?>
				</select>

				<label for="bn-activity-status" class="screen-reader-text"><?php esc_html_e( 'Filter by status', 'buddynext' ); ?></label>
				<select id="bn-activity-status" name="status" class="bn-select">
					<option value=""><?php esc_html_e( 'All statuses', 'buddynext' ); ?></option>
					<?php foreach ( $this->filter_statuses() as $s ) : ?>
						<option value="<?php echo esc_attr( $s ); ?>" <?php selected( $status, $s ); ?>><?php echo esc_html( $this->status_label( $s ) ); ?></option>
					<?php endforeach; ?>
				</select>

				<label for="bn-activity-from" class="screen-reader-text"><?php esc_html_e( 'From date', 'buddynext' ); ?></label>
				<input type="date" id="bn-activity-from" name="from" class="bn-input" value="<?php echo esc_attr( $date_from ); ?>" title="<?php esc_attr_e( 'From date', 'buddynext' ); ?>">
				<label for="bn-activity-to" class="screen-reader-text"><?php esc_html_e( 'To date', 'buddynext' ); ?></label>
				<input type="date" id="bn-activity-to" name="to" class="bn-input" value="<?php echo esc_attr( $date_to ); ?>" title="<?php esc_attr_e( 'To date', 'buddynext' ); ?>">

				<button type="submit" class="bn-btn" data-variant="secondary" data-size="sm"><?php esc_html_e( 'Filter', 'buddynext' ); ?></button>
				<?php if ( '' !== $search || '' !== $type || '' !== $status || $space_id > 0 || '' !== $date_from || '' !== $date_to ) : ?>
					<a class="bn-btn" data-variant="ghost" data-size="sm" href="<?php echo esc_url( $base_url ); ?>"><?php esc_html_e( 'Clear', 'buddynext' ); ?></a>
				<?php endif; ?>
			</form>

			<p class="bn-activity-count">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: number of activity items. */
						_n( '%s item', '%s items', $total, 'buddynext' ),
						number_format_i18n( $total )
					)
				);
				?>
			</p>
		</div>

		<div class="bn-table-wrap__scroll">
			<?php if ( empty( $items ) ) : ?>
				<div class="bn-empty">
					<p class="bn-empty__title"><?php esc_html_e( 'No activity found', 'buddynext' ); ?></p>
					<p class="bn-empty__sub"><?php esc_html_e( 'Try a different search, type, status or date range.', 'buddynext' ); ?></p>
				</div>
			<?php else : ?>
				<form id="bn-activity-bulk" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bn-bulk-bar bn-admin-hub__form-bare">
					<input type="hidden" name="action" value="bn_activity_bulk">
					<?php wp_nonce_field( 'bn_activity_bulk' ); ?>
					<label for="bn-activity-bulk-action" class="screen-reader-text"><?php esc_html_e( 'Bulk action', 'buddynext' ); ?></label>
					<select id="bn-activity-bulk-action" name="bulk_action" class="bn-select" data-size="sm">
						<option value=""><?php esc_html_e( 'Bulk actions', 'buddynext' ); ?></option>
						<option value="delete"><?php esc_html_e( 'Delete', 'buddynext' ); ?></option>
						<option value="hide"><?php esc_html_e( 'Hide', 'buddynext' ); ?></option>
						<option value="restore"><?php esc_html_e( 'Restore', 'buddynext' ); ?></option>
					</select>
					<button type="submit" class="bn-btn" data-variant="secondary" data-size="sm"><?php esc_html_e( 'Apply', 'buddynext' ); ?></button>
				</form>
				<table class="bn-table" data-bn-bulk="bn-activity-bulk">
					<thead>
						<tr>
							<th scope="col" class="bn-table__cb" data-align="center">
								<input type="checkbox" id="bn-activity-cb-all" aria-label="<?php esc_attr_e( 'Select all posts on this page', 'buddynext' ); ?>">
							</th>
							<th scope="col" class="column-primary"><?php esc_html_e( 'Author', 'buddynext' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Content', 'buddynext' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Space', 'buddynext' ); ?></th>
							<th scope="col" data-align="center" class="bn-col-secondary"><?php esc_html_e( 'Engagement', 'buddynext' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Status', 'buddynext' ); ?></th>
							<th scope="col" class="bn-col-muted bn-col-secondary"><?php esc_html_e( 'Posted', 'buddynext' ); ?></th>
							<th scope="col" data-align="end"><?php esc_html_e( 'Actions', 'buddynext' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php
						foreach ( $items as $row ) :
							$pid    = (int) $row['id'];
							$author = get_userdata( (int) $row['user_id'] );
							$sid    = (int) $row['space_id'];
							// Only a published post has a page anyone can open; a scheduled, pending
							// or draft one would land on "private or unavailable".
							$permalink = 'published' === (string) $row['status'] ? PageRouter::post_url( $pid ) : '';
							?>
							<tr>
								<td class="bn-table__cb" data-align="center">
									<input type="checkbox" name="ids[]" form="bn-activity-bulk" value="<?php echo absint( $pid ); ?>" class="bn-bulk-cb" aria-label="
									<?php
										/* translators: %s: post author display name. */
										echo esc_attr( sprintf( __( 'Select post by %s', 'buddynext' ), $author ? $author->display_name : __( '(unknown)', 'buddynext' ) ) );
									?>
									">
								</td>
								<td class="column-primary" data-colname="<?php esc_attr_e( 'Author', 'buddynext' ); ?>">
									<div class="bn-activity-author">
										<?php echo get_avatar( (int) $row['user_id'], 32, '', '', array( 'class' => 'bn-activity-author__avatar' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_avatar returns escaped markup. ?>
										<span class="bn-activity-author__meta">
											<strong><?php echo esc_html( $author ? $author->display_name : __( '(unknown)', 'buddynext' ) ); ?></strong>
											<?php if ( $author ) : ?>
												<span class="bn-col-muted">@<?php echo esc_html( $author->user_login ); ?></span>
											<?php endif; ?>
											<?php // Shown only where the Engagement and Posted columns are hidden to fit the card. ?>
											<span class="bn-member-sub">
												<span><?php echo esc_html( $this->ago( (string) $row['created_at'] ) ); ?></span>
												<span>
													<?php
													printf(
														/* translators: 1: reaction count, 2: comment count, 3: share count. */
														esc_html__( '%1$s reactions, %2$s comments, %3$s shares', 'buddynext' ),
														esc_html( number_format_i18n( (int) $row['reaction_count'] ) ),
														esc_html( number_format_i18n( (int) $row['comment_count'] ) ),
														esc_html( number_format_i18n( (int) $row['share_count'] ) )
													);
													?>
												</span>
											</span>
										</span>
										<button type="button" class="toggle-row">
											<?php buddynext_icon( 'chevron-down', 'bn-toggle-row__icon' ); ?>
											<span class="screen-reader-text"><?php esc_html_e( 'Show more details', 'buddynext' ); ?></span>
										</button>
									</div>
								</td>
								<td class="bn-activity-content" data-colname="<?php esc_attr_e( 'Content', 'buddynext' ); ?>">
									<span class="bn-badge" data-tone="<?php echo esc_attr( $this->type_tone( (string) $row['type'], (int) $row['is_announcement'] ) ); ?>"><?php echo esc_html( self::type_label( (string) $row['type'] ) ); ?></span>
									<span class="bn-activity-preview"><?php echo buddynext_text_to_html( $this->preview( buddynext_member_text( 'post', (int) $row['id'], (string) $row['content'] ) ) ); ?></span>
								</td>
								<td data-colname="<?php esc_attr_e( 'Space', 'buddynext' ); ?>">
									<?php echo $sid > 0 && isset( $space_names[ $sid ] ) ? esc_html( $space_names[ $sid ] ) : '<span class="bn-col-muted">—</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- literal dash only. ?>
								</td>
								<td data-align="center" class="bn-col-secondary" data-colname="<?php esc_attr_e( 'Engagement', 'buddynext' ); ?>">
									<span class="bn-col-muted" title="<?php esc_attr_e( 'Reactions · Comments · Shares', 'buddynext' ); ?>">
										<?php echo esc_html( number_format_i18n( (int) $row['reaction_count'] ) ); ?> ·
										<?php echo esc_html( number_format_i18n( (int) $row['comment_count'] ) ); ?> ·
										<?php echo esc_html( number_format_i18n( (int) $row['share_count'] ) ); ?>
									</span>
								</td>
								<td data-colname="<?php esc_attr_e( 'Status', 'buddynext' ); ?>">
									<span class="bn-badge" data-tone="<?php echo esc_attr( $this->status_tone( (string) $row['status'] ) ); ?>"><?php echo esc_html( $this->status_label( (string) $row['status'] ) ); ?></span>
								</td>
								<td class="bn-col-muted bn-col-secondary" data-colname="<?php esc_attr_e( 'Posted', 'buddynext' ); ?>">
									<time datetime="<?php echo esc_attr( (string) $row['created_at'] ); ?>" title="<?php echo esc_attr( (string) $row['created_at'] ); ?>">
										<?php echo esc_html( $this->ago( (string) $row['created_at'] ) ); ?>
									</time>
								</td>
								<td data-align="end" data-colname="<?php esc_attr_e( 'Actions', 'buddynext' ); ?>">
									<div class="bn-row-actions">
										<?php if ( '' !== $permalink ) : ?>
										<a class="bn-btn" data-variant="ghost" data-size="sm" href="<?php echo esc_url( $permalink ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View', 'buddynext' ); ?></a>
										<?php endif; ?>
										<a class="bn-btn" data-variant="ghost" data-size="sm" href="<?php echo esc_url( add_query_arg( 'edit_post', $pid, $base_url ) ); ?>"><?php esc_html_e( 'Edit', 'buddynext' ); ?></a>
										<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bn-row-actions__form">
											<input type="hidden" name="action" value="bn_activity_delete">
											<input type="hidden" name="post_id" value="<?php echo esc_attr( (string) $pid ); ?>">
											<?php wp_nonce_field( 'bn_activity_delete_' . $pid ); ?>
											<button type="submit" class="bn-btn" data-variant="danger" data-size="sm"
												data-bn-confirm="<?php esc_attr_e( 'This permanently removes the post and its reactions, comments and votes. This cannot be undone.', 'buddynext' ); ?>"
												data-bn-confirm-tone="danger"
												data-bn-confirm-title="<?php esc_attr_e( 'Delete this activity?', 'buddynext' ); ?>"
												data-bn-confirm-ok="<?php esc_attr_e( 'Delete', 'buddynext' ); ?>"
												data-bn-confirm-cancel="<?php esc_attr_e( 'Cancel', 'buddynext' ); ?>">
												<?php esc_html_e( 'Delete', 'buddynext' ); ?>
											</button>
										</form>
									</div>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>

		<?php
		// Shared windowed paginator (summary + numbered window), the same control
		// the Members directory and every other admin list uses — not a bespoke
		// prev/next, which is what made this screen look different. Rendered even on
		// a single page so the "Showing X-Y of N" summary always answers "how many?".
		$carry = array_filter(
			array(
				's'        => $search,
				'type'     => $type,
				'status'   => $status,
				'space_id' => $space_id ?: '',
				'from'     => $date_from,
				'to'       => $date_to,
			),
			static fn( $v ): bool => '' !== (string) $v
		);
		AdminPageBase::render_pagination(
			$paged,
			$pages,
			$total,
			self::PER_PAGE,
			static fn( int $p ): string => add_query_arg( array_merge( $carry, array( 'paged' => $p ) ), $base_url ),
			__( 'Activity pagination', 'buddynext' )
		);
	}

	/**
	 * Render the focused edit panel for one post.
	 *
	 * @param int $post_id Post being edited.
	 * @return void
	 */
	private function render_edit( int $post_id ): void {
		$posts = buddynext_service( 'post_service' );
		$post  = $posts->get( $post_id );
		$base  = AdminHub::tab_url( 'engagement', 'activity' );

		if ( ! is_array( $post ) ) {
			AdminPageBase::render_notice( __( 'That activity no longer exists.', 'buddynext' ), 'error' );
			echo '<p><a class="bn-btn" data-variant="secondary" href="' . esc_url( $base ) . '">' . esc_html__( 'Back to activity', 'buddynext' ) . '</a></p>';
			return;
		}

		$author = get_userdata( (int) $post['user_id'] );
		?>
		<div class="bn-settings-section bn-activity-edit">
			<div class="bn-ss-header">
				<span class="bn-ss-title"><?php esc_html_e( 'Edit activity', 'buddynext' ); ?></span>
			</div>
			<div class="bn-ss-body">
				<p class="bn-av-section-desc">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: author name, 2: post date. */
							__( 'Posted by %1$s on %2$s. Editing here re-runs the content safeguards and marks the post edited.', 'buddynext' ),
							$author ? $author->display_name : __( '(unknown)', 'buddynext' ),
							(string) $post['created_at']
						)
					);
					?>
				</p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="bn_activity_edit">
					<input type="hidden" name="post_id" value="<?php echo esc_attr( (string) $post_id ); ?>">
					<?php wp_nonce_field( 'bn_activity_edit_' . $post_id ); ?>
					<label for="bn-activity-content" class="screen-reader-text"><?php esc_html_e( 'Activity content', 'buddynext' ); ?></label>
					<textarea id="bn-activity-content" name="content" class="bn-textarea large-text" rows="8"><?php echo esc_textarea( buddynext_member_text( 'post', (int) $post['id'], (string) $post['content'] ) ); ?></textarea>
					<?php $this->render_edit_attachments( $post ); ?>
					<p class="bn-activity-edit__actions">
						<button type="submit" class="bn-btn" data-variant="primary"><?php esc_html_e( 'Save changes', 'buddynext' ); ?></button>
						<a class="bn-btn" data-variant="ghost" href="<?php echo esc_url( $base ); ?>"><?php esc_html_e( 'Cancel', 'buddynext' ); ?></a>
						<?php if ( 'published' === (string) ( $post['status'] ?? '' ) ) : ?>
						<a class="bn-btn" data-variant="ghost" href="<?php echo esc_url( PageRouter::post_url( $post_id ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View on site', 'buddynext' ); ?></a>
						<?php endif; ?>
					</p>
				</form>
			</div>
		</div>
		<?php
	}

	/**
	 * The post's photos/files and link preview, each with a Remove box.
	 *
	 * Lets a moderator take down one offending image or preview without deleting
	 * or rewriting the whole post. Removing only detaches: PostService::update()
	 * keeps the file in its owner's media library, changes a photo post with no
	 * photos left back to text, and refuses a post left with nothing at all.
	 *
	 * @param array<string, mixed> $post Post row from PostService::get().
	 * @return void
	 */
	private function render_edit_attachments( array $post ): void {
		$media_ids = array_values( array_filter( array_map( 'absint', (array) ( $post['media_ids'] ?? array() ) ) ) );
		$link_url  = (string) ( $post['link_url'] ?? '' );
		$link_meta = is_array( $post['link_meta'] ?? null ) ? $post['link_meta'] : array();

		if ( $media_ids ) :
			?>
			<fieldset class="bn-activity-edit__attachments">
				<legend><?php esc_html_e( 'Attachments', 'buddynext' ); ?></legend>
				<ul class="bn-activity-edit__media">
					<?php
					foreach ( $media_ids as $media_id ) :
						$item  = \BuddyNext\Media\MediaUrlResolver::descriptor( $media_id );
						$thumb = (string) ( $item['thumb'] ?? '' );
						$title = (string) ( $item['title'] ?? '' );
						if ( '' === $title ) {
							/* translators: %d: media id. */
							$title = null === $item ? sprintf( __( 'Unavailable file #%d', 'buddynext' ), $media_id ) : sprintf( __( 'File #%d', 'buddynext' ), $media_id );
						}
						?>
						<li class="bn-activity-edit__media-item">
							<?php if ( '' !== $thumb ) : ?>
								<img src="<?php echo esc_url( $thumb ); ?>" alt="" loading="lazy">
							<?php else : ?>
								<span class="bn-activity-edit__media-file" aria-hidden="true"><?php buddynext_icon( 'file-text' ); ?></span>
							<?php endif; ?>
							<span class="bn-activity-edit__media-title"><?php echo esc_html( $title ); ?></span>
							<label class="bn-check-row">
								<input type="checkbox" name="remove_media[]" value="<?php echo esc_attr( (string) $media_id ); ?>" aria-label="<?php /* translators: %s: title of the attached file. */ echo esc_attr( sprintf( __( 'Remove %s', 'buddynext' ), $title ) ); ?>">
								<?php esc_html_e( 'Remove', 'buddynext' ); ?>
							</label>
						</li>
					<?php endforeach; ?>
				</ul>
			</fieldset>
			<?php
		endif;

		if ( '' !== $link_url ) :
			$link_title = (string) ( $link_meta['title'] ?? '' );
			?>
			<fieldset class="bn-activity-edit__attachments">
				<legend><?php esc_html_e( 'Link preview', 'buddynext' ); ?></legend>
				<p class="bn-activity-edit__link">
					<?php if ( '' !== $link_title ) : ?>
						<strong><?php echo esc_html( $link_title ); ?></strong><br>
					<?php endif; ?>
					<a href="<?php echo esc_url( $link_url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $link_url ); ?></a>
				</p>
				<label class="bn-check-row">
					<input type="checkbox" name="remove_link_preview" value="1">
					<?php esc_html_e( 'Remove the link preview (the text keeps the link)', 'buddynext' ); ?>
				</label>
			</fieldset>
			<?php
		endif;
	}

	/**
	 * Delete a post as an admin moderation action.
	 *
	 * @return void
	 */
	public function handle_delete(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'buddynext' ), 403 );
		}
		$post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
		check_admin_referer( 'bn_activity_delete_' . $post_id );

		$result = buddynext_service( 'post_service' )->delete( $post_id, get_current_user_id() );
		$this->redirect_back( is_wp_error( $result ) ? 'error' : 'deleted', is_wp_error( $result ) ? $result->get_error_message() : '' );
	}

	/**
	 * Save an admin edit of a post's content.
	 *
	 * @return void
	 */
	public function handle_edit(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'buddynext' ), 403 );
		}
		$post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
		check_admin_referer( 'bn_activity_edit_' . $post_id );

		// Same one cleaner as a member's own edit (PostService::update), so an admin save
		// never rewrites text the member was allowed to post.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- PostService::update() cleans member text once.
		$data = array( 'content' => isset( $_POST['content'] ) ? wp_unslash( $_POST['content'] ) : '' );

		// Detach only what was ticked: media_ids is the post's complete new list.
		$remove = isset( $_POST['remove_media'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['remove_media'] ) ) : array();
		if ( $remove ) {
			$post = buddynext_service( 'post_service' )->get( $post_id );
			if ( is_array( $post ) ) {
				$current           = array_map( 'absint', (array) ( $post['media_ids'] ?? array() ) );
				$data['media_ids'] = array_values( array_diff( $current, $remove ) );
			}
		}
		if ( ! empty( $_POST['remove_link_preview'] ) ) {
			$data['remove_link_preview'] = true;
		}

		$result = buddynext_service( 'post_service' )->update( $post_id, get_current_user_id(), $data );
		$this->redirect_back( is_wp_error( $result ) ? 'error' : 'edited', is_wp_error( $result ) ? $result->get_error_message() : '' );
	}

	/**
	 * Apply a bulk action (delete / hide / restore) to the selected posts.
	 *
	 * The selection is the current page (<= PER_PAGE), so one request suffices.
	 * Each id routes through the existing single-post service call - delete() or
	 * set_hidden() - so counters, hooks, search index and the moderation log all
	 * stay correct; never a bulk SQL statement. Partial failures are counted and
	 * surfaced, and a post already gone counts as done, not an error.
	 *
	 * @return void
	 */
	public function handle_bulk(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'buddynext' ), 403 );
		}
		check_admin_referer( 'bn_activity_bulk' );

		$bulk_action = isset( $_POST['bulk_action'] ) ? sanitize_key( wp_unslash( $_POST['bulk_action'] ) ) : '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each id is cast via array_map( 'absint' ) below.
		$raw_ids = isset( $_POST['ids'] ) ? (array) wp_unslash( $_POST['ids'] ) : array();
		$ids     = array_values( array_unique( array_filter( array_map( 'absint', $raw_ids ) ) ) );

		$done   = 0;
		$failed = 0;
		if ( in_array( $bulk_action, array( 'delete', 'hide', 'restore' ), true ) && ! empty( $ids ) ) {
			$posts    = buddynext_service( 'post_service' );
			$actor_id = get_current_user_id();
			foreach ( $ids as $pid ) {
				if ( 'delete' === $bulk_action ) {
					if ( null === $posts->get( $pid ) ) {
						// Already gone (someone else deleted it) - done, not a failure.
						++$done;
						continue;
					}
					$result = $posts->delete( $pid, $actor_id );
				} else {
					// Hide only applies to a published post and Restore to a hidden one.
					// set_hidden() answers true for anything else as a no-op, so a draft
					// or scheduled post ticked for Hide used to be counted as "hidden from
					// the feed". Count a post only when it ends up in the state the notice
					// names.
					$row    = $posts->get( $pid );
					$status = is_array( $row ) ? (string) ( $row['status'] ?? '' ) : '';
					if ( ( 'hide' === $bulk_action ? 'published' : 'under_review' ) !== $status ) {
						continue;
					}
					$result = $posts->set_hidden( $pid, 'hide' === $bulk_action, $actor_id );
				}
				if ( is_wp_error( $result ) ) {
					++$failed;
				} else {
					++$done;
				}
			}
		}

		// Back to the same page, filters and status tab (the referer), with the
		// result counts for the notice.
		$redirect = wp_get_referer();
		if ( ! is_string( $redirect ) || '' === $redirect ) {
			$redirect = AdminHub::tab_url( 'engagement', 'activity' );
		}
		wp_safe_redirect(
			add_query_arg(
				array(
					'bn_bulk'        => $bulk_action,
					'bn_bulk_done'   => $done,
					'bn_bulk_failed' => $failed,
				),
				$redirect
			)
		);
		exit;
	}

	/**
	 * Render the bulk-action result notice (with a partial-failure count).
	 *
	 * @param string $action delete|hide|restore.
	 * @param int    $done   How many succeeded (or were already in the target state).
	 * @param int    $failed How many could not be completed.
	 * @return void
	 */
	private function render_bulk_notice( string $action, int $done, int $failed ): void {
		switch ( $action ) {
			case 'hide':
				/* translators: %s: number of posts. */
				$message = sprintf( _n( '%s post hidden from the feed.', '%s posts hidden from the feed.', $done, 'buddynext' ), number_format_i18n( $done ) );
				break;
			case 'restore':
				/* translators: %s: number of posts. */
				$message = sprintf( _n( '%s post restored.', '%s posts restored.', $done, 'buddynext' ), number_format_i18n( $done ) );
				break;
			default:
				/* translators: %s: number of posts. */
				$message = sprintf( _n( '%s post deleted.', '%s posts deleted.', $done, 'buddynext' ), number_format_i18n( $done ) );
		}
		if ( $failed > 0 ) {
			/* translators: %s: number of posts that could not be actioned. */
			$message .= ' ' . sprintf( _n( '%s could not be completed.', '%s could not be completed.', $failed, 'buddynext' ), number_format_i18n( $failed ) );
		}
		AdminPageBase::render_notice(
			$message,
			$failed > 0 ? 'warning' : 'success',
			false,
			array( 'data-bn-clear-param' => 'bn_bulk bn_bulk_done bn_bulk_failed' )
		);
	}

	/**
	 * Redirect back to the list with a status flag.
	 *
	 * @param string $status Result slug (deleted|edited|error).
	 * @param string $msg    Optional error message.
	 * @return void
	 */
	private function redirect_back( string $status, string $msg = '' ): void {
		$args = array( 'bn_done' => $status );
		if ( '' !== $msg ) {
			$args['bn_msg'] = rawurlencode( $msg );
		}
		wp_safe_redirect( add_query_arg( $args, AdminHub::tab_url( 'engagement', 'activity' ) ) );
		exit;
	}

	/**
	 * Warm the user cache for every author on the page in one query.
	 *
	 * @param array<int,array<string,mixed>> $items Rows.
	 * @return void
	 */
	private function prime_authors( array $items ): void {
		$ids = array_values( array_unique( array_map( static fn( $r ) => (int) $r['user_id'], $items ) ) );
		if ( ! empty( $ids ) ) {
			\BuddyNext\Profile\AvatarService::prime( $ids );
		}
	}

	/**
	 * Resolve space names for the page's rows in one query.
	 *
	 * @param array<int,array<string,mixed>> $items Rows.
	 * @return array<int,string> space_id => name.
	 */
	private function space_names( array $items ): array {
		$ids = array_values( array_unique( array_filter( array_map( static fn( $r ) => (int) $r['space_id'], $items ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}
		global $wpdb;
		$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, name FROM {$wpdb->prefix}bn_spaces WHERE id IN ({$in})", $ids ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r['id'] ] = (string) $r['name'];
		}
		return $out;
	}

	/**
	 * A short, single-line content preview.
	 *
	 * @param string $content Raw content.
	 * @return string
	 */
	private function preview( string $content ): string {
		if ( '' === trim( $content ) ) {
			return __( '(no text)', 'buddynext' );
		}
		return buddynext_trim_words( trim( $content ), 18, '…' );
	}

	/**
	 * Human label for a post type.
	 *
	 * @param string $type Type slug.
	 * @return string
	 */
	public static function type_label( string $type ): string {
		$labels = array(
			'text'         => __( 'Post', 'buddynext' ),
			'photo'        => __( 'Photo', 'buddynext' ),
			'media'        => __( 'Media', 'buddynext' ),
			'file'         => __( 'File', 'buddynext' ),
			'link'         => __( 'Link', 'buddynext' ),
			'poll'         => __( 'Poll', 'buddynext' ),
			'share'        => __( 'Share', 'buddynext' ),
			'announcement' => __( 'Announcement', 'buddynext' ),
			'discussion'   => __( 'Discussion', 'buddynext' ),
			'event'        => __( 'Event', 'buddynext' ),
		);
		return $labels[ $type ] ?? IntegrationActivity::bridge_types()[ $type ]['label'] ?? ucwords( str_replace( array( '_', '-' ), ' ', $type ) );
	}

	/**
	 * Badge tone for a post type.
	 *
	 * @param string $type            Type slug.
	 * @param int    $is_announcement Whether the row is an announcement.
	 * @return string
	 */
	private function type_tone( string $type, int $is_announcement ): string {
		if ( $is_announcement > 0 || 'announcement' === $type ) {
			return 'warning';
		}
		return in_array( $type, array( 'photo', 'media', 'file', 'link' ), true ) ? 'info' : 'neutral';
	}

	/**
	 * Human label for a status.
	 *
	 * @param string $status Status slug.
	 * @return string
	 */
	private function status_label( string $status ): string {
		// The translatable strings stay here, not in the registry: __() must see a
		// literal to extract, and a const cannot hold a function call. The registry
		// owns WHICH statuses exist; this owns how they read.
		$labels = array(
			'published'    => __( 'Published', 'buddynext' ),
			'scheduled'    => __( 'Scheduled', 'buddynext' ),
			'pending'      => __( 'Pending', 'buddynext' ),
			'under_review' => __( 'Under review', 'buddynext' ),
			'draft'        => __( 'Draft', 'buddynext' ),
			'deleted'      => __( 'Deleted', 'buddynext' ),
		);
		return $labels[ $status ] ?? ucfirst( str_replace( '_', ' ', $status ) );
	}

	/**
	 * Badge tone for a status.
	 *
	 * @param string $status Status slug.
	 * @return string
	 */
	private function status_tone( string $status ): string {
		return PostService::STATUSES[ $status ]['tone'] ?? 'neutral';
	}

	/**
	 * Relative time string from a UTC datetime.
	 *
	 * @param string $created_at UTC 'Y-m-d H:i:s'.
	 * @return string
	 */
	private function ago( string $created_at ): string {
		$label = \BuddyNext\Core\Dates::relative( $created_at );
		return '' !== $label ? $label : $created_at;
	}
}
