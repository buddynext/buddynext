<?php
/**
 * Going private narrows every library item, held ones included.
 *
 * @package BuddyNext\Tests\Bridges
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Bridges;

use BuddyNext\Bridges\WPMediaVerseBridge;

/**
 * The library pass of a member's switch to a private account.
 *
 * @covers \BuddyNext\Bridges\WPMediaVerseBridge::resync_author_media
 */
class NarrowAuthorLibraryTest extends \WP_UnitTestCase {

	/**
	 * Swap callback for the media repository.
	 *
	 * @var callable|null
	 */
	private $swap = null;

	/**
	 * Remove the swap.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		remove_filter( 'buddynext_media_service', $this->swap, 10 );
		parent::tear_down();
	}

	/**
	 * A photo MediaVerse still holds for review (draft + pending) is narrowed with the published one.
	 *
	 * Left public, it opened to everyone the moment a moderator approved it, on an account that had gone private.
	 *
	 * @return void
	 */
	public function test_held_item_is_narrowed_to_followers(): void {
		$author = self::factory()->user->create();
		update_user_meta( $author, \BuddyNext\SocialGraph\FollowService::PRIVATE_META, 1 );

		$repo = new class( $author ) {
			/**
			 * Rows stored the way MediaVerse stores them.
			 *
			 * @var array<int, array<string, mixed>>
			 */
			public $rows;

			/**
			 * Seed one published and one held item.
			 *
			 * @param int $author Author id.
			 */
			public function __construct( int $author ) {
				$this->rows = array(
					1 => array( 'media_id' => 1, 'post_author' => $author, 'status' => 'publish', 'moderation_status' => 'approved', 'privacy' => 'public' ),
					2 => array( 'media_id' => 2, 'post_author' => $author, 'status' => 'draft', 'moderation_status' => 'pending', 'privacy' => 'public' ),
				);
			}

			/**
			 * MediaVerse's query(): `status` defaults to publish, '' lists every status.
			 *
			 * @param array $args Query args.
			 * @return array
			 */
			public function query( array $args ): array {
				$status = array_key_exists( 'status', $args ) ? (string) $args['status'] : 'publish';
				$after  = (int) ( $args['id_after'] ?? 0 );
				return array_values(
					array_filter(
						$this->rows,
						static fn( array $r ): bool => $r['media_id'] > $after && ( '' === $status || $status === $r['status'] )
					)
				);
			}

			/**
			 * Read a field.
			 *
			 * @param int    $id  Media id.
			 * @param string $key Field.
			 * @return mixed
			 */
			public function get( int $id, string $key ) {
				return $this->rows[ $id ][ $key ] ?? '';
			}

			/**
			 * Write a field.
			 *
			 * @param int    $id    Media id.
			 * @param string $key   Field.
			 * @param mixed  $value Value.
			 * @return void
			 */
			public function set( int $id, string $key, $value ): void {
				$this->rows[ $id ][ $key ] = $value;
			}

			/**
			 * Write several fields.
			 *
			 * @param int   $id     Media id.
			 * @param array $fields Field => value.
			 * @return void
			 */
			public function set_many( int $id, array $fields ): void {
				foreach ( $fields as $key => $value ) {
					$this->set( $id, (string) $key, $value );
				}
			}
		};
		// The fake repository is the one store: no privacy writer, so a loaded MediaVerse cannot write elsewhere.
		$this->swap = static function ( $resolved, $key ) use ( $repo ) {
			if ( 'privacy' === $key ) {
				return null;
			}
			return 'media_repository' === $key ? $repo : $resolved;
		};
		add_filter( 'buddynext_media_service', $this->swap, 10, 2 );

		$bridge = ( new \ReflectionClass( WPMediaVerseBridge::class ) )->newInstanceWithoutConstructor();
		$narrow = new \ReflectionMethod( WPMediaVerseBridge::class, 'narrow_author_library' );
		$narrow->invoke( $bridge, $author, 1 );

		$this->assertSame( 'followers', $repo->rows[2]['privacy'], 'the held item is narrowed too' );

		$narrow->invoke( $bridge, $author, 0 );
		$this->assertSame( 'followers', $repo->rows[1]['privacy'] );
	}
}
