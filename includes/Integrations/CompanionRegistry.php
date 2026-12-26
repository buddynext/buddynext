<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * BuddyNext companion registry.
 *
 * A single declarative, filterable catalog of the Wbcom plugins BuddyNext
 * integrates with (MediaVerse, Jetonomy, Gamification, Career Board). Each
 * entry is DATA, not code - Pro and third parties extend the list via the
 * `buddynext_companions` filter. Every UI + integration decision keys off
 * `is_active()` (a runtime capability probe), never a hardcoded plugin path, so
 * "works standalone" and "no duplication" both hold: capability present →
 * delegate; absent → offer to install.
 *
 * The free item_id + key for each companion are the values baked into that
 * plugin's own EDD SL SDK setup (its main file), so the one-click free install
 * speaks the exact channel the companion already uses for updates.
 *
 * @package BuddyNext\Integrations
 */

declare( strict_types=1 );

namespace BuddyNext\Integrations;

/**
 * Declarative catalog of installable companion plugins.
 */
final class CompanionRegistry {

	/**
	 * Resolve the companion catalog. Each entry:
	 *   label     string   Display name.
	 *   why       string   One-line value proposition.
	 *   detect    callable Returns true when the companion's capability is live.
	 *   free      array    { item_id, key, basename } for one-click free install.
	 *   store_url string   Product page for the "Get Pro" link (wbcomdesigns.com only).
	 *   unlocks   string   What this turns on inside BuddyNext when connected.
	 *   icon      string   Optional. Square icon beside the name: an http(s) URL or a path
	 *                      relative to the plugins folder. Wbcom companions omit it and
	 *                      use the mark bundled at assets/img/companions/{slug}.svg.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function all(): array {
		/**
		 * Filter the BuddyNext companion catalog. Pro + third-party plugins add
		 * their own entries here; the installer + admin screen render whatever this
		 * returns.
		 *
		 * @since 1.2.0
		 *
		 * @param array<string, array<string, mixed>> $companions Slug => entry.
		 */
		return (array) apply_filters(
			'buddynext_companions',
			array(
				'wpmediaverse'           => array(
					'label'       => 'MediaVerse',
					'integration' => 'media',
					'why'         => __( 'Direct messaging, media galleries, and social feeds.', 'buddynext' ),
					'detect'      => static fn(): bool => class_exists( '\\WPMediaVerse\\Core\\Plugin' ),
					'free'        => array(
						'item_id'  => 1660826,
						'key'      => 'wbcomfree7a9c2e5d1f8b4c6a3e0d9b2f7c1a8e44',
						'basename' => 'wpmediaverse/wpmediaverse.php',
					),
					'store_url'   => 'https://wbcomdesigns.com/downloads/mediaverse/',
					'unlocks'     => __( 'Member-to-member direct messaging inside BuddyNext.', 'buddynext' ),
				),
				'jetonomy'               => array(
					'label'       => 'Jetonomy',
					'integration' => 'jetonomy',
					'why'         => __( 'Forum-style threaded discussions and Q&A boards.', 'buddynext' ),
					'detect'      => static fn(): bool => class_exists( '\\Jetonomy\\Jetonomy' ),
					'free'        => array(
						'item_id'  => 1660320,
						'key'      => 'wbcomfreec7e2a9b45d8f1c3e6a0b9d2f7c4e8a11',
						'basename' => 'jetonomy/jetonomy.php',
					),
					'store_url'   => 'https://wbcomdesigns.com/downloads/jetonomy/',
					'unlocks'     => __( 'Forum activity surfaced in the BuddyNext feed.', 'buddynext' ),
				),
				'wb-gamification'        => array(
					'label'       => 'WB Gamification',
					'integration' => 'gamification',
					'why'         => __( 'Points, badges, levels, and leaderboards.', 'buddynext' ),
					'detect'      => static fn(): bool => function_exists( 'wb_gam_submit_event' ) || defined( 'WB_GAM_VERSION' ),
					'free'        => array(
						'item_id'  => 1662147,
						'key'      => 'wbcomfree6e2a9c1d7b4f3c8a0e5d9b2f1a7c6e11',
						'basename' => 'wb-gamification/wb-gamification.php',
					),
					'store_url'   => 'https://wbcomdesigns.com/downloads/wordpress-gamification-plugin/',
					'unlocks'     => __( 'Badges + leaderboard on member profiles.', 'buddynext' ),
				),
				'wp-career-board'        => array(
					'label'       => 'WP Career Board',
					'integration' => 'careerboard',
					'why'         => __( 'Job listings and applicant management.', 'buddynext' ),
					// Probe WCB_VERSION (defined when Career Board loads) + its real
					// class \WCB\Core\Plugin. The old \WP_Career_Board\Plugin class
					// never existed, so detect() always returned false and the card
					// showed "Activate" even when the plugin was active.
					'detect'      => static fn(): bool => defined( 'WCB_VERSION' ) || class_exists( '\\WCB\\Core\\Plugin' ),
					'free'        => array(
						'item_id'  => 1659888,
						'key'      => 'wbcomfree5b8c1e7a9d3f2a4c6e0d1b7f9c2a6e00',
						'basename' => 'wp-career-board/wp-career-board.php',
					),
					'store_url'   => 'https://wbcomdesigns.com/downloads/wp-career-board/',
					'unlocks'     => __( 'Job posts as activity cards in the feed.', 'buddynext' ),
					// The bridge that delivers this lives in BuddyNext Pro.
					'needs_pro'   => true,
					// Where to send the admin after a one-click install so they can
					// finish setup, instead of leaving them on the integrations screen.
					'setup_url'   => 'admin.php?page=wcb-settings',
				),
				'learnomy'               => array(
					'label'       => 'Learnomy',
					'integration' => 'learnomy',
					'why'         => __( 'Courses, lessons, and quizzes - a full LMS for your community.', 'buddynext' ),
					'detect'      => static fn(): bool => defined( 'LEARNOMY_VERSION' ) || function_exists( 'learnomy' ),
					'free'        => array(
						'item_id'  => 1662698,
						'key'      => 'wbcomfree5d8a1f3c7b2e9a4c6f0d1e8b3c9a7f25',
						'basename' => 'learnomy/learnomy.php',
					),
					'store_url'   => 'https://wbcomdesigns.com/downloads/learnomy/',
					'unlocks'     => __( 'Completed courses + certificates on member profiles.', 'buddynext' ),
					// The bridge that delivers this lives in BuddyNext Pro.
					'needs_pro'   => true,
				),
				'wb-listora'             => array(
					'label'       => 'Listora',
					'integration' => 'listora',
					'why'         => __( 'Directory listings - members publish and manage listings.', 'buddynext' ),
					'detect'      => static fn(): bool => defined( 'WB_LISTORA_VERSION' ),
					// Free download credentials mirror WB Listora's own EDD-SL SDK
					// registration (wb-listora.php: item_id 1662779 + the shared free
					// license key). CompanionInstaller activates in place when the
					// plugin is already on disk.
					'free'        => array(
						'item_id'  => 1662779,
						'key'      => 'wbcomfree8a5d1c7e3f2b9a4c6e0d1b7f9c2a6e55',
						'basename' => 'wb-listora/wb-listora.php',
					),
					'store_url'   => 'https://wbcomdesigns.com/downloads/listora/',
					'unlocks'     => __( 'Member listings surfaced in the feed + on profiles.', 'buddynext' ),
					// The bridge that delivers this lives in BuddyNext Pro.
					'needs_pro'   => true,
				),
				'eventonomy'             => array(
					'label'       => 'Eventonomy',
					'integration' => 'eventonomy',
					'why'         => __( 'Events, RSVPs, and calendars - members create and attend events.', 'buddynext' ),
					'detect'      => static fn(): bool => defined( 'EVENTONOMY_VERSION' ),
					// Free-download credentials mirror Eventonomy's own EDD-SL preset
					// (eventonomy.php: EVENTONOMY_EDD_ITEM_ID + EVENTONOMY_FREE_LICENSE_KEY).
					'free'        => array(
						'item_id'  => 1666307,
						'key'      => 'eventonomyfree7a9c2e5d1f8b4c6a3e0d9b2f7c1a8e44',
						'basename' => 'eventonomy/eventonomy.php',
					),
					'store_url'   => 'https://wbcomdesigns.com/downloads/eventonomy/',
					'unlocks'     => __( 'Events as activity cards in the feed + attending events on member profiles.', 'buddynext' ),
					// The bridge that delivers this lives in BuddyNext Pro.
					'needs_pro'   => true,
				),
				'buddypress-member-blog' => array(
					'label'       => 'WB Member Blog',
					'integration' => 'blog',
					'why'         => __( 'Front-end publishing - members write and manage posts without wp-admin.', 'buddynext' ),
					'detect'      => static fn(): bool => defined( 'BUDDYPRESS_MEMBER_BLOG_VERSION' ),
					// Free-download credentials mirror WB Member Blog's own EDD-SL
					// preset (buddypress-member-blog.php:
					// BUDDYPRESS_MEMBER_BLOG_EDD_ITEM_ID + _EDD_LICENSE).
					'free'        => array(
						'item_id'  => 610863,
						'key'      => 'memberblog8d3a7c1e5f2b9a4c6e0d1f8b7a2c9e55',
						'basename' => 'buddypress-member-blog/buddypress-member-blog.php',
					),
					'store_url'   => 'https://wbcomdesigns.com/downloads/buddypress-member-blog/',
					'unlocks'     => __( 'An Articles tab on member profiles + article cards in the feed.', 'buddynext' ),
				),
			)
		);
	}

	/**
	 * Free Wbcom site tools: installed from our store, with their public GitHub release as the fallback.
	 *
	 * Kept apart from all(): they are not integrations, so the wizard's add-on step
	 * and Integration Settings never list them. The Add-ons tab and the Home demo card
	 * offer them. Not filterable: the download source is fixed here, never data.
	 *
	 *   source  'github'.
	 *   github  { repo, prefix }: the fallback asset is the .zip whose name starts with prefix.
	 *   free    { item_id, key, basename }: the store download, and installed/active detection.
	 *   logo    Bundled mark in assets/img/companions/ when it is not {slug}.svg, without .svg.
	 *
	 * @since 1.3.0
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function tools(): array {
		return array(
			'wbcom-demo-installer' => array(
				'label'     => 'Wbcom Assistant',
				'why'       => __( 'Sets up your theme and the Wbcom products with sample people and content, then removes it all in one click.', 'buddynext' ),
				'source'    => 'github',
				'github'    => array(
					'repo'   => 'buddynext/wbcom-demo-installer',
					'prefix' => 'wbcom-demo-installer-',
				),
				'detect'    => static fn(): bool => defined( 'WBCOM_DEMO_DIR' ) || function_exists( 'wbcom_demo_status' ),
				'free'      => array(
					'item_id'  => 1635604,
					'key'      => 'wbcomassistantfree9f2c8a4e7d1b6c3f0a5e8d2b4c7f1a69',
					'basename' => 'wbcom-demo-installer/wbcom-demo-installer.php',
				),
				'store_url' => 'https://wbcomdesigns.com/downloads/wbcom-demo-installer/',
				'screen'    => 'wbcom-demo',
				'logo'      => 'wbcom',
				'setup_url' => 'themes.php?page=wbcom-demo',
			),
			'wbcom-essential'      => array(
				'label'     => 'Wbcom Essential',
				'why'       => __( 'Blocks and widgets for designing your home page and community pages.', 'buddynext' ),
				'source'    => 'github',
				'github'    => array(
					'repo'   => 'vapvarun/wbcom-essential',
					'prefix' => 'wbcom-essential-',
				),
				'detect'    => static fn(): bool => defined( 'WBCOM_ESSENTIAL_VERSION' ),
				'free'      => array(
					'item_id'  => 1545975,
					'key'      => '1cf3c1cf9ea987039b97194ae9c64755',
					'basename' => 'wbcom-essential/loader.php',
				),
				'store_url' => 'https://wbcomdesigns.com/downloads/wbcom-essential/',
			),
		);
	}

	/**
	 * Where an owner downloads a GitHub tool by hand: the asset when known, else the latest release page.
	 *
	 * @since 1.3.0
	 *
	 * @param string $slug    Tool slug.
	 * @param string $zip_url Release asset URL, when the API returned one.
	 * @return array{zip_url:string,upload_url:string}
	 */
	public static function manual( string $slug, string $zip_url = '' ): array {
		$repo = (string) ( self::get( $slug )['github']['repo'] ?? '' );
		return array(
			'zip_url'    => '' !== $zip_url ? $zip_url : 'https://github.com/' . $repo . '/releases/latest',
			'upload_url' => self_admin_url( 'plugin-install.php?tab=upload' ),
		);
	}

	/**
	 * The ACTIVE companion whose bridge registers this integration key, or null.
	 *
	 * Lets Integration Settings name each box by the product the owner installed.
	 * Core can own a key a companion also maps to (the blog-to-feed toggle is `blog`),
	 * so an inactive companion lends neither its name nor its Active badge.
	 *
	 * @param string $integration_key Key on the buddynext_integrations registry.
	 * @return array<string, mixed>|null The entry, with its `slug` added.
	 */
	public static function for_integration( string $integration_key ): ?array {
		foreach ( self::all() as $slug => $entry ) {
			if ( ( $entry['integration'] ?? '' ) === $integration_key && self::is_active( (string) $slug ) ) {
				return array( 'slug' => (string) $slug ) + $entry;
			}
		}
		return null;
	}

	/**
	 * One companion or GitHub tool by slug.
	 *
	 * @param string $slug Companion slug.
	 * @return array<string, mixed>|null
	 */
	public static function get( string $slug ): ?array {
		$all = self::all() + self::tools();
		return $all[ $slug ] ?? null;
	}

	/**
	 * Whether a companion's capability is live (its detect probe passes).
	 *
	 * @param string $slug Companion slug.
	 * @return bool
	 */
	public static function is_active( string $slug ): bool {
		$entry = self::get( $slug );
		if ( null === $entry || ! is_callable( $entry['detect'] ?? null ) ) {
			return false;
		}
		return (bool) call_user_func( $entry['detect'] );
	}

	/**
	 * Whether the companion's plugin file exists on disk (installed, maybe inactive).
	 *
	 * @param string $slug Companion slug.
	 * @return bool
	 */
	public static function is_installed( string $slug ): bool {
		$entry    = self::get( $slug );
		$basename = (string) ( $entry['free']['basename'] ?? '' );
		if ( '' === $basename ) {
			return false;
		}
		return file_exists( trailingslashit( WP_PLUGIN_DIR ) . $basename );
	}

	/**
	 * Resolve a companion's lifecycle state for the UI.
	 *
	 * @param string $slug Companion slug.
	 * @return string 'active' | 'inactive' | 'not_installed' | 'unknown'.
	 */
	public static function status( string $slug ): string {
		if ( null === self::get( $slug ) ) {
			return 'unknown';
		}
		if ( self::is_active( $slug ) ) {
			return 'active';
		}
		if ( self::is_installed( $slug ) ) {
			return 'inactive';
		}
		return 'not_installed';
	}

	/**
	 * The admin's one-click activation link for a plugin on disk.
	 *
	 * @since 1.2.8
	 *
	 * @param string $basename Plugin basename.
	 * @return string
	 */
	public static function activate_url( string $basename ): string {
		return wp_nonce_url( self_admin_url( 'plugins.php?action=activate&plugin=' . rawurlencode( $basename ) . '&plugin_status=all' ), 'activate-plugin_' . $basename );
	}

	/**
	 * What an owner has to do next for a companion that is not yet connected.
	 *
	 * A Pro-bridged partner connects only through BuddyNext Pro, so without Pro
	 * that is the step whatever its own state: installing it alone connects nothing.
	 *
	 * @since 1.2.8
	 *
	 * @param string $slug Companion slug.
	 * @return array{state:string,label:string,url:string,external:bool}|null Null once connected.
	 */
	public static function next_step( string $slug ): ?array {
		$entry  = self::get( $slug );
		$status = self::status( $slug );
		if ( null === $entry ) {
			return null;
		}
		if ( ! empty( $entry['needs_pro'] ) ) {
			$pro = self::pro_action();
			if ( null !== $pro ) {
				return array( 'state' => 'needs_pro' ) + $pro;
			}
		}
		if ( 'active' === $status ) {
			return null;
		}
		$basename = (string) ( $entry['free']['basename'] ?? '' );
		if ( 'inactive' === $status && '' !== $basename && current_user_can( 'activate_plugins' ) ) {
			return array(
				'state'    => 'activate',
				'label'    => __( 'Activate', 'buddynext' ),
				'url'      => self::activate_url( $basename ),
				'external' => false,
			);
		}
		return array(
			'state'    => 'inactive' === $status ? 'inactive' : 'install',
			'label'    => 'inactive' === $status ? __( 'View add-on', 'buddynext' ) : __( 'Install', 'buddynext' ),
			'url'      => \BuddyNext\Admin\AdminHub::tab_url( 'settings', 'integrations' ) . '#bn-companion-' . sanitize_html_class( $slug ),
			'external' => false,
		);
	}

	/**
	 * Active partners that connect only through BuddyNext Pro, while Pro is not active.
	 *
	 * @return array<string, array<string, mixed>> Slug => entry.
	 */
	public static function waiting_for_pro(): array {
		if ( defined( 'BUDDYNEXTPRO_VERSION' ) ) {
			return array();
		}
		return array_filter(
			self::all(),
			static fn( array $entry, string $slug ): bool => ! empty( $entry['needs_pro'] ) && 'active' === self::status( $slug ),
			ARRAY_FILTER_USE_BOTH
		);
	}

	/**
	 * Where to buy BuddyNext Pro.
	 *
	 * @return string
	 */
	public static function pro_upgrade_url(): string {
		/**
		 * Filter the "Upgrade to Pro" destination URL.
		 *
		 * @param string $url Product page URL.
		 */
		return (string) apply_filters( 'buddynext_pro_upgrade_url', 'https://wbcomdesigns.com/downloads/buddynext-pro/' );
	}

	/**
	 * The one action that connects a Pro-only partner: activate BuddyNext Pro when
	 * it is installed, otherwise get it. Null once Pro is active.
	 *
	 * @return array{label:string,url:string,external:bool}|null
	 */
	public static function pro_action(): ?array {
		if ( defined( 'BUDDYNEXTPRO_VERSION' ) ) {
			return null;
		}
		$basename = 'buddynext-pro/buddynext-pro.php';
		if ( file_exists( WP_PLUGIN_DIR . '/' . $basename ) && current_user_can( 'activate_plugins' ) ) {
			return array(
				'label'    => __( 'Activate BuddyNext Pro', 'buddynext' ),
				'url'      => self::activate_url( $basename ),
				'external' => false,
			);
		}
		return array(
			'label'    => __( 'Get BuddyNext Pro', 'buddynext' ),
			'url'      => self::pro_upgrade_url(),
			'external' => true,
		);
	}
}
