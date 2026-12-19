<?php
/**
 * A greyed-out control is not submitted, so saving its screen keeps what is stored.
 *
 * @package BuddyNext\Tests\Admin\Settings
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Admin\Settings;

use BuddyNext\Admin\Settings;
use BuddyNext\Admin\Settings\Field;

/**
 * Card 10461175127: Media links (disabled without MediaVerse) reported "That
 * choice is not available" on every General save, and saving Social with
 * Reactions off reset the owner's reaction choice to all of them.
 *
 * @covers \BuddyNext\Admin\Settings\Field::sanitizer
 * @covers \BuddyNext\Admin\Settings::sanitize_enabled_reactions
 * @covers \BuddyNext\Admin\Settings\Field::parents_on
 * @covers \BuddyNext\Admin\Settings\Field::visible
 */
class DisabledFieldKeepsValueTest extends \WP_UnitTestCase {

	private bool $disabled = true;

	private function field(): Field {
		return new Field(
			array(
				'key'               => 'bn_test_gated_select',
				'type'              => 'select',
				'default'           => 'activity',
				'choices'           => array(
					'activity'  => 'Activity',
					'dedicated' => 'Dedicated',
				),
				'disabled_callback' => fn() => $this->disabled,
			)
		);
	}

	private function set_reactions_feature( bool $on ): void {
		$features              = (array) get_option( 'buddynext_features', array() );
		$features['reactions'] = $on;
		update_option( 'buddynext_features', $features );
	}

	public function tear_down(): void {
		delete_option( 'bn_test_gated_select' );
		delete_option( 'buddynext_enabled_reactions' );
		delete_option( 'buddynext_features' );
		delete_option( 'bn_test_parent' );
		delete_option( 'bn_test_child' );
		unset( $_POST['option_page'], $_POST['bn_test_parent'] );
		global $wp_settings_errors;
		$wp_settings_errors = array();
		parent::tear_down();
	}

	public function test_disabled_select_keeps_its_value_without_an_error(): void {
		update_option( 'bn_test_gated_select', 'dedicated' );

		// options.php passes null for a field the browser did not send.
		$this->assertSame( 'dedicated', call_user_func( $this->field()->sanitizer(), null ) );
		$this->assertSame( array(), get_settings_errors( 'bn_test_gated_select' ) );
	}

	public function test_enabled_select_still_saves_and_still_rejects_unknown_values(): void {
		$this->disabled = false;

		$this->assertSame( 'dedicated', call_user_func( $this->field()->sanitizer(), 'dedicated' ) );
		$this->assertSame( 'activity', call_user_func( $this->field()->sanitizer(), 'nope' ) );
		$this->assertSame( array( 'invalid_choice' ), wp_list_pluck( get_settings_errors( 'bn_test_gated_select' ), 'code' ) );
	}

	public function test_reaction_choice_survives_a_save_while_reactions_are_off(): void {
		update_option( 'buddynext_enabled_reactions', array( 'like', 'love' ) );
		$this->set_reactions_feature( false );

		// The disabled palette posts nothing.
		$this->assertSame( array( 'like', 'love' ), ( new Settings() )->sanitize_enabled_reactions( null ) );
	}

	public function test_unticking_every_reaction_still_keeps_them_all_on(): void {
		$this->set_reactions_feature( true );
		$all = \BuddyNext\Reactions\ReactionService::available_reaction_types();

		$this->assertSame( $all, ( new Settings() )->sanitize_enabled_reactions( null ) );
		$this->assertSame( array( 'like', 'wow' ), ( new Settings() )->sanitize_enabled_reactions( array( 'wow', 'like' ) ) );
	}

