<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Icon service.
 *
 * Renders SVG icons from the plugin's assets/icons/ directory,
 * sanitized through wp_kses() so inline SVG output is always safe.
 *
 * Usage:
 *   // Echo directly (templates):
 *   buddynext_icon( 'bell' );
 *   buddynext_icon( 'user', 'my-css-class' );
 *
 *   // Get string (class methods):
 *   $html = buddynext_get_icon( 'star' );
 *   echo \BuddyNext\Core\IconService::render( 'star' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-sanitized via wp_kses().
 *
 * @package BuddyNext\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Core;

/**
 * Static SVG icon renderer.
 *
 * Reads icon files from assets/icons/<name>.svg, sanitizes via wp_kses(),
 * and optionally injects a CSS class into the root <svg> element.
 */
class IconService {

	/**
	 * Base directory for icon SVG files (set at class-resolution time).
	 *
	 * Cannot be a true class constant because BUDDYNEXT_DIR is defined at
	 * plugin-load time, after the autoloader resolves the class.
	 *
	 * @var string
	 */
	private static string $icons_dir = '';

	/**
	 * Base directory for emoji SVG files (Microsoft Fluent vendor set).
	 *
	 * @var string
	 */
	private static string $emoji_dir = '';

	/**
	 * Return the absolute path to the icons directory.
	 *
	 * @return string Path with trailing slash.
	 */
	private static function icons_dir(): string {
		if ( '' === self::$icons_dir ) {
			self::$icons_dir = BUDDYNEXT_DIR . 'assets/icons/';
		}

		return self::$icons_dir;
	}

	/**
	 * Return the absolute path to the emoji directory.
	 *
	 * @return string Path with trailing slash.
	 */
	private static function emoji_dir(): string {
		if ( '' === self::$emoji_dir ) {
			self::$emoji_dir = BUDDYNEXT_DIR . 'assets/emoji/';
		}

		return self::$emoji_dir;
	}

	/**
	 * Resolve a reaction-emoji slug to its public asset URL.
	 *
	 * Reads the Microsoft Fluent Emoji SVG vendored in `assets/emoji/`
	 * matching the canonical BuddyNext reaction slug (e.g. `like`, `love`,
	 * `haha`, `wow`, `sad`, `angry`). Returns an empty string when the
	 * slug has no vendored asset so callers can omit the chip rather than
	 * emit a broken image.
	 *
	 * @param string $slug Reaction emoji slug.
	 * @return string Asset URL, or empty string when missing.
	 */
	public static function emoji_url( string $slug ): string {
		$slug = sanitize_file_name( $slug );
		if ( '' === $slug ) {
			return '';
		}
		$url = file_exists( self::emoji_dir() . $slug . '.svg' )
			? plugins_url( 'assets/emoji/' . $slug . '.svg', BUDDYNEXT_DIR . 'buddynext.php' )
			: '';

		/**
		 * Filter the asset URL for an emoji slug.
		 *
		 * Lets an add-on that registers a custom reaction supply its own icon.
		 * Return an empty string to fall back to the `char` glyph.
		 *
		 * @since 1.3.1
		 *
		 * @param string $url  Bundled asset URL, or '' when the slug has none.
		 * @param string $slug Sanitized emoji slug.
		 */
		return (string) apply_filters( 'buddynext_emoji_url', $url, $slug );
	}

	/**
	 * The animated version of an emoji, for the post and comment pickers.
	 *
	 * BuddyNext bundles none, so this is '' until an add-on returns a URL from
	 * `buddynext_emoji_animated_url`. The static `emoji_url()` stays the icon
	 * everywhere else (counts, reactor rows, the reacted button).
	 *
	 * @since 1.3.1
	 *
	 * @param string $slug Reaction emoji slug.
	 * @return string Animated asset URL, or '' when there is none.
	 */
	public static function emoji_animated_url( string $slug ): string {
		$slug = sanitize_file_name( $slug );
		if ( '' === $slug ) {
			return '';
		}

		/**
		 * Filter the animated asset URL for an emoji slug.
		 *
		 * @since 1.3.1
		 *
		 * @param string $url  Animated asset URL; '' by default.
		 * @param string $slug Sanitized emoji slug.
		 */
		return (string) apply_filters( 'buddynext_emoji_animated_url', '', $slug );
	}

	/**
	 * Render an `<img>` tag for a reaction emoji.
	 *
	 * The image is loaded from `assets/emoji/<slug>.svg` — sourced from
	 * Microsoft Fluent Emoji (Flat). Renders as a real `<img>` element so
	 * the same emoji appears identically across every host platform
	 * (escaping the inconsistency native Unicode emoji have between
	 * macOS / Windows / Android / Linux). Returns an empty string when
	 * the slug has no vendored asset.
	 *
	 * @param string $slug      Reaction slug. See `assets/emoji/README.md`.
	 * @param string $css_class Optional CSS class appended to `bn-emoji`.
	 * @param string $alt       Optional alt text. Default is the reaction's
	 *                          translated name (e.g. `like` → `Like`).
	 *                          Pass `''` explicitly for a decorative image
	 *                          (an `aria-hidden="true"` empty-alt is emitted).
	 * @param bool   $animated  A picker's image: carry the animated version in `data-animated-src` when an add-on
	 *                          supplies one (the page swaps it in when the picker opens, never for reduced motion).
	 * @return string Sanitized `<img>` markup, safe to echo.
	 */
	public static function render_emoji( string $slug, string $css_class = '', ?string $alt = null, bool $animated = false ): string {
		$url = self::emoji_url( $slug );
		if ( '' === $url ) {
			return '';
		}
		$anim = $animated ? self::emoji_animated_url( $slug ) : '';
		$data = '' !== $anim ? ' data-animated-src="' . esc_url( $anim ) . '"' : '';

		$classes = 'bn-emoji' . ( '' !== $css_class ? ' ' . $css_class : '' );

		if ( null === $alt ) {
			$alt = \BuddyNext\Reactions\ReactionService::label( $slug );
		}

		if ( '' === $alt ) {
			return sprintf(
				'<img src="%s" class="%s" alt="" aria-hidden="true" width="20" height="20" loading="lazy" decoding="async"%s />',
				esc_url( $url ),
				esc_attr( $classes ),
				$data
			);
		}

		return sprintf(
			'<img src="%s" class="%s" alt="%s" width="20" height="20" loading="lazy" decoding="async"%s />',
			esc_url( $url ),
			esc_attr( $classes ),
			esc_attr( $alt ),
			$data
		);
	}

	/**
	 * List the slugs of every vendored emoji (the basenames of the SVGs in
	 * assets/emoji/). Used by the custom-reactions picker so admins choose a
	 * real Fluent emoji rather than a raw colour. Sorted alphabetically.
	 *
	 * @return string[] Emoji slugs, e.g. ['angry','celebrate','check', …].
	 */
	public static function available_emoji_slugs(): array {
		$files = glob( self::emoji_dir() . '*.svg' );
		if ( ! is_array( $files ) ) {
			return array();
		}
		$slugs = array_map(
			static function ( string $path ): string {
				return basename( $path, '.svg' );
			},
			$files
		);
		sort( $slugs );
		return $slugs;
	}

	/**
	 * Fallback Lucide icon slug per built-in space-category slug.
	 *
	 * Only used when a category carries no admin-supplied icon_svg. Categories
	 * created by the site owner (or built-ins whose icon the owner cleared) fall
	 * through to self::CATEGORY_ICON_DEFAULT.
	 *
	 * @var array<string, string>
	 */
	private const CATEGORY_ICON_MAP = array(
		'general'       => 'message-circle',
		'announcements' => 'megaphone',
		'introductions' => 'users',
		'technology'    => 'cpu',
		'design'        => 'image',
		'marketing'     => 'megaphone',
		'startups'      => 'rocket',
		'ai-ml'         => 'cpu',
		'data'          => 'bar-chart',
		'product'       => 'target',
		'writing'       => 'edit',
		'open-source'   => 'globe',
		'business'      => 'briefcase',
		'creative'      => 'star',
	);

	/**
	 * Icon slug rendered when a space category has neither a stored icon_svg nor
	 * an entry in CATEGORY_ICON_MAP.
	 */
	private const CATEGORY_ICON_DEFAULT = 'home';

	/**
	 * Render the icon for a space category.
	 *
	 * Single source of truth for the category emblem shown on space cards, the
	 * space hero, the about panel, the settings avatar fallback, and the
	 * directory sidebar rows. Resolution order:
	 *
	 *   1. The category's admin-editable icon_svg (bn_space_categories.icon_svg,
	 *      edited via the taxonomy editor and round-tripped by
	 *      SpaceCategoryService) — passed in directly, or looked up by slug.
	 *   2. The built-in slug → Lucide map (CATEGORY_ICON_MAP).
	 *   3. The generic CATEGORY_ICON_DEFAULT glyph.
	 *
	 * The return value is always wp_kses()-sanitized and safe to echo.
	 *
	 * @param string|null $cat_slug Category slug. Empty/unknown yields the default glyph.
	 * @param string|null $icon_svg Optional pre-resolved icon_svg for the category
	 *                              (from a hydrated category row). When null the
	 *                              value is looked up from the category table by
	 *                              slug; pass '' to skip the lookup entirely.
	 * @return string Sanitized SVG markup safe for inline output.
	 */
	public static function space_category_icon( ?string $cat_slug, ?string $icon_svg = null ): string {
		$cat_slug = (string) $cat_slug;

		if ( null === $icon_svg ) {
			$icon_svg = self::category_icon_svg_by_slug( $cat_slug );
		}

		$icon_svg = trim( (string) $icon_svg );
		if ( '' !== $icon_svg ) {
			return wp_kses( $icon_svg, self::category_icon_allowed_tags() );
		}

		return self::render( self::CATEGORY_ICON_MAP[ $cat_slug ] ?? self::CATEGORY_ICON_DEFAULT );
	}

	/**
	 * Allowlist (for wp_kses) covering an admin-supplied space-category icon_svg.
	 *
	 * THE single allowlist for a category icon, used on BOTH write
	 * (SpaceCategoryService::allowed_svg_tags) and render. It has to be one list:
	 * when the two drifted apart they silently destroyed icons in both directions
	 * — write accepted a <g> wrapper that render then stripped, and render accepted
	 * a <polygon> that write had already stripped, so a star or triangle icon
	 * (ordinary Lucide shapes) saved as an empty <svg>.
	 *
	 * Keep it a superset of allowed_tags(), which covers only BuddyNext's own
	 * bundled icons and needs no <g>.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function category_icon_allowed_tags(): array {
		$shape = array(
			'fill'            => true,
			'stroke'          => true,
			'stroke-width'    => true,
			'stroke-linecap'  => true,
			'stroke-linejoin' => true,
			'class'           => true,
		);

		return array(
			'svg'      => $shape + array(
				'xmlns'       => true,
				'viewbox'     => true,
				'width'       => true,
				'height'      => true,
				'aria-hidden' => true,
				'role'        => true,
			),
			'g'        => $shape,
			'path'     => $shape + array( 'd' => true ),
			'circle'   => $shape + array(
				'cx' => true,
				'cy' => true,
				'r'  => true,
			),
			'rect'     => $shape + array(
				'x'      => true,
				'y'      => true,
				'width'  => true,
				'height' => true,
				'rx'     => true,
				'ry'     => true,
			),
			'line'     => $shape + array(
				'x1' => true,
				'y1' => true,
				'x2' => true,
				'y2' => true,
			),
			'polyline' => $shape + array( 'points' => true ),
			'polygon'  => $shape + array( 'points' => true ),
		);
	}

	/**
	 * Per-request memo: space category slug => stored icon_svg.
	 *
	 * @var array|null
	 */
	private static ?array $category_icon_map = null;

	/**
	 * Look up a space category's stored icon_svg by slug.
	 *
	 * Reads through SpaceCategoryService::get_all() (object-cached, single query
	 * per request) and memoizes the slug → icon_svg map for the rest of the
	 * request, so the many per-card icon renders on the directory cost one read.
	 *
	 * @param string $cat_slug Category slug.
	 * @return string Stored icon_svg markup, or '' when the category has none.
	 */
	private static function category_icon_svg_by_slug( string $cat_slug ): string {
		if ( '' === $cat_slug || ! class_exists( '\\BuddyNext\\Spaces\\SpaceCategoryService' ) ) {
			return '';
		}

		if ( null === self::$category_icon_map ) {
			self::$category_icon_map = array();
			$service                 = new \BuddyNext\Spaces\SpaceCategoryService();

			foreach ( $service->get_all() as $category ) {
				if ( ! empty( $category['slug'] ) ) {
					self::$category_icon_map[ (string) $category['slug'] ] = (string) ( $category['icon_svg'] ?? '' );
				}
			}
		}

		return self::$category_icon_map[ $cat_slug ] ?? '';
	}

	/**
	 * Whether an icon SVG exists on disk for the given slug.
	 *
	 * Lets callers (e.g. integration panels) validate an icon up front and fall
	 * back to a known-good default instead of silently rendering a blank.
	 *
	 * @param string $name Icon slug — filename without the .svg extension.
	 * @return bool
	 */
	public static function has( string $name ): bool {
		return '' !== $name && file_exists( self::icons_dir() . sanitize_file_name( $name ) . '.svg' );
	}

	/**
	 * Per-request memo of finished icon markup, keyed 'name|css_class'.
	 *
	 * @var array
	 */
	private static array $rendered = array();

	/**
	 * Load an SVG icon, sanitize it, and return the safe HTML string.
	 *
	 * Returns an empty string when the named icon does not exist on disk.
	 * The returned string is always safe to pass directly to echo.
	 *
	 * @param string $name      Icon slug — filename without the .svg extension.
	 *                          Examples: 'user', 'bell', 'graduation-cap'.
	 * @param string $css_class Optional CSS class(es) to inject into the <svg> element.
	 * @return string Sanitized SVG markup safe for inline output.
	 */
	public static function render( string $name, string $css_class = '' ): string {
		// Per-request memo. A single page (the feed especially) renders the same
		// handful of icons many times; caching the finished markup per
		// (name, css_class) turns N file_get_contents + wp_kses passes into one
		// per unique icon per request. Trusted local assets, so the key is just
		// the name + class. Cleared naturally at the end of each request.
		$key = $name . '|' . $css_class;
		if ( ! isset( self::$rendered[ $key ] ) ) {
			self::$rendered[ $key ] = self::render_inline( $name, $css_class );
		}

		return self::$sprite_open ? self::to_use( $name, self::$rendered[ $key ] ) : self::$rendered[ $key ];
	}

	/**
	 * Whether icons on this request are drawn once in a page sprite.
	 *
	 * @var bool
	 */
	private static bool $sprite_open = false;

	/**
	 * Icon shapes collected for the sprite: id => symbol markup.
	 *
	 * @var array<string,string>
	 */
	private static array $symbols = array();

	/**
	 * Shape ids already printed in a region sprite: id => true.
	 *
	 * @var array<string,bool>
	 */
	private static array $printed = array();

	/**
	 * Draw each icon once per page.
	 *
	 * A feed page repeated the same handful of icons in every card: 180 inline
	 * SVGs in 15 cards, a quarter of the cards' elements. From here on render()
	 * returns the same outer <svg> (classes, size and stroke attributes unchanged,
	 * so CSS and colour inherit as before) holding only a <use> of the shape; the
	 * shapes are printed once, in a hidden sprite, at the end of the page.
	 *
	 * Called only for a BuddyNext hub page render, where wp_footer is certain.
	 * REST responses, wp-admin, blocks on other pages and emails keep inline
	 * icons, and anything rendered after the sprite is printed goes inline too, so
	 * a <use> can never point at a shape that is not on the page. In-page, not an
	 * external sprite file: a CDN serving plugin assets from another domain
	 * would block a cross-origin <use> and blank every icon.
	 *
	 * @since 1.2.4
	 * @return void
	 */
	public static function open_sprite(): void {
		/**
		 * Whether hub pages draw icons once, in a page sprite.
		 *
		 * The escape hatch for a site whose own CSS styles the inside of BuddyNext
		 * icons (`.bn-icon path { ... }`): such selectors cannot reach a shape drawn
		 * through <use>. Return false to keep every icon inline, as before 1.2.4.
		 *
		 * @since 1.2.4
		 *
		 * @param bool $sprite Default true.
		 */
		if ( self::$sprite_open || ! apply_filters( 'buddynext_icon_sprite', true ) ) {
			return;
		}
		self::$sprite_open = true;
		self::$printed     = array();
		add_action( 'wp_footer', array( self::class, 'print_sprite' ), 1000 );
	}

	/**
	 * Print the collected shapes once and go back to inline icons.
	 *
	 * @return void
	 */
	public static function print_sprite(): void {
		self::$sprite_open = false;
		self::echo_symbols();
	}

	/**
	 * Print the shapes collected so far, inside a router region, and keep going.
	 *
	 * The Interactivity router swaps only a region's markup ("Load more", client
	 * navigation). A sprite in wp_footer sits outside every region, so shapes that
	 * first appear in a swapped-in page never reached the document and those icons
	 * drew blank. Called at the end of each router region: whatever region is
	 * swapped carries the shapes for everything rendered before its end, header
	 * included. wp_footer then prints only the shapes first used after it.
	 *
	 * @since 1.2.4
	 * @return void
	 */
	public static function print_region_sprite(): void {
		if ( self::$sprite_open ) {
			self::echo_symbols();
		}
	}

	/**
	 * Echo the collected shapes as one hidden sprite and mark them printed.
	 *
	 * @return void
	 */
	private static function echo_symbols(): void {
		if ( ! self::$symbols ) {
			return;
		}
		echo '<svg xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false" style="position:absolute;width:0;height:0;overflow:hidden"><defs>'
			. implode( '', self::$symbols ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from wp_kses()-sanitized plugin SVG in to_use().
			. '</defs></svg>';
		self::$printed += array_fill_keys( array_keys( self::$symbols ), true );
		self::$symbols  = array();
	}

	/**
	 * Turn a sanitized inline icon into the same <svg> holding a <use>, and file
	 * its shape for the sprite.
	 *
	 * @param string $name Icon slug.
	 * @param string $svg  Sanitized inline SVG from render_inline().
	 * @return string
	 */
	private static function to_use( string $name, string $svg ): string {
		if ( '' === $svg || ! preg_match( '/^(<svg\b[^>]*>)(.*)<\/svg>\s*$/s', trim( $svg ), $m ) ) {
			return $svg;
		}
		$id = 'bn-i-' . sanitize_html_class( $name );
		if ( ! isset( self::$symbols[ $id ] ) && ! isset( self::$printed[ $id ] ) ) {
			$view_box             = preg_match( '/\sviewBox="([^"]*)"/i', $m[1], $vb ) ? $vb[1] : '0 0 24 24';
			self::$symbols[ $id ] = '<symbol id="' . esc_attr( $id ) . '" viewBox="' . esc_attr( $view_box ) . '">' . $m[2] . '</symbol>';
		}
		return $m[1] . '<use href="#' . esc_attr( $id ) . '"></use></svg>';
	}

	/**
	 * The icon as a standalone inline <svg> (sanitized), or '' when missing.
	 *
	 * @param string $name      Icon slug.
	 * @param string $css_class Extra classes.
	 * @return string
	 */
	private static function render_inline( string $name, string $css_class ): string {

		$path = self::icons_dir() . sanitize_file_name( $name ) . '.svg';

		// Nav-item icons are stored as the admin picker's value, historically a
		// `tab-*` slug naming a file in assets/svg/admin/ rather than in the
		// assets/icons/ library this renderer reads.
		//
		// Two steps, in this order, and the order is the point:
		//
		// 1. ALIAS — `tab-star` means the library's `star`. Most of that second set
		// was a straight copy of Lucide glyphs, so resolving the alias first is
		// what allows the duplicates to be deleted: a site that stored
		// `tab-star` keeps its icon from the one remaining copy.
		// 2. FALLBACK — the genuinely bespoke admin glyphs (tab-about, tab-auth,
		// tab-custom …) have no Lucide equivalent and still live in
		// assets/svg/admin/. They resolve here.
		//
		// Without step 1 the picker and the library were two sets of the same
		// artwork, free to drift; without step 2 every custom nav item rendered a
		// blank icon, which is the bug the fallback was originally added for.
		if ( ! file_exists( $path ) && 0 === strpos( $name, 'tab-' ) ) {
			$bn_bare  = substr( $name, 4 );
			$bn_alias = self::icons_dir() . sanitize_file_name( $bn_bare ) . '.svg';

			$path = file_exists( $bn_alias )
				? $bn_alias
				: BUDDYNEXT_DIR . 'assets/svg/admin/' . sanitize_file_name( $name ) . '.svg';
		}

		if ( ! file_exists( $path ) ) {
			// Say it out loud in development. Returning '' silently is how the
			// YouTube chip shipped as a blank red square in 1.1.5: the hero asked
			// for 'play-circle', no such file was ever added, and every surface
			// downstream treated "no icon" as "nothing to draw" (10233462637).
			//
			// bin/check-icons.sh catches the slugs written as literals, but it
			// could not have caught THAT one — the hero passes a variable read
			// from a map, and no grep resolves that. This does, because it runs
			// where the answer is actually known.
			//
			// An EMPTY name is not a missing icon - it is a caller saying "no icon
			// here" (a nav item with no glyph, a filtered link that supplies
			// none). Warning on it reports every one of those as a defect and
			// buries the real ones.
			//
			// Debug-only: a missing glyph must never become a fatal or a notice
			// printed into a JSON body on a production site.
			if ( '' !== trim( $name ) && defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				_doing_it_wrong(
					self::class . '::render', // The public entry developers call.
					sprintf(
						/* translators: %s: icon slug that has no SVG file. */
						esc_html__( 'No icon file for "%s": it will render as nothing at all.', 'buddynext' ),
						esc_html( $name )
					),
					'1.1.6'
				);
			}

			return '';
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local plugin file, not a remote HTTP request.
		$svg = file_get_contents( $path );

		if ( false === $svg || '' === trim( $svg ) ) {
			return '';
		}

		// Always inject bn-icon as base class so every icon gets the
		// sizing, stroke, and display rules from bn-base.css.
		//
		// Plus a per-name modifier, `bn-icon--{name}`. Without it the rendered SVG
		// carried no trace of WHICH icon it was, so anything that needs to treat
		// one icon differently from another had to be done at all ~39 call sites
		// and re-done at every new one. The RTL mirroring of directional icons is
		// exactly that case: arrows and horizontal chevrons must flip for an RTL
		// reader, vertical ones must not, and now one CSS rule can say so.
		$classes = 'bn-icon bn-icon--' . sanitize_html_class( $name )
			. ( '' !== $css_class ? ' ' . $css_class : '' );
		$svg     = str_replace( '<svg ', '<svg class="' . esc_attr( $classes ) . '" ', $svg );

		return wp_kses( $svg, self::allowed_tags() );
	}

	/**
	 * WP_kses allowlist for inline SVG elements and attributes.
	 *
	 * Exposed as public so template files can pass it directly to wp_kses()
	 * when needed:  echo wp_kses( $svg_string, IconService::allowed_tags() ).
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed_tags(): array {
		return array(
			'svg'      => array(
				'xmlns'           => true,
				'viewbox'         => true,
				'fill'            => true,
				'stroke'          => true,
				'stroke-width'    => true,
				'stroke-linecap'  => true,
				'stroke-linejoin' => true,
				'class'           => true,
				'aria-hidden'     => true,
				'role'            => true,
				'width'           => true,
				'height'          => true,
			),
			'path'     => array(
				'd'      => true,
				'fill'   => true,
				'stroke' => true,
				'class'  => true,
			),
			'circle'   => array(
				'cx'     => true,
				'cy'     => true,
				'r'      => true,
				'fill'   => true,
				'stroke' => true,
				'class'  => true,
			),
			'line'     => array(
				'x1'    => true,
				'x2'    => true,
				'y1'    => true,
				'y2'    => true,
				'class' => true,
			),
			'polyline' => array(
				'points' => true,
				'class'  => true,
			),
			'polygon'  => array(
				'points' => true,
				'class'  => true,
			),
			'rect'     => array(
				'x'      => true,
				'y'      => true,
				'width'  => true,
				'height' => true,
				'rx'     => true,
				'ry'     => true,
				'class'  => true,
			),
			// A sprite-mode icon is an <svg> holding <use href="#bn-i-..."> (open_sprite()).
			'use'      => array(
				'href' => true,
			),
		);
	}
}
