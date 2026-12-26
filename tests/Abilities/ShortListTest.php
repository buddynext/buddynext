<?php
/**
 * A list ability gives a short answer and says where the rest is.
 *
 * @package BuddyNext\Tests
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Abilities;

use BuddyNext\Abilities\Registry;

/**
 * Covers Registry's list step.
 */
final class ShortListTest extends AbilityParityTestCase {

	public function test_a_list_is_short_and_links_to_the_rest(): void {
		$admin = $this->admin();
		for ( $i = 1; $i <= 12; $i++ ) {
			$this->rest( $admin, 'POST', '/buddynext/v1/spaces', array( 'name' => "Harbour $i" ) );
		}

		$list = $this->run_ability( $admin, 'buddynext-spaces/list-spaces', array( 'search' => 'Harbour & co' ) );
		$this->assertStringContainsString( 's=Harbour%20%26%20co', $list['more_url'], 'The link carries the search.' );

		$list = $this->run_ability( $admin, 'buddynext-spaces/list-spaces', array( 'search' => 'Harbour' ) );
		$this->assertCount( 10, $list['items'] );
		$this->assertSame( 12, $list['total'] );
		$this->assertTrue( $list['has_more'] );
		$this->assertStringContainsString( 'page=buddynext-spaces', $list['more_url'] );
		$row = $list['items'][0];
		$this->assertArrayNotHasKey( 'can_manage', $row, 'A field the schema does not name is left out.' );
		$this->assertNotSame( '', $row['url'] );

		$rest = $this->run_ability( $admin, 'buddynext-spaces/list-spaces', array( 'search' => 'Harbour', 'page' => 2 ) );
		$this->assertCount( 2, $rest['items'] );
		$this->assertFalse( $rest['has_more'] );
		$this->assertCount( 12, $this->run_ability( $admin, 'buddynext-spaces/list-spaces', array( 'search' => 'Harbour', 'per_page' => 50 ) )['items'] );
	}

	public function test_a_cursor_list_can_be_read_to_its_end(): void {
		$admin = $this->admin();
		$space = (int) $this->rest( $admin, 'POST', '/buddynext/v1/spaces', array( 'name' => 'Rowers' ) )->get_data()['id'];
		for ( $i = 1; $i <= 11; $i++ ) {
			$this->rest( $this->member( "Rower $i" ), 'POST', "/buddynext/v1/spaces/$space/join" );
		}
		$first = $this->run_ability( $admin, 'buddynext-spaces/list-space-members', array( 'id' => $space ) );
		$this->assertCount( 10, $first['items'] );
		$this->assertTrue( $first['has_more'] );
		$last = $this->run_ability( $admin, 'buddynext-spaces/list-space-members', array( 'id' => $space, 'cursor' => $first['next_cursor'] ) );
		$this->assertCount( 2, $last['items'] );
		$this->assertFalse( $last['has_more'] );
		$this->assertCount( 12, array_unique( array_column( array_merge( $first['items'], $last['items'] ), 'user_id' ) ) );
	}

	public function test_member_search_names_the_member(): void {
		$member = $this->member( 'Findable Fern' );
		$found  = $this->run_ability( $this->admin(), 'buddynext-members/search-members', array( 'search' => 'Findable Fern' ) )['items'][0];
		$this->assertSame( array( $member, 'Findable Fern' ), array( $found['id'], $found['display_name'] ) );
		$this->assertNotSame( '', $found['url'] );
	}

	public function test_every_list_with_pages_starts_at_ten(): void {
		$registry = new Registry();
		do_action( 'buddynext_register_abilities', $registry );
		$lists = 0;
		foreach ( $registry->abilities() as $name => $ability ) {
			$in   = $ability['input_schema']['properties'] ?? array();
			$size = $in['per_page'] ?? $in['limit'] ?? null;
			if ( null === $size || ! $ability['meta']['annotations']['readonly'] ) {
				continue;
			}
			++$lists;
			$this->assertSame( 10, $size['default'], $name );
			$this->assertLessThanOrEqual( 100, $size['maximum'], $name );
		}
		$this->assertGreaterThan( 15, $lists );
	}
}
