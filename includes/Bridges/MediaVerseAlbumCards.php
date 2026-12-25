<?php
/**
 * The feed card of a public WPMediaVerse album.
 *
 * One `album` card per public album, made when its first items arrive. The card stores the album
 * id and nothing derived from it: the title, the cover and the item count are read at render for
 * the viewer, so a renamed, narrowed or emptied album never prints what it used to be. Later
 * additions refresh the card instead of making another, narrowing the album withdraws the card
 * (widening restores it), and deleting the album removes BuddyNext's card only. BuddyNext never
 * deletes MediaVerse content.
 *
 * @package BuddyNext\Bridges
 * @since   1.3.1
 */

declare( strict_types=1 );

namespace BuddyNext\Bridges;

use BuddyNext\Feed\IntegrationActivity;
use BuddyNext\Media\MediaClient;

defined( 'ABSPATH' ) || exit;

/**
 * Publishes, refreshes, withdraws and renders the album card.
 */
class MediaVerseAlbumCards {

	/**
	 * The card's post type and the link_meta key that holds the album id.
	 */
	public const TYPE = 'album';

	/**
	 * Post meta key MediaVerse keeps an album's privacy in (AlbumService::PRIVACY_META).
	 */
	private const PRIVACY_META = '_mvs_privacy';

	/**
	 * Hook the album card.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'mvs_album_items_added', array( $this, 'on_items_added' ), 10, 4 );
		add_action( 'mvs_album_deleted', array( $this, 'on_album_deleted' ) );
		// MediaVerse has no album-privacy hook; its set_privacy() writes this post meta.
		add_action( 'added_post_meta', array( $this, 'on_privacy_meta' ), 10, 4 );
		add_action( 'updated_post_meta', array( $this, 'on_privacy_meta' ), 10, 4 );

		add_filter( 'buddynext_render_post_body_album', array( $this, 'render_feed_card' ), 10, 2 );
		add_filter( 'buddynext_integration_card_preview', array( $this, 'explore_card_preview' ), 10, 2 );
		add_filter( 'buddynext_card_live', array( $this, 'live_cards' ), 10, 4 );
		add_filter(
			'buddynext_integration_card_types',
			static function ( array $types ): array {
				$types[ self::TYPE ] = array(
					'label' => __( 'Album', 'buddynext' ),
					'icon'  => 'image',
				);
				return $types;
			}
		);
	}

	/**
	 * Items were added to an album: make its card on the first, refresh it after.
	 *
	 * An import that passes `announce => false` never reaches here, and a non-public album
	 * is never announced.
	 *
	 * @param int   $album_id  Album post id.
	 * @param int   $actor_id  Member who added the items (unused: the card is the owner's).
	 * @param int[] $media_ids Items added (unused).
	 * @param int   $added     How many were added (unused).
	 * @return void
	 */
	public function on_items_added( $album_id, $actor_id = 0, $media_ids = array(), $added = 0 ): void {
		unset( $actor_id, $media_ids, $added );
		$album_id = (int) $album_id;
		$albums   = MediaClient::albums();
		if ( $album_id <= 0 || ! is_object( $albums ) || ! buddynext_integration_enabled( 'media', 'feed' ) || ! $this->is_public_album( $album_id ) ) {
			return;
		}

		$meta = array( 'album_id' => $album_id );
		if ( IntegrationActivity::has_card_by_meta( self::TYPE, 'album_id', $album_id ) ) {
			IntegrationActivity::refresh_by_meta( self::TYPE, 'album_id', $album_id, $meta );
			return;
		}

		$owner = (int) get_post_field( 'post_author', $album_id );
		$url   = (string) get_permalink( $album_id );
		if ( $owner <= 0 || '' === $url ) {
			return;
		}
		IntegrationActivity::publish(
			$owner,
			__( 'created an album', 'buddynext' ),
			$url,
			(string) get_post_field( 'post_title', $album_id ), // Lets every surface read "<name> created an album" over the album's name.
			self::TYPE,
			'',
			0,
			$meta + array( 'notify_space' => false ),
			(string) get_post_field( 'post_date_gmt', $album_id ) // The card is as old as the album, so an imported album keeps its place in the feed.
		);
	}

	/**
	 * An album was deleted in MediaVerse: its card goes, nothing else.
	 *
	 * @param int $album_id Album post id.
	 * @return void
	 */
	public function on_album_deleted( $album_id ): void {
		IntegrationActivity::remove_by_meta( self::TYPE, 'album_id', (int) $album_id );
	}

	/**
	 * An album's privacy was written: narrowing withdraws the card, widening restores it.
	 *
	 * @param int    $meta_id    Meta row id (unused).
	 * @param int    $post_id    Post the meta belongs to.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value New value.
	 * @return void
	 */
	public function on_privacy_meta( $meta_id, $post_id, $meta_key, $meta_value ): void {
		if ( self::PRIVACY_META !== $meta_key || 'mvs_album' !== get_post_type( (int) $post_id ) ) {
			return;
		}
		if ( 'public' === (string) $meta_value ) {
			IntegrationActivity::restore_by_meta( self::TYPE, 'album_id', (int) $post_id );
		} else {
			IntegrationActivity::withdraw_by_meta( self::TYPE, 'album_id', (int) $post_id );
		}
	}

