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

	/** Abilities that remove nothing and still need confirm: true. */
	private const ASKS_BEFORE_REACHING_OUT = array(
		'buddynext-members/send-password-reset',
		'buddynext-members/send-invites',
		'buddynext-members/resend-invite',
		'buddynext/send-test-email',
		'buddynext-spaces/run-auto-join',
		'buddynext-moderation/warn-member',
		'buddynext/create-webhook',
		'buddynext/update-webhook',
	);

	/**
	 * What each ability says it does: R read-only, D removes or overwrites,
	 * I repeating changes nothing more, O reaches beyond the site (email, payment).
	 */
	private const LABELS = array(
		'buddynext/get-settings' => 'R-I-',
		'buddynext/update-settings' => '--I-',
		'buddynext/get-setup-state' => 'R-I-',
		'buddynext/run-setup' => '--I-',
		'buddynext/describe' => 'R-I-',
		'buddynext/get-demo-state' => 'R-I-',
		'buddynext/seed-demo' => '----',
		'buddynext/remove-demo' => '-DI-',
		'buddynext-spaces/create-space' => '----',
		'buddynext-spaces/update-space-settings' => '--I-',
		'buddynext-spaces/get-invite-link' => 'R-I-',
		'buddynext-spaces/create-invite-link' => '-D--',
		'buddynext-spaces/delete-invite-link' => '-DI-',
		'buddynext-spaces/update-space' => '--I-',
		'buddynext-spaces/delete-space' => '-DI-',
		'buddynext-spaces/archive-space' => '--I-',
		'buddynext-spaces/unarchive-space' => '--I-',
		'buddynext-spaces/transfer-space' => '-D--',
		'buddynext-spaces/list-featured-spaces' => 'R-I-',
		'buddynext-spaces/set-featured-spaces' => '--I-',
		'buddynext-spaces/get-auto-join-progress' => 'R-I-',
		'buddynext-spaces/run-auto-join' => '--I-',
		'buddynext-spaces/list-space-categories' => 'R-I-',
		'buddynext-spaces/create-space-category' => '----',
		'buddynext-spaces/update-space-category' => '--I-',
		'buddynext-spaces/delete-space-category' => '-DI-',
		'buddynext-members/list-profile-fields' => 'R-I-',
		'buddynext-members/create-profile-field' => '----',
		'buddynext-members/update-profile-field' => '--I-',
		'buddynext-members/delete-profile-field' => '-DI-',
		'buddynext-members/move-profile-field' => '----',
		'buddynext-members/create-profile-group' => '----',
		'buddynext-members/update-profile-group' => '--I-',
		'buddynext-members/delete-profile-group' => '-DI-',
		'buddynext-members/move-profile-group' => '----',
		'buddynext-members/list-member-types' => 'R-I-',
		'buddynext-members/create-member-type' => '----',
		'buddynext-members/update-member-type' => '--I-',
		'buddynext-members/delete-member-type' => '-DI-',
		'buddynext-members/set-member-type' => '--I-',
		'buddynext-members/clear-member-type' => '-DI-',
		'buddynext-members/approve-member' => '--IO',
		'buddynext-members/set-community-role' => '-DI-',
		'buddynext-members/list-pending-members' => 'R-I-',
		'buddynext-members/verify-member' => '--I-',
		'buddynext-members/send-password-reset' => '---O',
		'buddynext-members/update-member-profile' => '-DI-',
		'buddynext-members/update-member-account' => '-DIO',
		'buddynext-members/export-members' => 'R-I-',
		'buddynext-members/list-invites' => 'R-I-',
		'buddynext-members/send-invites' => '---O',
		'buddynext-members/resend-invite' => '---O',
		'buddynext-members/revoke-invite' => '-DI-',
		'buddynext/run-tool' => '--IO',
		'buddynext/get-navigation' => 'R-I-',
		'buddynext/update-navigation' => '-DI-',
		'buddynext/send-test-email' => '---O',
		'buddynext-moderation/list-pending-posts' => 'R-I-',
		'buddynext-moderation/approve-post' => '--I-',
		'buddynext-moderation/reject-post' => '-DI-',
		'buddynext-moderation/set-content-warning' => '--I-',
		'buddynext-moderation/get-moderation-log' => 'R-I-',
		'buddynext-moderation/list-suspension-reasons' => 'R-I-',
		'buddynext-moderation/escalate-report' => '--I-',
		'buddynext-moderation/resolve-report' => '--I-',
		'buddynext-moderation/list-strikes' => 'R-I-',
		'buddynext-moderation/issue-strike' => '-D-O',
		'buddynext-moderation/reverse-strike' => '--I-',
		'buddynext-moderation/warn-member' => '---O',
		'buddynext-moderation/list-warnings' => 'R-I-',
		'buddynext-moderation/get-shadow-ban' => 'R-I-',
		'buddynext-moderation/shadow-ban-member' => '-DI-',
		'buddynext-moderation/lift-shadow-ban' => '--I-',
		'buddynext/list-webhooks' => 'R-I-',
		'buddynext/create-webhook' => '---O',
		'buddynext/update-webhook' => '--IO',
		'buddynext/delete-webhook' => '-DI-',
		'buddynext/test-webhook' => '--IO',
		'buddynext/read-webhook-log' => 'R-I-',
		'buddynext-feed/get-home-feed'                        => 'R-I-',
		'buddynext-feed/create-post'                          => '----',
		'buddynext-feed/update-post'                          => '-DI-',
		'buddynext-feed/delete-post'                          => '-DI-',
		'buddynext-feed/list-comments'                        => 'R-I-',
		'buddynext-feed/add-comment'                          => '----',
		'buddynext-feed/delete-comment'                       => '-DI-',
		'buddynext-feed/toggle-reaction'                      => '----',
		'buddynext-feed/bookmark-post'                        => '--I-',
		'buddynext-feed/remove-bookmark'                      => '-DI-',
		'buddynext-feed/list-bookmarks'                       => 'R-I-',
		'buddynext-feed/schedule-post'                        => '----',
		'buddynext-feed/list-scheduled-posts'                 => 'R-I-',
		'buddynext-feed/get-my-draft'                         => 'R-I-',
		'buddynext-feed/announce'                             => '----',
		'buddynext-feed/end-announcement'                     => '-DI-',
		'buddynext-notifications/list-notifications'          => 'R-I-',
		'buddynext-notifications/get-unread-count'            => 'R-I-',
		'buddynext-notifications/mark-notification-read'      => '--I-',
		'buddynext-notifications/mark-all-notifications-read' => '--I-',
		'buddynext-search/search-community'                   => 'R-I-',
		'buddynext-hashtags/list-trending-hashtags'           => 'R-I-',
		'buddynext-hashtags/follow-hashtag'                   => '--I-',
		'buddynext-hashtags/unfollow-hashtag'                 => '-DI-',
		'buddynext-onboarding/get-onboarding-status'          => 'R-I-',
		'buddynext-members/get-profile'                       => 'R-I-',
		'buddynext-members/search-members'                    => 'R-I-',
		'buddynext-members/update-my-profile'                 => '-DI-',
		'buddynext-members/follow-member'                     => '--I-',
		'buddynext-members/unfollow-member'                   => '-DI-',
		'buddynext-members/send-connection-request'           => '---O',
		'buddynext-members/accept-connection-request'         => '--I-',
		'buddynext-members/decline-connection-request'        => '-DI-',
		'buddynext-members/list-my-connections'               => 'R-I-',
		'buddynext-members/block-member'                      => '-DI-',
		'buddynext-members/mute-member'                       => '--I-',
		'buddynext-moderation/list-reports'                   => 'R-I-',
		'buddynext-moderation/dismiss-report'                 => '-DI-',
		'buddynext-moderation/remove-reported-content'        => '-D--',
		'buddynext-moderation/suspend-member'                 => '-D-O',
		'buddynext-moderation/lift-suspension'                => '-DI-',
		'buddynext-moderation/list-appeals'                   => 'R-I-',
		'buddynext-moderation/approve-appeal'                 => '-D-O',
		'buddynext-moderation/deny-appeal'                    => '-D-O',
		'buddynext-community/get-overview'                    => 'R-I-',
		'buddynext-spaces/list-spaces'                        => 'R-I-',
		'buddynext-spaces/list-my-spaces'                     => 'R-I-',
		'buddynext-spaces/get-space'                          => 'R-I-',
		'buddynext-spaces/join-space'                         => '--I-',
		'buddynext-spaces/leave-space'                        => '-DI-',
		'buddynext-spaces/list-space-members'                 => 'R-I-',
		'buddynext-spaces/list-join-requests'                 => 'R-I-',
		'buddynext-spaces/approve-join-request'               => '--I-',
		'buddynext-spaces/decline-join-request'               => '-DI-',
		'buddynext-spaces/ban-member'                         => '-D--',
		'buddynext-spaces/unban-member'                       => '-DI-',
		'buddynext-spaces/change-member-role'                 => '-DI-',
		'buddynext-spaces/invite-to-space'                    => '---O',
	);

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
			$this->assertSame( Registry::CATEGORY, $ability->get_category(), "$name sits in the one category." );
			$this->assertTrue( (bool) $ability->get_meta_item( 'show_in_rest' ), "$name is visible over REST." );
			$this->assertTrue( (bool) $ability->get_meta_item( 'public' ), "$name is offered to AI tools." );
			$this->assertFalse( $ability->get_input_schema()['additionalProperties'] ?? true, "$name refuses unknown input." );
			$this->assertSame( array(), self::vague( $ability->get_output_schema() ), "$name describes every object and list it returns." );
			$labels = (array) $ability->get_meta_item( 'annotations', array() );
			$said   = '';
			foreach ( array( 'R' => 'readonly', 'D' => 'destructive', 'I' => 'idempotent', 'O' => 'open_world' ) as $letter => $key ) {
				$said .= true === $labels[ $key ] ? $letter : '-';
			}
			if ( isset( self::LABELS[ $name ] ) ) {
				$this->assertSame( self::LABELS[ $name ], $said, "$name labels." );
			}
			$asks = str_contains( $said, 'D' ) || in_array( $name, self::ASKS_BEFORE_REACHING_OUT, true );
			$this->assertSame( $asks, in_array( 'confirm', $ability->get_input_schema()['required'] ?? array(), true ), "$name asks for confirm exactly when it removes, overwrites or reaches many people or an outside service." );
		}
	}

	/**
	 * Paths in a schema that say "object" or "list" and nothing more.
	 *
	 * @param array<string, mixed> $schema Schema.
	 * @param string               $path   Path so far.
	 * @return string[]
	 */
	private static function vague( array $schema, string $path = '' ): array {
		$type = (array) ( $schema['type'] ?? array() );
		if ( array( 'object' ) === $type && ! isset( $schema['properties'] ) && ! isset( $schema['additionalProperties'] ) ) {
			return array( $path . ' (object)' );
		}
		if ( array( 'array' ) === $type && ! isset( $schema['items'] ) ) {
			return array( $path . ' (list)' );
		}
		$out = array();
		foreach ( (array) ( $schema['properties'] ?? array() ) as $key => $child ) {
			$out = array_merge( $out, self::vague( (array) $child, "$path.$key" ) );
		}
		return isset( $schema['items'] ) ? array_merge( $out, self::vague( (array) $schema['items'], $path . '[]' ) ) : $out;
	}

	public function test_every_free_ability_is_in_the_labels_table(): void {
		$free = array_filter(
			array_keys( ( new Abilities() )->registry()->abilities() ),
			static fn( string $name ): bool => ! preg_match( '#^buddynext-(email|analytics|membership)/|/(list-rules|toggle-rule|list-labels|assign-label)$#', $name )
		);
		$this->assertSame( array(), array_values( array_diff( $free, array_keys( self::LABELS ) ) ), 'A new ability needs its row here.' );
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

	public function test_one_category_holds_every_ability(): void {
		$this->assertTrue( wp_has_ability_category( Registry::CATEGORY ) );
		$this->assertFalse( wp_has_ability_category( 'buddynext-members' ), 'The per-domain categories are gone.' );
	}

	public function test_an_ability_of_an_older_pro_lands_in_the_one_category(): void {
		$registry = new Registry();
		$registry->add_category( Registry::CATEGORY, 'BuddyNext', 'All.' );
		$registry->add(
			'buddynext-members/old-pro',
			array(
				'label'       => 'Old',
				'description' => 'Named a category that is gone.',
				'category'      => 'buddynext-members',
				'input_schema'  => Registry::input( array() ),
				'output_schema' => Registry::output( array( 'id' => array( 'type' => 'integer' ) ) ),
				'rest'        => array( 'GET', '/buddynext/v1/members' ),
			)
		);
		$this->assertSame( Registry::CATEGORY, $registry->abilities()['buddynext-members/old-pro']['category'] );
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

	/**
	 * Arguments of one ability added to a fresh registry.
	 *
	 * @param array<string, mixed> $def Definition over the defaults.
	 * @return array<string, mixed>
	 */
	private function qa_ability( array $def = array() ): array {
		$registry = new Registry();
		$registry->add(
			'buddynext-qa/one',
			$def + array(
				'label'         => 'One',
				'description'   => 'One.',
				'input_schema'  => Registry::input( array() ),
				'output_schema' => array( 'type' => 'object' ),
				'rest'          => array( 'GET', '/buddynext/v1/me/profile' ),
			)
		);
		return $registry->abilities()['buddynext-qa/one'];
	}

	public function test_only_an_administrator_may_run_an_ability(): void {
		$args = $this->qa_ability( array( 'readonly' => true ) );
		foreach ( array( '' => false, 'subscriber' => false, 'editor' => false, 'administrator' => true ) as $role => $expected ) {
			wp_set_current_user( '' === $role ? 0 : self::factory()->user->create( array( 'role' => $role ) ) );
			$this->assertSame( $expected, ( $args['permission_callback'] )( array() ), "Role '$role'." );
		}
	}

	public function test_a_site_can_keep_an_ability_from_ai_tools(): void {
		$hide = static fn( bool $is_public, string $name ): bool => 'buddynext-qa/one' !== $name && $is_public;
		$this->assertTrue( $this->qa_ability()['meta']['public'] );
		add_filter( 'buddynext_ability_public', $hide, 10, 2 );
		$meta = $this->qa_ability()['meta'];
		remove_filter( 'buddynext_ability_public', $hide );
		$this->assertFalse( $meta['public'] );
		$this->assertTrue( $meta['show_in_rest'], 'It stays in the abilities REST API.' );
	}

	public function test_a_removal_needs_confirm_and_uses_the_right_method(): void {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		( new \BuddyNext\Hashtags\HashtagService() )->register( 'confirm-me' );
		wp_set_current_user( $user );
		$run = static function ( string $method, array $input ): int {
			$request = new \WP_REST_Request( $method, '/wp-abilities/v1/abilities/buddynext-hashtags/unfollow-hashtag/run' );
			$request->set_query_params( array( 'input' => $input ) );
			return rest_do_request( $request )->get_status();
		};
		$this->assertSame( 400, $run( 'DELETE', array( 'slug' => 'confirm-me' ) ), 'No confirm.' );
		$this->assertSame( 400, $run( 'DELETE', array( 'slug' => 'confirm-me', 'confirm' => 'false' ) ), 'Confirm said no.' );
		$this->assertSame( 400, $run( 'DELETE', array( 'slug' => 'confirm-me', 'confirm' => 'true', 'extra' => '1' ) ), 'Unknown input.' );
		$this->assertSame( 405, $run( 'POST', array( 'slug' => 'confirm-me', 'confirm' => 'true' ) ), 'Wrong method.' );
		$this->assertSame( 200, $run( 'DELETE', array( 'slug' => 'confirm-me', 'confirm' => 'true' ) ) );
	}

	public function test_the_old_filter_is_deprecated(): void {
		$this->setExpectedDeprecated( 'buddynext_abilities' );
		add_filter( 'buddynext_abilities', '__return_empty_array' );
		( new Abilities() )->registry();
		remove_filter( 'buddynext_abilities', '__return_empty_array' );
	}
}
