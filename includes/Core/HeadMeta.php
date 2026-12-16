<?php
/**
 * The single owner of BuddyNext's document head.
 *
 * Every BuddyNext page (a single post, a space, a profile, a hub) describes
 * itself as one descriptor array and hands it here. This class is the only
 * writer of the document title, the canonical, the description and the social
 * tags, so each rule is enforced once.
 *
 * SEO plugins are not replaced. With Yoast SEO, Rank Math, All in One SEO,
 * SEOPress, The SEO Framework or Slim SEO active, BuddyNext prints nothing: the
 * plugin keeps its own values on a hub page, and an item it cannot know about (a
 * profile, a space, a post, a hashtag) reaches it through the plugin's own
 * filters. Otherwise BuddyNext sets the title through core's
 * document_title_parts, the canonical through core's get_canonical_url, and
 * prints a minimal set of meta tags, leaving out every tag the head already
 * carries from another plugin (an SEO plugin BuddyNext has no filters for), so
 * no page has two canonicals or two social sets.
 *
 * THE IMAGE CONTRACT. `og:image` must be an absolute http(s) URL a third-party
 * scraper can fetch anonymously. Facebook, LinkedIn, X, Slack, Discord and
 * WhatsApp all reject anything else. BuddyNext's generated letter-avatars are
 * `data:image/svg+xml;base64,…`, so the previous fallback chain produced an
 * image no platform could ever load — and, because the string was non-empty,
 * `twitter:card` was upgraded to `summary_large_image`, promising a large image
 * and rendering blank instead of degrading honestly to `summary`. Every image
 * therefore passes {@see self::sanitize_image()}, and the card type is derived
 * from what SURVIVES that check, never from what was proposed.
 *
 * @package BuddyNext\Core
 * @since   1.1.3
 */

declare( strict_types=1 );

namespace BuddyNext\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the social/canonical head for a described surface.
 */
final class HeadMeta {

	/**
	 * Maximum characters in a meta description, for every surface.
	 */
	public const DESCRIPTION_MAX = 160;

	/**
	 * Priority of the one document-title filter: after a plugin that relabels the page it lends to a hub (Member
	 * Blog relabels at 99). The owner's seam is the buddynext_document_title filter.
	 */
	private const TITLE_PRIORITY = 100;

	/**
	 * Plain-value filters of the supported SEO plugins, by descriptor row.
	 *
	 * One row per value BuddyNext knows about an item; each SEO plugin reads it through its own documented filter.
	 */
	private const SEO_FILTERS = array(
		'doc_title'   => array( 'wpseo_title', 'rank_math/frontend/title', 'aioseo_title', 'seopress_titles_title', 'the_seo_framework_pre_get_document_title', 'slim_seo_meta_title' ),
		'title'       => array( 'wpseo_opengraph_title', 'wpseo_twitter_title', 'rank_math/opengraph/facebook/og_title', 'rank_math/opengraph/twitter/twitter_title', 'slim_seo_open_graph_title' ),
		'description' => array( 'wpseo_metadesc', 'wpseo_opengraph_desc', 'wpseo_twitter_description', 'rank_math/frontend/description', 'rank_math/opengraph/facebook/og_description', 'rank_math/opengraph/twitter/twitter_description', 'aioseo_description', 'seopress_titles_desc', 'slim_seo_meta_description' ),
		'type'        => array( 'wpseo_opengraph_type', 'rank_math/opengraph/type', 'slim_seo_open_graph_type' ),
		// Slim SEO's og:url reads its canonical.
		'url'         => array( 'wpseo_canonical', 'wpseo_opengraph_url', 'rank_math/frontend/canonical', 'aioseo_canonical_url', 'slim_seo_canonical_url' ),
		'image'       => array( 'slim_seo_open_graph_image', 'slim_seo_twitter_card_image' ),
	);

	/**
	 * The SEO Framework's tags in its render data, by descriptor row: tag id => the attribute carrying the value.
	 */
	private const TSF_TAGS = array(
		'title'       => array(
			'og:title'      => 'content',
			'twitter:title' => 'content',
		),
		'description' => array(
			'description'         => 'content',
			'og:description'      => 'content',
			'twitter:description' => 'content',
		),
		'type'        => array( 'og:type' => 'content' ),
		'url'         => array(
			'canonical' => 'href',
			'og:url'    => 'content',
		),
	);

	/**
	 * All in One SEO hands its social tags over as one array per network: tag => descriptor row.
	 */
	private const SEO_TAG_ARRAYS = array(
		'aioseo_facebook_tags' => array(
			'og:title'       => 'title',
			'og:description' => 'description',
			'og:type'        => 'type',
			'og:url'         => 'url',
			'og:image'       => 'image',
		),
		'aioseo_twitter_tags'  => array(
			'twitter:title'       => 'title',
			'twitter:description' => 'description',
			'twitter:image'       => 'image',
		),
	);

