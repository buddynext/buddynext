<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Admin tab: Pending Approvals.
 *
 * Provides the "Pending" tab under Members admin, shown when registration mode
 * is `approval` and for as long as pending accounts exist. Lists accounts created with the `bn_pending_approval` flag
 * (set by AuthController::register() in approval mode, which also blocks their
 * login via the wp_authenticate_user gate). Admins can:
 *   - Approve a member  → clears the flag, fires `buddynext_member_approved`.
 *   - Reject a member   → deletes the pending account.
 *
 * @package BuddyNext\Admin\Members
 */

declare( strict_types=1 );

namespace BuddyNext\Admin\Members;

use BuddyNext\Admin\AdminPageBase;

/**
 * Renders and processes the Pending Approvals admin tab.
 */
class ApprovalManager {

	private const META = 'bn_pending_approval';

	/**
	 * Register form-submission handlers.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_post_bn_approve_member', array( $this, 'handle_approve' ) );
		add_action( 'admin_post_bn_reject_member', array( $this, 'handle_reject' ) );
	}

	/**
	 * How many pending members to show per page.
	 */
	private const PER_PAGE = 50;

	/**
	 * Users awaiting approval, one page at a time.
	 *
	 * This used to be a hard `'number' => 200` with no pagination, no total, and no
	 * way to reach member 201. On a large community — especially one under a spam
	 * wave, which the rate limiter used to let through unthrottled — the owner
	 * could see 200 of an unknown number, with no count and no way to work the
	 * queue down. That is an owner who cannot run their own community.
	 *
	 * @param int $page Page number, 1-based.
	 * @return \WP_User[]
	 */
	public function pending_users( int $page = 1 ): array {
		$page = max( 1, $page );

		return get_users(
			array(
				'meta_key'   => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => '1',         // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'orderby'    => 'registered',
				'order'      => 'DESC',
				'number'     => self::PER_PAGE,
				'offset'     => ( $page - 1 ) * self::PER_PAGE,
			)
		);
	}

	/**
	 * How many members are awaiting approval in total.
	 *
	 * A dedicated count, not count( pending_users() ) — the whole point is that the
	 * owner needs to know the size of a queue they cannot fit on one page.
	 *
	 * @return int
	 */
	public static function pending_count(): int {
		$query = new \WP_User_Query(
			array(
				'meta_key'    => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'  => '1',        // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'count_total' => true,
				'number'      => 1,
				'fields'      => 'ID',
			)
		);

		return (int) $query->get_total();
	}

	/**
	 * Whether the Pending tab belongs on the Members screen.
	 *
	 * The hold keys off the member's own flag, not the registration mode, so accounts
	 * that signed up under Approval stay locked out after the mode changes and the
	 * owner still needs the queue.
	 *
	 * @return bool
	 */
	public static function queue_is_needed(): bool {
		return 'approval' === get_option( 'buddynext_reg_mode', buddynext_default_reg_mode() ) || self::pending_count() > 0;
	}

