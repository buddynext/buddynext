<?php
/**
 * First-run setup checklist.
 *
 * A dismissible "Get your community live" card shown at the top of the BuddyNext
 * admin landing until the owner dismisses it or every step auto-completes. Each
 * step's done-state is derived from real config/data (self-verifying) — the owner
 * never ticks a box by hand.
 *
 * @package BuddyNext
 */

namespace BuddyNext\Admin;

use BuddyNext\Core\IconService;
use BuddyNext\Core\Installer;
use BuddyNext\Core\PageRouter;

defined( 'ABSPATH' ) || exit;

/**
 * Renders + resolves the owner setup checklist.
 */
final class SetupChecklist {

	/**
	 * Per-site dismiss flag. Set once any admin dismisses the card.
	 *
	 * @var string
	 */
	private const OPT_DISMISSED = 'buddynext_setup_dismissed';

	/**
	 * Set once the owner acknowledges the theme tip ("Keep my theme"), so the
	 * recommendation stops nagging owners who deliberately run another theme.
	 *
	 * @var string
	 */
	private const OPT_THEME_ACK = 'buddynext_theme_tip_ack';

	/**
	 * Per-admin flag: this admin hid the "setup is not complete" reminder.
	 *
	 * @var string
	 */
	private const META_SETUP_NOTICE_HIDDEN = 'buddynext_setup_notice_hidden';

	/**
	 * Themes purpose-built for BuddyNext (parent slugs; child themes inherit the
	 * template slug, so a BuddyX child still matches).
	 *
	 * @var string[]
	 */
	private const RECOMMENDED_THEMES = array( 'buddyx', 'buddyx-pro', 'reign', 'reign-theme' );

	/**
	 * Top-level BuddyNext admin page slug (the landing this card belongs to).
	 *
	 * @var string
	 */
	private const LANDING_SLUG = 'buddynext';

