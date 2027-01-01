<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName, WordPress.Files.FileName.NotHyphenatedLowercase
/**
 * BuddyNext admin members panel.
 *
 * Provides a submenu page under the BuddyNext top-level menu for
 * listing, suspending, unsuspending, and exporting community members,
 * managing profile field groups and fields, and editing individual
 * member profiles.
 *
 * @package BuddyNext\Admin
 */

declare( strict_types=1 );

namespace BuddyNext\Admin;

use BuddyNext\Profile\Handle;
use BuddyNext\Admin\Members\MemberDisplay;

/**
 * Admin panel for managing BuddyNext community members.
 */
class Members extends AdminPageBase {

	/**
	 * The Members hub's nested sub-tab slugs.
	 *
	 * ONE source for both the hub-tab registration (register_tab 'subtabs') and the
	 * render whitelist below, so adding a nested tab in one place without the other
	 * can no longer reinstate the AdminHub "unknown slug" false positive that routed
	 * a valid sub-tab to a warning (card 10264294727).
	 *
	 * @var string[]
	 */
	private const SUBTABS = array( 'members', 'profile-fields', 'avatar-settings', 'member-types', 'invites', 'pending' );

	/**
	 * Default items per page for member listing.
	 */
	private const DEFAULT_PER_PAGE = 20;

	/**
	 * The admin-post action for the one-click "repair unmentionable handles" button.
	 */
	private const ACTION_REPAIR_HANDLES = 'bn_repair_handles';

	// ── Boot ──────────────────────────────────────────────────────────────────

	/**
	 * Register admin hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_post_bn_suspend_member', array( $this, 'handle_suspend' ) );
		add_action( 'admin_post_bn_unsuspend_member', array( $this, 'handle_unsuspend' ) );
		add_action( 'admin_post_bn_shadow_ban_member', array( $this, 'handle_shadow_ban' ) );
		add_action( 'admin_post_bn_verify_member', array( $this, 'handle_verify_member' ) );
		add_action( 'admin_post_bn_send_member_reset', array( $this, 'handle_send_password_reset' ) );
		add_action( 'admin_post_bn_bulk_members', array( $this, 'handle_bulk' ) );
		add_action( 'admin_post_bn_save_member_profile', array( $this, 'handle_save_member_profile' ) );
		add_action( 'admin_post_bn_set_community_role', array( $this, 'handle_set_community_role' ) );
		add_action( 'buddynext_edit_member_sections', array( $this, 'render_community_role_section' ), 5, 1 );
		add_action( 'buddynext_admin_member_profile_saved', array( $this, 'save_community_role' ), 10, 1 );
		add_action( 'admin_post_' . self::ACTION_REPAIR_HANDLES, array( $this, 'handle_repair_handles' ) );
		// NB: the wp_login -> handle_last_login listener is wired unconditionally
		// in Plugin::boot(), not here — register() only runs in admin, but logins
		// happen in non-admin contexts (REST, wp-login.php, social login).
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		AdminHub::register_tab(
			'members',
			'directory',
			__( 'Members directory', 'buddynext' ),
			array( $this, 'render_page' ),
			array(
				'subtitle'      => __( 'Manage your community members', 'buddynext' ),
				'action'        => $this->build_export_action(),
				// Nested tabs this page renders off the same ?tab= var (see
				// render_page()). Declared so the hub router treats them as valid links
				// to this tab, not misroutes (card 10264294727).
				'subtabs'       => self::SUBTABS,
				'subtab_titles' => array(
					'profile-fields'  => array(
						'title'    => __( 'Profile fields', 'buddynext' ),
						'subtitle' => __( 'The fields members fill in on their profile', 'buddynext' ),
					),
					'avatar-settings' => array(
						'title'    => __( 'Avatar and cover', 'buddynext' ),
						'subtitle' => __( 'Profile pictures and cover images', 'buddynext' ),
					),
					'member-types'    => array(
						'title'    => __( 'Member types', 'buddynext' ),
						'subtitle' => __( 'Group members by what they do in your community', 'buddynext' ),
					),
					'invites'         => array(
						'title'    => __( 'Invites', 'buddynext' ),
						'subtitle' => __( 'Invite people to join, one by one or in bulk', 'buddynext' ),
					),
					'pending'         => array(
						'title'    => __( 'Pending approval', 'buddynext' ),
						'subtitle' => __( 'New accounts waiting for an administrator', 'buddynext' ),
					),
				),
			)
		);

		( new \BuddyNext\Admin\Members\ProfileFieldsManager() )->register();
		( new \BuddyNext\Admin\Members\MemberExport() )->register();
		( new \BuddyNext\Admin\Members\AvatarSettings() )->register();
		( new \BuddyNext\Admin\Members\MemberTypesManager() )->register();
		( new \BuddyNext\Admin\Members\InviteManager() )->register();
		( new \BuddyNext\Admin\Members\ApprovalManager() )->register();
	}

	/**
	 * Enqueue the Members admin JS bundle on the Members page only.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( false === strpos( $hook_suffix, 'buddynext-members' ) ) {
			return;
		}

		$plugin_url = defined( 'BUDDYNEXT_URL' ) ? BUDDYNEXT_URL : plugin_dir_url( dirname( __DIR__, 2 ) . '/buddynext.php' );
		$version    = defined( 'BUDDYNEXT_VERSION' ) ? BUDDYNEXT_VERSION : '1.0.0';

		wp_enqueue_script(
			'bn-admin-bulk-select',
			$plugin_url . 'assets/js/admin/bulk-select.js',
			array( 'wp-i18n' ),
			$version,
			true
		);
		wp_set_script_translations( 'bn-admin-bulk-select', 'buddynext', BUDDYNEXT_DIR . 'languages' );

		// Shared row "more" (kebab) dropdown wiring, reused by every admin list
		// page that renders a .bn-more-menu overflow cluster (Members, Spaces).
		wp_enqueue_script(
			'bn-admin-more-menu',
			$plugin_url . 'assets/js/admin/more-menu.js',
			array(),
			$version,
			true
		);

		wp_enqueue_script(
			'bn-admin-members',
			$plugin_url . 'assets/js/admin/members.js',
			array( 'wp-i18n', 'bn-admin-more-menu' ),
			$version,
			true
		);

		wp_set_script_translations( 'bn-admin-members', 'buddynext', BUDDYNEXT_DIR . 'languages' );

		wp_localize_script(
			'bn-admin-members',
			'bnMembersI18n',
			array(
				'entry' => __( 'Entry', 'buddynext' ),
			)
		);
	}

	/**
	 * Store the last login timestamp for a user on every successful login.
	 *
	 * @param string   $user_login Username.
	 * @param \WP_User $user       WP_User object.
	 * @return void
	 */
	public function handle_last_login( string $user_login, \WP_User $user ): void {
		update_user_meta( $user->ID, 'bn_last_login', time() );
	}

	// ── Query ──────────────────────────────────────────────────────────────────

	/**
	 * Return a paginated list of members.
	 *
	 * Accepted args:
	 *   'page'     int    Current page number (1-based). Default 1.
	 *   'per_page' int    Items per page. Default 20.
	 *   'search'   string Optional search string matched against login/email.
	 *   'status'   string 'active' | 'suspended' | 'shadow_banned' | 'all'. Default 'all'.
	 *   'orderby'  string User field to order by. Default 'registered'.
	 *   'order'    string 'ASC' | 'DESC'. Default 'DESC'.
	 *   'role'     string WP role slug to filter by. Default '' (all roles).
	 *   'member_type' string Member type slug to filter by. Default '' (all types).
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return array{ members: array<int, array<string, mixed>>, total: int, pages: int }
	 */
	public function list_members( array $args = array() ): array {
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$per_page = max( 1, (int) ( $args['per_page'] ?? self::DEFAULT_PER_PAGE ) );
		$search   = sanitize_text_field( (string) ( $args['search'] ?? '' ) );
		$status   = sanitize_key( (string) ( $args['status'] ?? 'all' ) );
		$orderby  = sanitize_key( (string) ( $args['orderby'] ?? 'registered' ) );
		$order    = strtoupper( sanitize_text_field( (string) ( $args['order'] ?? 'DESC' ) ) );
		$order    = in_array( $order, array( 'ASC', 'DESC' ), true ) ? $order : 'DESC';

		$query_args = array(
			'number'  => $per_page,
			'offset'  => ( $page - 1 ) * $per_page,
			'orderby' => $orderby,
			'order'   => $order,
			'fields'  => 'all',
		);

		if ( '' !== $search ) {
			$query_args['search']         = '*' . wp_kses_normalize_entities( $search ) . '*';
			$query_args['search_columns'] = array( 'user_login', 'user_email', 'display_name' );
		}

		if ( '' !== ( $args['role'] ?? '' ) ) {
			$query_args['role'] = sanitize_key( (string) $args['role'] );
		}

		// Last-active ordering lives in bn_presence, which WP_User_Query cannot
		// reach: it orders over wp_users (plus usermeta) and knows nothing about
		// our tables. pre_user_query is the only seam that can add the join, and
		// it is added ONE-SHOT - registered immediately before this query and
		// removed immediately after - so it can never colour another
		// WP_User_Query later in the same request.
		$presence_sort = null;
		if ( 'last_active' === $orderby ) {
			$presence_sort = static function ( \WP_User_Query $q ) use ( $order ): void {
				global $wpdb;

				$q->query_from .= " LEFT JOIN {$wpdb->prefix}bn_presence pres ON pres.user_id = {$wpdb->users}.ID";

				// LEFT JOIN, not INNER: a member who has never been seen has no
				// presence row at all (13 of 214 on the dev site), and an INNER
				// join would silently drop most of the directory from this view.
				//
				// The expression is COPIED from the member directory
				// (Profile/MemberDirectoryService::activity_sort_sql() as staff see it) and must
				// stay identical to it. If the two diverge, the same member ranks
				// differently in the admin list than on the directory the owner is
				// looking at, which is worse than the sort being slightly slow.
				//
				// COALESCE makes the index on pres.last_active unusable, so this
				// filesorts the filtered set - accepted deliberately, same ruling
				// as the frontend: it is an opt-in, non-default sort. Measured at
				// 10k users: 6.5ms against 0.9ms for the default sort. If it ever
				// becomes the DEFAULT sort, denormalise last_active onto a row we
				// already scan instead of widening this join.
				$q->query_orderby = "ORDER BY COALESCE(pres.last_active, 0) {$order}, {$wpdb->users}.ID DESC";
			};

			add_action( 'pre_user_query', $presence_sort );
		}

		// The Active, Suspended and Shadow-banned tabs filter in SQL through the moderation service, the same seam the CSV export uses.
		$type_slug  = sanitize_key( (string) ( $args['member_type'] ?? '' ) );
		$user_query = ( new \BuddyNext\Moderation\ModerationService() )->within_suspension_status(
			$status,
			static fn() => '' !== $type_slug
				? buddynext_service( 'member_types' )->within_type( $type_slug, static fn() => new \WP_User_Query( $query_args ) )
				: new \WP_User_Query( $query_args )
		);

		if ( null !== $presence_sort ) {
			remove_action( 'pre_user_query', $presence_sort );
		}

		$result_ids = wp_list_pluck( $user_query->get_results(), 'ID' );

		// Pre-fetch suspended status for every user in this page in one query
		// so the foreach below never issues a per-row DB round-trip.
		$suspended_set = array();
		$presence_map  = array();
		if ( ! empty( $result_ids ) ) {
			global $wpdb;
			// Which of this page's members are suspended, in one batch through the
			// canonical moderation service rather than a hand-rolled suspensions
			// query (card 10296532578).
			$suspended_set = ( new \BuddyNext\Moderation\ModerationService() )->active_suspenders( $result_ids );

			// Prime usermeta cache for this batch — prevents extra queries during
			// avatar rendering and any meta reads that follow in template loops.
			update_meta_cache( 'user', $result_ids );
			\BuddyNext\Profile\AvatarService::prime( $result_ids );

			// Batch presence in one indexed read (was a per-row bn_last_active meta
			// lookup) so the loop below issues no per-row presence query.
			$int_ids      = array_map( 'intval', $result_ids );
			$placeholders = implode( ',', array_fill( 0, count( $int_ids ), '%d' ) );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$presence_rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT user_id, last_active FROM {$wpdb->prefix}bn_presence WHERE user_id IN ({$placeholders})",
					...$int_ids
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			foreach ( $presence_rows as $pr ) {
				$presence_map[ (int) $pr['user_id'] ] = (int) $pr['last_active'];
			}
		}

		$type_names = buddynext_service( 'member_types' )->names_for_users( $result_ids );

		$members = array();
		foreach ( $user_query->get_results() as $user ) {
			$members[] = array(
				'member_types'     => $type_names[ (int) $user->ID ] ?? array(),
				'id'               => $user->ID,
				'login'            => $user->user_login,
				// The mentionable handle is user_nicename, NOT user_login: mentions
				// resolve get_user_by('slug'), and the two differ whenever a login
				// held a space, a capital or an email ("Brendan Smith" ->
				// "brendan-smith"). Showing the login here handed the owner a handle
				// that does not work when typed.
				'handle'           => \BuddyNext\Core\PageRouter::member_handle( (int) $user->ID ),
				'email'            => $user->user_email,
				'display'          => $user->display_name,
				'registered'       => $user->user_registered,
				'suspended'        => isset( $suspended_set[ $user->ID ] ),
				'shadow_banned'    => buddynext_service( 'moderation' )->is_shadow_banned( $user->ID ),
				'suspended_by'     => (int) ( $suspended_set[ $user->ID ] ?? 0 ),
				'pending_approval' => (bool) get_user_meta( $user->ID, 'bn_pending_approval', true ),
				'role'             => ( (array) $user->roles )[0] ?? 'subscriber',
				'last_active'      => $presence_map[ $user->ID ] ?? 0,
				'post_count'       => 0,
			);
		}

		$total = (int) $user_query->get_total();
		$pages = $per_page > 0 ? (int) ceil( $total / $per_page ) : 1;

		return compact( 'members', 'total', 'pages' );
	}