	/**
	 * SEOPress filters the whole tag it prints: hook => [ descriptor row, tag format ].
	 */
	private const SEO_TAG_HTML = array(
		'seopress_titles_canonical'          => array( 'url', '<link rel="canonical" href="%s" />' ),
		'seopress_social_og_url'             => array( 'url', '<meta property="og:url" content="%s" />' ),
		'seopress_social_og_title'           => array( 'title', '<meta property="og:title" content="%s" />' ),
		'seopress_social_og_desc'            => array( 'description', '<meta property="og:description" content="%s" />' ),
		'seopress_social_og_type'            => array( 'type', '<meta property="og:type" content="%s" />' ),
		'seopress_social_og_thumb'           => array( 'image', '<meta property="og:image" content="%s" />' ),
		'seopress_social_twitter_card_title' => array( 'title', '<meta name="twitter:title" content="%s" />' ),
		'seopress_social_twitter_card_desc'  => array( 'description', '<meta name="twitter:description" content="%s" />' ),
		'seopress_social_twitter_card_thumb' => array( 'image', '<meta name="twitter:image:src" content="%s" />' ),
	);

	/**
	 * Whether this response has been described (or declared not found) already.
	 *
	 * One response has one head: a single post inside a space is still one page. First writer wins, which
	 * matches dispatch order (the most specific surface registers first).
	 *
	 * @var bool
	 */
	private static bool $emitted = false;

	/**
	 * Printers of BuddyNext's head tags for this response, run inside the held head.
	 *
	 * @var array<int,callable>
	 */
	private static array $head_prints = array();

	/**
	 * Whether the head is already held for this response.
	 *
	 * @var bool
	 */
	private static bool $head_hooked = false;

	/**
	 * Whether this response must carry a noindex robots tag.
	 *
	 * @var bool
	 */
	private static bool $noindex = false;

	/**
	 * This page's canonical when a supported SEO plugin prints the head, for a noindex page it leaves without one.
	 * Set only on that path, so it is empty whenever BuddyNext prints the head itself.
	 *
	 * @var string
	 */
	private static string $canonical = '';

	/**
	 * Register a surface descriptor for this response.
	 *
	 * Accepted keys, all optional except `url`:
	 *   url            string  Canonical URL for this surface. REQUIRED.
	 *   title          string  The BARE name of this thing ("Members", "Alice Chen"), for the social card.
	 *   document_title string  The browser tab title when it differs from `title` ("Notifications (3)"); the
	 *                          community name is added by WordPress.
	 *   hub            string  Hub key, passed to the buddynext_document_title filter as its context.
	 *   description    string  Meta description + og:description (truncated to DESCRIPTION_MAX).
	 *   image          string  CONTENT image only (a post's media, a space cover, a member's avatar). The site
	 *                          fallback is applied here, after the content test, so the card type is honest.
	 *   type           string  og:type. Default 'website'.
	 *   extra          array<string,string>  Additional og:* properties (article:*).
	 *   item           bool    One item (a profile, a space, a post, a hashtag), not a hub page.
	 *   plain_text     bool    The description is member-typed plain text.
	 *   public         bool    A public profile or space, indexable unless noindexed; its canonical is its own
	 *                          even where an SEO plugin we cannot hand values to prints the hub page's.
	 *
	 * With a supported SEO plugin active BuddyNext prints nothing: an item's values go to the plugin through its
	 * own filters, a sub-route of a hub page gets its own address there, and a hub page keeps the plugin's values.
	 * Without one, BuddyNext sets the document title, the canonical and a minimal set of meta tags.
	 *
	 * @param array<string,mixed> $descriptor Surface descriptor.
	 * @return void
	 */
	public static function emit( array $descriptor ): void {
		if ( self::$emitted || '' === trim( (string) ( $descriptor['url'] ?? '' ) ) ) {
			return;
		}

		/**
		 * Filter a surface descriptor before BuddyNext hands it to WordPress or the SEO plugin.
		 *
		 * Return an empty array to leave this response's head entirely alone.
		 *
		 * @since 1.1.3
		 *
		 * @param array<string,mixed> $descriptor The surface descriptor.
		 */
		$descriptor = (array) apply_filters( 'buddynext_head_meta', $descriptor );
		if ( empty( $descriptor ) ) {
			return;
		}
		self::$emitted = true;

		$document_title = trim( (string) ( $descriptor['document_title'] ?? $descriptor['title'] ?? '' ) );
		/**
		 * Filter the document title of a BuddyNext page.
		 *
		 * @since 1.1.3
		 *
		 * @param string $title   The page's own title, without the community name.
		 * @param string $context The hub key, or 'head-meta' for a surface that names none.
		 */
		$document_title = trim( (string) apply_filters( 'buddynext_document_title', $document_title, (string) ( $descriptor['hub'] ?? 'head-meta' ) ) );

		// An item is served from its hub's page; that page's shortlink names the hub, not the item.
		if ( ! empty( $descriptor['item'] ) ) {
			remove_action( 'wp_head', 'wp_shortlink_wp_head', 10 );
		}

		if ( self::seo_plugin_active() ) {
			self::feed_seo_plugins( self::seo_values( $descriptor, $document_title ) );
			self::$canonical = self::canonical_url( $descriptor );
			return;
		}

		self::print_in_head( static fn() => self::print_tags( $descriptor ) );
		if ( ! empty( $descriptor['public'] ) ) {
			self::feed_smartcrawl( self::seo_values( $descriptor, $document_title ) );
		}
		// Core prints the canonical on a page-backed hub: hand it this surface's URL, for the page being viewed
		// only (an embed or a related-post block keeps its own).
		add_filter(
			'get_canonical_url',
			static fn( $url, $post = null ) => ( ! $post instanceof \WP_Post || get_queried_object_id() === (int) $post->ID ) ? self::canonical_url( $descriptor ) : $url,
			10,
			2
		);
		self::claim_document_title( $document_title, false );
	}

