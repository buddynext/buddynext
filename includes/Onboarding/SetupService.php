<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * What is still to set up, and setting it up in one call, with the steps of the setup
 * wizard and the Get Started checklist.
 *
 * @package BuddyNext\Onboarding
 */

declare( strict_types=1 );

namespace BuddyNext\Onboarding;

use BuddyNext\Admin\Settings\SettingsService;
use BuddyNext\Admin\SetupChecklist;
use BuddyNext\Core\HubDescriptor;
use BuddyNext\Core\Installer;
use BuddyNext\Theme\Appearance;
use WP_Error;

/**
 * Setup outside the wizard screens.
 */
final class SetupService {

	/**
	 * The steps a community cannot do without; the rest are advice.
	 */
	private const REQUIRED = array( 'permalinks', 'pages', 'registration' );

	/**
	 * The answers of the wizard: input name => setting id.
	 */
	private const ANSWERS = array(
		'site_name'         => 'buddynext_site_name',
		'brand_color'       => 'buddynext_brand_color',
		'reg_mode'          => 'buddynext_reg_mode',
		'email_verify'      => 'buddynext_email_verify',
		'private_community' => 'buddynext_private_community',
	);

	/**
	 * Whether setup is complete, and each step.
	 *
	 * @return array{complete:bool, steps:array<int, array{id:string, label:string, required:bool, done:bool, missing:string, where:string}>}
	 */
	public function state(): array {
		$pages = self::page_titles();
		$steps = array();
		foreach ( SetupChecklist::steps() as $step ) {
			$done    = (bool) $step['done'];
			$missing = $done ? '' : (string) $step['desc'];
			if ( 'pages' === $step['key'] ) {
				$done = array() === $pages;
				/* translators: %s: comma-separated page titles. */
				$missing = $done ? '' : sprintf( __( 'Pages to create: %s.', 'buddynext' ), implode( ', ', $pages ) );
			}
			$steps[] = array(
				'id'       => (string) $step['key'],
				'label'    => (string) $step['label'],
				'required' => in_array( $step['key'], self::REQUIRED, true ),
				'done'     => $done,
				'missing'  => $missing,
				'where'    => (string) $step['cta'],
			);
		}

		/**
		 * Filter the setup steps the REST API and the get-setup-state ability answer with.
		 *
		 * @since 1.3.5
		 *
		 * @param array<int, array{id:string, label:string, required:bool, done:bool, missing:string, where:string}> $steps Steps.
		 */
		$steps = array_values( (array) apply_filters( 'buddynext_setup_state_steps', $steps ) );

		return array(
			'complete' => array() === array_filter( $steps, static fn( array $step ): bool => $step['required'] && ! $step['done'] ),
			'steps'    => $steps,
		);
	}

	/**
	 * Create what is missing and save the answers the owner has not given yet.
	 *
	 * Nothing the owner already chose changes: such an answer is listed in `kept`. A wrong
	 * value is refused even then, so the caller learns of it.
	 *
	 * @param array<string, mixed> $input   Answers, plus space_categories, front_page and pretty_permalinks.
	 * @param bool                 $dry_run Say what would happen without doing it.
	 * @return array<string, mixed>|WP_Error
	 */
	public function run( array $input, bool $dry_run = false ): array|WP_Error {
		$wizard   = new SetupWizard();
		$settings = new SettingsService();
		$asked    = array_intersect_key( $input, self::ANSWERS );
		if ( $asked ) {
			$checked = $settings->update( array_combine( array_map( static fn( string $name ): string => self::ANSWERS[ $name ], array_keys( $asked ) ), $asked ), true );
			if ( is_wp_error( $checked ) ) {
				return $checked;
			}
		}

		$kept = array_keys( array_filter( $asked, static fn( string $name ): bool => self::chosen( $name ), ARRAY_FILTER_USE_KEY ) );
		$save = array_diff_key( $asked, array_flip( $kept ) );
		if ( ! isset( $asked['reg_mode'] ) && ! self::chosen( 'reg_mode' ) ) {
			$save['reg_mode'] = buddynext_default_reg_mode(); // Who can join today, as the wizard would save it.
		}
		$pages      = self::page_titles();
		$permalinks = ! empty( $input['pretty_permalinks'] ) && SetupChecklist::needs_pretty_permalinks();
		$categories = array_filter( array_map( 'trim', array_map( 'strval', (array) ( $input['space_categories'] ?? array() ) ) ) );
		$front      = ! empty( $input['front_page'] ) && 'posts' === (string) get_option( 'show_on_front' );
		$menu       = ! wp_get_nav_menu_object( __( 'Community', 'buddynext' ) );

		if ( ! $dry_run ) {
			if ( $permalinks ) {
				SetupChecklist::use_pretty_permalinks();
			}
			Installer::create_hub_pages();
			$wizard->save_settings( $save );
			$categories = $wizard->create_space_categories( $categories );
			$front      = $front && $wizard->set_front_page();
			$menu       = $wizard->create_community_menu();
			/**
			 * Fires when setup is run in one call, after the community pages are made, so an
			 * add-on makes its own. Change nothing the owner already chose.
			 *
			 * @since 1.3.5
			 */
			do_action( 'buddynext_run_setup' );
			if ( ! $wizard->is_complete() ) {
				$wizard->finish();
			}
		}

		return array(
			'dry_run'          => $dry_run,
			'pages'            => $pages,
			'saved'            => array_keys( $save ),
			'kept'             => $kept,
			'space_categories' => array_values( $categories ),
			'menu'             => $menu,
			'front_page'       => $front,
			'permalinks'       => $permalinks,
		) + $this->state();
	}

	/**
	 * Whether the owner has already answered.
	 *
	 * @param string $name Input name.
	 * @return bool
	 */
	private static function chosen( string $name ): bool {
		if ( 'brand_color' === $name ) {
			return '' !== Appearance::picked_brand();
		}
		return ! in_array( get_option( self::ANSWERS[ $name ], null ), array( null, '' ), true );
	}

	/**
	 * Titles of the community pages that are due but not there.
	 *
	 * @return string[]
	 */
	private static function page_titles(): array {
		$titles = array_map( static fn( HubDescriptor $hub ): string => (string) $hub->title, Installer::missing_hub_pages() );

		/**
		 * Filter the titles of the pages setup still has to make.
		 *
		 * @since 1.3.5
		 *
		 * @param string[] $titles Page titles.
		 */
		return array_values( (array) apply_filters( 'buddynext_setup_missing_pages', $titles ) );
	}
}
