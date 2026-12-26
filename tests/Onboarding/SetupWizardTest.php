<?php
/**
 * Tests for the admin setup wizard.
 *
 * @package BuddyNext\Tests\Onboarding
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Onboarding;

use BuddyNext\Core\Installer;
use BuddyNext\Onboarding\SetupWizard;

/**
 * Verifies SetupWizard state transitions and option persistence.
 *
 * @covers \BuddyNext\Onboarding\SetupWizard
 */
class SetupWizardTest extends \WP_UnitTestCase {

	/**
	 * System under test.
	 *
	 * @var SetupWizard
	 */
	private SetupWizard $wizard;

	/**
	 * Fresh wizard and cleared options before each test.
	 */
	public function set_up(): void {
		parent::set_up();
		Installer::run();

		// The bn_* tables have no ENGINE clause and are not rolled back on the
		// test DB, so profile-field rows seeded before edu_start_year/edu_end_year
		// became the registered 'year' type (they were once bare 'number') persist
		// as 'number'. Installer::run() will not re-converge them: the seed is
		// idempotent and the convergence migration is version-gated and already
		// recorded as applied. A fresh install seeds 'year' directly, so this only
		// bites a long-lived DB. Run the idempotent convergence so the seed the
		// convergence test reads is canonical on any DB (a no-op on a fresh one).
		$migrate = new \ReflectionMethod( Installer::class, 'maybe_migrate_year_fields' );
		$migrate->invoke( null );

		$this->wizard = new SetupWizard();
		delete_option( 'buddynext_setup_complete' );
		delete_option( 'buddynext_setup_step' );
	}

	/**
	 * Wizard is not complete before finish() is called.
	 */
	public function test_is_complete_returns_false_before_finish(): void {
		$this->assertFalse( $this->wizard->is_complete() );
	}

	/**
	 * Default current step is 1.
	 */
	public function test_get_current_step_starts_at_one(): void {
		$this->assertSame( 1, $this->wizard->get_current_step() );
	}

	/**
	 * Calling advance() moves to the next step.
	 */
	public function test_advance_increments_step(): void {
		$this->wizard->advance();
		$this->assertSame( 2, $this->wizard->get_current_step() );
	}

	/**
	 * Calling advance() writes the new step KEY to wp_options.
	 *
	 * Progress is persisted as the step key (not a positional integer) so that
	 * inserting or removing a step never shifts an in-flight wizard.
	 */
	public function test_advance_saves_step_to_options(): void {
		$this->wizard->advance();
		$this->assertSame( array_keys( $this->wizard->steps() )[1], get_option( 'buddynext_setup_step' ) );
	}

	/**
	 * Calling finish() marks the wizard as complete.
	 */
	public function test_finish_marks_complete(): void {
		$this->wizard->finish();
		$this->assertTrue( $this->wizard->is_complete() );
	}

	/**
	 * Calling finish() sets buddynext_setup_complete to '1'.
	 */
	public function test_finish_sets_option(): void {
		$this->wizard->finish();
		$this->assertSame( '1', get_option( 'buddynext_setup_complete' ) );
	}

	/**
	 * Calling finish() fires the buddynext_setup_complete action.
	 */
	public function test_finish_fires_action(): void {
		$fired = false;
		add_action(
			'buddynext_setup_complete',
			function () use ( &$fired ): void {
				$fired = true;
			}
		);
		$this->wizard->finish();
		$this->assertTrue( $fired );
	}

	/**
	 * Calling save_settings() persists the site_name to wp_options.
	 */
	public function test_save_settings_persists_site_name(): void {
		$this->wizard->save_settings( array( 'site_name' => 'My Community' ) );
		$this->assertSame( 'My Community', get_option( 'buddynext_site_name' ) );
	}

	/**
	 * Calling save_settings() passes brand_color through sanitize_hex_color.
	 */
	public function test_save_settings_sanitizes_brand_color(): void {
		$this->wizard->save_settings( array( 'brand_color' => '#00aabb' ) );
		$this->assertSame( '#00aabb', get_option( 'buddynext_brand_color' ) );
	}

	/**
	 * Calling save_settings() silently ignores unknown keys.
	 */
	public function test_save_settings_ignores_unknown_keys(): void {
		$this->wizard->save_settings( array( 'evil_key' => 'payload' ) );
		$this->assertFalse( get_option( 'buddynext_evil_key' ) );
	}