	/**
	 * Describe a not-found page that BuddyNext still renders in the community layout, or a route turned into a 404.
	 *
	 * The page has no canonical and no og:url, and its title is "Page not found". The 404 status keeps it out of
	 * search engines, so no robots rule is added.
	 *
	 * @return void
	 */
	public static function emit_not_found(): void {
		self::$emitted = true;
		$title         = __( 'Page not found', 'buddynext' );
		remove_action( 'wp_head', 'wp_shortlink_wp_head', 10 );

		if ( self::seo_plugin_active() ) {
			self::feed_seo_plugins(
				array(
					'doc_title' => $title . ' ' . apply_filters( 'document_title_separator', '-' ) . ' ' . buddynext_site_name(),
					'title'     => $title,
					'url'       => '',
				)
			);
			return;
		}

		remove_action( 'wp_head', 'rel_canonical' );
		self::claim_document_title( $title, true );
	}

	/**
	 * Keep this page out of search engines, in the one robots tag the page prints.
	 *
	 * Called for two pages only: community search results (as core's wp_robots_noindex_search does for its own
	 * search) and a member's profile that search engines may not index (PrivacyService::profile_is_indexable():
	 * not visible to a logged-out visitor, or the member opted out). Everything else is left to WordPress and the
	 * SEO plugin.
	 *
	 * @return void
	 */
	public static function force_noindex(): void {
		// The head is held for one check: a supported SEO plugin may drop its canonical on a noindex page (Slim
		// SEO does), and gets the page's own; another plugin may print the robots tag in place of core's, and the
		// head then gets one that says noindex.
		self::print_in_head( null );
		if ( self::seo_plugin_active() ) {
			self::feed_seo_plugins( array( 'noindex' => true ) );
			return;
		}
		self::$noindex = true;
		add_filter( 'wp_robots', 'wp_robots_no_robots' );
	}

	/**
	 * Is a supported SEO plugin printing this site's head?
	 *
	 * Supported means BuddyNext can hand it an item's values through its own filters: Yoast SEO, Rank Math,
	 * All in One SEO, SEOPress, The SEO Framework and Slim SEO. With any other SEO plugin BuddyNext prints its
	 * minimal set but leaves out each tag that plugin already printed (print_in_head()).
	 *
	 * @return bool
	 */
	public static function seo_plugin_active(): bool {
		$active = defined( 'WPSEO_VERSION' )   // Yoast SEO.
			// Rank Math only runs its head once its setup is valid; activated with the wizard skipped it prints nothing.
			|| ( class_exists( 'RankMath' ) && did_action( 'rank_math/frontend/loaded' ) )
			|| function_exists( 'aioseo' )     // All in One SEO.
			|| defined( 'SEOPRESS_VERSION' )   // SEOPress.
			|| defined( 'THE_SEO_FRAMEWORK_VERSION' )
			|| defined( 'SLIM_SEO_VER' );

		/**
		 * Filter whether an SEO plugin prints the head of BuddyNext pages.
		 *
		 * True: BuddyNext prints no head tags of its own and hands item values to the supported plugins' filters.
		 * False: BuddyNext prints its own title, canonical and meta tags.
		 *
		 * @since 1.1.3
		 *
		 * @param bool $active Whether a supported SEO plugin is active.
		 */
		return (bool) apply_filters( 'buddynext_seo_plugin_active', $active );
	}

	/**
	 * The values an SEO plugin cannot know for this surface, by descriptor row.
	 *
	 * An item has its own title, description, type, image and address. A hub page is a real WordPress page the
	 * plugin already describes; a sub-route of it (explore, search, page 2) differs only by its address.
	 *
	 * @param array<string,mixed> $d              Surface descriptor.
	 * @param string              $document_title The page's own title, after buddynext_document_title.
	 * @return array<string,string> Rows to hand over; a row left out keeps the plugin's own value.
	 */
	private static function seo_values( array $d, string $document_title ): array {
		$url = self::canonical_url( $d );
		if ( empty( $d['item'] ) ) {
			return self::is_queried_page( $url ) ? array() : array( 'url' => $url );
		}

		$description = self::prepare_description( (string) ( $d['description'] ?? '' ), ! empty( $d['plain_text'] ) );
		$values      = array(
			'doc_title'   => '' === $document_title ? '' : $document_title . ' ' . apply_filters( 'document_title_separator', '-' ) . ' ' . buddynext_site_name(),
			'title'       => trim( (string) ( $d['title'] ?? '' ) ),
			'description' => '' === $description ? self::site_description() : $description,
			'type'        => (string) ( $d['type'] ?? '' ),
			'url'         => $url,
			// Only the item's own image: without one the plugin keeps its own default.
			'image'       => self::sanitize_image( (string) ( $d['image'] ?? '' ) ),
		);
		return array_filter( $values, static fn( string $value ): bool => '' !== $value );
	}

