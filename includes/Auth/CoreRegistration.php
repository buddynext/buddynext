<?php
/**
 * The WordPress core registration form, brought under BuddyNext's policy.
 *
 * BuddyNext force-enabled wp-login.php?action=register and then protected none
 * of it: no captcha, no honeypot, no time-trap, no rate limit, no allowed-domain
 * check, and in invite-only mode no invite requirement. Everything the owner
 * configured in Settings governed exactly one of the doors into their community.
 *
 * Two things are fixed here.
 *
 * 1. We are a plugin, not a SaaS. BuddyNext must not overwrite a decision the
 *    owner made on their own site. `closed` is now a real registration mode, and
 *    an owner who closes registration finds it still closed.
 *
 * 2. By default BuddyNext is the only front door and the core form redirects to
 *    it. An owner may re-enable the core form — some sites have other plugins
 *    hooking register_form — and when they do, it still passes through the shared
 *    gate. The choice is which signup UI, never whether the owner's policy applies.
 *
 * @package BuddyNext\Auth
 */

declare( strict_types=1 );

namespace BuddyNext\Auth;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Governs wp-login.php?action=register.
 */
class CoreRegistration {

	/**
	 * Option: may the WordPress core registration form be used at all?
	 */
	public const OPT_ALLOW = 'buddynext_allow_core_registration';

	/**
	 * Admin-post action that reconciles users_can_register to the BuddyNext mode.
	 */
	private const ACTION_RECONCILE = 'buddynext_reconcile_registration';

	/**
	 * Emails that passed the policy in this request and have no account yet.
	 *
	 * @var array<string,true>
	 */
	private array $cleared = array();

	/**
	 * Wire the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'login_form_register', array( $this, 'maybe_redirect_to_buddynext' ) );
		// Multisite's own sign-up page. Logged-in members keep it: there it is where
		// they create a site, which BuddyNext's sign-up does not do.
		add_action( 'before_signup_header', array( $this, 'maybe_redirect_network_signup' ) );
		add_filter( 'registration_errors', array( $this, 'apply_policy' ), 10, 3 );
		// Before the listeners that list or welcome a new member.
		add_action( 'user_register', array( $this, 'hold_new_signup' ), 1 );
		// A network's public signup (wp-signup.php) never reaches registration_errors, so the
		// same policy has to be asked there too, or opening the network option would bypass it.
		add_filter( 'wpmu_validate_user_signup', array( $this, 'apply_network_policy' ) );

		// Mirror the registration mode onto WP core's users_can_register. This used
		// to live in Admin\Settings, so it only ran inside wp-admin — a mode set by
		// WP-CLI or by code never reached the core flag.
		add_action( 'update_option_buddynext_reg_mode', array( $this, 'sync_core_registration' ), 10, 2 );
		add_action( 'add_option_buddynext_reg_mode', array( $this, 'sync_core_registration' ), 10, 2 );

		// The mirror only fires when the mode CHANGES, so the two can drift: another
		// plugin (or Settings -> General) flips users_can_register and nothing ever
		// reconciles it. reg_mode=open + users_can_register=0 means every signup is
		// refused while the owner sees "Open" selected — silent lost registrations.
		// Surface the mismatch and offer to fix it; do NOT force-write it back, which
		// is the override this class exists to have stopped doing.
		add_action( 'admin_notices', array( $this, 'render_desync_notice' ) );
		add_action( 'admin_post_' . self::ACTION_RECONCILE, array( $this, 'handle_reconcile' ) );

		// The other way registration config lies to the owner: terms consent switched on
		// with no terms page behind it.
		add_action( 'admin_notices', array( $this, 'render_terms_notice' ) );

		// Listora offers "Create account" whatever WordPress's switch says and leaves the
		// call to its documented filters; on a BuddyNext community, sign-up is ours to answer.
		add_filter( 'wb_listora_login_modal_register_url', array( self::class, 'signup_offer_url' ) );
		add_filter( 'wb_listora_submission_register_url', array( self::class, 'signup_offer_url' ) );

		// Learnomy's sign-up is independent of ours (owner rule: a paying student is never stopped),
		// unless the owner hands the whole way in to BuddyNext with learnomy_follow_community_flow.
		add_filter( 'learnomy_account_fields_validate', array( $this, 'apply_policy_to_learnomy' ), 99, 3 );
		add_filter( 'learnomy_student_registration_enabled', array( self::class, 'learnomy_signup_open' ), 99 );
		add_filter( 'learnomy_instructor_registration_enabled', array( self::class, 'learnomy_signup_open' ), 99 );
	}

	/**
	 * Whether the owner has put Learnomy's sign-up under the community's rules.
	 *
	 * @since 1.3.5
	 *
	 * @return bool
	 */
	private static function runs_learnomy_signup(): bool {
		return function_exists( '\Learnomy\follows_community_flow' ) && \Learnomy\follows_community_flow();
	}