	/**
	 * Calling advance() more times than there are steps clamps at the last step.
	 */
	public function test_advance_does_not_exceed_max_step(): void {
		for ( $i = 0; $i < $this->wizard->step_count() + 5; $i++ ) {
			$this->wizard->advance();
		}
		$this->assertSame( $this->wizard->step_count(), $this->wizard->get_current_step() );
	}

	/**
	 * A legacy positional integer left in the step option resumes at the right
	 * key (back-compat for installs saved mid-wizard on the old scheme).
	 */
	public function test_legacy_numeric_step_maps_to_key(): void {
		update_option( 'buddynext_setup_step', 2 );
		$this->assertSame( array_keys( $this->wizard->steps() )[1], $this->wizard->current_step_key() );
		$this->assertSame( 2, $this->wizard->get_current_step() );
	}

	/**
	 * The step list is filterable: an add-on can append a keyed step.
	 */
	public function test_steps_are_filterable(): void {
		$cb = function ( array $steps ): array {
			$steps['my_addon'] = array(
				'label'  => 'My Addon',
				'render' => static function (): void {},
				'save'   => null,
			);
			return $steps;
		};
		add_filter( 'buddynext_setup_wizard_steps', $cb );

		$this->assertArrayHasKey( 'my_addon', $this->wizard->steps() );

		remove_filter( 'buddynext_setup_wizard_steps', $cb );
	}

	/**
	 * Return the private preset library.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function presets(): array {
		$method = new \ReflectionMethod( $this->wizard, 'get_profile_group_presets' );

		return (array) $method->invoke( $this->wizard );
	}

	/**
	 * G7 (card 10055921163): every preset field type must exist in the
	 * FieldType registry — no pseudo-types that silently degrade to text.
	 */
	public function test_preset_field_types_are_all_registered(): void {
		$registered = array_keys( \BuddyNext\Profile\FieldType::types() );

		foreach ( $this->presets() as $preset_key => $preset ) {
			foreach ( (array) $preset['fields'] as $field ) {
				$this->assertContains(
					$field[2],
					$registered,
					"Preset {$preset_key} field {$field[0]} declares unregistered type {$field[2]}."
				);
			}
		}
	}

	/**
	 * G7: the wizard presets and the Installer seed must produce ONE canonical
	 * schema — every preset field key must exist in the seeded
	 * bn_profile_fields with the exact same type.
	 */
	public function test_preset_fields_converge_with_installer_seed(): void {
		global $wpdb;

		$seeded = array();
		$rows   = $wpdb->get_results(
			"SELECT field_key, type FROM {$wpdb->prefix}bn_profile_fields",
			ARRAY_A
		);
		foreach ( (array) $rows as $row ) {
			$seeded[ (string) $row['field_key'] ] = (string) $row['type'];
		}

		foreach ( $this->presets() as $preset_key => $preset ) {
			foreach ( (array) $preset['fields'] as $field ) {
				$this->assertArrayHasKey(
					$field[0],
					$seeded,
					"Preset {$preset_key} field key {$field[0]} is not in the Installer seed (two provisioning paths, two schemas)."
				);
				$this->assertSame(
					$seeded[ $field[0] ],
					$field[2],
					"Preset {$preset_key} field {$field[0]} type diverges from the Installer seed."
				);
			}
		}
	}

	/**
	 * G7: legacy pseudo-typed rows from old wizard runs are converged to
	 * registered types by the v18 migration (values preserved).
	 */
	public function test_legacy_pseudo_type_rows_are_converged(): void {
		global $wpdb;

		$legacy = array(
			'legacy_social'    => array( 'social', 'url' ),
			'legacy_toggle'    => array( 'toggle', 'boolean' ),
			'legacy_daterange' => array( 'daterange', 'text' ),
		);

		$group_id = (int) $wpdb->get_var( "SELECT id FROM {$wpdb->prefix}bn_profile_groups ORDER BY id ASC LIMIT 1" );
		foreach ( $legacy as $key => list( $old_type ) ) {
			$wpdb->insert(
				$wpdb->prefix . 'bn_profile_fields',
				array(
					'group_id'  => $group_id,
					'field_key' => $key,
					'label'     => $key,
					'type'      => $old_type,
				),
				array( '%d', '%s', '%s', '%s' )
			);
		}

		$migrate = new \ReflectionMethod( Installer::class, 'maybe_migrate_wizard_preset_types' );
		$migrate->invoke( null );

		foreach ( $legacy as $key => list( , $new_type ) ) {
			$this->assertSame(
				$new_type,
				(string) $wpdb->get_var(
					$wpdb->prepare( "SELECT type FROM {$wpdb->prefix}bn_profile_fields WHERE field_key = %s", $key )
				)
			);
		}
	}