	/**
	 * Hand SmartCrawl a public profile's or space's own title and address.
	 *
	 * SmartCrawl describes the hub page an item is served from (/members/, "Members"). On a public, indexable
	 * profile or space it gets, through its own filters, the values the supported plugins get: the document
	 * title, the og:title and twitter:title, and the address, read from the page's canonical meta, which is
	 * what its og:url prints. Its canonical is switched off and BuddyNext prints the page's own. Descriptions,
	 * images, robots and sitemap stay SmartCrawl's, and a noindex profile keeps all of SmartCrawl's values,
	 * judged when SmartCrawl asks (owner, 2026-12-16).
	 *
	 * @param array<string,string> $values Rows from seo_values(): doc_title, title, url.
	 * @return void
	 */
	private static function feed_smartcrawl( array $values ): void {
		$own = static fn( $value, string $row ) => self::$noindex || '' === ( $values[ $row ] ?? '' ) ? $value : $values[ $row ];

		add_filter( 'wds_process_canonical', static fn( $process ) => self::$noindex ? $process : false );
		add_filter( 'smartcrawl_get_meta_title', static fn( $title ) => $own( $title, 'doc_title' ) );
		add_filter( 'smartcrawl_get_opengraph_title', static fn( $title ) => $own( $title, 'title' ) );
		add_filter( 'smartcrawl_get_twitter_title', static fn( $title ) => $own( $title, 'title' ) );
		add_filter(
			'get_post_metadata',
			static fn( $value, $post_id, $key ) => '_wds_canonical' === $key && (int) get_queried_object_id() === (int) $post_id && ! self::$noindex && '' !== ( $values['url'] ?? '' )
				? array( $values['url'] )
				: $value,
			10,
			3
		);
	}

	/**
	 * Is this address the WordPress page being viewed (a hub page, not a route under it)?
	 *
	 * @param string $url Canonical URL of the surface.
	 * @return bool
	 */
	private static function is_queried_page( string $url ): bool {
		$page_id = (int) get_queried_object_id();
		$page    = is_front_page() ? home_url( '/' ) : ( $page_id > 0 ? (string) get_permalink( $page_id ) : '' );
		return '' !== $page && untrailingslashit( $page ) === untrailingslashit( $url );
	}

	/**
	 * Hand values to the supported SEO plugins through their documented filters.
	 *
	 * Rows: doc_title, title, description, type, url, image, noindex. A present row with an empty value tells the
	 * plugin to print nothing for it (a not-found page's canonical). Each plugin reads its values when it prints
	 * the head, so filters attached before wp_head are the ones it uses.
	 *
	 * @param array<string,mixed> $values Descriptor rows.
	 * @return void
	 */
	private static function feed_seo_plugins( array $values ): void {
		foreach ( self::SEO_FILTERS as $row => $hooks ) {
			if ( array_key_exists( $row, $values ) ) {
				$value = (string) $values[ $row ];
				foreach ( $hooks as $hook ) {
					add_filter( $hook, static fn(): string => $value );
				}
			}
		}

		foreach ( self::SEO_TAG_ARRAYS as $hook => $tags ) {
			$rows = array_intersect_key( $values, array_flip( $tags ) );
			if ( empty( $rows ) ) {
				continue;
			}
			add_filter(
				$hook,
				static function ( $meta ) use ( $tags, $rows ) {
					$meta = (array) $meta;
					foreach ( $tags as $tag => $row ) {
						if ( array_key_exists( $row, $rows ) ) {
							$meta[ $tag ] = (string) $rows[ $row ];
						}
					}
					if ( array_key_exists( 'image', $rows ) ) {
						// Sizes of the hub page's image do not describe the item's.
						unset( $meta['og:image:secure_url'], $meta['og:image:width'], $meta['og:image:height'] );
					}
					return $meta;
				}
			);
		}

		foreach ( self::SEO_TAG_HTML as $hook => list( $row, $format ) ) {
			if ( array_key_exists( $row, $values ) ) {
				$value = (string) $values[ $row ];
				$tag   = '' === $value ? '' : sprintf( $format, in_array( $row, array( 'url', 'image' ), true ) ? esc_url( $value ) : esc_attr( $value ) );
				add_filter( $hook, static fn(): string => $tag );
			}
		}

		add_filter( 'the_seo_framework_meta_render_data', static fn( $tags ) => self::tsf_render_data( (array) $tags, $values ) );

		if ( ! empty( $values['noindex'] ) ) {
			add_filter( 'slim_seo_robots_index', '__return_false' );
			add_filter( 'wpseo_robots', static fn(): string => 'noindex, follow' );
			add_filter( 'seopress_titles_robots', static fn(): string => '<meta name="robots" content="noindex, follow" />' );
			add_filter(
				'rank_math/frontend/robots',
				static function ( $robots ): array {
					$robots          = (array) $robots;
					$robots['index'] = 'noindex';
					return $robots;
				}
			);
			add_filter(
				'aioseo_robots_meta',
				static function ( $robots ): array {
					$robots            = (array) $robots;
					$robots['noindex'] = 'noindex';
					return $robots;
				}
			);
		}

		// Rank Math builds its canonical at `wp`, before a BuddyNext route is resolved (its replacement variables
		// read it), and offers no later canonical filter; its public reset makes it read the filters above again.
		$rank_math_reset = array( 'RankMath\\Paper\\Paper', 'reset' );
		if ( array_key_exists( 'url', $values ) && is_callable( $rank_math_reset ) ) {
			call_user_func( $rank_math_reset );
		}

		$image = (string) ( $values['image'] ?? '' );
		if ( '' === $image ) {
			return;
		}
		// The hub page's image sizes do not describe the item's image.
		foreach ( array( 'slim_seo_open_graph_image_width', 'slim_seo_open_graph_image_height', 'slim_seo_open_graph_image_alt' ) as $hook ) {
			add_filter( $hook, '__return_empty_string' );
		}
		$alt = (string) ( $values['title'] ?? '' );
		// Added first, so the item's image leads Yoast's list ahead of the hub page's.
		add_filter(
			'wpseo_add_opengraph_images',
			static function ( $images ) use ( $image ) {
				if ( is_object( $images ) && method_exists( $images, 'add_image_by_url' ) ) {
					$images->add_image_by_url( $image );
				}
				return $images;
			}
		);
		foreach ( array( 'facebook', 'twitter' ) as $network ) {
			add_action(
				"rank_math/opengraph/{$network}/add_images",
				static function ( $images ) use ( $image, $alt, $network ): void {
					self::rank_math_add_image( $images, $image, $alt, $network );
				}
			);
		}
	}