	/**
	 * Transient holding the cached KPI header counts.
	 */
	private const STATS_CACHE = 'bn_members_kpi';

	/**
	 * The four KPI header counts, cached together.
	 *
	 * Each card ran its own query on every roster render: count_users() (a full
	 * usermeta capability scan — the expensive one at scale), a 7-day
	 * WP_User_Query COUNT, a suspended COUNT, and a bn_presence COUNT. These are
	 * approximate dashboard figures, not transactional, so a 5-minute cache is
	 * the right trade: the admin still sees near-live numbers, the queries stop
	 * firing on every page/sort/filter. Cleared immediately on suspend/unsuspend
	 * so the Suspended card reflects an action the admin just took.
	 *
	 * @return array{total:int,active:int,new_week:int,suspended:int}
	 */
	private function header_stats(): array {
		$cached = get_transient( self::STATS_CACHE );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$active = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_presence WHERE last_active >= %d",
				time() - ( 30 * DAY_IN_SECONDS )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$stats = array(
			'total'     => $this->get_member_count(),
			'active'    => $active,
			'new_week'  => $this->get_new_this_week_count(),
			'suspended' => (int) $this->list_members(
				array(
					'status'   => 'suspended',
					'per_page' => 1,
				)
			)['total'],
		);

		set_transient( self::STATS_CACHE, $stats, 5 * MINUTE_IN_SECONDS );

		return $stats;
	}

	/**
	 * Return the total number of registered users.
	 *
	 * @return int
	 */
	public function get_member_count(): int {
		$counts = count_users();
		return (int) ( $counts['total_users'] ?? 0 );
	}

	/**
	 * Count users registered in the last 7 days.
	 *
	 * @return int
	 */
	private function get_new_this_week_count(): int {
		$q = new \WP_User_Query(
			array(
				'date_query'  => array(
					array(
						'after'     => '7 days ago',
						'inclusive' => true,
					),
				),
				'count_total' => true,
				'number'      => 0,
				'fields'      => 'ID',
			)
		);
		return (int) $q->get_total();
	}

	// ── Moderation ─────────────────────────────────────────────────────────────

	/**
	 * Suspend a community member.
	 *
	 * Routed through the canonical mutator ModerationService::suspend_user(), the
	 * single writer of the suspensions table: it fires buddynext_user_suspended +
	 * the legacy buddynext_member_suspended hook, writes the bn_mod_log audit row,
	 * enforces the admin-only-indefinite rule, is idempotent on an already-active
	 * suspension, and resolves the member's open reports. This screen used to
	 * hand-roll the insert, the hooks and the log, which drifted from that mutator
	 * (card 10296532578). An admin passes the mutator's permission checks via the
	 * manage_options bypass; a positive $duration_days lets a non-admin path stay
	 * within the bounded-suspension rule.
	 *
	 * @param int    $user_id       WordPress user ID.
	 * @param string $reason        Optional reason recorded with the suspension.
	 * @param int    $duration_days Suspension length in days; 0 = indefinite (admin only).
	 * @param bool   $hide_posts    Hide the member's posts while suspended.
	 * @return int|\WP_Error Suspension id, or why it was refused (e.g. no reason given).
	 */
	public function suspend_member( int $user_id, string $reason, int $duration_days = 0, bool $hide_posts = false ): int|\WP_Error {
		$opts = $duration_days > 0 ? array( 'duration_days' => $duration_days ) : array();
		if ( $hide_posts ) {
			$opts['hide_posts'] = true;
		}

		$result = ( new \BuddyNext\Moderation\ModerationService() )->suspend_user(
			$user_id,
			get_current_user_id(),
			$reason,
			$opts
		);

		delete_transient( self::STATS_CACHE );

		return $result;
	}

