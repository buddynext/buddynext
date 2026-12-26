<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * BuddyNext companion installer.
 *
 * Installs a companion plugin by reusing the EDD delivery channel the companions
 * already speak: ask the store (buddynext_licence_request()) for `get_version` + item_id + key,
 * take the signed package URL it returns, and hand it to WP core's
 * Plugin_Upgrader. Free companions install with the baked-in free distribution
 * key (the same key in the companion's own main file); the store only authorizes
 * the download once the license is activated for this domain.
 *
 * Security: install_plugins capability required; only catalog slugs are
 * installable; the download URL is resolved through EDD (or the GitHub releases
 * API for the free site tools), never client input; the download host is locked to
 * wbcomdesigns.com, or https github.com, and their subdomains. BuddyNext's job ends at activation:
 * the companion's own bundled SDK then manages its updates.
 *
 * @package BuddyNext\Integrations
 */

declare( strict_types=1 );

namespace BuddyNext\Integrations;

use WP_Error;

/**
 * One-click free install + activate for catalog companions.
 */
final class CompanionInstaller {

	/**
	 * HTTP timeout (seconds) for the package probe.
	 */
	private const TIMEOUT = 20;

	/**
	 * Install (and activate) a companion.
	 *
	 * @param string $slug Companion slug (must be in the registry).
	 * @return true|WP_Error True on success (installed + active), WP_Error otherwise.
	 */
	public static function install( string $slug ) {
		if ( ! current_user_can( 'install_plugins' ) ) {
			return new WP_Error( 'buddynext_cap', __( 'You do not have permission to install plugins.', 'buddynext' ), array( 'status' => 403 ) );
		}

		$entry = CompanionRegistry::get( $slug );
		if ( null === $entry ) {
			return new WP_Error( 'buddynext_unknown_companion', __( 'Unknown integration.', 'buddynext' ), array( 'status' => 404 ) );
		}

		// Already live — nothing to do.
		if ( CompanionRegistry::is_active( $slug ) ) {
			return true;
		}

		if ( 'github' === ( $entry['source'] ?? '' ) ) {
			return self::install_tool( $slug, $entry );
		}

		$config  = is_array( $entry['free'] ?? null ) ? $entry['free'] : array();
		$item_id = (int) ( $config['item_id'] ?? 0 );
		$key     = (string) ( $config['key'] ?? '' );
		if ( $item_id <= 0 || '' === $key ) {
			return new WP_Error( 'buddynext_no_item', __( 'This integration cannot be installed automatically. Visit the store.', 'buddynext' ), array( 'status' => 400 ) );
		}

		// Installed but inactive → just activate it (idempotent, never re-download).
		$basename = (string) ( $config['basename'] ?? '' );
		if ( '' !== $basename && file_exists( trailingslashit( WP_PLUGIN_DIR ) . $basename ) ) {
			return self::activate( $basename );
		}

		$installed = self::install_from_store( $item_id, $key );
		if ( is_wp_error( $installed ) ) {
			return $installed;
		}

		return self::activate( '' !== $basename ? $basename : $installed );
	}

	/**
	 * Download and unpack a free plugin from our store.
	 *
	 * @param int    $item_id Store item.
	 * @param string $key     Free distribution key.
	 * @return string|WP_Error The installed plugin's basename.
	 */
	private static function install_from_store( int $item_id, string $key ) {
		// EDD Software Licensing only authorizes the download once the license is
		// activated for this domain. Activate first, then surface the store's real
		// reason if it refuses, so a failure is diagnosable.
		$activation = self::activate_license( $item_id, $key );
		if ( is_wp_error( $activation ) ) {
			return $activation;
		}

		$package = self::resolve_package_url( $item_id, $key );
		if ( is_wp_error( $package ) ) {
			return $package;
		}

		return self::install_package( $package );
	}

	/**
	 * Install (or just activate) a free site tool: from our store, else its latest public GitHub release.
	 *
	 * The zip URL comes from the GitHub releases API for the repo fixed in the registry,
	 * never from the request, and must be https on github.com or a subdomain. Every
	 * failure carries a `manual` payload (release zip + upload screen) so the owner can
	 * install by hand when the host cannot reach GitHub or blocks installs.
	 *
	 * @param string               $slug  Tool slug.
	 * @param array<string, mixed> $entry Registry entry.
	 * @return true|WP_Error
	 */
	private static function install_tool( string $slug, array $entry ) {
		$basename = (string) ( $entry['free']['basename'] ?? '' );
		if ( '' !== $basename && file_exists( trailingslashit( WP_PLUGIN_DIR ) . $basename ) ) {
			return self::activate( $basename );
		}

		if ( ! wp_is_file_mod_allowed( 'buddynext_companion_install' ) ) {
			return self::github_error( $slug, 'buddynext_install_disabled', CompanionGithubUi::blocked_reason(), 403 );
		}

		$installed = self::install_from_store( (int) ( $entry['free']['item_id'] ?? 0 ), (string) ( $entry['free']['key'] ?? '' ) );
		if ( ! is_wp_error( $installed ) ) {
			return self::activate( '' !== $basename ? $basename : $installed );
		}

		// The store did not deliver it: take the public release instead.
		$repo    = (string) ( $entry['github']['repo'] ?? '' );
		$prefix  = (string) ( $entry['github']['prefix'] ?? '' );
		$package = self::github_asset_url( $repo, $prefix );
		if ( is_wp_error( $package ) ) {
			return self::github_error( $slug, $package->get_error_code(), $package->get_error_message(), 502 );
		}

		$installed = self::install_package( $package, false );
		if ( is_wp_error( $installed ) ) {
			$message = 'download_failed' === $installed->get_error_code()
				? __( 'Your host could not download the file from GitHub.', 'buddynext' )
				: $installed->get_error_message();
			return self::github_error( $slug, (string) $installed->get_error_code(), $message, 502, $package );
		}

		return self::activate( '' !== $basename ? $basename : (string) $installed );
	}

	/**
	 * The download URL of the latest release asset named `<prefix>*.zip`.
	 *
	 * @param string $repo   owner/name.
	 * @param string $prefix Asset name prefix.
	 * @return string|WP_Error
	 */
	private static function github_asset_url( string $repo, string $prefix ) {
		$response = wp_remote_get(
			'https://api.github.com/repos/' . $repo . '/releases/latest',
			array(
				'timeout' => self::TIMEOUT,
				'headers' => array( 'Accept' => 'application/vnd.github+json' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'buddynext_github_unreachable', __( 'Your host could not reach GitHub to download it.', 'buddynext' ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $code || ! is_array( $body ) ) {
			return new WP_Error(
				'buddynext_github_unreachable',
				sprintf(
					/* translators: %d: HTTP status code. */
					__( 'GitHub did not return the latest release (HTTP %d).', 'buddynext' ),
					$code
				)
			);
		}

		foreach ( (array) ( $body['assets'] ?? array() ) as $asset ) {
			$name = (string) ( $asset['name'] ?? '' );
			if ( '' === $prefix || ! str_starts_with( $name, $prefix ) || ! str_ends_with( $name, '.zip' ) ) {
				continue;
			}
			$url = (string) ( $asset['browser_download_url'] ?? '' );
			if ( ! self::is_github_url( $url ) ) {
				return new WP_Error( 'buddynext_bad_package_host', __( 'The download URL was not on GitHub, so it was not used.', 'buddynext' ) );
			}
			return $url;
		}

		return new WP_Error( 'buddynext_github_no_asset', __( 'The latest GitHub release has no plugin zip.', 'buddynext' ) );
	}

	/**
	 * Whether a URL is https on github.com or one of its subdomains.
	 *
	 * @param string $url Candidate URL.
	 * @return bool
	 */
	public static function is_github_url( string $url ): bool {
		$parts = wp_parse_url( $url );
		$host  = strtolower( (string) ( $parts['host'] ?? '' ) );
		return 'https' === strtolower( (string) ( $parts['scheme'] ?? '' ) )
			&& ( 'github.com' === $host || str_ends_with( $host, '.github.com' ) );
	}

	/**
	 * A GitHub install failure the UI can turn into the manual fallback.
	 *
	 * @param string $slug    Tool slug.
	 * @param string $code    Error code.
	 * @param string $message Plain-language reason.
	 * @param int    $status  HTTP status for REST.
	 * @param string $zip_url Release asset URL, when known.
	 * @return WP_Error
	 */
	private static function github_error( string $slug, string $code, string $message, int $status, string $zip_url = '' ): WP_Error {
		return new WP_Error(
			$code,
			$message,
			array(
				'status' => $status,
				'manual' => CompanionRegistry::manual( $slug, $zip_url ),
			)
		);
	}

	/**
	 * Activate the free license for this domain (EDD authorizes the download only
	 * after this). Returns true on valid/active; a WP_Error carrying the store's
	 * own reason otherwise.
	 *
	 * @param int    $item_id Store product id.
	 * @param string $key     Free distribution key.
	 * @return true|WP_Error
	 */
	private static function activate_license( int $item_id, string $key ) {
		// Same host and fallback as update checks (buddynext_licence_request() in bootstrap.php).
		$reply = \buddynext_licence_request(
			array(
				'edd_action' => 'activate_license',
				'item_id'    => $item_id,
				'license'    => $key,
			)
		);
		if ( false === $reply ) {
			return new WP_Error( 'buddynext_store_unreachable', __( 'Could not reach the store to activate the license. Try again.', 'buddynext' ), array( 'status' => 502 ) );
		}
		$body = (array) $reply;

		$status = (string) ( $body['license'] ?? '' );
		if ( in_array( $status, array( 'valid', 'active' ), true ) ) {
			return true;
		}
		if ( 'invalid' === $status && ! empty( $body['success'] ) ) {
			return true;
		}

		$reason = (string) ( $body['error'] ?? ( '' !== $status ? $status : 'unknown' ) );
		return new WP_Error(
			'buddynext_license_activation_failed',
			sprintf(
				/* translators: %s: the store's activation error reason. */
				__( 'The store would not activate this free license for your site (reason: %s). This is a store-side license configuration issue, not a site error.', 'buddynext' ),
				$reason
			),
			array( 'status' => 502 )
		);
	}

	/**
	 * Ask the store for the signed package URL for an item.
	 *
	 * @param int    $item_id Store product id.
	 * @param string $key     Free distribution key.
	 * @return string|WP_Error Package URL, or WP_Error.
	 */
	private static function resolve_package_url( int $item_id, string $key ) {
		$reply = \buddynext_licence_request(
			array(
				'edd_action' => 'get_version',
				'item_id'    => $item_id,
				'license'    => $key,
			)
		);
		if ( false === $reply ) {
			return new WP_Error( 'buddynext_store_unreachable', __( 'Could not reach the store. Try again.', 'buddynext' ), array( 'status' => 502 ) );
		}
		$body = (array) $reply;

		$package = (string) ( $body['download_link'] ?? ( $body['package'] ?? '' ) );
		if ( '' === $package ) {
			return new WP_Error( 'buddynext_no_package', __( 'The store did not return a download for this plugin.', 'buddynext' ), array( 'status' => 502 ) );
		}

		// Lock the download to the store host — never follow a redirect off-domain.
		$host = (string) wp_parse_url( $package, PHP_URL_HOST );
		if ( '' === $host || ! ( 'wbcomdesigns.com' === $host || str_ends_with( $host, '.wbcomdesigns.com' ) ) ) {
			return new WP_Error( 'buddynext_bad_package_host', __( 'The download URL was not on the trusted store host.', 'buddynext' ), array( 'status' => 502 ) );
		}

		return $package;
	}

	/**
	 * Download + unpack a plugin zip via WP core's Plugin_Upgrader.
	 *
	 * @param string $package Signed package URL.
	 * @param bool   $probe   Re-request a failed store download to surface the store's reason.
	 * @return string|WP_Error Installed plugin basename/destination, or WP_Error.
	 */
	private static function install_package( string $package, bool $probe = true ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		$creds = request_filesystem_credentials( '', '', false, false, null );
		if ( false === $creds || ! WP_Filesystem( $creds ) ) {
			return new WP_Error( 'buddynext_fs', __( 'WordPress needs filesystem access to install plugins. Configure direct file access or install from the Plugins screen.', 'buddynext' ) );
		}

		$skin     = new \WP_Ajax_Upgrader_Skin();
		$upgrader = new \Plugin_Upgrader( $skin );
		$result   = $upgrader->install( $package );

		if ( is_wp_error( $result ) ) {
			// WP's generic "download_failed" hides WHY. Probe the package URL once so
			// the message carries the store's real reason (e.g. a 401 "Invalid
			// license supplied"), which is what makes this diagnosable.
			if ( $probe && 'download_failed' === $result->get_error_code() ) {
				$probe  = wp_remote_get( $package, array( 'timeout' => self::TIMEOUT ) );
				$code   = is_wp_error( $probe ) ? 0 : (int) wp_remote_retrieve_response_code( $probe );
				$reason = is_wp_error( $probe ) ? $probe->get_error_message() : trim( wp_strip_all_tags( (string) wp_remote_retrieve_body( $probe ) ) );
				if ( $code >= 400 ) {
					return new WP_Error(
						'buddynext_download_rejected',
						sprintf(
							/* translators: 1: HTTP status, 2: store reason text. */
							__( 'The store rejected the download (HTTP %1$d: %2$s). This is a store-side license/entitlement issue.', 'buddynext' ),
							$code,
							'' !== $reason ? mb_substr( $reason, 0, 120 ) : __( 'no reason given', 'buddynext' )
						),
						array( 'status' => 502 )
					);
				}
			}
			return $result;
		}
		if ( true !== $result ) {
			$errors = $skin->get_errors();
			if ( is_wp_error( $errors ) && $errors->has_errors() ) {
				return $errors;
			}
			return new WP_Error( 'buddynext_install_failed', __( 'The plugin could not be installed.', 'buddynext' ) );
		}

		return (string) $upgrader->plugin_info();
	}

	/**
	 * Activate an installed plugin by basename.
	 *
	 * @param string $basename e.g. "jetonomy/jetonomy.php".
	 * @return true|WP_Error
	 */
	private static function activate( string $basename ) {
		if ( '' === $basename ) {
			return new WP_Error( 'buddynext_activate', __( 'Installed, but the plugin could not be activated automatically. Activate it from the Plugins screen.', 'buddynext' ) );
		}
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$activated = activate_plugin( $basename );
		if ( is_wp_error( $activated ) ) {
			return $activated;
		}

		self::defuse_activation_redirect( $basename );

		return true;
	}

	/**
	 * Stop a freshly-activated companion from hijacking the setup wizard.
	 *
	 * Every plugin in this family sets a short-lived "just activated" transient
	 * and redirects to its OWN wizard on the next admin page load. That is
	 * correct when an owner activates it from the Plugins screen, and wrong when
	 * WE activated it on their behalf from inside step 7 of our wizard: the
	 * owner gets a wizard inside a wizard and never reaches step 8.
	 *
	 * Clearing the flag rather than passing $silent = true to activate_plugin()
	 * is deliberate. Silent activation ALSO skips the plugin's own activation
	 * hook, so its tables would never be created - a far worse bug than the one
	 * being fixed. The plugin activates completely; only its redirect is
	 * dropped.
	 *
	 * The map covers the companions this installer offers, since those are the
	 * only plugins it activates. The filter lets a companion that changes its
	 * key - or a site owner with their own - keep working.
	 *
	 * @param string $basename Plugin basename that was just activated.
	 * @return void
	 */
	private static function defuse_activation_redirect( string $basename ): void {
		$slug = strtok( $basename, '/' );

		$map = array(
			'jetonomy'        => array( 'jetonomy_activation_redirect' ),
			'wpmediaverse'    => array( 'mvs_activation_redirect' ),
			'wp-career-board' => array( 'wcb_activation_redirect' ),
			'eventonomy'      => array( 'evnm_show_wizard_redirect' ),
			'learnomy'        => array( 'learnomy_activation_redirect' ),
			'wb-gamification' => array( 'wb_gam_pending_setup_redirect' ),
			'wb-listora'      => array( 'wb_listora_show_wizard_redirect' ),
		);

		/**
		 * Filter the "just activated, redirect me" flags (transients or options) cleared after the
		 * setup wizard activates a companion.
		 *
		 * @param array<string, string[]> $map      Plugin slug => flag names.
		 * @param string                  $basename Plugin basename activated.
		 */
		$map = (array) apply_filters( 'buddynext_companion_activation_redirect_keys', $map, $basename );

		foreach ( (array) ( $map[ $slug ] ?? array() ) as $flag ) {
			delete_transient( (string) $flag );
			delete_option( (string) $flag );
		}
	}
}
