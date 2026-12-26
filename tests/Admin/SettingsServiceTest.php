<?php
/**
 * get-settings and update-settings: every owner setting is listed, a wrong value changes
 * nothing, secrets stay hidden, and only a site administrator gets in.
 *
 * @package BuddyNext\Tests\Admin
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Admin;

use BuddyNext\Admin\Settings;
use BuddyNext\Admin\Settings\SettingsService;
use BuddyNext\Auth\SocialLogin;
use BuddyNext\Outbound\AccessWebhookController;
use BuddyNext\Tests\Abilities\AbilityParityTestCase;

/**
 * @covers \BuddyNext\Admin\Settings\SettingsService
 * @covers \BuddyNext\Admin\Settings\OwnStoreSettings
 * @covers \BuddyNext\Admin\Settings\SettingsController
 */
class SettingsServiceTest extends AbilityParityTestCase {

	private function sign_in_admin(): int {
		$id = $this->admin();
		wp_set_current_user( $id );
		return $id;
	}

	private function value( string $id ) {
		$entry = ( new SettingsService() )->find( $id, '', 1, 1000 )['settings'];
		return array_column( $entry, 'value', 'id' )[ $id ];
	}

	public function test_every_field_of_the_settings_screens_is_listed_and_takes_its_own_value_back(): void {
		$this->sign_in_admin();
		$service = new SettingsService();
		$all     = $service->find( '', '', 1, 1000 );
		$ids     = array_column( $all['settings'], 'id' );

		foreach ( ( new Settings() )->settings_fields() as $section ) {
			foreach ( $section->fields as $field ) {
				if ( ! in_array( $field->type, array( 'readonly', 'custom' ), true ) ) {
					$this->assertContains( $field->key, $ids );
				}
			}
		}
		foreach ( $all['settings'] as $setting ) {
			$this->assertNotSame( '', $setting['label'], $setting['id'] );
			$again = $service->update( array( $setting['id'] => $setting['value'] ), true );
			$this->assertNotWPError( $again, $setting['id'] );
			$this->assertSame( 0, $again['changed'], $setting['id'] );
		}
	}

	public function test_a_wrong_value_changes_nothing(): void {
		$this->sign_in_admin();
		$service = new SettingsService();
		$cases   = array(
			'buddynext_public_explore'       => 'perhaps',
			'buddynext_reg_mode'             => 'nonsense',
			'buddynext_container_width_custom' => 5,
			'buddynext_brand_color'          => 'not a colour',
			'buddynext_enabled_reactions'    => array(),
			'buddynext_terms_page_id'        => 99999999,
			'buddynext_no_such_setting'      => 1,
			'buddynext_delete_data_on_uninstall' => true,
			'permission.buddynext-spaces/create' => 'boss',
		);
		foreach ( $cases as $id => $value ) {
			$theme  = 'dark' === $this->value( 'buddynext_default_theme' ) ? 'light' : 'dark';
			$before = $this->value( 'buddynext_default_theme' );
			$result = $service->update(
				array(
					'buddynext_default_theme' => $theme,
					$id                       => $value,
				)
			);
			$this->assertWPError( $result, $id );
			$this->assertSame( 400, $result->get_error_data()['status'], $id );
			$this->assertArrayHasKey( $id, $result->get_error_data()['errors'], $id );
			$this->assertSame( $before, $this->value( 'buddynext_default_theme' ), $id );
		}
	}

	public function test_dry_run_writes_nothing_and_a_change_reports_old_and_new(): void {
		$this->sign_in_admin();
		$service = new SettingsService();
		$dry     = $service->update( array( 'buddynext_default_theme' => 'dark' ), true );
		$this->assertSame( array( 'auto', 'dark', true ), array( $dry['settings'][0]['old'], $dry['settings'][0]['new'], $dry['settings'][0]['changed'] ) );
		$this->assertFalse( get_option( 'buddynext_default_theme' ) );

		$service->update( array( 'buddynext_default_theme' => 'dark' ) );
		$this->assertSame( 'dark', get_option( 'buddynext_default_theme' ) );
	}