	/**
	 * The single rule for a photo that arrived through an album: it is the album's, not a post of its own.
	 *
	 * A public album announces itself as one card, so each photo added to it gets no separate
	 * photo post. The owner may reverse this by returning false from `buddynext_album_item_gets_own_card`.
	 *
	 * @param int $media_id Media id.
	 * @return bool True when the photo sits in a public album and so gets no card of its own.
	 */
	public static function photo_belongs_to_public_album( int $media_id ): bool {
		$albums = MediaClient::albums();
		if ( $media_id <= 0 || ! is_object( $albums ) || ! method_exists( $albums, 'album_of' ) ) {
			return false;
		}
		$album_id = (int) $albums->album_of( $media_id );
		if ( $album_id <= 0 || 'public' !== (string) $albums->get_privacy( $album_id ) ) {
			return false;
		}

		/**
		 * Whether a photo added through a public album also gets its own feed post.
		 *
		 * @since 1.3.1
		 *
		 * @param bool $own_card Default false: the album's card stands for its photos.
		 * @param int  $media_id Media id.
		 * @param int  $album_id Album post id.
		 */
		return ! (bool) apply_filters( 'buddynext_album_item_gets_own_card', false, $media_id, $album_id );
	}

	/**
	 * Whether this viewer may see an album's title, cover and count.
	 *
	 * The card only exists for a public album, so this only differs for a card that outlived a
	 * narrowing the withdraw hook missed: then nobody but the owner gets anything.
	 *
	 * @param int $album_id Album post id.
	 * @param int $viewer   Viewer (0 = guest).
	 * @return bool
	 */
	private function may_see( int $album_id, int $viewer ): bool {
		$albums = MediaClient::albums();
		if ( ! is_object( $albums ) || 'mvs_album' !== get_post_type( $album_id ) ) {
			return false;
		}
		return 'public' === (string) $albums->get_privacy( $album_id )
			|| ( $viewer > 0 && (int) get_post_field( 'post_author', $album_id ) === $viewer );
	}

	/**
	 * Whether an album is published and public.
	 *
	 * @param int $album_id Album post id.
	 * @return bool
	 */
	private function is_public_album( int $album_id ): bool {
		$albums = MediaClient::albums();
		return is_object( $albums )
			&& 'mvs_album' === get_post_type( $album_id )
			&& 'publish' === get_post_status( $album_id )
			&& 'public' === (string) $albums->get_privacy( $album_id );
	}

	/**
	 * Live title, count and cover of the album cards on a page, for the viewer: one prime for all of them.
	 *
	 * @param array<int,array> $answers Earlier answers.
	 * @param string           $type    Card type.
	 * @param array<int,array> $cards   Post id => stored link meta.
	 * @param int              $viewer  Viewer (0 = guest).
	 * @return array<int,array>
	 */
	public function live_cards( array $answers, string $type, array $cards, int $viewer = 0 ): array {
		$albums = MediaClient::albums();
		if ( self::TYPE !== $type || ! is_object( $albums ) ) {
			return $answers;
		}

		$allowed = array();
		foreach ( $cards as $post_id => $meta ) {
			$album_id = (int) ( $meta['album_id'] ?? 0 );
			if ( $album_id > 0 && $this->may_see( $album_id, $viewer ) ) {
				$allowed[ (int) $post_id ] = $album_id;
			}
		}
		if ( array() === $allowed ) {
			return $answers;
		}

		// One prime for the page; the count and the cover below read its request cache.
		$albums->prime_list( array_values( $allowed ), $viewer );

		foreach ( $allowed as $post_id => $album_id ) {
			$answer = array(
				'title'       => get_the_title( $album_id ),
				'url'         => (string) get_permalink( $album_id ),
				'object_type' => self::TYPE,
				'object_id'   => $album_id,
			);
			$count  = (int) $albums->viewable_item_count( $album_id, $viewer );
			if ( $count > 0 ) {
				$answer['facts'] = array(
					array(
						'icon' => 'image',
						/* translators: %d: number of items in the album. */
						'text' => sprintf( _n( '%d item', '%d items', $count, 'buddynext' ), $count ),
					),
				);
			}
			$cover = (string) $albums->get_cover_url( $album_id );
			if ( '' !== $cover ) {
				$answer['image'] = $cover;
			}
			$answers[ $post_id ] = $answer;
		}

		return $answers;
	}

	/**
	 * The album card in the feed: the shared bridge block, nothing album-specific.
	 *
	 * @param string              $html Incoming HTML (unused; the first renderer).
	 * @param array<string,mixed> $args Post-body args.
	 * @return string
	 */
	public function render_feed_card( $html, $args ): string {
		unset( $html );
		return IntegrationActivity::render_bridge_card( is_array( $args ) ? $args : array() );
	}

	/**
	 * Explore's album card: no stored title, so it reads the same live answer for the viewer.
	 *
	 * @param array<string,mixed> $meta Stored link_meta.
	 * @param string              $type Post type.
	 * @return array<string,mixed>
	 */
	public function explore_card_preview( $meta, $type ): array {
		$meta = is_array( $meta ) ? $meta : array();
		$id   = (int) ( $meta['album_id'] ?? 0 );
		if ( self::TYPE !== $type || $id <= 0 || ! $this->may_see( $id, get_current_user_id() ) ) {
			return $meta;
		}
		$meta['title'] = get_the_title( $id );
		return $meta;
	}
}
