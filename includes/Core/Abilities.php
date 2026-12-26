<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * WordPress Abilities API registration.
 *
 * Collects BuddyNext's executable abilities into one Abilities\Registry, which
 * Free and Pro both fill through the `buddynext_register_abilities` action, and
 * registers them with the Abilities API (WP 6.9+). On older installs nothing is
 * registered.
 *
 * Community permissions (`buddynext-feed/create-post`, ...) are PermissionService
 * keys, edited on the Roles tab. They are not abilities: an ability is an action
 * an assistant can run.
 *
 * @package BuddyNext\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Core;

use BuddyNext\Abilities\AdminAbilities;
use BuddyNext\Abilities\FeedAbilities;
use BuddyNext\Abilities\GrowthAbilities;
use BuddyNext\Abilities\MemberAbilities;
use BuddyNext\Abilities\ModerationAbilities;
use BuddyNext\Abilities\OwnerAbilities;
use BuddyNext\Abilities\Registry;
use BuddyNext\Abilities\SpaceAbilities;

/**
 * Hooks the shared registry into the Abilities API.
 */
class Abilities {

	/**
	 * The collected registry, built once per instance.
	 *
	 * @var Registry|null
	 */
	private ?Registry $registry = null;

	/**
	 * Hook registration into the Abilities API init actions.
	 *
	 * No-ops on WordPress < 6.9 where the API is unavailable.
	 * Must be called from plugins_loaded so the hooks are registered in time.
	 */
	public function register(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		add_action( 'buddynext_register_abilities', array( new FeedAbilities(), 'register' ) );
		add_action( 'buddynext_register_abilities', array( new MemberAbilities(), 'register' ) );
		add_action( 'buddynext_register_abilities', array( new SpaceAbilities(), 'register' ) );
		add_action( 'buddynext_register_abilities', array( new ModerationAbilities(), 'register' ) );
		add_action( 'buddynext_register_abilities', array( new GrowthAbilities(), 'register' ) );
		add_action( 'buddynext_register_abilities', array( new OwnerAbilities(), 'register' ) );
		add_action( 'buddynext_register_abilities', array( new AdminAbilities(), 'register' ) );
		add_action( 'wp_abilities_api_categories_init', array( $this, 'do_register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'do_register' ) );
	}

	/**
	 * The registry, filled by every provider on first use.
	 *
	 * @return Registry
	 */
	public function registry(): Registry {
		if ( null === $this->registry ) {
			$this->registry = new Registry();
			$this->registry->add_category(
				Registry::CATEGORY,
				__( 'BuddyNext community', 'buddynext' ),
				__( 'Run the community: feed, members, Spaces, moderation, notifications and search.', 'buddynext' )
			);

			/**
			 * Add ability categories and abilities to BuddyNext's registry.
			 *
			 * Free's domains and Pro's membership domain both register here.
			 *
			 * @since 1.3.1
			 *
			 * @param Registry $registry The shared registry.
			 */
			do_action( 'buddynext_register_abilities', $this->registry );

			// Slugs added here used to be registered as no-op permission adverts; the list is no longer read.
			apply_filters_deprecated( 'buddynext_abilities', array( array() ), '1.3.1', 'buddynext_register_abilities' );
		}
		return $this->registry;
	}

	/**
	 * Register the ability categories.
	 *
	 * Runs on wp_abilities_api_categories_init, before any ability.
	 */
	public function do_register_category(): void {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}

		foreach ( $this->registry()->categories() as $slug => $category ) {
			wp_register_ability_category( $slug, $category );
		}
	}

	/**
	 * Register every collected ability with the Abilities API.
	 *
	 * Runs on wp_abilities_api_init.
	 */
	public function do_register(): void {
		foreach ( $this->registry()->abilities() as $name => $args ) {
			wp_register_ability( $name, $args );
		}
	}

	/**
	 * Former execute callback of the permission adverts.
	 *
	 * @deprecated 1.3.1 Abilities execute their REST route; nothing calls this.
	 *
	 * @return bool
	 */
	public function noop(): bool {
		_deprecated_function( __METHOD__, '1.3.1' );
		return true;
	}

	/**
	 * Former catalog of permission adverts.
	 *
	 * @deprecated 1.3.1 Permissions are PermissionService keys; abilities come from the registry.
	 *
	 * @return string[] Names of the registered abilities.
	 */
	public function get_catalog(): array {
		_deprecated_function( __METHOD__, '1.3.1', 'BuddyNext\Core\Abilities::registry()' );
		return array_keys( $this->registry()->abilities() );
	}
}
