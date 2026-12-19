<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * A space's category is checked at the one door every save goes through.
 *
 * @package BuddyNext\Tests
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Spaces;

use BuddyNext\Core\Installer;
use BuddyNext\Spaces\SpaceCategoryService;
use BuddyNext\Spaces\SpaceService;
use WP_UnitTestCase;

/**
 * Create and update stored any category id, including one that does not exist,
 * and the pickers disagreed on whether a hidden category could be chosen.
 */
class SpaceCategoryValidationTest extends WP_UnitTestCase {

	private SpaceService $spaces;

	private int $owner;

	public function set_up(): void {
		parent::set_up();
		Installer::install_schema();
		$this->spaces = new SpaceService();
		$this->owner  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		delete_option( 'buddynext_space_default_category' );
	}

	private function category( string $name, bool $show_in_dir = true, string $level = 'both' ): int {
		$made = ( new SpaceCategoryService() )->create(
			array(
				'name'        => $name,
				'show_in_dir' => $show_in_dir,
				'level'       => $level,
			)
		);
		return (int) ( is_array( $made ) ? ( $made['id'] ?? 0 ) : $made );
	}

	private function create_space( array $data ): int|\WP_Error {
		static $n = 0;
		++$n;
		return $this->spaces->create(
			$this->owner,
			$data + array(
				'name' => 'Category check ' . $n,
				'slug' => 'category-check-' . $n . '-' . wp_rand(),
				'type' => 'open',
			)
		);
	}

	private function stored_category( int $space_id ): ?int {
		global $wpdb;
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT category_id FROM {$wpdb->prefix}bn_spaces WHERE id = %d", $space_id ) );
		return null === $value ? null : (int) $value;
	}