	/**
	 * Learnomy's own sign-up forms close when strangers cannot join the community.
	 *
	 * @since 1.3.5
	 *
	 * @param bool $enabled Learnomy's own answer.
	 * @return bool
	 */
	public static function learnomy_signup_open( $enabled ): bool {
		return (bool) $enabled && ( ! self::runs_learnomy_signup() || RegistrationPolicy::public_signup_open() );
	}

	/**
	 * Ask the community's sign-up rules before Learnomy makes an account.
	 *
	 * @since 1.3.5
	 *
	 * @param true|WP_Error    $valid   Learnomy's answer so far.
	 * @param \WP_REST_Request $request The sign-up request.
	 * @param string           $context The form: registration_student, registration_instructor or account.
	 * @return true|WP_Error
	 */
	public function apply_policy_to_learnomy( $valid, $request, $context = '' ) {
		if ( is_wp_error( $valid ) || ! str_starts_with( (string) $context, 'registration_' ) || ! self::runs_learnomy_signup() ) {
			return $valid;
		}
		$errors = $this->apply_policy( new WP_Error(), (string) $request->get_param( 'username' ), (string) $request->get_param( 'email' ) );
		return $errors->has_errors() ? $errors : $valid;
	}

	/**
	 * A partner plugin's sign-up link, or '' (drop it) when strangers cannot sign up.
	 *
	 * @since 1.3.4
	 *
	 * @param string $url Sign-up URL the partner resolved.
	 * @return string
	 */
	public static function signup_offer_url( $url ): string {
		return RegistrationPolicy::public_signup_open() ? (string) $url : '';
	}

	/**
	 * Warn when terms consent is required but there is no terms page to consent TO.
	 *
	 * This is the DEFAULT state of a fresh install: `buddynext_require_terms` defaults on
	 * and `buddynext_terms_page_id` defaults to 0. Until this was fixed, every member was
	 * made to tick "I agree to the Terms of Service" against a link that went nowhere.
	 *
	 * RegistrationPolicy now declines to enforce a gate with nothing behind it, so signups
	 * are not blocked — but the owner MUST be told, or they believe they have a consent
	 * record they do not have. Silently not-enforcing is the same trap as silently
	 * enforcing; the only honest option is to say so.
	 *
	 * @since 1.0.8
	 *
	 * @return bool True when consent is demanded with no page behind it.
	 */
	public static function has_terms_gap(): bool {
		// Only when the owner ASKED for consent and gave us nothing to point at.
		if ( ! (bool) get_option( 'buddynext_require_terms', RegistrationPolicy::terms_default() ) ) {
			return false;
		}

		// Unreadable counts too: RegistrationPolicy drops the gate for a draft, private,
		// trashed or password-protected page, so the owner must hear about it the same way.
		return '' === RegistrationPolicy::legal_page_url( (int) get_option( 'buddynext_terms_page_id', 0 ) );
	}

	/**
	 * Whether this request is the Members > Registration tab.
	 *
	 * That tab shows the terms and desync warnings inline beside their settings, so the
	 * global notices stand down there instead of repeating them.
	 *
	 * @return bool
	 */
	private static function on_registration_tab(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen check.
		return 'buddynext-members' === sanitize_key( wp_unslash( $_GET['page'] ?? '' ) ) && 'registration' === sanitize_key( wp_unslash( $_GET['tab'] ?? '' ) );
	}

