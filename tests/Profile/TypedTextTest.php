<?php
/**
 * Profile text with "<" in it is saved whole and read back as typed.
 *
 * @package BuddyNext\Tests\Profile
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Profile;

use BuddyNext\Onboarding\OnboardingService;
use BuddyNext\Profile\FieldType;
use BuddyNext\Profile\MemberDirectoryService;

/**
 * @covers \BuddyNext\Profile\FieldType
 */
class TypedTextTest extends \WP_UnitTestCase {

	private const TYPED = 'if a<b and c>d then I <3 it';

	/**
	 * @dataProvider types
	 */
	public function test_text_survives_repeated_saves( string $type ): void {
		$field  = array(
			'type'      => $type,
			'field_key' => 'x',
		);
		$stored = FieldType::sanitize( $field, self::TYPED );

		$this->assertSame( 'if a&lt;b and c>d then I &lt;3 it', $stored );
		$this->assertSame( $stored, FieldType::sanitize( $field, $stored ), 'Sanitising stored text changes nothing.' );
		$this->assertSame( self::TYPED, FieldType::rest_value( $field, $stored ) );
		$this->assertStringContainsString( 'a&lt;b and c&gt;d', FieldType::render_input( $field, $stored, 'x' ) );
		$this->assertStringNotContainsString( '&amp;lt;', FieldType::render_input( $field, $stored, 'x' ) );
	}

	public static function types(): array {
		return array( array( 'text' ), array( 'textarea' ) );
	}

	public function test_a_script_is_text_on_the_page(): void {
		$field = array( 'type' => 'textarea' );
		$html  = FieldType::render_display( $field, FieldType::sanitize( $field, '<script>alert(1)</script>' ) );

		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringContainsString( '&lt;script', $html );
	}

	public function test_other_types_are_not_decoded(): void {
		$json = '{"address":"A &lt; B"}';
		$this->assertSame( $json, FieldType::as_typed( array( 'type' => 'location' ), $json ) );
	}

	public function test_the_profile_route_and_onboarding_keep_the_text(): void {
		$user = self::factory()->user->create();
		wp_set_current_user( $user );

		( new OnboardingService() )->save_profile( $user, array( 'bio' => self::TYPED ) );

		$this->assertSame( 'if a&lt;b and c>d then I &lt;3 it', get_user_meta( $user, 'bn_bio', true ) );
		$profile = rest_do_request( new \WP_REST_Request( 'GET', "/buddynext/v1/users/{$user}/profile" ) )->get_data();
		$this->assertSame( self::TYPED, $profile['bio'] );
	}

	public function test_codes_do_not_get_past_the_word_list(): void {
		update_option( 'buddynext_banned_words', 'badword' );
		$this->assertWPError( ( new \BuddyNext\Moderation\SafeguardService() )->check_content( 'a &#98;adword here' ) );
		$this->assertTrue( ( new \BuddyNext\Moderation\SafeguardService() )->check_content( 'a good word &lt;3' ) );
	}

	public function test_the_card_keeps_the_rest_of_the_bio(): void {
		$this->assertSame(
			'keeps a&lt;b and c>d whole',
			MemberDirectoryService::bio_beyond_headline( 'Runner. keeps a&lt;b and c>d whole', 'Runner' )
		);
	}
}