	/**
	 * The signed Approve link for one pending member.
	 *
	 * @param int $user_id Pending member.
	 * @return string
	 */
	public static function approve_url( int $user_id ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'  => 'bn_approve_member',
					'user_id' => $user_id,
				),
				admin_url( 'admin-post.php' )
			),
			'bn_approve_member_' . $user_id
		);
	}

	/**
	 * Warn that pending accounts outlived Approval mode. Nothing shows while the mode
	 * is Approval or nobody is waiting.
	 *
	 * @return void
	 */
	public static function render_stranded_notice(): void {
		if ( 'approval' === get_option( 'buddynext_reg_mode', buddynext_default_reg_mode() ) ) {
			return;
		}

		$total = self::pending_count();
		if ( 0 === $total ) {
			return;
		}

		AdminPageBase::render_notice(
			sprintf(
				/* translators: 1: number of members, 2: link to the pending queue. */
				_n(
					'%1$s account signed up under Approval and still cannot sign in. Changing the registration mode does not approve anyone. <a href="%2$s">Review the pending queue</a>',
					'%1$s accounts signed up under Approval and still cannot sign in. Changing the registration mode does not approve anyone. <a href="%2$s">Review the pending queue</a>',
					$total,
					'buddynext'
				),
				number_format_i18n( $total ),
				esc_url( admin_url( 'admin.php?page=buddynext-members&tab=pending' ) )
			),
			'warning',
			true
		);
	}

	/**
	 * Approve a pending member: clear the flag so they can sign in.
	 *
	 * @return void
	 */
	public function handle_approve(): void {
		$user_id = absint( $_REQUEST['user_id'] ?? 0 );
		check_admin_referer( 'bn_approve_member_' . $user_id );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to approve members.', 'buddynext' ) );
		}

		$redirect = admin_url( 'admin.php?page=buddynext-members&tab=pending' );

		// Only a member who is actually pending: approving again must not re-fire the
		// approval hook and its email for an account that is already active.
		if ( 0 === $user_id || ! get_user_meta( $user_id, self::META, true ) ) {
			wp_safe_redirect( add_query_arg( 'bn_notice', 'bad_user', $redirect ) );
			exit;
		}

		delete_user_meta( $user_id, self::META );

		/**
		 * Fires when an administrator approves a pending registration.
		 *
		 * @param int $user_id Approved user ID.
		 */
		do_action( 'buddynext_member_approved', $user_id );

		wp_safe_redirect( add_query_arg( 'bn_notice', 'approved', $redirect ) );
		exit;
	}

	/**
	 * Reject a pending member: delete the account.
	 *
	 * @return void
	 */
	public function handle_reject(): void {
		$user_id = absint( $_REQUEST['user_id'] ?? 0 );
		check_admin_referer( 'bn_reject_member_' . $user_id );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to reject members.', 'buddynext' ) );
		}

		$redirect = admin_url( 'admin.php?page=buddynext-members&tab=pending' );

		// Only delete accounts that are actually pending approval — never a live member.
		if ( 0 === $user_id || ! get_user_meta( $user_id, self::META, true ) ) {
			wp_safe_redirect( add_query_arg( 'bn_notice', 'bad_user', $redirect ) );
			exit;
		}

		/**
		 * Fires when an administrator rejects a pending registration.
		 *
		 * Fired BEFORE wp_delete_user() so listeners (e.g. the rejection email)
		 * can still resolve the user's email/display name via get_userdata();
		 * after deletion that lookup returns false and the email never sends.
		 *
		 * @param int $user_id Rejected user ID.
		 */
		do_action( 'buddynext_member_rejected', $user_id );

		buddynext_remove_member( $user_id, get_current_user_id() );

		wp_safe_redirect( add_query_arg( 'bn_notice', 'rejected', $redirect ) );
		exit;
	}

	/**
	 * The sign-up fields a pending member submitted, in registration order.
	 *
	 * Read as the MEMBER themselves (viewer === owner) so nothing is withheld by
	 * field visibility: read as the admin, a 'private' field's answer is filtered
	 * out, and a screen whose whole job is showing what someone submitted would then
	 * lie by omission. Access to the Pending tab is already gated on the
	 * members-management capability, which is the only gate on this read. Only the
	 * fields the owner set to appear at registration are returned. (Card 10218111458.)
	 *
	 * @param int $user_id Pending member.
	 * @return array<int,array{label:string,value:string}> Label + display value per field.
	 */
	public function submitted_fields( int $user_id ): array {
		$profiles = buddynext_service( 'profiles' );
		if ( ! is_object( $profiles ) || ! method_exists( $profiles, 'get_registration_fields' ) ) {
			return array();
		}

		$reg = (array) $profiles->get_registration_fields();
		if ( empty( $reg ) ) {
			return array();
		}

		$profile = $profiles->get_profile( $user_id, $user_id );
		$by_key  = array();
		foreach ( (array) ( $profile['groups'] ?? array() ) as $group ) {
			foreach ( (array) ( $group['fields'] ?? array() ) as $field ) {
				if ( isset( $field['field_key'] ) ) {
					$by_key[ (string) $field['field_key'] ] = $field;
				}
			}
		}

		$out = array();
		foreach ( $reg as $field ) {
			$key = (string) ( $field['key'] ?? $field['field_key'] ?? '' );
			if ( '' === $key ) {
				continue;
			}
			$entry   = $by_key[ $key ] ?? null;
			$display = $entry ? trim( (string) ( $entry['value_display'] ?? '' ) ) : '';
			if ( '' === $display && $entry && is_scalar( $entry['value'] ?? null ) ) {
				$display = trim( (string) $entry['value'] );
			}
			$out[] = array(
				'label' => (string) ( $field['label'] ?? $key ),
				'value' => '' !== $display ? $display : __( 'Not answered', 'buddynext' ),
			);
		}

		return $out;
	}

	/**
	 * Render the Pending Approvals tab.
	 *
	 * @return void
	 */
	public function render_pending_tab(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page = isset( $_GET['bn_page'] ) ? absint( wp_unslash( $_GET['bn_page'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page = max( 1, $page );

		$total   = self::pending_count();
		$pages   = (int) ceil( $total / self::PER_PAGE );
		$pending = $this->pending_users( $page );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$notice = sanitize_key( wp_unslash( $_GET['bn_notice'] ?? '' ) );

		$base_url = add_query_arg(
			array(
				'page' => 'buddynext-members',
				'tab'  => 'pending',
			),
			admin_url( 'admin.php' )
		);
		?>
		<div class="bn-admin-section">

		<?php if ( $total > 0 ) : ?>
			<p class="bn-field-hint">
				<?php
				printf(
					/* translators: %s: number of members awaiting approval. */
					esc_html( _n( '%s member is waiting for you.', '%s members are waiting for you.', $total, 'buddynext' ) ),
					esc_html( number_format_i18n( $total ) )
				);
				?>
			</p>
		<?php endif; ?>

		<?php if ( '' !== $notice ) : ?>
			<div class="notice <?php echo in_array( $notice, array( 'approved', 'rejected' ), true ) ? 'notice-success' : 'notice-error'; ?> is-dismissible">
				<p>
				<?php
				switch ( $notice ) {
					case 'approved':
						esc_html_e( 'Member approved: they can now sign in.', 'buddynext' );
						break;
					case 'rejected':
						esc_html_e( 'Pending member rejected and removed.', 'buddynext' );
						break;
					case 'bad_user':
						esc_html_e( 'That account is not awaiting approval.', 'buddynext' );
						break;
				}
				?>
				</p>
			</div>
		<?php endif; ?>

			<h3><?php esc_html_e( 'Pending approvals', 'buddynext' ); ?></h3>
			<p class="description">
				<?php esc_html_e( 'Accounts awaiting approval cannot sign in until approved.', 'buddynext' ); ?>
			</p>

			<?php if ( empty( $pending ) ) : ?>
				<?php
				AdminPageBase::render_empty_state(
					__( 'No members awaiting approval', 'buddynext' ),
					__( 'New sign-ups appear here when registration is set to require approval.', 'buddynext' )
				);
				?>
			<?php else : ?>
				<div class="bn-table-wrap__scroll">
				<table class="bn-table">
					<thead>
						<tr>
							<th class="manage-column column-primary"><?php esc_html_e( 'Member', 'buddynext' ); ?></th>
							<th class="manage-column"><?php esc_html_e( 'Email', 'buddynext' ); ?></th>
							<th class="manage-column"><?php esc_html_e( 'Registered', 'buddynext' ); ?></th>
							<th class="manage-column"><?php esc_html_e( 'Actions', 'buddynext' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $pending as $user ) : ?>
						<?php
						$approve_url  = self::approve_url( $user->ID );
						$reject_url   = wp_nonce_url(
							add_query_arg(
								array(
									'action'  => 'bn_reject_member',
									'user_id' => $user->ID,
								),
								admin_url( 'admin-post.php' )
							),
							'bn_reject_member_' . $user->ID
						);
						$bn_submitted = $this->submitted_fields( $user->ID );
						?>
						<tr>
							<td class="column-primary" data-colname="<?php esc_attr_e( 'Member', 'buddynext' ); ?>">
								<?php echo esc_html( $user->display_name ); ?>
								<button type="button" class="toggle-row">
									<?php buddynext_icon( 'chevron-down', 'bn-toggle-row__icon' ); ?>
									<span class="screen-reader-text"><?php esc_html_e( 'Show more details', 'buddynext' ); ?></span>
								</button>
							</td>
							<td data-colname="<?php esc_attr_e( 'Email', 'buddynext' ); ?>"><?php echo esc_html( $user->user_email ); ?></td>
							<td data-colname="<?php esc_attr_e( 'Registered', 'buddynext' ); ?>"><?php echo esc_html( \BuddyNext\Core\Dates::relative( $user->user_registered ) ); ?></td>
							<td data-colname="<?php esc_attr_e( 'Actions', 'buddynext' ); ?>">
								<div class="bn-row-actions">
									<a href="<?php echo esc_url( $approve_url ); ?>" class="bn-btn" data-variant="primary" data-size="sm"><?php esc_html_e( 'Approve', 'buddynext' ); ?></a>
									<a href="<?php echo esc_url( $reject_url ); ?>" class="bn-btn" data-variant="danger" data-size="sm" data-bn-confirm="<?php esc_attr_e( 'Reject and permanently delete this pending account?', 'buddynext' ); ?>" data-bn-confirm-tone="danger"><?php esc_html_e( 'Reject', 'buddynext' ); ?></a>
									<?php if ( ! empty( $bn_submitted ) ) : ?>
										<button type="button" class="bn-btn" data-variant="secondary" data-size="sm" data-bn-approval-view="<?php echo esc_attr( (string) $user->ID ); ?>"><?php esc_html_e( 'View submitted data', 'buddynext' ); ?></button>
									<?php endif; ?>
								</div>
								<?php if ( ! empty( $bn_submitted ) ) : ?>
									<?php // What the member submitted at sign-up. A native <dialog> (its own top layer, backdrop, Esc, focus trap); members.js opens it. ?>
									<dialog class="bn-approval-details" id="bn-approval-details-<?php echo esc_attr( (string) $user->ID ); ?>">
										<div class="bn-approval-details__panel">
											<header class="bn-approval-details__head">
												<div class="bn-approval-details__heading">
													<h2 class="bn-approval-details__title"><?php echo esc_html( $user->display_name ); ?></h2>
													<p class="bn-approval-details__sub">
														<?php
														printf(
															/* translators: %s: member email address. */
															esc_html__( 'Sign-up details - %s', 'buddynext' ),
															esc_html( $user->user_email )
														);
														?>
													</p>
												</div>
												<button type="button" class="bn-approval-details__close" data-bn-approval-close aria-label="<?php esc_attr_e( 'Close', 'buddynext' ); ?>">
													<?php buddynext_icon( 'x' ); ?>
												</button>
											</header>
											<div class="bn-approval-details__body">
												<dl class="bn-approval-details__list">
													<?php foreach ( $bn_submitted as $bn_field ) : ?>
														<div class="bn-approval-details__item">
															<dt class="bn-approval-details__label"><?php echo esc_html( $bn_field['label'] ); ?></dt>
															<dd class="bn-approval-details__value"><?php echo esc_html( $bn_field['value'] ); ?></dd>
														</div>
													<?php endforeach; ?>
												</dl>
											</div>
										</div>
									</dialog>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				</div>

				<?php if ( $pages > 1 ) : ?>
					<nav class="bn-pagination" aria-label="<?php esc_attr_e( 'Pending members pages', 'buddynext' ); ?>">
						<?php if ( $page > 1 ) : ?>
							<a class="bn-btn" data-variant="ghost" href="<?php echo esc_url( add_query_arg( 'bn_page', $page - 1, $base_url ) ); ?>">
								<?php esc_html_e( 'Previous', 'buddynext' ); ?>
							</a>
						<?php endif; ?>

						<span class="bn-field-hint">
							<?php
							printf(
								/* translators: 1: current page number, 2: total number of pages. */
								esc_html__( 'Page %1$s of %2$s', 'buddynext' ),
								esc_html( number_format_i18n( $page ) ),
								esc_html( number_format_i18n( $pages ) )
							);
							?>
						</span>

						<?php if ( $page < $pages ) : ?>
							<a class="bn-btn" data-variant="ghost" href="<?php echo esc_url( add_query_arg( 'bn_page', $page + 1, $base_url ) ); ?>">
								<?php esc_html_e( 'Next', 'buddynext' ); ?>
							</a>
						<?php endif; ?>
					</nav>
				<?php endif; ?>
			<?php endif; ?>

		</div>
		<?php
	}
}