	/**
	 * Put descriptor rows into The SEO Framework's render data (the_seo_framework_meta_render_data).
	 *
	 * Only tags it already prints are changed, so a tag the owner switched off in its settings stays off. A row
	 * with an empty value removes its tags (a not-found page's canonical). Added: the item's description where
	 * the hub page has none, and a noindex.
	 *
	 * @param array<string,mixed> $tags   Render data: tag id => { attributes, tag, content }.
	 * @param array<string,mixed> $values Descriptor rows.
	 * @return array<string,mixed>
	 */
	public static function tsf_render_data( array $tags, array $values ): array {
		foreach ( self::TSF_TAGS as $row => $ids ) {
			if ( ! array_key_exists( $row, $values ) ) {
				continue;
			}
			$value = (string) $values[ $row ];
			foreach ( $ids as $id => $attribute ) {
				if ( '' === $value ) {
					unset( $tags[ $id ] );
				} elseif ( isset( $tags[ $id ]['attributes'] ) ) {
					$tags[ $id ]['attributes'][ $attribute ] = $value;
				} elseif ( 'description' === $row && self::tsf_prints_set( $tags, $id ) ) {
					// It prints no description where the hub page has none; the item has its own.
					$tags[ $id ] = array(
						'attributes' => array(
							( str_starts_with( $id, 'og:' ) ? 'property' : 'name' ) => $id,
							'content' => $value,
						),
					);
				}
			}
		}

		$image = (string) ( $values['image'] ?? '' );
		if ( '' !== $image ) {
			// The hub page's images (and their sizes) give way to the item's own.
			$networks = array();
			foreach ( array_keys( $tags ) as $id ) {
				foreach ( array( 'og:image', 'twitter:image' ) as $prefix ) {
					if ( str_starts_with( (string) $id, $prefix ) ) {
						$networks[ $prefix ] = true;
						unset( $tags[ $id ] );
					}
				}
			}
			if ( isset( $networks['og:image'] ) ) {
				$tags['og:image:0'] = array(
					'attributes' => array(
						'property' => 'og:image',
						'content'  => $image,
					),
				);
			}
			if ( isset( $networks['twitter:image'] ) ) {
				$tags['twitter:image'] = array(
					'attributes' => array(
						'name'    => 'twitter:image',
						'content' => $image,
					),
				);
			}
		}

		if ( ! empty( $values['noindex'] ) ) {
			$tags['robots'] = array(
				'attributes' => array(
					'name'    => 'robots',
					'content' => 'noindex, follow',
				),
			);
		}
		return $tags;
	}

