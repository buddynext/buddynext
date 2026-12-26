<?php
/**
 * Prints text in our blocks and shortcodes exactly as it was typed.
 *
 * @package BuddyNext\Blocks
 * @since   1.3.5
 */

declare( strict_types=1 );

namespace BuddyNext\Blocks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps "[" in our blocks as a plain character.
 *
 * WordPress prints blocks at the_content priority 9 and reads shortcodes in the
 * finished page at 11. What our blocks print is final, so "[" becomes "&#x5B;"
 * there, which browsers show and read back as "[" (WordPress itself turns
 * "&#91;" back into "[" after each shortcode pass). The page's own shortcodes
 * are outside our blocks and work as before.
 *
 * The blocks are only marked first: WordPress fills in Interactivity API data
 * after the render_block filters, so an earlier replacement would be undone.
 * Shortcode output has no such step and is replaced at once: a page builder
 * runs shortcodes before WordPress reads the whole page again.
 *
 * @since 1.3.5
 */
final class BlockOutput {

	private const PREFIXES = array( 'buddynext/' );
	private const TAG      = 'buddynext_'; // Every BuddyNext shortcode, Free and Pro.
	private const FILTERS  = array( 'the_content', 'widget_block_content' );

	/**
	 * Name of the marks, random per request so typed text can never match it.
	 *
	 * @var string
	 */
	private static string $mark = '';

	/**
	 * Hook the block and content filters.
	 *
	 * @since 1.3.5
	 * @return void
	 */
	public static function boot(): void {
		self::$mark = bin2hex( random_bytes( 16 ) );
		add_filter( 'render_block', array( self::class, 'mark' ), PHP_INT_MAX, 2 );
		add_filter( 'do_shortcode_tag', array( self::class, 'shortcode' ), PHP_INT_MAX, 2 );
		// Late, so it runs after every filter that adds a block at priority 10.
		add_action( 'wp_loaded', array( self::class, 'hook_content' ), PHP_INT_MAX );
	}

	/**
	 * Clean the content before shortcodes run, and again after: a block printed
	 * by a shortcode is marked too.
	 *
	 * @since 1.3.5
	 * @return void
	 */
	public static function hook_content(): void {
		foreach ( self::FILTERS as $filter ) {
			add_filter( $filter, array( self::class, 'clean' ), 10 );
			add_filter( $filter, array( self::class, 'clean' ), 12 );
		}
	}

	/**
	 * Mark where one of our blocks starts and ends.
	 *
	 * @since 1.3.5
	 *
	 * @param mixed $html  Block HTML.
	 * @param mixed $block Parsed block.
	 * @return mixed
	 */
	public static function mark( $html, $block ) {
		if ( ! is_string( $html ) || ! array_filter( self::FILTERS, 'doing_filter' ) ) {
			return $html;
		}
		$name = (string) ( $block['blockName'] ?? '' );
		foreach ( self::PREFIXES as $prefix ) {
			if ( str_starts_with( $name, $prefix ) ) {
				return '<!--' . self::$mark . '-->' . $html . '<!--/' . self::$mark . '-->';
			}
		}
		return $html;
	}

	/**
	 * Replace "[" in what one of our shortcodes prints.
	 *
	 * @since 1.3.5
	 *
	 * @param mixed $html Shortcode output.
	 * @param mixed $tag  Shortcode name.
	 * @return mixed
	 */
	public static function shortcode( $html, $tag ) {
		if ( ! is_string( $html ) || ! str_starts_with( (string) $tag, self::TAG ) ) {
			return $html;
		}
		// A block theme's template reads blocks after shortcodes, so a typed block comment stays text too.
		$html = preg_replace( '#(<!--\s*/?\s*wp):#i', '$1&#58;', $html ) ?? esc_html( wp_strip_all_tags( $html ) );
		$open = '<!--' . self::$mark . '-->';
		return str_contains( $html, '[' ) || str_contains( $html, '&#91;' ) ? self::clean( $open . $html . '<!--/' . self::$mark . '-->' ) : $html;
	}

	/**
	 * Replace "[" between the marks and remove the marks.
	 *
	 * Scripts and styles stay as they are: "[" is code there. Never print typed
	 * text inside a script or style in a block.
	 *
	 * @since 1.3.5
	 *
	 * @param mixed $content Page or widget content.
	 * @return mixed
	 */
	public static function clean( $content ) {
		if ( ! is_string( $content ) || ! str_contains( $content, self::$mark ) ) {
			return $content;
		}
		$open  = '<!--' . self::$mark . '-->';
		$close = '<!--/' . self::$mark . '-->';
		$depth = 0;
		$out   = '';
		$parts = preg_split( '#(<!--/?' . self::$mark . '-->|<(?:script|style)\b.*?</(?:script|style)>)#is', $content, -1, PREG_SPLIT_DELIM_CAPTURE );
		foreach ( false === $parts ? array( $open, str_replace( array( $open, $close ), '', $content ) ) : $parts as $part ) {
			if ( $open === $part ) {
				++$depth;
			} elseif ( $close === $part ) {
				--$depth;
			} else {
				$out .= $depth > 0 && ! preg_match( '#^<(?:script|style)\b#i', $part ) ? str_replace( array( '[', '&#91;' ), '&#x5B;', $part ) : $part;
			}
		}
		return $out;
	}
}
