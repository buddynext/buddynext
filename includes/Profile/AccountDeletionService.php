<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * A member deletes their own account: a 7-day wait, then paged background steps.
 *
 * @package BuddyNext\Profile
 */

declare( strict_types=1 );

namespace BuddyNext\Profile;

use BuddyNext\Core\CronScheduler;
use BuddyNext\Core\RateLimiter;
use WP_Error;
use WP_REST_Request;
use WP_User;

/**
 * The one door for "Delete my account", used by the app, the website and wp-admin.
 *
 * The proof is the account password, or WordPress's own confirmation email for members
 * who do not know one. Either way a core remove_personal_data request flagged as the
 * member's own is filed and confirmed, so Tools > Erase Personal Data shows it. The
 * account is then paused for the wait: it can read but not write, and others no longer
 * see it. Cancel unpauses it. After the wait one Action Scheduler action per member runs
 * one MemberCleanupService slice at a time, a short gap apart, retrying a failed step a
 * few times, until the member's BuddyNext data is gone; then the account is deleted with
 * its other site content handed to the first administrator, and the request completed.
 */
class AccountDeletionService {

	/** Action Scheduler hook of the step job. */
	public const STEP_HOOK = 'buddynext_account_delete_step';

	/** The request_data flag marking a member's own Delete my account request. */
	public const REQUEST_FLAG = 'buddynext_delete_account';

	/** The request_data key naming the member the request is for. */
	public const REQUEST_USER_KEY = 'buddynext_user_id';

	/** Per-site user option: when the wait ends (Unix time). Present = paused. */
	public const PAUSE_OPTION = 'buddynext_delete_after';

	/** Option prefix of a member's job state. */
	private const JOB_PREFIX = 'buddynext_delete_job_';

	/** Tries per step before the job stops and logs. */
	private const STEP_TRIES = 3;

	/** First retry gap; it doubles per try. */
	private const RETRY_AFTER = 300;

	/** Ceiling on the steps of one member's job. */
	private const MAX_STEPS = 100000;

	/** Password tries per member per hour. */
	private const PASSWORD_TRIES = 5;

	/** Email-link requests per member per hour. */
	private const LINK_REQUESTS = 3;

	/** Routes a paused member may still write to (pattern => methods). */
	private const PAUSED_WRITES = array(
		'#^/buddynext/v1/account/delete(?:/cancel)?/?$#' => array( 'POST' ),
		'#^/buddynext/v1/me/account(?:/erasure-request)?/?$#' => array( 'POST', 'DELETE' ),
		'#^/buddynext/v1/auth(?:/|$)#'                   => array( 'POST', 'PUT', 'PATCH', 'DELETE' ),
		// Skipping the welcome wizard only marks it done, so a paused member who never finished it is not stuck in it.
		'#^/buddynext/v1/me/onboarding/skip/?$#'         => array( 'POST' ),
	);

	/**
	 * Hook the job, the confirmation link, the website forms and the paused write gate.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( self::STEP_HOOK, array( $this, 'run_step' ), 10, 2 );
		// Proof of the request: the email link counts only when opened signed in as that member (priority 5, before core's 10).
		add_action( 'user_request_action_confirmed', array( $this, 'confirm_needs_member' ), 5 );
		add_action( 'user_request_action_confirmed', array( $this, 'on_request_confirmed' ), 20 );
		add_action( 'profile_update', array( $this, 'on_profile_update' ), 10, 2 );
		add_action( 'admin_post_buddynext_cancel_account_deletion', array( $this, 'handle_cancel_post' ) );
		add_action( 'admin_post_nopriv_buddynext_cancel_account_deletion', array( $this, 'handle_cancel_post' ) );
		add_filter( 'rest_request_before_callbacks', array( $this, 'paused_gate' ), 9, 3 );
		add_filter( 'wp_sitemaps_users_query_args', array( self::class, 'hide_paused_from_sitemap' ) );
		add_filter( 'rest_user_query', array( self::class, 'hide_paused_from_rest_users' ) );
		add_filter( 'rest_request_before_callbacks', array( self::class, 'hide_paused_rest_user' ), 10, 3 );
		add_action( 'template_redirect', array( self::class, 'hide_paused_author_page' ), 1 );
		add_action( 'pre_get_posts', array( self::class, 'hide_paused_authors' ) );
	}

	/**
	 * Leave members paused for deletion out of core's REST user list, except for viewers who may list users.
	 *
	 * @param array<string, mixed> $args WP_User_Query arguments.
	 * @return array<string, mixed>
	 */
	public static function hide_paused_from_rest_users( $args ): array {
		return current_user_can( 'list_users' ) ? (array) $args : self::hide_paused_from_sitemap( $args );
	}

