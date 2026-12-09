<?php
/**
 * The Profile fields block shows a field's value the way the profile's About tab does.
 *
 * @package BuddyNext\Tests\Blocks
 */

declare(strict_types=1);

namespace BuddyNext\Tests\Blocks;

use BuddyNext\Core\Installer;
use BuddyNext\Profile\ProfileService;

/**
 * Covers templates/blocks/profile-fields.php.
 */
class ProfileFieldsBlockTest extends \WP_UnitTestCase {

	/**
	 * A multi-choice field lists its labels, not "Array"; a single value still prints.
	 *
	 * @return void
	 */
	public function test_multi_value_field_shows_its_labels(): void {
		Installer::run();
		$service = new ProfileService();
		$user_id = self::factory()->user->create();
		$service->create_field(
			array(
				'field_key'  => 'block_languages',
				'label'      => 'Languages',
				'type'       => 'multiselect',
				'options'    => array( 'English', 'Hindi', 'French' ),
				'visibility' => 'public',
				'group_name' => 'general',
				'sort_order' => 1,
			)
		);
		$service->create_field(
			array(
				'field_key'  => 'block_city',
				'label'      => 'City',
				'type'       => 'text',
				'visibility' => 'public',
				'group_name' => 'general',
				'sort_order' => 2,
			)
		);
		$service->save_profile(
			$user_id,
			array(
				'block_languages' => array( 'English', 'Hindi' ),
				'block_city'      => 'Pune',
			)
		);

		ob_start();
		buddynext_get_template( 'blocks/profile-fields.php', array( 'user_id' => $user_id ) );
		$html = (string) ob_get_clean();

		$this->assertStringNotContainsString( 'Array', $html );
		$this->assertStringContainsString( 'English', $html );
		$this->assertStringContainsString( 'Hindi', $html );
		$this->assertStringContainsString( 'Pune', $html );
	}
}
