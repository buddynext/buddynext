<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming.
/**
 * Onboarding listener.
 *
 * Schedules and handles post-registration nudge emails. A 24-hour and a
 * 72-hour Action Scheduler single action are scheduled for every new user at
 * registration time (Action Scheduler keeps its own indexed store, so this
 * scales past the autoloaded WP-Cron option). Both are cancelled when the user
 * completes the onboarding flow, and the shared handler skips users who have
 * already finished onboarding.
 *
 * @package BuddyNext\Onboarding
 */

declare( strict_types=1 );

namespace BuddyNext\Onboarding;

use BuddyNext\Contracts\ListenerInterface;

/**
 * Registers onboarding nudge hooks and routes them to the email system.
 */
class OnboardingListener implements ListenerInterface {

	/**
	 * User meta: until when (Unix time) "Not now" hides the finish-setup prompt.
	 */
	public const PROMPT_SNOOZE_META = 'bn_onboarding_prompt_until';

	/**
	 * Partner blocks whose page is a form or a payment.
	 */
	private const FORM_BLOCKS = array(
		'listora/listing-submission',
		'listora-pro/credit-purchase',
		'listora-pro/post-need',
		'wp-career-board/job-form',
		'wp-career-board/job-form-simple',
		'wcb/resume-form',
		'wcb/resume-form-simple',
		'eventonomy/event-editor',
	);

	/**
	 * How long "Not now" hides the prompt: the day, like the 24-hour nudge email.
	 */
	public const PROMPT_SNOOZE = DAY_IN_SECONDS;

	/**
	 * Register all onboarding event hook listeners.
	 *
	 * Called once during Plugin::init(), after the service container is
	 * bootstrapped, so buddynext_service() is available to every handler.
	 */
	public function register(): void {
		// The no-script way out of the wizard: a plain form post that skips it (the steps themselves need JavaScript).
		add_action( 'admin_post_bn_onboarding_skip', array( $this, 'handle_skip' ) );
		// "Not now" on the finish-setup prompt (a plain form post, so it works without JavaScript).
		add_action( 'admin_post_bn_onboarding_snooze', array( $this, 'handle_snooze' ) );
		// Onboarding goes live on the Features save that turns it on, and at the latest when a
		// member registers: stamp the cut-off before any gate can read a missing one.
		add_action( 'add_option_buddynext_features', array( $this, 'stamp_gate_on_features_save' ), 10, 0 );
		add_action( 'update_option_buddynext_features', array( $this, 'stamp_gate_on_features_save' ), 10, 0 );
		add_action( 'user_register', array( $this, 'stamp_gate_on_register' ), 1, 1 );
		add_action( 'user_register', array( $this, 'reconcile_invites_on_register' ), 16, 1 );
		// Schedule the two onboarding nudges the moment the member registers, each as
		// an Action Scheduler single action due at its offset (card 10264295353).
		// Action Scheduler stores them in its own indexed tables, so 200k signups do
		// NOT grow the autoloaded WP-Cron option the way the retired per-user
		// wp_schedule_single_event() calls did.
		add_action( 'user_register', array( $this, 'enqueue_nudges' ), 17, 1 );
		add_action( 'buddynext_network_user_joined', array( $this, 'enqueue_nudges' ), 17, 1 );
		add_action( 'buddynext_onboarding_completed', array( $this, 'on_onboarding_completed_cancel_nudges' ), 10, 1 );
		// The per-user nudge hooks. Action Scheduler fires these with array( $user_id );
		// pre-1.2.0 WP-Cron single events fire the same hooks until they age out.
		add_action( 'bn_onboarding_nudge_24h', array( $this, 'handle_onboarding_nudge' ), 10, 1 );
		add_action( 'bn_onboarding_nudge_72h', array( $this, 'handle_onboarding_nudge' ), 10, 1 );
		add_action( 'template_redirect', array( $this, 'maybe_redirect_to_onboarding' ), 5 );
		add_action( 'buddynext_async_send_invite_email', array( $this, 'handle_async_invite_email' ), 10, 1 );
	}