	public function test_create_refuses_a_missing_category(): void {
		$result = $this->create_space( array( 'category_id' => 987654 ) );

		$this->assertWPError( $result );
		$this->assertSame( 'buddynext_invalid_category', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] ?? null );
	}

	public function test_create_without_a_category_takes_the_default_unless_it_was_deleted(): void {
		$default = $this->category( 'Default pick' );
		update_option( 'buddynext_space_default_category', $default );
		$id = $this->create_space( array() );
		$this->assertSame( $default, $this->stored_category( (int) $id ) );

		update_option( 'buddynext_space_default_category', 987654 );
		$id = $this->create_space( array() );
		$this->assertIsInt( $id, 'a deleted default category must not block creating a space' );
		$this->assertNull( $this->stored_category( $id ) );
	}

	public function test_update_refuses_a_missing_category_and_keeps_the_old_one(): void {
		$keep = $this->category( 'Keep me' );
		$id   = (int) $this->create_space( array( 'category_id' => $keep ) );

		$result = $this->spaces->update( $id, $this->owner, array( 'category_id' => 987654 ) );

		$this->assertWPError( $result );
		$this->assertSame( $keep, $this->stored_category( $id ) );
	}

	public function test_clearing_the_category_stores_null_not_zero(): void {
		$id = (int) $this->create_space( array( 'category_id' => $this->category( 'Clear me' ) ) );

		$this->spaces->update( $id, $this->owner, array( 'category_id' => 0 ) );

		$this->assertNull( $this->stored_category( $id ) );
	}

	public function test_a_hidden_category_is_pickable_everywhere(): void {
		$hidden = $this->category( 'Staff only', false );

		$this->assertContains( $hidden, array_map( static fn( object $c ): int => $c->id, $this->spaces->category_choices() ) );

		$id = $this->create_space( array( 'category_id' => $hidden ) );
		$this->assertIsInt( $id );
		$this->assertSame( $hidden, $this->stored_category( $id ) );
	}

	/**
	 * GitHub #199: a category limited to one level is refused at the other, at the door.
	 */
	public function test_level_limits_are_enforced_on_create(): void {
		$main_only = $this->category( 'Clubs', true, 'main' );
		$sub_only  = $this->category( 'Events', true, 'sub' );
		$parent    = (int) $this->create_space( array() );

		$this->assertIsInt( $this->create_space( array( 'category_id' => $main_only ) ) );
		$this->assertIsInt( $this->create_space( array( 'category_id' => $sub_only, 'parent_id' => $parent ) ) );

		$wrong_sub = $this->create_space( array( 'category_id' => $main_only, 'parent_id' => $parent ) );
		$this->assertWPError( $wrong_sub );
		$this->assertSame( 'buddynext_category_level', $wrong_sub->get_error_code() );

		$wrong_main = $this->create_space( array( 'category_id' => $sub_only ) );
		$this->assertWPError( $wrong_main );
		$this->assertSame( 400, $wrong_main->get_error_data()['status'] ?? null );
	}

	/**
	 * A space keeps a category the owner later limited to the other level; an
	 * unrelated save must not fail on it.
	 */
	public function test_existing_space_keeps_a_category_later_restricted(): void {
		$cat = $this->category( 'Was both' );
		$id  = (int) $this->create_space( array( 'category_id' => $cat ) );
		( new SpaceCategoryService() )->update( $cat, array( 'level' => 'sub' ) );

		$result = $this->spaces->update(
			$id,
			$this->owner,
			array(
				'name'        => 'Renamed only',
				'category_id' => $cat,
			)
		);

		$this->assertTrue( true === $result, 'a name change must not be refused over an unchanged category' );
		$this->assertSame( $cat, $this->stored_category( $id ) );
	}

	/**
	 * Pickers and directory chips follow the level.
	 */
	public function test_choices_and_chips_follow_the_level(): void {
		$main_only = $this->category( 'Main only', true, 'main' );
		$sub_only  = $this->category( 'Sub only', true, 'sub' );
		$ids       = static fn( array $rows ): array => array_map( static fn( $c ): int => (int) ( is_object( $c ) ? $c->id : $c['id'] ), $rows );

		$for_sub = $ids( $this->spaces->category_choices( true ) );
		$this->assertContains( $sub_only, $for_sub );
		$this->assertNotContains( $main_only, $for_sub );

		$chips = $ids( $this->spaces->directory_categories() );
		$this->assertContains( $main_only, $chips );
		$this->assertNotContains( $sub_only, $chips, 'the directory lists main spaces; a subspace-only chip would show nothing' );
	}

	/**
	 * The app's picker route: ?level returns usable categories, hidden ones included.
	 */
	public function test_rest_level_picker_list(): void {
		$hidden_sub = $this->category( 'Hidden sub', false, 'sub' );
		$main_only  = $this->category( 'Main for REST', true, 'main' );
		wp_set_current_user( self::factory()->user->create() );

		$request = new \WP_REST_Request( 'GET', '/buddynext/v1/space-categories' );
		$request->set_param( 'level', 'sub' );
		$ids = array_map( static fn( array $c ): int => (int) $c['id'], rest_do_request( $request )->get_data() );

		$this->assertContains( $hidden_sub, $ids );
		$this->assertNotContains( $main_only, $ids );

		$public = array_map( static fn( array $c ): int => (int) $c['id'], rest_do_request( new \WP_REST_Request( 'GET', '/buddynext/v1/space-categories' ) )->get_data() );
		$this->assertNotContains( $hidden_sub, $public );
		$this->assertContains( $main_only, $public );
	}

	/**
	 * A plugin reserves a category: it leaves every picker and every member save,
	 * while admins and a space already filed under it keep working.
	 */
	public function test_a_plugin_can_reserve_a_category(): void {
		$reserved = $this->category( 'Paid community' );
		$open     = $this->category( 'Open topic' );
		$member   = self::factory()->user->create();
		add_filter(
			'buddynext_space_category_choices',
			static fn( array $rows ): array => array_filter( $rows, static fn( array $c ): bool => (int) $c['id'] !== $reserved )
		);
		$ids = static fn( array $rows ): array => array_map( static fn( $c ): int => (int) ( is_object( $c ) ? $c->id : $c['id'] ), $rows );

		$picker = $ids( $this->spaces->category_choices( null, $member ) );
		$this->assertNotContains( $reserved, $picker );
		$this->assertContains( $open, $picker );

		wp_set_current_user( $member );
		$request = new \WP_REST_Request( 'GET', '/buddynext/v1/space-categories' );
		$request->set_param( 'level', 'main' );
		$this->assertNotContains( $reserved, $ids( rest_do_request( $request )->get_data() ) );

		$refused = $this->spaces->create(
			$member,
			array(
				'name'        => 'Member in reserved',
				'slug'        => 'member-reserved-' . wp_rand(),
				'type'        => 'open',
				'category_id' => $reserved,
			)
		);
		$this->assertWPError( $refused );
		$this->assertSame( 'buddynext_category_reserved', $refused->get_error_code() );

		update_option( 'buddynext_space_default_category', $reserved );
		$this->assertSame( 0, $this->spaces->default_category_for( $member ) );

		$admin_space = (int) $this->create_space( array( 'category_id' => $reserved ) );
		$this->assertSame( $reserved, $this->stored_category( $admin_space ), 'a site admin is not filtered' );

		// A member's space filed under the category before the plugin reserved it.
		global $wpdb;
		$own = (int) $this->spaces->create( $member, array( 'name' => 'Member own', 'slug' => 'member-own-' . wp_rand(), 'type' => 'open', 'category_id' => $open ) );
		$wpdb->update( $wpdb->prefix . 'bn_spaces', array( 'category_id' => $reserved ), array( 'id' => $own ) );
		wp_cache_delete( "space_{$own}", "buddynext_spaces" );
		$this->assertTrue( true === $this->spaces->update( $own, $member, array( 'name' => 'Kept', 'category_id' => $reserved ) ) );
		$this->assertSame( $reserved, $this->stored_category( $own ) );
		$this->assertContains( $reserved, $ids( $this->spaces->category_choices( null, $member, $reserved ) ) );
	}
}