	/**
	 * Answer GET or HEAD /wp/v2/users/<id> for a paused member as core does for no such user, except to the member
	 * and to viewers who may list users. Reads the id the controller will use ($request['id']: a ?id= query beats
	 * the path), after routing.
	 *
	 * @param mixed            $response Response so far.
	 * @param array            $handler  Route handler.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function hide_paused_rest_user( $response, $handler, $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- rest_request_before_callbacks signature.
		if ( is_wp_error( $response ) || ! $request instanceof WP_REST_Request || ! in_array( $request->get_method(), array( 'GET', 'HEAD' ), true )
			|| ! preg_match( '#^/wp/v2/users/\d+$#', \BuddyNext\Core\RestRoute::normalize( $request ) ) ) {
			return $response;
		}
		$user_id = (int) $request['id'];
		if ( get_current_user_id() === $user_id || current_user_can( 'list_users' ) || ! self::is_paused( $user_id ) ) {
			return $response;
		}
		return new WP_Error( 'rest_user_invalid_id', __( 'Member not found.', 'buddynext' ), array( 'status' => 404 ) );
	}

	/**
	 * WordPress's author page and author feed of a member paused for deletion answer as for no such member, except to
	 * the member and to people who may list users (the same rule as /wp/v2/users/{id}). The author is read from the
	 * request, not the queried object, so ?author=<id>&cat=<id> is caught too; lists of several authors are narrowed
	 * by hide_paused_authors().
	 */
	public static function hide_paused_author_page(): void {
		global $wp_query;
		if ( ! is_author() || ! $wp_query instanceof \WP_Query || self::sees_paused() ) {
			return;
		}
		$name    = (string) $wp_query->get( 'author_name' );
		$author  = (string) $wp_query->get( 'author' );
		$user    = '' !== $name ? get_user_by( 'slug', $name ) : false;
		$user_id = $user ? (int) $user->ID : ( \BuddyNext\Support\Text::is_digits( $author ) ? (int) $author : 0 );
		if ( ! $user_id || get_current_user_id() === $user_id || ! self::is_paused( $user_id ) ) {
			return;
		}
		$wp_query->set_404();
		// set_404() keeps is_feed and the posts: the author feed would still print them, with the name.
		$wp_query->is_feed     = false;
		$wp_query->posts       = array();
		$wp_query->post        = null;
		$wp_query->post_count  = 0;
		$wp_query->found_posts = 0;
		status_header( 404 );
		nocache_headers();
	}

