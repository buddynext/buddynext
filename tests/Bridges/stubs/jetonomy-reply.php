<?php // phpcs:disable WordPress.Files.FileName -- named after the plugin it stands in for, like its sibling stubs.
/**
 * Jetonomy reply model stub that records what the bridge writes.
 *
 * Jetonomy is not loaded in BuddyNext tests and a class can be declared once per
 * process, so tests that need Reply require this one file.
 *
 * @package BuddyNext\Tests\Bridges
 */

declare( strict_types=1 );

namespace Jetonomy\Models;

if ( ! class_exists( Reply::class ) ) {
	/**
	 * In-memory forum replies.
	 */
	class Reply {
		/**
		 * Rows by reply id, as last written.
		 *
		 * @var array<int,array<string,mixed>>
		 */
		public static array $rows = array();

		/**
		 * Store a new reply.
		 *
		 * @param array<string,mixed> $data Reply fields.
		 * @return int New reply id.
		 */
		public static function create( array $data ): int {
			$id                = 9000 + count( self::$rows );
			self::$rows[ $id ] = $data;
			return $id;
		}

		/**
		 * Overwrite fields of a reply.
		 *
		 * @param int                 $id   Reply id.
		 * @param array<string,mixed> $data Changed fields.
		 * @return bool
		 */
		public static function update( int $id, array $data ): bool {
			self::$rows[ $id ] = $data + ( self::$rows[ $id ] ?? array() );
			return true;
		}

		/**
		 * Remove a reply.
		 *
		 * @param int $id Reply id.
		 * @return bool
		 */
		public static function delete( int $id ): bool {
			unset( self::$rows[ $id ] );
			return true;
		}
	}
}