	/**
	 * Whether the terms gap is a chosen page that cannot be read (vs no page at all).
	 *
	 * @return bool
	 */
	private static function terms_page_unreadable(): bool {
		return (int) get_option( 'buddynext_terms_page_id', 0 ) > 0;
	}

	/**
	 * The same consent warning, rendered INSIDE the Registration panel.
	 *
	 * The global notice is cleared on BuddyNext screens along with every foreign
	 * one — and its own button linked HERE, so following it made the message
	 * disappear. Inline there is no button: the setting is on this screen, so it
	 * says which control to set instead of sending the owner in a circle.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public static function render_terms_inline(): void {
		if ( ! current_user_can( 'manage_options' ) || ! self::has_terms_gap() ) {
			return;
		}
		?>
		<div class="bn-alert">
			<span class="bn-alert__icon" aria-hidden="true"><?php buddynext_icon( 'alert-triangle' ); ?></span>
			<div class="bn-alert__body">
				<?php if ( self::terms_page_unreadable() ) : ?>
					<p class="bn-alert__title"><?php esc_html_e( 'Consent is on, but your Terms page is not published', 'buddynext' ); ?></p>
					<p class="bn-alert__text"><?php esc_html_e( 'The page is a draft, private, password-protected or in the trash, so visitors cannot open it and consent is not being collected. Publish it, choose another page below, or switch this off.', 'buddynext' ); ?></p>
				<?php else : ?>
					<p class="bn-alert__title"><?php esc_html_e( 'Consent is on, but no Terms page is set', 'buddynext' ); ?></p>
					<p class="bn-alert__text"><?php esc_html_e( 'Members would agree to a document that does not exist, so consent is not being collected. Choose a Terms page below, or switch this off.', 'buddynext' ); ?></p>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * The consent warning as a global admin notice.
	 *
	 * Skipped on the Registration tab, where {@see self::render_terms_inline()} shows it
	 * beside the setting.
	 *
	 * @return void
	 */
	public function render_terms_notice(): void {
		if ( ! current_user_can( 'manage_options' ) || self::on_registration_tab() || ! self::has_terms_gap() ) {
			return;
		}
		?>
		<?php
		// The notice told the owner to "choose a Terms page" and then gave them nowhere to do it.
		// A warning about consent not being collected is precisely the one an owner needs to act
		// on immediately; making them hunt for the setting is how it gets dismissed instead.
		// Same URL the Setup Checklist already uses for this setting.
		$bn_terms_url = admin_url( 'admin.php?page=buddynext-members&tab=registration' );
		?>
		<div class="notice notice-warning">
			<p>
				<?php if ( self::terms_page_unreadable() ) : ?>
					<strong><?php esc_html_e( 'BuddyNext: terms consent is switched on, but your Terms page is not published.', 'buddynext' ); ?></strong>
					<?php esc_html_e( 'Visitors cannot open it, so consent is NOT being collected or enforced.', 'buddynext' ); ?>
				<?php else : ?>
					<strong><?php esc_html_e( 'BuddyNext: terms consent is switched on, but no Terms page is set.', 'buddynext' ); ?></strong>
					<?php esc_html_e( 'Members would have been asked to agree to a document that does not exist, so consent is NOT being collected or enforced.', 'buddynext' ); ?>
				<?php endif; ?>
			</p>
			<p>
				<a href="<?php echo esc_url( $bn_terms_url ); ?>" class="button button-primary">
					<?php esc_html_e( 'Choose a Terms page', 'buddynext' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	/**
	 * Whether BuddyNext's registration mode and WP's users_can_register disagree.
	 *
	 * They disagree when core would refuse a signup BuddyNext believes is open (or
	 * the reverse). Either way the owner's stated intent is not what the site does.
	 *
	 * @return bool True when the two settings contradict each other.
	 */
	public static function is_desynced(): bool {
		$mode     = (string) get_option( 'buddynext_reg_mode', buddynext_default_reg_mode() );
		$expected = 'closed' === $mode ? '0' : '1';
		$actual   = (string) get_option( 'users_can_register', '0' );

		// Normalise: users_can_register is stored as '0'/'1' but can arrive as bool/int.
		return ( $actual ? '1' : '0' ) !== $expected;
	}

	/**
	 * Warn the owner when the two registration settings contradict each other.
	 *
	 * Rendered on every admin screen, not just BuddyNext's — a site silently
	 * refusing every registration is worth interrupting whatever the owner is
	 * doing, and they will not think to look at the Registration tab precisely
	 * because it shows the mode they expect.
	 *
	 * @return void
	 */
	/**
	 * The desync warning's content, or null when the two settings agree.
	 *
	 * Extracted so the global notice and the inline panel warning cannot drift
	 * apart. They MUST say the same thing: the inline copy exists precisely because
	 * the global one is invisible on BuddyNext's own screens, and an owner reading
	 * two different explanations of one problem is worse than reading none.
	 *
	 * @since 1.1.0
	 *
	 * @return array{headline:string,title:string,summary:string,explain:string,mode:string,core_open:bool,setting:string,setting_url:string,action:string}|null
	 */
	public static function desync_state(): ?array {
		if ( ! self::is_desynced() ) {
			return null;
		}

		$mode         = (string) get_option( 'buddynext_reg_mode', buddynext_default_reg_mode() );
		$core_open    = (bool) get_option( 'users_can_register', false );
		$bn_wants_off = ( 'closed' === $mode );

		if ( $bn_wants_off ) {
			$headline = __( 'BuddyNext: accounts can still be created.', 'buddynext' );
			$explain  = __( 'BuddyNext registration is set to Closed, but WordPress still allows anyone to register. New accounts can still be created.', 'buddynext' );
		} elseif ( 'invite' === $mode ) {
			$headline = __( 'BuddyNext: your invitations are not working.', 'buddynext' );
			$explain  = __( 'Invite Only still needs WordPress registration switched on: an invited person creates their account through the normal signup form. With it off, every invitation fails with "Registration is closed on this community": your invites are not working. Your community stays private either way, because only people holding a valid invitation can get through.', 'buddynext' );
		} elseif ( 'approval' === $mode ) {
			$headline = __( 'BuddyNext: nobody can request an account.', 'buddynext' );
			$explain  = __( 'Admin Approval still needs WordPress registration switched on: a request is created through the normal signup form and then waits for your review. With it off, nobody can even submit a request. Your community stays gated either way, because you approve every account.', 'buddynext' );
		} else {
			$headline = __( 'BuddyNext: every signup is being refused.', 'buddynext' );
			$explain  = __( 'WordPress registration is switched off, so every signup is being refused: even though BuddyNext shows registration as open. Members trying to join are being turned away.', 'buddynext' );
		}

		// The inline warning is read IN CONTEXT, with the mode selector directly
		// below it. It needs the consequence and the fix, not the full lesson —
		// three lines of prose inside a settings panel reads as documentation and
		// gets skimmed past. The long form stays for the global notice, which is
		// met cold on an unrelated screen.
		if ( $bn_wants_off ) {
			$title   = __( 'Accounts can still be created', 'buddynext' );
			$summary = __( 'WordPress still lets anyone register, so accounts can still be created.', 'buddynext' );
		} elseif ( 'invite' === $mode ) {
			$title   = __( 'Your invitations are not working', 'buddynext' );
			$summary = __( 'Invite Only needs WordPress registration switched on. With it off, every invitation is refused - your community stays private either way.', 'buddynext' );
		} elseif ( 'approval' === $mode ) {
			$title   = __( 'Nobody can request an account', 'buddynext' );
			$summary = __( 'Admin Approval needs WordPress registration switched on. With it off, nobody can even submit a request.', 'buddynext' );
		} else {
			$title   = __( 'Every signup is being refused', 'buddynext' );
			$summary = __( 'WordPress registration is off, so every signup is being refused.', 'buddynext' );
		}

		// On a network, signups follow the network-wide "Allow new registrations" option,
		// not this site's "Anyone can register" (core overrides it), and it covers every site.
		$network = is_multisite();
		if ( $network ) {
			$explain .= ' ' . __( 'On this network the setting is Network Admin > Settings > Allow new registrations, and it applies to every site on the network.', 'buddynext' );
		}

		return array(
			'headline'    => $headline,
			// Sentence-case, no "BuddyNext:" prefix and no trailing stop: this is a
			// heading inside our own panel, where the prefix is noise and the eye
			// wants the problem first.
			'title'       => $title,
			'summary'     => $summary,
			'explain'     => $explain,
			'mode'        => $mode,
			'core_open'   => $core_open,
			'setting'     => $network ? __( 'Network "Allow new registrations"', 'buddynext' ) : __( 'WordPress "Anyone can register"', 'buddynext' ),
			'setting_url' => $network ? network_admin_url( 'settings.php' ) : admin_url( 'options-general.php' ),
			'action'      => $network
				? ( $bn_wants_off ? __( 'Turn off new user accounts on the whole network', 'buddynext' ) : __( 'Allow new user accounts on the whole network', 'buddynext' ) )
				: ( $bn_wants_off ? __( 'Turn WordPress registration off', 'buddynext' ) : __( 'Turn WordPress registration on', 'buddynext' ) ),
		);
	}

	/**
	 * The desync warning as a global admin notice.
	 *
	 * Content comes from {@see self::desync_state()} so this and the inline panel
	 * warning cannot drift apart.
	 *
	 * @return void
	 */
	public function render_desync_notice(): void {
		$state = current_user_can( 'manage_options' ) && ! self::on_registration_tab() ? self::desync_state() : null;
		if ( null === $state ) {
			return;
		}
		?>
		<div class="notice notice-error">
			<p>
				<strong><?php echo esc_html( $state['headline'] ); ?></strong>
				<?php echo esc_html( $state['explain'] ); ?>
			</p>
			<p>
				<?php
				printf(
					/* translators: 1: BuddyNext registration mode, 2: name of the core registration setting, 3: on/off. */
					esc_html__( 'BuddyNext mode: %1$s. %2$s: %3$s.', 'buddynext' ),
					'<code>' . esc_html( $state['mode'] ) . '</code>', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inline.
					esc_html( $state['setting'] ),
					'<code>' . esc_html( $state['core_open'] ? __( 'on', 'buddynext' ) : __( 'off', 'buddynext' ) ) . '</code>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inline.
				);
				?>
			</p>
			<p>
				<?php self::render_reconcile_action( $state, 'button button-primary' ); ?>
			</p>
		</div>
		<?php
	}

	/**
	 * The same desync warning, rendered INSIDE the Registration panel.
	 *
	 * The warning sits beside the control it concerns, which is better than a
	 * global banner; the global notice stands down on this tab so it is not shown twice.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public static function render_desync_inline(): void {
		$state = current_user_can( 'manage_options' ) ? self::desync_state() : null;
		if ( null === $state ) {
			return;
		}

		?>
		<div class="bn-alert">
			<span class="bn-alert__icon" aria-hidden="true"><?php buddynext_icon( 'alert-triangle' ); ?></span>
			<div class="bn-alert__body">
				<p class="bn-alert__title"><?php echo esc_html( $state['title'] ); ?></p>
				<p class="bn-alert__text"><?php echo esc_html( $state['summary'] ); ?></p>
				<p class="bn-alert__meta">
					<?php
					printf(
						/* translators: 1: registration mode, 2: name of the core registration setting, 3: on/off, 4: link to where that setting lives. */
						esc_html__( 'Mode %1$s - %2$s is %3$s, in %4$s', 'buddynext' ),
						'<code>' . esc_html( $state['mode'] ) . '</code>', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inline.
						esc_html( $state['setting'] ),
						'<code>' . esc_html( $state['core_open'] ? __( 'on', 'buddynext' ) : __( 'off', 'buddynext' ) ) . '</code>', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inline.
						'<a href="' . esc_url( $state['setting_url'] ) . '">' . esc_html( is_multisite() ? __( 'Network Admin > Settings', 'buddynext' ) : __( 'Settings > General', 'buddynext' ) ) . '</a>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inline.
					);
					?>
				</p>
			</div>
			<span class="bn-alert__action">
				<?php self::render_reconcile_action( $state, 'button button-primary' ); ?>
			</span>
		</div>
		<?php
	}