	/**
	 * Stamp the onboarding cut-off when a Features save leaves onboarding on.
	 *
	 * @return void
	 */
	public function stamp_gate_on_features_save(): void {
		OnboardingService::stamp_gate_since( time() );
	}

	/**
	 * Stamp a missing onboarding cut-off no later than this member's registration.
	 *
	 * So the member who registers first after onboarding went live must onboard. A
	 * member created with an older date (an import) counts as existing and is not
	 * allowed to move the cut-off back over members who registered since.
	 *
	 * @param int $user_id New member.
	 * @return void
	 */
	public function stamp_gate_on_register( int $user_id ): void {
		$user = get_userdata( $user_id );
		if ( $user ) {
			OnboardingService::stamp_gate_since( max( (int) strtotime( (string) $user->user_registered . ' UTC' ), time() - MINUTE_IN_SECONDS ) );
		}
	}

	/**
	 * Action Scheduler group shared with the rest of BuddyNext's jobs.
	 */
	private const NUDGE_GROUP = 'buddynext';

	/**
	 * Seconds from now for a restored nudge whose original moment has passed.
	 */
	private const RESTORE_DELAY = 5 * MINUTE_IN_SECONDS;

	/**
	 * The two per-user nudge hooks, keyed by delay from registration.
	 *
	 * @return array<string,int> hook => seconds after registration it is due.
	 */
	private function nudge_hooks(): array {
		return array(
			'bn_onboarding_nudge_24h' => DAY_IN_SECONDS,
			'bn_onboarding_nudge_72h' => 3 * DAY_IN_SECONDS,
		);
	}

	/**
	 * Schedule a member's two onboarding nudges (24h, 72h) at registration.
	 *
	 * Each becomes an Action Scheduler single action carrying array( $user_id ),
	 * deduped against a pending action so a repeated user_register never
	 * double-schedules. Action Scheduler owns the timing, batching and its own
	 * indexed store — there is no BuddyNext queue table and no sweep. Card
	 * 10264295353.
	 *
	 * @param int $user_id Newly-registered user.
	 * @return void
	 */
	public function enqueue_nudges( int $user_id ): void {
		if ( buddynext_is_network_provisioning() ) {
			return;
		}
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}

