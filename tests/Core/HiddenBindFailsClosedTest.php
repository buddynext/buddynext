<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing -- concise, self-describing test methods.
/**
 * A panel the server renders hidden stays hidden when its store is missing.
 *
 * The Interactivity API reads an unknown getter as undefined and a bind to
 * undefined removes the attribute, so `hidden data-wp-bind--hidden="state.isNotPoll"`
 * opens the panel whenever the store module fails to load or is stale (a
 * member was left with the poll panel open and every error button showing).
 * Bound as `!state.isPoll`, undefined negates to true and the panel stays shut.
 * Directives honour one leading '!' only, so `!!` is refused too.
 *
 * @package BuddyNext\Tests\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Core;

/**
 * @coversNothing
 */
class HiddenBindFailsClosedTest extends \WP_UnitTestCase {

	/**
	 * Every hidden bind in the plugin's PHP, with whether the server renders the
	 * element hidden.
	 *
	 * @param string $root Plugin root.
	 * @return array<int, array{where: string, bind: string, server_hidden: bool}>
	 */
	public static function hidden_binds( string $root ): array {
		$out = array();
		foreach ( array( 'templates', 'includes', 'blocks' ) as $dir ) {
			if ( ! is_dir( $root . $dir ) ) {
				continue;
			}
			$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . $dir, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $files as $file ) {
				$path = (string) $file;
				if ( '.php' !== substr( $path, -4 ) ) {
					continue;
				}
				$src = (string) file_get_contents( $path );
				if ( false === strpos( $src, 'data-wp-bind--hidden' ) ) {
					continue;
				}
				preg_match_all( '/<[a-z][a-z0-9-]*\b(?:[^<>]|<\?php.*?\?>)*>/si', $src, $tags, PREG_OFFSET_CAPTURE );
				foreach ( $tags[0] as $tag ) {
					if ( ! preg_match( '/data-wp-bind--hidden="([^"]*)"/', $tag[0], $bind ) ) {
						continue;
					}
					$plain = (string) preg_replace( '/<\?php.*?\?>/s', ' ', $tag[0] );
					$out[] = array(
						'where'         => substr( $path, strlen( $root ) ) . ':' . ( substr_count( substr( $src, 0, $tag[1] ), "\n" ) + 1 ),
						'bind'          => $bind[1],
						'server_hidden' => 1 === preg_match( '/\shidden(?=[\s>\/])/', $plain ),
					);
				}
			}
		}
		return $out;
	}

	/**
	 * Every getter or state key the plugin's stores define.
	 *
	 * @param string $root Plugin root.
	 * @return array<string, true>
	 */
	public static function store_keys( string $root ): array {
		$keys  = array();
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . 'assets/js', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( '.js' !== substr( (string) $file, -3 ) ) {
				continue;
			}
			preg_match_all( '/(?:\bget\s+([A-Za-z_]\w*)\s*\(|^\s*([A-Za-z_]\w*)\s*:)/m', (string) file_get_contents( (string) $file ), $m );
			foreach ( array_filter( array_merge( $m[1], $m[2] ) ) as $key ) {
				$keys[ $key ] = true;
			}
		}
		return $keys;
	}

	public function test_server_hidden_elements_bind_hidden_to_one_negated_getter(): void {
		$root  = BUDDYNEXT_DIR;
		$binds = self::hidden_binds( $root );
		$keys  = self::store_keys( $root );
		$this->assertNotEmpty( $binds );

		$open = array();
		foreach ( $binds as $b ) {
			if ( 0 === strpos( $b['bind'], '!!' ) ) {
				$open[] = $b['where'] . ' ' . $b['bind'] . ' (double negation is always true)';
			} elseif ( $b['server_hidden'] && '!' !== ( $b['bind'][0] ?? '' ) ) {
				$open[] = $b['where'] . ' ' . $b['bind'] . ' (opens when the store is missing)';
			}
			if ( preg_match( '/^!?state\.(\w+)$/', $b['bind'], $g ) && ! isset( $keys[ $g[1] ] ) ) {
				$open[] = $b['where'] . ' ' . $b['bind'] . ' (no such getter)';
			}
		}
		$this->assertSame( array(), $open );
	}
}