	/**
	 * Submit a wizard form the way the browser does and return where it redirected.
	 *
	 * @param array<string,mixed> $fields Posted fields.
	 * @return string The redirect location.
	 */
	private function submit_step( array $fields ): string {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() ); // Only a network admin can install themes.
		}
		$_POST    = array_merge( array( '_wpnonce' => wp_create_nonce( 'buddynext_wizard_step' ) ), $fields );
		$_REQUEST = $_POST;

		$stop = static function ( string $location ): void {
			throw new \RuntimeException( $location );
		};
		add_filter( 'wp_redirect', $stop );
		try {
			$this->wizard->handle_step_submit();
		} catch ( \RuntimeException $redirect ) {
			return $redirect->getMessage();
		} finally {
			remove_filter( 'wp_redirect', $stop );
			$_POST    = array();
			$_REQUEST = array();
		}
		return '';
	}

	/**
	 * Save & exit keeps what was typed, on every step that has a save, and does not advance.
	 */
	public function test_save_exit_persists_the_current_step(): void {
		update_option( 'buddynext_setup_step', 'branding' );
		$location = $this->submit_step(
			array(
				'wizard_action' => 'save_exit',
				'step'          => 'branding',
				'site_name'     => 'Saved On Exit',
			)
		);

		$this->assertStringContainsString( 'wizard=saved', $location );
		$this->assertSame( 'Saved On Exit', get_option( 'buddynext_site_name' ) );
		$this->assertSame( 'branding', $this->wizard->current_step_key() );

		update_option( 'buddynext_setup_step', 'registration' );
		$this->submit_step(
			array(
				'wizard_action' => 'save_exit',
				'step'          => 'registration',
				'reg_mode'      => 'closed',
			)
		);
		$this->assertSame( 'closed', get_option( 'buddynext_reg_mode' ) );
		$this->assertSame( 'registration', $this->wizard->current_step_key() );
	}

	/**
	 * Back and Skip still save nothing.
	 */
	public function test_back_and_skip_save_nothing(): void {
		update_option( 'buddynext_site_name', 'Untouched' );
		update_option( 'buddynext_setup_step', 'registration' );
		$this->submit_step(
			array(
				'wizard_action' => 'back',
				'step'          => 'registration',
				'reg_mode'      => 'closed',
			)
		);
		$this->assertFalse( get_option( 'buddynext_reg_mode' ) );

		$this->submit_step(
			array(
				'wizard_action' => 'skip',
				'step'          => 'branding',
				'site_name'     => 'Typed then skipped',
			)
		);
		$this->assertSame( 'Untouched', get_option( 'buddynext_site_name' ) );
	}

	/**
	 * The saved notice shows only on the landing page, only after the wizard's redirect.
	 */
	public function test_exit_notice_renders_only_after_the_redirect(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$render = function ( array $get ): string {
			$_GET = $get;
			ob_start();
			$this->wizard->render_exit_notice();
			$_GET = array();
			return (string) ob_get_clean();
		};

		$this->assertStringContainsString( 'progress is saved', $render( array( 'page' => 'buddynext', 'wizard' => 'saved' ) ) );
		$this->assertStringContainsString( 'Setup complete', $render( array( 'page' => 'buddynext', 'wizard' => 'done' ) ) );
		$this->assertSame( '', $render( array( 'page' => 'buddynext' ) ) );
		$this->assertSame( '', $render( array( 'page' => 'buddynext-spaces', 'wizard' => 'saved' ) ) );
	}

	/**
	 * Continue with the swatch untouched writes nothing, so the theme's accent stands.
	 */
	public function test_untouched_brand_colour_writes_nothing(): void {
		delete_option( 'buddynext_brand_color' );

		foreach ( array( 'continue', 'save_exit' ) as $action ) {
			update_option( 'buddynext_setup_step', 'branding' );
			$this->submit_step(
				array(
					'wizard_action' => $action,
					'step'          => 'branding',
					'site_name'     => 'Name',
					'brand_color'   => \BuddyNext\Theme\Appearance::DEFAULT_ACCENT_HEX,
				)
			);
			$this->assertFalse( get_option( 'buddynext_brand_color' ), $action );
			$this->assertSame( '', \BuddyNext\Theme\Appearance::picked_brand() );
		}
	}

	/**
	 * Only a colour the owner picked is stored, and a stored pick is left alone or replaced.
	 */
	public function test_picked_brand_colour_is_stored_and_a_stored_one_survives(): void {
		delete_option( 'buddynext_brand_color' );
		update_option( 'buddynext_setup_step', 'branding' );
		$post = array(
			'wizard_action' => 'save_exit',
			'step'          => 'branding',
			'site_name'     => 'Name',
		);

		$this->submit_step( $post + array( 'brand_color' => '#ff0000' ) );
		$this->assertSame( '#ff0000', get_option( 'buddynext_brand_color' ) );

		// Shown #ff0000, left as it is.
		$this->submit_step( $post + array( 'brand_color' => '#FF0000' ) );
		$this->assertSame( '#ff0000', get_option( 'buddynext_brand_color' ) );

		// From a real pick, the default accent is now a choice like any other.
		$this->submit_step( $post + array( 'brand_color' => \BuddyNext\Theme\Appearance::DEFAULT_ACCENT_HEX ) );
		$this->assertSame( \BuddyNext\Theme\Appearance::DEFAULT_ACCENT_HEX, get_option( 'buddynext_brand_color' ) );

		// A value stored by an earlier wizard run is not rewritten by walking past it.
		$this->submit_step( $post + array( 'brand_color' => \BuddyNext\Theme\Appearance::DEFAULT_ACCENT_HEX ) );
		$this->assertSame( \BuddyNext\Theme\Appearance::DEFAULT_ACCENT_HEX, get_option( 'buddynext_brand_color' ) );
	}

	/**
	 * A blank or spaces-only name keeps the stored one.
	 */
	public function test_blank_site_name_does_not_wipe_the_stored_one(): void {
		update_option( 'buddynext_setup_step', 'branding' );
		update_option( 'buddynext_site_name', 'Keep Me' );

		$this->submit_step(
			array(
				'wizard_action' => 'save_exit',
				'step'          => 'branding',
				'site_name'     => '   ',
			)
		);

		$this->assertSame( 'Keep Me', get_option( 'buddynext_site_name' ) );
	}

	/**
	 * The opt-in rule: unset, empty, invalid and the sentinel all read as not picked.
	 */
	public function test_picked_brand_reads_every_unpicked_shape(): void {
		delete_option( 'buddynext_brand_color' );
		$this->assertSame( '', \BuddyNext\Theme\Appearance::picked_brand() );

		foreach ( array( '', 'not-a-colour', '#0073aa', '#0073AA' ) as $value ) {
			update_option( 'buddynext_brand_color', $value );
			$this->assertSame( '', \BuddyNext\Theme\Appearance::picked_brand(), $value );
		}

		update_option( 'buddynext_brand_color', '#ff6b6b' );
		$this->assertSame( '#ff6b6b', \BuddyNext\Theme\Appearance::picked_brand() );
	}

	/**
	 * Plugins, then theme, come before the pages and menu that depend on them, and an admin who
	 * cannot change the theme is not shown the theme step.
	 */
	public function test_plugins_and_theme_come_before_pages(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}
		$this->assertSame( array( 'addons', 'theme', 'branding' ), array_slice( array_keys( $this->wizard->steps() ), 0, 3 ) );

		wp_set_current_user( 0 );
		$this->assertArrayNotHasKey( 'theme', $this->wizard->steps() );
	}

	/**
	 * The core three are ticked in first setup only; a finished site is never pre-ticked.
	 */
	public function test_only_the_core_three_are_ticked_and_only_in_first_setup(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}
		$off = static function ( array $all ): array {
			foreach ( $all as &$entry ) {
				$entry['detect'] = '__return_false';
			}
			return $all;
		};
		add_filter( 'buddynext_companions', $off );

		$ticked = function (): array {
			ob_start();
			( new \ReflectionMethod( $this->wizard, 'render_step_addons' ) )->invoke( $this->wizard );
			preg_match_all( '/value="([a-z-]+)"\s+checked/', (string) ob_get_clean(), $m );
			return $m[1];
		};
		$this->assertSame( array( 'wpmediaverse', 'jetonomy', 'wb-gamification' ), $ticked() );

		update_option( 'buddynext_setup_complete', '1' );
		$this->assertSame( array(), $ticked() );
		remove_filter( 'buddynext_companions', $off );
	}

	/**
	 * A BuddyX download that fails keeps the site's theme, stays on the step and says so.
	 */
	public function test_a_failed_theme_install_keeps_the_theme(): void {
		if ( wp_get_theme( 'buddyx' )->exists() ) {
			$this->markTestSkipped( 'BuddyX is already in this test site.' );
		}
		update_option( 'buddynext_setup_step', 'theme' );
		$before = get_stylesheet();
		$fail   = static fn() => new \WP_Error( 'offline', 'offline' );
		add_filter( 'themes_api', $fail );
		$location = $this->submit_step(
			array(
				'wizard_action' => 'continue',
				'step'          => 'theme',
				'theme_choice'  => 'buddyx',
			)
		);
		remove_filter( 'themes_api', $fail );

		$this->assertStringContainsString( 'theme_error=1', $location );
		$this->assertSame( $before, get_stylesheet() );
		$this->assertSame( 'theme', get_option( 'buddynext_setup_step' ) );
	}

	/**
	 * Keeping the current theme is remembered, so Get Started does not suggest another.
	 */
	public function test_keeping_the_theme_is_remembered(): void {
		update_option( 'buddynext_setup_step', 'theme' );
		$this->submit_step(
			array(
				'wizard_action' => 'continue',
				'step'          => 'theme',
				'theme_choice'  => 'keep',
			)
		);
		$this->assertSame( 'branding', get_option( 'buddynext_setup_step' ) );
		$this->assertSame( '1', (string) get_option( 'buddynext_theme_tip_ack' ) );
	}

	/**
	 * A finished site opens on Setup complete, whatever step marker it was left with.
	 */
	public function test_a_finished_site_opens_on_setup_complete(): void {
		update_option( 'buddynext_setup_step', 'registration' );
		update_option( 'buddynext_setup_complete', '1' );

		$this->assertSame( 'done', $this->wizard->current_step_key() );
		$this->assertSame( $this->wizard->step_count(), $this->wizard->get_current_step() );

		$_GET['step'] = 'registration';
		$this->assertSame( 'registration', $this->wizard->current_step_key(), 'A finished step can still be re-opened for review.' );
		unset( $_GET['step'] );
	}

	/**
	 * Finishing stores the last step, and Back on a finished site names the step it goes to.
	 */
	public function test_finish_and_back_keep_the_marker_in_step(): void {
		update_option( 'buddynext_setup_step', 'registration' );
		$this->wizard->finish();
		$this->assertSame( 'done', get_option( 'buddynext_setup_step' ) );

		$location = $this->submit_step(
			array(
				'wizard_action' => 'back',
				'step'          => 'done',
			)
		);
		$this->assertStringContainsString( 'step=', $location, 'Back on a finished site opens the previous step, not Setup complete again.' );
	}

	/**
	 * The verification row follows the Verification feature, and the stored choice survives it being off.
	 */
	public function test_email_verification_row_follows_the_feature(): void {
		update_option( 'buddynext_email_verify', true );
		add_filter( 'buddynext_feature_verification', '__return_false' );

		$this->submit_step(
			array(
				'wizard_action' => 'continue',
				'step'          => 'registration',
				'reg_mode'      => 'open',
			)
		);
		$this->assertTrue( (bool) get_option( 'buddynext_email_verify' ), 'A hidden row does not switch the setting off.' );

		update_option( 'buddynext_setup_step', 'registration' );
		$render = new \ReflectionMethod( SetupWizard::class, 'render_step_registration' );
		ob_start();
		$render->invoke( $this->wizard );
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString( 'name="email_verify"', $html );

		remove_filter( 'buddynext_feature_verification', '__return_false' );
		ob_start();
		$render->invoke( $this->wizard );
		$this->assertStringContainsString( 'name="email_verify"', (string) ob_get_clean() );
	}
}