		// Action Scheduler no-ops (with a _doing_it_wrong) when a single action is
		// scheduled BEFORE it boots on init. A user created that early — an importer
		// or SSO plugin registering users on plugins_loaded — would otherwise get no
		// nudges at all (the retired wp_schedule_single_event worked at any hook
		// depth). Defer to action_scheduler_init when AS has not booted yet; in the
		// normal case (registration well after init) it has, so schedule immediately.
		//
		// SCOPE, so the next reader does not over-trust this defer: it only rescues a
		// signup that lands after register() has attached this user_register listener
		// (Plugin::init(), on the `init` hook) but before AS finishes booting — i.e.
		// roughly plugins_loaded:15 -> init:1. A user created EARLIER than register()
		// runs (muplugins_loaded, or an early plugins_loaded before this plugin inits)
		// never fires enqueue_nudges() at all, so it gets no nudge. That is the
		// owner-accepted ceiling of the two-single-actions-per-signup design (card
		// 10264295353); widen it only by registering user_register earlier, not here.
		\BuddyNext\Core\CronScheduler::when_ready(
			function () use ( $user_id ) {
				$this->schedule_nudges( $user_id );
			}
		);
	}

	/**
	 * Schedule the two per-user nudge actions, deduped against a pending action.
	 *
	 * Split from enqueue_nudges() so it can run either immediately or deferred to
	 * action_scheduler_init without duplicating the scheduling logic.
	 *
	 * @param int $user_id Newly-registered user.
	 * @return void
	 */
	private function schedule_nudges( int $user_id ): void {
		$args = array( $user_id );
		foreach ( $this->nudge_hooks() as $hook => $offset ) {
			if ( false !== \BuddyNext\Core\CronScheduler::next_run( $hook, $args, self::NUDGE_GROUP ) ) {
				continue; // Already pending for this member.
			}
			as_schedule_single_action( time() + $offset, $hook, $args, self::NUDGE_GROUP );
		}
	}

	/**
	 * Put back the nudges a deactivation cancelled, for members still inside the window.
	 *
	 * Deactivating cancels every pending nudge. Runs from CronScheduler::schedule_events()
	 * while the after-activation flag is set (the first scheduling request after an
	 * activation or update: cron runner, wp-admin page, WP-CLI), never on a front-end
	 * request, for members who registered in the last 72 hours and still owe the wizard.
	 *
	 * @return void
	 */
	public function restore_nudges(): void {
		// ponytail: newest 500 sign-ups of the last 72h; a community with more sign-ups than that
		// in three days gets the rest from ensure_nudges() when each member reaches the wizard.
		$user_ids = get_users(
			array(
				'fields'     => 'ID',
				'number'     => 500,
				'orderby'    => 'registered',
				'order'      => 'DESC',
				'date_query' => array(
					array(
						'after'  => gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS ),
						'column' => 'user_registered',
					),
				),
			)
		);
		cache_users( array_map( 'intval', $user_ids ) ); // One query for the users and their meta, not one per member.
		foreach ( $user_ids as $user_id ) {
			$this->ensure_nudges( (int) $user_id );
		}
	}

	/**
	 * Schedule a member's nudges once, if they still owe the wizard and never had them.
	 *
	 * "Once" is read from Action Scheduler itself: a nudge that is pending, running, sent
	 * or failed is never scheduled again; only a cancelled one (deactivation) is replaced.
	 * Only inside the nudge window (registration + the last nudge's offset): the daily prune
	 * deletes sent nudge rows after 7 days, so outside the window "no row" cannot mean
	 * "never nudged", and a member past it is never nudged again. Each nudge keeps its
	 * original moment (registration + 24h / 72h); one whose moment has passed counts from now.
	 *
	 * @param int $user_id Member ID.
	 * @return void
	 */
	public function ensure_nudges( int $user_id ): void {
		if ( $user_id <= 0 || ! function_exists( 'as_get_scheduled_actions' ) || ! did_action( 'action_scheduler_init' )
			|| ! buddynext_service( 'onboarding' )->is_required_for( $user_id ) ) {
			return;
		}
		$user       = get_userdata( $user_id );
		$registered = $user ? (int) strtotime( (string) $user->user_registered . ' UTC' ) : 0;
		$hooks      = $this->nudge_hooks();
		if ( $registered + max( $hooks ) <= time() ) {
			return; // Past the window: nudged at signup (1.2.9 behaviour), never again.
		}
		// "No row" means "never nudged" only while a sent nudge's row is still kept: with
		// the retention filter at 1 or 2 days a sent 24h nudge is deleted inside the window.
		if ( $registered + \BuddyNext\Core\LogRetentionService::finished_retention_days() * DAY_IN_SECONDS <= time() ) {
			return;
		}
		$args = array( $user_id );
		foreach ( $hooks as $hook => $offset ) {
			$had = \BuddyNext\Core\CronScheduler::find(
				array(
					'hook'     => $hook,
					'args'     => $args,
					'group'    => self::NUDGE_GROUP,
					'status'   => array( 'pending', 'in-progress', 'complete', 'failed' ),
					'per_page' => 1,
				),
				'ids'
			);
			if ( array() !== $had ) {
				continue;
			}
			// A nudge whose moment has passed (it was canceled, never sent) goes out shortly,
			// so the 24h mail still comes before the 72h one.
			as_schedule_single_action( max( $registered + $offset, time() + self::RESTORE_DELAY ), $hook, $args, self::NUDGE_GROUP );
		}
	}

	/**
	 * Action Scheduler callback: send a deferred invite email.
	 *
	 * InviteService::create() enqueues this (one per invite) so a bulk/CSV import
	 * never blocks the request on a loop of synchronous wp_mail() calls.
	 *
	 * @param mixed $invite Invite id; a 1.2.x job carries the full payload array
	 *                      (kept for queued copies, removed in 1.4.0).
	 * @return void
	 */
	public function handle_async_invite_email( $invite ): void {
		if ( is_numeric( $invite ) && (int) $invite > 0 ) {
			$invite = array( 'id' => (int) $invite );
		}
		if ( is_array( $invite ) ) {
			( new InviteService() )->deliver_invite_email( $invite );
		}
	}

	/**
	 * Send un-onboarded members to the welcome wizard on their next front-end view.
	 *
	 * The self-registration flow redirects to the wizard directly, but
	 * admin-created members, the email-verify flow, and ordinary logins never
	 * pass through it. This front-end gate is the canonical trigger: when the
	 * `onboarding` feature is enabled (FeatureRegistry — the authoritative
	 * toggle) and a logged-in member has not yet finished (or skipped) the
	 * wizard, the first non-onboarding front-end page view is redirected to it.
	 *
	 * Skipping the wizard marks it complete (OnboardingService::skip), so a
	 * dismissed wizard never loops back here.
	 *
	 * @return void
	 */
	public function maybe_redirect_to_onboarding(): void {
		// Front-end GET views only — never admin, AJAX, REST, cron, or feeds.
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || is_feed() ) {
			return;
		}
		if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'GET' !== strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) ) {
			return;
		}

		if ( ! is_user_logged_in() || ! function_exists( 'buddynext_service' ) ) {
			return;
		}

		$user_id = get_current_user_id();

		// The substantive "is onboarding required for this member" decision —
		// feature enabled, not yet complete, and not grandfathered — lives in one
		// place (OnboardingService::is_required_for) so the REST join gate enforces
		// it identically. Only navigation-specific bails (hub/2FA/loop) remain here.
		if ( ! buddynext_service( 'onboarding' )->is_required_for( $user_id ) ) {
			return;
		}

		// Never redirect when the member is already on the onboarding wizard or
		// inside the auth flow (login / signup / email verify), to avoid loops.
		$hub = (string) get_query_var( 'bn_hub', '' );
		if ( in_array( $hub, array( 'onboarding', 'auth' ), true ) ) {
			return;
		}

		// Yield to a pending 2FA enrolment hold.
		//
		// TwoFactorService::enforce_enrolment() (template_redirect:7) holds a
		// member whose role requires 2FA on the settings screen until they enrol,
		// and exempts /settings so it does not loop on its own destination. This
		// gate runs first (priority 5) and used to redirect that very destination
		// to the wizard, so the two bounced forever: /settings -> /onboarding ->
		// /settings, and the member saw a dead redirect loop instead of either
		// screen. Each gate was individually loop-safe; together they were not.
		//
		// A gate must never hijack another gate's destination, and a security hold
		// outranks a welcome wizard - so onboarding stands down entirely while the
		// hold is live. Once 2FA is enrolled the hold clears and this gate resumes
		// on the next request, so the member still sees the wizard, just after the
		// thing that was actually blocking them.
		$user_obj_2fa = wp_get_current_user();
		if ( $user_obj_2fa instanceof \WP_User
			&& \BuddyNext\Auth\TwoFactorService::is_required_for( $user_obj_2fa )
			&& ! \BuddyNext\Auth\TwoFactorService::is_enabled( (int) $user_obj_2fa->ID )
		) {
			return;
		}

		// Yield to an add-on's hold (Pro "Paying members only"): the member is
		// sent to the plans page first and meets the wizard once the hold clears.
		if ( null !== \BuddyNext\Auth\MemberHold::get( $user_id ) ) {
			return;
		}

		$onboarding_url = \BuddyNext\Core\PageRouter::onboarding_url();

		// Loop guard for the edge case where the onboarding hub is the site's
		// static front page (bn_hub may be empty until dispatch resolves it):
		// bail when the current request path already matches the wizard path.
		$current_path    = isset( $_SERVER['REQUEST_URI'] ) ? wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : '';
		$onboarding_path = wp_parse_url( $onboarding_url, PHP_URL_PATH );
		if ( is_string( $current_path ) && is_string( $onboarding_path ) && untrailingslashit( $current_path ) === untrailingslashit( $onboarding_path ) ) {
			return;
		}

		/**
		 * Filter whether the current request should be redirected to onboarding.
		 *
		 * Returning false lets a specific route opt out of the welcome wizard
		 * gate without disabling the feature globally.
		 *
		 * @since 1.3.5 True only on BuddyNext's own pages. Another plugin's page (a shop checkout, a listing
		 *              or job form) stays open with the prompt, so a purchase is never cut short.
		 *
		 * @param bool $should_redirect Whether to redirect to the wizard.
		 * @param int  $user_id         The logged-in member's user ID.
		 * @param string $hub           The active bn_hub for this request.
		 */
		if ( ! (bool) apply_filters( 'buddynext_onboarding_should_redirect', '' !== $hub, $user_id, $hub ) ) {
			// The page stays open; the member is invited to finish, not sent away.
			$this->offer_prompt( $user_id, $onboarding_url );
			return;
		}

		$this->remember_requested_page( $user_id );
		wp_safe_redirect( $onboarding_url );
		exit;
	}

	/**
	 * Keep the page the member asked for (a Space link they logged in to reach); the
	 * end of the wizard sends them there (OnboardingController::completion_destination).
	 * The front page is no destination, favicon/robots/404 hits are not pages, and a
	 * link prefetch (instant.page, WP Rocket) is not the member asking for the page.
	 *
	 * @param int $user_id Member.
	 * @return void
	 */
	private function remember_requested_page( int $user_id ): void {
		$requested = \BuddyNext\Core\PageRouter::first_page(); // With its query: /members/?type=coach is not the bare hub.
		if ( ! is_404() && ! is_robots() && ! is_favicon() && trailingslashit( $requested ) !== trailingslashit( home_url() )
			&& \BuddyNext\Profile\ProfileService::request_is_a_page_visit() ) {
			\BuddyNext\Auth\AuthController::remember_signup_return( $user_id, $requested );
		}
	}

	/**
	 * On a page that opted out of the redirect, show a small "Finish setting up your
	 * profile" prompt (Continue / Not now) instead, unless the member chose Not now
	 * within the last day. Continue opens the wizard, which returns here at the end.
	 *
	 * @param int    $user_id        Member.
	 * @param string $onboarding_url The wizard.
	 * @return void
	 */
	private function offer_prompt( int $user_id, string $onboarding_url ): void {
		// Waiting for approval: the wizard is not open to them yet.
		if ( ( new \BuddyNext\Auth\ApprovalGuard() )->is_pending( $user_id ) ) {
			return;
		}
		if ( (int) get_user_meta( $user_id, self::PROMPT_SNOOZE_META, true ) > time() || ! \BuddyNext\Profile\ProfileService::request_is_a_page_visit() ) {
			return;
		}

		/**
		 * Filter whether this page shows the "Finish setting up your profile"
		 * prompt. Return false to hold it on a page where it would get in the way
		 * (a lesson player, a checkout step); it shows on the member's next page.
		 *
		 * @since 1.3.4
		 * @since 1.3.5 False by default on a cart, a checkout and a page that is a form.
		 *
		 * @param bool $show    Whether to show the prompt here.
		 * @param int  $user_id The logged-in member's user ID.
		 */
		if ( ! (bool) apply_filters( 'buddynext_onboarding_show_prompt', ! self::is_task_page(), $user_id ) ) {
			return;
		}

		$this->remember_requested_page( $user_id );
		add_action(
			'wp_enqueue_scripts',
			static function (): void {
				wp_enqueue_style( 'bn-onboarding-prompt', BUDDYNEXT_URL . 'assets/css/bn-onboarding-prompt.css', array( 'bn-base' ), BUDDYNEXT_VERSION );
			}
		);
		add_action(
			'wp_footer',
			static function () use ( $onboarding_url ): void {
				$bn_prompt_continue = $onboarding_url;
				include BUDDYNEXT_DIR . 'templates/onboarding/prompt.php';
			}
		);
	}

	/**
	 * Whether the member is paying or filling in a long form here, where a floating card would be in the way.
	 *
	 * @return bool
	 */
	private static function is_task_page(): bool {
		foreach ( array( 'is_cart', 'is_checkout', 'edd_is_checkout' ) as $shop_page ) {
			if ( function_exists( $shop_page ) && $shop_page() ) {
				return true;
			}
		}
		// Eventonomy's create and edit form is a section of its dashboard page, so no block of its own names it.
		if ( 'create' === sanitize_key( wp_unslash( $_GET['evnm_section'] ?? '' ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which page this is, nothing is written.
			return true;
		}
		foreach ( self::FORM_BLOCKS as $block ) {
			if ( is_singular() && has_block( $block, get_queried_object_id() ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * "Not now": hide the finish-setup prompt for PROMPT_SNOOZE, then go back to the page.
	 *
	 * @return void
	 */
	public function handle_snooze(): void {
		check_admin_referer( 'bn_onboarding_snooze' );
		$user_id = get_current_user_id();
		if ( $user_id > 0 ) {
			update_user_meta( $user_id, self::PROMPT_SNOOZE_META, time() + self::PROMPT_SNOOZE );
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : home_url( '/' ) );
		exit;
	}

	/**
	 * Reconcile any pending email invitation when an invited address registers.
	 *
	 * Catches the registration paths that don't carry the invite token (direct
	 * sign-up, admin-created account, social login) — the token path already flips
	 * its specific invite in AuthController. Delegates to InviteService, which keys on
	 * the indexed email column. See InviteService::mark_registered_by_email().
	 *
	 * @param int $user_id Newly registered user ID.
	 * @return void
	 */
	public function reconcile_invites_on_register( int $user_id ): void {
		$user = get_userdata( $user_id );
		if ( $user && '' !== (string) $user->user_email ) {
			( new InviteService() )->mark_registered_by_email( (string) $user->user_email );
		}
	}

	/**
	 * Cancel pending nudge emails when a user completes onboarding.
	 *
	 * @param int $user_id User who completed onboarding.
	 */
	public function on_onboarding_completed_cancel_nudges( int $user_id ): void {
		$args = array( (int) $user_id );
		foreach ( array_keys( $this->nudge_hooks() ) as $hook ) {
			// Pre-1.2.0 WP-Cron single events, until they age out.
			wp_clear_scheduled_hook( $hook, $args );
			// The Action Scheduler single actions scheduled at registration — they
			// would no-op now that the member has onboarded, so drop them.
			\BuddyNext\Core\CronScheduler::cancel( $hook, $args, self::NUDGE_GROUP );
		}
	}

	/**
	 * Send an onboarding nudge email if the user has not yet completed onboarding.
	 *
	 * Shared handler for both the 24h and 72h nudge cron hooks. Bails early
	 * when the user has already finished onboarding so no duplicate emails are sent.
	 *
	 * @param int $user_id User ID to nudge.
	 */
	public function handle_onboarding_nudge( int $user_id ): void {
		if ( ! function_exists( 'buddynext_service' ) ) {
			return;
		}

		if ( buddynext_service( 'onboarding' )->is_complete( $user_id ) ) {
			return;
		}

		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}

		buddynext_service( 'email_sender' )->send(
			$user_id,
			'bn.onboarding_nudge',
			array(
				'recipient_name' => $user->display_name,
				'onboarding_url' => \BuddyNext\Core\PageRouter::onboarding_url(),
			)
		);
	}

	/**
	 * Skip the wizard from a plain form post (the member's own session, nonce checked), then land on
	 * the same destination as the REST finish and skip (OnboardingService::completion_destination()).
	 *
	 * @return void
	 */
	public function handle_skip(): void {
		check_admin_referer( 'bn_onboarding_skip' );
		$user_id = get_current_user_id();
		if ( $user_id > 0 ) {
			buddynext_service( 'onboarding' )->finish( $user_id );
		}
		wp_safe_redirect( OnboardingService::completion_destination( $user_id ) );
		exit;
	}
}