	public function test_a_default_on_switch_that_was_never_saved_can_be_turned_off(): void {
		$this->sign_in_admin();
		$fields = array();
		foreach ( ( new SettingsService() )->find( '', '', 1, 1000 )['settings'] as $setting ) {
			if ( 'boolean' === $setting['type'] && $setting['editable'] && true === $setting['value'] && 'features' !== $setting['section'] && 'templates' !== $setting['section'] ) {
				$fields[] = $setting['id'];
			}
		}
		$this->assertNotEmpty( $fields );
		foreach ( $fields as $id ) {
			$this->assertNotWPError( ( new SettingsService() )->update( array( $id => false ), false, true ), $id );
			$this->assertFalse( $this->value( $id ), $id );
		}
	}

	public function test_each_store_of_its_own_is_changed_where_its_screen_changes_it(): void {
		$this->sign_in_admin();
		$result = ( new SettingsService() )->update(
			array(
				'permission.buddynext-spaces/create'    => 'moderator',
				'buddynext_feature_polls'               => false,
				'buddynext_slug_spaces'                 => 'groups-here',
				'buddynext_enabled_reactions'           => array( 'like', 'love' ),
				'email.bn.new_follower.subject'         => 'You have a follower',
				'email.bn.new_follower.enabled'         => false,
				'buddynext_social_login.google.enabled' => true,
				AccessWebhookController::OPT_ALLOW_SET_ROLE => true,
			),
			false,
			true
		);
		$this->assertNotWPError( $result );
		$this->assertSame( 'moderator', $this->value( 'permission.buddynext-spaces/create' ) );
		$this->assertFalse( buddynext_feature_enabled( 'polls' ) );
		$this->assertSame( 'groups-here', get_option( 'buddynext_slug_spaces' ) );
		$this->assertSame( array( 'like', 'love' ), get_option( 'buddynext_enabled_reactions' ) );
		$row = ( new \BuddyNext\Admin\EmailEditor() )->all_saved()['bn.new_follower'];
		$this->assertSame( array( 'You have a follower', '0' ), array( $row->subject, (string) $row->enabled ) );
		$this->assertStringContainsString( '{{actor_name}}', $this->value( 'email.bn.new_follower.body_html' ), 'The words that were not named stay.' );
		$this->assertTrue( ! empty( SocialLogin::settings()['google']['enabled'] ) );
		$this->assertSame( 1, (int) get_option( AccessWebhookController::OPT_ROLE_REVIEWED ) );
	}

	public function test_a_number_of_0_or_1_reaches_its_setting_through_the_ability(): void {
		$this->sign_in_admin();
		update_option( 'buddynext_terms_page_id', self::factory()->post->create( array( 'post_type' => 'page' ) ) );
		$answer = wp_get_ability( 'buddynext/update-settings' )->execute( array( 'settings' => array( 'buddynext_terms_page_id' => 0 ) ) );
		$this->assertNotWPError( $answer );
		$this->assertSame( 0, (int) get_option( 'buddynext_terms_page_id' ) );
		$answer = wp_get_ability( 'buddynext/update-settings' )->execute(
			array(
				'dry_run'  => true,
				'settings' => array(
					'buddynext_terms_page_id' => 1,
					'buddynext_feature_pwa'   => false,
				),
			)
		);
		$this->assertSame( array( 'buddynext_terms_page_id' ), array_keys( $answer->get_error_data()['errors'] ), 'A page that does not exist is refused by its own rule, and false is still a switch.' );
	}

	public function test_two_pages_cannot_take_one_address(): void {
		$this->sign_in_admin();
		$before = $this->value( 'buddynext_slug_spaces' );
		$result = ( new SettingsService() )->update( array( 'buddynext_slug_spaces' => $this->value( 'buddynext_slug_people' ) ) );
		$this->assertWPError( $result );
		$this->assertSame( $before, $this->value( 'buddynext_slug_spaces' ) );
	}

