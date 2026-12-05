<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing -- concise, self-describing test methods.
/**
 * A hidden bind agrees with what the server renders.
 *
 * The Interactivity API reads an unknown getter as undefined and a bind to
 * undefined removes the attribute, so `hidden data-wp-bind--hidden="state.isNotPoll"`
 * opens the panel whenever the store module fails to load or is stale (a
 * member was left with the poll panel open and every error button showing).
 * Bound as `!state.isPoll`, undefined negates to true and the panel stays shut.
 * Directives honour one leading '!' only, so `!!` is refused too.
 *
 * An element the server renders hidden (a bare, valued or PHP-printed hidden
 * attribute) binds to one negated getter. Of two neighbours bound to X and !X,
 * one is rendered hidden, or both show until the store loads (as "Saving..."
 * did beside "Maybe later" on the Pro plan step). A spinner or busy indicator
 * with a hidden bind is rendered hidden, or it spins before any upload starts. Getters are checked against the store of the
 * element's own data-wp-interactive namespace, not every store at once.
 *
 * Pro is scanned too when the BUDDYNEXT_PRO_DIR environment variable (or
 * constant) points at the Pro plugin root.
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
	 * Partials rendered from a hook in a class, so no template includes them:
	 * the namespace of the region they print into.
	 */
	private const HOSTED = array(
		'templates/membership/onboarding-plan-step.php' => 'buddynext/onboarding',
	);

	/**
	 * Elements the server hides only sometimes, where failing open is the safer
	 * side: a missing store must not hide the whole member grid or leave the
	 * Follow button without a label.
	 */
	private const FAIL_OPEN = array(
		'templates/parts/member-directory-grid.php state.gridHidden',
		'templates/parts/search-result-section-members.php state.rowFollowPressed',
	);

	/** @var array<string, string> path => source, for every scanned PHP file. */
	private static array $php = array();

	/**
	 * Plugin roots to scan: Free, plus Pro when configured.
	 *
	 * @return string[]
	 */
	public static function roots(): array {
		$roots = array( BUDDYNEXT_DIR );
		$pro   = defined( 'BUDDYNEXT_PRO_DIR' ) ? (string) constant( 'BUDDYNEXT_PRO_DIR' ) : (string) getenv( 'BUDDYNEXT_PRO_DIR' );
		if ( '' !== $pro && is_dir( $pro ) ) {
			$roots[] = trailingslashit( $pro );
		}
		return $roots;
	}

	/**
	 * Files under a root's directories with one extension.
	 *
	 * @param string   $root Plugin root.
	 * @param string[] $dirs Sub directories.
	 * @param string   $ext  Extension with dot.
	 * @return string[]
	 */
	private static function files( string $root, array $dirs, string $ext ): array {
		$out = array();
		foreach ( $dirs as $dir ) {
			if ( ! is_dir( $root . $dir ) ) {
				continue;
			}
			foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . $dir, \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
				$path = (string) $file;
				if ( substr( $path, -strlen( $ext ) ) === $ext && false === strpos( $path, '.min.' ) ) {
					$out[] = $path;
				}
			}
		}
		return $out;
	}

	/**
	 * Every getter or state key, per store namespace.
	 *
	 * @return array<string, array<string, true>>
	 */
	public static function store_keys(): array {
		$keys = array();
		foreach ( self::roots() as $root ) {
			foreach ( self::files( $root, array( 'assets/js' ), '.js' ) as $file ) {
				$src = (string) file_get_contents( $file );
				preg_match_all( '/\bstore\(\s*(?:([\'"])([\w\/-]+)\1|([A-Z_][A-Z0-9_]*))/', $src, $stores, PREG_SET_ORDER );
				if ( empty( $stores ) ) {
					continue;
				}
				preg_match_all( '/(?:\bget\s+([A-Za-z_]\w*)\s*\(|^\s*([A-Za-z_]\w*)\s*:)/m', $src, $m );
				$file_keys = array_fill_keys( array_filter( array_merge( $m[1], $m[2] ) ), true );
				foreach ( $stores as $s ) {
					$ns = $s[2];
					if ( '' === $ns && preg_match( '/\bconst\s+' . $s[3] . '\s*=\s*([\'"])([\w\/-]+)\1/', $src, $c ) ) {
						$ns = $c[2];
					}
					if ( '' !== $ns ) {
						$keys[ $ns ] = ( $keys[ $ns ] ?? array() ) + $file_keys;
					}
				}
			}
		}
		return $keys;
	}

	/**
	 * Namespaces declared in a file before an offset, nearest first. A dynamic
	 * declaration (a PHP variable or constant) resolves to every store namespace
	 * written as a literal in the same file.
	 *
	 * @param string   $src    File source.
	 * @param int      $offset Byte offset.
	 * @param string[] $known  Store namespaces.
	 * @return string[]
	 */
	private static function declared( string $src, int $offset, array $known ): array {
		preg_match_all( '/data-wp-interactive[\'"]?\s*(?:=>?)\s*([\'"])(.*?)\1/s', substr( $src, 0, $offset ), $m );
		$out = array();
		foreach ( array_reverse( $m[2] ) as $value ) {
			if ( preg_match( '/^[\w\/-]+$/', $value ) ) {
				$out[] = $value;
			} elseif ( preg_match( '/"namespace"\s*:\s*"([\w\/-]+)"/', $value, $j ) ) {
				$out[] = $j[1];
			} else {
				foreach ( $known as $ns ) {
					if ( preg_match( '/([\'"])@?' . preg_quote( $ns, '/' ) . '\1/', $src ) ) {
						$out[] = $ns;
					}
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Namespaces in force at an offset: declared in the file, else at every
	 * place another template includes this one.
	 *
	 * @param string   $path   File path.
	 * @param int      $offset Byte offset.
	 * @param string[] $known  Store namespaces.
	 * @param int      $depth  Include depth.
	 * @return string[]
	 */
	private static function namespaces_at( string $path, int $offset, array $known, int $depth = 0 ): array {
		$own = self::declared( self::$php[ $path ], $offset, $known );
		if ( $own || $depth > 4 ) {
			return $own;
		}
		$rel = (string) preg_replace( '#^.*?/templates/#', '', $path );
		foreach ( self::HOSTED as $hosted => $ns ) {
			if ( str_ends_with( $path, $hosted ) ) {
				return array( $ns );
			}
		}
		$needle = '/([\'"])(?:templates\/)?' . preg_quote( substr( $rel, 0, -4 ), '/' ) . '(?:\.php)?\1/';
		$out    = array();
		foreach ( self::$php as $other => $src ) {
			if ( $other !== $path && preg_match_all( $needle, $src, $hits, PREG_OFFSET_CAPTURE ) ) {
				foreach ( $hits[0] as $hit ) {
					$out = array_merge( $out, self::namespaces_at( $other, $hit[1], $known, $depth + 1 ) );
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Every hidden bind in the scanned PHP.
	 *
	 * @return array<int, array{file: string, where: string, bind: string, dynamic: bool, server_hidden: bool, namespaces: string[], in_template: bool, busy: bool}>
	 */
	public static function hidden_binds(): array {
		self::$php = array();
		foreach ( self::roots() as $root ) {
			foreach ( self::files( $root, array( 'templates', 'includes', 'blocks' ), '.php' ) as $path ) {
				self::$php[ $path ] = (string) file_get_contents( $path );
			}
		}
		$known = array_keys( self::store_keys() );
		$out   = array();
		foreach ( self::$php as $path => $src ) {
			if ( false === strpos( $src, 'data-wp-bind--hidden' ) ) {
				continue;
			}
			preg_match_all( '/<[a-z][a-z0-9-]*\b(?:[^<>]|<\?php.*?\?>)*>/si', $src, $tags, PREG_OFFSET_CAPTURE );
			foreach ( $tags[0] as $tag ) {
				if ( ! preg_match( '/data-wp-bind--hidden="((?:[^"<]|<\?php.*?\?>)*)"/s', $tag[0], $bind ) ) {
					continue;
				}
				// PHP blocks in attribute-name position may print the attribute.
				$php_blocks = array();
				$plain      = (string) preg_replace_callback(
					'/<\?php.*?\?>/s',
					static function ( array $p ) use ( &$php_blocks ): string {
						$php_blocks[] = $p[0];
						return ' @php' . ( count( $php_blocks ) - 1 ) . '@ ';
					},
					$tag[0]
				);
				$unquoted = (string) preg_replace( '/=\s*("[^"]*"|\'[^\']*\')/', '=', $plain );
				$hidden   = 1 === preg_match( '/\shidden(?=[\s>\/=])/', $unquoted );
				if ( ! $hidden && preg_match_all( '/@php(\d+)@/', $unquoted, $refs ) ) {
					foreach ( $refs[1] as $i ) {
						$hidden = $hidden || 1 === preg_match( '/[\'"]\s*hidden\b/', $php_blocks[ (int) $i ] );
					}
				}
				$out[] = array(
					'file'          => $path,
					'where'         => substr( $path, strlen( dirname( BUDDYNEXT_DIR ) ) + 1 ) . ':' . ( substr_count( substr( $src, 0, $tag[1] ), "\n" ) + 1 ),
					'bind'          => trim( (string) preg_replace( '/<\?php.*?\?>/s', '', $bind[1] ) ),
					'dynamic'       => false !== strpos( $bind[1], '<?php' ),
					'server_hidden' => $hidden,
					// The tag's own data-wp-interactive counts, so read up to its end.
					'namespaces'    => self::namespaces_at( $path, $tag[1] + strlen( $tag[0] ), $known ),
					// Inside a <template> nothing renders before the store does.
					// A spinner or busy indicator: shown only while work runs, so never before the store does.
					'busy'          => 1 === preg_match( '/\sclass="[^"]*(?:spinner|is-busy|__busy)/i', $plain ),
					'in_template'   => (int) strrpos( substr( $src, 0, $tag[1] ), '<template' ) > (int) strrpos( substr( $src, 0, $tag[1] ), '</template' ),
				);
			}
		}
		return $out;
	}

	public function test_hidden_binds_agree_with_the_server_and_their_own_store(): void {
		$binds = self::hidden_binds();
		$keys  = self::store_keys();
		$this->assertNotEmpty( $binds );

		$wrong = array();
		$prev  = null;
		foreach ( $binds as $b ) {
			$negated = '!' === ( $b['bind'][0] ?? '' );
			if ( 0 === strpos( $b['bind'], '!!' ) ) {
				$wrong[] = $b['where'] . ' ' . $b['bind'] . ' (double negation is always true)';
			} elseif ( $b['server_hidden'] && ! $negated && 1 === preg_match( '/^(?:[\w\/-]+::)?state\./', $b['bind'] )
				&& ! in_array( (string) preg_replace( '#^.*?/(templates/.*):\d+$#', '$1', $b['where'] ) . ' ' . $b['bind'], self::FAIL_OPEN, true ) ) {
				// context.* is read from the markup, so only a state getter can go missing.
				$wrong[] = $b['where'] . ' ' . $b['bind'] . ' (opens when the store is missing)';
			}
			// Two neighbours bound to X and !X are never both meant to show: one is
			// rendered hidden, or both show until the store loads.
			if ( $b['busy'] && ! $b['in_template'] && ! $b['server_hidden'] ) {
				$wrong[] = $b['where'] . ' ' . $b['bind'] . ' (a busy indicator that shows until the store loads: render it hidden)';
			}
			if ( null !== $prev && $prev['file'] === $b['file'] && ! $b['in_template'] && ! $prev['server_hidden'] && ! $b['server_hidden']
				&& ( '!' . $prev['bind'] === $b['bind'] || '!' . $b['bind'] === $prev['bind'] ) ) {
				$wrong[] = $b['where'] . ' ' . $b['bind'] . ' (shows beside ' . $prev['bind'] . ' until the store loads: render one hidden)';
			}
			$prev = $b;
			if ( ! preg_match( '/^!?(?:([\w\/-]+)::)?state\.(\w+)$/', $b['bind'], $g ) ) {
				continue;
			}
			$namespaces = '' !== $g[1] ? array( $g[1] ) : $b['namespaces'];
			if ( ! $namespaces ) {
				$wrong[] = $b['where'] . ' ' . $b['bind'] . ' (no data-wp-interactive namespace found)';
				continue;
			}
			$found = false;
			foreach ( $namespaces as $ns ) {
				foreach ( array_keys( $keys[ $ns ] ?? array() ) as $key ) {
					$found = $found || $key === $g[2] || ( $b['dynamic'] && 0 === strpos( (string) $key, $g[2] ) );
				}
			}
			if ( ! $found ) {
				$wrong[] = $b['where'] . ' ' . $b['bind'] . ' (no such getter in ' . implode( ' or ', $namespaces ) . ')';
			}
		}
		$this->assertSame( array(), $wrong );
	}

	/**
	 * The comment preview under a card is the one thing here that is VISIBLE from the server and hidden by the store.
	 *
	 * Visible is the fail-closed side: with a missing or stale store the preview stays, and its links open the post
	 * page. Bound to a getter that exists in the card's own store, never hidden by the server, never negated.
	 */
	public function test_the_comment_preview_is_shown_by_the_server_and_hidden_only_by_a_real_getter(): void {
		$mine = array_values( array_filter( self::hidden_binds(), static fn( array $b ): bool => str_ends_with( $b['file'], 'templates/parts/post-comment-preview.php' ) ) );
		$this->assertCount( 1, $mine, 'The scan sees the preview bind; if it does not, it is not guarding it.' );
		$this->assertSame( 'state.previewHidden', $mine[0]['bind'] );
		$this->assertFalse( $mine[0]['server_hidden'], 'The server never hides the preview.' );
		$this->assertContains( 'buddynext/post-card', $mine[0]['namespaces'] );
		$this->assertArrayHasKey( 'previewHidden', self::store_keys()['buddynext/post-card'] );
	}

	/**
	 * Pro's Help me write tool sits in the post composer, where a customer incident would cost the
	 * most. Its button and panel must be printed hidden, the button revealed only by a store getter
	 * that exists, and the composer must hold the seam that carries the panel.
	 */
	public function test_the_composer_ai_tool_is_rendered_hidden_and_revealed_only_by_its_store(): void {
		$seam = (string) file_get_contents( BUDDYNEXT_DIR . 'templates/partials/composer.php' );
		$this->assertStringContainsString( "do_action( 'buddynext_composer_panels'", $seam );
		$this->assertStringContainsString( "'buddynext_composer_tools'", $seam );

		$pro = '';
		foreach ( self::roots() as $root ) {
			if ( is_file( $root . 'includes/AI/WriteToolRenderer.php' ) ) {
				$pro = $root;
			}
		}
		if ( '' === $pro ) {
			$this->markTestSkipped( 'Pro is not configured (BUDDYNEXT_PRO_DIR).' );
		}
		$src = (string) file_get_contents( $pro . 'includes/AI/WriteToolRenderer.php' );
		$this->assertMatchesRegularExpression( '/bn-ai-write__tool"\s+hidden\b.{0,200}?data-wp-bind--hidden="!state\.ready"/s', $src );
		$this->assertMatchesRegularExpression( '/class="bn-ai-write"\s+hidden/', $src );
		$store = (string) file_get_contents( $pro . 'assets/js/ai-write/store.js' );
		$this->assertStringContainsString( 'get ready()', $store );
		$this->assertStringNotContainsString( 'localStorage', $store, 'No mode is restored from a draft.' );
	}
}
