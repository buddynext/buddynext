<?php
/**
 * Per-surface social descriptors for every shareable BuddyNext page.
 *
 * Each hub describes itself here and hands the descriptor to {@see HeadMeta},
 * which owns the rendering and the image contract. Adding a surface means
 * adding a case below — never a second head emitter.
 *
 * Privacy is an input, not an afterthought. A secret or private space, and any
 * surface while the community is private, describes itself generically: a
 * scraper must never be handed a description or image that the same visitor
 * could not load the page to see. Indexing is left to WordPress and the SEO
 * plugin: a page a guest cannot open answers with a login redirect or a 404,
 * which already keeps it out of search engines.
 *
 * @package BuddyNext\Core
 * @since   1.1.3
 */

declare( strict_types=1 );

namespace BuddyNext\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Builds and registers the head descriptor for the current BuddyNext surface.
 */
final class SurfaceMeta {

	/**
	 * Describe the current surface and hand it to HeadMeta.
	 *
	 * Called from PageRouter::dispatch_hub_template() once the hub and its
	 * context are resolved and every access gate has passed, but before
	 * wp_head() runs. Every hub is described: one it has no richer card for
	 * gets the community description under its own title and address.
	 *
	 * @param string              $hub            Active hub key.
	 * @param array<string,mixed> $context        Hub context from build_hub_context().
	 * @param string              $document_title The hub's browser tab title ("Notifications (3)").
	 * @return void
	 */
	public static function register( string $hub, array $context, string $document_title = '' ): void {
		// The single-post permalink has its own richer descriptor (article type,
		// author, timestamps) emitted by Feed\SinglePostMeta.
		if ( 'post' === $hub ) {
			return;
		}

		$descriptor = self::describe( $hub, $context );
		if ( empty( $descriptor ) ) {
			$descriptor = self::describe_directory( '' !== $document_title ? $document_title : self::community_name(), PageRouter::current_url() );
		}

		// A private community is login-only: never feed scrapers a description
		// or image from behind that gate.
		if ( PrivateCommunity::is_enabled() ) {
			$descriptor['description'] = '';
			// Drop any content imagery; HeadMeta supplies the site fallback.
			$descriptor['image'] = '';
		}

		$descriptor += array( 'hub' => $hub );
		if ( '' !== $document_title ) {
			$descriptor += array( 'document_title' => $document_title );
		}

		HeadMeta::emit( $descriptor );
	}

	/**
	 * Build the descriptor for a hub.
	 *
	 * @param string              $hub     Active hub key.
	 * @param array<string,mixed> $context Hub context.
	 * @return array<string,mixed> Descriptor, or [] when the surface is not describable.
	 */
	private static function describe( string $hub, array $context ): array {
		switch ( $hub ) {
			case 'spaces':
				$space_id = (int) ( $context['space_id'] ?? 0 );
				return $space_id > 0
					? self::describe_space( $space_id )
					: self::describe_directory(
						__( 'Spaces', 'buddynext' ),
						PageRouter::hub_url( 'buddynext_slug_spaces', 'buddynext_page_spaces' )
					);

			case 'people':
				$user_id = (int) ( $context['user_id'] ?? 0 );
				return $user_id > 0
					? self::describe_member( $user_id )
					: self::describe_directory(
						__( 'Members', 'buddynext' ),
						PageRouter::hub_url( 'buddynext_slug_people', 'buddynext_page_people' )
					);

			case 'feed':
				return self::describe_feed();

			// Personal, login-only surfaces: describable only as generic stubs so
			// a stray share cannot surface someone's inbox.
			case 'messages':
			case 'notifications':
				return array(
					'url'   => home_url( add_query_arg( array() ) ),
					'title' => self::community_name(),
				);
		}

		return array();
	}

	/**
	 * Describe the activity hub and its sub-surfaces.
	 *
	 * The feed hub is several distinct pages behind one hub key — the explore
	 * deck, a hashtag, a search — and they are shared as different things. A
	 * bare community name for all of them makes both the browser tab and the
	 * shared card useless for telling them apart.
	 *
	 * @return array<string,mixed>
	 */
	private static function describe_feed(): array {
		$action  = (string) get_query_var( 'bn_activity_action', '' );
		$hashtag = \BuddyNext\Hashtags\HashtagService::slug_from_request();

		if ( 'hashtag' === $action && '' !== $hashtag ) {
			// A hashtag page is its own item, not the activity hub page it is served from.
			/* translators: %s: hashtag without the leading hash. */
			$label = sprintf( __( '#%s', 'buddynext' ), $hashtag );
			return array(
				'item'           => true,
				'document_title' => $label,
			) + self::describe_directory( $label, PageRouter::hashtag_feed_url( $hashtag ) );
		}

		if ( 'search' === $action ) {
			// A search results page is not a shareable entity: one canonical for every query,
			// and kept out of search engines, as WordPress core does for its own search results
			// (wp_robots_noindex_search): each query is a thin page and a crawl trap.
			HeadMeta::force_noindex();
			return array(
				'url'   => PageRouter::activity_url() . 'search/',
				'title' => __( 'Search', 'buddynext' ),
			);
		}

		$label = 'explore' === $action
			? __( 'Explore', 'buddynext' )
			: __( 'Activity', 'buddynext' );

		// A sub-page (explore, leaderboard, ...) is its own canonical. Pointing it at
		// the hub root was wrong everywhere, and when the hub is the static front
		// page that root 301s home (card 10343760220).
		$url = '' !== $action
			? PageRouter::activity_url() . rawurlencode( $action ) . '/'
			: PageRouter::activity_url();

		return self::describe_directory( $label, $url );
	}