	/**
	 * Who may flip the core setting: on a network that is the super admin, since it
	 * decides signups for every site.
	 *
	 * @return bool
	 */
	private static function can_reconcile(): bool {
		return current_user_can( is_multisite() ? 'manage_network_options' : 'manage_options' );
	}

	/**
	 * The fix button, or a plain pointer for someone who may not use it.
	 *
	 * @param array<string,mixed> $state The desync state.
	 * @param string              $classes CSS classes for the button.
	 * @return void
	 */
	private static function render_reconcile_action( array $state, string $classes ): void {
		if ( self::can_reconcile() ) {
			printf( '<a class="%s" href="%s">%s</a>', esc_attr( $classes ), esc_url( self::reconcile_url() ), esc_html( (string) $state['action'] ) );
			return;
		}
		esc_html_e( 'Ask a network administrator to change it.', 'buddynext' );
	}

	/**
	 * The network "Allow new registrations" value that keeps the site-creation half as it is.
	 *
	 * Values: none | user (accounts) | blog (sites) | all. Only the accounts half changes.
	 *
	 * @param bool $accounts_open Whether new user accounts should be allowed.
	 * @return string
	 */
	private static function network_registration( bool $accounts_open ): string {
		$sites_open = in_array( (string) get_site_option( 'registration', 'none' ), array( 'blog', 'all' ), true );
		if ( $accounts_open ) {
			return $sites_open ? 'all' : 'user';
		}
		return $sites_open ? 'blog' : 'none';
	}