	/**
	 * A sub-option of a switch that is off: hidden, not submitted, kept on save, and
	 * saved normally again once the switch is on (card 10619674702).
	 */
	public function test_sub_option_of_an_off_switch_keeps_its_value(): void {
		$child = new Field(
			array(
				'key'     => 'bn_test_child',
				'type'    => 'text',
				'default' => '',
				'show_if' => array( 'bn_test_parent' => true ),
			)
		);
		update_option( 'bn_test_child', 'Owner wording' );
		$_POST['option_page'] = 'buddynext_test';

		$_POST['bn_test_parent'] = '0';
		$this->assertFalse( $child->parents_on( $_POST ) );
		$this->assertSame( 'Owner wording', call_user_func( $child->sanitizer(), null ) );

		$_POST['bn_test_parent'] = '1';
		$this->assertTrue( $child->parents_on( $_POST ) );
		$this->assertSame( 'New wording', call_user_func( $child->sanitizer(), 'New wording' ) );

		// A programmatic write (wizard, recommended defaults) is never second-guessed.
		unset( $_POST['option_page'], $_POST['bn_test_parent'] );
		update_option( 'bn_test_parent', '0' );
		$this->assertSame( 'Scripted', call_user_func( $child->sanitizer(), 'Scripted' ) );
	}

	public function test_value_list_parent_and_feature_rows(): void {
		$row = new Field(
			array(
				'key'     => 'bn_test_child',
				'type'    => 'text',
				'show_if' => array( 'bn_test_parent' => array( 'custom' ) ),
			)
		);
		update_option( 'bn_test_parent', 'full' );
		$this->assertFalse( $row->parents_on() );
		update_option( 'bn_test_parent', 'custom' );
		$this->assertTrue( $row->parents_on() );
		$this->assertSame( '[{"key":"bn_test_parent","in":["custom"]}]', $row->show_if_json() );

		$palette = new Field(
			array(
				'key'     => 'buddynext_reactions_palette',
				'type'    => 'custom',
				'feature' => 'reactions',
			)
		);
		$this->set_reactions_feature( false );
		$this->assertFalse( $palette->visible() );
		$this->set_reactions_feature( true );
		$this->assertTrue( $palette->visible() );

		add_filter( 'buddynext_admin_field_visible', '__return_false' );
		$this->assertFalse( $palette->visible() );
		remove_filter( 'buddynext_admin_field_visible', '__return_false' );
	}

	/**
	 * The hand-drawn Registration tab applies the same rules: a feature row is
	 * not drawn while its feature is off, a child row is hidden and disabled
	 * while its parent is off, and the sign-up subtitle (on the form, not the
	 * side panel) never depends on the panel switch.
	 */
	public function test_registration_tab_draws_rows_under_their_rules(): void {
		$features               = (array) get_option( 'buddynext_features', array() );
		$features['onboarding'] = false;
		update_option( 'buddynext_features', $features );
		update_option( 'buddynext_reg_spam_protection', '0' );
		update_option( 'buddynext_auth_panel_show', '0' );

		ob_start();
		( new \ReflectionMethod( \BuddyNext\Admin\Settings::class, 'render_tab_registration' ) )->invoke( new \BuddyNext\Admin\Settings() );
		$html = (string) ob_get_clean();
		delete_option( 'buddynext_reg_spam_protection' );
		delete_option( 'buddynext_auth_panel_show' );

		$this->assertStringNotContainsString( 'name="buddynext_onboarding_redirect"', $html, 'Onboarding off: its redirect is not drawn.' );
		$this->assertMatchesRegularExpression( '/data-bn-show-if="[^"]*buddynext_reg_spam_protection[^"]*" hidden><fieldset class="bn-opt__deps" disabled>/', $html );
		$this->assertMatchesRegularExpression( '/data-bn-show-if="[^"]*buddynext_auth_panel_show[^"]*" hidden><fieldset class="bn-opt__deps" disabled>/', $html );
		$this->assertDoesNotMatchRegularExpression( '/disabled>(?:(?!<\/fieldset>).)*name="buddynext_signup_subtitle"/s', $html );
	}
}