	/**
	 * Describe a single space.
	 *
	 * @param int $space_id Space ID.
	 * @return array<string,mixed>
	 */
	private static function describe_space( int $space_id ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$space = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT name, description, type, avatar_url, cover_image_url
				FROM {$wpdb->prefix}bn_spaces WHERE id = %d LIMIT 1",
				$space_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! $space ) {
			return array();
		}

		$name = (string) $space['name'];
		$type = (string) $space['type'];

		// A SECRET space the current viewer cannot see must not be described at
		// all — not its name, not its existence. Its whole model is that a stranger
		// cannot confirm it is there; naming it in og:/twitter: tags (which
		// link-preview crawlers scrape) breaks that even when the visible body says
		// only "invite no longer valid". A member, or someone holding a valid
		// unlocked invite, passes can_view_space and gets the normal card below.
		// Private spaces are exempt: their name is already public in the directory
		// and search, so a not-viewable private space keeps the name + generic
		// description it has always had.
		$space['id'] = $space_id;
		$types       = \BuddyNext\Spaces\SpaceTypeRegistry::instance();
		if ( $types->is_hidden_from_non_members( $type )
			&& ! \BuddyNext\Spaces\SpaceVisibility::can_view_space( $space, get_current_user_id() ) ) {
			return array(
				'url'   => PageRouter::space_url( $space_id ),
				'title' => self::community_name(),
			);
		}

		// Private and secret spaces exist, and their NAME is already on the
		// membership screens, but their description and imagery are not public
		// property. A guest sees only the join page, so it needs no robots rule.
		$is_restricted = $types->content_requires_membership( $type );

		if ( $is_restricted ) {
			/* translators: %s: space name. */
			$description = sprintf( __( '%s is a private space.', 'buddynext' ), $name );
		} else {
			$description = (string) $space['description'];
		}

		$image = $is_restricted
			? ''
			: HeadMeta::first_usable_image(
				array(
					(string) $space['cover_image_url'],
					(string) $space['avatar_url'],
				)
			);

		return array(
			'url'         => PageRouter::space_url( $space_id ),
			'title'       => $name,
			'item'        => true,
			'public'      => ! $is_restricted,
			'type'        => 'website',
			'description' => $description,
			'image'       => $image,
		);
	}

	/**
	 * Describe a single member profile.
	 *
	 * Deliberately does NOT pull profile-field values (bio, headline, location):
	 * those carry per-field visibility that only a viewer-aware read can honour,
	 * and a scraper is the least authenticated viewer there is. The card leads
	 * with the member's name and the community, which is what a shared profile
	 * link is for. Wiring a visibility-filtered headline into the description is
	 * tracked as a follow-up.
	 *
	 * @param int $user_id Member ID.
	 * @return array<string,mixed>
	 */
	private static function describe_member( int $user_id ): array {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return array();
		}

		$name = (string) $user->display_name;

		// A profile a logged-out visitor cannot see, or whose owner opted out of
		// search engines, is kept out of the index (PrivacyService::profile_is_indexable()).
		if ( ! buddynext_service( 'privacy' )->profile_is_indexable( $user_id ) ) {
			HeadMeta::force_noindex();
		}

		return array(
			'url'         => PageRouter::profile_url( $user_id ),
			'title'       => $name,
			'item'        => true,
			'public'      => true,
			'type'        => 'profile',
			/* translators: 1: member display name, 2: community name. */
			'description' => sprintf( __( '%1$s on %2$s.', 'buddynext' ), $name, self::community_name() ),
			// The cover first, like a space card, but only when a logged-out
			// visitor may view the profile: a locked profile shows strangers no
			// cover, and a link scraper is a stranger. A generated letter-avatar is
			// a data: URI and is dropped by the image contract, falling through to
			// the site image.
			'image'       => HeadMeta::first_usable_image(
				array(
					buddynext_service( 'privacy' )->can_view_profile( 0, $user_id )
						? ( new \BuddyNext\Profile\AvatarService() )->get_cover_url( $user_id )
						: '',
					buddynext_service( 'avatars' )->stored_avatar( $user_id ),
					(string) get_avatar_url( $user_id, array( 'size' => 512 ) ),
				)
			),
		);
	}

	/**
	 * Describe a directory / hub landing surface.
	 *
	 * @param string $label Human label for the surface.
	 * @param string $url   Canonical URL.
	 * @return array<string,mixed>
	 */
	private static function describe_directory( string $label, string $url ): array {
		return array(
			'url'         => $url,
			// The BARE label, never "Label - Community". WordPress appends the
			// site name to the document title itself, so composing it here
			// produced "Members - BuddyNext - BuddyNext" in the browser tab and
			// in search results. og:site_name already carries the community name
			// for the social card, so the bare label is correct on both surfaces.
			'title'       => $label,
			/**
			 * Filter the description of BuddyNext hub pages (the community description by default).
			 *
			 * @param string $description Community description (Settings > General).
			 */
			'description' => (string) apply_filters( 'buddynext_meta_description', (string) get_option( 'buddynext_description', '' ) ),
			'type'        => 'website',
		);
	}

	/**
	 * The community's display name (delegated - HeadMeta owns the source).
	 *
	 * @return string
	 */
	private static function community_name(): string {
		return HeadMeta::community_name();
	}
}