	/**
	 * Nonced URL for the one-click "make the two settings agree" action.
	 *
	 * @return string
	 */
	private static function reconcile_url(): string {
		return wp_nonce_url(
			admin_url( 'admin-post.php?action=' . self::ACTION_RECONCILE ),
			self::ACTION_RECONCILE
		);
	}

	/**
	 * Apply the owner's decision: set users_can_register to match the BN mode.
	 *
	 * Only ever runs from an explicit click on the notice — the owner is choosing
	 * the reconciliation, which is why this is safe where the old unconditional
	 * force-write was not.
	 *
	 * @return void
	 */
	public function handle_reconcile(): void {
		if ( ! self::can_reconcile() ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'buddynext' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::ACTION_RECONCILE );

		$mode = (string) get_option( 'buddynext_reg_mode', buddynext_default_reg_mode() );
		if ( is_multisite() ) {
			// The network option is what core reads; this site's users_can_register is overridden.
			update_site_option( 'registration', self::network_registration( 'closed' !== $mode ) );
		} else {
			update_option( 'users_can_register', 'closed' === $mode ? '0' : '1' );
		}

		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * Mirror the BuddyNext registration mode onto WP core's users_can_register.
	 *
	 * MIRROR, not override. 'closed' is a real, selectable mode and an owner who
	 * closes registration finds it still closed. Previously the UI could only
	 * produce open|invite|approval, so this forced users_can_register to 1 on every
	 * save: an owner could not turn registration off through BuddyNext at all, and
	 * one who turned it off in Settings -> General had it silently switched back on
	 * by us. We are a plugin, not a SaaS; that decision is theirs.
	 *
	 * @param mixed $unused_or_old First hook arg (old value on update, option name on add) — unused.
	 * @param mixed $value         The saved registration mode.
	 * @return void
	 */
	public function sync_core_registration( $unused_or_old, $value ): void {
		unset( $unused_or_old );

		update_option( 'users_can_register', 'closed' === (string) $value ? '0' : '1' );
	}

	/**
	 * Is the core registration form available on this site?
	 *
	 * @return bool
	 */
	public static function is_allowed(): bool {
		return (bool) get_option( self::OPT_ALLOW, false );
	}

	/**
	 * Send visitors to the BuddyNext signup route unless the owner opted in.
	 *
	 * @return void
	 */
	public function maybe_redirect_to_buddynext(): void {
		if ( self::is_allowed() ) {
			return;
		}

		wp_safe_redirect( \BuddyNext\Core\PageRouter::signup_url() );
		exit;
	}

	/**
	 * Send a logged-out visitor on wp-signup.php to the BuddyNext sign-up, the
	 * same screen and wording as everywhere else, unless the owner opted into the
	 * core form.
	 *
	 * @return void
	 */
	public function maybe_redirect_network_signup(): void {
		if ( is_user_logged_in() ) {
			return;
		}
		$this->maybe_redirect_to_buddynext();
	}

	/**
	 * Run the shared registration policy on a network's public signup.
	 *
	 * Someone who can create users (a super admin on Network Admin > Add New) is adding
	 * an account, not signing up, so the policy does not apply to them.
	 *
	 * @param mixed $result wpmu_validate_user_signup() result: user_name, user_email, errors.
	 * @return mixed
	 */
	public function apply_network_policy( $result ) {
		if ( ! is_array( $result ) || current_user_can( 'create_users' ) ) {
			return $result;
		}

		$errors  = $result['errors'] instanceof WP_Error ? $result['errors'] : new WP_Error();
		$refused = $this->apply_policy( new WP_Error(), (string) ( $result['user_name'] ?? '' ), (string) ( $result['user_email'] ?? '' ) );
		foreach ( $refused->get_error_codes() as $code ) {
			foreach ( $refused->get_error_messages( $code ) as $message ) {
				$errors->add( $code, $message );
				// wp-signup.php prints only user_name, user_email and generic, so the reason goes under generic too.
				$errors->add( 'generic', $message );
			}
		}
		$result['errors'] = $errors;
		return $result;
	}

	/**
	 * Run the shared registration policy on the core form.
	 *
	 * Applies even when the owner has re-enabled the form: opting into a different
	 * signup UI must never mean opting out of the spam protection and access
	 * policy they configured.
	 *
	 * @param WP_Error $errors Existing registration errors.
	 * @param string   $login  Submitted username (checked against the reserved handles).
	 * @param string   $email  Submitted email address.
	 * @return WP_Error
	 */
	public function apply_policy( $errors, $login, $email ) {
		if ( ! $errors instanceof WP_Error ) {
			$errors = new WP_Error();
		}

		// The login becomes the @handle, so the reserved handles bind here too.
		if ( \BuddyNext\Core\PageRouter::is_reserved_profile_slug( (string) $login ) ) {
			$errors->add( 'username_exists', __( 'This username is reserved. Please choose another.', 'buddynext' ) );
		}

		$policy = buddynext_service( 'registration_policy' );

		$access = $policy->check_access( (string) $email, null, RegistrationPolicy::SOURCE_CORE );
		if ( is_wp_error( $access ) ) {
			$errors->add( $access->get_error_code(), $access->get_error_message() );
			return $errors;
		}

		$guard = ( new RegistrationGuard() )->check(
			array(
				'source' => RegistrationPolicy::SOURCE_CORE,
				'email'  => (string) $email,
				'ip'     => \BuddyNext\Moderation\SafeguardService::client_ip(),
			)
		);
		if ( is_wp_error( $guard ) ) {
			$errors->add( $guard->get_error_code(), $guard->get_error_message() );
			return $errors;
		}

		// As WordPress will store it: it keeps "a&b@" as "a&amp;b@", and a miss here would leave the account open.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter on a stored address.
		$this->cleared[ strtolower( wp_unslash( (string) apply_filters( 'pre_user_email', (string) $email ) ) ) ] = true;

		return $errors;
	}

	/**
	 * Hold a sign-up from the core form, or a partner plugin's form that asks the same policy, for approval.
	 *
	 * Only an account whose email passed apply_policy() in this request is a sign-up. One an
	 * administrator, an import or an order makes is not, and stays free.
	 *
	 * @since 1.3.5
	 *
	 * @param int $user_id New user id.
	 * @return void
	 */
	public function hold_new_signup( $user_id ): void {
		$user  = get_userdata( (int) $user_id );
		$email = $user ? strtolower( $user->user_email ) : '';
		if ( ! isset( $this->cleared[ $email ] ) ) {
			return;
		}

		unset( $this->cleared[ $email ] );
		RegistrationService::maybe_hold_for_approval( (int) $user_id, $user->user_email );
	}
}
