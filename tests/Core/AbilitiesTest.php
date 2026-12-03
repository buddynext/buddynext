<?php
/**
 * The BuddyNext Abilities registry: every registered ability is executable and
 * described, the old permission adverts are gone, and Pro registers through the
 * same registry Free does.
 *
 * @package BuddyNext\Tests\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Core;

use BuddyNext\Abilities\Registry;
use BuddyNext\Core\Abilities;
use BuddyNext\Core\PermissionService;

/**
 * @covers \BuddyNext\Core\Abilities
 * @covers \BuddyNext\Abilities\Registry
 */
class AbilitiesTest extends \WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			$this->markTestSkipped( 'WordPress Abilities API requires WP 6.9+.' );
		}
	}

	/**
	 * Every BuddyNext ability WordPress knows about.
	 *
	 * @return \WP_Ability[]
	 */
	private function buddynext_abilities(): array {
		return array_values(
			array_filter(
				wp_get_abilities(),
				static fn( \WP_Ability $a ): bool => str_starts_with( $a->get_name(), 'buddynext' )
			)
		);
	}

	public function test_every_registered_ability_has_a_real_execute_callback_and_schemas(): void {
		$abilities = $this->buddynext_abilities();
		$this->assertNotEmpty( $abilities, 'BuddyNext registers at least one ability.' );

		$prop = new \ReflectionProperty( \WP_Ability::class, 'execute_callback' );

		foreach ( $abilities as $ability ) {
			$name     = $ability->get_name();
			$callback = $prop->getValue( $ability );
			$this->assertFalse(
				is_array( $callback ) && isset( $callback[1] ) && 'noop' === $callback[1],
				"$name must not execute a no-op."
			);
			$this->assertSame( 'object', $ability->get_input_schema()['type'] ?? null, "$name has an input schema." );
			$this->assertSame( 'object', $ability->get_output_schema()['type'] ?? null, "$name has an output schema." );
			$this->assertStringStartsWith( 'buddynext-', $ability->get_category(), "$name sits in a domain category." );
			$this->assertTrue( (bool) $ability->get_meta_item( 'show_in_rest' ), "$name is visible over REST." );
			$annotations = (array) $ability->get_meta_item( 'annotations', array() );
			$this->assertIsBool( $annotations['readonly'] ?? null, "$name says honestly whether it is read-only." );
			$this->assertIsBool( $annotations['destructive'] ?? null, "$name says honestly whether it is destructive." );
		}
	}

	public function test_permission_slugs_stay_permission_keys_and_are_not_abilities(): void {
		// A key is an ability only where one executable ability does exactly that job
		// (buddynext-feed/create-post), so the id is kept 1:1; no key is a bare advert.
		$executable = ( new Abilities() )->registry()->abilities();
		foreach ( PermissionService::owner_facing_abilities() as $slug ) {
			if ( wp_has_ability( $slug ) ) {
				$this->assertArrayHasKey( $slug, $executable, "Permission key '$slug' is an ability only as a real, REST-backed one." );
			}
		}
		$this->assertFalse( wp_has_ability( 'buddynext-moderation/review-queue' ), 'A permission with no executable job stays a permission key only.' );
	}

	public function test_domain_category_is_registered(): void {
		$this->assertTrue( wp_has_ability_category( 'buddynext-members' ) );
		$this->assertFalse( wp_has_ability_category( 'buddynext' ), 'The single catch-all category is retired.' );
	}

	public function test_an_extension_registers_through_the_same_registry(): void {
		$seen = null;
		$hook = static function ( Registry $registry ) use ( &$seen ): void {
			$registry->add_category( 'buddynext-qa', 'QA', 'QA abilities.' );
			$registry->add(
				'buddynext-qa/echo',
				array(
					'label'         => 'Echo',
					'description'   => 'Echo input.',
					'category'      => 'buddynext-qa',
					'input_schema'  => array( 'type' => 'object' ),
					'output_schema' => array( 'type' => 'object' ),
					'readonly'      => true,
					'rest'          => array( 'GET', '/buddynext/v1/me/profile' ),
				)
			);
			$seen = $registry;
		};
		add_action( 'buddynext_register_abilities', $hook );
		$registry = ( new Abilities() )->registry();
		remove_action( 'buddynext_register_abilities', $hook );

		$this->assertSame( $registry, $seen );
		$this->assertArrayHasKey( 'buddynext-qa', $registry->categories() );
		$this->assertArrayHasKey( 'buddynext-qa/echo', $registry->abilities() );
		$this->assertArrayHasKey( 'buddynext-members/get-profile', $registry->abilities(), 'Free registers through the same hook.' );
	}

	public function test_rest_backed_permission_is_the_routes_own_permission(): void {
		$registry = new Registry();
		$registry->add(
			'buddynext-qa/my-profile',
			array(
				'label'         => 'My profile',
				'description'   => 'Read my profile.',
				'category'      => 'buddynext-members',
				'input_schema'  => array( 'type' => 'object' ),
				'output_schema' => array( 'type' => 'object' ),
				'readonly'      => true,
				'rest'          => array( 'GET', '/buddynext/v1/me/profile' ),
			)
		);
		$args = $registry->abilities()['buddynext-qa/my-profile'];

		wp_set_current_user( 0 );
		$this->assertFalse( ( $args['permission_callback'] )( array() ), 'A guest is refused, as /me/profile refuses a guest.' );

		wp_set_current_user( self::factory()->user->create() );
		$this->assertTrue( ( $args['permission_callback'] )( array() ), 'A member is allowed, as /me/profile allows a member.' );
	}

	public function test_a_matcher_that_throws_refuses_instead_of_fataling(): void {
		$registry = new Registry();
		$registry->add(
			'buddynext-qa/my-profile',
			array(
				'label'         => 'My profile',
				'description'   => 'Read my profile.',
				'category'      => 'buddynext-members',
				'input_schema'  => array( 'type' => 'object' ),
				'output_schema' => array( 'type' => 'object' ),
				'readonly'      => true,
				'rest'          => array( 'GET', '/buddynext/v1/me/profile' ),
			)
		);
		$args = $registry->abilities()['buddynext-qa/my-profile'];

		global $wp_rest_server;
		$saved          = $wp_rest_server;
		$wp_rest_server = new class() extends \WP_REST_Server {
			protected function match_request_to_handler( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Signature of the parent.
				throw new \RuntimeException( 'core changed' );
			}
		};
		wp_set_current_user( self::factory()->user->create() );
		try {
			$this->assertFalse( ( $args['permission_callback'] )( array() ), 'A throwing matcher refuses.' );
		} finally {
			$wp_rest_server = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring the test's server.
		}
	}

	public function test_the_old_filter_is_deprecated(): void {
		$this->setExpectedDeprecated( 'buddynext_abilities' );
		add_filter( 'buddynext_abilities', '__return_empty_array' );
		( new Abilities() )->registry();
		remove_filter( 'buddynext_abilities', '__return_empty_array' );
	}
}
