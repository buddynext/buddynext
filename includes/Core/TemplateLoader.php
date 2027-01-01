<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Template resolution and rendering.
 *
 * Resolves BuddyNext PHP templates in this order:
 *   1. {active-child-theme}/buddynext/{template}.php
 *   2. {parent-theme}/buddynext/{template}.php
 *   3. {plugin}/templates/{template}.php
 *
 * Fires buddynext_before_template / buddynext_after_template hooks
 * so Pro and bridges can inject content around any template.
 *
 * @package BuddyNext\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Core;

/**
 * Locates and renders BuddyNext PHP templates.
 */
class TemplateLoader {

	/**
	 * Absolute path to the plugin's own templates directory (with trailing slash).
	 *
	 * @var string
	 */
	private string $templates_dir;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->templates_dir = BUDDYNEXT_DIR . 'templates/';
	}

	/**
	 * Locate a template file, preferring theme overrides.
	 *
	 * @param string $relative Relative path such as 'feed/home.php'.
	 * @return string|null Absolute path, or null when the template is not found.
	 */
	public function locate( string $relative ): ?string {
		$relative = ltrim( $relative, '/' );

		// 1. Child-theme override.
		$child = get_stylesheet_directory() . '/buddynext/' . $relative;
		if ( file_exists( $child ) ) {
			return $child;
		}

		// 2. Parent-theme override (only distinct when a child theme is active).
		$parent = get_template_directory() . '/buddynext/' . $relative;
		if ( $parent !== $child && file_exists( $parent ) ) {
			return $parent;
		}

		// 3. Plugin default.
		$default = $this->templates_dir . $relative;
		if ( file_exists( $default ) ) {
			return $default;
		}

		// 4. Addon-registered template directories (Pro, bridges). Theme overrides
		// (1-2) and the Free default (3) still win; this only resolves templates
		// Free does not ship, e.g. Pro membership surfaces. Searched last so a
		// child theme can still override an addon template at buddynext/{relative}.
		foreach ( (array) apply_filters( 'buddynext_template_locations', array() ) as $bn_dir ) {
			$bn_candidate = trailingslashit( (string) $bn_dir ) . $relative;
			if ( file_exists( $bn_candidate ) ) {
				return $bn_candidate;
			}
		}

		return null;
	}

	/**
	 * Render a template, passing variables into its scope.
	 *
	 * @param string               $relative  Relative template path (e.g. 'feed/home.php').
	 * @param array<string, mixed> $variables Variables to extract into the template scope.
	 * @return void
	 */
	public function render( string $relative, array $variables = array() ): void {
		$path = $this->locate( $relative );

		if ( null === $path ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<!-- BuddyNext: template not found: ' . esc_html( $relative ) . ' -->' . "\n";
			}
			return;
		}

		/**
		 * Fires before a BuddyNext template is rendered.
		 *
		 * @param string $path     Absolute path to the template file.
		 * @param string $relative Relative template identifier.
		 */
		do_action( 'buddynext_before_template', $path, $relative );

		// Bring the passed variables into the template scope WITHOUT extract().
		// Callers are internal (developer-controlled), but we still guard: only
		// string keys that are valid PHP identifiers are imported, and the
		// method's own locals ($path, $relative, $variables) cannot be shadowed.
		// This keeps templates statically analysable and rejects any stray /
		// numeric / collision-prone keys.
		$bn_reserved = array( 'path', 'relative', 'variables', 'bn_reserved', 'bn_key', 'bn_value', 'bn_filtered', 'bn_html' );
		foreach ( $variables as $bn_key => $bn_value ) {
			if ( ! is_string( $bn_key )
				|| in_array( $bn_key, $bn_reserved, true )
				|| ! preg_match( '/^[a-zA-Z_][a-zA-Z0-9_]*$/', $bn_key ) ) {
				continue;
			}
			$$bn_key = $bn_value;
		}
		unset( $bn_reserved, $bn_key, $bn_value );

		// Output filter, gated on has_filter() so the default render path keeps ZERO
		// overhead (no output buffering) - we only buffer when a plugin is actually
		// listening. This lets a plugin transform a template's fully-rendered HTML
		// without copying the file, complementing the before/after wrap actions.
		$bn_filtered = has_filter( 'buddynext_template_html' );
		if ( $bn_filtered ) {
			ob_start();
		}

		include $path;

		if ( $bn_filtered ) {
			$bn_html = (string) ob_get_clean();
			/**
			 * Filter a BuddyNext template's fully-rendered HTML.
			 *
			 * Fires only when a callback is attached (the render path is unbuffered
			 * otherwise). Changed markup passes through buddynext_kses_filtered_html().
			 *
			 * @param string $bn_html  The rendered template output.
			 * @param string $relative Relative template identifier (e.g. 'feed/home.php').
			 * @param string $path     Absolute template path.
			 */
			$bn_out = (string) apply_filters( 'buddynext_template_html', $bn_html, $relative, $path );
			// The template already escaped its own output, so untouched markup skips the kses pass.
			echo $bn_out === $bn_html ? $bn_html : self::keep_password_fields( $bn_html, buddynext_kses_filtered_html( $bn_out ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- template self-escapes; changed markup is sanitized.
		}

		/**
		 * Fires after a BuddyNext template is rendered.
		 *
		 * @param string $path     Absolute path to the template file.
		 * @param string $relative Relative template identifier.
		 */
		do_action( 'buddynext_after_template', $path, $relative );
	}

	/**
	 * Give a template's own password fields back their type after the filtered markup was sanitized.
	 *
	 * The sanitizer hides every password field, so an add-on cannot ask for one. A field
	 * the template drew itself is not the add-on's: it must match by id and name, and a
	 * copy of it anywhere in the markup leaves them all hidden.
	 *
	 * @since 1.3.6
	 *
	 * @param string $original The template's own markup.
	 * @param string $html     The filtered, sanitized markup.
	 * @return string
	 */
	private static function keep_password_fields( string $original, string $html ): string {
		$own = array();
		$key = static fn( \WP_HTML_Tag_Processor $input ): string => $input->get_attribute( 'id' ) . '|' . $input->get_attribute( 'name' );
		$tag = new \WP_HTML_Tag_Processor( $original );
		while ( $tag->next_tag( array( 'tag_name' => 'INPUT' ) ) ) {
			if ( is_string( $tag->get_attribute( 'id' ) ) && 'password' === $tag->get_attribute( 'type' ) ) {
				$own[ $key( $tag ) ] = 0;
			}
		}
		if ( ! $own ) {
			return $html;
		}
		$tag = new \WP_HTML_Tag_Processor( $html );
		while ( $tag->next_tag( array( 'tag_name' => 'INPUT' ) ) ) {
			if ( isset( $own[ $key( $tag ) ] ) ) {
				++$own[ $key( $tag ) ];
			}
		}
		$tag = new \WP_HTML_Tag_Processor( $html );
		while ( $tag->next_tag( array( 'tag_name' => 'INPUT' ) ) ) {
			if ( 1 === ( $own[ $key( $tag ) ] ?? 0 ) && 'hidden' === $tag->get_attribute( 'type' ) ) {
				$tag->set_attribute( 'type', 'password' );
			}
		}
		return $tag->get_updated_html();
	}

	/**
	 * Capture a template's output to a string.
	 *
	 * @param string               $relative  Relative template path.
	 * @param array<string, mixed> $variables Variables to pass to the template.
	 * @return string Rendered HTML.
	 */
	public function capture( string $relative, array $variables = array() ): string {
		ob_start();
		$this->render( $relative, $variables );
		return (string) ob_get_clean();
	}
}
