<?php
/**
 * The grouped search the app and the cmd+K overlay read: order and row lines.
 *
 * @package BuddyNext\Tests\Search
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Search;

use BuddyNext\Core\Installer;
use BuddyNext\Search\SearchService;

/**
 * @covers \BuddyNext\Search\SearchService::grouped_search
 */
class GroupedSearchShapeTest extends \WP_UnitTestCase {

	/**
	 * Index one match of each core type, the post first so index order alone would lead with it.
	 *
	 * @return array{author:int, types:array<int,array<string,mixed>>} The post author and the grouped search answer.
	 */
	private function search(): array {
		Installer::run();
		$service = new SearchService();
		$author  = self::factory()->user->create( array( 'display_name' => 'Quillon Author' ) );
		$member  = self::factory()->user->create( array( 'display_name' => 'Quillon Member' ) );
		wp_set_current_user( $author );

		$service->index( 'post', 9101, '', 'Quillon notes from the weekend workshop', $author );
		$service->index( 'space', 9102, 'Quillon Club', 'A space about quillon', $author );
		$service->index( 'user', $member, '', 'Quillon Member', $member );
		wp_cache_delete( 'search_object_types', 'buddynext_search' );

		return array(
			'author' => $author,
			'types'  => $service->grouped_search( 'quillon', $author )['types'],
		);
	}

	/**
	 * People, spaces and posts lead, whatever order the index lists its types in.
	 *
	 * @return void
	 */
	public function test_people_spaces_posts_lead(): void {
		$types = array_column( $this->search()['types'], 'type' );

		$this->assertSame( array( 'user', 'space', 'post' ), array_values( array_intersect( $types, array( 'user', 'space', 'post' ) ) ) );
		$this->assertSame( 'user', $types[0] );
	}

	/**
	 * A post's title is its opening words, so its second line names the author instead of repeating them.
	 *
	 * @return void
	 */
	public function test_a_post_row_names_its_author_not_its_words_twice(): void {
		$found = $this->search();
		$posts = array_values( array_filter( $found['types'], static fn( array $g ): bool => 'post' === $g['type'] ) );
		$this->assertNotEmpty( $posts, 'The post group is the fixture.' );
		$row = $posts[0]['results'][0];

		$this->assertStringStartsWith( 'Quillon notes', $row['title'] );
		$this->assertSame( 'Quillon Author', $row['author_name'] );
		$this->assertSame( 'Quillon Author', $row['subtitle'] );
	}

	/**
	 * A member row carries the member's avatar, so the app and the overlay show a face, not initials.
	 *
	 * @return void
	 */
	public function test_a_member_row_carries_its_avatar(): void {
		$found  = $this->search();
		$people = array_values( array_filter( $found['types'], static fn( array $g ): bool => 'user' === $g['type'] ) );
		$this->assertNotEmpty( $people, 'The member group is the fixture.' );
		$row = $people[0]['results'][0];

		$this->assertArrayHasKey( 'avatar_url', $row );
		$this->assertSame( (string) get_avatar_url( (int) $row['object_id'], array( 'size' => 96 ) ), $row['avatar_url'] );
		$this->assertNotSame( '', $row['avatar_url'] );
	}
}