	/**
	 * Read a suspension from the posted confirm modal: reason, note, length, hide posts.
	 *
	 * One reader for every admin suspend form (Members row and bulk, the moderation
	 * queue), so they all compose the member-facing reason the same way the REST
	 * route and the front-end dialog do (ModerationService::compose_suspension_reason()).
	 * Callers verify the nonce first.
	 *
	 * @return array{reason: string, duration_days: int, hide_posts: bool}|\WP_Error
	 */
	public static function suspension_from_request(): array|\WP_Error {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- every caller runs check_admin_referer() first.
		$code     = isset( $_POST['reason_code'] ) ? sanitize_key( wp_unslash( $_POST['reason_code'] ) ) : '';
		$note     = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';
		$duration = absint( wp_unslash( $_POST['duration_days'] ?? 0 ) );
		$hide     = ! empty( $_POST['hide_posts'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$reason = \BuddyNext\Moderation\ModerationService::compose_suspension_reason( $code, $note );
		if ( is_wp_error( $reason ) ) {
			return $reason;
		}

		return array(
			'reason'        => $reason,
			'duration_days' => $duration,
			'hide_posts'    => $hide,
		);
	}

	/**
	 * Member-facing notice text for a refused suspension.
	 *
	 * @param string $code WP_Error code from suspension_from_request() or suspend_user().
	 * @return string
	 */
	public static function suspend_error_message( string $code ): string {
		switch ( $code ) {
			case 'reason_required':
			case 'invalid_reason':
				return __( 'The member was not suspended: choose a reason, and add a note when you pick Other.', 'buddynext' );
			case 'self':
				return __( 'The member was not suspended: you cannot suspend your own account.', 'buddynext' );
			case 'outranked':
			case 'network_admin':
				return __( 'The member was not suspended: they hold more authority than you.', 'buddynext' );
			case 'indefinite':
				return __( 'The member was not suspended: only a community or site admin can suspend without an end date. Choose a duration.', 'buddynext' );
			case 'permission':
			case 'forbidden':
				return __( 'The member was not suspended: you do not have permission for this suspension.', 'buddynext' );
			default:
				return __( 'The member was not suspended. Please try again.', 'buddynext' );
		}
	}

	/**
	 * Whether the edit form cleared a custom profile slug the member holds.
	 *
	 * Only a field that was sent and is blank counts, and only when there is a
	 * custom slug to clear, so an unrelated save never touches the handle.
	 * Callers verify the nonce first.
	 *
	 * @param int $user_id Member being edited.
	 * @return bool
	 */
	private static function slug_cleared( int $user_id ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- every caller runs check_admin_referer() first.
		return isset( $_POST['bn_profile_slug'] ) && '' === trim( sanitize_text_field( wp_unslash( (string) $_POST['bn_profile_slug'] ) ) )
			&& '' !== (string) get_user_meta( $user_id, 'bn_profile_slug', true );
	}

	/**
	 * The notice key for a refused suspension: the service's refusal reason when
	 * it gave one (self, outranked ...), else the error code.
	 *
	 * Several refusals share the `forbidden` code, so the code alone collapsed
	 * "you cannot suspend your own account" into "no permission".
	 *
	 * @param \WP_Error $error Refusal from suspension_from_request() or suspend_user().
	 * @return string
	 */
	public static function suspend_error_key( \WP_Error $error ): string {
		$data = $error->get_error_data();
		return is_array( $data ) && ! empty( $data['reason'] ) ? sanitize_key( (string) $data['reason'] ) : (string) $error->get_error_code();
	}

	/**
	 * Lift the suspension for a community member.
	 *
	 * Routed through the canonical mutator ModerationService::unsuspend_user(),
	 * which marks the most-recent active row lifted, fires both
	 * buddynext_user_unsuspended and the legacy buddynext_member_unsuspended hook
	 * (with the correct 2-arg arity), and writes the bn_mod_log audit row. This
	 * screen used to hand-roll all of that (card 10296532578).
	 *
	 * @param int $user_id WordPress user ID.
	 * @return bool|\WP_Error True when a suspension was lifted, or why not.
	 */
	public function unsuspend_member( int $user_id ): bool|\WP_Error {
		$result = ( new \BuddyNext\Moderation\ModerationService() )->unsuspend_user( $user_id, get_current_user_id() );

		delete_transient( self::STATS_CACHE );

		return $result;
	}

	// ── Admin-post handlers ────────────────────────────────────────────────────

	/**
	 * Reset links one member can be sent from the People screen per 15 minutes.
	 */
	private const RESET_LINKS_PER_WINDOW = 3;

	/**
	 * Handle admin_post_bn_send_member_reset: email a member a password reset link.
	 *
	 * Runs core retrieve_password(), so the member gets the same branded email and
	 * secure key as a reset they start themselves. Limited per member, so repeated
	 * clicks cannot flood one inbox.
	 *
	 * @return void
	 */
	public function handle_send_password_reset(): void {
		check_admin_referer( 'bn_send_member_reset' );

		$user_id = absint( wp_unslash( $_POST['user_id'] ?? 0 ) );
		$wp_user = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( ! $wp_user || get_current_user_id() === $user_id || ! self::can_edit_member( $user_id ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'buddynext' ), 403 );
		}

		$sent = self::send_password_reset( $wp_user );
		$args = '' === $sent ? array( 'bn_notice' => 'reset_sent' ) : array( 'bn_error' => $sent );

		wp_safe_redirect( add_query_arg( $args, self::edit_member_url( $user_id ) ) );
		exit;
	}

	/**
	 * Email a member a password reset link, at most a few times in 15 minutes.
	 *
	 * @since 1.3.5
	 *
	 * @param \WP_User $wp_user The member.
	 * @return string '' when it was sent, else reset_limited or reset_failed.
	 */
	public static function send_password_reset( \WP_User $wp_user ): string {
		/** This filter is documented in includes/Auth/AuthController.php */
		$max = (int) apply_filters( 'buddynext_auth_rate_limit', self::RESET_LINKS_PER_WINDOW, 'admin_reset' );
		if ( $max > 0 && \BuddyNext\Core\RateLimiter::hit( 'bn_admin_reset_' . $wp_user->ID, 15 * MINUTE_IN_SECONDS ) > $max ) {
			return 'reset_limited';
		}
		return true === retrieve_password( $wp_user->user_login ) ? '' : 'reset_failed';
	}

	/**
	 * Whether the current user may open and act on this member's People edit screen.
	 *
	 * The screen and its handlers are site-owner tools (manage_options), and WordPress
	 * must allow editing that account (edit_user: on a network, only a super admin
	 * edits a super admin).
	 *
	 * @param int $user_id Member to edit.
	 * @return bool
	 */
	public static function can_edit_member( int $user_id ): bool {
		return current_user_can( 'manage_options' ) && current_user_can( 'edit_user', $user_id ) && ! self::is_protected_super_admin( $user_id );
	}

	/**
	 * The People screen's edit view for one member.
	 *
	 * @param int $user_id Member to edit.
	 * @return string Unescaped admin URL.
	 */
	public static function edit_member_url( int $user_id ): string {
		return add_query_arg(
			array(
				'page'    => 'buddynext-members',
				'view'    => 'edit-member',
				'user_id' => $user_id,
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Mark a member's email address as verified, from the member editor.
	 *
	 * The 1.1.5 release notes promised this control - "an admin can confirm a member
	 * in one click from the member editor" - and it did not exist. Card 10225756919.
	 *
	 * It is worth having on its own merits, which is why it is being built rather
	 * than struck from the changelog: the common support case is a member whose
	 * verification email never arrived, and before this the only remedies were the
	 * database or asking them to keep retrying a mail that is not coming.
	 *
	 * Delegates to `VerificationService::mark_verified()` rather than writing the
	 * meta here. That method is the one place that knows the whole act: set
	 * `buddynext_email_verified`, clear `buddynext_signup_awaiting_verify` so the account
	 * stops being a purge candidate, and fire `buddynext_user_verified` for whatever
	 * is listening. An admin-side copy that only wrote the meta would leave the
	 * account queued for deletion while displaying as verified.
	 *
	 * @since 1.1.6
	 *
	 * @return void
	 */
	public function handle_verify_member(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'buddynext' ), 403 );
		}

		check_admin_referer( 'bn_verify_member' );

		$user_id = absint( wp_unslash( $_POST['user_id'] ?? 0 ) );

		if ( $user_id > 0 && get_userdata( $user_id ) ) {
			( new \BuddyNext\Auth\VerificationService() )->mark_verified( $user_id );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'    => 'buddynext-members',
					'action'  => 'verified',
					'user_id' => $user_id,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Handle admin_post_bn_suspend_member form submission.
	 *
	 * @return void
	 */
	public function handle_suspend(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'buddynext' ), 403 );
		}

		check_admin_referer( 'bn_suspend_member' );

		$user_id = absint( wp_unslash( $_POST['user_id'] ?? 0 ) );
		$request = self::suspension_from_request();
		$result  = is_wp_error( $request ) || $user_id <= 0
			? $request
			: $this->suspend_member( $user_id, $request['reason'], $request['duration_days'], $request['hide_posts'] );

		wp_safe_redirect(
			add_query_arg(
				is_wp_error( $result )
					? array(
						'page'     => 'buddynext-members',
						'action'   => 'suspend_failed',
						'bn_error' => self::suspend_error_key( $result ),
					)
					: array(
						'page'    => 'buddynext-members',
						'action'  => 'suspended',
						'user_id' => $user_id,
					),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Handle admin_post_bn_unsuspend_member form submission.
	 *
	 * @return void
	 */
	public function handle_unsuspend(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'buddynext' ), 403 );
		}

		check_admin_referer( 'bn_unsuspend_member' );

		$user_id = absint( wp_unslash( $_POST['user_id'] ?? 0 ) );
		$lifted  = $user_id > 0 && true === $this->unsuspend_member( $user_id );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'    => 'buddynext-members',
					'action'  => $lifted ? 'unsuspended' : 'unsuspend_failed',
					'user_id' => $user_id,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Handle admin_post_bn_shadow_ban_member: shadow-ban a member, or lift it when `lift` is posted.
	 *
	 * @since 1.3.6
	 *
	 * @return void
	 */
	public function handle_shadow_ban(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'buddynext' ), 403 );
		}

		check_admin_referer( 'bn_shadow_ban_member' );

		$user_id = absint( wp_unslash( $_POST['user_id'] ?? 0 ) );
		$lift    = ! empty( $_POST['lift'] );
		$service = buddynext_service( 'moderation' );
		$done    = $user_id > 0 && true === ( $lift ? $service->unshadow_ban( $user_id, get_current_user_id() ) : $service->shadow_ban( $user_id, get_current_user_id() ) );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'   => 'buddynext-members',
					'action' => $done ? ( $lift ? 'shadow_ban_lifted' : 'shadow_banned' ) : 'shadow_ban_failed',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Render the Community Role section on the edit-member screen.
	 *
	 * Community role (member < moderator < admin) is a BuddyNext-level fact about
	 * the member, like Member Type and Membership, so it belongs beside them in
	 * the Account tab rather than as an inline control in the directory. It saves
	 * with the profile — one Save button for the whole screen.
	 *
	 * @param int $user_id Member being edited.
	 * @return void
	 */
	public function render_community_role_section( int $user_id ): void {
		if ( ! current_user_can( 'manage_options' ) || $user_id <= 0 ) {
			return;
		}

		$svc     = buddynext_service( 'roles' );
		$current = ( is_object( $svc ) && method_exists( $svc, 'get_role' ) )
			? (string) $svc->get_role( $user_id )
			: 'member';

		$choices = array(
			'member'    => __( 'Member', 'buddynext' ),
			'moderator' => __( 'Moderator', 'buddynext' ),
			'admin'     => __( 'Admin', 'buddynext' ),
		);
		?>
		<div class="bn-settings-section bn-community-role-section">
			<div class="bn-ss-header">
				<span class="bn-ss-title"><?php esc_html_e( 'Community role', 'buddynext' ); ?></span>
			</div>
			<div class="bn-ss-body">
				<div class="bn-field-row">
					<div class="bn-label"><label for="bn-community-role"><?php esc_html_e( 'Role', 'buddynext' ); ?></label></div>
					<div class="bn-control">
						<select id="bn-community-role" name="bn_community_role" class="bn-select">
							<?php foreach ( $choices as $bn_value => $bn_label ) : ?>
								<option value="<?php echo esc_attr( $bn_value ); ?>" <?php selected( $current, $bn_value ); ?>>
									<?php echo esc_html( $bn_label ); ?>
								</option>
							<?php endforeach; ?>
						</select>
						<span class="bn-field-hint">
							<?php esc_html_e( 'Controls moderation powers inside the community. Separate from the WordPress role above. Saved with the profile.', 'buddynext' ); ?>
							<?php if ( \BuddyNext\Media\MediaClient::available() ) : ?>
								<?php esc_html_e( 'Moderators can open any member\'s media, private included, so they can act on reports.', 'buddynext' ); ?>
							<?php endif; ?>
						</span>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Persist the community role from the profile submit.
	 *
	 * Nonce and capability were verified by handle_save_member_profile() before
	 * this action fired. Only this section's own key is read.
	 *
	 * @param int $user_id Member that was saved.
	 * @return void
	 */
	public function save_community_role( int $user_id ): void {
		if ( $user_id <= 0 || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by handle_save_member_profile() before this action fires.
		if ( ! isset( $_POST['bn_community_role'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- As above.
		$role = sanitize_key( wp_unslash( $_POST['bn_community_role'] ) );

		if ( ! in_array( $role, array( 'member', 'moderator', 'admin' ), true ) ) {
			return;
		}

		$svc = buddynext_service( 'roles' );

		if ( is_object( $svc ) && method_exists( $svc, 'set_role' ) ) {
			$svc->set_role( $user_id, $role );
		}
	}

	/**
	 * Print a community-role badge for the directory.
	 *
	 * @param string $role Community role slug.
	 * @return void
	 */
	private static function render_community_role_badge( string $role ): void {
		echo '<span class="bn-badge bn-badge-crole-' . esc_attr( $role ) . '">' . esc_html( self::community_role_label( $role ) ) . '</span>';
	}

	/**
	 * Display name of a community role; an unknown role reads as Member.
	 *
	 * @param string $role Community role slug: member, moderator or admin.
	 * @return string
	 */
	private static function community_role_label( string $role ): string {
		$labels = array(
			'admin'     => __( 'Admin', 'buddynext' ),
			'moderator' => __( 'Moderator', 'buddynext' ),
			'member'    => __( 'Member', 'buddynext' ),
		);

		return $labels[ $role ] ?? $labels['member'];
	}

	/**
	 * Handle admin_post_bn_set_community_role — set a member's BuddyNext community
	 * role (member | moderator | admin).
	 *
	 * Retained as the write path for the front-end Community Admin > Members
	 * control, which posts here. The wp-admin directory no longer does: assigning
	 * a community role moved to the member edit screen, where it saves with the
	 * profile alongside Member Type, Membership and Labels.
	 *
	 * @return void
	 */
	public function handle_set_community_role(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'buddynext' ), 403 );
		}

		check_admin_referer( 'bn_set_community_role' );

		$user_id = absint( wp_unslash( $_POST['user_id'] ?? 0 ) );
		$role    = sanitize_key( (string) wp_unslash( $_POST['community_role'] ?? '' ) );

		if ( $user_id > 0 && in_array( $role, array( 'member', 'moderator', 'admin' ), true ) ) {
			$roles = buddynext_service( 'roles' );
			if ( is_object( $roles ) && method_exists( $roles, 'set_role' ) ) {
				$roles->set_role( $user_id, $role );
			}
		}

		wp_safe_redirect( wp_get_referer() ?: admin_url( 'admin.php?page=buddynext-members' ) );
		exit;
	}

	/**
	 * Handle admin_post_bn_bulk_members — apply a bulk action to the selected
	 * member IDs (checkbox column). Reuses the same suspend/unsuspend service
	 * calls the single-row actions use; self and other admins are skipped.
	 *
	 * @return void
	 */
	public function handle_bulk(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'buddynext' ), 403 );
		}

		check_admin_referer( 'bn_bulk_members' );

		$bulk_action = isset( $_POST['bulk_action'] ) ? sanitize_key( wp_unslash( $_POST['bulk_action'] ) ) : '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each element is cast via array_map( 'absint' ) on the next line.
		$raw_ids = isset( $_POST['ids'] ) ? (array) wp_unslash( $_POST['ids'] ) : array();
		$ids     = array_values( array_unique( array_filter( array_map( 'absint', $raw_ids ) ) ) );

		$done = 0;
		// One reason for the whole batch, from the same modal a single suspend uses.
		$bn_bulk_suspend = 'suspend' === $bulk_action ? self::suspension_from_request() : array();
		if ( '' !== $bulk_action && ! empty( $ids ) ) {
			foreach ( $ids as $uid ) {
				// Never let a bulk action hit an administrator (yourself included).
				if ( user_can( $uid, 'manage_options' ) ) {
					continue;
				}
				if ( 'suspend' === $bulk_action ) {
					if ( is_wp_error( $bn_bulk_suspend ) ) {
						break;
					}
					if ( ! is_wp_error( $this->suspend_member( $uid, $bn_bulk_suspend['reason'], $bn_bulk_suspend['duration_days'], $bn_bulk_suspend['hide_posts'] ) ) ) {
						++$done;
					}
				} elseif ( 'unsuspend' === $bulk_action ) {
					if ( ! is_wp_error( $this->unsuspend_member( $uid ) ) ) {
						++$done;
					}
				}
			}
		}

		wp_safe_redirect(
			add_query_arg(
				is_wp_error( $bn_bulk_suspend )
					? array(
						'page'     => 'buddynext-members',
						'action'   => 'suspend_failed',
						'bn_error' => self::suspend_error_key( $bn_bulk_suspend ),
					)
					: array(
						'page'        => 'buddynext-members',
						'bulk_action' => $bulk_action,
						'bulk_done'   => $done,
					),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * The first reason this member edit cannot be saved, or '' when it can.
	 *
	 * Checks only; nothing is written here. Covers who may edit this member, the
	 * avatar and cover uploads, the email, display name, WordPress role and the
	 * handle. Profile fields are validated by ProfileService::save_profile(),
	 * which the handler runs before any other write.
	 *
	 * Authorization follows WordPress's own user screens. The handler gate is
	 * manage_options, which on a network a site administrator holds while core
	 * refuses them `edit_user` on other members. So the account fields core owns
	 * (email, display name, handle) need `edit_user` for this member, a role change
	 * needs `promote_user`, and a network super admin can only be edited by a super
	 * admin. Community data (profile fields, photos, type) stays a manage_options
	 * job. On a single site an administrator holds every one of these caps, so
	 * nothing changes there.
	 *
	 * @param int      $user_id Member being edited.
	 * @param \WP_User $wp_user That member.
	 * @return string An error code for the `bn_error` query arg, or ''.
	 */
	private function member_edit_error( int $user_id, \WP_User $wp_user ): string {
		if ( self::is_protected_super_admin( $user_id ) ) {
			return 'member_forbidden';
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- check_admin_referer() ran in the caller.
		$images = array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' );
		foreach ( array(
			'avatar' => 2,
			'cover'  => 5,
		) as $kind => $max_mb ) {
			$file = isset( $_FILES[ 'bn_' . $kind ] ) && is_array( $_FILES[ 'bn_' . $kind ] ) ? $_FILES[ 'bn_' . $kind ] : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- size and real type are checked, never stored.
			if ( empty( $file['name'] ) ) {
				continue;
			}
			if ( isset( $file['size'] ) && (int) $file['size'] > $max_mb * MB_IN_BYTES ) {
				return $kind . '_size';
			}
			// Judged on the file's bytes, never on $_FILES['type'], which the browser
			// sets. The same core check the front-end uploads use.
			$check = wp_check_filetype_and_ext( (string) ( $file['tmp_name'] ?? '' ), sanitize_file_name( (string) $file['name'] ) );
			if ( empty( $check['type'] ) || ! in_array( $check['type'], $images, true ) ) {
				return $kind . '_type';
			}
		}

		$can_edit_account = current_user_can( 'edit_user', $user_id );

		// Judged on what was typed: sanitize_email() turns a value with no "@" into '',
		// which read as "left blank" and reported a save that never happened.
		$raw_email = isset( $_POST['bn_user_email'] ) ? trim( (string) wp_unslash( $_POST['bn_user_email'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized on the next line.
		$new_email = sanitize_email( $raw_email );
		if ( '' !== $raw_email && $new_email !== $wp_user->user_email ) {
			if ( ! $can_edit_account ) {
				return 'account_forbidden';
			}
			if ( ! is_email( $new_email ) ) {
				return 'email_invalid';
			}
			$existing_owner = email_exists( $new_email );
			if ( false !== $existing_owner && (int) $existing_owner !== $user_id ) {
				return 'email_taken';
			}
		}

		$new_name = isset( $_POST['display_name'] ) ? sanitize_text_field( wp_unslash( $_POST['display_name'] ) ) : '';
		if ( '' !== $new_name && $new_name !== $wp_user->display_name && ! $can_edit_account ) {
			return 'account_forbidden';
		}

		$new_role = isset( $_POST['bn_user_role'] ) ? sanitize_key( wp_unslash( $_POST['bn_user_role'] ) ) : '';
		if ( '' !== $new_role ) {
			if ( ! in_array( $new_role, array_keys( wp_roles()->get_names() ), true ) ) {
				return 'role_invalid';
			}
			$current_role = (string) ( array_values( (array) $wp_user->roles )[0] ?? '' );
			if ( $new_role !== $current_role && ! current_user_can( 'promote_user', $user_id ) ) {
				return 'role_forbidden';
			}
		}

		// Only a changed handle is judged: a member already holding a word that is
		// reserved today keeps it through an unrelated edit.
		$new_slug = isset( $_POST['bn_profile_slug'] ) ? sanitize_title( wp_unslash( $_POST['bn_profile_slug'] ) ) : '';
		if ( '' !== $new_slug && (string) get_user_meta( $user_id, 'bn_profile_slug', true ) !== $new_slug ) {
			if ( ! $can_edit_account ) {
				return 'account_forbidden';
			}
			// Asked as an administrator: this screen may give a staff account a
			// reserved impersonation word (support, staff ...); route words stay
			// refused for everyone.
			$refusal = \BuddyNext\Core\PageRouter::slug_refusal( $new_slug, $user_id, true );
			if ( null !== $refusal ) {
				return 'handle_reserved' === $refusal->get_error_code() ? 'slug_reserved' : 'slug_taken';
			}
		} elseif ( self::slug_cleared( $user_id ) ) {
			// A cleared field means "back to the default handle": it must be free.
			if ( ! $can_edit_account ) {
				return 'account_forbidden';
			}
			$bn_default = \BuddyNext\Profile\Handle::default_for( $wp_user );
			if ( $bn_default !== $wp_user->user_nicename && ! \BuddyNext\Core\PageRouter::is_slug_available( $bn_default, $user_id, true ) ) {
				return 'slug_default_taken';
			}
		}

		// A password is taken exactly as typed (core does not sanitize it either).
		$new_pass = isset( $_POST['bn_new_password'] ) ? (string) wp_unslash( $_POST['bn_new_password'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a password is stored hashed, never echoed.
		if ( '' !== $new_pass ) {
			if ( ! $can_edit_account ) {
				return 'account_forbidden';
			}
			if ( strlen( $new_pass ) < \BuddyNext\Auth\AuthController::MIN_PASSWORD_LENGTH ) {
				return 'password_short';
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		return '';
	}

	/**
	 * Whether this member is a network super admin the current user may not edit.
	 *
	 * Core already refuses `edit_user` here, but `promote_user` and the community
	 * fields are not tied to the target, so the edit screen refuses the whole
	 * save rather than letting a site administrator reshape a super admin.
	 *
	 * @param int $user_id Member being edited.
	 * @return bool
	 */
	public static function is_protected_super_admin( int $user_id ): bool {
		return is_multisite() && is_super_admin( $user_id ) && ! is_super_admin();
	}

	/**
	 * Change the role shown in the Edit member Role box, and only that one.
	 *
	 * The box shows the member's first role and is always posted, so the save
	 * used to call set_role() on every edit: that removes ALL of a member's roles
	 * and leaves the posted one. A course instructor, a shop customer or an
	 * administrator with a second role lost it by an unrelated edit such as a
	 * display name fix (card 10393731049).
	 *
	 * Nothing happens when the posted role is the one already shown. When it
	 * differs, that one role is swapped and the others stay. An administrator's
	 * own role is not changed from here, as on WordPress's own profile screen:
	 * one stray click must not lock the owner out of their site.
	 *
	 * @param int    $user_id  Member being edited.
	 * @param string $new_role Role posted from the Role box.
	 * @return void
	 */
	public static function swap_primary_role( int $user_id, string $new_role ): void {
		$user    = new \WP_User( $user_id );
		$current = (string) ( array_values( (array) $user->roles )[0] ?? '' );

		if ( '' === $new_role || $new_role === $current || get_current_user_id() === $user_id ) {
			return;
		}

		if ( '' !== $current ) {
			$user->remove_role( $current );
		}
		$user->add_role( $new_role );
	}

	/**
	 * Handle admin_post_bn_save_member_profile form submission.
	 *
	 * @return void
	 */
	public function handle_save_member_profile(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'buddynext' ), 403 );
		}

		check_admin_referer( 'bn_save_member_profile' );

		$user_id = absint( wp_unslash( $_POST['user_id'] ?? 0 ) );
		$wp_user = $user_id > 0 ? get_userdata( $user_id ) : false;

		if ( $user_id <= 0 || ! $wp_user ) {
			wp_safe_redirect(
				add_query_arg(
					array(
						'page' => 'buddynext-members',
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		}

		$redirect_url = self::edit_member_url( $user_id );

		// Every check runs before anything is written, so a refused edit really
		// does leave the member as they were. The checks used to sit in front of
		// each write: a profile field that failed validation, checked last, came
		// back as "nothing was saved" after the name, email, role and handle had
		// already been changed.
		$edit_error = $this->member_edit_error( $user_id, $wp_user );
		if ( '' !== $edit_error ) {
			wp_safe_redirect( add_query_arg( 'bn_error', $edit_error, $redirect_url ) );
			exit;
		}

		// Profile fields go first of the writes: save_profile() validates the
		// whole set and writes all of it or none of it.
		$profile_data = self::collect_profile_data( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer() ran at the top of this handler.

		if ( ! empty( $profile_data ) ) {
			$bn_profiles    = buddynext_service( 'profiles' );
			$bn_save_result = $bn_profiles->save_profile( $user_id, $profile_data );

			// save_profile() can REJECT the whole write — a field that fails
			// sanitisation or validation, a required field submitted empty, or the
			// moderation safeguard. Its return was DISCARDED here and the redirect
			// below reported success unconditionally, so the editor showed
			// "Profile updated successfully." while nothing had been written.
			//
			// That is worse than a silent failure. save_profile() is atomic on
			// purpose (deliberate, and documented at length there: a partial write
			// leaves the admin re-editing from a state that no longer matches the
			// database), so a rejection means the ENTIRE edit was dropped. The admin
			// was told the opposite, closed the screen, and the change was gone.
			//
			// Atomicity is not the bug and must not be traded away to fix this. The
			// bug is that the caller never asked.
			if ( is_wp_error( $bn_save_result ) ) {
				// Field-attributed messages so the notice can say WHICH field, using
				// the same mapping the REST editor paints inline — including the
				// safeguard's per-value re-check, which is the only way an
				// unattributed moderation rejection gets a field name.
				$bn_field_errors = $bn_profiles->map_save_error_to_fields( $bn_save_result, $profile_data, $user_id );

				set_transient(
					\BuddyNext\Admin\Members\MemberEditForm::save_error_transient_key( get_current_user_id(), $user_id ),
					array(
						'message' => (string) $bn_save_result->get_error_message(),
						'fields'  => $bn_field_errors,
					),
					\BuddyNext\Admin\Members\MemberEditForm::SAVE_ERROR_TTL
				);

				wp_safe_redirect( add_query_arg( 'bn_error', 'profile_invalid', $redirect_url ) );
				exit;
			}
		}

		// A photo the image editor cannot process (or a handle lost to a race) is
		// reported, not dropped: the rest of the edit still saves, and the notice
		// says what did not.
		$partial_error = '';

		// Handle avatar removal.
		if ( ! empty( $_POST['bn_remove_avatar'] ) ) {
			delete_user_meta( $user_id, 'bn_avatar' );
			// Drop the stored image variations too — usermeta alone orphans the
			// uploads/bn-avatars/{user_id}/ files on disk.
			( new \BuddyNext\Media\ImageStorageService() )->delete( 'avatar', 'user', (int) $user_id );
			buddynext_service( 'profiles' )->invalidate_profile_cache( (int) $user_id );
		}

		// Handle avatar upload.
		if ( ! empty( $_FILES['bn_avatar']['name'] ) ) {
			if ( ! function_exists( 'wp_handle_upload' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}

			// Organized, per-owner WebP storage (uploads/bn-avatars/{id}/) — same
			// path the front-end avatar upload uses; no attachments, no orphans.
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
			$avatar_tmp = isset( $_FILES['bn_avatar']['tmp_name'] ) ? (string) $_FILES['bn_avatar']['tmp_name'] : '';
			$uploaded   = ( new \BuddyNext\Media\ImageStorageService() )->store( $avatar_tmp, 'avatar', 'user', (int) $user_id );

			if ( is_wp_error( $uploaded ) ) {
				$partial_error = 'avatar_failed';
			} else {
				update_user_meta( $user_id, 'bn_avatar', esc_url_raw( $uploaded ) );
				buddynext_service( 'profiles' )->invalidate_profile_cache( (int) $user_id );
			}
		}

		// Handle cover photo removal.
		if ( ! empty( $_POST['bn_remove_cover'] ) ) {
			( new \BuddyNext\Profile\AvatarService() )->delete_cover( (int) $user_id );
			delete_user_meta( $user_id, 'buddynext_cover_focal' );
			( new \BuddyNext\Media\ImageStorageService() )->delete( 'cover', 'user', (int) $user_id );
		}

		// Handle cover photo upload.
		if ( ! empty( $_FILES['bn_cover']['name'] ) ) {
			// Organized, per-owner WebP storage (uploads/bn-covers/{id}/).
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
			$cover_tmp      = isset( $_FILES['bn_cover']['tmp_name'] ) ? (string) $_FILES['bn_cover']['tmp_name'] : '';
			$cover_uploaded = ( new \BuddyNext\Media\ImageStorageService() )->store( $cover_tmp, 'cover', 'user', (int) $user_id );

			if ( is_wp_error( $cover_uploaded ) ) {
				$partial_error = 'cover_failed';
			} else {
				( new \BuddyNext\Profile\AvatarService() )->save_cover_url( (int) $user_id, (string) $cover_uploaded );
			}
		}

		// Handle display name update (checked in member_edit_error() above).
		if ( isset( $_POST['display_name'] ) && '' !== $_POST['display_name'] ) {
			wp_update_user(
				array(
					'ID'           => $user_id,
					'display_name' => sanitize_text_field( wp_unslash( $_POST['display_name'] ) ),
				)
			);
		}

		// Handle email update (checked in member_edit_error() above).
		if ( isset( $_POST['bn_user_email'] ) && '' !== $_POST['bn_user_email'] ) {
			$new_email = sanitize_email( wp_unslash( $_POST['bn_user_email'] ) );
			if ( '' !== $new_email && $new_email !== $wp_user->user_email ) {
				wp_update_user(
					array(
						'ID'         => $user_id,
						'user_email' => $new_email,
					)
				);
			}
		}

		// Handle a new password (checked in member_edit_error() above). wp_update_user()
		// hashes it and sends the member core's "your password was changed" email.
		$bn_new_pass = isset( $_POST['bn_new_password'] ) ? (string) wp_unslash( $_POST['bn_new_password'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a password is stored hashed, never echoed.
		if ( '' !== $bn_new_pass ) {
			wp_update_user(
				array(
					'ID'        => $user_id,
					'user_pass' => $bn_new_pass,
				)
			);
		}

		// Handle role update (checked in member_edit_error() above).
		if ( isset( $_POST['bn_user_role'] ) && '' !== $_POST['bn_user_role'] ) {
			self::swap_primary_role( $user_id, sanitize_key( wp_unslash( $_POST['bn_user_role'] ) ) );
		}

		// Handle profile slug update. A cleared field returns the member to the
		// default handle (their username); it used to be ignored, so a custom slug
		// could never be removed.
		if ( self::slug_cleared( $user_id ) ) {
			if ( is_wp_error( \BuddyNext\Profile\Handle::reset( $user_id ) ) ) {
				$partial_error = 'slug_default_taken';
			}
		} elseif ( isset( $_POST['bn_profile_slug'] ) && '' !== $_POST['bn_profile_slug'] ) {
			$new_slug = sanitize_title( wp_unslash( $_POST['bn_profile_slug'] ) );
			if ( '' !== $new_slug && (string) get_user_meta( $user_id, 'bn_profile_slug', true ) !== $new_slug ) {
				// Availability checked in member_edit_error() above; a lost race still reports.
				if ( is_wp_error( \BuddyNext\Profile\Handle::set( $user_id, $new_slug, true ) ) ) {
					$partial_error = 'slug_taken';
				}
			}
		}

		/**
		 * Fires after BuddyNext has finished saving a member's profile from the admin.
		 * Use this to save additional custom field values.
		 *
		 * Receives the sanitized BuddyNext profile fields (the same map persisted
		 * via ProfileService::save_profile), NOT the raw $_POST — listeners get the
		 * data they need without unrelated/core/third-party POST fields leaking to
		 * every hooked callback (least privilege).
		 *
		 * @param int      $user_id      User ID that was saved.
		 * @param \WP_User $wp_user      WP_User object.
		 * @param array    $profile_data Sanitized BuddyNext profile field map.
		 */
		do_action( 'buddynext_admin_member_profile_saved', $user_id, $wp_user, $profile_data );

		$done = array( 'saved' => '1' );
		if ( '' !== $partial_error ) {
			$done['bn_error'] = $partial_error;
		}

		wp_safe_redirect( add_query_arg( $done, $redirect_url ) );
		exit;
	}

	/**
	 * What a control of this type submits when the admin has chosen nothing.
	 *
	 * Most controls post a key whenever they are on screen, so "the key is missing"
	 * safely means "not on this form". Three do not, and for those, missing is a
	 * real answer the admin gave:
	 *
	 *   boolean               an unticked checkbox posts nothing
	 *   radio                 a group with no option chosen posts nothing
	 *   the multiselect family  a checkbox group with nothing ticked posts nothing
	 *
	 * `save_profile()` walks only the keys it is handed, so without this the stored
	 * value simply survives: the admin unticks, the screen says "Profile updated
	 * successfully", and the value comes back set. Clearing any of these three from
	 * the backend would be impossible.
	 *
	 * The values returned here are exactly what the member-facing editor sends for
	 * the same controls - see `assignControlValue()` in
	 * `assets/js/profile/store.js`, which seeds `''` for a checkbox or radio and an
	 * empty array for a group rather than omitting the key. Both surfaces edit the
	 * same data, so both must be able to empty it the same way.
	 *
	 * @since 1.1.6
	 *
	 * @param string $type Field type slug.
	 * @return string|array<int, string>|null The empty submission, or null when
	 *                                        absence means "not on this form".
	 */
	private static function empty_submission( string $type ) {
		if ( \BuddyNext\Profile\FieldType::is_multiselect_family( $type ) ) {
			return array();
		}

		if ( 'boolean' === $type || 'radio' === $type ) {
			return '';
		}

		return null;
	}

	/**
	 * Map a submitted member-edit form to the payload save_profile() expects.
	 *
	 * Split out of {@see self::handle_save_member_profile()} so the mapping can be
	 * asserted directly. The handler around it redirects and exits, which makes the
	 * one part worth testing the one part a test could not reach - and the rule it
	 * enforces below is exactly the kind that regresses silently.
	 *
	 * Only keys the profile schema knows are read, so the form cannot be used to
	 * mass-assign anything else.
	 *
	 * ## Absent is not the same as unchanged
	 *
	 * An unchecked checkbox posts NOTHING - that is HTML, not a bug. But
	 * `save_profile()` walks only the keys it is handed, so a boolean left out of
	 * the payload keeps whatever was stored. Read literally, "absent" would mean an
	 * admin can tick a box from this screen and never untick it: the save reports
	 * success and the row comes back ticked.
	 *
	 * So a boolean the schema declares is written as an empty string when the form
	 * did not post it. That is the same value the member-facing editor sends for
	 * the same control - see `assignControlValue()` in
	 * `assets/js/profile/store.js`, which resolves an unchecked box to `''` rather
	 * than omitting it.
	 *
	 * Scoped to `boolean` deliberately. Every other control posts a key whenever it
	 * is rendered, so widening this would start clearing fields that were merely
	 * left alone.
	 *
	 * @since 1.1.6
	 *
	 * @param array<string, mixed> $post Raw submitted form data (usually `$_POST`).
	 * @return array<string, mixed> Payload for ProfileService::save_profile().
	 */
	private static function collect_profile_data( array $post ): array {
		$profile_data = array();

		// Build a whitelist of known field keys to avoid mass-assignment.
		$known_groups = buddynext_service( 'profiles' )->get_fields();

		foreach ( $known_groups as $group ) {
			$group_key = $group['group_key'];

			if ( 'repeater' === $group['type'] ) {
				// Repeater entries arrive as group_key[n][field_key].
				if ( isset( $post[ $group_key ] ) && is_array( $post[ $group_key ] ) ) {
					$entries      = array();
					$raw_repeater = wp_unslash( $post[ $group_key ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
					foreach ( (array) $raw_repeater as $entry_idx => $entry_data ) {
						if ( ! is_array( $entry_data ) ) {
							continue;
						}
						$sanitized_entry = array();
						foreach ( $group['fields'] as $field_def ) {
							$fk = $field_def['field_key'];
							if ( isset( $entry_data[ $fk ] ) ) {
								$sanitized_entry[ $fk ] = sanitize_textarea_field( (string) $entry_data[ $fk ] );
								continue;
							}

							$empty = self::empty_submission( (string) ( $field_def['type'] ?? '' ) );
							if ( null !== $empty ) {
								$sanitized_entry[ $fk ] = $empty;
							}
						}
						if ( ! empty( $sanitized_entry ) ) {
							$entries[ (int) $entry_idx ] = $sanitized_entry;
						}
					}
					if ( ! empty( $entries ) ) {
						$profile_data[ $group_key ] = $entries;
					}
				}
				continue;
			}

			// Flat group — fields keyed directly by field_key.
			foreach ( $group['fields'] as $field_def ) {
				$fk = $field_def['field_key'];
				if ( isset( $post[ $fk ] ) ) {
					// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized immediately below
					$raw_val = wp_unslash( $post[ $fk ] );
					if ( is_array( $raw_val ) ) {
						$profile_data[ $fk ] = array_map( 'sanitize_text_field', $raw_val );
					} else {
						$profile_data[ $fk ] = sanitize_textarea_field( (string) $raw_val );
					}
					continue;
				}

				// See the repeater branch above.
				$empty = self::empty_submission( (string) ( $field_def['type'] ?? '' ) );
				if ( null !== $empty ) {
					$profile_data[ $fk ] = $empty;
				}
			}
		}

		return $profile_data;
	}

	// ── AdminPageBase interface ────────────────────────────────────────────────

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	protected function get_title(): string {
		return __( 'Members', 'buddynext' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	protected function get_subtitle(): string {
		return __( 'Manage your community members', 'buddynext' );
	}

	/**
	 * Suppress the base subtitle paragraph.
	 *
	 * AdminHub now renders the subtitle and the Export CSV action in its
	 * standardized sub-header bar (declared via register_tab). Printing the
	 * base subtitle here too would duplicate it, so this is intentionally empty.
	 *
	 * @return void
	 */
	protected function render_page_header(): void {
		// Subtitle is owned by AdminHub's sub-header bar — see register().
	}

	/**
	 * Build the Export CSV form for AdminHub's sub-header action slot.
	 *
	 * Returns trusted, fully-escaped HTML printed verbatim by AdminHub per the
	 * Header API contract — every dynamic value is escaped here.
	 *
	 * @return string
	 */
	private function build_export_action(): string {
		ob_start();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="bn_export_members">
			<?php wp_nonce_field( 'bn_export_members' ); ?>
			<?php
			// The export follows what the owner is looking at: the same search, role, member type and Active or Suspended tab.
			// phpcs:disable WordPress.Security.NonceVerification.Recommended
			foreach ( array( 's', 'role', 'member_type', 'status' ) as $bn_key ) :
				$bn_val = sanitize_text_field( wp_unslash( $_GET[ $bn_key ] ?? '' ) );
				if ( '' !== $bn_val ) :
					?>
					<input type="hidden" name="<?php echo esc_attr( $bn_key ); ?>" value="<?php echo esc_attr( $bn_val ); ?>">
					<?php
				endif;
			endforeach;
			// phpcs:enable WordPress.Security.NonceVerification.Recommended
			?>
			<button type="submit" class="bn-btn" data-variant="secondary" data-size="sm">
				<?php esc_html_e( 'Export CSV', 'buddynext' ); ?>
			</button>
		</form>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Render the members page with tab routing.
	 *
	 * Routes to the member edit view when ?view=edit-member, otherwise
	 * renders the Members or Profile Fields tab.
	 *
	 * @return void
	 */
	protected function render_content(): void {
		$base_url = admin_url( 'admin.php?page=buddynext-members' );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$active_tab = sanitize_key( wp_unslash( $_GET['tab'] ?? 'members' ) );
		if ( ! in_array( $active_tab, self::SUBTABS, true ) ) {
			$active_tab = 'members';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$view = sanitize_key( wp_unslash( $_GET['view'] ?? '' ) );

		if ( 'edit-member' === $view ) {
			( new \BuddyNext\Admin\Members\MemberEditForm() )->render_edit_member_view();
			return;
		}

		$bn_tabs = array(
			'members'         => __( 'Members', 'buddynext' ),
			'profile-fields'  => __( 'Profile Fields', 'buddynext' ),
			'avatar-settings' => __( 'Avatar & cover', 'buddynext' ),
			'member-types'    => __( 'Member Types', 'buddynext' ),
			'invites'         => __( 'Invites', 'buddynext' ),
		);
		if ( \BuddyNext\Admin\Members\ApprovalManager::queue_is_needed() ) {
			$bn_tabs['pending'] = __( 'Pending', 'buddynext' );
		}

		\BuddyNext\Admin\Members\ApprovalManager::render_stranded_notice();

		$this->render_tab_bar( $bn_tabs, $active_tab, $base_url );
		$this->open_tab_panel( $active_tab );

		if ( 'profile-fields' === $active_tab ) {
			( new \BuddyNext\Admin\Members\ProfileFieldsManager() )->render_profile_fields_tab();
		} elseif ( 'avatar-settings' === $active_tab ) {
			( new \BuddyNext\Admin\Members\AvatarSettings() )->render_avatar_settings_tab();
		} elseif ( 'member-types' === $active_tab ) {
			( new \BuddyNext\Admin\Members\MemberTypesManager() )->render_member_types_tab();
		} elseif ( 'invites' === $active_tab ) {
			( new \BuddyNext\Admin\Members\InviteManager() )->render_invites_tab();
		} elseif ( 'pending' === $active_tab ) {
			( new \BuddyNext\Admin\Members\ApprovalManager() )->render_pending_tab();
		} else {
			$this->render_members_tab();
		}

		$this->close_tab_panel();
	}

	// ── Tab renderers ──────────────────────────────────────────────────────────

	/**
	 * Render the Members tab: stats, search/filter, member table, pagination.
	 *
	 * @return void
	 */
	/**
	 * Warn the owner when members exist that nobody can mention.
	 *
	 * A `user_nicename` holding characters the mention parsers stop at — an email
	 * address, typically, written straight into the column by a migration — makes
	 * that member silently unmentionable. Their profile still loads, so nothing
	 * looks broken; the fault only surfaces when somebody reports that a member
	 * "does not come up". This is the only place the owner can find out without
	 * being told.
	 *
	 * Counted with one COUNT(*), and cached: the condition changes only when users
	 * are imported, so re-scanning on every render would tax a large roster for an
	 * answer that is almost always zero. SQL narrows to candidates and PHP decides,
	 * because a MySQL character range answers to collation while the parsers run
	 * PCRE — the two can disagree, and PCRE is the one that matters.
	 *
	 * @return void
	 */
	private function render_unmentionable_handles_notice(): void {
		$count = ( new \BuddyNext\Profile\HandleRepair() )->count_unsafe();

		if ( $count < 1 ) {
			// A just-completed repair leaves a one-request success flag.
			$this->maybe_render_repair_result();
			return;
		}

		$title = sprintf(
			/* translators: %d: number of members. */
			_n(
				'%d member cannot be mentioned',
				'%d members cannot be mentioned',
				$count,
				'buddynext'
			),
			$count
		);

		$repair_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=' . self::ACTION_REPAIR_HANDLES ),
			self::ACTION_REPAIR_HANDLES
		);
		?>
		<div class="bn-alert">
			<span class="bn-alert__icon" aria-hidden="true"><?php buddynext_icon( 'alert-triangle' ); ?></span>
			<div class="bn-alert__body">
				<p class="bn-alert__title"><?php echo esc_html( $title ); ?></p>
				<p class="bn-alert__text">
					<?php esc_html_e( 'Their profile address contains characters that mentions do not support, usually from an import. Repairing normalises it to a mentionable form. The affected members\' profile addresses will change.', 'buddynext' ); ?>
				</p>
			</div>
			<span class="bn-alert__action">
				<a class="bn-btn" data-variant="primary" href="<?php echo esc_url( $repair_url ); ?>">
					<?php esc_html_e( 'Repair handles', 'buddynext' ); ?>
				</a>
			</span>
		</div>
		<?php
	}

	/**
	 * Show the outcome of a just-completed repair, once.
	 *
	 * The handler stashes a short-lived flag and redirects here, so the owner sees
	 * "repaired N" on the screen they clicked from rather than a silent reload.
	 *
	 * @return void
	 */
	private function maybe_render_repair_result(): void {
		$result = get_transient( 'bn_handle_repair_result_' . get_current_user_id() );
		if ( false === $result || ! is_array( $result ) ) {
			return;
		}

		delete_transient( 'bn_handle_repair_result_' . get_current_user_id() );

		$repaired = (int) ( $result['repaired'] ?? 0 );
		$skipped  = (int) ( $result['skipped'] ?? 0 );

		if ( $repaired < 1 && $skipped < 1 ) {
			return;
		}

		$msg = sprintf(
			/* translators: %d: number of members repaired. */
			_n( 'Repaired %d member handle.', 'Repaired %d member handles.', $repaired, 'buddynext' ),
			$repaired
		);

		if ( $skipped > 0 ) {
			$msg .= ' ' . sprintf(
				/* translators: %d: number of members skipped. */
				_n(
					'%d could not be repaired automatically and needs a handle set by hand.',
					'%d could not be repaired automatically and need handles set by hand.',
					$skipped,
					'buddynext'
				),
				$skipped
			);
		}

		printf(
			'<div class="bn-notice %s">%s</div>',
			esc_attr( $skipped > 0 ? 'bn-notice-error' : 'bn-notice-success' ),
			esc_html( $msg )
		);
	}

	/**
	 * Handle the one-click "repair unmentionable handles" button.
	 *
	 * Shares HandleRepair with the WP-CLI command, so the button and
	 * `wp buddynext handles repair` do exactly the same thing — this is the
	 * owner-facing door for site owners who do not have shell access, which is
	 * most of them.
	 *
	 * @return void
	 */
	public function handle_repair_handles(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'buddynext' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::ACTION_REPAIR_HANDLES );

		$result = ( new \BuddyNext\Profile\HandleRepair() )->repair_all();

		set_transient(
			'bn_handle_repair_result_' . get_current_user_id(),
			array(
				'repaired' => (int) $result['repaired'],
				'skipped'  => (int) $result['skipped'],
			),
			MINUTE_IN_SECONDS
		);

		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=buddynext-members' ) );
		exit;
	}

	/**
	 * The members roster tab.
	 *
	 * @return void
	 */
	private function render_members_tab(): void {
		$this->render_unmentionable_handles_notice();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page = max( 1, absint( wp_unslash( $_GET['paged'] ?? 1 ) ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status = sanitize_key( wp_unslash( $_GET['status'] ?? 'all' ) );
		if ( ! in_array( $status, array( 'all', 'active', 'suspended', 'shadow_banned' ), true ) ) {
			$status = 'all';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$role_filter = sanitize_key( wp_unslash( $_GET['role'] ?? '' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$type_filter = sanitize_key( wp_unslash( $_GET['member_type'] ?? '' ) );

		// Sort: default newest-joined; ?orderby=display_name lists the roster
		// alphabetically (C5 — sortability parity with Spaces:Directory), and
		// ?orderby=last_active ranks by presence. The first two are ordered
		// natively by WP_User_Query; last_active is served by the bn_presence
		// join in list_members(), which is why it is safe to admit here.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$bn_orderby = sanitize_key( wp_unslash( $_GET['orderby'] ?? 'registered' ) );
		if ( ! in_array( $bn_orderby, array( 'registered', 'display_name', 'last_active' ), true ) ) {
			$bn_orderby = 'registered';
		}

		// Direction, for the columns that support both. Descending is the
		// meaningful default everywhere here: newest joined, and most recently
		// active. Ascending on last_active is a real admin need rather than a
		// mirror-image curiosity - it surfaces dormant and never-seen accounts
		// first, which is how an owner finds them.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$bn_order = strtoupper( sanitize_key( wp_unslash( $_GET['order'] ?? 'DESC' ) ) );
		$bn_order = 'ASC' === $bn_order ? 'ASC' : 'DESC';

		// The Sort menu in the filter bar sends both parts as one value, so it works on a
		// narrow screen where the Joined and Last active column headings are hidden. It
		// wins over the heading links, which clear it when used.
		$bn_sorts = array(
			'registered' => array( 'registered', 'DESC' ),
			'name'       => array( 'display_name', 'ASC' ),
			'active'     => array( 'last_active', 'DESC' ),
			'dormant'    => array( 'last_active', 'ASC' ),
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$bn_sort_key = sanitize_key( wp_unslash( $_GET['sort'] ?? '' ) );
		if ( isset( $bn_sorts[ $bn_sort_key ] ) ) {
			list( $bn_orderby, $bn_order ) = $bn_sorts[ $bn_sort_key ];
		}
		if ( 'display_name' === $bn_orderby ) {
			$bn_sort_now = 'name';
		} elseif ( 'last_active' === $bn_orderby ) {
			$bn_sort_now = 'ASC' === $bn_order ? 'dormant' : 'active';
		} else {
			$bn_sort_now = 'registered';
		}

		$data    = $this->list_members(
			array(
				'page'        => $page,
				'search'      => $search,
				'status'      => $status,
				'role'        => $role_filter,
				'member_type' => $type_filter,
				'orderby'     => $bn_orderby,
				// A-Z reads ascending; last_active honours the toggle so an owner
				// can flip to dormant-first; joined stays newest-first.
				'order'       => 'display_name' === $bn_orderby ? 'ASC' : ( 'last_active' === $bn_orderby ? $bn_order : 'DESC' ),
			)
		);
		$total   = $data['total'];
		$members = $data['members'];
		$pages   = $data['pages'];

		// KPI header counts, cached together (see header_stats). Active = seen in
		// the last 30 days (bn_presence, the same source as the roster's Last
		// Active column). The old Total-minus-suspended math read 1,530/1,530
		// forever on a healthy site - a stat that never moves tells the owner
		// nothing.
		$stats           = $this->header_stats();
		$active_count    = $stats['active'];
		$suspended_count = $stats['suspended'];

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$action = sanitize_key( wp_unslash( $_GET['action'] ?? '' ) );
		if ( 'suspended' === $action ) {
			AdminPageBase::render_notice( __( 'Member suspended.', 'buddynext' ), 'success', false, array( 'data-bn-clear-param' => 'action' ) );
		} elseif ( 'unsuspended' === $action ) {
			AdminPageBase::render_notice( __( 'Member unsuspended.', 'buddynext' ), 'success', false, array( 'data-bn-clear-param' => 'action' ) );
		} elseif ( 'unsuspend_failed' === $action ) {
			AdminPageBase::render_notice( __( 'The member was not unsuspended: they are not currently suspended, or you do not have permission.', 'buddynext' ), 'error', false, array( 'data-bn-clear-param' => 'action' ) );
		} elseif ( 'shadow_banned' === $action ) {
			AdminPageBase::render_notice( __( 'Member shadow-banned. They are not told.', 'buddynext' ), 'success', false, array( 'data-bn-clear-param' => 'action' ) );
		} elseif ( 'shadow_ban_lifted' === $action ) {
			AdminPageBase::render_notice( __( 'Shadow ban lifted.', 'buddynext' ), 'success', false, array( 'data-bn-clear-param' => 'action' ) );
		} elseif ( 'shadow_ban_failed' === $action ) {
			AdminPageBase::render_notice( __( 'The shadow ban was not changed: this member has more authority than you, or you do not have permission.', 'buddynext' ), 'error', false, array( 'data-bn-clear-param' => 'action' ) );
		} elseif ( 'suspend_failed' === $action ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice flag.
			$bn_err = sanitize_key( wp_unslash( $_GET['bn_error'] ?? '' ) );
			AdminPageBase::render_notice( self::suspend_error_message( $bn_err ), 'error', false, array( 'data-bn-clear-param' => 'action bn_error' ) );
		}

		// Bulk-action result. handle_bulk() redirects with bulk_action + bulk_done;
		// previously neither was read, so a bulk op (including one that updated
		// nothing because every target was an admin/self) gave no feedback at all.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$bulk_action_done = sanitize_key( wp_unslash( $_GET['bulk_action'] ?? '' ) );
		if ( '' !== $bulk_action_done && isset( $_GET['bulk_done'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display of a post-redirect notice flag; the state-changing bulk action in handle_bulk() verifies its own nonce.
			$bulk_done = absint( wp_unslash( $_GET['bulk_done'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( $bulk_done > 0 ) {
				$bulk_msg = 'suspend' === $bulk_action_done
					/* translators: %d: number of members. */
					? sprintf( _n( '%d member suspended.', '%d members suspended.', $bulk_done, 'buddynext' ), $bulk_done )
					/* translators: %d: number of members. */
					: sprintf( _n( '%d member unsuspended.', '%d members unsuspended.', $bulk_done, 'buddynext' ), $bulk_done );
				AdminPageBase::render_notice( (string) $bulk_msg, 'success', false, array( 'data-bn-clear-param' => 'bulk_action bulk_done' ) );
			} else {
				AdminPageBase::render_notice( __( 'No members were updated. Administrators, your own account and members already in that state are skipped from bulk actions.', 'buddynext' ), 'warning', false, array( 'data-bn-clear-param' => 'bulk_action bulk_done' ) );
			}
		}

		// Build status-filter chip URLs. Counts live in the KPI cards above, so
		// the chips carry labels only — no duplicated numbers.
		$base      = admin_url( 'admin.php?page=buddynext-members' );
		$s_all     = '' !== $search ? add_query_arg( 's', rawurlencode( $search ), $base ) : $base;
		$s_role    = '' !== $role_filter ? add_query_arg( 'role', $role_filter, $s_all ) : $s_all;
		$s_role    = '' !== $type_filter ? add_query_arg( 'member_type', $type_filter, $s_role ) : $s_role;
		$tab_links = array(
			'all'           => array(
				'url'   => $s_role,
				'label' => __( 'All', 'buddynext' ),
			),
			'active'        => array(
				'url'   => add_query_arg( 'status', 'active', $s_role ),
				'label' => __( 'Active', 'buddynext' ),
			),
			'suspended'     => array(
				'url'   => add_query_arg( 'status', 'suspended', $s_role ),
				'label' => __( 'Suspended', 'buddynext' ),
			),
			'shadow_banned' => array(
				'url'   => add_query_arg( 'status', 'shadow_banned', $s_role ),
				'label' => __( 'Shadow-banned', 'buddynext' ),
			),
		);
		?>
		<div class="bn-stat-grid">
			<div class="bn-stat">
				<div class="bn-stat__label"><?php esc_html_e( 'Total members', 'buddynext' ); ?></div>
				<div class="bn-stat__value"><?php echo esc_html( number_format_i18n( $stats['total'] ) ); ?></div>
			</div>
			<div class="bn-stat">
				<div class="bn-stat__label"><?php esc_html_e( 'Active (30 days)', 'buddynext' ); ?></div>
				<div class="bn-stat__value"><?php echo esc_html( number_format_i18n( $active_count ) ); ?></div>
			</div>
			<div class="bn-stat">
				<div class="bn-stat__label"><?php esc_html_e( 'New this week', 'buddynext' ); ?></div>
				<div class="bn-stat__value"><?php echo esc_html( number_format_i18n( $stats['new_week'] ) ); ?></div>
			</div>
			<div class="bn-stat">
				<div class="bn-stat__label"><?php esc_html_e( 'Suspended', 'buddynext' ); ?></div>
				<div class="bn-stat__value"><?php echo esc_html( number_format_i18n( $suspended_count ) ); ?></div>
			</div>
		</div>

		<div class="bn-segment bn-members-segment" role="group" aria-label="<?php esc_attr_e( 'Filter members by status', 'buddynext' ); ?>">
			<?php foreach ( $tab_links as $key => $link ) : ?>
				<?php $is_active = ( $status === $key ); ?>
				<a href="<?php echo esc_url( $link['url'] ); ?>"
					class="bn-segment__item<?php echo $is_active ? ' is-active' : ''; ?>"
					<?php echo $is_active ? 'aria-current="true"' : ''; ?>>
					<?php echo esc_html( $link['label'] ); ?>
				</a>
			<?php endforeach; ?>
		</div>

		<?php // No card title: the page heading and the tab already say "Members". ?>
		<div class="bn-settings-section bn-members-table-wrap">
			<div class="bn-ss-body">
			<?php
			// One toolbar row: the search/filter form and the bulk-action form are
			// SIBLINGS in a single flex container. They used to live in different
			// parts of the DOM (the bulk form even sat inside the table's scroll
			// container), so they stacked as two misaligned rows with independent
			// sizing and the bulk bar scrolled sideways with the table.
			?>
			<div class="bn-members-toolbar">
				<form method="get"
					action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>"
					class="bn-members-filter bn-admin-hub__form-bare"
					role="search">
					<input type="hidden" name="page" value="buddynext-members">
					<?php if ( 'all' !== $status ) : ?>
						<input type="hidden" name="status" value="<?php echo esc_attr( $status ); ?>">
					<?php endif; ?>
					<label for="bn-members-search" class="screen-reader-text"><?php esc_html_e( 'Search members', 'buddynext' ); ?></label>
					<input type="search"
						id="bn-members-search"
						name="s"
						class="bn-input"
						placeholder="<?php esc_attr_e( 'Search members…', 'buddynext' ); ?>"
						title="<?php esc_attr_e( 'Search by name, email or username', 'buddynext' ); ?>"
						value="<?php echo esc_attr( $search ); ?>">
					<label for="bn-members-role" class="screen-reader-text"><?php esc_html_e( 'Filter by role', 'buddynext' ); ?></label>
					<select id="bn-members-role" name="role" class="bn-select">
						<option value=""><?php esc_html_e( 'All roles', 'buddynext' ); ?></option>
						<?php foreach ( wp_roles()->get_names() as $rk => $rl ) : ?>
							<option value="<?php echo esc_attr( $rk ); ?>" <?php selected( $role_filter, $rk ); ?>>
								<?php echo esc_html( translate_user_role( $rl ) ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<?php $bn_types = buddynext_service( 'member_types' )->get_all(); ?>
					<?php if ( array() !== $bn_types ) : ?>
						<label for="bn-members-type" class="screen-reader-text"><?php esc_html_e( 'Filter by member type', 'buddynext' ); ?></label>
						<select id="bn-members-type" name="member_type" class="bn-select">
							<option value=""><?php esc_html_e( 'All types', 'buddynext' ); ?></option>
							<?php foreach ( $bn_types as $bn_type ) : ?>
								<option value="<?php echo esc_attr( (string) $bn_type['slug'] ); ?>" <?php selected( $type_filter, (string) $bn_type['slug'] ); ?>>
									<?php echo esc_html( (string) $bn_type['name'] ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					<?php endif; ?>
					<label for="bn-members-sort" class="screen-reader-text"><?php esc_html_e( 'Sort members', 'buddynext' ); ?></label>
					<select id="bn-members-sort" name="sort" class="bn-select">
						<option value="registered" <?php selected( $bn_sort_now, 'registered' ); ?>><?php esc_html_e( 'Newest first', 'buddynext' ); ?></option>
						<option value="name" <?php selected( $bn_sort_now, 'name' ); ?>><?php esc_html_e( 'Name A to Z', 'buddynext' ); ?></option>
						<option value="active" <?php selected( $bn_sort_now, 'active' ); ?>><?php esc_html_e( 'Recently active', 'buddynext' ); ?></option>
						<option value="dormant" <?php selected( $bn_sort_now, 'dormant' ); ?>><?php esc_html_e( 'Least recently active', 'buddynext' ); ?></option>
					</select>
					<button type="submit" class="bn-btn" data-variant="secondary" data-size="sm">
						<?php esc_html_e( 'Filter', 'buddynext' ); ?>
					</button>
				</form>

				<?php if ( ! empty( $members ) ) : ?>
					<?php
					// Bulk-action form. The per-row checkboxes associate with it via
					// the form="bn-members-bulk" attribute, so they are NOT nested
					// inside the existing per-row action forms (invalid HTML) — which
					// also lets this form live in the toolbar, outside the scroll wrap.
					?>
					<form id="bn-members-bulk" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bn-bulk-bar"
						data-bn-confirm-suspend="1"
						data-bn-confirm-title="<?php esc_attr_e( 'Suspend the selected members?', 'buddynext' ); ?>"
						data-bn-confirm-body="<?php esc_attr_e( 'Each selected member is suspended with the reason below, and sees it on their account page and in the suspension email. Administrators and your own account are skipped.', 'buddynext' ); ?>"
						data-bn-confirm-label="<?php esc_attr_e( 'Suspend members', 'buddynext' ); ?>">
						<input type="hidden" name="action" value="bn_bulk_members">
						<?php wp_nonce_field( 'bn_bulk_members' ); ?>
						<label for="bn-members-bulk-action" class="screen-reader-text"><?php esc_html_e( 'Bulk action', 'buddynext' ); ?></label>
						<select id="bn-members-bulk-action" name="bulk_action" class="bn-select" data-size="sm">
							<option value=""><?php esc_html_e( 'Bulk actions', 'buddynext' ); ?></option>
							<option value="suspend"><?php esc_html_e( 'Suspend', 'buddynext' ); ?></option>
							<option value="unsuspend"><?php esc_html_e( 'Unsuspend', 'buddynext' ); ?></option>
						</select>
						<button type="submit" class="bn-btn" data-variant="secondary" data-size="sm"><?php esc_html_e( 'Apply', 'buddynext' ); ?></button>
					</form>
				<?php endif; ?>
			</div>

			<div class="bn-table-wrap__scroll">
				<?php if ( empty( $members ) ) : ?>
					<div class="bn-empty">
					<p class="bn-empty__title"><?php esc_html_e( 'No members found', 'buddynext' ); ?></p>
					<p class="bn-empty__sub"><?php esc_html_e( 'Try a different search or filter.', 'buddynext' ); ?></p>
				</div>
				<?php else : ?>
					<table class="bn-table" data-bn-bulk="bn-members-bulk">
						<thead>
							<tr>
								<th scope="col" class="bn-table__cb" data-align="center">
									<input type="checkbox" id="bn-members-cb-all" aria-label="<?php esc_attr_e( 'Select all members', 'buddynext' ); ?>">
								</th>
								<th scope="col" class="column-primary"><a href="
								<?php
								echo esc_url(
									add_query_arg(
										array(
											'orderby' => 'display_name',
											'sort'    => false,
										)
									)
								);
								?>
								" class="bn-th-sort<?php echo 'display_name' === $bn_orderby ? ' is-active' : ''; ?>"><?php esc_html_e( 'Member', 'buddynext' ); ?></a></th>
								<th scope="col"><?php esc_html_e( 'Role', 'buddynext' ); ?></th>
								<th scope="col" class="bn-col-secondary"><?php esc_html_e( 'Member type', 'buddynext' ); ?></th>
								<th scope="col" class="bn-col-secondary"><?php esc_html_e( 'Community role', 'buddynext' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Status', 'buddynext' ); ?></th>
								<th scope="col" class="bn-col-muted bn-col-secondary"><a href="<?php echo esc_url( remove_query_arg( array( 'orderby', 'sort' ) ) ); ?>" class="bn-th-sort<?php echo 'registered' === $bn_orderby ? ' is-active' : ''; ?>"><?php esc_html_e( 'Joined', 'buddynext' ); ?></a></th>
								<?php
								// Clicking the active column flips direction, so the owner can
								// go from most-recently-active to dormant-first without a second
								// control. aria-sort belongs on the column header itself, not on
								// the link inside it.
								$bn_la_active = 'last_active' === $bn_orderby;
								$bn_la_next   = ( $bn_la_active && 'DESC' === $bn_order ) ? 'ASC' : 'DESC';
								?>
								<th scope="col" class="bn-col-muted bn-col-secondary"
									<?php
									if ( $bn_la_active ) :
										?>
										aria-sort="<?php echo esc_attr( 'ASC' === $bn_order ? 'ascending' : 'descending' ); ?>"<?php endif; ?>>
									<a href="
									<?php
									echo esc_url(
										add_query_arg(
											array(
												'orderby' => 'last_active',
												'order'   => $bn_la_next,
												'sort'    => false,
											)
										)
									);
									?>
												"
										class="bn-th-sort<?php echo $bn_la_active ? ' is-active' : ''; ?>">
										<?php esc_html_e( 'Last active', 'buddynext' ); ?>
									</a>
								</th>
								<th scope="col" data-align="end"><?php esc_html_e( 'Actions', 'buddynext' ); ?></th>
							</tr>
						</thead>
						<tbody>
						<?php foreach ( $members as $member ) : ?>
							<?php
							// bn_community_role (member < moderator < admin). get_user_meta is
							// served from the batch cache list_members() already primed, so this
							// is not a per-row query. Same write path as the front-end panel:
							// admin_post_bn_set_community_role -> RoleService::set_role.
							$bn_roles_svc = buddynext_service( 'roles' );
							$bn_comm_role = ( is_object( $bn_roles_svc ) && method_exists( $bn_roles_svc, 'get_role' ) )
								? $bn_roles_svc->get_role( absint( $member['id'] ) )
								: 'member';
							?>
							<tr>
								<td class="bn-table__cb" data-align="center">
									<input type="checkbox" name="ids[]" form="bn-members-bulk" value="<?php echo absint( $member['id'] ); ?>" class="bn-bulk-cb" aria-label="
									<?php
										/* translators: %s: name of the item being selected. */
										echo esc_attr( sprintf( __( 'Select %s', 'buddynext' ), $member['display'] ) );
									?>
									">
								</td>
								<td class="column-primary" data-colname="<?php esc_attr_e( 'Member', 'buddynext' ); ?>">
									<div class="bn-member-cell">
										<?php MemberDisplay::render_avatar( (int) $member['id'], (string) $member['display'] ); ?>
										<div class="bn-member-info">
											<div class="bn-member-name"><?php echo esc_html( $member['display'] ); ?></div>
											<?php
											/*
											 * Handle and email share one line under the name. Email had its own
											 * column, which spent a full column of width repeating one fact per row
											 * and pushed Status / Joined / Last Active off-screen on a normal window.
											 * Identity reads better as one block: who they are, what they are called,
											 * how to reach them.
											 */
											?>
											<div class="bn-member-meta">
												<span class="bn-member-username">@<?php echo esc_html( $member['handle'] ); ?></span>
												<span class="bn-member-sep" aria-hidden="true">&middot;</span>
												<a class="bn-member-email" href="<?php echo esc_url( 'mailto:' . $member['email'] ); ?>"><?php echo esc_html( $member['email'] ); ?></a>
											</div>
											<?php
											// Shown only where the Member type, Community role, Joined and Last active columns
											// are hidden to fit the card (see .bn-col-secondary in bn-admin.css).
											?>
											<div class="bn-member-sub">
												<?php if ( array() !== $member['member_types'] ) : ?>
													<span>
														<?php
														/* translators: %s: the member's type, for example "Professional". */
														echo esc_html( sprintf( __( 'Type: %s', 'buddynext' ), implode( ', ', $member['member_types'] ) ) );
														?>
													</span>
												<?php endif; ?>
												<?php if ( 'member' !== $bn_comm_role ) : ?>
													<span>
														<?php
														/* translators: %s: the member's community role, for example "Moderator". */
														echo esc_html( sprintf( __( 'Community role: %s', 'buddynext' ), self::community_role_label( $bn_comm_role ) ) );
														?>
													</span>
												<?php endif; ?>
												<span>
													<?php
													/* translators: %s: date the member joined. */
													echo esc_html( sprintf( __( 'Joined %s', 'buddynext' ), buddynext_date_local( $member['registered'], 'M j, Y' ) ) );
													?>
												</span>
												<?php if ( $member['last_active'] > 0 ) : ?>
													<span>
														<?php
														/* translators: %s: how long ago the member was last active, for example "3h ago". */
														echo esc_html( sprintf( __( 'Active %s', 'buddynext' ), buddynext_time_ago( gmdate( 'Y-m-d H:i:s', (int) $member['last_active'] ) ) ) );
														?>
													</span>
												<?php endif; ?>
											</div>
										</div>
										<button type="button" class="toggle-row">
											<?php buddynext_icon( 'chevron-down', 'bn-toggle-row__icon' ); ?>
											<span class="screen-reader-text"><?php esc_html_e( 'Show more details', 'buddynext' ); ?></span>
										</button>
									</div>
								</td>
								<td data-colname="<?php esc_attr_e( 'Role', 'buddynext' ); ?>"><?php MemberDisplay::render_role_badge( $member['role'] ); ?></td>
								<td class="bn-col-secondary" data-colname="<?php esc_attr_e( 'Member type', 'buddynext' ); ?>">
									<?php echo array() === $member['member_types'] ? '&mdash;' : esc_html( implode( ', ', $member['member_types'] ) ); ?>
								</td>
								<td class="bn-col-secondary" data-colname="<?php esc_attr_e( 'Community role', 'buddynext' ); ?>">
									<?php
									/*
									 * Display only. This cell used to carry a select plus an Update button —
									 * 80px of form in every row, which forced the whole table to 105px rows
									 * against ~20px of content and pushed the later columns off-screen.
									 * Assigning a community role now lives on the member edit screen beside
									 * Member Type, Membership and Labels, so the directory can go back to
									 * being scannable. Read as a badge, matching the Role column beside it.
									 */
									self::render_community_role_badge( $bn_comm_role );
									?>
								</td>
								<td data-colname="<?php esc_attr_e( 'Status', 'buddynext' ); ?>">
									<?php if ( $member['suspended'] ) : ?>
										<span class="bn-badge" data-tone="danger"><?php esc_html_e( 'Suspended', 'buddynext' ); ?></span>
									<?php elseif ( ! empty( $member['pending_approval'] ) ) : ?>
										<span class="bn-badge" data-tone="warn"><?php esc_html_e( 'Pending approval', 'buddynext' ); ?></span>
									<?php else : ?>
										<span class="bn-badge" data-tone="success"><?php esc_html_e( 'Active', 'buddynext' ); ?></span>
									<?php endif; ?>
									<?php if ( $member['shadow_banned'] ) : ?>
										<span class="bn-badge" data-tone="warn"><?php esc_html_e( 'Shadow-banned', 'buddynext' ); ?></span>
									<?php endif; ?>
								</td>
								<td class="bn-col-muted bn-col-secondary" data-colname="<?php esc_attr_e( 'Joined', 'buddynext' ); ?>">
									<time datetime="<?php echo esc_attr( \BuddyNext\Core\Dates::iso8601( $member['registered'] ) ); ?>">
										<?php echo esc_html( buddynext_date_local( $member['registered'], 'M j, Y' ) ); ?>
									</time>
								</td>
								<td class="bn-col-muted bn-col-secondary" data-colname="<?php esc_attr_e( 'Last active', 'buddynext' ); ?>">
									<?php if ( $member['last_active'] > 0 ) : ?>
										<time datetime="<?php echo esc_attr( gmdate( 'c', $member['last_active'] ) ); ?>">
											<?php echo esc_html( buddynext_time_ago( gmdate( 'Y-m-d H:i:s', (int) $member['last_active'] ) ) ); ?>
										</time>
									<?php else : ?>
										<span aria-hidden="true">&mdash;</span>
										<span class="screen-reader-text"><?php esc_html_e( 'Never', 'buddynext' ); ?></span>
									<?php endif; ?>
								</td>
								<td data-align="end" data-colname="<?php esc_attr_e( 'Actions', 'buddynext' ); ?>">
									<div class="bn-row-actions">
										<?php
										$edit_url = self::edit_member_url( absint( $member['id'] ) );
										?>
										<a href="<?php echo esc_url( \BuddyNext\Core\PageRouter::profile_url( absint( $member['id'] ) ) ); ?>" class="bn-btn" data-variant="secondary" data-size="sm" target="_blank" rel="noopener">
											<?php esc_html_e( 'View', 'buddynext' ); ?>
										</a>
										<?php if ( $member['pending_approval'] ) : ?>
											<a href="<?php echo esc_url( \BuddyNext\Admin\Members\ApprovalManager::approve_url( absint( $member['id'] ) ) ); ?>" class="bn-btn" data-variant="primary" data-size="sm">
												<?php esc_html_e( 'Approve', 'buddynext' ); ?>
											</a>
										<?php endif; ?>
										<a href="<?php echo esc_url( $edit_url ); ?>" class="bn-btn" data-variant="secondary" data-size="sm">
											<?php esc_html_e( 'Edit', 'buddynext' ); ?>
										</a>
										<?php
										// Offer Suspend only when the service would accept it: not on your own
										// account, nor on someone who outranks you. With nothing to offer, no menu.
										$bn_can_suspend = null === buddynext_service( 'moderation' )->suspend_refusal( absint( $member['id'] ), get_current_user_id() );
										$bn_can_shadow  = null === buddynext_service( 'moderation' )->shadow_ban_refusal( absint( $member['id'] ), get_current_user_id() );
										$bn_can_unhide  = $member['shadow_banned'] && buddynext_service( 'moderation' )->can_lift_shadow_ban( get_current_user_id(), absint( $member['id'] ) );
										if ( $member['suspended'] || $bn_can_unhide || $bn_can_suspend || $bn_can_shadow ) :
											?>
										<div class="bn-more-menu" data-uid="<?php echo absint( $member['id'] ); ?>">
											<button type="button" class="bn-more-btn" aria-label="
											<?php
												/* translators: %s: name of the item the actions apply to. */
												echo esc_attr( sprintf( __( 'More actions for %s', 'buddynext' ), $member['display'] ) );
											?>
											">
												<?php echo \BuddyNext\Core\IconService::render( 'more-horizontal' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
											</button>
											<div class="bn-more-dropdown">
												<?php if ( $member['suspended'] ) : ?>
													<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
														<input type="hidden" name="action" value="bn_unsuspend_member">
														<input type="hidden" name="user_id" value="<?php echo absint( $member['id'] ); ?>">
														<?php wp_nonce_field( 'bn_unsuspend_member' ); ?>
														<button type="submit" class="bn-dropdown-item">
															<?php esc_html_e( 'Unsuspend', 'buddynext' ); ?>
														</button>
													</form>
												<?php elseif ( $bn_can_suspend ) : ?>
													<form method="post"
														action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
														data-bn-confirm="1"
														data-bn-confirm-suspend="1"
														data-bn-confirm-title="<?php esc_attr_e( 'Suspend this member?', 'buddynext' ); ?>"
														data-bn-confirm-body="<?php /* translators: %s: member display name. */ echo esc_attr( sprintf( __( 'Suspend %s? They lose posting access and see the reason you choose on their account page and in the suspension email.', 'buddynext' ), $member['display'] ) ); ?>"
														data-bn-confirm-label="<?php esc_attr_e( 'Suspend member', 'buddynext' ); ?>">
														<input type="hidden" name="action" value="bn_suspend_member">
														<input type="hidden" name="user_id" value="<?php echo absint( $member['id'] ); ?>">
														<?php wp_nonce_field( 'bn_suspend_member' ); ?>
														<button type="submit" class="bn-dropdown-item bn-dropdown-danger">
															<?php esc_html_e( 'Suspend', 'buddynext' ); ?>
														</button>
													</form>
												<?php endif; ?>
												<?php if ( $bn_can_unhide ) : ?>
													<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
														<input type="hidden" name="action" value="bn_shadow_ban_member">
														<input type="hidden" name="user_id" value="<?php echo absint( $member['id'] ); ?>">
														<input type="hidden" name="lift" value="1">
														<?php wp_nonce_field( 'bn_shadow_ban_member' ); ?>
														<button type="submit" class="bn-dropdown-item"><?php esc_html_e( 'Lift shadow ban', 'buddynext' ); ?></button>
													</form>
												<?php elseif ( ! $member['shadow_banned'] && $bn_can_shadow ) : ?>
													<form method="post"
														action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
														data-bn-confirm="1"
														data-bn-confirm-title="<?php esc_attr_e( 'Shadow-ban this member?', 'buddynext' ); ?>"
														data-bn-confirm-body="<?php /* translators: %s: member display name. */ echo esc_attr( sprintf( __( '%s can keep posting, but nobody else sees what they post and they are not told. Site moderators still see it.', 'buddynext' ), $member['display'] ) ); ?>"
														data-bn-confirm-label="<?php esc_attr_e( 'Shadow-ban member', 'buddynext' ); ?>">
														<input type="hidden" name="action" value="bn_shadow_ban_member">
														<input type="hidden" name="user_id" value="<?php echo absint( $member['id'] ); ?>">
														<?php wp_nonce_field( 'bn_shadow_ban_member' ); ?>
														<button type="submit" class="bn-dropdown-item bn-dropdown-danger"><?php esc_html_e( 'Shadow-ban', 'buddynext' ); ?></button>
													</form>
												<?php endif; ?>
											</div>
										</div>
										<?php endif; ?>
									</div>
								</td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</div>

			<?php
			$this->render_pagination(
				$page,
				(int) $pages,
				(int) $total,
				self::DEFAULT_PER_PAGE,
				static function ( int $p ) use ( $search, $status, $role_filter, $type_filter, $bn_orderby, $bn_order ): string {
					return add_query_arg(
						array_filter(
							array(
								'page'        => 'buddynext-members',
								'paged'       => $p > 1 ? $p : false,
								's'           => '' !== $search ? $search : false,
								'status'      => 'all' !== $status ? $status : false,
								'role'        => '' !== $role_filter ? $role_filter : false,
								'member_type' => '' !== $type_filter ? $type_filter : false,
								'orderby'     => 'registered' !== $bn_orderby ? $bn_orderby : false,
								// Carry the direction too, or paging a dormant-first list
								// silently flips it back to most-recent on page 2.
								'order'       => 'DESC' !== $bn_order ? $bn_order : false,
							)
						),
						admin_url( 'admin.php' )
					);
				},
				__( 'Members pagination', 'buddynext' )
			);
			?>
			</div><!-- .bn-ss-body -->
		</div><!-- .bn-settings-section -->

		<?php self::render_confirm_modal(); ?>
		<?php
	}

	/**
	 * Render the shared destructive-confirm modal scaffold.
	 *
	 * The modal is hidden until activated by a form carrying data-bn-confirm="1".
	 * JS in assets/js/admin/members.js wires open/close behaviour, and that
	 * bundle is enqueued for the whole buddynext-members page, so any tab on it
	 * can render this scaffold and use the modal.
	 *
	 * Static because it is exactly that: one dialog, shared. The Profile Fields
	 * tab renders it too rather than growing a second one - it used to reveal
	 * its delete confirmation INLINE, which forced a 64px table column open to
	 * ~450px and wrapped the impact warning to one or two words per line
	 * (Basecamp 10264027382).
	 *
	 * @return void
	 */
	public static function render_confirm_modal(): void {
		?>
		<div id="bn-members-confirm-modal" class="bn-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="bn-members-confirm-title" hidden>
			<div class="bn-modal__panel" data-tone="danger" data-size="sm">
				<div class="bn-modal__head">
					<h2 id="bn-members-confirm-title" class="bn-modal__title" data-bn-confirm-title>
						<?php esc_html_e( 'Confirm action', 'buddynext' ); ?>
					</h2>
					<button type="button" class="bn-modal__close" data-bn-confirm-cancel aria-label="<?php esc_attr_e( 'Close dialog', 'buddynext' ); ?>">
						<?php echo \BuddyNext\Core\IconService::render( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					</button>
				</div>
				<div class="bn-modal__body" data-bn-confirm-body>
					<?php esc_html_e( 'Are you sure?', 'buddynext' ); ?>
				</div>
				<?php
				/*
				 * Suspension fields: shown for a form carrying data-bn-confirm-suspend.
				 * The reason list is ModerationService::suspension_reasons(), the same
				 * one the front-end dialog and the app use; the member reads the chosen
				 * reason (plus the note) on their account page and in the email.
				 */
				?>
				<div class="bn-modal__suspend" data-bn-confirm-suspend-wrap hidden>
					<div class="bn-field">
						<label class="bn-label" for="bn-members-confirm-reason"><?php esc_html_e( 'Reason (shown to the member)', 'buddynext' ); ?></label>
						<select id="bn-members-confirm-reason" class="bn-input" data-bn-confirm-reason-field>
							<option value=""><?php esc_html_e( 'Choose a reason', 'buddynext' ); ?></option>
							<?php foreach ( \BuddyNext\Moderation\ModerationService::suspension_reasons() as $bn_code => $bn_label ) : ?>
								<option value="<?php echo esc_attr( (string) $bn_code ); ?>"><?php echo esc_html( (string) $bn_label ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
					<div class="bn-field">
						<label class="bn-label" for="bn-members-confirm-note"><?php esc_html_e( 'Note (optional, required for Other)', 'buddynext' ); ?></label>
						<textarea id="bn-members-confirm-note" class="bn-textarea" rows="3" maxlength="<?php echo (int) \BuddyNext\Moderation\ModerationService::SUSPENSION_NOTE_MAX; ?>" data-bn-confirm-note-field></textarea>
					</div>
					<div class="bn-field">
						<label class="bn-label" for="bn-members-confirm-duration"><?php esc_html_e( 'Suspension length', 'buddynext' ); ?></label>
						<select id="bn-members-confirm-duration" class="bn-input" data-bn-confirm-duration-field>
							<option value="1"><?php esc_html_e( '1 day', 'buddynext' ); ?></option>
							<option value="7" selected><?php esc_html_e( '7 days', 'buddynext' ); ?></option>
							<option value="30"><?php esc_html_e( '30 days', 'buddynext' ); ?></option>
							<option value="90"><?php esc_html_e( '90 days', 'buddynext' ); ?></option>
							<?php if ( buddynext_can( get_current_user_id(), 'buddynext-moderation/suspend-indefinitely' ) ) : // Same ability suspend_user() enforces. ?>
								<option value="0"><?php esc_html_e( 'Indefinite (until lifted)', 'buddynext' ); ?></option>
							<?php endif; ?>
						</select>
					</div>
					<div class="bn-field">
						<label class="bn-check-inline">
							<input type="checkbox" data-bn-confirm-hide-field>
							<?php esc_html_e( 'Hide their posts while suspended', 'buddynext' ); ?>
						</label>
					</div>
					<p class="bn-modal__suspend-error" role="alert" data-bn-confirm-suspend-error hidden></p>
				</div>
				<?php
				/*
				 * Type-to-confirm, for actions that destroy stored member data.
				 * Shown only for a form that carries data-bn-confirm-token; the
				 * accept button stays disabled until the typed value matches that
				 * token or the literal word DELETE. This is a speed bump, not the
				 * guard - the server re-checks the same token after the nonce
				 * (ProfileFieldsManager::confirm_text_matches()).
				 */
				?>
				<div class="bn-field bn-modal__token" data-bn-confirm-token-wrap hidden>
					<label class="bn-label" for="bn-members-confirm-token" data-bn-confirm-token-label></label>
					<input type="text" id="bn-members-confirm-token" class="bn-input" autocomplete="off" data-bn-confirm-token-field>
				</div>
				<div class="bn-modal__foot">
					<button type="button" class="bn-btn" data-variant="ghost" data-bn-confirm-cancel>
						<?php esc_html_e( 'Cancel', 'buddynext' ); ?>
					</button>
					<button type="button" class="bn-btn" data-variant="danger" data-bn-confirm-accept>
						<?php esc_html_e( 'Confirm', 'buddynext' ); ?>
					</button>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Deprecated: the whole member list as one CSV string.
	 *
	 * Delegates to the current export (paged reads, escaped cells) and captures its
	 * output, so callers get the same CSV the Members > Export screen downloads.
	 *
	 * @deprecated 1.3.0 Use \BuddyNext\Admin\Members\MemberExport::export_members_csv(), which streams.
	 * @return string CSV, header row first.
	 */
	public function export_members_csv(): string {
		_deprecated_function( __METHOD__, '1.3.0', '\\BuddyNext\\Admin\\Members\\MemberExport::export_members_csv()' );
		// ponytail: the whole file is held in memory (about 100 bytes a member);
		// a caller with a very large site should stream with MemberExport instead.
		ob_start();
		( new \BuddyNext\Admin\Members\MemberExport() )->export_members_csv();
		return (string) ob_get_clean();
	}
}
