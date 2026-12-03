<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing -- concise, self-describing test methods.
/**
 * A member's own link preview title and description meet the same word lists as the post body.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Core\Installer;
use BuddyNext\Feed\PostService;
use BuddyNext\Spaces\SpaceService;

class LinkPreviewBannedWordsTest extends \WP_UnitTestCase {

	private int $owner;
	private int $listed;
	private int $other;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->owner = self::factory()->user->create();
		$spaces      = new SpaceService();
		foreach ( array( 'listed', 'other' ) as $prop ) {
			$this->{$prop} = (int) $spaces->create( $this->owner, array( 'name' => "Preview $prop", 'slug' => "preview-$prop-" . wp_rand( 1000, 99999 ), 'type' => 'open' ) );
		}
		update_space_meta( $this->listed, 'banned_words', 'zzspaceword' );
		update_option( 'buddynext_banned_words', 'zzsiteword' );
		add_filter( 'buddynext_rate_limit_exempt', '__return_true' );
	}

	public function tear_down(): void {
		delete_option( 'buddynext_banned_words' );
		remove_filter( 'buddynext_rate_limit_exempt', '__return_true' );
		parent::tear_down();
	}

	private function post( int $space_id, string $title, string $description ) {
		return ( new PostService() )->create(
			$this->owner,
			array(
				'type'      => 'link',
				'content'   => 'Worth a read ' . wp_rand(),
				'privacy'   => 'public',
				'space_id'  => $space_id,
				'link_url'  => 'https://example.com/a-' . wp_rand(),
				'link_meta' => array( 'title' => $title, 'description' => $description ),
			)
		);
	}

	public function test_the_site_list_refuses_a_banned_preview_title_or_description(): void {
		foreach ( array( array( 'a zzsiteword title', 'fine' ), array( 'fine', 'a zzsiteword description' ) ) as $preview ) {
			$result = $this->post( 0, $preview[0], $preview[1] );
			$this->assertWPError( $result, 'A banned word in the preview published.' );
			$this->assertStringNotContainsString( 'zzsiteword', $result->get_error_message(), 'The refusal named the word.' );
		}
	}

	public function test_the_space_list_refuses_a_preview_in_that_space_only(): void {
		$this->assertWPError( $this->post( $this->listed, 'fine', 'a zzspaceword description' ), 'The Space list missed the preview.' );
		$this->assertIsInt( $this->post( $this->other, 'fine', 'a zzspaceword description' ), 'Another Space inherited the list.' );
		$this->assertIsInt( $this->post( 0, 'a zzspaceword title', 'fine' ), 'The site feed inherited a Space list.' );
	}

	public function test_a_clean_preview_still_publishes_with_its_title(): void {
		$id = $this->post( $this->listed, 'A clean title', 'A clean description' );
		$this->assertIsInt( $id );
		$this->assertSame( 'A clean title', ( new PostService() )->get( $id )['link_meta']['title'] ?? '' );
	}
}