	public function test_a_stored_secret_is_never_shown_and_its_mask_never_replaces_it(): void {
		$this->sign_in_admin();
		update_option( 'buddynext_social_login', array( 'google' => array( 'client_id' => 'abc', 'client_secret' => 'top-secret-value' ) ) );
		$service = new SettingsService();
		$this->assertStringNotContainsString( 'top-secret-value', (string) wp_json_encode( $service->find( '', '', 1, 1000 ) ) );

		$key = 'buddynext_social_login.google.client_secret';
		$this->assertSame( 0, $service->update( array( $key => SettingsService::MASK ) )['changed'] );
		$this->assertWPError( $service->update( array( $key => 'another-secret' ) ) );
		$this->assertTrue( $service->update( array( $key => 'another-secret' ), true )['settings'][0]['confirm'] );
		$this->assertSame( 'top-secret-value', get_option( 'buddynext_social_login' )['google']['client_secret'] );
		$changed = $service->update( array( $key => 'another-secret' ), false, true );
		$this->assertStringNotContainsString( 'secret-value', (string) wp_json_encode( $changed ) );
		$this->assertStringNotContainsString( 'another-secret', (string) wp_json_encode( $changed ) );
		$this->assertSame( 'another-secret', get_option( 'buddynext_social_login' )['google']['client_secret'] );
		$this->assertSame( 'abc', get_option( 'buddynext_social_login' )['google']['client_id'] );

		// Asked for by name, an empty key is removed; the form's blank field still keeps it.
		$service->update( array( $key => '' ), false, true );
		$this->assertSame( '', get_option( 'buddynext_social_login' )['google']['client_secret'] );
	}

	public function test_letting_outside_services_do_more_needs_the_owners_word(): void {
		$this->sign_in_admin();
		$service = new SettingsService();
		foreach ( array(
			AccessWebhookController::OPT_ALLOW_SET_ROLE    => true,
			AccessWebhookController::OPT_CREATE_MEMBERS    => true,
			AccessWebhookController::OPT_STRICT_SIGNATURES => false,
		) as $key => $open ) {
			$this->assertWPError( $service->update( array( $key => $open, 'buddynext_default_theme' => 'dark' ) ), $key );
			$this->assertFalse( get_option( 'buddynext_default_theme' ) );
			$this->assertSame( 1, $service->update( array( $key => $open ), false, true )['changed'], $key );
			$this->assertSame( 1, $service->update( array( $key => ! $open ) )['changed'], $key );
		}
	}

	public function test_only_an_administrator_gets_in(): void {
		foreach ( array( 0, self::factory()->user->create( array( 'role' => 'editor' ) ) ) as $viewer ) {
			$this->assertContains( $this->rest( $viewer, 'GET', '/buddynext/v1/admin/settings' )->get_status(), array( 401, 403 ) );
			$this->assertContains( $this->rest( $viewer, 'POST', '/buddynext/v1/admin/settings', array( 'settings' => array( 'buddynext_default_theme' => 'dark' ) ) )->get_status(), array( 401, 403 ) );
			$this->assertWPError( $this->run_ability( $viewer, 'buddynext/get-settings', array() ) );
			$this->assertWPError( $this->run_ability( $viewer, 'buddynext/update-settings', array( 'settings' => array( 'buddynext_default_theme' => 'dark' ) ) ) );
		}
		$this->assertFalse( get_option( 'buddynext_default_theme' ) );

		$admin = $this->sign_in_admin();
		$this->assertSame( 1, $this->run_ability( $admin, 'buddynext/update-settings', array( 'settings' => array( 'buddynext_default_theme' => 'dark' ) ) )['changed'] );
		$found = $this->run_ability( $admin, 'buddynext/get-settings', array( 'search' => 'default theme' ) );
		$this->assertSame( 'dark', $found['settings'][0]['value'] );
	}
}
