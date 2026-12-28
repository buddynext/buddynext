<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Users screen: the members waiting to be deleted, with Cancel.
 *
 * @package BuddyNext\Admin
 */

declare( strict_types=1 );

namespace BuddyNext\Admin;

use BuddyNext\Profile\AccountDeletionService;

/**
 * Adds a "Deletion pending" view to Users (paged by the core list table), the date
 * in its own column, and a Cancel deletion row action that calls the same service
 * as the app and the website.
 */
class PendingDeletions {

	/** Query var of the view. */
	private const VIEW = 'bn_deletion';

	/**
	 * Hook the Users screen.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'views_users', array( $this, 'add_view' ) );
		add_action( 'pre_get_users', array( $this, 'filter_list' ) );
		add_filter( 'manage_users_columns', array( $this, 'add_column' ) );
		add_filter( 'manage_users_custom_column', array( $this, 'render_column' ), 10, 3 );
		add_filter( 'user_row_actions', array( $this, 'row_actions' ), 10, 2 );
	}

	/**
	 * The view link with its count (one COUNT through WP_User_Query).
	 *
	 * @param array<string,string> $views Views.
	 * @return array<string,string>
	 */
	public function add_view( array $views ): array {
		$total = AccountDeletionService::paused_members( 1, 1 )['total'];
		if ( $total < 1 && ! self::viewing() ) {
			return $views;
		}
		$views[ self::VIEW ] = sprintf(
			'<a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a>',
			esc_url( add_query_arg( self::VIEW, 'pending', admin_url( 'users.php' ) ) ),
			self::viewing() ? ' class="current" aria-current="page"' : '',
			esc_html__( 'Deletion pending', 'buddynext' ),
			esc_html( number_format_i18n( $total ) )
		);
		return $views;
	}

	/**
	 * Narrow the Users list to paused members, soonest first.
	 *
	 * @param \WP_User_Query $query Users query.
	 * @return void
	 */
	public function filter_list( \WP_User_Query $query ): void {
		if ( ! is_admin() || ! self::viewing() || ! function_exists( 'get_current_screen' ) || 'users' !== ( get_current_screen()->id ?? '' ) ) {
			return;
		}
		$query->set( 'meta_key', AccountDeletionService::pause_meta_key() );
		$query->set( 'orderby', 'meta_value_num' );
		$query->set( 'order', 'ASC' );
	}

	/**
	 * The date column, on the view only.
	 *
	 * @param array<string,string> $columns Columns.
	 * @return array<string,string>
	 */
	public function add_column( array $columns ): array {
		if ( self::viewing() ) {
			$columns['bn_delete_after'] = __( 'Deleted on', 'buddynext' );
		}
		return $columns;
	}

	/**
	 * Render the date.
	 *
	 * @param string     $output  Output so far.
	 * @param string     $column  Column.
	 * @param int|string $user_id User.
	 * @return string
	 */
	public function render_column( $output, $column, $user_id ) {
		if ( 'bn_delete_after' !== $column ) {
			return $output;
		}
		$after = AccountDeletionService::delete_after( (int) $user_id );
		return $after ? esc_html( \BuddyNext\Core\Dates::date_label( $after, (string) get_option( 'date_format' ) ) ) : '';
	}

	/**
	 * Cancel deletion on a paused member's row.
	 *
	 * @param array<string,string> $actions Row actions.
	 * @param \WP_User             $user    Row user.
	 * @return array<string,string>
	 */
	public function row_actions( array $actions, $user ): array {
		if ( ! $user instanceof \WP_User || ! current_user_can( 'edit_user', $user->ID ) || ! ( new AccountDeletionService() )->status( (int) $user->ID )['can_cancel'] ) {
			return $actions;
		}
		$url                           = wp_nonce_url(
			add_query_arg(
				array(
					'action'  => 'buddynext_cancel_account_deletion',
					'user_id' => (int) $user->ID,
				),
				admin_url( 'admin-post.php' )
			),
			'buddynext_cancel_account_deletion_' . (int) $user->ID
		);
		$actions['bn_cancel_deletion'] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Cancel deletion', 'buddynext' ) . '</a>';
		return $actions;
	}

	/**
	 * Whether the Users screen shows the pending view.
	 *
	 * @return bool
	 */
	private static function viewing(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a list filter, no state change.
		return isset( $_GET[ self::VIEW ] ) && 'pending' === sanitize_key( wp_unslash( $_GET[ self::VIEW ] ) );
	}
}