	/**
	 * Front-end author lists and feeds (?author=1,<id>, author__in, author with other filters) leave out the members
	 * paused for deletion. One author on its own is hide_paused_author_page()'s 404.
	 *
	 * @param \WP_Query $query Query.
	 */
	public static function hide_paused_authors( $query ): void {
		if ( is_admin() || ! $query instanceof \WP_Query || ! ( $query->is_main_query() || $query->is_feed() ) || $query->is_singular()
			|| ( ! $query->get( 'author' ) && ! $query->get( 'author__in' ) ) || self::sees_paused() ) {
			return;
		}
		if ( '' !== (string) $query->get( 'author_name' ) || ( \BuddyNext\Support\Text::is_digits( (string) $query->get( 'author' ) ) && ! $query->get( 'author__in' ) ) ) {
			return; // One author: the 404 gate's job.
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- indexed meta_key read, only for author lists.
		$paused = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s", self::pause_meta_key() ) ) );
		$paused = array_values( array_diff( $paused, array( get_current_user_id() ) ) );
		if ( ! $paused ) {
			return;
		}
		// Read `author` the way WP_Query does: a list where a minus sign leaves out.
		$listed = array_map( 'intval', (array) preg_split( '/[,\s]+/', urldecode( (string) $query->get( 'author' ) ), -1, PREG_SPLIT_NO_EMPTY ) );
		$named  = array_merge( array_filter( $listed, static fn( int $id ): bool => $id > 0 ), array_map( 'intval', (array) $query->get( 'author__in' ) ) );
		$left   = array_merge( array_map( 'intval', (array) $query->get( 'author__not_in' ) ), array_map( 'abs', array_filter( $listed, static fn( int $id ): bool => $id < 0 ) ) );
		// WP_Query drops the authors it is asked for once anyone is left out, so it gets one list, never both.
		$query->set( 'author', '' );
		$query->set( 'author__in', $named ? ( array_values( array_diff( $named, $paused ) ) ?: array( 0 ) ) : array() );
		$query->set( 'author__not_in', $named ? array() : array_values( array_unique( array_merge( $left, $paused ) ) ) );
	}

	/**
	 * Whether the viewer sees members paused for deletion: people who may list users.
	 *
	 * @return bool
	 */
	private static function sees_paused(): bool {
		return current_user_can( 'list_users' );
	}

	/**
	 * Leave members paused for deletion out of WordPress's users sitemap: others can't see them.
	 *
	 * @param array<string, mixed> $args WP_User_Query arguments.
	 * @return array<string, mixed>
	 */
	public static function hide_paused_from_sitemap( $args ): array {
		$args                 = (array) $args;
		$args['meta_query']   = (array) ( $args['meta_query'] ?? array() ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- NOT EXISTS on one usermeta key.
		$args['meta_query'][] = array(
			'key'     => self::pause_meta_key(),
			'compare' => 'NOT EXISTS',
		);
		return $args;
	}

	/**
	 * How long the wait is, in seconds.
	 *
	 * @param int $user_id Member.
	 * @return int
	 */
	public static function wait_seconds( int $user_id = 0 ): int {
		/**
		 * Filter how long a member's account waits, paused, before it is deleted.
		 *
		 * @since 1.3.6
		 *
		 * @param int $seconds Default 7 days.
		 * @param int $user_id Member.
		 */
		return max( 0, (int) apply_filters( 'buddynext_account_delete_wait', WEEK_IN_SECONDS, $user_id ) );
	}

	/**
	 * Start the wait after checking the account password.
	 *
	 * @param int    $user_id  Member.
	 * @param string $password Password as typed.
	 * @return array<string,mixed>|WP_Error Status, or the refusal.
	 */
	public function request( int $user_id, string $password ) {
		$user = $this->may_request( $user_id );
		if ( ! $user instanceof WP_User ) {
			return $user;
		}
		if ( self::delete_after( $user_id ) ) {
			return $this->status( $user_id ); // Already waiting: a second tap changes nothing.
		}
		if ( RateLimiter::hit( 'bn_account_delete_pw_' . $user_id, HOUR_IN_SECONDS ) > self::PASSWORD_TRIES ) {
			return self::too_many();
		}
		if ( self::password_required() && ! wp_check_password( $password, $user->user_pass, $user->ID ) ) {
			return new WP_Error(
				'buddynext_bad_password',
				__( 'That password is not right. Try again, or choose "I don\'t know my password" to confirm by email.', 'buddynext' ),
				array(
					'status' => 403,
					'fields' => array( 'password' => __( 'Incorrect password.', 'buddynext' ) ),
				)
			);
		}

		$request_id = self::file_request( $user );
		if ( is_wp_error( $request_id ) ) {
			return $request_id;
		}
		if ( ! function_exists( '_wp_privacy_account_request_confirmed' ) ) {
			require_once ABSPATH . 'wp-admin/includes/privacy-tools.php';
		}
		_wp_privacy_account_request_confirmed( $request_id );
		if ( 'request-confirmed' !== get_post_status( $request_id ) ) {
			return new WP_Error( 'buddynext_request_failed', __( 'The deletion request could not be saved. Please try again.', 'buddynext' ), array( 'status' => 500 ) );
		}
		$this->start_wait( $request_id, $user );
		return $this->status( $user_id );
	}

	/**
	 * Email the member WordPress's confirmation link; opening it starts the wait.
	 *
	 * @param int $user_id Member.
	 * @return array<string,mixed>|WP_Error
	 */
	public function send_link( int $user_id ) {
		$user = $this->may_request( $user_id );
		if ( ! $user instanceof WP_User ) {
			return $user;
		}
		if ( self::delete_after( $user_id ) ) {
			return $this->status( $user_id );
		}
		if ( RateLimiter::hit( 'bn_account_delete_link_' . $user_id, HOUR_IN_SECONDS ) > self::LINK_REQUESTS ) {
			return self::too_many();
		}
		$request_id = self::file_request( $user );
		if ( is_wp_error( $request_id ) ) {
			return $request_id;
		}
		// Only the member's own request can be confirmed already: they opened the link earlier.
		if ( 'request-confirmed' === get_post_status( $request_id ) ) {
			$this->start_wait( $request_id, $user );
			return $this->status( $user_id );
		}
		$sent = wp_send_user_request( $request_id );
		if ( is_wp_error( $sent ) ) {
			return $sent;
		}
		return array_merge(
			$this->status( $user_id ),
			array(
				'status'    => 'pending',
				'link_sent' => true,
				'message'   => __( 'Check your email and open the confirmation link. Nothing changes until you do.', 'buddynext' ),
			)
		);
	}

	/**
	 * The email link starts the wait only when opened signed in as the member who asked. Signed out, or signed in as
	 * someone else, it shows "Sign in to confirm" and stops before core marks the request confirmed, so the same link
	 * still works after sign-in. The password path starts the wait itself while signed in as the member.
	 *
	 * @param int|string $request_id Core request id.
	 * @return void
	 */
	public function confirm_needs_member( $request_id ): void {
		$request_id = (int) $request_id;
		$request    = wp_get_user_request( $request_id );
		if ( ! $request || 'request-pending' !== $request->status ) {
			return;
		}
		$user_id = (int) ( $request->request_data[ self::REQUEST_USER_KEY ] ?? 0 );
		if ( ! self::own_request( $request_id, $user_id ) || get_current_user_id() === $user_id ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- core checked the key before this action fired.
		$key     = isset( $_GET['confirm_key'] ) ? sanitize_text_field( wp_unslash( $_GET['confirm_key'] ) ) : '';
		$back    = add_query_arg(
			array(
				'action'      => 'confirmaction',
				'request_id'  => $request_id,
				'confirm_key' => $key,
			),
			wp_login_url()
		);
		$message = __( 'Sign in to the account that asked to be deleted, and this link opens again. Nothing changes until then.', 'buddynext' );
		$button  = __( 'Sign in', 'buddynext' );
		wp_die(
			'<p>' . esc_html( $message ) . '</p><p><a class="button button-primary button-large" href="' . esc_url( wp_login_url( $back ) ) . '">' . esc_html( $button ) . '</a></p>',
			esc_html__( 'Sign in to confirm', 'buddynext' ),
			array( 'response' => 403 )
		);
	}

	/**
	 * The member opened the confirmation link: start the wait.
	 *
	 * @param int|string $request_id Core request id.
	 * @return void
	 */
	public function on_request_confirmed( $request_id ): void {
		$request_id = (int) $request_id;
		$request    = wp_get_user_request( $request_id );
		if ( ! $request || 'request-confirmed' !== $request->status ) {
			return;
		}
		$user_id = (int) ( $request->request_data[ self::REQUEST_USER_KEY ] ?? 0 );
		if ( ! self::own_request( $request_id, $user_id ) || self::delete_after( $user_id ) ) {
			return;
		}
		$user = $this->may_request( $user_id );
		// A link sent to an address the account no longer has proves nothing.
		if ( $user instanceof WP_User && 0 === strcasecmp( (string) $request->email, (string) $user->user_email ) ) {
			$this->start_wait( $request_id, $user );
		}
	}

	/**
	 * The account's email changed: drop the member's own unconfirmed deletion requests,
	 * so a link already sent to the old address cannot start the wait.
	 *
	 * @param int|string $user_id       Member.
	 * @param WP_User    $old_user_data Account before the update.
	 * @return void
	 */
	public function on_profile_update( $user_id, $old_user_data ): void {
		$user = get_userdata( (int) $user_id );
		if ( ! $user || ! $old_user_data instanceof WP_User || 0 === strcasecmp( (string) $old_user_data->user_email, (string) $user->user_email ) ) {
			return;
		}
		$pending = get_posts(
			array(
				'post_type'      => 'user_request',
				'post_name__in'  => array( 'remove_personal_data' ),
				'title'          => (string) $old_user_data->user_email,
				'post_status'    => 'request-pending',
				'fields'         => 'ids',
				'posts_per_page' => 10,
				'no_found_rows'  => true,
			)
		);
		foreach ( $pending as $request_id ) {
			if ( self::own_request( (int) $request_id, (int) $user->ID ) ) {
				wp_delete_post( (int) $request_id, true );
			}
		}
	}

	/**
	 * Where the member's deletion stands.
	 *
	 * @param int $user_id Member.
	 * @return array{status:string,delete_after:int,scheduled_for:string,can_cancel:bool,message:string}
	 */
	public function status( int $user_id ): array {
		$after  = self::delete_after( $user_id );
		$status = 'active';
		if ( $after ) {
			$status = time() < $after ? 'scheduled' : 'deleting';
		}
		return array(
			'status'        => $status,
			'delete_after'  => $after,
			'scheduled_for' => $after ? gmdate( 'c', $after ) : '',
			'can_cancel'    => 'scheduled' === $status,
			'message'       => $after ? self::notice( $after ) : '',
		);
	}

	/**
	 * Cancel a scheduled deletion: unpause, drop the job and the request, email the member.
	 *
	 * @param int $user_id Member.
	 * @return array<string,mixed>|WP_Error
	 */
	public function cancel( int $user_id ) {
		$state = $this->status( $user_id );
		if ( ! $state['can_cancel'] ) {
			return 'deleting' === $state['status']
				? new WP_Error( 'buddynext_delete_not_cancellable', __( 'Your account is already being deleted, so it can no longer be cancelled.', 'buddynext' ), array( 'status' => 409 ) )
				: new WP_Error( 'buddynext_no_pending_deletion', __( 'No deletion is scheduled for this account.', 'buddynext' ), array( 'status' => 404 ) );
		}
		self::cancel_job( $user_id );
		$job = get_option( self::job_key( $user_id ) );
		delete_option( self::job_key( $user_id ) );
		$request_id = is_array( $job ) ? (int) ( $job['request'] ?? 0 ) : 0;
		if ( $request_id && self::own_request( $request_id, $user_id ) ) {
			wp_delete_post( $request_id, true );
		}
		self::unpause( $user_id );
		self::send_cancelled_email( $user_id );

		return array_merge( $this->status( $user_id ), array( 'message' => __( 'Your account is no longer scheduled for deletion.', 'buddynext' ) ) );
	}

	/**
	 * Give a paused member their account back.
	 *
	 * @param int $user_id Member.
	 * @return void
	 */
	private static function unpause( int $user_id ): void {
		delete_user_option( $user_id, self::PAUSE_OPTION );
		// Space invites held back while paused: joined now, unless the welcome wizard still settles them at its end.
		if ( ! buddynext_service( 'onboarding' )->is_required_for( $user_id ) ) {
			( new \BuddyNext\Spaces\SpaceInviteLinkService() )->settle_pending( $user_id );
		}

		/**
		 * Fires when a member's account is no longer paused for deletion.
		 *
		 * Every cache that follows the read rule listens: the member shows again.
		 *
		 * @since 1.3.6
		 *
		 * @param int $user_id Member.
		 */
		do_action( 'buddynext_account_unpaused', $user_id );
	}

	/**
	 * When the member's wait ends, or 0 when no deletion is scheduled on this site.
	 *
	 * @param int $user_id Member.
	 * @return int
	 */
	public static function delete_after( int $user_id ): int {
		// The site-prefixed meta key, read from the meta cache a list primes (get_user_option loads the whole user).
		return $user_id > 0 ? (int) get_user_meta( $user_id, self::pause_meta_key(), true ) : 0;
	}

	/**
	 * Whether the member is paused for deletion on this site.
	 *
	 * @param int $user_id Member.
	 * @return bool
	 */
	public static function is_paused( int $user_id ): bool {
		return self::delete_after( $user_id ) > 0;
	}

	/**
	 * The answer to a write aimed at a member paused for deletion (follow, connect): the same "Member not
	 * found" as for no such member, so nobody learns the account is waiting. Null when the member may be reached.
	 *
	 * @param int $target_id Member the write is aimed at.
	 * @param int $actor_id  Member writing.
	 * @return WP_Error|null
	 */
	public static function unreachable( int $target_id, int $actor_id ): ?WP_Error {
		if ( $target_id === $actor_id || ! self::is_paused( $target_id ) ) {
			return null;
		}
		return new WP_Error( 'buddynext_user_not_found', __( 'Member not found.', 'buddynext' ), array( 'status' => 404 ) );
	}

	/**
	 * The usermeta key of the pause marker on this site, for SQL.
	 *
	 * @return string
	 */
	public static function pause_meta_key(): string {
		global $wpdb;
		return $wpdb->get_blog_prefix() . self::PAUSE_OPTION;
	}

	/**
	 * What deleting does, in the site's words; with the date once scheduled.
	 *
	 * @param int $after When the wait ends, or 0 for the warning before it starts.
	 * @return string
	 */
	public static function notice( int $after = 0 ): string {
		if ( $after ) {
			return sprintf(
				/* translators: %s: the date the account is deleted. */
				__( 'Your account will be deleted on %s, with everything you posted here: your posts, comments, reactions, follows, connections, space memberships and profile. Spaces you own go to their longest-serving moderator or a site administrator. Payment records are kept for accounting. Until then it is paused: you can read but not post, and others can\'t see you. Changed your mind? Choose Cancel deletion before that date.', 'buddynext' ),
				\BuddyNext\Core\Dates::date_label( $after, (string) get_option( 'date_format' ) )
			);
		}
		$days = max( 1, (int) round( self::wait_seconds() / DAY_IN_SECONDS ) );
		return sprintf(
			/* translators: %d: number of days. */
			_n(
				'Your account is paused at once and deleted %d day later, with everything you posted here: your posts, comments, reactions, follows, connections, space memberships and profile. Spaces you own go to their longest-serving moderator or a site administrator. Payment records are kept for accounting. You can cancel any time before then.',
				'Your account is paused at once and deleted %d days later, with everything you posted here: your posts, comments, reactions, follows, connections, space memberships and profile. Spaces you own go to their longest-serving moderator or a site administrator. Payment records are kept for accounting. You can cancel any time before then.',
				$days,
				'buddynext'
			),
			$days
		);
	}

	/**
	 * Signed link that cancels the deletion, for the wait email; works signed out.
	 *
	 * @param int $user_id Member.
	 * @return string
	 */
	public static function cancel_url( int $user_id ): string {
		return add_query_arg(
			array(
				'action'  => 'buddynext_cancel_account_deletion',
				'user_id' => $user_id,
				'key'     => self::cancel_key( $user_id ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Refuse REST writes from a paused member on BuddyNext's own routes (Free and Pro),
	 * except the deletion, sign-out and own-device routes. Reads stay open. Other plugins'
	 * routes and core's are theirs to gate: a pause here is a pause in BuddyNext only.
	 *
	 * @param mixed           $response Response so far.
	 * @param mixed           $handler  Route handler (unused).
	 * @param WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public function paused_gate( $response, $handler, $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassBeforeLastUsed -- filter signature.
		unset( $handler );
		if ( is_wp_error( $response ) || ! $request instanceof WP_REST_Request || ! is_user_logged_in() ) {
			return $response;
		}
		$method = strtoupper( $request->get_method() );
		$route  = \BuddyNext\Core\RestRoute::normalize( $request );
		if ( in_array( $method, array( 'GET', 'HEAD', 'OPTIONS' ), true ) || ! preg_match( '#^/buddynext(?:-pro)?/v1(?:/|$)#', $route )
			|| ! self::is_paused( get_current_user_id() ) ) {
			return $response;
		}
		foreach ( self::PAUSED_WRITES as $pattern => $methods ) {
			if ( preg_match( $pattern, $route ) && in_array( $method, $methods, true ) ) {
				return $response;
			}
		}
		if ( \BuddyNext\Auth\RestHoldGate::removes_own_device( $request ) ) {
			return $response;
		}
		return new WP_Error(
			'buddynext_account_paused',
			__( 'Your account is waiting to be deleted, so it can\'t post or change anything. Choose Cancel deletion to use it again.', 'buddynext' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Cancel from the website, wp-admin (nonce) or the email (signed key, signed out).
	 *
	 * @return void
	 */
	public function handle_cancel_post(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the signed key or the nonce below is the check.
		$user_id = isset( $_REQUEST['user_id'] ) ? absint( $_REQUEST['user_id'] ) : get_current_user_id();
		$key     = isset( $_REQUEST['key'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['key'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( '' !== $key ) {
			if ( ! self::delete_after( $user_id ) || ! hash_equals( self::cancel_key( $user_id ), $key ) ) {
				wp_die( esc_html__( 'This link no longer cancels anything: the deletion was already cancelled or has started.', 'buddynext' ), '', array( 'response' => 410 ) );
			}
			// Opening the link only asks: mail scanners and link previews follow links.
			if ( 'POST' !== strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) ) ) {
				$ask    = __( 'Keep your account? This cancels its deletion.', 'buddynext' );
				$button = __( 'Cancel deletion', 'buddynext' );
				wp_die(
					'<p>' . esc_html( $ask ) . '</p><form method="post" action="' . esc_url( self::cancel_url( $user_id ) ) . '"><button type="submit" class="button button-primary">' . esc_html( $button ) . '</button></form>',
					esc_html__( 'Cancel account deletion', 'buddynext' ),
					array( 'response' => 200 )
				);
			}
		} else {
			check_admin_referer( 'buddynext_cancel_account_deletion_' . $user_id );
			if ( get_current_user_id() !== $user_id && ! current_user_can( 'edit_user', $user_id ) ) {
				wp_die( esc_html__( 'You can only cancel your own account deletion.', 'buddynext' ), '', array( 'response' => 403 ) );
			}
		}
		$result = $this->cancel( $user_id );
		if ( '' !== $key ) {
			if ( is_wp_error( $result ) ) {
				wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => 409 ) );
			}
			wp_die( esc_html__( 'Your account deletion is cancelled. Your account works again.', 'buddynext' ), esc_html__( 'Deletion cancelled', 'buddynext' ), array( 'response' => 200 ) );
		}
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ), '', array( 'back_link' => true ) );
		}
		// Back to the Users list the row action was on; the member has left the pending view.
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'users.php' ) );
		exit;
	}

	/**
	 * One step of a member's job. Before the wait ends it only re-arms itself.
	 *
	 * @param int|string $user_id Member.
	 * @param int|string $blog_id Site the deletion was asked on.
	 * @return void
	 */
	public function run_step( $user_id, $blog_id = 0 ): void {
		$user_id  = (int) $user_id;
		$blog_id  = (int) $blog_id;
		$switched = is_multisite() && $blog_id > 0 && get_current_blog_id() !== $blog_id;
		if ( $switched ) {
			switch_to_blog( $blog_id );
		}
		try {
			$this->step( $user_id );
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * The member's job state, or null when nothing is running.
	 *
	 * @param int $user_id Member.
	 * @return array{request:int,step:int,tries:int}|null
	 */
	public static function job( int $user_id ): ?array {
		$state = get_option( self::job_key( $user_id ) );
		return is_array( $state ) ? $state : null;
	}

	/**
	 * Members paused for deletion on this site, a page at a time, soonest first.
	 *
	 * @param int $page     1-based page.
	 * @param int $per_page Rows per page.
	 * @return array{ids:int[],total:int}
	 */
	public static function paused_members( int $page = 1, int $per_page = 20 ): array {
		$query = new \WP_User_Query(
			array(
				'meta_key' => self::pause_meta_key(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- indexed meta_key, one page.
				'orderby'  => 'meta_value_num',
				'order'    => 'ASC',
				'number'   => $per_page,
				'paged'    => max( 1, $page ),
				'fields'   => 'ID',
				'blog_id'  => 0,
			)
		);
		return array(
			'ids'   => array_map( 'intval', (array) $query->get_results() ),
			'total' => (int) $query->get_total(),
		);
	}

	/**
	 * Run one step: re-arm while waiting, else one purge slice, then finish.
	 *
	 * @param int $user_id Member.
	 * @return void
	 */
	private function step( int $user_id ): void {
		$state = self::job( $user_id );
		if ( null === $state ) {
			return; // Cancelled or finished.
		}
		$request_id = (int) ( $state['request'] ?? 0 );
		$after      = self::delete_after( $user_id );
		if ( ! $after ) {
			delete_option( self::job_key( $user_id ) ); // Cancelled.
			return;
		}
		// The owner may have pressed Erase on the request during the wait (core then marks
		// it completed): the deletion still goes ahead. Any other change stops the job but
		// never unpauses the account, whose data other plugins may already have erased.
		if ( ! self::own_request( $request_id, $user_id, true ) ) {
			delete_option( self::job_key( $user_id ) );
			self::log( $user_id, "request {$request_id} is no longer their confirmed Delete my account request. The account stays paused" );
			return;
		}
		if ( time() < $after ) {
			self::queue_at( $after, $user_id );
			return;
		}
		// Asked before every step, so nothing more is erased from an account finish() would refuse to delete.
		if ( get_userdata( $user_id ) ) {
			if ( ProfileController::is_self_delete_refused( $user_id ) ) {
				delete_option( self::job_key( $user_id ) );
				self::unpause( $user_id );
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( "BuddyNext account deletion of user {$user_id} stopped: they are an administrator now, and an administrator is never deleted this way. The account is unpaused and nothing more is deleted." );
				return;
			}
			if ( ! self::first_admin_id( $user_id ) ) {
				self::queue_at( time() + DAY_IN_SECONDS, $user_id );
				self::log( $user_id, 'there is no administrator to hand the site content to. Tried again in a day' );
				return;
			}
		}
		if ( (int) $state['tries'] >= self::STEP_TRIES || (int) $state['step'] > self::MAX_STEPS ) {
			delete_option( self::job_key( $user_id ) );
			self::log( $user_id, sprintf( 'step %d did not finish after %d tries. The account stays paused', (int) $state['step'], (int) $state['tries'] ) );
			return;
		}

		// Arm the retry first: a step killed midway runs again from where the purge stopped.
		++$state['tries'];
		update_option( self::job_key( $user_id ), $state, false );
		self::queue_at( time() + self::RETRY_AFTER * ( 2 ** ( (int) $state['tries'] - 1 ) ), $user_id );

		$slice = ( new MemberCleanupService() )->purge_slice( $user_id, 'delete' );
		if ( $slice['done'] && ! $this->finish( $request_id, $user_id ) ) {
			return; // The retry queued above runs it again; the job and the pause stay.
		}

		self::cancel_job( $user_id ); // This step finished: drop its retry.
		if ( ! $slice['done'] ) {
			$state['step']  = (int) $state['step'] + 1;
			$state['tries'] = 0;
			update_option( self::job_key( $user_id ), $state, false );
			self::queue_at( time() + self::gap(), $user_id );
			return;
		}
		delete_option( self::job_key( $user_id ) );
	}

	/**
	 * Delete the account (site content to the first administrator) and complete the request.
	 *
	 * @param int $request_id Core request id.
	 * @param int $user_id    Member.
	 * @return bool False when the account could not be deleted; the job retries.
	 */
	private function finish( int $request_id, int $user_id ): bool {
		$user = get_userdata( $user_id );
		if ( $user ) {
			$admin = self::first_admin_id( $user_id );
			if ( ! $admin || ProfileController::is_self_delete_refused( $user_id ) ) {
				self::log( $user_id, $admin ? 'an administrator is never deleted this way' : 'there is no administrator to hand the site content to' );
				return false;
			}
			/**
			 * Fires just before a member's account is deleted at the end of the wait.
			 *
			 * @since 1.3.6
			 *
			 * @param int $user_id  Member.
			 * @param int $admin_id Administrator who receives the member's other site content.
			 */
			do_action( 'buddynext_account_deletion_executing', $user_id, $admin );
			require_once ABSPATH . 'wp-admin/includes/user.php';
			// On a network only this site's membership goes; the account lives on elsewhere.
			$gone = is_multisite() ? remove_user_from_blog( $user_id, get_current_blog_id(), $admin ) : wp_delete_user( $user_id, $admin );
			if ( true !== $gone ) {
				self::log( $user_id, 'WordPress did not delete the account' );
				return false;
			}
			delete_user_option( $user_id, self::PAUSE_OPTION );
		}
		if ( 'request-confirmed' === get_post_status( $request_id ) ) {
			if ( ! function_exists( '_wp_privacy_completed_request' ) ) {
				require_once ABSPATH . 'wp-admin/includes/privacy-tools.php';
			}
			_wp_privacy_completed_request( $request_id );
		}
		return true;
	}

	/**
	 * Pause the member, queue the job for the end of the wait and send the email.
	 *
	 * @param int     $request_id Confirmed core request.
	 * @param WP_User $user       Member.
	 * @return void
	 */
	private function start_wait( int $request_id, WP_User $user ): void {
		$user_id = (int) $user->ID;
		$after   = time() + self::wait_seconds( $user_id );
		update_option(
			self::job_key( $user_id ),
			array(
				'request' => $request_id,
				'step'    => 1,
				'tries'   => 0,
			),
			false
		);
		update_user_option( $user_id, self::PAUSE_OPTION, $after );
		if ( ! self::queue_at( $after, $user_id ) ) {
			self::log( $user_id, 'the delete job could not be queued' );
		}
		self::send_wait_email( $user, $after );

		/**
		 * Fires when a member's account is paused for deletion.
		 *
		 * Every cache that follows the read rule listens: the member disappears for others.
		 * Pro turns off auto-renew here.
		 *
		 * @since 1.3.6
		 *
		 * @param int $user_id Member.
		 * @param int $after   When the wait ends (Unix time).
		 */
		do_action( 'buddynext_account_paused', $user_id, $after );
	}

	/**
	 * Who may ask: a real member, on a site that allows it, never an administrator.
	 *
	 * @param int $user_id Member.
	 * @return WP_User|WP_Error
	 */
	private function may_request( int $user_id ) {
		$user = get_userdata( $user_id );
		if ( ! $user instanceof WP_User ) {
			return new WP_Error( 'no_user', __( 'No account found.', 'buddynext' ), array( 'status' => 404 ) );
		}
		if ( ! ProfileController::deletion_allowed() ) {
			return new WP_Error( 'deletion_disabled', __( 'Account deletion is not available on this community.', 'buddynext' ), array( 'status' => 403 ) );
		}
		if ( ProfileController::is_self_delete_refused( $user_id ) ) {
			return new WP_Error( 'admin_cannot_self_delete', __( 'Administrators cannot delete their own account here.', 'buddynext' ), array( 'status' => 403 ) );
		}
		return $user;
	}

	/**
	 * The member's open Delete my account request, or a new one.
	 *
	 * An open erase request for the same address that is not the member's own (the
	 * owner filed it) is never adopted.
	 *
	 * @param WP_User $user Member.
	 * @return int|WP_Error
	 */
	private static function file_request( WP_User $user ) {
		$found = get_posts(
			array(
				'post_type'      => 'user_request',
				'post_name__in'  => array( 'remove_personal_data' ),
				'title'          => (string) $user->user_email,
				'post_status'    => array( 'request-pending', 'request-confirmed' ),
				'fields'         => 'ids',
				'posts_per_page' => 1,
				'no_found_rows'  => true,
			)
		);
		if ( $found ) {
			return self::own_request( (int) $found[0], (int) $user->ID )
				? (int) $found[0]
				: new WP_Error( 'buddynext_request_open', __( 'The site owner is already handling a request to erase this account\'s data.', 'buddynext' ), array( 'status' => 409 ) );
		}
		return wp_create_user_request(
			(string) $user->user_email,
			'remove_personal_data',
			array(
				self::REQUEST_FLAG     => true,
				self::REQUEST_USER_KEY => (int) $user->ID,
			)
		);
	}

	/**
	 * Whether a core request is this member's own Delete my account request.
	 *
	 * @param int  $request_id Core request id.
	 * @param int  $user_id    Member.
	 * @param bool $confirmed  Also require it confirmed (or completed by the owner's Erase).
	 * @return bool
	 */
	private static function own_request( int $request_id, int $user_id, bool $confirmed = false ): bool {
		$request = $request_id > 0 ? wp_get_user_request( $request_id ) : false;
		return $request
			&& 'remove_personal_data' === $request->action_name
			&& ! empty( $request->request_data[ self::REQUEST_FLAG ] )
			&& $user_id > 0
			&& (int) ( $request->request_data[ self::REQUEST_USER_KEY ] ?? 0 ) === $user_id
			&& ( ! $confirmed || in_array( $request->status, array( 'request-confirmed', 'request-completed' ), true ) );
	}

	/**
	 * Whether the password is asked for (an SSO-only site turns it off; the email link remains).
	 *
	 * @return bool
	 */
	public static function password_required(): bool {
		/**
		 * Filter whether account deletion re-verifies the account password.
		 *
		 * @since 1.1.6
		 *
		 * @param bool $required Default true.
		 */
		return (bool) apply_filters( 'buddynext_account_deletion_requires_password', true );
	}

	/**
	 * The 429 refusal.
	 *
	 * @return WP_Error
	 */
	private static function too_many(): WP_Error {
		return new WP_Error(
			'buddynext_rate_limited',
			__( 'Too many tries. Please wait an hour and try again.', 'buddynext' ),
			array(
				'status'      => 429,
				'retry_after' => HOUR_IN_SECONDS,
			)
		);
	}

	/**
	 * The one email after the wait starts: the date and a Cancel link.
	 *
	 * @param WP_User $user  Member.
	 * @param int     $after When the wait ends.
	 * @return void
	 */
	private static function send_wait_email( WP_User $user, int $after ): void {
		\BuddyNext\Notifications\EmailSender::in_recipient_locale(
			(int) $user->ID,
			static function () use ( $user, $after ): bool {
				$site = buddynext_site_name();
				return wp_mail(
					$user->user_email,
					/* translators: %s: site name. */
					sprintf( __( 'Your %s account will be deleted', 'buddynext' ), $site ),
					self::notice( $after ) . "\n\n"
						/* translators: %s: cancel link. */
						. sprintf( __( 'To keep your account, cancel the deletion: %s', 'buddynext' ), self::cancel_url( (int) $user->ID ) )
				);
			}
		);
	}

	/**
	 * The email after a deletion is cancelled, from any entry point.
	 *
	 * @param int $user_id Member.
	 * @return void
	 */
	private static function send_cancelled_email( int $user_id ): void {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}
		\BuddyNext\Notifications\EmailSender::in_recipient_locale(
			$user_id,
			static function () use ( $user ): bool {
				$site = buddynext_site_name();
				return wp_mail(
					$user->user_email,
					/* translators: %s: site name. */
					sprintf( __( 'Your %s account deletion was cancelled', 'buddynext' ), $site ),
					__( 'Your account deletion was cancelled. Your account and everything you posted stay as they were.', 'buddynext' ) . "\n\n"
						/* translators: %s: lost password link. */
						. sprintf( __( 'If this wasn\'t you, change your password now: %s', 'buddynext' ), wp_lostpassword_url() )
				);
			}
		);
	}

	/**
	 * Key of the signed cancel link; it stops working once the deletion is cancelled or rescheduled.
	 *
	 * @param int $user_id Member.
	 * @return string
	 */
	private static function cancel_key( int $user_id ): string {
		return wp_hash( 'buddynext-cancel-deletion|' . $user_id . '|' . self::delete_after( $user_id ) );
	}

	/**
	 * The first administrator other than the member.
	 *
	 * @param int $exclude Member.
	 * @return int
	 */
	private static function first_admin_id( int $exclude ): int {
		$ids = get_users(
			array(
				'role'    => 'administrator',
				'exclude' => array( $exclude ),
				'number'  => 1,
				'orderby' => 'ID',
				'order'   => 'ASC',
				'fields'  => 'ID',
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}

	/**
	 * Gap between steps, in seconds.
	 *
	 * @return int
	 */
	private static function gap(): int {
		/**
		 * Filter the gap between two steps of a member's deletion job.
		 *
		 * @since 1.3.6
		 *
		 * @param int $seconds Default 5.
		 */
		return max( 0, (int) apply_filters( 'buddynext_account_delete_gap', 5 ) );
	}

	/**
	 * Queue the member's one pending step at a time.
	 *
	 * @param int $timestamp When.
	 * @param int $user_id   Member.
	 * @return bool
	 */
	private static function queue_at( int $timestamp, int $user_id ): bool {
		self::cancel_job( $user_id );
		$args = array( $user_id, get_current_blog_id() );
		if ( function_exists( 'as_schedule_single_action' ) ) {
			return (bool) as_schedule_single_action( max( time(), $timestamp ), self::STEP_HOOK, $args, CronScheduler::GROUP );
		}
		return true === wp_schedule_single_event( max( time(), $timestamp ), self::STEP_HOOK, $args );
	}

	/**
	 * Drop the member's pending step.
	 *
	 * @param int $user_id Member.
	 * @return void
	 */
	private static function cancel_job( int $user_id ): void {
		$args = array( $user_id, get_current_blog_id() );
		CronScheduler::cancel( self::STEP_HOOK, $args, CronScheduler::GROUP );
		wp_clear_scheduled_hook( self::STEP_HOOK, $args );
	}

	/**
	 * Option key of the member's job state.
	 *
	 * @param int $user_id Member.
	 * @return string
	 */
	private static function job_key( int $user_id ): string {
		return self::JOB_PREFIX . $user_id;
	}

	/**
	 * Log a stopped deletion with where the owner finishes it.
	 *
	 * @param int    $user_id Member.
	 * @param string $why     What stopped it.
	 * @return void
	 */
	private static function log( int $user_id, string $why ): void {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log( "BuddyNext account deletion of user {$user_id} stopped: {$why}. Finish it in Tools > Erase Personal Data, then delete the user in Users." );
	}
}