	/**
	 * Does The SEO Framework print the tag set this tag id belongs to (description always; og: and twitter: only
	 * when the owner left those sets on)?
	 *
	 * @param array<string,mixed> $tags Render data.
	 * @param string              $id   Tag id.
	 * @return bool
	 */
	private static function tsf_prints_set( array $tags, string $id ): bool {
		$set = strstr( $id, ':', true );
		if ( false === $set ) {
			return true;
		}
		foreach ( array_keys( $tags ) as $key ) {
			if ( str_starts_with( (string) $key, $set . ':' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Print BuddyNext's head tags without repeating one another plugin printed.
	 *
	 * An SEO plugin BuddyNext has no filters for prints its own canonical, description and social tags; a second
	 * copy of any of them leaves search engines and link previews to guess. The head is held from its first
	 * callback to its last, so every tag is seen whichever priority printed it, and each of BuddyNext's tags
	 * whose name is already there is left out. What other plugins printed is never changed. Without another
	 * plugin the head is exactly what BuddyNext printed.
	 *
	 * @param callable|null $printer Prints tags, one per line; null only asks for the hold (a noindex check).
	 * @return void
	 */
	private static function print_in_head( ?callable $printer ): void {
		if ( null !== $printer ) {
			self::$head_prints[] = $printer;
		}
		if ( self::$head_hooked ) {
			return;
		}
		self::$head_hooked = true;

		$level = 0;
		$own   = '';
		add_action(
			'wp_head',
			static function () use ( &$level ): void {
				$level = ob_start() ? ob_get_level() : 0;
			},
			PHP_INT_MIN
		);
		add_action(
			'wp_head',
			static function () use ( &$own ): void {
				ob_start();
				foreach ( self::$head_prints as $printer ) {
					$printer();
				}
				$own = (string) ob_get_clean();
				echo $own; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- tags escaped in print_tags().
			},
			1
		);
		add_action(
			'wp_head',
			static function () use ( &$level, &$own ): void {
				// A buffer opened inside the head and left open is not ours to close: the head stays as printed.
				if ( 0 === $level || ob_get_level() !== $level ) {
					return;
				}
				echo self::without_repeated_tags( (string) ob_get_clean(), $own, self::$noindex, self::$canonical ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the head as printed, less BuddyNext's repeated tags.
			},
			PHP_INT_MAX
		);
	}

	/**
	 * The head with each of BuddyNext's tags whose name another plugin already printed left out.
	 *
	 * @param string $head      The whole head as printed.
	 * @param string $own       BuddyNext's tags, as they appear in $head.
	 * @param bool   $noindex   The page must not be indexed: a robots tag saying so is added when none does.
	 * @param string $canonical The page's canonical, added when the head has none.
	 * @return string
	 */
	public static function without_repeated_tags( string $head, string $own, bool $noindex = false, string $canonical = '' ): string {
		$at     = '' === $own ? false : strpos( $head, $own );
		$others = false === $at ? $head : substr_replace( $head, '', $at, strlen( $own ) );
		$taken  = array();
		preg_match_all( '/<(?:meta|link)\b[^>]*>/i', $others, $found );
		foreach ( $found[0] as $tag ) {
			$name = self::tag_name( $tag );
			if ( '' !== $name ) {
				$taken[ $name ][] = $tag;
			}
		}

		$kept = '';
		foreach ( preg_split( '/(?<=\n)/', $own, -1, PREG_SPLIT_NO_EMPTY ) as $line ) {
			if ( ! isset( $taken[ self::tag_name( $line ) ] ) ) {
				$kept .= $line;
			}
		}
		if ( $noindex && ! preg_grep( '/noindex/i', $taken['robots'] ?? array() ) ) {
			$kept .= "<meta name=\"robots\" content=\"noindex, follow\" />\n";
		}
		if ( '' !== $canonical && ! isset( $taken['canonical'] ) && ! preg_match( '/rel=["\']?canonical/i', $own ) ) {
			$kept .= sprintf( "<link rel=\"canonical\" href=\"%s\" />\n", esc_url( $canonical ) );
		}

		if ( false === $at ) {
			return $head . $kept;
		}
		return substr_replace( $head, $kept, $at, strlen( $own ) );
	}

	/**
	 * The name a head tag is known by: 'canonical', or a meta tag's property or name ('og:title', 'description').
	 *
	 * @param string $tag One tag.
	 * @return string '' for any other tag.
	 */
	private static function tag_name( string $tag ): string {
		if ( preg_match( '/^\s*<link\b[^>]*\brel\s*=\s*["\']?canonical\b/i', $tag ) ) {
			return 'canonical';
		}
		if ( preg_match( '/^\s*<meta\b[^>]*\b(?:property|name)\s*=\s*["\']([^"\']+)["\']/i', $tag, $match ) ) {
			return strtolower( $match[1] );
		}
		return '';
	}

	/**
	 * Add one image URL to Rank Math's list for a network.
	 *
	 * Rank Math drops a URL it adds itself unless it ends in an image extension (a Gravatar or a signed media
	 * link has none); a URL returned from its image filter skips that check. The filter is attached only around
	 * this one add, so the hub page's own image is left as Rank Math found it.
	 *
	 * @param object $images  Rank Math's image list for the network.
	 * @param string $url     Image URL.
	 * @param string $alt     Alt text, or '' to keep Rank Math's.
	 * @param string $network facebook or twitter.
	 * @return void
	 */
	private static function rank_math_add_image( $images, string $url, string $alt, string $network ): void {
		if ( ! is_object( $images ) || ! method_exists( $images, 'add_image' ) ) {
			return;
		}
		$url_filter = static fn(): string => $url;
		$alt_filter = static fn( $attachment ) => is_array( $attachment ) && '' !== $alt ? array( 'alt' => $alt ) + $attachment : $attachment;
		add_filter( "rank_math/opengraph/{$network}/image", $url_filter );
		add_filter( "rank_math/opengraph/{$network}/image_array", $alt_filter );
		$images->add_image();
		remove_filter( "rank_math/opengraph/{$network}/image", $url_filter );
		remove_filter( "rank_math/opengraph/{$network}/image_array", $alt_filter );
	}

	/**
	 * Set the document title through core's document_title_parts: the page's own title, and the Community Name
	 * as the site half when the owner set one that differs from the WordPress Site Title.
	 *
	 * @param string $title     The page's own title, or '' to keep WordPress's.
	 * @param bool   $not_found Drop the "Page N" part: not "Page not found - Page 50".
	 * @return void
	 */
	private static function claim_document_title( string $title, bool $not_found ): void {
		$community = buddynext_site_name();
		$site      = (string) get_bloginfo( 'name' );
		add_filter(
			'document_title_parts',
			static function ( array $parts ) use ( $title, $not_found, $community, $site ): array {
				if ( '' !== $title ) {
					$parts['title'] = $title;
					if ( $not_found ) {
						unset( $parts['page'] );
					}
					// As the static front page WordPress titles the root "Site - Tagline"; a hub there reads
					// "Hub - Site" like every other community page (card 10343760220).
					if ( is_front_page() ) {
						$parts['site'] = $site;
						unset( $parts['tagline'] );
					}
				}
				if ( '' !== $community && $site !== $community ) {
					$parts['site'] = $community;
				}
				return $parts;
			},
			self::TITLE_PRIORITY
		);
	}

	/**
	 * The community's own description: the owner's community description, else the site tagline.
	 *
	 * @return string Prepared for a meta tag; '' when neither is set.
	 */
	public static function site_description(): string {
		$about = (string) get_option( 'buddynext_description', '' );
		return self::prepare_description( '' !== trim( $about ) ? $about : (string) get_bloginfo( 'description' ) );
	}

	/**
	 * Reduce a candidate image to one a social scraper can actually fetch.
	 *
	 * Rejects `data:` URIs (BuddyNext's generated letter-avatars), protocol-
	 * relative and relative URLs, and anything that is not http(s). Returns ''
	 * when nothing usable remains, which is the signal for the caller to fall
	 * further down its ladder — and for the Twitter card to stay `summary`.
	 *
	 * @param string $url Candidate image URL.
	 * @return string An absolute http(s) URL, or ''.
	 */
	public static function sanitize_image( string $url ): string {
		$url = trim( $url );
		if ( '' === $url ) {
			return '';
		}

		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return '';
		}

		if ( '' === (string) wp_parse_url( $url, PHP_URL_HOST ) ) {
			return '';
		}

		/*
		 * SVG is a valid image everywhere except the place this URL is going.
		 * Facebook, LinkedIn and X all reject image/svg+xml for og:image and
		 * render the card with no image at all — so an SVG site logo fetches
		 * 200 and still produces exactly the blank card this class exists to
		 * prevent. Reject it here so the ladder keeps walking to a raster.
		 */
		$path = strtolower( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		if ( '.svg' === substr( $path, -4 ) || '.svgz' === substr( $path, -5 ) ) {
			return '';
		}

		return $url;
	}

	/**
	 * Resolve the first usable image from a candidate ladder.
	 *
	 * @param array<int,string> $candidates Ordered candidate URLs.
	 * @return string First candidate that survives sanitisation, or ''.
	 */
	public static function first_usable_image( array $candidates ): string {
		foreach ( $candidates as $candidate ) {
			$usable = self::sanitize_image( (string) $candidate );
			if ( '' !== $usable ) {
				return $usable;
			}
		}

		return '';
	}

	/**
	 * The site-wide fallback image.
	 *
	 * Walks what a WordPress site is known to have before giving up: the site
	 * icon, then the custom logo. A blank card is the one outcome worth
	 * avoiding — the whole point of this class is that a shared BuddyNext link
	 * never renders as a bare URL — so the ladder uses everything available
	 * rather than assuming the owner set a site icon (many have not).
	 *
	 * @return string Absolute URL or ''.
	 */
	public static function site_image(): string {
		$candidates = array( (string) get_site_icon_url( 512 ) );

		$logo_id = (int) get_theme_mod( 'custom_logo' );
		if ( $logo_id > 0 ) {
			$logo = wp_get_attachment_image_url( $logo_id, 'full' );
			if ( is_string( $logo ) ) {
				$candidates[] = $logo;
			}
		}

		// Last resort, and the reason no BuddyNext card is ever imageless: the
		// plugin's own 512px PWA icon. Always present, always raster, so a site
		// with no site icon and an SVG logo (a common pairing) still shares with
		// an image instead of a bare link.
		$candidates[] = BUDDYNEXT_URL . 'assets/images/pwa/icon-512.png';

		/**
		 * Filter BuddyNext's fallback social image.
		 *
		 * Used when a surface has no image of its own. Supply a branded default
		 * here so shared links never fall back to no image at all.
		 *
		 * @since 1.1.3
		 *
		 * @param string $url Fallback image URL (site icon, then custom logo).
		 */
		return self::sanitize_image( (string) apply_filters( 'buddynext_head_meta_image', self::first_usable_image( $candidates ) ) );
	}

	/**
	 * The community's display name — the last-resort title for any surface.
	 *
	 * Delegates to buddynext_site_name(), the single source of truth for the
	 * community name (owner-set Community Name, falling back to the site title),
	 * so the social-card title cannot drift from the name shown everywhere else.
	 *
	 * @return string
	 */
	public static function community_name(): string {
		return buddynext_site_name();
	}

	/**
	 * Truncate a description to the social-card budget.
	 *
	 * @param string $text  Raw text (may contain HTML).
	 * @param bool   $plain True when the text is member-typed plain text (a post): tags are kept, so
	 *                      "I <3 this -> great" survives. Other surfaces (owner descriptions) are stripped.
	 * @return string Plain, collapsed, truncated text.
	 */
	public static function prepare_description( string $text, bool $plain = false ): string {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $plain ? $text : wp_strip_all_tags( $text ) ) );
		if ( '' === $text ) {
			return '';
		}

		if ( function_exists( 'mb_strlen' ) && mb_strlen( $text ) > self::DESCRIPTION_MAX ) {
			return rtrim( mb_substr( $text, 0, self::DESCRIPTION_MAX - 1 ) ) . '…';
		}

		if ( strlen( $text ) > self::DESCRIPTION_MAX ) {
			return rtrim( substr( $text, 0, self::DESCRIPTION_MAX - 1 ) ) . '…';
		}

		return $text;
	}

	/**
	 * Print the head tags for a descriptor.
	 *
	 * @param array<string,mixed> $d Surface descriptor.
	 * @return void
	 */
	private static function print_tags( array $d ): void {
		$url  = self::canonical_url( $d );
		$type = (string) ( $d['type'] ?? 'website' );

		/*
		 * Nothing ships blank. Every element below has a known site-level
		 * source, so a surface that fails to describe one still produces a
		 * complete card rather than a bare URL: the community name always
		 * exists, and the tagline is WordPress's own one-line description of
		 * the site. A half-filled card is the failure this class exists to
		 * prevent.
		 */
		$title = trim( (string) ( $d['title'] ?? '' ) );
		if ( '' === $title ) {
			$title = self::community_name();
		}

		$plain       = ! empty( $d['plain_text'] );
		$description = self::prepare_description( (string) ( $d['description'] ?? '' ), $plain );
		if ( $plain ) {
			// esc_attr() keeps a valid entity as it is, so a typed "&amp;" would read "&" in the tag:
			// member text has its ampersands encoded first, then esc_attr() does the rest, once.
			$description = str_replace( '&', '&amp;', $description );
			$title       = str_replace( '&', '&amp;', $title );
		}
		if ( '' === $description ) {
			// The community description is the owner's public "about this
			// community" copy — the right thing to show even on a private
			// community, where it is exactly what a login-gated card should say.
			$description = self::site_description();
		}

		/*
		 * The image survives only if a scraper could fetch it — see the class
		 * docblock. Everything below keys off $image, never off the raw input.
		 *
		 * A surface that proposed nothing, or proposed something unusable, falls
		 * back to the site ladder so no card ships imageless. That fallback is a
		 * logo or icon, not content, so it does NOT earn the wide card: a square
		 * logo stretched into summary_large_image looks broken, while `summary`
		 * renders it as the small thumbnail it is.
		 */
		$image      = self::sanitize_image( (string) ( $d['image'] ?? '' ) );
		$is_content = '' !== $image;
		if ( ! $is_content ) {
			$image = self::site_image();
		}

		if ( ! self::core_prints_canonical() ) {
			printf( "<link rel=\"canonical\" href=\"%s\" />\n", esc_url( $url ) );
		}

		if ( '' !== $description ) {
			printf( "<meta name=\"description\" content=\"%s\" />\n", esc_attr( $description ) );
		}

		printf( "<meta property=\"og:type\" content=\"%s\" />\n", esc_attr( $type ) );
		printf( "<meta property=\"og:url\" content=\"%s\" />\n", esc_url( $url ) );
		printf( "<meta property=\"og:site_name\" content=\"%s\" />\n", esc_attr( buddynext_site_name() ) );

		if ( '' !== $title ) {
			printf( "<meta property=\"og:title\" content=\"%s\" />\n", esc_attr( $title ) );
		}
		if ( '' !== $description ) {
			printf( "<meta property=\"og:description\" content=\"%s\" />\n", esc_attr( $description ) );
		}
		if ( '' !== $image ) {
			printf( "<meta property=\"og:image\" content=\"%s\" />\n", esc_url( $image ) );
		}

		foreach ( (array) ( $d['extra'] ?? array() ) as $property => $content ) {
			if ( '' === (string) $content ) {
				continue;
			}
			printf(
				"<meta property=\"%s\" content=\"%s\" />\n",
				esc_attr( (string) $property ),
				esc_attr( (string) $content )
			);
		}

		// Card type follows the image that SURVIVED and where it came from, so we
		// never promise a large image we cannot deliver — nor stretch a logo.
		// X reads the title, description and image from the og: tags above.
		printf(
			"<meta name=\"twitter:card\" content=\"%s\" />\n",
			esc_attr( $is_content ? 'summary_large_image' : 'summary' )
		);
	}

	/**
	 * The canonical URL for a surface descriptor.
	 *
	 * A hub set as the static front page lives at the site root; its own slug
	 * 301s back there, so the canonical is the root (card 10343760220). Page N
	 * of a list is its own canonical (/members/page/2/), as on any WordPress
	 * archive; pointing it at page 1 would tell search engines to drop it.
	 *
	 * @param array<string,mixed> $d Surface descriptor.
	 * @return string
	 */
	public static function canonical_url( array $d ): string {
		$url = is_front_page() ? home_url( '/' ) : (string) ( $d['url'] ?? '' );

		// Page N of the list being viewed. A profile tab's descriptor is the profile
		// itself, so /members/x/ + page/2/ named a page that does not exist (the
		// Articles tab's page 2 pointed search engines at a 404). When the request
		// sits under the descriptor's address (the list itself or a tab of it) the
		// request path is the base; otherwise (an alias) the descriptor stays the
		// base. Query args are left off, as on page 1.
		$paged = (int) get_query_var( 'paged', 0 );
		if ( $paged > 1 && '' !== $url ) {
			$here = PageRouter::current_url();
			$base = str_starts_with( $here, trailingslashit( strtok( $url, '?#' ) ) ) ? $here : $url;
			$url  = PageRouter::page_url( $base, $paged );
		}
		return $url;
	}

	/**
	 * Will WordPress core print the canonical tag for this page?
	 *
	 * Core's rel_canonical() prints only on a singular view with a real queried object, and reads this surface's
	 * URL through the get_canonical_url filter registered in emit().
	 *
	 * @return bool
	 */
	private static function core_prints_canonical(): bool {
		return is_singular() && get_queried_object_id() > 0 && false !== has_action( 'wp_head', 'rel_canonical' );
	}

	/**
	 * Reset the emitted guard. Test seam only.
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$emitted     = false;
		self::$head_prints = array();
		self::$head_hooked = false;
		self::$noindex     = false;
		self::$canonical   = '';
	}
}