	/**
	 * Register the dismiss handlers.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_post_bn_dismiss_setup', array( $this, 'handle_dismiss' ) );
		add_action( 'admin_post_bn_ack_theme_tip', array( $this, 'handle_ack_theme_tip' ) );
		add_action( 'admin_post_bn_use_pretty_permalinks', array( $this, 'handle_use_pretty_permalinks' ) );
		add_action( 'admin_notices', array( self::class, 'render_permalink_notice' ) );
		add_action( 'admin_notices', array( self::class, 'render_setup_notice' ) );
		add_action( 'admin_post_bn_hide_setup_notice', array( $this, 'handle_hide_setup_notice' ) );
	}

	/**
	 * "Setup is not complete" reminder until the wizard is finished.
	 *
	 * Shown on the Dashboard and BuddyNext screens only, never on the landing
	 * (its own card and checklist already say it) or the wizard itself. It used
	 * to print on every wp-admin screen with a core X that remembered nothing,
	 * so an owner who set up by hand saw it forever. Hiding it is per admin.
	 *
	 * @return void
	 */
	public static function render_setup_notice(): void {
		if ( '1' === (string) get_option( 'buddynext_setup_complete', '0' ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( get_user_meta( get_current_user_id(), self::META_SETUP_NOTICE_HIDDEN, true ) ) {
			return;
		}
		$screen = get_current_screen();
		$id     = $screen ? (string) $screen->id : '';
		// The reminder belongs where an owner decides things: the WordPress dashboard and BuddyNext Settings. Home carries
		// its own setup card, and every other BuddyNext screen is a place to work, not to be nagged.
		if ( 'dashboard' !== $id && ! str_contains( $id, 'buddynext-settings' ) ) {
			return;
		}
		if ( str_contains( $id, 'buddynext-setup' ) || 'toplevel_page_' . self::LANDING_SLUG === $id ) {
			return;
		}

		$hide_url = wp_nonce_url( admin_url( 'admin-post.php?action=bn_hide_setup_notice' ), 'bn_hide_setup_notice' );
		printf(
			'<div class="notice notice-info"><p><strong>%1$s</strong> <a href="%2$s">%3$s</a> &middot; <a href="%4$s">%5$s</a></p></div>',
			esc_html__( 'BuddyNext setup is not complete.', 'buddynext' ),
			esc_url( admin_url( 'admin.php?page=buddynext-setup' ) ),
			esc_html__( 'Run the setup wizard', 'buddynext' ),
			esc_url( $hide_url ),
			esc_html__( 'Hide this message', 'buddynext' )
		);
	}

	/**
	 * Handle admin_post_bn_hide_setup_notice: hide the reminder for this admin.
	 *
	 * @return void
	 */
	public function handle_hide_setup_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'buddynext' ), 403 );
		}
		check_admin_referer( 'bn_hide_setup_notice' );
		update_user_meta( get_current_user_id(), self::META_SETUP_NOTICE_HIDDEN, 1 );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=buddynext' ) );
		exit;
	}

	/**
	 * True when WordPress runs Plain (?p=123) permalinks.
	 *
	 * BuddyNext's pages are rewrite routes (/members/, /spaces/{slug}/), so with
	 * Plain permalinks every one of them falls through to the home page. It is a
	 * hard requirement, not a preference.
	 *
	 * @return bool
	 */
	public static function needs_pretty_permalinks(): bool {
		return '' === (string) get_option( 'permalink_structure' );
	}

	/**
	 * Admin notice on every screen while permalinks are Plain.
	 *
	 * Not dismissible: until it is fixed no community page works. Shown to
	 * owners only (manage_options), with a one-click switch to Post name and a
	 * link to Settings > Permalinks for anyone who prefers another structure.
	 *
	 * @return void
	 */
	public static function render_permalink_notice(): void {
		if ( ! self::needs_pretty_permalinks() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$switch_url = wp_nonce_url( admin_url( 'admin-post.php?action=bn_use_pretty_permalinks' ), 'bn_use_pretty_permalinks' );
		?>
		<div class="notice notice-error">
			<p><strong><?php esc_html_e( 'BuddyNext needs pretty permalinks.', 'buddynext' ); ?></strong>
			<?php esc_html_e( 'Your site uses Plain links (?p=123), so community pages such as Members and Spaces show your home page instead. Switch to a pretty structure to turn the community on.', 'buddynext' ); ?></p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( $switch_url ); ?>"><?php esc_html_e( 'Use Post name permalinks', 'buddynext' ); ?></a>
				<a class="button" href="<?php echo esc_url( admin_url( 'options-permalink.php' ) ); ?>"><?php esc_html_e( 'Choose another structure', 'buddynext' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Switch the site to Post name links.
	 *
	 * @return void
	 */
	public static function use_pretty_permalinks(): void {
		global $wp_rewrite;
		$wp_rewrite->set_permalink_structure( '/%postname%/' );
		flush_rewrite_rules( true );
	}

	/**
	 * Handle admin_post_bn_use_pretty_permalinks — switch to /%postname%/.
	 *
	 * The same setting the owner would pick on Settings > Permalinks, saved the
	 * way that screen saves it (WP_Rewrite::set_permalink_structure() then a hard
	 * flush so .htaccess is written where the server allows it).
	 *
	 * @return void
	 */
	public function handle_use_pretty_permalinks(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'buddynext' ), 403 );
		}
		check_admin_referer( 'bn_use_pretty_permalinks' );
		self::use_pretty_permalinks();
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=buddynext' ) );
		exit;
	}

	/**
	 * Render the card when appropriate (top of the landing, not dismissed, not
	 * complete). No-ops otherwise so it can be called unconditionally.
	 *
	 * @param string $page Current admin page slug.
	 * @return void
	 */
	public static function maybe_render( string $page ): void {
		if ( self::LANDING_SLUG !== $page || ! current_user_can( 'manage_options' ) || self::is_done() ) {
			return;
		}

		$steps = self::steps();
		$done  = count( array_filter( $steps, static fn( array $s ): bool => $s['done'] ) );
		self::render_card( $steps, $done, count( $steps ) );
	}

	/**
	 * Whether setup is over: the owner dismissed the checklist or every step is done.
	 *
	 * Setup offers (the checklist, the demo promos) stop here so an owner never walks the
	 * same setup twice.
	 *
	 * @return bool
	 */
	public static function is_done(): bool {
		if ( get_option( self::OPT_DISMISSED ) ) {
			return true;
		}
		foreach ( self::steps() as $step ) {
			if ( ! $step['done'] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The setup steps, each with a self-verifying done-state and a deep-link CTA.
	 *
	 * @return array<int,array{key:string,label:string,desc:string,done:bool,cta:string,cta_label:string,icon:string}>
	 */
	public static function steps(): array {
		$steps = array(
			array(
				'key'       => 'permalinks',
				'label'     => __( 'Pretty permalinks', 'buddynext' ),
				'desc'      => __( 'Community pages need readable links (Settings > Permalinks, not Plain). Post name works for most sites.', 'buddynext' ),
				'done'      => ! self::needs_pretty_permalinks(),
				'cta'       => admin_url( 'options-permalink.php' ),
				'cta_label' => __( 'Set permalinks', 'buddynext' ),
				'icon'      => 'link',
			),
			array(
				'key'       => 'pages',
				'label'     => __( 'Community pages created', 'buddynext' ),
				'desc'      => __( 'The feed, members and spaces pages your community lives on.', 'buddynext' ),
				'done'      => absint( get_option( 'buddynext_page_activity' ) ) > 0,
				'cta'       => AdminHub::tab_url( 'settings', 'pages' ),
				'cta_label' => __( 'Review pages', 'buddynext' ),
				'icon'      => 'link',
			),
			array(
				'key'       => 'features',
				'label'     => __( 'Choose your features', 'buddynext' ),
				'desc'      => __( 'Turn the parts of the community you want on or off.', 'buddynext' ),
				'done'      => false !== get_option( 'buddynext_features', false ),
				'cta'       => AdminHub::tab_url( 'settings', 'features' ),
				'cta_label' => __( 'Set features', 'buddynext' ),
				'icon'      => 'sparkles',
			),
			array(
				'key'       => 'profiles',
				'label'     => __( 'Set up member profiles', 'buddynext' ),
				'desc'      => __( 'Add the profile fields your members fill in: build your own group or edit the starter kit.', 'buddynext' ),
				'done'      => self::profiles_configured(),
				'cta'       => admin_url( 'admin.php?page=buddynext-members&tab=profile-fields' ),
				'cta_label' => __( 'Build profiles', 'buddynext' ),
				'icon'      => 'user',
			),
			array(
				'key'       => 'registration',
				'label'     => __( 'Registration & login', 'buddynext' ),
				'desc'      => __( 'Decide who can join and how new members sign up.', 'buddynext' ),
				'done'      => false !== get_option( 'buddynext_reg_mode', false ),
				'cta'       => admin_url( 'admin.php?page=buddynext-members&tab=registration' ),
				'cta_label' => __( 'Configure', 'buddynext' ),
				'icon'      => 'lock',
			),
			array(
				'key'       => 'space',
				'label'     => __( 'Create your first space', 'buddynext' ),
				'desc'      => __( 'Give members somewhere to gather. Create a space from the community front end.', 'buddynext' ),
				'done'      => self::has_space(),
				'cta'       => PageRouter::spaces_url(),
				'cta_label' => __( 'Create a space', 'buddynext' ),
				'icon'      => 'users',
			),
			array(
				'key'       => 'featured_spaces',
				'label'     => __( 'Feature spaces for new members', 'buddynext' ),
				'desc'      => __( 'Pick the spaces shown first in the directory and onboarding, so new members start where you want them.', 'buddynext' ),
				// Done once the owner has featured a space OR has an auto-join space
				// (both are the owner steering where members land).
				'done'      => array() !== \BuddyNext\Spaces\FeaturedSpaces::get_ids()
					|| array() !== ( new \BuddyNext\Spaces\AutoJoinService() )->spaces_for_signup(),
				'cta'       => admin_url( 'admin.php?page=buddynext-spaces' ),
				'cta_label' => __( 'Feature spaces', 'buddynext' ),
				'icon'      => 'star',
			),
			array(
				'key'       => 'brand',
				'label'     => __( 'Brand it', 'buddynext' ),
				'desc'      => __( 'Set your accent colour so the community feels like yours.', 'buddynext' ),
				'done'      => '' !== \BuddyNext\Theme\Appearance::picked_brand(),
				'cta'       => AdminHub::tab_url( 'settings', 'appearance' ),
				'cta_label' => __( 'Customise', 'buddynext' ),
				'icon'      => 'palette',
			),
			array(
				'key'       => 'theme',
				'label'     => self::using_recommended_theme()
					? __( 'Community theme', 'buddynext' )
					: __( 'Pick a community theme', 'buddynext' ),
				'desc'      => self::using_recommended_theme()
					? __( 'You are on a theme built for BuddyNext - dark mode and community chrome are tuned to match.', 'buddynext' )
					: __( 'The full BuddyNext experience - dark mode, community chrome, and layouts tested on every surface - needs a purpose-built theme, and not every theme offers dark mode. Start with BuddyX (free), or step up to BuddyX Pro or Reign.', 'buddynext' ),
				'done'      => self::using_recommended_theme() || (bool) get_option( self::OPT_THEME_ACK, false ),
				'cta'       => admin_url( 'theme-install.php?search=buddyx' ),
				'cta_label' => __( 'Get BuddyX (free)', 'buddynext' ),
				'icon'      => 'layout',
				'links'     => self::theme_links(),
				// Marks this step as ack-dismissible ("Keep my theme"), so owners on
				// another theme can complete the checklist without switching.
				'dismiss'   => 'theme_tip',
			),
		);

		// Messages come from WPMediaVerse, whose own switch can leave them off with
		// nothing on the member side to say why. While it is active, the owner gets
		// a step that is done once messaging is on, with the one click if it is not.
		if ( class_exists( '\\WPMediaVerse\\Core\\Plugin' ) ) {
			$bn_turn_on = \BuddyNext\Messages\MessagesData::turn_on_url();
			$bn_msg_on  = ! \BuddyNext\Messages\MessagesData::switched_off();
			$steps[]    = array(
				'key'       => 'messages',
				'label'     => __( 'Turn on messages', 'buddynext' ),
				'desc'      => $bn_msg_on
					? __( 'Members can message each other.', 'buddynext' )
					: __( 'Messages are off in MediaVerse. Turn them on to let members message each other.', 'buddynext' ),
				'done'      => $bn_msg_on,
				'cta'       => '' !== $bn_turn_on ? $bn_turn_on : \BuddyNext\Messages\MessagesData::settings_url(),
				'cta_label' => __( 'Turn on messages', 'buddynext' ),
				'icon'      => 'message-circle',
			);
		}

		// WB Gamification starts switched off for members on a new site, and our installer
		// skips its own setup screen, so the owner gets the way there from this list.
		if ( class_exists( '\\WBGam\\Engine\\Launch' ) ) {
			$bn_live = \WBGam\Engine\Launch::is_live();
			$steps[] = array(
				'key'       => 'rewards',
				'label'     => __( 'Launch points and badges', 'buddynext' ),
				'desc'      => $bn_live
					? __( 'Members earn points and badges.', 'buddynext' )
					: __( 'Members earn nothing until you launch WB Gamification.', 'buddynext' ),
				'done'      => $bn_live,
				'cta'       => admin_url( 'admin.php?page=wb-gamification-setup' ),
				'cta_label' => __( 'Configure', 'buddynext' ),
				'icon'      => 'star',
			);
		}

		return $steps;
	}

	/**
	 * True when the active theme (or its parent) is one built for BuddyNext.
	 *
	 * Public so other landing surfaces (the Get Started Home theme card) read the
	 * same source of truth instead of re-deriving "is this a community theme".
	 *
	 * @return bool
	 */
	public static function using_recommended_theme(): bool {
		return in_array( strtolower( (string) get_template() ), self::RECOMMENDED_THEMES, true )
			|| in_array( strtolower( (string) get_stylesheet() ), self::RECOMMENDED_THEMES, true );
	}

	/**
	 * The recommended-theme links - the single source shared by the checklist's
	 * theme step and the Get Started Home theme card. BuddyX installs in one click
	 * from wp.org; BuddyX Pro and Reign are premium (link out to the store).
	 *
	 * @return array<int, array{label:string, url:string, external?:bool}>
	 */
	public static function theme_links(): array {
		return array(
			array(
				'label' => __( 'BuddyX (free)', 'buddynext' ),
				'url'   => admin_url( 'theme-install.php?search=buddyx' ),
			),
			array(
				'label'    => __( 'BuddyX Pro', 'buddynext' ),
				'url'      => 'https://buddyxtheme.com/',
				'external' => true,
			),
			array(
				'label'    => __( 'Reign', 'buddynext' ),
				'url'      => 'https://wbcomdesigns.com/downloads/reign-theme/',
				'external' => true,
			),
		);
	}

	/**
	 * True once the owner has configured member profiles at all — either by editing
	 * the seeded starter kit (the intent flag ProfileFieldsManager sets on any save)
	 * or by creating a custom group (the historical data signal, kept as a fallback
	 * so sites that customised profiles before this flag existed still read as done).
	 *
	 * The step used to require a brand-new custom group, so an owner who edited the
	 * starter kit — exactly what the step's own copy invites — never completed it.
	 *
	 * @return bool
	 */
	private static function profiles_configured(): bool {
		return (bool) get_option( 'buddynext_profiles_configured' ) || self::has_custom_profile_group();
	}

	/**
	 * True once the owner has created a profile group beyond the seed starter set.
	 *
	 * @return bool
	 */
	private static function has_custom_profile_group(): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$count = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->prefix}bn_profile_groups
			  WHERE is_system = 0
			    AND group_key NOT IN ('social_links','work_experience','education','skills')"
		);
		return $count > 0;
	}

	/**
	 * True once at least one non-archived space exists besides the starter space
	 * the installer seeds, so a fresh install does not show this step as done.
	 *
	 * @return bool
	 */
	private static function has_space(): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_spaces WHERE is_archived = 0 AND slug <> %s", Installer::SEEDED_SPACE_SLUG ) ) > 0;
	}

	/**
	 * Handle admin_post_bn_dismiss_setup — persist the per-site dismiss flag.
	 *
	 * @return void
	 */
	public function handle_dismiss(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'buddynext' ), 403 );
		}
		check_admin_referer( 'bn_dismiss_setup' );
		update_option( self::OPT_DISMISSED, 1, false );
		wp_safe_redirect( admin_url( 'admin.php?page=buddynext' ) );
		exit;
	}

	/**
	 * Remember that the owner keeps their theme, so no screen suggests switching again.
	 *
	 * @return void
	 */
	public static function keep_theme(): void {
		update_option( self::OPT_THEME_ACK, 1, false );
	}

	/**
	 * Handle admin_post_bn_ack_theme_tip — the owner chose to keep their theme, so
	 * the recommendation step self-completes and stops nagging.
	 *
	 * @return void
	 */
	public function handle_ack_theme_tip(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'buddynext' ), 403 );
		}
		check_admin_referer( 'bn_ack_theme_tip' );
		self::keep_theme();
		wp_safe_redirect( admin_url( 'admin.php?page=buddynext' ) );
		exit;
	}

	/**
	 * Render the checklist card markup.
	 *
	 * @param array<int,array<string,mixed>> $steps Resolved steps.
	 * @param int                            $done  Completed count.
	 * @param int                            $total Total count.
	 * @return void
	 */
	private static function render_card( array $steps, int $done, int $total ): void {
		$pct = $total > 0 ? (int) round( ( $done / $total ) * 100 ) : 0;
		?>
		<div class="bn-setup-card">
			<div class="bn-setup-card__head">
				<div class="bn-setup-card__heading">
					<h2 class="bn-setup-card__title"><?php esc_html_e( 'Get your community live', 'buddynext' ); ?></h2>
					<p class="bn-setup-card__sub">
						<?php
						printf(
							/* translators: 1: completed steps, 2: total steps */
							esc_html__( '%1$d of %2$d done', 'buddynext' ),
							(int) $done,
							(int) $total
						);
						?>
					</p>
				</div>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bn-setup-card__dismiss">
					<input type="hidden" name="action" value="bn_dismiss_setup">
					<?php wp_nonce_field( 'bn_dismiss_setup' ); ?>
					<button type="submit" class="bn-setup-card__dismiss-btn" title="<?php esc_attr_e( 'Dismiss setup checklist', 'buddynext' ); ?>" aria-label="<?php esc_attr_e( 'Dismiss setup checklist', 'buddynext' ); ?>"><?php echo \BuddyNext\Core\IconService::render( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- IconService returns wp_kses()-sanitized SVG. ?></button>
				</form>
			</div>

			<div class="bn-setup-card__progress" role="progressbar" aria-valuenow="<?php echo esc_attr( (string) $pct ); ?>" aria-valuemin="0" aria-valuemax="100">
				<span class="bn-setup-card__progress-bar" style="width:<?php echo esc_attr( (string) $pct ); ?>%;"></span>
			</div>

			<ul class="bn-setup-list" role="list">
				<?php foreach ( $steps as $step ) : ?>
					<li class="bn-setup-step<?php echo $step['done'] ? ' is-done' : ''; ?>">
						<span class="bn-setup-step__check" aria-hidden="true">
							<?php echo $step['done'] ? IconService::render( 'check' ) : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- IconService returns kses-safe SVG. ?>
						</span>
						<span class="bn-setup-step__body">
							<span class="bn-setup-step__label"><?php echo esc_html( (string) $step['label'] ); ?></span>
							<span class="bn-setup-step__desc"><?php echo esc_html( (string) $step['desc'] ); ?></span>
						</span>
						<?php if ( ! $step['done'] ) : ?>
							<span class="bn-setup-step__actions">
								<?php if ( ! empty( $step['links'] ) && is_array( $step['links'] ) ) : ?>
									<?php foreach ( $step['links'] as $bn_link ) : ?>
										<a class="bn-setup-step__cta" href="<?php echo esc_url( (string) $bn_link['url'] ); ?>"<?php echo empty( $bn_link['external'] ) ? '' : ' target="_blank" rel="noopener"'; ?>><?php echo esc_html( (string) $bn_link['label'] ); ?></a>
									<?php endforeach; ?>
								<?php else : ?>
									<a class="bn-setup-step__cta" href="<?php echo esc_url( (string) $step['cta'] ); ?>"><?php echo esc_html( (string) $step['cta_label'] ); ?></a>
								<?php endif; ?>
								<?php if ( '' !== (string) ( $step['dismiss'] ?? '' ) ) : ?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bn-setup-step__ack">
										<input type="hidden" name="action" value="bn_ack_theme_tip">
										<?php wp_nonce_field( 'bn_ack_theme_tip' ); ?>
										<button type="submit" class="bn-setup-step__ack-btn"><?php esc_html_e( 'Keep my theme', 'buddynext' ); ?></button>
									</form>
								<?php endif; ?>
							</span>
						<?php else : ?>
							<span class="bn-setup-step__status"><?php esc_html_e( 'Done', 'buddynext' ); ?></span>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php
	}
}
