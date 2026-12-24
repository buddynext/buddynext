<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * The phone bottom bar on our other plugins' own pages.
 *
 * Forums, courses, events, listings, jobs, media, blogs and gamification draw their own
 * pages. On a phone they carry the bar every BuddyNext page has, so a member never loses
 * it by opening a course or an event.
 *
 * @package BuddyNext
 */

declare( strict_types=1 );

namespace BuddyNext\Nav;

/**
 * Prints partials/mobile-nav.php on partner pages.
 */
class PartnerMobileBar {

	/** Integration key => prefix of the partner's post types, taxonomies and query vars. */
	private const PREFIXES = array(
		'jetonomy'    => 'jetonomy_',
		'learnomy'    => 'learnomy_',
		'eventonomy'  => 'evnm_',
		'listora'     => 'listora_',
		'careerboard' => 'wcb_',
		'media'       => 'mvs_',
		'blog'        => 'member_blog_',
	);

	/** Block namespace or shortcode at the start of a partner's own page => integration key. */
	private const CONTENT = array(
		'learnomy'     => 'wp:learnomy/|\[learnomy_',
		'eventonomy'   => 'wp:eventonomy(?:-pro)?/|\[eventonomy_',
		'listora'      => 'wp:listora(?:-pro)?/|\[listora',
		'careerboard'  => 'wp:(?:wcb|wp-career-board)/|\[wcb_',
		'gamification' => 'wp:wb-gamification/|\[wb_gam_',
		'media'        => 'wp:mvs/|\[mvs_',
		'blog'         => '\[(?:bp-)?member-blog',
	);

	/**
	 * Set by partials/mobile-nav.php: a page inside BuddyNext's own shell (Write an article) already has the bar.
	 *
	 * @var bool
	 */
	public static bool $printed = false;

	/**
	 * Hook in once the request is resolved.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'wp', array( $this, 'maybe_add' ) );
	}

	/**
	 * Add the bar to a partner page, unless the owner switched that plugin's navigation off.
	 *
	 * @return void
	 */
	public function maybe_add(): void {
		$partner = $this->partner();
		if ( '' === $partner || is_embed() || is_feed() || ! buddynext_integration_enabled( $partner, 'nav' ) ) {
			return;
		}
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'wp_footer', array( $this, 'render' ) );
		// The lesson player and full-screen quizzes own the whole screen.
		add_filter(
			'learnomy_distraction_free_route',
			function ( $full_screen ) {
				if ( $full_screen ) {
					remove_action( 'wp_footer', array( $this, 'render' ) );
				}
				return $full_screen;
			},
			PHP_INT_MAX
		);
	}

	/**
	 * Styles and the More sheet's script.
	 *
	 * @return void
	 */
	public function enqueue(): void {
		wp_enqueue_style( 'bn-base' );
		wp_enqueue_script( 'bn-mobile-more' );
	}

	/**
	 * Print the bar.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! self::$printed ) {
			buddynext_get_template( 'partials/mobile-nav.php' );
		}
	}

	/**
	 * Which partner draws the page being served.
	 *
	 * @return string Integration key, '' for any other page.
	 */
	private function partner(): string {
		$types = array_filter( (array) get_query_var( 'post_type' ), 'is_string' );
		$names = array_merge( array_keys( array_filter( (array) ( $GLOBALS['wp_query']->query_vars ?? array() ) ) ), $types );
		$item  = get_queried_object();
		if ( $item instanceof \WP_Post ) {
			$names[] = $item->post_type;
		} elseif ( $item instanceof \WP_Term ) {
			$names[] = $item->taxonomy;
		}
		foreach ( self::PREFIXES as $partner => $prefix ) {
			foreach ( $names as $name ) {
				if ( str_starts_with( (string) $name, $prefix ) ) {
					return $partner;
				}
			}
		}

		// A page that shows a partner's block or shortcode is that partner's page, except the
		// front page: that is the site owner's own, whatever it features.
		if ( $item instanceof \WP_Post && is_page() && ! is_front_page() ) {
			foreach ( self::CONTENT as $partner => $pattern ) {
				if ( 1 === preg_match( '#' . $pattern . '#', $item->post_content ) ) {
					return $partner;
				}
			}
		}
		return '';
	}
}
