<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Post creation and management service.
 *
 * Handles CRUD for bn_posts rows. Poll option creation is co-located here so
 * that post + options are written atomically within the same request. All
 * reads are cache-backed (group: buddynext_posts, TTL: 10 min).
 *
 * @package BuddyNext\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Feed;

use WP_Error;
use BuddyNext\Core\CursorCodec;
use BuddyNext\Profile\Handle;
use BuddyNext\Moderation\SafeguardService;
use BuddyNext\Moderation\ModerationService;

/**
 * Manages post lifecycle: create, read, update, delete, pin.
 */
class PostService {

	/**
	 * Default for the most files one post may carry; read it through max_media_per_post().
	 */
	public const MAX_MEDIA_PER_POST = 4;

	/**
	 * Most files one post may carry: the server check, the composer and the edit
	 * form all read this, so they never disagree.
	 *
	 * @since 1.2.8
	 *
	 * @return int At least 1.
	 */
	public static function max_media_per_post(): int {
		/**
		 * Filter the most photos, videos or files one feed post may carry.
		 *
		 * The default is 4. A site that wants bigger galleries raises it here
		 * (Zoho #42456); keep it within what the gallery layout and the upload
		 * size limits suit.
		 *
		 * @since 1.2.8
		 *
		 * @param int $max Files per post.
		 */
		return max( 1, (int) apply_filters( 'buddynext_max_media_per_post', self::MAX_MEDIA_PER_POST ) );
	}

	/**
	 * Set up the post service (no required dependencies at construction time).
	 */
	public function __construct() {
	}

	/**
	 * Every value `bn_posts.status` can hold — the single source of truth.
	 *
	 * Keyed by the stored slug; `label` and `tone` drive the admin badge and the
	 * status filter, `admin_filter` says whether the filter offers it. There were
	 * four hardcoded copies of this list (the ENUM in Installer, admin_query()'s
	 * allowlist, and ActivityAdmin's FILTER_STATUSES / status_label /
	 * status_tone), which is the shape most of our status bugs come in: adding a
	 * value in one place and finding out months later it was missing from
	 * another. Read from here; do not restate it.
	 *
	 * Adding a value means updating the ENUM too — see
	 * Installer::maybe_alter_tables(), which widens it on existing installs.
	 * MySQL silently stores an EMPTY STRING for a value the ENUM does not list
	 * (verified on this install: the UPDATE returned success and the row's status
	 * became ''), so a value added here and not to the column corrupts rows with
	 * no error anywhere.
	 *
	 * `readable` says whether a post in this state may be read by someone who is
	 * not its author: it is the authority visibility_error() consults, so a status
	 * added here is gated by construction instead of being remembered about. Only
	 * `published` is readable — everything else is the author's business (draft,
	 * scheduled), a moderator's (pending, under_review), or nobody's (deleted).
	 *
	 * `pre_publication` says whether a post in this state has never been visible to
	 * anyone. It is a DIFFERENT question from `readable` and the two deliberately
	 * disagree on one value: an `under_review` post is not readable (it is hidden)
	 * but it was published first, so members HAVE read it. That distinction is the
	 * whole basis of the edit-window exemption, and collapsing the two flags into
	 * one would quietly let an author rewrite a reported post after the fact.
	 *
	 * @var array<string,array{label_key:string,tone:string,admin_filter:bool,readable:bool,pre_publication:bool}>
	 */
	public const STATUSES = array(
		'published'    => array(
			'label_key'       => 'Published',
			'tone'            => 'success',
			'admin_filter'    => true,
			'readable'        => true,
			'pre_publication' => false,
		),
		'scheduled'    => array(
			'label_key'       => 'Scheduled',
			'tone'            => 'info',
			'admin_filter'    => true,
			'readable'        => false,
			'pre_publication' => true,
		),
		// Held by pre-moderation: a NEW post awaiting approval. Distinct from
		// under_review — see below.
		'pending'      => array(
			'label_key'       => 'Pending',
			'tone'            => 'warn',
			'admin_filter'    => true,
			'readable'        => false,
			'pre_publication' => true,
		),
		// Auto-hidden after hitting the report threshold. A separate state from
		// 'pending' because the two mean different things and are resolved by
		// different people through different screens: 'pending' is answered by
		// approve/reject in the Pending tab, under_review by resolving the reports
		// in the Reports tab. Sharing one value put every auto-hidden post in BOTH
		// tabs, where approving it republished reported content with its reports
		// still open, and rejecting it deleted the post and orphaned them.
		'under_review' => array(
			'label_key'       => 'Under review',
			'tone'            => 'warn',
			'admin_filter'    => true,
			'readable'        => false,
			'pre_publication' => false,
		),
		'draft'        => array(
			'label_key'       => 'Draft',
			'tone'            => 'neutral',
			'admin_filter'    => true,
			'readable'        => false,
			'pre_publication' => true,
		),
		'deleted'      => array(
			'label_key'       => 'Deleted',
			'tone'            => 'danger',
			'admin_filter'    => true,
			'readable'        => false,
			'pre_publication' => false,
		),
	);

	/**
	 * Allowed post types.
	 *
	 * @var string[]
	 */
	private const ALLOWED_TYPES = array(
		'text',
		'photo',
		'file',
		// A document shared from the composer via WPMediaVerse's document drive.
		// Its own type, per the bridge contract, so Explore + the feed classify it
		// and it renders as a link-OUT document card (never the embedded file list
		// that 'file' uses). The card is resolved per-viewer at render — the post
		// stores only the document id, never a title, so a private document's name
		// cannot be snapshotted into a feed someone else can read. See
		// WPMediaVerseBridge::render_document_card().
		'document',
		'link',
		'poll',
		'announcement',
		'activity',
		'media',
		'discussion',
		'job',
		// A candidate announcing they are open to work is not a job opening, and
		// sharing the 'job' type made the feed label it "Job Listing" — the card
		// read as the member advertising a vacancy rather than looking for one.
		// The bridge contract requires a real type here, so the distinction has
		// to exist at this level; a label-only fix would leave the two
		// indistinguishable to search, Explore and any other type consumer.
		'resume',
		'event',
		'listing',
		'course',
		'badge',
		// A public WPMediaVerse album announcing itself (see Bridges\MediaVerseAlbumCards).
		'album',
		// A member publishing a post on the site. Its own type rather than the
		// generic 'link' - per the bridge contract, so Explore and the feed can
		// classify it, and so it renders as an article card instead of a bare
		// URL row. See Feed\BlogPostListener.
		'article',
	);

	/**
	 * The post types the feed accepts, as an extension point.
	 *
	 * The built-in set (ALLOWED_TYPES) is the source of truth for everything BN
	 * and its first-party bridges ship; an integration that needs its own feed
	 * card type registers it through the `buddynext_feed_allowed_post_types`
	 * filter instead of forking the plugin. Only string types are kept, and the
	 * built-ins can never be removed (a filter may add, not drop, so a misbehaving
	 * add-on cannot disable a core type). The type still has to be rendered — a
	 * type added here with no card renderer falls back to the plain text card.
	 *
	 * @return string[] The accepted post types.
	 */
	public static function allowed_types(): array {
		/**
		 * Filter the post types the feed accepts.
		 *
		 * @since 1.2.1
		 *
		 * @param string[] $types The built-in post types.
		 */
		$types = (array) apply_filters( 'buddynext_feed_allowed_post_types', self::ALLOWED_TYPES );

		$extra = array_values( array_filter( $types, 'is_string' ) );

		return array_values( array_unique( array_merge( self::ALLOWED_TYPES, $extra ) ) );
	}

	/**
	 * Card types only an integration publishes, partner active or not, and the integration each belongs to.
	 *
	 * Types a bridge registers on `buddynext_integration_card_types` join them at
	 * runtime. `media` and `document` are not here: a member makes those too
	 * (an album upload, a shared document), and member_post_data() handles them.
	 *
	 * @var array<string,string>
	 */
	public const PARTNER_CARD_TYPES = array(
		'discussion' => 'jetonomy',
		'job'        => 'careerboard',
		'resume'     => 'careerboard',
		'event'      => 'eventonomy',
		'listing'    => 'listora',
		'course'     => 'learnomy',
		'badge'      => 'gamification',
		'article'    => 'blog',
		'album'      => 'media',
	);

	/**
	 * The link_meta keys a member's own post may carry: the link preview.
	 *
	 * Every other key (a partner id such as source_post_id, post_id, job_id,
	 * doc_id, media_id, or the `url` integration cards carry) pairs a card with
	 * partner content, so only a bridge may write it.
	 *
	 * @var string[]
	 */
	private const MEMBER_LINK_META_KEYS = array( 'title', 'description', 'thumbnail', 'thumb_w', 'thumb_h' );

	/**
	 * The link_meta keys an add-on may never add through buddynext_member_link_meta_keys.
	 *
	 * Each one is read as a pairing with partner content, or as the link preview's own
	 * signature, so a member must not be able to write it.
	 *
	 * @var string[]
	 */
	private const RESERVED_LINK_META_KEYS = array( 'url', 'sig', 'source_post_id', 'post_id', 'job_id', 'doc_id', 'media_id', 'album_id', 'event_id', 'course_id', 'media_withdrawn' );

	/**
	 * Extra link_meta keys add-ons keep on a member's post.
	 *
	 * @return string[]
	 */
	private static function member_extension_keys(): array {
		/**
		 * Extra link_meta keys a member's post keeps, beyond the link preview.
		 *
		 * A member's post (every PostService::create() that is not a bridge publish) keeps
		 * only the link preview in link_meta. An add-on that stores its own data there names
		 * its keys here; prefix them with the add-on's slug. Values must be scalars and are
		 * stored as plain text (sanitize_textarea_field), so escape them on output. Keys that
		 * pair a card with partner content (url, post_id, media_id and the like) are refused.
		 *
		 * @since 1.3.2
		 *
		 * @param string[] $keys Extra keys. Default empty.
		 */
		$keys = array_unique( array_filter( array_map( 'sanitize_key', (array) apply_filters( 'buddynext_member_link_meta_keys', array() ) ) ) );

		$reserved = array_intersect( $keys, self::RESERVED_LINK_META_KEYS );
		if ( array() !== $reserved ) {
			_doing_it_wrong(
				'buddynext_member_link_meta_keys',
				/* translators: %s: comma-separated link_meta keys */
				esc_html( sprintf( __( 'These link_meta keys are reserved and were not added: %s.', 'buddynext' ), implode( ', ', $reserved ) ) ),
				'1.3.2'
			);
		}

		return array_values( array_diff( $keys, self::RESERVED_LINK_META_KEYS, self::MEMBER_LINK_META_KEYS ) );
	}

	/**
	 * Card types only an integration publishes: the fixed set plus every registered
	 * integration card type, less `media` and `document`, which members make too.
	 *
	 * @return string[]
	 */
	private static function partner_card_types(): array {
		return array_values(
			array_diff(
				array_merge( array_keys( self::PARTNER_CARD_TYPES ), array_keys( IntegrationActivity::card_types() ) ),
				array( 'media', 'document' )
			)
		);
	}

	/**
	 * Reduce a member's post to what a member may write.
	 *
	 * A partner card is trusted by every reader that pairs it with partner
	 * content (comment sync, live facts, a bridge's refresh and de-duplication),
	 * so a member cannot claim one: partner card types are refused, a document
	 * is re-checked against what the member can see, and link_meta keeps only
	 * the link preview. Runs for every write that is not a bridge publish.
	 *
	 * @param string               $type Post type.
	 * @param array<string, mixed> $data Post fields.
	 * @return array<string, mixed>|WP_Error The fields to save, or an error.
	 */
	private static function member_post_data( string $type, array $data ): array|WP_Error {
		if ( in_array( $type, self::partner_card_types(), true ) ) {
			return new WP_Error(
				'partner_card_type',
				__( 'This kind of post is published by its own plugin and cannot be created here.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		$meta = is_array( $data['link_meta'] ?? null ) ? $data['link_meta'] : array();

		if ( 'document' === $type ) {
			// The bridge confirms the member can see the document, so a crafted id cannot attach another's.
			$doc = class_exists( '\BuddyNext\Bridges\WPMediaVerseBridge' )
				? \BuddyNext\Bridges\WPMediaVerseBridge::resolve_document_for_post( (int) ( $meta['doc_id'] ?? 0 ) )
				: null;
			if ( null === $doc ) {
				return new WP_Error( 'buddynext_document_unavailable', __( 'That document could not be attached.', 'buddynext' ), array( 'status' => 400 ) );
			}
			$data['link_meta'] = $doc;
			return $data;
		}

		// A media card is found by its link, so only the bridge's own card may carry one.
		if ( 'media' === $type ) {
			$data['link_url'] = '';
		}

		$preview = array();
		foreach ( self::MEMBER_LINK_META_KEYS as $key ) {
			if ( isset( $meta[ $key ] ) && is_scalar( $meta[ $key ] ) && '' !== (string) $meta[ $key ] ) {
				$preview[ $key ] = match ( $key ) {
					'thumbnail'          => esc_url_raw( (string) $meta[ $key ] ),
					'thumb_w', 'thumb_h' => absint( $meta[ $key ] ),
					default              => sanitize_text_field( (string) $meta[ $key ] ),
				};
			}
		}
		$extension = self::member_extension_keys();
		$kept      = array();
		$dropped   = array();
		foreach ( $meta as $key => $value ) {
			$key = (string) $key;
			if ( in_array( $key, self::MEMBER_LINK_META_KEYS, true ) || 'sig' === $key ) {
				continue;
			}
			if ( in_array( $key, $extension, true ) && is_scalar( $value ) ) {
				$kept[ $key ] = is_string( $value ) ? sanitize_textarea_field( $value ) : $value;
			} else {
				$dropped[] = $key;
			}
		}
		if ( array() !== $dropped ) {
			_doing_it_wrong(
				__CLASS__ . '::create',
				/* translators: %s: comma-separated link_meta keys */
				esc_html( sprintf( __( 'These link_meta keys were not saved on a member post: %s. Name them on the buddynext_member_link_meta_keys filter, with scalar values.', 'buddynext' ), implode( ', ', $dropped ) ) ),
				'1.3.2'
			);
		}
		$preview           = array() !== array_filter( $preview ) ? $preview : array();
		$data['link_meta'] = array() !== $preview || array() !== $kept ? $preview + $kept : null;

		return $data;
	}

	/**
	 * Cache group for post data.
	 */
	public const CACHE_GROUP = 'buddynext_posts';

	/**
	 * Cache TTL in seconds (10 minutes).
	 */
	private const CACHE_TTL = 600;

	/**
	 * Hook that resolves a link post's Open Graph preview off the request path.
	 *
	 * Carries the post id. Queued by create() and handled by resolve_link_meta().
	 */
	public const LINK_META_HOOK = 'buddynext_async_fetch_link_meta';

	/**
	 * The most posts a member can pin to the top of their profile, on any plan.
	 */
	public const PIN_CEILING = 3;

	/**
	 * The valid members of the bn_posts.privacy ENUM.
	 *
	 * ONE source for the whitelist that guards every write and read of a post's
	 * privacy. It was re-authored as a literal in three places (this service,
	 * ShareService, and the post-card template); a value added to the ENUM but
	 * missed in one copy would silently downgrade posts to 'public' there. Mirrors
	 * the schema in Installer::schema() (card 10284912236 item 3).
	 *
	 * @return string[] Valid ENUM members, in schema order.
	 */
	public static function valid_privacy_values(): array {
		return array( 'public', 'followers', 'connections', 'space_members', 'private' );
	}

	/**
	 * Every privacy a stored post can carry: the writer values plus 'members' (signed-in members only), stored
	 * by a partner card published through IntegrationActivity::publish() and by a photo post whose upload
	 * audience is Members.
	 *
	 * @since 1.3.1
	 *
	 * @return string[]
	 */
	public static function stored_privacy_values(): array {
		return array_merge( self::valid_privacy_values(), array( 'members' ) );
	}

	/**
	 * Coerce a privacy value to a valid bn_posts.privacy ENUM member.
	 *
	 * The composer offers a "Members only" chip whose value is 'members', a UI
	 * pseudo-value that means "any signed-in member" = public in this model. The
	 * text composer mapped it to 'public' client-side, but the voice-room submit and
	 * a restored draft sent 'members' raw — and the privacy ENUM
	 * (public/followers/connections/space_members/private) has no 'members', so a
	 * non-strict INSERT truncated it to '' and destroyed the post's audience (card
	 * 10284912236 item 3). Normalising at the service — the choke point every write
	 * path passes through — makes the corruption unreachable regardless of client:
	 * 'members' becomes 'public' and an empty value takes the configured default.
	 *
	 * Any other value is refused with 400. It used to fall back to the default
	 * (public), so a client asking for an audience this model does not have (say
	 * 'only_me') got a post guests could read (card 10570367998).
	 *
	 * @param string $privacy Requested privacy value.
	 * @return string|WP_Error A valid ENUM member, or WP_Error 400 for an unknown value.
	 */
	private static function normalize_privacy( string $privacy ): string|WP_Error {
		$valid = self::valid_privacy_values();
		if ( 'members' === $privacy ) {
			// A partner card published through IntegrationActivity::publish() may be for signed-in
			// members only (an Eventonomy members-level event). Any other writer asking for 'members'
			// means the composer's "Members only" chip, which is public in this model.
			return IntegrationActivity::is_system_publish() ? 'members' : 'public';
		}
		if ( in_array( $privacy, $valid, true ) ) {
			return $privacy;
		}
		if ( '' === $privacy ) {
			$default = (string) get_option( 'buddynext_default_post_privacy', 'public' );
			return in_array( $default, $valid, true ) ? $default : 'public';
		}
		return new WP_Error(
			'invalid_privacy',
			/* translators: %s: comma-separated list of accepted privacy values */
			sprintf( __( 'Unknown audience. Use one of: %s.', 'buddynext' ), implode( ', ', $valid ) ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Create a new post.
	 *
	 * For poll posts, $data['options'] must be an array of 2–5 non-empty strings (max 5 enforced).
	 * The buddynext_post_created action fires after successful creation.
	 *
	 * Privacy is normalised through normalize_privacy() below so a UI pseudo-value
	 * ('members') or a bad value can never reach the ENUM column as ''.
	 *
	 * @param int   $user_id Author user ID.
	 * @param array $data    Post fields: type, content, privacy, space_id, media_ids,
	 *                       link_url, link_meta, options (for polls), scheduled_at, created_at.
	 * @return int|WP_Error New post ID on success; WP_Error on validation failure.
	 */
	public function create( int $user_id, array $data ): int|WP_Error {
		$type = $data['type'] ?? 'text';
		if ( isset( $data['content'] ) && is_string( $data['content'] ) ) {
			$data['content'] = buddynext_clean_member_text( $data['content'] );
		}

		if ( ! in_array( $type, self::allowed_types(), true ) ) {
			return new WP_Error(
				'invalid_post_type',
				/* translators: %s: submitted post type */
				sprintf( __( 'Invalid post type: %s.', 'buddynext' ), $type )
			);
		}

		// Only a bridge's own publish, or an import replaying the site's own content,
		// may write a partner card or its id keys; every lookup that pairs a card with
		// partner content trusts what is stored here. A request cannot set either signal.
		/**
		 * Whether an import (BuddyNext Importer's import mode) is writing this content.
		 *
		 * @param bool $importing Default false.
		 */
		$bn_member_write = ! IntegrationActivity::is_system_publish() && ! apply_filters( 'buddynext_is_importing', false );
		$bn_preview_sig  = is_array( $data['link_meta'] ?? null ) ? (string) ( $data['link_meta']['sig'] ?? '' ) : '';
		if ( $bn_member_write ) {
			$data = self::member_post_data( $type, $data );
			if ( is_wp_error( $data ) ) {
				return $data;
			}
		}

		/*
		 * A post must actually say something. POST /posts with an empty body
		 * returned 201 and wrote a real, published, entirely blank row - the
		 * composer's client-side guard was the ONLY thing preventing it, so any
		 * direct API caller (a script, the app mid-bug, someone spamming the
		 * feed) walked straight past it.
		 *
		 * "Content" is any of the five things a card can be built from, because
		 * a photo post, a poll, a shared link and an attached document are all
		 * legitimately text-empty. Checking `content` alone would reject them.
		 * PostController resolves a document attachment to type='document' with
		 * the document reference in link_meta before we get here, so an empty
		 * body carrying only a document is a real post, not an empty one.
		 *
		 * Placed before the verification and space gates on purpose: this is a
		 * malformed request, not a permission failure, and answering 400 first
		 * avoids telling an unverified caller their email is the problem when
		 * the body was empty anyway.
		 */
		if ( ! self::has_body( $data ) ) {
			return new WP_Error(
				'empty_post',
				__( 'Add something to your post before sharing it.', 'buddynext' ),
				array( 'status' => 400 )
			);
		}

		// Email-verification gate. When verification is enforced, an unverified
		// member cannot post until they confirm their address (admins exempt).
		// is_verified() returns true when the feature is off, so this is a no-op in
		// open mode.
		//
		// A partner's card is exempt: the partner plugin has already accepted and
		// published that content under its own rules, so refusing the card only
		// leaves a forum topic visible in the forum and missing from the feed, with
		// no error for anyone to see (card 10390929273). The member's own posting
		// stays gated.
		//
		// Narrow on purpose: it has to be the bridge's own write (a card always
		// carries the partner page's link), so a post some listener creates while a
		// bridge publish is in flight is still checked.
		$is_partner_card = IntegrationActivity::is_system_publish() && '' !== (string) ( $data['link_url'] ?? '' );

		/**
		 * Whether a partner's activity card needs its author to have verified their email.
		 *
		 * Default false: the partner plugin already published the content. Return
		 * true on a site that wants nothing from an unverified member in the feed,
		 * whichever plugin it came through.
		 *
		 * @since 1.2.5
		 *
		 * @param bool                 $required Whether verification is required. Default false.
		 * @param int                  $user_id  Card author.
		 * @param array<string, mixed> $data     Card data being saved.
		 */
		if ( $is_partner_card && (bool) apply_filters( 'buddynext_partner_card_requires_verification', false, $user_id, $data ) ) {
			$is_partner_card = false;
		}

		if ( ! $is_partner_card
			&& function_exists( 'buddynext_service' )
			&& ! buddynext_service( 'verification' )->is_verified( $user_id ) ) {
			return new WP_Error(
				'email_unverified',
				__( 'Please verify your email address before posting. Check your inbox for the verification link, or request a new one from your account.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		if ( 'poll' === $type ) {
			$off = buddynext_feature_refusal( 'polls', 'polls_disabled', __( 'Polls are disabled on this community.', 'buddynext' ) );
			if ( $off ) {
				return $off;
			}
			$options = $data['options'] ?? array();
			if ( is_array( $options ) ) {
				// A blank label is not an option: count and store only what has text.
				$options         = array_values( array_filter( array_map( static fn( $o ) => is_string( $o ) ? trim( $o ) : '', $options ), static fn( string $o ): bool => '' !== $o ) );
				$data['options'] = $options;
			}
			if ( ! is_array( $options ) || count( $options ) < 2 ) {
				return new WP_Error(
					'poll_requires_options',
					__( 'A poll requires at least two options.', 'buddynext' ),
					array( 'status' => 400 )
				);
			}
			if ( count( $options ) > 5 ) {
				return new WP_Error(
					'too_many_options',
					__( 'Polls may have at most 5 options.', 'buddynext' ),
					array( 'status' => 400 )
				);
			}
			$poll_end_error = $this->poll_end_error( $data['poll_end_date'] ?? '', (string) ( $data['scheduled_at'] ?? '' ) );
			if ( null !== $poll_end_error ) {
				return $poll_end_error;
			}
		}

		// Publish time and announcement expiry must make sense together. Checked before any
		// write; a publish time inside the clock-skew grace is "now" and stored as no schedule.
		$window_error = $this->schedule_window_error(
			(string) ( $data['scheduled_at'] ?? '' ),
			'announcement' === $type ? (string) ( $data['announcement_expires_at'] ?? '' ) : ''
		);
		if ( is_wp_error( $window_error ) ) {
			return $window_error;
		}
		if ( ! empty( $data['scheduled_at'] ) && strtotime( (string) $data['scheduled_at'] ) <= time() ) {
			$data['scheduled_at'] = null;
		}

		if ( 'announcement' === $type ) {
			$refusal = $this->announcement_refusal( $user_id, (int) ( $data['space_id'] ?? 0 ) );
			if ( $refusal ) {
				return $refusal;
			}
		}

		// An archived space is read-only — refuse new posts targeting it.
		$target_space_id = (int) ( $data['space_id'] ?? 0 );
		if ( $target_space_id > 0 && buddynext_service( 'spaces' )->is_archived( $target_space_id ) ) {
			return new WP_Error(
				'space_archived',
				__( 'This space is archived and no longer accepts new posts.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		// Suspended users are locked out of all content creation (spec 09-moderation:
		// "Suspend — locked out… cannot post/comment/react"). Gate before any DB write.
		if ( $this->is_author_suspended( $user_id ) ) {
			return \BuddyNext\Moderation\ModerationService::suspension_error(
				__( 'Your account is suspended and cannot create posts.', 'buddynext' )
			);
		}

		// Run safeguard checks before any DB writes.
		$safeguard_result = $this->get_safeguard()->check(
			$user_id,
			(string) ( $data['content'] ?? '' ),
			(string) ( $data['link_url'] ?? '' ),
			$target_space_id
		);
		$flag_reason      = '';
		$flag_filed       = 'inappropriate';
		if ( is_wp_error( $safeguard_result ) ) {
			if ( SafeguardService::is_flag_verdict( $safeguard_result ) ) {
				// Reactive moderation (FB / LinkedIn model — members post freely, no
				// pre-publish approval queue). The new-member gate and duplicate-
				// content holds (pending_review) are treated exactly like a
				// severity=flag rule (e.g. bnpro_keyword_flagged, HTTP 202): the post
				// PUBLISHES and a system report is filed below so it surfaces in the
				// moderation queue for review. Previously pending_review set the post
				// to 'pending' status, which hid it with no review surface — the post
				// was held invisibly and never reached the queue, so a moderator could
				// neither see nor approve it. A hard block (422) still rejects outright
				// via the else branch.
				$flag_reason = SafeguardService::flag_reason( $safeguard_result );
				$flag_filed  = SafeguardService::report_reason( $safeguard_result );
			} else {
				// Hard block (422), suspension, rate limit, etc. — reject outright.
				return $safeguard_result;
			}
		}

		// Poll OPTIONS are user-authored text too, but only $data['content'] was
		// scanned above — a banned word in an option published unchecked. Scan each
		// option through the same safeguard (per-space list applies via
		// $target_space_id); a hard block rejects the whole poll, a flag verdict is
		// allowed through like the body (reactive moderation). Card 10264294340.
		if ( 'poll' === $type ) {
			foreach ( (array) ( $data['options'] ?? array() ) as $bn_poll_raw ) {
				$bn_poll_text = is_array( $bn_poll_raw )
					? (string) ( $bn_poll_raw['label'] ?? $bn_poll_raw['text'] ?? $bn_poll_raw['option_text'] ?? '' )
					: (string) $bn_poll_raw;
				if ( '' === trim( $bn_poll_text ) ) {
					continue;
				}
				$bn_poll_scan = $this->get_safeguard()->check_content( $bn_poll_text, '', $user_id, $target_space_id, 'create', 'poll option' );
				if ( ! SafeguardService::is_flag_verdict( $bn_poll_scan ) && is_wp_error( $bn_poll_scan ) ) {
					return $bn_poll_scan;
				}
			}
		}

		// Preview text our /link-preview resolved (signed) is the linked page's words: a word-list
		// hit blanks it, never refusing the post. Unsigned text on a link is not stored; the queued
		// scrape fetches the page's own. Without a link the member typed it, so it meets every rule.
		if ( $bn_member_write && 'document' !== $type && is_array( $data['link_meta'] ?? null ) ) {
			if ( '' !== (string) ( $data['link_url'] ?? '' ) ) {
				if ( hash_equals( self::preview_signature( (string) $data['link_url'], $data['link_meta'] ), $bn_preview_sig ) ) {
					$data['link_meta'] = self::without_banned_preview_text( $data['link_meta'], $target_space_id );
				} else {
					// An add-on's own keys stay; only the unsigned preview text goes.
					$bn_extension      = array_diff_key( $data['link_meta'], array_flip( self::MEMBER_LINK_META_KEYS ) );
					$data['link_meta'] = array() !== $bn_extension ? $bn_extension : null;
				}
			} else {
				$bn_typed_text = trim( (string) ( $data['link_meta']['title'] ?? '' ) . "\n" . (string) ( $data['link_meta']['description'] ?? '' ) );
				$bn_typed_scan = '' !== $bn_typed_text ? $this->get_safeguard()->check_content( $bn_typed_text, '', $user_id, $target_space_id, 'create', 'post' ) : true;
				if ( is_wp_error( $bn_typed_scan ) && ! SafeguardService::is_flag_verdict( $bn_typed_scan ) ) {
					return $bn_typed_scan;
				}
			}
		}

		// An add-on's own link_meta text is the member's words too, so it meets the same rules.
		if ( $bn_member_write && 'document' !== $type && is_array( $data['link_meta'] ?? null ) ) {
			$bn_ext_text = trim( implode( "\n", array_filter( array_diff_key( $data['link_meta'], array_flip( self::MEMBER_LINK_META_KEYS ) ), 'is_string' ) ) );
			$bn_ext_scan = '' !== $bn_ext_text ? $this->get_safeguard()->check_content( $bn_ext_text, '', $user_id, $target_space_id, 'create', 'post' ) : true;
			if ( is_wp_error( $bn_ext_scan ) && ! SafeguardService::is_flag_verdict( $bn_ext_scan ) ) {
				return $bn_ext_scan;
			}
		}

		/**
		 * Filter post data before it is written on create.
		 *
		 * Return a modified $data array to transform the post, or a WP_Error to
		 * reject it. Runs after the built-in safeguard checks. Only the known
		 * post columns are persisted; extra keys are ignored.
		 *
		 * @param array $data    Post data (content, privacy, media_ids, link_url, etc.).
		 * @param int   $user_id Author user ID.
		 * @param int|null $post_id Null on create.
		 */
		$filtered = apply_filters( 'buddynext_post_before_save', $data, $user_id, null );
		if ( is_wp_error( $filtered ) ) {
			return $filtered;
		}
		$data = (array) $filtered;

		$privacy = self::normalize_privacy( (string) ( $data['privacy'] ?? '' ) );
		if ( is_wp_error( $privacy ) ) {
			return $privacy;
		}

		// Authorize attached media before persisting. media_ids are WPMediaVerse
		// media-index ids supplied by the client; without an ownership check a
		// member could attach another member's (possibly private) media to their
		// own post. Reject the post if any id is not theirs.
		$owned_media = $this->authorize_media_ids( (array) ( $data['media_ids'] ?? array() ), $user_id, array(), ! empty( $data['uncapped_media'] ), $target_space_id );
		if ( is_wp_error( $owned_media ) ) {
			return $owned_media;
		}
		$data['media_ids'] = $owned_media;

		// Photos and videos keep to the audience the site owner set for uploads. A space or a
		// partner plugin decides for its own posts.
		if ( array() !== $owned_media && $target_space_id <= 0 && ! IntegrationActivity::is_system_publish() ) {
			// The upload box offers "Members" as a real level; normalize_privacy() reads that word as public.
			if ( 'members' === ( $data['privacy'] ?? '' ) && empty( $data['members_only'] ) ) {
				$privacy = 'members';
			}
			$privacy = \BuddyNext\Bridges\WPMediaVerseBridge::media_post_audience( $privacy, $user_id );
		}

		// An album share keeps its photos at the album's level, so it takes nothing away.
		if ( empty( $data['uncapped_media'] ) && ! IntegrationActivity::is_system_publish() ) {
			$bn_doc_id = 'document' === $type && is_array( $data['link_meta'] ?? null ) ? (int) ( $data['link_meta']['doc_id'] ?? 0 ) : 0;
			$bn_taken  = $this->taken_from_a_post( $owned_media, $bn_doc_id, $user_id, $privacy, $target_space_id, ! empty( $data['members_only'] ) );
			if ( is_wp_error( $bn_taken ) ) {
				return $bn_taken;
			}
		}

		global $wpdb;

		$media_ids = ! empty( $owned_media ) ? wp_json_encode( $owned_media ) : null;

		// A link post whose preview is not resolved yet is saved WITHOUT it and the
		// scrape is queued (see dispatch_link_meta below). The fetch used to run
		// here, inline, which made saving a post depend on a third-party server
		// answering: the member's POST held open until the remote host replied, so
		// a slow or dead URL left the composer stuck on "Posting…" indefinitely.
		// wp_remote_get's 'timeout' does not bound that — WP_Http forwards only
		// 'timeout' to Requests, so connect/DNS still runs to Requests' own 10s
		// default, and a host that cannot resolve blocks past the 5s that is set
		// here. Even working perfectly it charged the member up to 5s per link post.
		$queue_link_meta = ! empty( $data['link_url'] ) && empty( $data['link_meta'] );

		$link_meta = isset( $data['link_meta'] ) ? wp_json_encode( $data['link_meta'] ) : null;

		$status = $data['status'] ?? 'published';

		// A post created with a future scheduled_at is scheduled, not live — flip
		// it so it is not published immediately (a held 'pending' post keeps its
		// status: moderation must clear it before it can go live/scheduled).
		// Gated on the scheduled-posts feature: with it off the composer button is
		// hidden, and here the create path ignores any scheduled_at supplied
		// directly (API/client) so the post publishes now instead of stranding
		// itself as 'scheduled' with no way to manage it.
		if ( 'published' === $status
			&& ! empty( $data['scheduled_at'] )
			&& strtotime( (string) $data['scheduled_at'] ) > time()
			&& buddynext_feature_enabled( 'scheduled-posts' )
		) {
			$status = 'scheduled';
		}

		// Pre-moderation: hold the post for approval when the community's rules
		// apply. Held posts get status='pending' — kept out of every feed (feeds
		// filter status='published') with no live side-effects until a moderator
		// approves. Off by default; only fires when an owner opts in.
		if ( 'published' === $status
			&& ( ( new \BuddyNext\Moderation\PreModerationService() )->should_hold( $user_id, $data )
				// A file MediaVerse holds for approval holds its post, so nobody meets a post with a missing photo.
				// WPMediaVerseBridge::settle_waiting_posts() publishes it with the last approval.
				|| \BuddyNext\Media\MediaClient::awaiting_approval( self::file_ids( array( 'type' => $type ) + $data ) ) )
		) {
			$status = 'pending';
		}

		// Announcements may carry an optional expiry (UTC). active_announcement()
		// honours it: NULL = pinned until dismissed, a past time = no longer pinned.
		$pin_expires = null;
		if ( 'announcement' === $type && ! empty( $data['announcement_expires_at'] ) ) {
			$ts          = strtotime( (string) $data['announcement_expires_at'] );
			$pin_expires = $ts ? gmdate( 'Y-m-d H:i:s', $ts ) : null;
		}

		// Optional backdated timestamps (UTC "Y-m-d H:i:s") so importers and the
		// demo seeder can set a post's time through the API instead of a raw UPDATE.
		// Both are clamped to "now" (no future-dating here — scheduling uses
		// scheduled_at) and last_activity_at is never earlier than created_at.
		// This was the original importer seam; the logic now lives in
		// Core\Backdate so the comment/space/connection/follow/reaction seams
		// share one contract.
		$bn_created_at    = \BuddyNext\Core\Backdate::resolve( isset( $data['created_at'] ) ? (string) $data['created_at'] : null );
		$bn_last_activity = $bn_created_at;
		if ( ! empty( $data['last_activity_at'] ) ) {
			$bn_lts = strtotime( (string) $data['last_activity_at'] . ' UTC' );
			if ( $bn_lts && $bn_lts <= time() && gmdate( 'Y-m-d H:i:s', $bn_lts ) >= $bn_created_at ) {
				$bn_last_activity = gmdate( 'Y-m-d H:i:s', $bn_lts );
			}
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		// Members-only is an OWNER control, not a per-author one: only a site admin,
		// or an owner/moderator of the post's space, may paywall a post. A regular
		// member's request to set it is refused, never silently dropped.
		$bn_members_only = 0;
		if ( ! empty( $data['members_only'] ) ) {
			if ( ! $this->can_gate_post( $user_id, (int) ( $data['space_id'] ?? 0 ) ) ) {
				return new WP_Error(
					'forbidden',
					__( 'Only a site admin or a space owner or moderator can make a post members-only.', 'buddynext' ),
					array( 'status' => 403 )
				);
			}
			$bn_members_only = 1;
		}

		$wpdb->insert(
			$wpdb->prefix . 'bn_posts',
			array(
				'user_id'              => $user_id,
				'space_id'             => $data['space_id'] ?? null,
				'type'                 => $type,
				'content'              => $data['content'] ?? '',
				'media_ids'            => $media_ids,
				'link_url'             => $data['link_url'] ?? null,
				'link_meta'            => $link_meta,
				'privacy'              => $privacy,
				'status'               => $status,
				'content_warning'      => ! empty( $data['content_warning'] ) ? 1 : 0,
				'content_warning_type' => $data['content_warning_type'] ?? null,
				'members_only'         => $bn_members_only,
				'scheduled_at'         => $data['scheduled_at'] ?? null,
				'is_announcement'      => 'announcement' === $type ? 1 : 0,
				'site_pin_expires_at'  => $pin_expires,
				// Write created_at explicitly in UTC instead of relying on MySQL's
				// DEFAULT CURRENT_TIMESTAMP (server-local). The relative-time
				// renderers read it with strtotime(), which treats a bare datetime
				// as UTC — a local-time default produced a negative diff that the
				// "< 60s" branch caught, so every same-day post showed "just now".
				'created_at'           => $bn_created_at,
				// Seed last_activity_at to the post's own time so a brand-new post
				// sorts correctly in the "Active" feed before it receives any
				// engagement. Bumped to NOW() on each reaction/comment/share.
				'last_activity_at'     => $bn_last_activity,
				'updated_at'           => $bn_created_at,
			),
			array( '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%s', '%d', '%s', '%s', '%s', '%s' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$post_id = (int) $wpdb->insert_id;

		// An insert that wrote nothing must not read as success. This returned the
		// 0 straight through, and PostController only checks is_wp_error() before
		// answering 201 — so a missing bn_posts table produced "Post published" over
		// a feed that stayed empty, for every member, with nothing in any log.
		//
		// The table being absent is the case that made this visible (a stamped
		// schema version with no tables behind it), but the guard is deliberately
		// about the RESULT rather than that cause: a failed insert is a failed
		// insert, whatever the reason, and reporting it is the caller's only chance
		// to tell the member the truth.
		if ( $post_id <= 0 ) {
			return new WP_Error(
				'post_not_saved',
				__( 'Your post could not be saved. Try again.', 'buddynext' ),
				array(
					'status' => 500,
					'db'     => $wpdb->last_error,
				)
			);
		}

		// Mirror attached media into the engine's provider-neutral link store
		// (object_type='bn_post') so the link is migration-safe and the engine
		// can resolve a post's media. The bn_posts.media_ids JSON stays the
		// canonical read for now; this is an additive, best-effort mirror.
		if ( ! empty( $data['media_ids'] ) && is_array( $data['media_ids'] ) ) {
			$this->index_media( $post_id, $data['media_ids'] );
			\BuddyNext\Media\ObjectMediaLink::set(
				\BuddyNext\Media\ObjectMediaLink::POST,
				$post_id,
				array_map( 'absint', $data['media_ids'] )
			);
		}

		if ( 'poll' === $type ) {
			$this->insert_poll_options( $post_id, $data['options'], (string) ( $data['poll_end_date'] ?? '' ) );
		}

		// Resolve the link preview off the request path now that the row exists.
		// Queued for every status, not just 'published': a scheduled or held post
		// needs its preview resolved before it goes live, and by then nothing is
		// left to hang.
		if ( $queue_link_meta ) {
			self::dispatch_link_meta( $post_id );
		}

		// Live side-effects fire only for a published post. A held ('pending')
		// post — like a future 'scheduled' one — stays fully dormant: no feed
		// fan-out, notifications, search indexing, hashtags, webhooks, or realtime
		// until it goes live. The hook re-fires on approval (approve_pending) /
		// scheduled publish, so the live edge is the right one.
		if ( 'published' === $status ) {
			$this->run_post_published_effects( $post_id, $user_id, $type, $data, $flag_reason, $flag_filed );
		} elseif ( 'scheduled' === $status ) {
			// Arm the on-demand publisher for this post's due time. Free owns
			// scheduled-post publishing so this works with Pro absent.
			ScheduledPostsPublisher::arm();
		}

		return $post_id;
	}

	/**
	 * Run the side-effects that should happen only when a post is actually live:
	 * the buddynext_post_created fan-out, the auto-moderation flag report, and
	 *
	 * @mention notifications. Called from create() for an immediately-published
	 * post and from approve_pending() when a held post is approved.
	 *
	 * @param int                  $post_id     Post ID.
	 * @param int                  $user_id     Author user ID.
	 * @param string               $type        Post type.
	 * @param array<string, mixed> $data        Post data (content, space_id).
	 * @param string               $flag_reason Auto-moderation flag reason, or ''.
	 * @param string               $flag_filed  Report reason slug the flag is filed under.
	 * @return void
	 */
	private function run_post_published_effects( int $post_id, int $user_id, string $type, array $data, string $flag_reason = '', string $flag_filed = 'inappropriate' ): void {
		// Keep the space's denormalized activity stamp current (one indexed
		// UPDATE) - the admin roster sorts/filters on it, so the owner can tell
		// alive from dead spaces without a GROUP BY over bn_posts at request time.
		$bn_space_id = (int) ( $data['space_id'] ?? 0 );
		if ( $bn_space_id > 0 ) {
			buddynext_service( 'spaces' )->touch_activity( $bn_space_id, ! empty( $data['created_at'] ) ? (string) $data['created_at'] : null );

			/**
			 * Fires when a space's post set changes — a post created in it, or removed
			 * from it. Carries the SPACE, which `buddynext_post_created` /
			 * `buddynext_post_deleted` deliberately do not: they carry the post, and by
			 * the time the delete hook fires the row (and its space_id) is already gone.
			 *
			 * Anything caching a per-space aggregate over posts listens here.
			 *
			 * @since 1.0.8
			 *
			 * @param int $space_id The space whose post set changed.
			 */
			do_action( 'buddynext_space_posts_changed', $bn_space_id );
		}

		/**
		 * Fires after a new post goes live.
		 *
		 * @param int    $post_id Post ID.
		 * @param int    $user_id Author user ID.
		 * @param string $type    Post type.
		 */
		do_action( 'buddynext_post_created', $post_id, $user_id, $type );

		if ( 'announcement' === $type ) {
			/**
			 * Fires when an announcement goes live, so notifications fan out to its
			 * audience — site-wide, or a single space when space_id is set. Previously
			 * an announcement only prepended to home page 1, so anyone living in
			 * spaces/DMs or past page 1 never saw it.
			 *
			 * @param int $post_id  Announcement post ID.
			 * @param int $user_id  Author.
			 * @param int $space_id Target space (0 = site-wide).
			 */
			// A brand-new announcement is the ONE thing a stale candidate list cannot
			// self-heal from: every other transition (ended, expired, unpublished,
			// deleted) is re-checked per id on read, but an id that is not in the list
			// yet is simply never looked at. So the list has to be rebuilt here.
			FeedService::flush_announcement_ids();

			// ...and the per-viewer page-1 caches with it. Rebuilding the candidate
			// list only helps a viewer whose feed page is actually re-queried; a
			// member holding a cached page 1 kept seeing the feed as it was before
			// the announcement existed, for up to its 30s TTL.
			//
			// The asymmetry is the giveaway: ENDING an announcement already flushes
			// every viewer (end_announcement_now), so an announcement could vanish
			// site-wide instantly but took half a minute to appear. FeedCache's own
			// docblock lists announcements as the reason this method exists - it was
			// simply never wired to the publish path.
			//
			// This is what an owner means by "urgent": they post the notice and
			// expect it on screens now, not on the next cache miss.
			buddynext_service( 'feed' )->flush_all_home_caches();

			do_action( 'buddynext_announcement_published', $post_id, $user_id, (int) ( $data['space_id'] ?? 0 ) );
		}

		// An auto-moderation flag (severity=flag) lets the post publish but files a
		// system report so the content surfaces in the moderation queue. reporter_id
		// 0 marks it as system-generated; the flag message is preserved as notes.
		// ModerationService::report() also fans out buddynext_moderation_auto_actions,
		// so threshold-based auto-actions can still fire on the auto-flag.
		if ( '' !== $flag_reason ) {
			ModerationService::auto_flag( 'post', $post_id, $flag_reason, (int) ( $data['space_id'] ?? 0 ), $flag_filed );
		}

		// Parse @handle mentions and fire buddynext_user_mentioned for each.
		$this->notify_mentions( $user_id, $post_id, (string) ( $data['content'] ?? '' ) );
	}

	/**
	 * Fire buddynext_user_mentioned for each member @mentioned in $content.
	 *
	 * The one mention seam for posts and comments, on create and on edit. On an
	 * edit pass the text as it was before in $previous: only members the edit
	 * newly mentions are told, so fixing a typo does not notify everyone again.
	 * Each target's bn_privacy_mention audience decides whether they are told.
	 *
	 * @since 1.3.0
	 *
	 * @param int    $author_id  Member who wrote the mention.
	 * @param int    $context_id Post ID the mention deep-links to (a comment passes its post).
	 * @param string $content    Text as it now reads.
	 * @param string $previous   Text before an edit; '' on create.
	 * @return void
	 */
	public function notify_mentions( int $author_id, int $context_id, string $content, string $previous = '' ): void {
		$already = '' === $previous ? array() : self::mentioned_user_ids( $previous, $author_id );
		foreach ( array_diff( self::mentioned_user_ids( $content, $author_id ), $already ) as $mentioned_id ) {
			if ( $this->mention_allowed( $author_id, $mentioned_id ) ) {
				/**
				 * Fires when a user is @mentioned in a BuddyNext post or comment,
				 * when it is created or when an edit adds the mention.
				 *
				 * @param int $mentioned_user_id ID of the user who was mentioned.
				 * @param int $mentioner_id      ID of the user who wrote the mention.
				 * @param int $post_id           Post ID containing the mention (the comment's post for a comment).
				 */
				do_action( 'buddynext_user_mentioned', $mentioned_id, $author_id, $context_id );
			}
		}
	}

	/**
	 * Members @mentioned in a piece of text, excluding the author.
	 *
	 * Mentions resolve as HANDLES, not logins. The handle is what every surface
	 * shows and what the typeahead inserts; resolving by login missed every
	 * member whose login differs from their nicename (a space, a capital, a dot,
	 * an email, or a custom slug), so the mention linked and nobody was told.
	 *
	 * @since 1.3.0
	 *
	 * @param string $content   Text to scan.
	 * @param int    $author_id Author, never counted as mentioned.
	 * @return int[] Unique user IDs.
	 */
	public static function mentioned_user_ids( string $content, int $author_id ): array {
		if ( '' === $content ) {
			return array();
		}
		preg_match_all( Handle::mention_regex(), $content, $matches );
		$ids = array();
		foreach ( array_unique( $matches[1] ) as $raw_handle ) {
			$user = Handle::resolve( (string) $raw_handle );
			if ( $user instanceof \WP_User && (int) $user->ID !== $author_id ) {
				$ids[ (int) $user->ID ] = (int) $user->ID;
			}
		}
		return array_values( $ids );
	}

	/**
	 * Run the full at-go-live effects for a deferred publish (scheduled post or an
	 * admin "publish now"), reusing the exact side-effects the immediate path runs.
	 *
	 * The deferred paths previously fired only the bare buddynext_post_created
	 * action, so a scheduled post that @mentioned someone never notified them and
	 * auto-moderation never evaluated at go-live. This loads the post, evaluates the
	 * content safeguard NOW (reactive: a flag still publishes and files a report),
	 * and delegates to run_post_published_effects — which fires buddynext_post_created
	 * itself, so the caller must NOT fire it again (no double fan-out).
	 *
	 * @param int $post_id Post that just went live.
	 * @return void
	 */
	public function run_published_effects( int $post_id ): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT user_id, type, content, space_id, link_url FROM {$wpdb->prefix}bn_posts WHERE id = %d",
				$post_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( null === $row ) {
			return;
		}

		$user_id = (int) $row['user_id'];
		$type    = (string) $row['type'];
		$data    = array(
			'content'  => (string) ( $row['content'] ?? '' ),
			'space_id' => (int) ( $row['space_id'] ?? 0 ),
			'link_url' => (string) ( $row['link_url'] ?? '' ),
		);

		// Evaluate auto-moderation at go-live. Reactive model: a flag (or a
		// pending_review hold) publishes and files a system report — it does not
		// retroactively block a post that was authored and scheduled earlier.
		$flag_reason = '';
		$flag_filed  = 'inappropriate';
		$result      = $this->get_safeguard()->check( $user_id, $data['content'], $data['link_url'], $data['space_id'] );
		if ( SafeguardService::is_flag_verdict( $result ) ) {
			$flag_reason = SafeguardService::flag_reason( $result );
			$flag_filed  = SafeguardService::report_reason( $result );
		}

		$this->run_post_published_effects( $post_id, $user_id, $type, $data, $flag_reason, $flag_filed );
	}

	/**
	 * Whether an actor may @mention a target, honouring the target's
	 * `bn_privacy_mention` audience preference (everyone / members /
	 * connections / nobody). Fails open if the privacy service is unavailable.
	 *
	 * @param int $actor_id  Author writing the mention.
	 * @param int $target_id Mentioned user.
	 * @return bool
	 */
	private function mention_allowed( int $actor_id, int $target_id ): bool {
		$privacy = function_exists( 'buddynext_service' ) ? buddynext_service( 'privacy' ) : null;
		if ( $privacy instanceof \BuddyNext\SocialGraph\PrivacyService ) {
			return $privacy->can_mention( $actor_id, $target_id );
		}
		return true;
	}

	/**
	 * Authorize the media a user is attaching to a post.
	 *
	 * The media_ids are WPMediaVerse media-index ids passed in by the client. A
	 * member must only attach media they uploaded — otherwise they could attach
	 * (and surface signed URLs for) another member's possibly-private media: an
	 * IDOR. Site admins may attach any media (curation / moderation reposts).
	 * When the engine is unavailable the ids can neither be verified nor
	 * rendered, so attachments are dropped rather than blocking the post.
	 *
	 * @param array $media_ids Raw media ids from the request.
	 * @param int   $user_id   Posting user.
	 * @param int[] $existing  Ids the post already carries. Without an addition, an older post
	 *                         over the cap stays editable and loses nothing.
	 * @param bool  $uncapped  An album share carries the whole album. Set only by the album
	 *                         route: the posts route builds its data from named parameters.
	 * @param int   $space_id  Space the post is in (0 = none).
	 * @return int[]|WP_Error Sanitised owned ids, or WP_Error if one is not owned or there are too many.
	 */
	private function authorize_media_ids( array $media_ids, int $user_id, array $existing = array(), bool $uncapped = false, int $space_id = 0 ): array|WP_Error {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $media_ids ) ) ) );
		if ( empty( $ids ) ) {
			return array();
		}

		if ( ! self::media_engine_ready() ) {
			// Engine absent: media cannot be resolved or rendered and ownership
			// cannot be verified. Drop attachments instead of blocking the post.
			return array();
		}

		$max = self::max_media_per_post();
		if ( ! $uncapped && count( $ids ) > $max && array_diff( $ids, $existing ) ) {
			return new WP_Error(
				'too_many_media',
				sprintf(
					/* translators: %d: maximum number of files on one post. */
					__( 'You can attach at most %d files per post.', 'buddynext' ),
					$max
				),
				array( 'status' => 422 )
			);
		}

		$repo = \BuddyNext\Media\MediaClient::repo();

		/*
		 * Site admins may attach media they do NOT own (curation / moderation
		 * reposts) — but the media still has to exist. The admin exemption used
		 * to return early and skip this loop entirely, which skipped the
		 * EXISTENCE check along with the ownership one: a fabricated id (from a
		 * direct API call or an app, never from the web composer, which only
		 * sends a server-confirmed id) published a photo post carrying a dangling
		 * reference that rendered no image and could never be repaired.
		 */
		$is_curator = user_can( $user_id, 'manage_options' );

		foreach ( $ids as $mid ) {
			$author_id = (int) $repo->get_author( $mid );

			// get_author() returns 0 for an id that resolves to nothing.
			if ( $author_id <= 0 ) {
				return new WP_Error(
					'media_not_found',
					__( 'One or more attachments could not be found.', 'buddynext' ),
					array( 'status' => 404 )
				);
			}

			if ( ! $is_curator && $author_id !== $user_id ) {
				return new WP_Error(
					'media_forbidden',
					__( 'You can only attach media you uploaded.', 'buddynext' ),
					array( 'status' => 403 )
				);
			}

			// A file belongs to one Space, whose members may open it. Uploading it again gives the other Space its own.
			if ( $space_id > 0 && ! in_array( $mid, $existing, true ) && 'space' === (string) $repo->get( $mid, 'drive_type' ) && $space_id !== (int) $repo->get( $mid, 'drive_id' ) ) {
				return new WP_Error(
					'media_in_other_space',
					__( 'This file is already shared in another space. Upload it again to post it here.', 'buddynext' ),
					array( 'status' => 409 )
				);
			}
		}

		return $ids;
	}

	/**
	 * Refuse a file that an earlier post still shows when this post would close it to that post's readers.
	 *
	 * A file has one audience, and it follows the last post it is put in.
	 *
	 * @since 1.3.6
	 *
	 * @param int[]  $media_ids    Files being added.
	 * @param int    $doc_id       Document being posted, or 0.
	 * @param int    $author_id    Post author.
	 * @param string $privacy      Post audience.
	 * @param int    $space_id     Space the post is in (0 = none).
	 * @param bool   $members_only Whether the post is behind the members-only paywall.
	 * @return WP_Error|null
	 */
	private function taken_from_a_post( array $media_ids, int $doc_id, int $author_id, string $privacy, int $space_id, bool $members_only ): ?WP_Error {
		if ( ( ! $media_ids && $doc_id <= 0 ) || ! self::media_engine_ready() ) {
			return null;
		}
		$bridge = \BuddyNext\Bridges\WPMediaVerseBridge::class;
		$repo   = \BuddyNext\Media\MediaClient::repo();
		$levels = array_fill_keys( $media_ids, $bridge::media_privacy_for_post( $privacy, $space_id, $author_id, $members_only ) );
		if ( $doc_id > 0 ) {
			$levels[ $doc_id ] = $bridge::document_privacy_for_post( $privacy, $space_id, $author_id, $members_only );
		}
		foreach ( $levels as $file_id => $level ) {
			// Another member's file never follows this post (sync_post_files()).
			if ( $bridge::owned_by_other( $file_id, $author_id ) || '' === $bridge::settle_level( (string) $repo->get( $file_id, 'privacy' ), $level ) ) {
				continue;
			}
			$shown = $file_id === $doc_id
				? array_merge( $this->document_posts( $author_id, $file_id ), $this->document_posts( $author_id, $file_id, 'under_review' ) )
				: $this->ids_with_media( $file_id, 'published', 'under_review' );
			if ( $shown ) {
				return new WP_Error(
					'media_in_other_post',
					__( 'This file is already in another post, for different people. Upload it again to post it here.', 'buddynext' ),
					array( 'status' => 409 )
				);
			}
		}

		return null;
	}

	/**
	 * Whether media ids can be verified at all.
	 *
	 * @return bool
	 */
	private static function media_engine_ready(): bool {
		$repo = \BuddyNext\Media\MediaClient::repo();
		return $repo && method_exists( $repo, 'get_author' );
	}

	/**
	 * Retrieve many posts by ID in ONE query, hydrated, in the order given.
	 *
	 * The batch counterpart to get(). A caller holding a list of ids — search
	 * hits, bookmarks, a moderation selection — would otherwise loop get() and
	 * issue one query per row; at a page of 20 that is 20 round trips for data
	 * a single IN() answers. Ordering follows $post_ids rather than the table,
	 * because the caller's order is usually meaningful (relevance, for one) and
	 * is lost by the database.
	 *
	 * Visibility is NOT applied here — this is a fetch, not a gate. Callers pass
	 * the ids through filter_visible() first, exactly as the feed does.
	 *
	 * @param array<int,int> $post_ids Post IDs.
	 * @return array<int,array<string,mixed>> Hydrated posts, missing ids skipped.
	 */
	public function get_many( array $post_ids ): array {
		global $wpdb;

		// (int) + a positive filter, NOT absint(). absint() returns the ABSOLUTE
		// value, so a negative id silently becomes a different, real post: -5 read
		// as post 5 and get_many() handed back a post nobody asked for. It only
		// showed when post 5 happened to exist, which made it look like a flaky
		// test rather than the id-coercion bug it is.
		$post_ids = array_values(
			array_unique(
				array_filter(
					array_map( 'intval', $post_ids ),
					static fn( int $id ): bool => $id > 0
				)
			)
		);
		if ( empty( $post_ids ) ) {
			return array();
		}

		// All-integer list, so it is embedded rather than bound — the same idiom
		// the counter and review queries above use.
		$ids_in = implode( ',', $post_ids );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			"SELECT * FROM {$wpdb->prefix}bn_posts WHERE id IN ({$ids_in})",
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$by_id = array();
		foreach ( (array) $rows as $row ) {
			$by_id[ (int) $row['id'] ] = $this->hydrate( $row );
		}

		$ordered = array();
		foreach ( $post_ids as $id ) {
			if ( isset( $by_id[ $id ] ) ) {
				$ordered[] = $by_id[ $id ];
			}
		}

		return $ordered;
	}

	/**
	 * Retrieve a single post by ID.
	 *
	 * Returns null when the post does not exist. For poll posts, the returned
	 * array includes a 'poll_options' key with the options rows.
	 *
	 * @param int $post_id Post ID.
	 * @return array|null
	 */
	public function get( int $post_id ): ?array {
		global $wpdb;

		$cache_key = "post_{$post_id}";
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );

		if ( false !== $cached ) {
			// The cached copy froze the source post's title and cover at the time it was
			// stored; read them live again, as hydrate() does. Redis hands a stored null (a
			// missing post) back as '', so anything but an array is "no such post".
			return is_array( $cached ) ? self::with_live_source( $cached ) : null;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}bn_posts WHERE id = %d",
				$post_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( null === $row ) {
			wp_cache_set( $cache_key, null, self::CACHE_GROUP, self::CACHE_TTL );
			return null;
		}

		$post = $this->hydrate( $row );
		wp_cache_set( $cache_key, $post, self::CACHE_GROUP, self::CACHE_TTL );

		return $post;
	}

	/**
	 * The files a post carries: its attached media, or the document of a document post.
	 *
	 * @since 1.3.6
	 *
	 * @param array<string,mixed> $post Post row or create() data: type, media_ids, link_meta.
	 * @return int[]
	 */
	public static function file_ids( array $post ): array {
		$files = array_map( 'intval', (array) self::decode_json_field( $post['media_ids'] ?? null ) );
		if ( 'document' === ( $post['type'] ?? '' ) ) {
			$files[] = (int) ( ( (array) self::decode_json_field( $post['link_meta'] ?? null ) )['doc_id'] ?? 0 );
		}

		return array_values( array_unique( array_filter( $files ) ) );
	}

	/**
	 * Tell listeners which files a post that is gone carried.
	 *
	 * @since 1.3.6
	 *
	 * @param array<string,mixed> $post Post row: user_id, type, media_ids, link_meta.
	 * @return void
	 */
	public static function announce_files_left( array $post ): void {
		$files = self::file_ids( $post );
		if ( $files ) {
			/**
			 * Fires after a post stopped carrying files: it was deleted, a moderator took it down, or an edit removed them.
			 *
			 * @since 1.3.6
			 *
			 * @param int[] $media_ids Files the post carried. They still exist.
			 * @param int   $author_id Author of the post.
			 */
			do_action( 'buddynext_post_files_left', $files, (int) $post['user_id'] );
		}
	}

	/**
	 * Invalidate the cached copy of a single post.
	 *
	 * Exposed so collaborators that mutate a post's denormalised state without
	 * going through PostService — notably PollService when a vote changes an
	 * option's vote_count — can drop the stale `get()` cache. Without this the
	 * feed served stale poll tallies (and, on a persistent object cache, could
	 * pin an out-of-date options set) until the entry expired.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public static function flush_cache( int $post_id ): void {
		wp_cache_delete( "post_{$post_id}", self::CACHE_GROUP );
	}

	/**
	 * Ensure a post array carries its poll options.
	 *
	 * The feed queries select bare `bn_posts` rows and never join poll options,
	 * so every surface that renders a card from a raw feed row (home feed, hashtag
	 * feed, REST pagination) has to attach them before handing the post to
	 * `partials/post-card.php`. That hydration used to be copy-pasted into each
	 * template; one copy (the hashtag feed) was missing, so polls there rendered
	 * as plain text. This is the single shared path: type-gated, no-op when the
	 * options are already present, and instantiated directly (no container) so it
	 * works on every front-end route regardless of bootstrap order.
	 *
	 * @param array<string,mixed> $post Post array (must have 'id' + 'type').
	 * @return array<string,mixed> The post with 'poll_options' populated for polls.
	 */
	public static function attach_poll_options( array $post ): array {
		if ( 'poll' !== ( $post['type'] ?? '' ) || ! empty( $post['poll_options'] ) ) {
			return $post;
		}

		// Fetch the OPTIONS, not the whole post.
		//
		// This called get(), which hydrates an entire post row (author, counts, reactions,
		// everything) purely to read one nested array off it — once per poll on the page. The
		// guard above keeps it to polls that arrived without their options, so it was never the
		// 20-queries-per-feed the card implies, but it was still a full post hydration bought
		// to answer a question one small indexed query already answers.
		$options = ( new self() )->fetch_poll_options( (int) ( $post['id'] ?? 0 ) );

		if ( ! empty( $options ) ) {
			$post['poll_options'] = $options;
		}
		return $post;
	}

	/**
	 * Count a user's published posts (the figure profile/edit surfaces show).
	 *
	 * Deliberately uncached: the value changes across many write paths (publish,
	 * delete, moderation removal, scheduled publish) and the query is a single
	 * indexed COUNT, so a stale cache costs more than the read.
	 *
	 * @param int $user_id Author user ID.
	 * @return int
	 */
	public function user_post_count( int $user_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts WHERE user_id = %d AND status = 'published'",
				$user_id
			)
		);
	}

	/**
	 * The author's queue: posts waiting for their publish time, and drafts taken out of that
	 * queue (cancelled by the author or an admin, or abandoned after failed publishes). Nothing
	 * else shows a draft to its author, so without these a cancelled post is hidden from them.
	 * A card a media source withdrew is also 'draft' but is not the author's to manage, and
	 * neither is an integration card a partner unpublished (a discussion taken down, say).
	 *
	 * @return string SQL condition on bn_posts for one placeholder (user id).
	 */
	private function queue_condition(): string {
		// sanitize_key() leaves only [a-z0-9_-], so the list is safe inside the fragment and adds no placeholder.
		$partner = "'" . implode( "','", array_filter( array_map( 'sanitize_key', self::partner_card_types() ) ) ) . "'";

		return "user_id = %d AND ( status = 'scheduled' OR ( status = 'draft' AND scheduled_at IS NULL
			AND type NOT IN ( {$partner} )
			AND JSON_EXTRACT( IF( JSON_VALID( link_meta ), link_meta, '{}' ), '$.media_withdrawn' ) IS NULL ) )";
	}

	/**
	 * List a user's own queued posts (scheduled, soonest first, then drafts returned from the
	 * queue by their last change), hydrated through the canonical mapper. Powers the owner-only
	 * profile "Scheduled" tab and GET /me/scheduled-posts.
	 *
	 * @param int         $user_id Author user ID.
	 * @param int         $limit   Rows per page (1-100). Default 20.
	 * @param string|null $cursor  Keyset cursor from a previous page; null for the first.
	 * @return array{items: array<int,array<string,mixed>>, next_cursor: string|null}
	 */
	public function user_scheduled_posts( int $user_id, int $limit = 20, ?string $cursor = null ): array {
		if ( $user_id <= 0 ) {
			return array(
				'items'       => array(),
				'next_cursor' => null,
			);
		}

		global $wpdb;
		$page          = $this->keyset_page(
			"SELECT *, COALESCE( scheduled_at, updated_at ) AS bn_cursor_ts, id AS bn_cursor_id FROM {$wpdb->prefix}bn_posts
			 WHERE " . $this->queue_condition(),
			array( $user_id ),
			array( 'COALESCE( scheduled_at, updated_at )', 'id' ),
			true,
			$cursor,
			$limit
		);
		$page['items'] = array_map( array( $this, 'hydrate' ), $page['items'] );
		return $page;
	}

	/**
	 * Count a user's queued posts (see queue_condition()) — the figure the owner-only "Scheduled"
	 * tab badge shows.
	 *
	 * @param int $user_id Author user ID.
	 * @return int
	 */
	public function user_scheduled_count( int $user_id ): int {
		global $wpdb;

		$sql = "SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts WHERE " . $this->queue_condition();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- queue_condition() is a fixed fragment with one placeholder.
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $user_id ) );
	}

	/**
	 * List a user's own posts held for pre-moderation approval, newest first,
	 * hydrated through the canonical mapper. Powers the owner-only profile
	 * "Pending" tab.
	 *
	 * Distinct from get_pending_by_author(), which serves GET /me/pending-posts
	 * and returns a narrow raw row for a JSON client. This one returns the same
	 * hydrated shape user_scheduled_posts() does, because it feeds the same
	 * post-card template.
	 *
	 * @since 1.1.6
	 *
	 * @param int         $user_id Author user ID.
	 * @param int         $limit   Rows per page (1-100). Default 20.
	 * @param string|null $cursor  Keyset cursor from a previous page; null for the first.
	 * @return array{items: array<int,array<string,mixed>>, next_cursor: string|null}
	 */
	public function user_pending_posts( int $user_id, int $limit = 20, ?string $cursor = null ): array {
		if ( $user_id <= 0 ) {
			return array(
				'items'       => array(),
				'next_cursor' => null,
			);
		}

		global $wpdb;
		$page          = $this->keyset_page(
			"SELECT *, created_at AS bn_cursor_ts, id AS bn_cursor_id FROM {$wpdb->prefix}bn_posts
			 WHERE user_id = %d AND status = 'pending'",
			array( $user_id ),
			array( 'created_at', 'id' ),
			false,
			$cursor,
			$limit
		);
		$page['items'] = array_map( array( $this, 'hydrate' ), $page['items'] );
		return $page;
	}

	/**
	 * Count a user's posts awaiting approval - the figure the owner-only
	 * "Pending" tab badge shows.
	 *
	 * @since 1.1.6
	 *
	 * @param int $user_id Author user ID.
	 * @return int
	 */
	public function user_pending_count( int $user_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts WHERE user_id = %d AND status = 'pending'",
				$user_id
			)
		);
	}

	/**
	 * List a user's recent replies (post comments), newest first, joined to the
	 * post they replied on. Powers the profile "Replies" tab.
	 *
	 * Deliberately uncached: the profile view runs this once per page and the
	 * query is an indexed join capped at $limit rows.
	 *
	 * Rows are limited to parent posts the VIEWER may see, and that is a security
	 * filter, not a nicety: this query selects `p.content AS post_content` and the
	 * template renders it as the reply's context. Unfiltered, replying to a private
	 * post published that post's opening words to anyone who opened the replier's
	 * profile — verified against a logged-out read before this was added.
	 *
	 * It is also the better answer for the member. A row whose parent the viewer
	 * cannot see is a dead end: the card links to that post, which would refuse them.
	 * Dropping the row loses nothing they could have reached anyway.
	 *
	 * KNOWN LIMIT: the predicate is `public OR mine`, so a followers-only or in-space
	 * reply is hidden even from someone entitled to see it. That under-reports, which
	 * is the safe direction; a fully viewer-aware version needs FeedService's
	 * relationship clauses (follow / connection / space membership) rather than a flat
	 * predicate.
	 *
	 * @param int         $user_id   Comment author user ID.
	 * @param int         $limit     Rows per page (1-100). Default 20.
	 * @param int         $viewer_id Who is looking (0 = logged out). Gates the PARENT post.
	 * @param string|null $cursor    Keyset cursor from a previous page; null for the first.
	 * @return array{items: array<int,array<string,mixed>>, next_cursor: string|null}
	 */
	public function user_replies( int $user_id, int $limit = 20, int $viewer_id = 0, ?string $cursor = null ): array {
		if ( $user_id <= 0 ) {
			return array(
				'items'       => array(),
				'next_cursor' => null,
			);
		}

		global $wpdb;
		// A replier hidden from the viewer lists nothing; the parent post is gated below.
		$hidden = buddynext_service( 'privacy' )->hidden_members_where( 'c.user_id', $viewer_id );
		$page   = $this->keyset_page(
			"SELECT c.id, c.content, c.created_at, c.object_id,
			        p.content AS post_content, p.content_warning AS post_content_warning, p.content_warning_type AS post_content_warning_type, p.type AS post_type,
			        u.display_name AS post_author_name,
			        c.created_at AS bn_cursor_ts, c.id AS bn_cursor_id
			 FROM {$wpdb->prefix}bn_comments c
			 INNER JOIN {$wpdb->prefix}bn_posts p ON p.id = c.object_id AND c.object_type = 'post'
			 INNER JOIN {$wpdb->users} u ON u.ID = p.user_id
			 WHERE c.user_id = %d {$hidden}
			   AND ( c.is_hidden = 0 OR c.user_id = %d )
			   AND p.status = 'published'
			   AND ( p.privacy = 'public' OR p.user_id = %d )",
			array( $user_id, $viewer_id, $viewer_id ),
			array( 'c.created_at', 'c.id' ),
			false,
			$cursor,
			$limit
		);

		return $this->only_readable( $page, 'object_id', $viewer_id );
	}

	/**
	 * Keep the rows of a profile list whose post the viewer may read.
	 *
	 * The Replies and Likes lists select by "published and public", which is not
	 * the whole rule: a post in a private or secret space is stored public when
	 * the client sends no audience, a private account's public post is for its
	 * followers, and a block hides both ways. filter_visible() is the one place
	 * that knows all of it, so the page goes through it. A page can come back
	 * shorter than asked; the cursor still moves past the rows that were dropped.
	 *
	 * @param array{items: array<int, mixed>, next_cursor: ?string} $page      Keyset page.
	 * @param string                                                $id_key    Field holding the post id on each row.
	 * @param int                                                   $viewer_id Viewer (0 = logged out).
	 * @return array{items: array<int, mixed>, next_cursor: ?string}
	 */
	private function only_readable( array $page, string $id_key, int $viewer_id ): array {
		$ids = array();
		foreach ( $page['items'] as $row ) {
			$ids[] = (int) ( is_array( $row ) ? ( $row[ $id_key ] ?? 0 ) : ( $row->$id_key ?? 0 ) );
		}

		$readable      = array_flip( $this->filter_visible( $ids, $viewer_id ) );
		$page['items'] = array_values(
			array_filter(
				$page['items'],
				static function ( $row ) use ( $readable, $id_key ): bool {
					return isset( $readable[ (int) ( is_array( $row ) ? ( $row[ $id_key ] ?? 0 ) : ( $row->$id_key ?? 0 ) ) ] );
				}
			)
		);

		return $page;
	}

	/**
	 * List the published posts a user has reacted to, newest reaction first,
	 * hydrated through the canonical mapper. Powers the profile "Likes" tab.
	 *
	 * Rows are limited to posts the VIEWER may see. Without that filter this leaked:
	 * the Likes tab renders the liked post's own content, so liking a private post
	 * published its text to anyone who opened your profile. See user_replies() for
	 * the full note.
	 *
	 * @param int         $user_id   Reacting user ID.
	 * @param int         $limit     Rows per page (1-100). Default 20.
	 * @param int         $viewer_id Who is looking (0 = logged out). Gates the LIKED post.
	 * @param string|null $cursor    Keyset cursor from a previous page; null for the first.
	 * @return array{items: array<int,array<string,mixed>>, next_cursor: string|null}
	 */
	public function user_liked_posts( int $user_id, int $limit = 20, int $viewer_id = 0, ?string $cursor = null ): array {
		if ( $user_id <= 0 ) {
			return array(
				'items'       => array(),
				'next_cursor' => null,
			);
		}

		global $wpdb;
		// bn_reactions has no surrogate id (PRIMARY KEY user_id, object_type,
		// object_id), so the liked post's id breaks ties on the reaction time.
		$page          = $this->keyset_page(
			"SELECT p.*, r.created_at AS bn_cursor_ts, r.object_id AS bn_cursor_id
			 FROM {$wpdb->prefix}bn_reactions r
			 INNER JOIN {$wpdb->prefix}bn_posts p ON p.id = r.object_id AND r.object_type = 'post'
			 WHERE r.user_id = %d
			   AND p.status = 'published'
			   AND ( p.privacy = 'public' OR p.user_id = %d )",
			array( $user_id, $viewer_id ),
			array( 'r.created_at', 'r.object_id' ),
			false,
			$cursor,
			$limit
		);
		$page          = $this->only_readable( $page, 'id', $viewer_id );
		$page['items'] = array_map( array( $this, 'hydrate' ), $page['items'] );
		return $page;
	}

	/**
	 * One keyset page of a profile list (Scheduled, Pending, Replies, Likes).
	 *
	 * Appends the cursor predicate, a two-key ORDER BY and LIMIT n+1 to $sql,
	 * then builds the next cursor from the last row kept. $sql must select the
	 * two sort keys as `bn_cursor_ts` and `bn_cursor_id`; both are stripped from
	 * the returned rows. Never OFFSET: page 500 of a long history costs what
	 * page 1 does, on the (user_id, created_at) indexes these tables carry.
	 *
	 * @param string                      $sql      SELECT ... WHERE ... with %-placeholders, no ORDER BY/LIMIT.
	 * @param array<int, mixed>           $params   Values for $sql's placeholders.
	 * @param array{0: string, 1: string} $keys Timestamp and id columns, as written in $sql.
	 * @param bool                        $asc      Oldest first (true) or newest first (false).
	 * @param string|null                 $cursor   Cursor from a previous page; null or invalid = first page.
	 * @param int                         $per_page Rows per page, clamped to 1-100.
	 * @return array{items: array<int,array<string,mixed>>, next_cursor: string|null}
	 */
	private function keyset_page( string $sql, array $params, array $keys, bool $asc, ?string $cursor, int $per_page ): array {
		global $wpdb;

		$per_page        = max( 1, min( FeedService::MAX_PER_PAGE, $per_page ) );
		$dir             = $asc ? 'ASC' : 'DESC';
		$cmp             = $asc ? '>' : '<';
		list( $ts, $id ) = $keys;

		$decoded = null !== $cursor && '' !== $cursor ? CursorCodec::decode( $cursor ) : null;
		if ( null !== $decoded ) {
			$sql     .= " AND ( {$ts} {$cmp} %s OR ( {$ts} = %s AND {$id} {$cmp} %d ) )";
			$params[] = $decoded['created_at'];
			$params[] = $decoded['created_at'];
			$params[] = $decoded['id'];
		}
		$sql     .= " ORDER BY {$ts} {$dir}, {$id} {$dir} LIMIT %d";
		$params[] = $per_page + 1;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- $sql is built from fixed fragments; every value is a placeholder.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A );

		$next = null;
		if ( count( $rows ) > $per_page ) {
			$rows = array_slice( $rows, 0, $per_page );
			$last = end( $rows );
			$next = CursorCodec::encode( (string) $last['bn_cursor_ts'], (int) $last['bn_cursor_id'] );
		}

		foreach ( $rows as $i => $row ) {
			unset( $rows[ $i ]['bn_cursor_ts'], $rows[ $i ]['bn_cursor_id'] );
		}

		return array(
			'items'       => array_values( $rows ),
			'next_cursor' => $next,
		);
	}

	/**
	 * Count a user's total post replies (comments on posts) — the figure the
	 * profile "Replies" tab badge shows.
	 *
	 * Uncached for the same reason as user_post_count(): the value moves across
	 * several write paths and the query is a single indexed COUNT.
	 *
	 * @param int $user_id Comment author user ID.
	 * @return int
	 */
	public function reply_count( int $user_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_comments WHERE user_id = %d AND object_type = 'post'",
				$user_id
			)
		);
	}

	/**
	 * Count the posts a user has reacted to — the figure the profile "Likes"
	 * tab badge shows.
	 *
	 * @param int $user_id Reacting user ID.
	 * @return int
	 */
	public function reaction_count( int $user_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_reactions WHERE user_id = %d AND object_type = 'post'",
				$user_id
			)
		);
	}

	/**
	 * Whether a post in this state has never been visible to another member.
	 *
	 * The edit window exists so nobody rewrites history other members have already
	 * read. A post nobody has been allowed to read yet is therefore exempt from it.
	 *
	 * This is a method rather than a literal in two places because it WAS a literal
	 * in two places, and they drifted: the server tested only 'scheduled' behind a
	 * variable named $is_pending, and the post-card template mirrored the same
	 * mistake with $bn_is_scheduled. A member whose post was held for moderation
	 * lost the ability to edit it while it sat in the queue - and once the window
	 * closed, deleting it was the only way out.
	 *
	 * @since 1.1.6
	 *
	 * @param string $status Post status.
	 * @return bool
	 */
	public static function is_pre_publication( string $status ): bool {
		return ! empty( self::STATUSES[ $status ]['pre_publication'] );
	}

	/**
	 * Whether a post is still inside the edit window for this user.
	 *
	 * The one rule behind update(), the web post card and the REST can_edit flag:
	 * buddynext_post_edit_window minutes (0 = unlimited) after created_at.
	 * Administrators and posts nobody has read yet (see is_pre_publication())
	 * are always inside it.
	 *
	 * @param string $created_at Post created_at (UTC, MySQL format).
	 * @param string $status     Post status.
	 * @param int    $user_id    The would-be editor.
	 * @return bool
	 */
	public static function within_edit_window( string $created_at, string $status, int $user_id ): bool {
		$window = (int) get_option( 'buddynext_post_edit_window', 60 );
		if ( $window <= 0 || self::is_pre_publication( $status ) || buddynext_can( $user_id, 'buddynext-feed/edit-any-post' ) ) {
			return true;
		}
		$created = (int) strtotime( $created_at . ' UTC' );
		return $created > 0 && ( time() - $created ) <= $window * MINUTE_IN_SECONDS;
	}

	/**
	 * Whether a post carries anything to show: text (tags stripped, so `<p></p>`
	 * is empty), a photo, a poll, a link, an attached document or a shared original.
	 *
	 * The one emptiness rule for create() and update(). A photo, poll, link or
	 * document post with no text is a real post.
	 *
	 * @since 1.3.1
	 *
	 * @param array<string, mixed> $data Post fields (create input or the post as an edit leaves it).
	 * @return bool
	 */
	public static function has_body( array $data ): bool {
		return '' !== trim( (string) ( $data['content'] ?? '' ) )
			|| ( ! empty( $data['media_ids'] ) && is_array( $data['media_ids'] ) )
			|| ( ! empty( $data['options'] ) && is_array( $data['options'] ) )
			|| '' !== trim( (string) ( $data['link_url'] ?? '' ) )
			|| ( 'document' === ( $data['type'] ?? '' ) && ! empty( $data['link_meta'] ) )
			|| ! empty( $data['shared_post_id'] );
	}

	/**
	 * Whether a post card renders text the feed's inline editor can edit.
	 *
	 * The Edit control and the editor must agree. The editor edits the card's
	 * text body, and not every card has one: a photo, file, link, poll or share
	 * with no caption renders none, and a typed card drawn by a bridge renderer
	 * (a blog article, a forum discussion) is edited at its source, not here.
	 * Offering Edit on those failed on click with "This post cannot be edited".
	 *
	 * Mirrors the branches in templates/parts/post-body.php.
	 *
	 * @since 1.2.1
	 *
	 * @param string $type    Post type.
	 * @param string $content Post content.
	 * @return bool
	 */
	public static function has_editable_text( string $type, string $content ): bool {
		if ( in_array( $type, array( 'text', 'activity', 'announcement' ), true ) ) {
			return true;
		}
		// A caption-less photo, file or link still gets Edit: the editor creates the caption box.
		if ( in_array( $type, array( 'photo', 'file', 'link' ), true ) ) {
			return true;
		}
		if ( in_array( $type, array( 'share', 'poll' ), true ) ) {
			return '' !== trim( $content );
		}
		// A forum discussion card shows the topic from its forum; edit it there.
		if ( 'discussion' === $type ) {
			return false;
		}
		// Any other type: a registered renderer owns the body. Without one, a card
		// whose partner is gone holds only a system sentence; a type the site added
		// itself is plain text.
		return ! has_filter( 'buddynext_render_post_body_' . $type ) && ! self::is_orphaned_card( $type );
	}

	/**
	 * Whether a post is a partner's card and that partner is not here to draw it.
	 *
	 * Renderers exist only while their plugin runs, so a deactivated partner leaves
	 * cards holding a verb and a link to a page that no longer resolves. Those show
	 * a neutral line and cannot be edited. A type added through the allowed-types
	 * filter with no renderer is the site's own plain text, so it is not an orphan.
	 *
	 * @since 1.2.8
	 *
	 * @param string $type Post type.
	 * @return bool
	 */
	public static function is_orphaned_card( string $type ): bool {
		if ( 'discussion' === $type ) {
			return ! has_filter( 'buddynext_discussion_card_url' );
		}
		if ( in_array( $type, array( 'text', 'activity', 'announcement', 'photo', 'file', 'link', 'poll', 'share' ), true )
			|| has_filter( 'buddynext_render_post_body_' . $type ) ) {
			return false;
		}
		return in_array( $type, self::ALLOWED_TYPES, true ) || ! in_array( $type, self::allowed_types(), true );
	}

	/**
	 * Whether a user may set the members-only flag on a post.
	 *
	 * Members-only is an owner control: a site admin (manage_options) may gate any
	 * post; an owner or moderator of the post's space may gate posts in that space.
	 * A regular author cannot paywall their own post.
	 *
	 * @param int $user_id  Author making the request.
	 * @param int $space_id Post's space (0 = profile/site feed).
	 * @return bool
	 */
	public function can_gate_post( int $user_id, int $space_id ): bool {
		if ( user_can( $user_id, 'manage_options' ) ) {
			return true;
		}
		if ( $space_id > 0 && function_exists( 'buddynext_can' ) ) {
			return (bool) buddynext_can( $user_id, 'buddynext-moderate-space', array( 'space_id' => $space_id ) );
		}
		return false;
	}

	/**
	 * Resolve the members-only paywall for a post + viewer.
	 *
	 * The ONE place the gate is decided, so the REST/app feed
	 * (FeedController::enrich_items_for_rest) and the web SSR post card
	 * (partials/post-card.php) behave identically and neither can leak a gated
	 * body the other hides. Returns whether the viewer is locked out and, if so,
	 * the teaser to show in place of the body and the call-to-action.
	 *
	 * Free→Pro seam: access defaults to "any logged-in member" and the CTA to a
	 * guest login prompt; Pro filters buddynext_members_only_has_access (paid
	 * entitlement) and buddynext_members_only_cta (buyable-plan "become a member",
	 * hidden when nothing is on sale).
	 *
	 * @param array $post   A hydrated post (needs id, user_id, space_id, content, members_only).
	 * @param int   $viewer Current user ID (0 = guest).
	 * @return array{locked:bool,teaser:string,cta:array<string,string>}
	 */
	public function members_only_gate( array $post, int $viewer ): array {
		$open = array(
			'locked' => false,
			'teaser' => '',
			'cta'    => array(),
		);
		if ( empty( $post['members_only'] ) ) {
			return $open;
		}

		$author_id = (int) ( $post['user_id'] ?? 0 );
		$post_ctx  = array(
			'id'           => (int) ( $post['id'] ?? 0 ),
			'user_id'      => $author_id,
			'space_id'     => $post['space_id'] ?? null,
			'members_only' => true,
		);

		$has_access = ( $viewer > 0 && $viewer === $author_id )
			|| self::opened_for_review( $post, $viewer )
			|| (bool) apply_filters( 'buddynext_members_only_has_access', ( $viewer > 0 ), $viewer, $post_ctx );
		if ( $has_access ) {
			return $open;
		}

		$default_cta = ( $viewer > 0 )
			? array()
			: array(
				'label' => __( 'Log in to view', 'buddynext' ),
				// BuddyNext's login screen, returning to this post (same in the page and REST).
				'url'   => \BuddyNext\Core\PageRouter::login_url( \BuddyNext\Core\PageRouter::post_url( (int) ( $post['id'] ?? 0 ) ) ),
			);

		return array(
			'locked' => true,
			'teaser' => $this->members_only_teaser( buddynext_member_text( 'post', (int) ( $post['id'] ?? 0 ), (string) ( $post['content'] ?? '' ) ) ),
			'cta'    => (array) apply_filters( 'buddynext_members_only_cta', $default_cta, $viewer, $post_ctx ),
		);
	}

	/**
	 * The post as this viewer may see it: the members-only paywall applied.
	 *
	 * The one place that knows which fields carry a post's body. A viewer without
	 * access gets the teaser instead of the content, and no media, link URL or link
	 * preview (title, description, image); `is_locked` and `members_only_cta` say
	 * so. The author and viewers the access filter grants get the post unchanged.
	 *
	 * Every surface (REST feeds and single post, the post card, the Explore card,
	 * the single-post head meta) renders the result of this, so a field added to
	 * posts later is redacted everywhere at once. Each surface used to strip its own
	 * list and the REST copy missed link_url and link_meta (card 10369172985).
	 *
	 * @param array<string,mixed> $post   Hydrated post.
	 * @param int                 $viewer Viewer user ID (0 = guest).
	 * @return array<string,mixed>
	 */
	public function members_only_view( array $post, int $viewer ): array {
		$gate              = $this->members_only_gate( $post, $viewer );
		$post['is_locked'] = $gate['locked'];
		if ( ! $gate['locked'] ) {
			return $post;
		}
		$post['content']          = $gate['teaser'];
		$post['media_ids']        = array();
		$post['link_url']         = '';
		$post['link_meta']        = null;
		$post['members_only_cta'] = $gate['cta'];
		return $post;
	}

	/**
	 * May this post be shared outside the community (social networks, messaging)?
	 *
	 * Yes when anyone who opens the link sees it: the site is not a private
	 * community, the post is published, public and not members-only, and its
	 * space (if any) shows content to logged-out visitors. Link scrapers visit as
	 * guests, so this is also exactly when a link preview carries the post. The
	 * web share dialog and the REST `shareable` field both read this one answer.
	 *
	 * @param array<string,mixed> $post Hydrated post (privacy, members_only, space_id, status).
	 * @return bool
	 */
	public function is_publicly_shareable( array $post ): bool {
		$space_id  = (int) ( $post['space_id'] ?? 0 );
		$shareable = ! \BuddyNext\Core\PrivateCommunity::is_enabled()
			&& 'public' === (string) ( $post['privacy'] ?? 'public' )
			&& empty( $post['members_only'] )
			&& 'published' === (string) ( $post['status'] ?? 'published' )
			&& ( 0 === $space_id || \BuddyNext\Spaces\SpaceVisibility::can_view_content( ( new \BuddyNext\Spaces\SpaceService() )->get( $space_id ), 0 ) );

		/**
		 * Filter whether a post may be shared outside the community.
		 *
		 * @since 1.2.4
		 *
		 * @param bool                $shareable Whether the post is public to anyone with the link.
		 * @param array<string,mixed> $post      Hydrated post.
		 */
		return (bool) apply_filters( 'buddynext_post_publicly_shareable', $shareable, $post );
	}

	/**
	 * The most of a members-only post that may ever be shown as a teaser.
	 *
	 * A teaser exists to withhold the rest, so it is capped below 1.0 — the gate
	 * must always keep something back, no matter what the owner setting or the
	 * teaser-fraction filter asks for. 0.95 leaves at least a twentieth locked.
	 */
	public const MEMBERS_ONLY_TEASER_MAX = 0.95;

	/**
	 * Teaser shown for a locked members-only post: a fraction of the body's words
	 * (owner-tunable, default 25%, capped at MEMBERS_ONLY_TEASER_MAX), nothing for
	 * posts under 40 words.
	 *
	 * @param string $text Plain-text post body.
	 * @return string
	 */
	public function members_only_teaser( string $text ): string {
		$words = preg_split( '/\s+/', trim( $text ), -1, PREG_SPLIT_NO_EMPTY );
		$count = is_array( $words ) ? count( $words ) : 0;
		if ( $count < 40 ) {
			return '';
		}
		// Owner control: Settings -> Activity Feed -> "Members-only teaser length (%)",
		// stored as a 0-100 percent (default 25). The developer filter still wins on
		// top for a site that wants per-context logic.
		//
		// The fraction is capped at MEMBERS_ONLY_TEASER_MAX (0.95), NOT 1.0: a
		// members-only teaser must by definition always withhold SOMETHING, or the
		// locked CTA renders next to the entire post body and the paywall is a
		// no-op. At 100% (which the slider used to accept, and a hand-crafted POST
		// could still persist) every word was returned as the "teaser" — one drag
		// disabled the whole feature. Capping here is the backstop; the setting's
		// max and its sanitizer also stop the owner reaching 100 (card 10285238883).
		$percent  = (int) get_option( 'buddynext_members_only_teaser_percent', 25 );
		$fraction = (float) apply_filters(
			'buddynext_members_only_teaser_fraction',
			max( 0.0, min( self::MEMBERS_ONLY_TEASER_MAX, $percent / 100 ) )
		);
		$fraction = max( 0.0, min( self::MEMBERS_ONLY_TEASER_MAX, $fraction ) );
		$take     = (int) floor( $count * $fraction );
		if ( $take < 1 ) {
			return '';
		}
		return implode( ' ', array_slice( $words, 0, $take ) ) . '…';
	}

	/**
	 * Whether a post audience takes in every member of the Space the post sits in.
	 *
	 * The anonymous half of post_audience_clause(): the levels that need no question about who is reading.
	 *
	 * @since 1.3.6
	 *
	 * @param string $privacy Post privacy.
	 * @return bool
	 */
	public static function is_for_whole_space( string $privacy ): bool {
		return in_array( $privacy, array( 'public', 'space_members', 'members' ), true );
	}

	/**
	 * Resolve the visibility WP_Error a viewer should receive for a single post.
	 *
	 * Single source of truth for the per-post privacy gate that PostController::get_post()
	 * applies and that the engagement-read endpoints (comments list, reaction count /
	 * reactor list, poll results) reuse so they never leak engagement data on a post
	 * the viewer may not see. Applies, in order:
	 *   1. Author hidden from the viewer (a block either way, a hide-posts suspension
	 *      or a shadow ban; staff and the author see through it) — a 404 WP_Error so
	 *      the post's existence is not disclosed.
	 *   2. Secret/hidden-space membership — non-members (and non-admins) get a 404.
	 *   3. Followers-only privacy, or a private account's own-timeline post — a
	 *      non-follower (and non-author) gets a 403.
	 *   4. Private privacy — anyone but the author gets a 403.
	 * The author always passes; admins (manage_options) bypass the space gate. A
	 * missing post yields a 404. Returns null when the viewer may see the post.
	 *
	 * Shares its services with filter_visible()/get_post (blocks, follows, spaces,
	 * space members, SpaceTypeRegistry) so the gate logic lives in exactly one place.
	 *
	 * @param int  $post_id          Post to gate.
	 * @param int  $viewer_id        Viewing user ID (0 = guest).
	 * @param bool $past_hidden_author Skip gate 1 only, to ask whether a hidden author is the sole reason (since 1.3.1).
	 * @return WP_Error|null A 404/403 WP_Error when the post is not viewable; null otherwise.
	 */
	public function visibility_error( int $post_id, int $viewer_id, bool $past_hidden_author = false ): ?WP_Error {
		$post = $this->get( $post_id );
		if ( null === $post ) {
			return new WP_Error(
				'post_not_found',
				__( 'Post not found.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		$author_id = (int) ( $post['user_id'] ?? 0 );
		$is_author = $author_id > 0 && $author_id === $viewer_id;

		// Gate 1 — author hidden from this viewer: a block either way (not in a space
		// the viewer runs), or the author's hide-posts suspension or shadow ban. Staff
		// and the author see through it. 404 so the post's existence does not leak.
		if ( ! $past_hidden_author && buddynext_service( 'privacy' )->is_hidden_from( $author_id, $viewer_id, (int) ( $post['space_id'] ?? 0 ) ) ) {
			return new WP_Error(
				'post_not_found',
				__( 'Post not found.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		/*
		 * Gate 2 — space-content membership.
		 *
		 * Asks SpaceVisibility, the ONE decision point every space surface reads,
		 * rather than re-deriving the rule here. The hand-rolled version this
		 * replaces tested is_hidden_from_non_members(), which is true for SECRET
		 * only — so a post in a PRIVATE (request-to-join) space was readable by a
		 * fully anonymous visitor who had the id, while the space's own feed
		 * correctly refused them. can_view_content() is visibility-derived, so a
		 * custom registered type is gated without touching this method, and it
		 * also honours the denormalised owner_id column (an owner whose
		 * membership row is missing no longer locks themselves out).
		 */
		$space_id = (int) ( $post['space_id'] ?? 0 );
		if ( $space_id > 0 ) {
			$space = ( new \BuddyNext\Spaces\SpaceService() )->get( $space_id );
			if ( null !== $space && ! \BuddyNext\Spaces\SpaceVisibility::can_view_content( $space, $viewer_id ) ) {
				return new WP_Error(
					'post_not_found',
					__( 'Post not found.', 'buddynext' ),
					array( 'status' => 404 )
				);
			}
		}

		// Gate 3 — followers-only privacy. An admin (manage_options) may read it too:
		// they can already moderate/edit it from the backend, and the space gate
		// above grants them the same bypass (via SpaceVisibility). Gate 4 (private /
		// "Only Me") below stays author-only even for admins.
		//
		// is_followers_only() also covers a private account's own-timeline post.
		$viewer_is_admin = $viewer_id > 0 && user_can( $viewer_id, 'manage_options' );
		$follows         = function_exists( 'buddynext_service' )
			? buddynext_service( 'follows' )
			: new \BuddyNext\SocialGraph\FollowService();
		if ( $this->is_followers_only( $post, $follows ) && ! $is_author && ! $viewer_is_admin ) {
			$is_follower = $viewer_id > 0 && $follows->is_following( $viewer_id, $author_id );
			if ( ! $is_follower ) {
				return new WP_Error(
					'post_forbidden',
					__( 'You do not have permission to view this post.', 'buddynext' ),
					array( 'status' => 403 )
				);
			}
		}

		// Gate 3b — connections-only privacy. Author, a first-degree connection and
		// admins may read; everyone else gets a 403. 'connections' is a real privacy
		// enum (Installer) but was only ever applied as a feed-audience filter, so
		// the single-post gate — and every side action that routes through it
		// (share/react/comment/vote via is_post_hidden_from_viewer) — let anyone read
		// a connections-only post.
		if ( 'connections' === ( $post['privacy'] ?? '' ) && ! $is_author && ! $viewer_is_admin ) {
			$connections = new \BuddyNext\SocialGraph\ConnectionService();
			if ( ! ( $viewer_id > 0 && $connections->are_connected( $viewer_id, $author_id ) ) ) {
				return new WP_Error(
					'post_forbidden',
					__( 'You do not have permission to view this post.', 'buddynext' ),
					array( 'status' => 403 )
				);
			}
		}

		// Gate 3c — signed-in members only. A guest, and a held or suspended member, may not read it.
		// 404, not 403: a 403 would confirm the post exists to someone the audience excludes.
		if ( 'members' === ( $post['privacy'] ?? '' ) && ! $is_author && ! $viewer_is_admin
			&& ! \BuddyNext\Auth\MemberHold::is_active_member( $viewer_id ) ) {
			return new WP_Error(
				'post_not_found',
				__( 'Post not found.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		// Gate 4 — private posts (author-only).
		if ( 'private' === ( $post['privacy'] ?? '' ) && ! $is_author ) {
			return new WP_Error(
				'post_forbidden',
				__( 'You do not have permission to view this post.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		/*
		 * Gate 5 — publication state.
		 *
		 * The four gates above all read `privacy` and none of them read `status`,
		 * so a post that had never been published was gated as though it had. Any
		 * logged-in member could read another member's draft, a post held for
		 * pre-moderation, one auto-hidden by the report threshold, or one its
		 * author had deleted — by id, in full, at 200.
		 *
		 * 404 rather than 403, matching gates 1 and 2: a draft's existence is
		 * itself the author's business, and 403 confirms it.
		 *
		 * Answered from the STATUSES registry rather than a list written out here,
		 * because a list written out here is precisely how `status` came to be
		 * missing from this method. An unknown status is treated as unreadable —
		 * MySQL stores '' for a value the ENUM does not carry, and a corrupt row
		 * should disappear rather than publish itself.
		 */
		// The author keeps their own post only while it is unpublished (draft,
		// pending, scheduled). A post a moderator removed or the report threshold
		// hid is gone for its author too: the takedown notice already sends them
		// to the feed, and nothing on the post is theirs to act on.
		$status        = (string) ( $post['status'] ?? '' );
		$author_exempt = $is_author && ! empty( self::STATUSES[ $status ]['pre_publication'] );
		if ( empty( self::STATUSES[ $status ]['readable'] ) && ! $author_exempt && ! $viewer_is_admin ) {
			return new WP_Error(
				'post_not_found',
				__( 'Post not found.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		// Gate 6 - a photo post whose every file the viewer may no longer open. 404, as for a
		// post the viewer cannot see: an empty card would still say the post exists.
		if ( $this->media_withdrawn_from( $post, $viewer_id ) ) {
			return new WP_Error(
				'post_not_found',
				__( 'Post not found.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		return null;
	}

	/**
	 * Why a member may not READ a post, or null when they may: visibility_error(), except that a site
	 * moderator opens a reported post while the report is open. Reading only: taking part in it, editing
	 * it and being told about it keep asking visibility_error().
	 *
	 * @since 1.3.6
	 *
	 * @param int $post_id   Post.
	 * @param int $viewer_id Viewer (0 = guest).
	 * @return WP_Error|null
	 */
	public function read_error( int $post_id, int $viewer_id ): ?WP_Error {
		$post = $this->get( $post_id );

		return null !== $post && self::opened_for_review( $post, $viewer_id ) ? null : $this->visibility_error( $post_id, $viewer_id );
	}

	/**
	 * Whether a report opens this post to a moderator: published, or held because of its reports.
	 *
	 * @since 1.3.6
	 *
	 * @param array<string,mixed> $post   Post row.
	 * @param int                 $viewer Viewer (0 = guest).
	 * @return bool
	 */
	public static function opened_for_review( array $post, int $viewer ): bool {
		return $viewer > 0 && in_array( (string) ( $post['status'] ?? '' ), array( 'published', 'under_review' ), true )
			&& in_array( (int) ( $post['id'] ?? 0 ), buddynext_service( 'moderation' )->open_for_review( 'post', $viewer ), true );
	}

	/**
	 * Whether a post has nothing left to show this viewer because its media is hidden from them.
	 *
	 * True when the post carries media, the viewer may open none of it (its owner narrowed the
	 * files in WPMediaVerse after posting, to Only me for example), and the author wrote nothing
	 * beside it: no text, link or poll. The card would be an empty body, so every read gate
	 * withdraws it for this viewer. A gallery with one file still visible keeps its card, and the
	 * card comes back by itself once the files are visible again. The author always keeps it.
	 * Answers false without WPMediaVerse, as every media surface degrades open.
	 *
	 * @since 1.3.3
	 *
	 * @param array<string,mixed> $post   Post row or hydrated post.
	 * @param int                 $viewer Viewer (0 = guest).
	 * @return bool
	 */
	public function media_withdrawn_from( array $post, int $viewer ): bool {
		$media = $post['media_ids'] ?? array();
		$media = array_filter( array_map( 'intval', is_array( $media ) ? $media : (array) json_decode( (string) $media, true ) ) );
		if ( array() === $media || ( $viewer > 0 && (int) ( $post['user_id'] ?? 0 ) === $viewer )
			|| '' !== trim( wp_strip_all_tags( (string) ( $post['content'] ?? '' ) ) )
			|| '' !== (string) ( $post['link_url'] ?? '' )
			|| 'poll' === (string) ( $post['type'] ?? '' ) ) {
			return false;
		}

		$privacy = \BuddyNext\Media\MediaClient::privacy();
		if ( ! is_object( $privacy ) || ! method_exists( $privacy, 'can_view' ) ) {
			return false;
		}
		foreach ( $media as $media_id ) {
			if ( $privacy->can_view( $media_id, $viewer ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Resolve an engagement target (object_type/object_id) to the post it belongs to.
	 *
	 * The engagement-read endpoints address content by an (object_type, object_id)
	 * pair: a 'post' target is the post itself; a 'comment' target resolves to the
	 * post the comment hangs on (when that comment's own parent is a post). This is
	 * the single place that mapping lives so the comment/reaction/poll readers all
	 * gate against the same resolved post id.
	 *
	 * @param string $object_type Engagement object type ('post', 'comment', …).
	 * @param int    $object_id   Engagement object ID.
	 * @return int Owning post ID, or 0 when the target has no gateable post
	 *             (unknown type, missing row, or a comment on a non-post object).
	 */
	public function resolve_post_id( string $object_type, int $object_id ): int {
		if ( $object_id <= 0 ) {
			return 0;
		}

		if ( 'post' === $object_type ) {
			return $object_id;
		}

		if ( ! $this->governs_engagement_type( $object_type ) ) {
			return 0;
		}

		if ( 'comment' === $object_type && function_exists( 'buddynext_service' ) ) {
			$comments = buddynext_service( 'comments' );
			if ( $comments instanceof \BuddyNext\Comments\CommentService ) {
				// Walk UP the reply chain to the root post. A top-level comment points
				// at ('post', post_id); a nested reply points at ('comment', parent_id),
				// so resolving one level only handled top-level comments — a reaction on
				// a reply-to-a-reply resolved to 0 and skipped the visibility gate, so it
				// could be placed on a reply under a post in a space the actor cannot see
				// (card 10264292715). Bounded so a corrupt ancestry cycle cannot spin.
				$current_type = 'comment';
				$current_id   = $object_id;
				for ( $depth = 0; $depth < 20 && 'comment' === $current_type && $current_id > 0; $depth++ ) {
					$comment = $comments->get( $current_id );
					if ( null === $comment ) {
						return 0;
					}
					$current_type = (string) ( $comment['object_type'] ?? '' );
					$current_id   = (int) ( $comment['object_id'] ?? 0 );
				}
				if ( 'post' === $current_type && $current_id > 0 ) {
					return $current_id;
				}
			}
		}

		return 0;
	}

	/**
	 * Whether this post-privacy gate governs a given engagement object type.
	 *
	 * The engagement read/write gates ({@see \BuddyNext\REST\BaseRestController})
	 * ask this before trusting {@see self::resolve_post_id()}: a type this gate does
	 * NOT govern must be treated as hidden by default, not served — so a new
	 * reactable/commentable object added without teaching the resolver about it
	 * fails safe instead of silently skipping post-privacy. Keep this set in sync
	 * with the branches in resolve_post_id() above.
	 *
	 * @param string $object_type Engagement object type.
	 * @return bool True when resolve_post_id() knows how to map this type to a post.
	 */
	public function governs_engagement_type( string $object_type ): bool {
		return in_array( $object_type, array( 'post', 'comment' ), true );
	}

	/**
	 * Whether a post may be read by its author's approved followers only.
	 *
	 * True for a post made with the Followers audience, and for a public post on
	 * the own timeline of a private account: "Only approved followers see your
	 * posts" has to hold for a direct link, a bookmark and the engagement
	 * endpoints, not just on the feeds. A post made in a space is left to the
	 * space gate - the member chose to speak to that space (owner decision
	 * 2026-10-11, card 10392816788).
	 *
	 * @param array                                $post    Post row.
	 * @param \BuddyNext\SocialGraph\FollowService $follows Follow service.
	 * @return bool
	 */
	private function is_followers_only( array $post, \BuddyNext\SocialGraph\FollowService $follows ): bool {
		$privacy = (string) ( $post['privacy'] ?? '' );

		if ( 'followers' === $privacy ) {
			return true;
		}

		return 'public' === $privacy
			&& 0 === (int) ( $post['space_id'] ?? 0 )
			&& $follows->is_private_account( (int) ( $post['user_id'] ?? 0 ) );
	}

	/**
	 * Filter a list of post IDs down to those the viewer is permitted to see.
	 *
	 * Single source of truth for the post-privacy gate that was previously
	 * duplicated in templates/feed/bookmarks.php and PostController::get_post().
	 * Applies, per post, in order: published-status, block list (bidirectional),
	 * secret/hidden-space membership, followers-only privacy, private privacy,
	 * and author suspension/shadow-ban. The author always sees their own posts;
	 * admins (manage_options) bypass the space-membership and author-status
	 * gates. Input order is preserved in the returned list.
	 *
	 * @param array<int,int> $post_ids Candidate post IDs.
	 * @param int            $viewer   Viewing user ID (0 = guest).
	 * @return array<int,int> The subset of $post_ids visible to the viewer.
	 */
	public function filter_visible( array $post_ids, int $viewer ): array {
		$post_ids = array_values( array_filter( array_map( 'absint', $post_ids ) ) );
		if ( empty( $post_ids ) ) {
			return array();
		}

		$follows     = function_exists( 'buddynext_service' )
			? buddynext_service( 'follows' )
			: new \BuddyNext\SocialGraph\FollowService();
		$spaces      = new \BuddyNext\Spaces\SpaceService();
		$connections = new \BuddyNext\SocialGraph\ConnectionService();
		$is_admin    = $viewer > 0 && user_can( $viewer, 'manage_options' );

		// Gate 1 — authors hidden from this viewer, resolved for the whole batch in
		// one lookup (blocks either way, hide-posts suspensions, shadow bans).
		// The rows in one IN() per 500 ids, not one query per id: callers pass whole
		// lists (a member's saved posts, search hits), so per-row reads scaled with them.
		$rows = array_fill_keys( $post_ids, null );
		foreach ( array_chunk( $post_ids, 500 ) as $chunk ) {
			foreach ( $this->get_many( $chunk ) as $row ) {
				$rows[ (int) $row['id'] ] = $row;
			}
		}
		$hidden = array_flip(
			buddynext_service( 'privacy' )->hidden_member_ids(
				$viewer,
				array_map( static fn( $p ): int => (int) ( $p['user_id'] ?? 0 ), array_filter( $rows ) )
			)
		);
		// Gate 6 reads each post's media privacy: load the batch's media in one go.
		buddynext_service( 'feed' )->prime_media( array_filter( $rows ) );

		$visible       = array();
		$space_visible = array();
		foreach ( $rows as $post_id => $post ) {
			if ( null === $post ) {
				continue;
			}
			if ( isset( $post['status'] ) && 'published' !== $post['status'] ) {
				continue;
			}

			$author_id = (int) ( $post['user_id'] ?? 0 );
			if ( $author_id <= 0 || ( isset( $hidden[ $author_id ] ) && buddynext_service( 'privacy' )->is_hidden_from( $author_id, $viewer, (int) ( $post['space_id'] ?? 0 ) ) ) ) {
				continue;
			}
			$is_author = $author_id === $viewer;

			// Gate 2 — space-content membership, via the same SpaceVisibility
			// decision point as visibility_error(). Memoised per space so a page
			// of 50 posts from one space asks once, not fifty times.
			$space_id = (int) ( $post['space_id'] ?? 0 );
			if ( $space_id > 0 ) {
				if ( ! isset( $space_visible[ $space_id ] ) ) {
					$space                      = $spaces->get( $space_id );
					$space_visible[ $space_id ] = null === $space
						|| \BuddyNext\Spaces\SpaceVisibility::can_view_content( $space, $viewer );
				}
				if ( ! $space_visible[ $space_id ] ) {
					continue;
				}
			}

			// Gate 3 — followers-only privacy. Admins (manage_options) bypass, the
			// same access the space gate above and the suspension gate below already
			// grant them: an admin who moderates/edits the post from the backend
			// getting a frontend 403 was just an inconsistency. Gate 4 (private /
			// "Only Me") stays author-only even for admins.
			if ( $this->is_followers_only( $post, $follows ) && ! $is_author && ! $is_admin ) {
				if ( ! ( $viewer > 0 && $follows->is_following( $viewer, $author_id ) ) ) {
					continue;
				}
			}

			// Gate 3b — connections-only privacy (mirrors visibility_error()): drop
			// unless the viewer is a first-degree connection of the author.
			if ( 'connections' === ( $post['privacy'] ?? '' ) && ! $is_author && ! $is_admin ) {
				if ( ! ( $viewer > 0 && $connections->are_connected( $viewer, $author_id ) ) ) {
					continue;
				}
			}

			// Gate 3c — signed-in members only (mirrors visibility_error()).
			if ( 'members' === ( $post['privacy'] ?? '' ) && ! $is_author && ! $is_admin
				&& ! \BuddyNext\Auth\MemberHold::is_active_member( $viewer ) ) {
				continue;
			}

			// Gate 4 — private posts (author-only).
			if ( 'private' === ( $post['privacy'] ?? '' ) && ! $is_author ) {
				continue;
			}

			// Gate 6 — every file of the post hidden from the viewer (mirrors visibility_error()).
			if ( $this->media_withdrawn_from( $post, $viewer ) ) {
				continue;
			}

			$visible[] = $post_id;
		}

		return $visible;
	}

	/**
	 * Why a member may not edit a post, or null when they may.
	 *
	 * The one answer for the edit: update() returns it, and the PUT route asks it
	 * as its permission_callback so an app is told "permitted" only when the edit
	 * would not be refused. Covers a suspended member, a post that is not theirs
	 * (and they do not moderate), a post the member may not see, the edit window,
	 * and a post with no editable text.
	 *
	 * @since 1.3.1
	 *
	 * @param int                       $post_id Post to edit.
	 * @param int                       $user_id Acting member.
	 * @param array<string, mixed>      $data    The edit; only `content` matters here.
	 * @param array<string, mixed>|null $row     Set to the post row when it exists.
	 * @return WP_Error|null
	 */
	public function edit_refusal( int $post_id, int $user_id, array $data = array(), ?array &$row = null ): ?WP_Error {
		// Suspended users are locked out of all content actions, editing included -
		// create() gates the same way (spec 09-moderation: "cannot post/comment/react").
		// Without this an already-suspended member could keep rewriting their existing
		// posts. Gate before any ownership/DB work, exactly as create() does.
		if ( $this->is_author_suspended( $user_id ) ) {
			return \BuddyNext\Moderation\ModerationService::suspension_error(
				__( 'Your account is suspended and cannot edit posts.', 'buddynext' )
			);
		}

		$ownership = $this->assert_owner( $post_id, $user_id );
		if ( is_wp_error( $ownership ) ) {
			// Owners edit their own posts; site admins and space moderators may
			// edit another member's post as a moderation action (redact/fix a
			// post that breaks the feed), mirroring delete(). Any other error
			// (e.g. a missing post) is returned unchanged.
			if ( 'not_post_owner' !== $ownership->get_error_code() || ! $this->can_moderate_post( $post_id, $user_id ) ) {
				// A 403 here would confirm a post the read gate hides from this member.
				$hidden = 'not_post_owner' === $ownership->get_error_code() ? $this->visibility_error( $post_id, $user_id ) : null;
				return null !== $hidden && 404 === ( $hidden->get_error_data()['status'] ?? 0 ) ? $hidden : $ownership;
			}
		}

		// A partner's card is edited at its source: the body here is a system sentence.
		// The Edit control already says so; this holds for a direct API call. Staff
		// keep the wp-admin redaction path, as with the edit window.
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}bn_posts WHERE id = %d", $post_id ), ARRAY_A );

		// A post a moderator removed or the report threshold hid is closed to its
		// author, as visibility_error() hides it from them. 404 like that gate, so
		// an edit cannot confirm what a read withholds. Moderators keep redaction.
		$row_status = is_array( $row ) ? (string) $row['status'] : '';
		if ( is_array( $row ) && empty( self::STATUSES[ $row_status ]['readable'] ) && empty( self::STATUSES[ $row_status ]['pre_publication'] )
			&& ! $this->can_moderate_post( $post_id, $user_id ) ) {
			return new WP_Error(
				'post_not_found',
				__( 'Post not found.', 'buddynext' ),
				array( 'status' => 404 )
			);
		}

		if ( is_array( $row ) && isset( $data['content'] ) && ! buddynext_can( $user_id, 'buddynext-feed/edit-any-post' )
			&& ! in_array( (string) $row['type'], array( 'share', 'poll' ), true )
			&& ! self::has_editable_text( (string) $row['type'], (string) $row['content'] ) ) {
			return new WP_Error(
				'post_not_editable',
				__( 'This post cannot be edited.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		// Enforce the post edit window (buddynext_post_edit_window, minutes): once
		// a post is older than the window a non-admin can no longer edit it.
		// 0 = unlimited.
		//
		// A post nobody has been allowed to read yet is exempt - see
		// is_pre_publication(). That covers a scheduled post and a post held for
		// pre-moderation alike: the window guards against rewriting history members
		// have already read, and neither has been read. An `under_review` post is
		// NOT exempt, because it was published before it was hidden.
		if ( is_array( $row ) && ! self::within_edit_window( (string) $row['created_at'], (string) $row['status'], $user_id ) ) {
			return new WP_Error(
				'edit_window_closed',
				__( 'The time window for editing this post has passed.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		return null;
	}

	/**
	 * Update an existing post's content or privacy.
	 *
	 * Sets edited_at to the current UTC time when what readers see changes (text,
	 * media, link preview, content warning); a save that changes nothing writes
	 * nothing. Only the post owner may update.
	 * Non-admin authors are held to the buddynext_post_edit_window (minutes)
	 * unless the post has not published yet (status = scheduled), which is exempt.
	 *
	 * @param int   $post_id  Post to update.
	 * @param int   $user_id  Requesting user (must be owner).
	 * @param array $data     Fields to change: content, privacy, content_warning, content_warning_type,
	 *                        media_ids (the full new list: add and remove), scheduled_at, members_only,
	 *                        remove_link_preview.
	 * @return true|WP_Error True on success, WP_Error on permission / edit-window / content-safeguard failure.
	 */
	public function update( int $post_id, int $user_id, array $data ): bool|WP_Error {
		$row     = null;
		$refusal = $this->edit_refusal( $post_id, $user_id, $data, $row );
		if ( null !== $refusal ) {
			return $refusal;
		}
		$row_status = is_array( $row ) ? (string) $row['status'] : '';
		if ( isset( $data['content'] ) && is_string( $data['content'] ) ) {
			$data['content'] = buddynext_clean_member_text( $data['content'] );
		}

		// Re-scan edited content through the content safeguards (banned words +
		// blocked links + Pro keyword hooks). create() runs the full safeguard
		// suite; update() previously ran none, so an edit could slip banned words
		// or a blocked link past moderation. Only the content checks apply here —
		// rate-limit / duplicate / new-member gates are create-time concerns.
		$edit_flag_reason = '';
		$edit_flag_filed  = 'inappropriate';
		$edit_space_id    = 0;

		if ( isset( $data['content'] ) || isset( $data['link_url'] ) ) {
			// Resolve the post's space so the per-space banned-word list is enforced
			// on edits too (get() is cache-backed, so this is cheap).
			$existing      = $this->get( $post_id );
			$edit_space_id = $existing ? (int) ( $existing['space_id'] ?? 0 ) : 0;

			$edit_scan = $this->get_safeguard()->check_content(
				(string) ( $data['content'] ?? '' ),
				(string) ( $data['link_url'] ?? '' ),
				$user_id,
				$edit_space_id
			);

			// A flag is not a rejection. The edit saves and a system report is filed
			// below, exactly as create() does — an edit that trips a severity=flag
			// rule must not be silently refused, because a flag rule that blocks is
			// editorial pre-approval. Only a hard block (422) rejects the edit.
			if ( SafeguardService::is_flag_verdict( $edit_scan ) ) {
				$edit_flag_reason = SafeguardService::flag_reason( $edit_scan );
				$edit_flag_filed  = SafeguardService::report_reason( $edit_scan );
			} elseif ( is_wp_error( $edit_scan ) ) {
				return $edit_scan;
			}
		}

		/**
		 * Filter post data before it is written on update.
		 *
		 * Return a modified $data array to transform the edit, or a WP_Error to
		 * reject it. Only the known editable columns are persisted.
		 *
		 * @param array    $data    Edit data (content, privacy, content_warning, etc.).
		 * @param int      $user_id User performing the update.
		 * @param int|null $post_id Post being updated.
		 */
		$filtered = apply_filters( 'buddynext_post_before_save', $data, $user_id, $post_id );
		if ( is_wp_error( $filtered ) ) {
			return $filtered;
		}
		$data = (array) $filtered;

		global $wpdb;

		$fields  = array(
			'updated_at' => current_time( 'mysql', true ),
		);
		$formats = array( '%s' );

		if ( isset( $data['content'] ) ) {
			// A row saved before 1.3.1 keeps the encoding it was saved in (see buddynext_member_text()).
			$fields['content'] = buddynext_member_text_for_storage( 'post', $post_id, (string) $data['content'] );
			$formats[]         = '%s';
		}

		// REMOVE the link preview — deliberately remove-only, never edit.
		//
		// An author could attach a link preview when composing but had no way to
		// take it off afterwards: the edit form offered a bare textarea, so a
		// preview attached to the wrong link, or one whose remote page had since
		// changed, was permanent short of deleting the whole post.
		//
		// The flag clears both columns rather than accepting a caller-supplied
		// url/title/description, and that restriction is the point. Facebook
		// withdrew link-preview EDITING precisely because a rewritten headline
		// lets a post misrepresent what it links to; letting an edit rewrite the
		// title/desc/thumb here would rebuild that hole. Removing is safe —
		// nothing is misrepresented by showing less — so removal is all we allow.
		// A member who wants a different preview edits the URL in the body and
		// posts again, which re-scrapes it honestly.
		if ( ! empty( $data['remove_link_preview'] ) ) {
			$fields['link_url']  = '';
			$formats[]           = '%s';
			$fields['link_meta'] = null;
			$formats[]           = '%s';
		}
		// RESCHEDULE. The author could edit a scheduled post's words and nothing else — the date
		// they first picked was final, on every layer: update() never persisted scheduled_at,
		// the REST route never read it, and the edit UI never offered it.
		//
		// Only for a post that is actually still scheduled. set_schedule()'s guard exists
		// because POST /posts/{id}/schedule could otherwise drag a PUBLISHED post back out of
		// the feed; the same rule has to hold here, or the edit form becomes the second way in.
		if ( array_key_exists( 'scheduled_at', $data ) ) {
			$current = $this->get( $post_id );
			$status  = (string) ( $current['status'] ?? '' );

			if ( 'scheduled' !== $status ) {
				return new WP_Error(
					'not_scheduled',
					__( 'Only a scheduled post can be rescheduled.', 'buddynext' ),
					array( 'status' => 409 )
				);
			}

			$when = trim( (string) $data['scheduled_at'] );
			$ts   = '' === $when ? false : strtotime( $when );

			if ( false === $ts ) {
				return new WP_Error(
					'invalid_schedule',
					__( 'That is not a valid date and time.', 'buddynext' ),
					array( 'status' => 400 )
				);
			}

			// Only a CHANGED time is judged: an old row whose time has already passed (or sits
			// beside an older expiry) must still save the edit that does not touch it.
			if ( gmdate( 'Y-m-d H:i:s', $ts ) !== (string) ( $current['scheduled_at'] ?? '' ) ) {
				$window_error = $this->schedule_window_error(
					gmdate( 'Y-m-d H:i:s', $ts ),
					'announcement' === ( $current['type'] ?? '' ) ? (string) ( $current['site_pin_expires_at'] ?? '' ) : ''
				);
				if ( is_wp_error( $window_error ) ) {
					return $window_error;
				}
			}

			$poll_end = (string) ( $current['poll_options'][0]['end_date'] ?? '' );
			if ( '' !== $poll_end ) {
				$poll_conflict = $this->poll_opens_after_end( $poll_end, gmdate( 'Y-m-d H:i:s', $ts ) );
				if ( null !== $poll_conflict ) {
					return $poll_conflict;
				}
			}

			$fields['scheduled_at'] = gmdate( 'Y-m-d H:i:s', $ts );
			$formats[]              = '%s';
		}

		// MEDIA. media_ids is the post's complete new list, so one field both adds
		// and removes. Ownership is checked exactly as create() checks it, against
		// the post's AUTHOR (a moderator fixing someone's post cannot attach their
		// own files to it; a site admin keeps create()'s curator exemption).
		// Removing only detaches: the file stays in its owner's media library.
		// With the engine off the ids cannot be checked, and dropping them here would wipe
		// what the post already holds, so the list is left as it is.
		$media_change = null;
		if ( array_key_exists( 'media_ids', $data ) && self::media_engine_ready() ) {
			$media_post = $this->get( $post_id );
			if ( null === $media_post ) {
				return new WP_Error( 'post_not_found', __( 'Post not found.', 'buddynext' ), array( 'status' => 404 ) );
			}
			$media_owner = user_can( $user_id, 'manage_options' ) ? $user_id : (int) $media_post['user_id'];
			$old_media   = array_values( array_map( 'intval', (array) ( $media_post['media_ids'] ?? array() ) ) );
			$new_media   = $this->authorize_media_ids( (array) $data['media_ids'], $media_owner, $old_media, false, (int) ( $media_post['space_id'] ?? 0 ) );
			if ( is_wp_error( $new_media ) ) {
				return $new_media;
			}

			// The post's type follows what it carries: text gains a photo -> photo,
			// photo loses its last one -> text. Every other type (poll, event, link,
			// share...) keeps its type; its media is an attachment to it.
			$type = (string) ( $media_post['type'] ?? 'text' );
			if ( 'text' === $type && ! empty( $new_media ) ) {
				$fields['type'] = 'photo';
				$formats[]      = '%s';
			} elseif ( 'photo' === $type && empty( $new_media ) ) {
				$fields['type'] = 'text';
				$formats[]      = '%s';
			}

			$fields['media_ids'] = empty( $new_media ) ? null : wp_json_encode( $new_media );
			$formats[]           = '%s';
			$media_change        = array(
				'added'   => array_values( array_diff( $new_media, $old_media ) ),
				'removed' => array_values( array_diff( $old_media, $new_media ) ),
				'all'     => $new_media,
			);
		}

		// A post may not end up empty: create()'s rule, applied to the post as the
		// edit leaves it (new text, new photo list, a removed link preview).
		if ( isset( $fields['content'] ) || null !== $media_change || isset( $fields['link_url'] ) ) {
			$next = array_merge( (array) $this->get( $post_id ), $fields );
			if ( null !== $media_change ) {
				$next['media_ids'] = $media_change['all'];
			}
			if ( 'poll' === ( $next['type'] ?? '' ) ) {
				$next['options'] = array( 'poll' ); // A poll keeps its options; an edit never removes them.
			}
			if ( ! self::has_body( $next ) ) {
				return new WP_Error(
					'empty_post',
					__( 'Add something to your post before sharing it.', 'buddynext' ),
					array( 'status' => 400 )
				);
			}
			// A file added to a published post waits for approval on its own, and the post stays up. With nothing else in
			// the post, everybody else would see an empty one.
			if ( ! empty( $media_change['added'] ) && ! empty( self::STATUSES[ $row_status ]['readable'] )
				&& in_array( (string) ( $next['type'] ?? '' ), array( 'text', 'photo' ), true )
				&& '' === trim( (string) ( $next['content'] ?? '' ) )
				&& ! array_diff( $media_change['all'], \BuddyNext\Media\MediaClient::awaiting_approval( $media_change['all'] ) ) ) {
				return new WP_Error(
					'media_awaiting_approval',
					__( 'Your new photo or video is waiting for approval. Keep some words or an approved photo in the post until then.', 'buddynext' ),
					array( 'status' => 409 )
				);
			}
		}

		// The audience is the author's choice: an edit by anyone else never
		// widens (or narrows) who can see the post.
		$stored_post = isset( $data['privacy'] ) ? $this->get( $post_id ) : null;
		if ( $stored_post && (int) ( $stored_post['user_id'] ?? 0 ) === $user_id ) {
			// A members card re-sending its own audience (or none) keeps it: normalize_privacy()
			// would turn that 'members' into the composer's public.
			$keeps_members = 'members' === ( $stored_post['privacy'] ?? '' ) && in_array( (string) $data['privacy'], array( 'members', '' ), true );
			if ( ! $keeps_members ) {
				$fields['privacy'] = self::normalize_privacy( (string) $data['privacy'] );
				if ( is_wp_error( $fields['privacy'] ) ) {
					return $fields['privacy'];
				}
				$formats[] = '%s';
			}
		}

		// The same upload rule as create(), when an edit changes the audience or adds a file.
		$media_after = null !== $media_change ? $media_change['all'] : (array) json_decode( (string) ( $row['media_ids'] ?? '' ), true );
		if ( array() !== $media_after && (int) ( $row['space_id'] ?? 0 ) <= 0 && ( isset( $fields['privacy'] ) || ! empty( $media_change['added'] ) ) ) {
			$asked  = (string) ( $fields['privacy'] ?? $row['privacy'] ?? 'public' );
			$capped = \BuddyNext\Bridges\WPMediaVerseBridge::media_post_audience( $asked, (int) ( $row['user_id'] ?? 0 ) );
			if ( $capped !== $asked ) {
				if ( ! isset( $fields['privacy'] ) ) {
					$formats[] = '%s';
				}
				$fields['privacy'] = $capped;
			}
		}
		if ( ! empty( $media_change['added'] ) ) {
			$taken = $this->taken_from_a_post( $media_change['added'], 0, (int) ( $row['user_id'] ?? 0 ), (string) ( $fields['privacy'] ?? $row['privacy'] ?? 'public' ), (int) ( $row['space_id'] ?? 0 ), ! empty( $row['members_only'] ) );
			if ( is_wp_error( $taken ) ) {
				return $taken;
			}
		}
		if ( array_key_exists( 'content_warning', $data ) ) {
			$fields['content_warning'] = ! empty( $data['content_warning'] ) ? 1 : 0;
			$formats[]                 = '%d';
		}
		if ( array_key_exists( 'content_warning_type', $data ) ) {
			$fields['content_warning_type'] = $data['content_warning_type'] ?? null;
			$formats[]                      = '%s';
		}
		if ( array_key_exists( 'members_only', $data ) ) {
			// Only a site admin or the space's owner/moderator may change the
			// paywall flag. A plain author resending the current value is fine;
			// asking for a different one is refused, not dropped.
			$mo_existing = $this->get( $post_id );
			$mo_space    = $mo_existing ? (int) ( $mo_existing['space_id'] ?? 0 ) : 0;
			$mo_wanted   = ! empty( $data['members_only'] ) ? 1 : 0;
			if ( $this->can_gate_post( $user_id, $mo_space ) ) {
				$fields['members_only'] = $mo_wanted;
				$formats[]              = '%d';
			} elseif ( (int) ( $mo_existing['members_only'] ?? 0 ) !== $mo_wanted ) {
				return new WP_Error(
					'forbidden',
					__( 'Only a site admin or a space owner or moderator can change members-only on a post.', 'buddynext' ),
					array( 'status' => 403 )
				);
			}
		}

		// "(edited)" tells readers the post they may already have reacted to now
		// says something else, so it is set only when what they read changed. A
		// save that changes nothing is not an edit at all, and an audience,
		// schedule or members-only change alters who sees the post, not what it
		// says (Facebook marks neither).
		$changed = array();
		foreach ( $fields as $col => $value ) {
			if ( 'updated_at' !== $col && (string) ( $row[ $col ] ?? '' ) !== (string) ( $value ?? '' ) ) {
				$changed[] = $col;
			}
		}
		if ( empty( $changed ) ) {
			return true;
		}
		if ( array_intersect( $changed, array( 'content', 'link_url', 'link_meta', 'media_ids', 'type', 'content_warning', 'content_warning_type' ) ) ) {
			$fields['edited_at'] = $fields['updated_at'];
			$formats[]           = '%s';
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'bn_posts',
			$fields,
			array( 'id' => $post_id ),
			$formats,
			array( '%d' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		// Purge this post's cached oEmbed HTML so the edit renders a fresh embed
		// instead of the 12h-stale transient (get() is still cache-backed here, so
		// reading the link first is cheap; the transient is keyed by URL).
		$existing_for_embed = $this->get( $post_id );
		if ( $existing_for_embed && ! empty( $existing_for_embed['link_url'] ) ) {
			delete_transient( 'bn_oembed_' . md5( trim( (string) $existing_for_embed['link_url'] ) ) );
		}

		wp_cache_delete( "post_{$post_id}", self::CACHE_GROUP );

		// Keep the media indexes in step with media_ids, as create() does.
		if ( null !== $media_change ) {
			$this->index_media( $post_id, $media_change['added'] );
			foreach ( $media_change['removed'] as $removed_id ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->delete(
					$wpdb->prefix . 'bn_post_media',
					array(
						'post_id'  => $post_id,
						'media_id' => $removed_id,
					),
					array( '%d', '%d' )
				);
			}
			\BuddyNext\Media\ObjectMediaLink::set( \BuddyNext\Media\ObjectMediaLink::POST, $post_id, $media_change['all'] );
		}

		// Re-arm on a reschedule. set_schedule() and clear_schedule() both do this, and this is
		// the third way scheduled_at changes: without it, moving a post EARLIER leaves the cron
		// armed for the old, later time and the post silently misses its slot.
		if ( isset( $fields['scheduled_at'] ) ) {
			ScheduledPostsPublisher::arm();
		}

		// The edit tripped a severity=flag rule: it saved (above), and now surfaces
		// in the moderation queue for after-the-fact review — the same reactive
		// treatment create() gives a flagged post.
		if ( '' !== $edit_flag_reason ) {
			ModerationService::auto_flag( 'post', $post_id, $edit_flag_reason, $edit_space_id, $edit_flag_filed, array() !== array_intersect( $changed, array( 'content', 'link_url', 'link_meta' ) ) );
		}

		// An edit that adds an @mention tells that member, as create() would have.
		// Only for a live post edited by its author: a scheduled or held post
		// notifies at go-live from its final text, and a moderator's redaction
		// must not send notifications in the author's name.
		if ( in_array( 'content', $changed, true ) && ! empty( self::STATUSES[ $row_status ]['readable'] )
			&& (int) ( $row['user_id'] ?? 0 ) === $user_id ) {
			$this->notify_mentions( $user_id, $post_id, (string) $data['content'], buddynext_member_text( 'post', $post_id, (string) ( $row['content'] ?? '' ) ) );
		}

		/**
		 * Fires after a post is updated.
		 *
		 * @param int   $post_id Post ID.
		 * @param int   $user_id User who updated the post.
		 * @param array $fields  Columns written this update (updated_at, edited_at when the text, media or warning changed, plus any of content, privacy, scheduled_at, content_warning, content_warning_type).
		 */
		do_action( 'buddynext_post_updated', $post_id, $user_id, $fields );

		if ( ! empty( $media_change['removed'] ) ) {
			/** This action is documented in announce_files_left(). */
			do_action( 'buddynext_post_files_left', $media_change['removed'], (int) ( $row['user_id'] ?? 0 ) );
		}

		return true;
	}

	/**
	 * Delete a post and its poll options (if any).
	 *
	 * Only the post owner may delete.
	 *
	 * @param int $post_id Post to delete.
	 * @param int $user_id Requesting user (must be owner).
	 * @return true|WP_Error
	 */
	public function delete( int $post_id, int $user_id ): bool|WP_Error {
		$ownership = $this->assert_owner( $post_id, $user_id );
		if ( is_wp_error( $ownership ) ) {
			// Owners delete their own posts; site admins and space moderators
			// may remove another member's post as a moderation action. Any
			// other error (e.g. a missing post) is returned unchanged.
			// The Delete button and the REST route ask the same method.
			if ( 'not_post_owner' !== $ownership->get_error_code() || ! self::may_delete( (array) $this->get( $post_id ), $user_id ) ) {
				return $ownership;
			}
		}

		global $wpdb;

		// Read the space BEFORE the row is destroyed. Nothing downstream can recover it
		// afterwards — buddynext_post_deleted carries only the post id, and by then the
		// row that knew its space_id is gone. Anything caching a per-space aggregate
		// over posts needs this to invalidate.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$bn_deleted_row      = $wpdb->get_row(
			$wpdb->prepare( "SELECT space_id, user_id, type, shared_post_id, media_ids, link_meta FROM {$wpdb->prefix}bn_posts WHERE id = %d", $post_id ),
			ARRAY_A
		);
		$bn_deleted_space_id = (int) ( $bn_deleted_row['space_id'] ?? 0 );

		// Cascade every child row keyed to this post (and to its comments), then the
		// post itself, INSIDE one transaction so the delete is all-or-nothing. The
		// child sweep + the row delete are several statements; a PHP timeout or fatal
		// between them (the realistic "mid-way failure" on a post carrying thousands
		// of comments) used to leave orphaned reactions/comments/notifications behind.
		// InnoDB rolls an uncommitted transaction back on a dropped connection, so a
		// death before COMMIT leaves the post and all its children intact rather than
		// half-swept; a query error rolls back explicitly. All bn_ tables are InnoDB
		// (on a non-transactional engine these are harmless no-ops). Card 10264292876.
		// The full sweep lives in one shared routine so every delete path clears the
		// same rows — delete_by_link_meta_int() routes through it too.
		// Wrap the cascade + row delete in one transaction so the delete is
		// all-or-nothing — EXCEPT under the test harness. WP_UnitTestCase runs each
		// test inside its own transaction and rolls it back on teardown; a nested
		// START TRANSACTION here implicitly COMMITs that outer transaction, leaking
		// this test's fixtures into the next (mirrors SpaceService::assign_owner()).
		// Success is read from the cascade's return + the row delete's return, not
		// from last_error, which wpdb flush()es on every query.
		$bn_use_txn = ! defined( 'WP_TESTS_DOMAIN' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
		if ( $bn_use_txn ) {
			$wpdb->query( 'START TRANSACTION' );
		}
		$bn_comments_by_post = array();
		$bn_swept            = $this->cascade_post_children( array( $post_id ), $bn_comments_by_post );
		$bn_removed          = $wpdb->delete( $wpdb->prefix . 'bn_posts', array( 'id' => $post_id ), array( '%d' ) );
		if ( ! $bn_swept || false === $bn_removed ) {
			if ( $bn_use_txn ) {
				$wpdb->query( 'ROLLBACK' );
			}
			return new WP_Error(
				'post_delete_failed',
				__( 'The post could not be deleted. Try again.', 'buddynext' ),
				array( 'status' => 500 )
			);
		}
		if ( $bn_use_txn ) {
			$wpdb->query( 'COMMIT' );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange

		wp_cache_delete( "post_{$post_id}", self::CACHE_GROUP );

		// A repost IS the share. Deleting it un-shares for its author (not the
		// moderator who may be deleting it): the original's count drops and the
		// author may share it again, instead of a count that never goes down and
		// a 409 "already shared" on a share that no longer exists.
		if ( 'share' === ( $bn_deleted_row['type'] ?? '' ) && (int) ( $bn_deleted_row['shared_post_id'] ?? 0 ) > 0 ) {
			( new ShareService() )->unshare( (int) $bn_deleted_row['user_id'], (int) $bn_deleted_row['shared_post_id'] );
		}

		/**
		 * Fires after a post is deleted, on every delete path.
		 *
		 * `$user_id` is who deleted it: the author, a moderator, or 0 for a system
		 * delete (an integration removing its card). `$author_id` is always the
		 * member who wrote the post, so a listener that keys on the author (streaks,
		 * points) reads arg 3, never arg 2.
		 *
		 * @since 1.0.0
		 * @since 1.3.0 Added `$author_id`.
		 *
		 * @param int $post_id   Deleted post ID.
		 * @param int $user_id   User who deleted the post (0 for a system delete).
		 * @param int $author_id Author of the deleted post.
		 */
		do_action( 'buddynext_post_deleted', $post_id, $user_id, (int) ( $bn_deleted_row['user_id'] ?? 0 ) );

		self::announce_files_left( (array) $bn_deleted_row );
		$this->announce_comments_deleted( $bn_comments_by_post );

		if ( $bn_deleted_space_id > 0 ) {
			/** Documented in create(). */
			do_action( 'buddynext_space_posts_changed', $bn_deleted_space_id );
		}

		return true;
	}

	/**
	 * Tell listeners which comments went with deleted posts: one call per post.
	 *
	 * The cascade removes a post's comments in bulk, so buddynext_comment_deleted
	 * (one listener round per comment) is deliberately NOT fired for them: a post
	 * with thousands of comments would run every comment listener thousands of
	 * times inside the delete request. Fired after COMMIT, so the rows are gone and
	 * listeners get ids only.
	 *
	 * @param array<int,array<int,int>> $comments_by_post post_id => ( removed comment id => its author id ).
	 * @return void
	 */
	private function announce_comments_deleted( array $comments_by_post ): void {
		foreach ( $comments_by_post as $post_id => $comment_ids ) {
			/**
			 * Fires once per deleted post that had comments, with every comment the
			 * delete removed along with it. buddynext_comment_deleted does not fire
			 * for these.
			 *
			 * @since 1.3.0
			 *
			 * @param int[]            $comment_ids Removed comment IDs (rows already gone).
			 * @param int              $post_id     The deleted post they belonged to.
			 * @param array<int,int>   $authors     Removed comment ID => its author's user ID. The rows are
			 *                                      gone, so this is the only way a listener learns whose
			 *                                      comments went (a reward, a streak).
			 */
			do_action( 'buddynext_post_comments_deleted', array_map( 'intval', array_keys( $comment_ids ) ), (int) $post_id, array_map( 'intval', $comment_ids ) );
		}
	}

	/**
	 * How many post/comment ids to name in one `... IN (...)` sweep.
	 *
	 * The cascade runs a fixed set of DELETEs per chunk, so a bulk delete of an
	 * integration's 5,000 cards becomes a handful of bounded statements instead of
	 * one enormous IN list (which blows past max_allowed_packet and holds a wide
	 * lock). A card delete passes a single id and never chunks.
	 */
	private const CASCADE_CHUNK = 500;

	/**
	 * Delete every child row that hangs off a set of posts — the one cascade all
	 * delete paths share.
	 *
	 * Sweeps, keyed by post id: poll votes/options, shares, bookmarks, hashtags,
	 * and the object_type='post' rows in reactions, notifications and reports.
	 * Then, keyed by each post's COMMENT ids: the object_type='comment' rows in
	 * reactions, notifications and reports (card 10264292876 — a post delete used
	 * to leave these behind), before the comments themselves. bn_posts is NOT
	 * touched here; the caller removes the post row(s) and fires
	 * buddynext_post_deleted so the search index and other listeners clean up.
	 *
	 * Deliberately NOT swept: bn_mod_log is the append-only moderation audit trail
	 * and must outlive the content it references; the log reader never joins to the
	 * object, so an orphaned object_id there is harmless. Announcement dismissals
	 * live in user_meta, not a table, and a stale id in that array can never render.
	 *
	 * Reports success so a caller running this inside a transaction can ROLLBACK on
	 * a mid-sweep failure: both delete paths wrap it in a transaction (see delete()
	 * and delete_by_link_meta_int()), and the previous last_error check was
	 * unreliable — wpdb::query() flush()es last_error on every call, so a failure
	 * inside this routine was already wiped by the time the caller looked, and a
	 * half-swept cascade committed silently (card 10264292876).
	 *
	 * @since 1.2.0
	 *
	 * Also reports which comments it removed, grouped by post, so the caller can
	 * fire buddynext_post_comments_deleted once per post AFTER the delete commits
	 * (see fire_post_deleted()). The comment rows are gone by then, so listeners get
	 * ids only.
	 *
	 * @param array<int,int>            $post_ids         Post ids whose children to remove.
	 * @param array<int,array<int,int>> $comments_by_post Filled with post_id => ( removed comment id => author id ).
	 * @return bool True when every delete statement succeeded; false if any errored.
	 */
	private function cascade_post_children( array $post_ids, array &$comments_by_post = array() ): bool {
		global $wpdb;

		$post_ids = array_values( array_unique( array_filter( array_map( 'absint', $post_ids ) ) ) );
		if ( empty( $post_ids ) ) {
			return true;
		}

		// Track per-statement success: wpdb::query() returns false on error. The
		// caller decides whether to ROLLBACK; last_error cannot be trusted because
		// each subsequent query flush()es it.
		$ok = true;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$del = static function ( string $sql ) use ( $wpdb, &$ok ): void {
			if ( false === $wpdb->query( $sql ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
				$ok = false;
			}
		};

		// Recipients whose notification rows this cascade removes — gathered before
		// the deletes so their cached unread/unseen counts can be busted afterwards.
		// The rows go via raw $wpdb here, which bypasses NotificationService's own
		// cache invalidation; without this bust the bell keeps showing a count that
		// includes notifications whose post was just deleted, for up to the 30s TTL —
		// the "3 over a list of 2" mismatch (card 10264293036).
		$notif_recipients = array();
		// Hashtags these posts carried, gathered before their links go, so the tags'
		// post_count is recounted afterwards. The bn_post_hashtags rows were deleted
		// here BEFORE buddynext_post_deleted fired, so the listener's sync() found
		// nothing to recount and a tag page kept "Posts 15" over an empty list.
		$hashtag_ids = array();

		foreach ( array_chunk( $post_ids, self::CASCADE_CHUNK ) as $chunk ) {
			$chunk = array_map( 'absint', $chunk );
			$in    = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );

			// Comment ids for these posts, gathered before the comments go, so the
			// comment-keyed sweep below has its targets.
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in / $cin are counted %d placeholder lists bound through prepare().
			$comment_rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, object_id, user_id FROM {$wpdb->prefix}bn_comments WHERE object_type = 'post' AND object_id IN ({$in})", $chunk ), ARRAY_A );

			// Comment-keyed child rows first (reactions/notifications/reports whose
			// object_type='comment'), chunked the same way for a post carrying tens
			// of thousands of comments.
			$comment_ids = array();
			foreach ( $comment_rows as $comment_row ) {
				$comment_ids[] = (int) $comment_row['id'];
				$comments_by_post[ (int) $comment_row['object_id'] ][ (int) $comment_row['id'] ] = (int) $comment_row['user_id'];
			}
			foreach ( array_chunk( $comment_ids, self::CASCADE_CHUNK ) as $comment_chunk ) {
				$comment_chunk    = array_map( 'absint', $comment_chunk );
				$cin              = implode( ',', array_fill( 0, count( $comment_chunk ), '%d' ) );
				$notif_recipients = array_merge( $notif_recipients, (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT recipient_id FROM {$wpdb->prefix}bn_notifications WHERE object_type = 'comment' AND object_id IN ({$cin})", $comment_chunk ) ) );
				$del( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}bn_reactions WHERE object_type = 'comment' AND object_id IN ({$cin})", $comment_chunk ) );
				$del( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}bn_notifications WHERE object_type = 'comment' AND object_id IN ({$cin})", $comment_chunk ) );
				$del( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}bn_reports WHERE object_type = 'comment' AND object_id IN ({$cin})", $comment_chunk ) );
			}

			// Post-keyed child rows.
			$del( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}bn_poll_votes WHERE post_id IN ({$in})", $chunk ) );
			$del( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}bn_poll_options WHERE post_id IN ({$in})", $chunk ) );
			$del( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}bn_reactions WHERE object_type = 'post' AND object_id IN ({$in})", $chunk ) );
			$del( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}bn_comments WHERE object_type = 'post' AND object_id IN ({$in})", $chunk ) );
			$del( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}bn_shares WHERE post_id IN ({$in})", $chunk ) );
			$del( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}bn_bookmarks WHERE post_id IN ({$in})", $chunk ) );
			// Only the posts' own links: the table also holds media, discussions and
			// jobs (object_type), whose ids can equal a post id.
			$hashtag_ids = array_merge( $hashtag_ids, (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT hashtag_id FROM {$wpdb->prefix}bn_post_hashtags WHERE object_type = 'post' AND post_id IN ({$in})", $chunk ) ) );
			$del( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}bn_post_hashtags WHERE object_type = 'post' AND post_id IN ({$in})", $chunk ) );
			// create() mirrors attached media into MediaVerse's link store; detach
			// it here or the link outlives the post (the media itself stays in its
			// owner's library). Through the engine seam, never its table directly.
			$media_post_ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->prefix}bn_post_media WHERE post_id IN ({$in})", $chunk ) );
			$del( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}bn_post_media WHERE post_id IN ({$in})", $chunk ) );
			foreach ( (array) $media_post_ids as $media_post_id ) {
				\BuddyNext\Media\ObjectMediaLink::set( \BuddyNext\Media\ObjectMediaLink::POST, (int) $media_post_id, array() );
			}
			$notif_recipients = array_merge( $notif_recipients, (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT recipient_id FROM {$wpdb->prefix}bn_notifications WHERE object_type = 'post' AND object_id IN ({$in})", $chunk ) ) );
			// A merged Space-post bell that still holds other posts stays: the list points it at the newest live one.
			$del( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}bn_notifications WHERE object_type = 'post' AND object_id IN ({$in}) AND NOT ( type = 'bn.space_new_post' AND IF( JSON_VALID( data ), JSON_LENGTH( data, '$.items' ), 0 ) > 1 )", $chunk ) );
			$del( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}bn_reports WHERE object_type = 'post' AND object_id IN ({$in})", $chunk ) );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		}

		$hashtag_ids = array_values( array_unique( array_filter( array_map( 'intval', $hashtag_ids ) ) ) );
		if ( $hashtag_ids && function_exists( 'buddynext_service' ) ) {
			$bn_hashtags = buddynext_service( 'hashtags' );
			if ( $bn_hashtags instanceof \BuddyNext\Hashtags\HashtagService ) {
				$bn_hashtags->recount( $hashtag_ids );
			}
		}

		$notif_recipients = array_values( array_unique( array_map( 'intval', $notif_recipients ) ) );
		if ( $notif_recipients && function_exists( 'buddynext_service' ) ) {
			$bn_notifications = buddynext_service( 'notifications' );
			if ( $bn_notifications instanceof \BuddyNext\Notifications\NotificationService ) {
				$bn_notifications->forget_counts_for( $notif_recipients );
			}
		}

		return $ok;
	}

	/**
	 * Whether a feed card already exists for a content type + external link.
	 *
	 * Lets integration bridges stay idempotent — publish one activity per
	 * external object even if the partner hook fires more than once.
	 *
	 * @param string $type     Post type marker (e.g. 'link').
	 * @param string $link_url Canonical link the card points at.
	 * @return bool
	 */
	public function exists_by_link( string $type, string $link_url ): bool {
		if ( '' === $type || '' === $link_url ) {
			return false;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$found = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}bn_posts WHERE type = %s AND link_url = %s LIMIT 1",
				$type,
				$link_url
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return $found > 0;
	}

	/**
	 * Resolve the feed card id for a content type + external link, or 0.
	 *
	 * The read-side counterpart to exists_by_link(): a bridge that must act ON the
	 * card (e.g. mirror a partner reply as a comment on it) needs its id, not just
	 * whether it exists. Keeps raw bn_posts access inside the service layer.
	 *
	 * @param string $type     Post type marker (e.g. 'discussion').
	 * @param string $link_url Canonical link the card points at.
	 * @return int Card id, or 0 when no card matches.
	 */
	public function get_id_by_link( string $type, string $link_url ): int {
		if ( '' === $type || '' === $link_url ) {
			return 0;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}bn_posts WHERE type = %s AND link_url = %s LIMIT 1",
				$type,
				$link_url
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * The links of one member's cards of a type whose link ends with a given suffix.
	 *
	 * For a card whose link holds something that can change (the member's profile
	 * handle) ahead of a stable tail (a `#badge-<id>` fragment): the stable tail
	 * finds the card whatever the link looked like when it was written. Includes
	 * cards still stored as plain 'link' cards from before typed cards. Reads the
	 * member's own rows through the user_feed index.
	 *
	 * @since 1.3.0
	 *
	 * @param string $type    Post type marker (e.g. 'badge').
	 * @param int    $user_id Card author.
	 * @param string $suffix  The end of the link (e.g. '#badge-mentor').
	 * @return string[] Distinct links, any status.
	 */
	public function link_urls_by_member_suffix( string $type, int $user_id, string $suffix ): array {
		if ( '' === $type || $user_id <= 0 || '' === $suffix ) {
			return array();
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$urls = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT link_url FROM {$wpdb->prefix}bn_posts
				  WHERE user_id = %d AND type IN ( %s, 'link' ) AND link_url LIKE %s",
				$user_id,
				$type,
				'%' . $wpdb->esc_like( $suffix )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map( 'strval', (array) $urls );
	}

	/**
	 * Delete feed cards matching a content type and external link.
	 *
	 * Used by integration bridges (e.g. Career Board) to remove the feed card
	 * for an external object — a job posting, listing, etc. — when that object
	 * is permanently removed or expires upstream. Keeps raw `bn_posts` access
	 * inside the service layer so bridges (including Pro bridges) never query
	 * Free tables directly.
	 *
	 * Routes through the shared cascade so a bridge's permanent delete clears
	 * the card's children (comments and their reactions/notifications/reports,
	 * plus post-keyed reactions, poll data, shares, bookmarks, hashtags,
	 * notifications, reports) rather than orphaning them — the URL-keyed twin of
	 * delete_by_link_meta_int(), which already did this (card 10264292876). A
	 * bare `DELETE FROM bn_posts` here left every commenter's row dangling on any
	 * remove() path (media, listing, course, job, resume). Fires
	 * buddynext_post_deleted per card so the search index and other listeners
	 * drop it too.
	 *
	 * @param string $type     Post type marker (e.g. 'job_post').
	 * @param string $link_url Canonical link the card points at.
	 * @return int Number of rows deleted.
	 */
	public function delete_by_link( string $type, string $link_url ): int {
		if ( '' === $type || '' === $link_url ) {
			return 0;
		}

		global $wpdb;

		// Resolve the matching cards FIRST, then route them through the shared
		// cascade (see delete_by_link_meta_int for the rationale). A single
		// (type, link_url) usually names one card, but a set is handled the same
		// way so a duplicate never leaves half its children behind.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, space_id, user_id FROM {$wpdb->prefix}bn_posts WHERE type = %s AND link_url = %s",
				$type,
				$link_url
			),
			ARRAY_A
		);

		if ( empty( $rows ) ) {
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
			return 0;
		}

		$post_ids  = array_map( static fn( array $r ): int => (int) $r['id'], $rows );
		$authors   = array_combine( $post_ids, array_map( static fn( array $r ): int => (int) $r['user_id'], $rows ) );
		$space_ids = array();
		foreach ( $rows as $r ) {
			$sid = (int) $r['space_id'];
			if ( $sid > 0 ) {
				$space_ids[ $sid ] = true;
			}
		}

		// Clear children, then the card rows, inside one transaction so a
		// mid-sweep failure rolls back all-or-nothing. Guarded against the test
		// harness for the same reason delete() is.
		$bn_use_txn = ! defined( 'WP_TESTS_DOMAIN' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in is an absint-mapped id list, injection-safe.
		if ( $bn_use_txn ) {
			$wpdb->query( 'START TRANSACTION' );
		}
		$bn_comments_by_post = array();
		$bn_swept            = $this->cascade_post_children( $post_ids, $bn_comments_by_post );

		$deleted      = 0;
		$bn_delete_ok = true;
		foreach ( array_chunk( $post_ids, self::CASCADE_CHUNK ) as $chunk ) {
			$chunk  = array_map( 'absint', $chunk );
			$in     = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$result = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}bn_posts WHERE id IN ({$in})", $chunk ) );
			if ( false === $result ) {
				$bn_delete_ok = false;
				break;
			}
			$deleted += (int) $result;
		}

		if ( ! $bn_swept || ! $bn_delete_ok ) {
			if ( $bn_use_txn ) {
				$wpdb->query( 'ROLLBACK' );
			}
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			return 0;
		}
		if ( $bn_use_txn ) {
			$wpdb->query( 'COMMIT' );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange

		// Bust caches and fire the delete hook per card so listeners (search
		// index, trending, streaks, webhooks, hashtags, analytics) clean up — a
		// system delete, so user id 0.
		foreach ( $post_ids as $pid ) {
			wp_cache_delete( "post_{$pid}", self::CACHE_GROUP );
			/** Documented in delete(). */
			do_action( 'buddynext_post_deleted', $pid, 0, $authors[ $pid ] ?? 0 );
		}
		$this->announce_comments_deleted( $bn_comments_by_post );

		// One invalidation per affected space (documented in create()).
		foreach ( array_keys( $space_ids ) as $sid ) {
			do_action( 'buddynext_space_posts_changed', $sid );
		}

		return $deleted;
	}

	/**
	 * The stored `link_meta` snapshot for a content type + external link, or an
	 * empty array when no card matches or its payload is not a JSON object.
	 *
	 * The read side of update_link_meta(): a caller repairing one field of a card
	 * needs to see the rest so it can merge rather than overwrite.
	 *
	 * @param string $type     Post type marker (e.g. 'event').
	 * @param string $link_url Canonical link the card points at.
	 * @return array<string, mixed>
	 */
	public function get_link_meta( string $type, string $link_url ): array {
		if ( '' === $type || '' === $link_url ) {
			return array();
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$raw = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT link_meta FROM {$wpdb->prefix}bn_posts WHERE type = %s AND link_url = %s LIMIT 1",
				$type,
				$link_url
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$meta = is_string( $raw ) ? json_decode( $raw, true ) : null;

		return is_array( $meta ) ? $meta : array();
	}

	/**
	 * Replace the stored `link_meta` snapshot on an existing integration card.
	 *
	 * A typed card renders from the snapshot it was published with, so the feed can
	 * show N cards without N partner queries. The cost of that is that a card is only
	 * ever as correct as the moment it was written: any bug in building the snapshot
	 * is frozen into every card published while it was live, and re-publishing does
	 * NOT correct it, because publish is idempotent by link_url and returns early
	 * when the card exists. Before this method there was no repair path at all short
	 * of deleting the card (losing its reactions and comments) or hand-written SQL.
	 *
	 * Only `link_meta` is touched — never the author, content, privacy or timestamps
	 * — so refreshing a card cannot resurface it or change what it says it is.
	 *
	 * @param string               $type     Post type marker (e.g. 'event').
	 * @param string               $link_url Canonical link the card points at.
	 * @param array<string, mixed> $meta     Full replacement link_meta payload.
	 * @return bool True when a card was updated.
	 */
	public function update_link_meta( string $type, string $link_url, array $meta ): bool {
		if ( '' === $type || '' === $link_url ) {
			return false;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->update(
			$wpdb->prefix . 'bn_posts',
			array(
				'link_meta'  => wp_json_encode( $meta ),
				'updated_at' => current_time( 'mysql', true ),
			),
			array(
				'type'     => $type,
				'link_url' => $link_url,
			),
			array( '%s', '%s' ),
			array( '%s', '%s' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_int( $updated ) && $updated > 0;
	}

	/**
	 * Give an integration card stored as a plain `link` its real type.
	 *
	 * Through 1.0.x every integration published its cards with no type, so they
	 * were stored as `link`; from 1.1.0 they carry one ('listing', 'job',
	 * 'course'...). Every lookup is by (type, link_url), so an old card was never
	 * found again: a re-save published a duplicate, unpublishing or deleting the
	 * item left the old card in the feed. Retyping it in place (same id, date,
	 * reactions and comments) lets every later lookup find it.
	 *
	 * Only cards an integration wrote are adopted: their link_meta carries a `url`
	 * key equal to the card's link, as IntegrationActivity::card_meta() has always
	 * stored it. A member's own link post keeps only title, description and
	 * thumbnail, so matching the key (never the text) keeps a member's card whose
	 * title or description happens to read "url" from being taken over.
	 *
	 * @since 1.3.0
	 *
	 * @param string $type     The card's real type.
	 * @param string $link_url Link the card points at.
	 * @param int    $user_id  Only cards by this member (0 = any member).
	 * @return int Cards retyped.
	 */
	public function adopt_legacy_link_cards( string $type, string $link_url, int $user_id = 0 ): int {
		if ( '' === $type || 'link' === $type || '' === $link_url ) {
			return 0;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, space_id FROM {$wpdb->prefix}bn_posts
				  WHERE type = 'link' AND link_url = %s AND JSON_VALID( link_meta )
				    AND JSON_UNQUOTE( JSON_EXTRACT( link_meta, '$.url' ) ) = link_url
				    AND ( %d = 0 OR user_id = %d )",
				$link_url,
				$user_id,
				$user_id
			),
			ARRAY_A
		);
		if ( empty( $rows ) ) {
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return 0;
		}

		$ids = array_map( static fn( array $r ): int => (int) $r['id'], $rows );
		$in  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// $in is a list of %d placeholders bound through ...$ids.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$updated = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}bn_posts SET type = %s WHERE id IN ( {$in} )", $type, ...$ids ) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		foreach ( $rows as $row ) {
			self::flush_cache( (int) $row['id'] );
			if ( (int) $row['space_id'] > 0 ) {
				/** Documented in create(). */
				do_action( 'buddynext_space_posts_changed', (int) $row['space_id'] );
			}
		}

		return $updated;
	}

	/**
	 * Move an integration card between two statuses, matched by type + external link.
	 *
	 * The reversible alternative to delete_by_link() for a partner entity that was
	 * withdrawn rather than destroyed (a discussion set back to draft, a media item
	 * trashed): flip the card's status instead of deleting the row, so its id, date,
	 * reactions and comments survive the round trip. `readable => false` statuses are
	 * kept out of every feed (feeds filter status='published'), so a 'draft' card is
	 * hidden exactly as a deleted one was, but comes back on restore.
	 *
	 * The transition is guarded on the CURRENT status ($from), which is what keeps it
	 * from fighting moderation: a card a moderator hid to 'under_review' is neither
	 * 'published' (so withdraw skips it) nor 'draft' (so restore skips it), and an
	 * author toggling the source cannot override that hold.
	 *
	 * @param string $type     Post type marker (e.g. 'discussion').
	 * @param string $link_url Canonical link the card points at.
	 * @param string $from     Status the card must currently be in for the move to apply.
	 * @param string $to       Status to move it to.
	 * @return int Rows moved (0 when no card matched in the $from status).
	 */
	public function transition_link_status( string $type, string $link_url, string $from, string $to ): int {
		if ( '' === $type || '' === $link_url || '' === $from || '' === $to ) {
			return 0;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, space_id FROM {$wpdb->prefix}bn_posts WHERE type = %s AND link_url = %s AND status = %s",
				$type,
				$link_url,
				$from
			),
			ARRAY_A
		);

		return $this->move_status( (array) $rows, $from, $to );
	}

	/**
	 * Move every card of a type between two statuses, matched by an integer field in
	 * `link_meta` — the by-meta counterpart of transition_link_status(), for a bridge
	 * whose per-entity cards are keyed by a stamped id (e.g. every card of an event by
	 * its event_id) rather than by URL.
	 *
	 * The reversible alternative to delete_by_link_meta_int(): flip status instead of
	 * deleting, so a withdrawn set (an event's organizer + attendee cards while it is
	 * cancelled) survives to be restored when the entity is public again. Guarded on
	 * the current status ($from) so it never fights moderation.
	 *
	 * @param string $type     Post type marker (e.g. 'event').
	 * @param string $meta_key link_meta field name (e.g. 'event_id').
	 * @param int    $value    Value to match.
	 * @param string $from     Status the card must currently be in.
	 * @param string $to       Status to move it to.
	 * @return int Rows moved.
	 */
	public function transition_link_meta_status( string $type, string $meta_key, int $value, string $from, string $to ): int {
		if ( '' === $type || '' === $meta_key || '' === $from || '' === $to ) {
			return 0;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, space_id FROM {$wpdb->prefix}bn_posts
				 WHERE type = %s AND status = %s
				   AND link_meta IS NOT NULL
				   AND JSON_VALID( link_meta )
				   AND CAST( JSON_UNQUOTE( JSON_EXTRACT( link_meta, %s ) ) AS UNSIGNED ) = %d",
				$type,
				$from,
				'$.' . $meta_key,
				$value
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return $this->move_status( (array) $rows, $from, $to );
	}

	/**
	 * Whether a card of a type already carries this link_meta value, in any live or withdrawn state.
	 *
	 * A bridge asks it to keep one card for a group of items (the dates of a repeating event). Withdrawn cards
	 * count, so a date that was cancelled does not make the next date publish a second card.
	 *
	 * @param string $type     Post type marker (e.g. 'event').
	 * @param string $meta_key link_meta field name (e.g. 'series_id').
	 * @param int    $value    Value to match.
	 * @return bool
	 */
	public function has_link_meta_card( string $type, string $meta_key, int $value ): bool {
		if ( '' === $type || '' === $meta_key || $value <= 0 ) {
			return false;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return null !== $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}bn_posts
				 WHERE type = %s AND status IN ( 'published', 'draft' )
				   AND link_meta IS NOT NULL
				   AND JSON_VALID( link_meta )
				   AND CAST( JSON_UNQUOTE( JSON_EXTRACT( link_meta, %s ) ) AS UNSIGNED ) = %d
				 LIMIT 1",
				$type,
				'$.' . $meta_key,
				$value
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Rewrite the text, link and snapshot of the card of a type whose link_meta
	 * id matches (one card per link, so at most one), keeping everything else (id, author, dates, status, space,
	 * counts). Used through IntegrationActivity::rewrite_by_meta().
	 *
	 * Skipped when another card of the type already has the new link, so the
	 * one-card-per-link rule publish() keeps still holds.
	 *
	 * @param string               $type     Post type marker (e.g. 'course').
	 * @param string               $meta_key link_meta field name.
	 * @param int                  $value    Value to match.
	 * @param string               $content  New text.
	 * @param string               $link_url New link.
	 * @param array<string, mixed> $meta     New link_meta snapshot.
	 * @return int Cards rewritten.
	 */
	public function rewrite_link_meta_card( string $type, string $meta_key, int $value, string $content, string $link_url, array $meta ): int {
		if ( '' === $type || '' === $meta_key || '' === $link_url || $this->exists_by_link( $type, $link_url ) ) {
			return 0;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}bn_posts
				 WHERE type = %s
				   AND link_meta IS NOT NULL
				   AND JSON_VALID( link_meta )
				   AND CAST( JSON_UNQUOTE( JSON_EXTRACT( link_meta, %s ) ) AS UNSIGNED ) = %d
				 LIMIT 1",
				$type,
				'$.' . $meta_key,
				$value
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		// LIMIT 1: one card per link, so at most one row may take the new link.
		return empty( $rows ) ? 0 : $this->rewrite_card( (int) $rows[0]['id'], $content, $link_url, $meta );
	}

	/**
	 * Rewrite the card of a type that currently has a given link, in place.
	 *
	 * The link-keyed counterpart of rewrite_link_meta_card(), for a card whose
	 * snapshot carries no id unique to it (a course completion card stores the
	 * course id, which every learner's card shares; its link is per learner).
	 * Used through IntegrationActivity::rewrite().
	 *
	 * @param string               $type         Post type marker (e.g. 'course').
	 * @param string               $old_link_url Link the card has now.
	 * @param string               $content      New text.
	 * @param string               $link_url     New link.
	 * @param array<string, mixed> $meta         New link_meta snapshot.
	 * @return int Cards rewritten.
	 */
	public function rewrite_link_card( string $type, string $old_link_url, string $content, string $link_url, array $meta ): int {
		if ( '' === $link_url || ( $link_url !== $old_link_url && $this->exists_by_link( $type, $link_url ) ) ) {
			return 0;
		}
		$id = $this->get_id_by_link( $type, $old_link_url );

		return $id > 0 ? $this->rewrite_card( $id, $content, $link_url, $meta ) : 0;
	}

	/**
	 * Replace one card's text, link and snapshot, keeping its id, author, dates,
	 * status, space and counts.
	 *
	 * @param int                  $id       Card (bn_posts) id.
	 * @param string               $content  New text.
	 * @param string               $link_url New link.
	 * @param array<string, mixed> $meta     New link_meta snapshot.
	 * @return int 1 when the row was written, else 0.
	 */
	private function rewrite_card( int $id, string $content, string $link_url, array $meta ): int {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$space_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT space_id FROM {$wpdb->prefix}bn_posts WHERE id = %d", $id ) );
		$updated  = $wpdb->update(
			$wpdb->prefix . 'bn_posts',
			array(
				'content'    => $content,
				'link_url'   => $link_url,
				'link_meta'  => wp_json_encode( $meta ),
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $id ),
			array( '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		wp_cache_delete( 'post_' . $id, self::CACHE_GROUP );
		if ( $space_id > 0 ) {
			/** Documented in create(). */
			do_action( 'buddynext_space_posts_changed', $space_id );
		}

		return is_int( $updated ) ? $updated : 0;
	}

	/**
	 * Merge fields into the link_meta of every card stamped with a partner id.
	 *
	 * One UPDATE (JSON_MERGE_PATCH) per thousand cards, so an event with two
	 * thousand attendee cards costs two writes, not two thousand. Each card's
	 * cached row is dropped and its space's feed is told it changed, as the other
	 * *_link_meta_* writers do.
	 *
	 * ponytail: the cards are found the way every *_link_meta_* method finds them,
	 * by reading the cards of this type (link_lookup index) and matching the id
	 * inside link_meta. That is a read of every card of the type on each call. If
	 * a site's partner cards grow large enough for that to show, give the partner
	 * id its own indexed column for all of those methods together.
	 *
	 * @since 1.2.5
	 *
	 * @param string               $type     Card post type.
	 * @param string               $meta_key link_meta field holding the partner id.
	 * @param int                  $value    The partner id.
	 * @param array<string, mixed> $fields   Fields to set on each card.
	 * @param array<string, mixed> $opts     Options, see IntegrationActivity::refresh_cards_by_meta().
	 * @param int|null             $next     Set to the last card id of a full batch, else null.
	 * @return int Cards changed.
	 */
	public function merge_link_meta_cards( string $type, string $meta_key, int $value, array $fields, array $opts = array(), ?int &$next = null ): int {
		global $wpdb;

		$next  = null;
		$extra = '';
		$args  = array( $type, '$.' . $meta_key, $value );
		if ( ! empty( $opts['user_id'] ) ) {
			$extra .= ' AND user_id = %d';
			$args[] = (int) $opts['user_id'];
		}
		if ( ! empty( $opts['published_only'] ) ) {
			$extra .= " AND status <> 'draft'";
		}
		$batch = (int) ( $opts['batch'] ?? 0 );
		if ( $batch > 0 ) {
			$extra .= ' AND id > %d ORDER BY id ASC LIMIT %d';
			$args[] = (int) ( $opts['after_id'] ?? 0 );
			$args[] = $batch;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $extra holds only fixed fragments with placeholders.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, space_id FROM {$wpdb->prefix}bn_posts
				 WHERE type = %s
				   AND link_meta IS NOT NULL
				   AND JSON_VALID( link_meta )
				   AND CAST( JSON_UNQUOTE( JSON_EXTRACT( link_meta, %s ) ) AS UNSIGNED ) = %d{$extra}",
				$args
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( $batch > 0 && count( (array) $rows ) >= $batch ) {
			$next = (int) end( $rows )['id'];
		}

		$ids = array_values( array_filter( array_map( static fn( $row ) => (int) $row['id'], (array) $rows ) ) );
		if ( empty( $ids ) ) {
			return 0;
		}

		// Written a thousand cards at a time, so the id list of a very popular
		// event never grows into one statement larger than the server accepts.
		$changed = 0;
		$patch   = (string) wp_json_encode( $fields );
		foreach ( array_chunk( $ids, 1000 ) as $chunk ) {
			$in = implode( ',', $chunk );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is an int-mapped id list.
			$changed += (int) $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->prefix}bn_posts SET link_meta = JSON_MERGE_PATCH( link_meta, %s ), updated_at = UTC_TIMESTAMP() WHERE id IN ({$in})",
					$patch
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			// A card whose link carries the per-member marker (?arg=) follows the partner's new address and keeps its marker.
			$arg = isset( $opts['link_arg'] ) ? '?' . $opts['link_arg'] . '=' : '';
			if ( '' !== $arg && ! empty( $opts['link_url'] ) ) {
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE {$wpdb->prefix}bn_posts
						 SET link_meta = JSON_SET( link_meta, '$.url', CONCAT( %s, SUBSTRING( link_url, LOCATE( %s, link_url ) ) ) ),
						     link_url = CONCAT( %s, SUBSTRING( link_url, LOCATE( %s, link_url ) ) )
						 WHERE id IN ({$in}) AND LOCATE( %s, link_url ) > 0",
						$opts['link_url'],
						$arg,
						$opts['link_url'],
						$arg,
						$arg
					)
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
		}

		$spaces = array();
		foreach ( (array) $rows as $row ) {
			wp_cache_delete( 'post_' . (int) $row['id'], self::CACHE_GROUP );
			if ( ! empty( $row['space_id'] ) ) {
				$spaces[ (int) $row['space_id'] ] = true;
			}
		}
		foreach ( array_keys( $spaces ) as $sid ) {
			/** Documented in create(). */
			do_action( 'buddynext_space_posts_changed', $sid );
		}

		return $changed;
	}

	/**
	 * Put every card of a type whose link_meta id matches into another space.
	 *
	 * The space-move counterpart of transition_link_meta_status(), used through
	 * IntegrationActivity::set_space_by_meta(). Privacy follows the rule publish()
	 * uses: 'space_members' inside a space, 'public' outside one (a signed-in-members card keeps
	 * 'members' wherever it sits). Each moved card's
	 * cache is dropped and both the old and the new space feeds are told.
	 *
	 * @param string $type     Post type marker (e.g. 'event').
	 * @param string $meta_key link_meta field name (e.g. 'event_id').
	 * @param int    $value    Value to match.
	 * @param int    $space_id Target BuddyNext space id, or 0 for none.
	 * @return int Cards moved.
	 */
	public function move_link_meta_space( string $type, string $meta_key, int $value, int $space_id ): int {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, space_id FROM {$wpdb->prefix}bn_posts
				 WHERE type = %s AND COALESCE( space_id, 0 ) <> %d
				   AND link_meta IS NOT NULL
				   AND JSON_VALID( link_meta )
				   AND CAST( JSON_UNQUOTE( JSON_EXTRACT( link_meta, %s ) ) AS UNSIGNED ) = %d",
				$type,
				$space_id,
				'$.' . $meta_key,
				$value
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return $this->move_rows_to_space( (array) $rows, $space_id );
	}

	/**
	 * Cards one whole-type audience change takes per call.
	 */
	public const AUDIENCE_BATCH = 500;

	/**
	 * Set the audience of every card of a type whose link_meta id matches: signed-in members only, or everyone.
	 *
	 * Used through IntegrationActivity::set_audience_by_meta() when a partner item's visibility level changes.
	 * 'members' stores privacy 'members'; otherwise a card at 'members' goes back to the privacy publish() gives
	 * it ('space_members' inside a space, 'public' outside one). Cards at any other privacy are never touched.
	 * Each changed card's cache is dropped and its space feed told.
	 *
	 * @since 1.3.1
	 *
	 * An empty $meta_key takes every card of the type, AUDIENCE_BATCH at a time: call again until fewer come back.
	 *
	 * @param string $type     Post type marker (e.g. 'event').
	 * @param string $meta_key link_meta field name (e.g. 'event_id'), or '' for the whole type.
	 * @param int    $value    Value to match.
	 * @param bool   $members  True for signed-in members only, false for everyone.
	 * @return int Cards changed.
	 */
	public function set_link_meta_members_audience( string $type, string $meta_key, int $value, bool $members ): int {
		global $wpdb;

		$match = 'type = %s AND link_meta IS NOT NULL AND JSON_VALID( link_meta )
			   AND CAST( JSON_UNQUOTE( JSON_EXTRACT( link_meta, %s ) ) AS UNSIGNED ) = %d';
		$args  = array( $type, '$.' . $meta_key, $value );
		$limit = '';
		if ( '' === $meta_key ) {
			$match = 'type = %s';
			$args  = array( $type );
			$limit = ' LIMIT ' . self::AUDIENCE_BATCH;
		}
		// Fixed SQL fragments, chosen by the flag; no caller input reaches them.
		$from_privacy = $members ? "privacy IN ( 'public', 'space_members' )" : "privacy = 'members'";
		$to_privacy   = $members ? "'members'" : "IF( COALESCE( space_id, 0 ) > 0, 'space_members', 'public' )";
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $match is a fixed fragment that carries its own placeholders.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, space_id FROM {$wpdb->prefix}bn_posts WHERE {$match} AND {$from_privacy}{$limit}",
				...$args
			),
			ARRAY_A
		);
		$ids  = array_values( array_filter( array_map( static fn( $row ) => (int) $row['id'], $rows ) ) );
		if ( array() === $ids ) {
			return 0;
		}

		$changed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}bn_posts SET privacy = {$to_privacy}, updated_at = UTC_TIMESTAMP() WHERE id IN ( " . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' )',
				...$ids
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$spaces = array();
		foreach ( $rows as $row ) {
			wp_cache_delete( 'post_' . (int) $row['id'], self::CACHE_GROUP );
			if ( ! empty( $row['space_id'] ) ) {
				$spaces[ (int) $row['space_id'] ] = true;
			}
		}
		foreach ( array_keys( $spaces ) as $sid ) {
			/** Documented in create(). */
			do_action( 'buddynext_space_posts_changed', $sid );
		}

		ExploreService::flush_decks();
		return is_int( $changed ) ? $changed : 0;
	}

	/**
	 * Put every card of a type that points at one link into another space.
	 *
	 * For cards a partner identifies by URL only (a Listora listing). Same rules as move_link_meta_space().
	 *
	 * @since 1.3.0
	 *
	 * @param string $type     Post type marker (e.g. 'listing').
	 * @param string $link_url The card's link.
	 * @param int    $space_id Target BuddyNext space id, or 0 for none.
	 * @return int Cards moved.
	 */
	public function move_link_url_space( string $type, string $link_url, int $space_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, space_id FROM {$wpdb->prefix}bn_posts WHERE type = %s AND link_url = %s AND COALESCE( space_id, 0 ) <> %d",
				$type,
				$link_url,
				$space_id
			),
			ARRAY_A
		);

		return $this->move_rows_to_space( (array) $rows, $space_id );
	}

	/**
	 * Move the given card rows (id, space_id) into a space and tell the old and new feeds.
	 *
	 * @param array<int,array<string,mixed>> $rows     Rows with id and space_id.
	 * @param int                            $space_id Target space id, or 0 for none.
	 * @return int Cards moved.
	 */
	private function move_rows_to_space( array $rows, int $space_id ): int {
		global $wpdb;

		$ids = array_values( array_filter( array_map( static fn( $row ) => (int) $row['id'], $rows ) ) );
		if ( empty( $ids ) ) {
			return 0;
		}

		$in = implode( ',', $ids );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is an int-mapped id list.
		$moved = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}bn_posts SET space_id = NULLIF( %d, 0 ), privacy = IF( privacy = 'members', privacy, %s ), updated_at = UTC_TIMESTAMP() WHERE id IN ({$in})",
				$space_id,
				$space_id > 0 ? 'space_members' : 'public'
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$spaces = $space_id > 0 ? array( $space_id => true ) : array();
		foreach ( $rows as $row ) {
			wp_cache_delete( 'post_' . (int) $row['id'], self::CACHE_GROUP );
			if ( ! empty( $row['space_id'] ) ) {
				$spaces[ (int) $row['space_id'] ] = true;
			}
		}
		foreach ( array_keys( $spaces ) as $sid ) {
			/** Documented in create(). */
			do_action( 'buddynext_space_posts_changed', $sid );
		}

		ExploreService::flush_decks();
		return is_int( $moved ) ? $moved : 0;
	}

	/**
	 * Cards about a WordPress post, and the link_meta field that holds its id.
	 */
	private const POST_CARD_KEYS = array(
		'article' => 'source_post_id',
		'job'     => 'job_id',
		'listing' => 'listing_id',
	);

	/**
	 * Give a member's article, job and listing cards to the post's current author.
	 *
	 * WordPress can hand a deleted member's posts to someone else, and does it with a direct query that
	 * fires no save hook. The card then still belonged to the old author and was removed with them. A card
	 * whose post is still theirs, or whose new author no longer exists, stays.
	 *
	 * @since 1.3.5
	 *
	 * @param int $user_id The previous author.
	 * @return int Cards moved.
	 */
	public function follow_source_authors( int $user_id ): int {
		global $wpdb;

		$total   = 0;
		$authors = array();
		$spaces  = array();
		foreach ( self::POST_CARD_KEYS as $type => $key ) {
			do {
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$rows  = (array) $wpdb->get_results(
					$wpdb->prepare(
						"SELECT c.id, c.space_id, p.post_author
						   FROM {$wpdb->prefix}bn_posts c
						   JOIN {$wpdb->posts} p ON p.ID = CAST( JSON_UNQUOTE( JSON_EXTRACT( c.link_meta, %s ) ) AS UNSIGNED )
						   JOIN {$wpdb->users} u ON u.ID = p.post_author
						  WHERE c.user_id = %d AND c.type = %s AND c.link_meta IS NOT NULL AND JSON_VALID( c.link_meta )
						    AND p.post_author <> %d
						  LIMIT 500",
						'$.' . $key,
						$user_id,
						$type,
						$user_id
					),
					ARRAY_A
				);
				$moved = 0;
				foreach ( $rows as $row ) {
					$moved += (int) $wpdb->update( $wpdb->prefix . 'bn_posts', array( 'user_id' => (int) $row['post_author'] ), array( 'id' => (int) $row['id'] ), array( '%d' ), array( '%d' ) );
					wp_cache_delete( 'post_' . (int) $row['id'], self::CACHE_GROUP );
					$authors[ (int) $row['post_author'] ] = true;
					$spaces[ (int) $row['space_id'] ]     = true;
				}
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$total += $moved;
			} while ( $moved > 0 && 500 === count( $rows ) ); // phpcs:ignore Squiz.PHP.DisallowSizeFunctionsInLoops.Found -- one page of rows.
		}

		foreach ( array_keys( $authors ) as $author ) {
			buddynext_service( 'feed_cache' )->invalidate_writer( $author );
			// Re-indexes that member's posts for search, so a moved card is found under its new author.
			/** Documented in ProfileController. */
			do_action( 'buddynext_user_search_visibility_changed', $author );
		}
		foreach ( array_filter( array_keys( $spaces ) ) as $space_id ) {
			/** Documented in create(). */
			do_action( 'buddynext_space_posts_changed', $space_id );
		}

		return $total;
	}

	/**
	 * One page of the cards of one type in a space, as id, link and link_meta (newest first).
	 *
	 * Lets a bridge re-place its partner items' cards when the Space they sit in changes type or is
	 * deleted. A Space can hold more cards than one page, so the caller walks the pages: pass the last
	 * id of a page as $before_id for the next, until a page comes back empty. One indexed read per
	 * page (space_type_feed).
	 *
	 * @since 1.3.0
	 * @since 1.3.1 Takes a $before_id cursor and returns each card's id.
	 *
	 * @param int    $space_id  Space id.
	 * @param string $type      Card type (e.g. 'event').
	 * @param int    $limit     Most rows to return.
	 * @param int    $before_id Only cards older than this id (0 = from the newest).
	 * @return array<int,array{id:int,link_url:string,link_meta:array<string,mixed>}>
	 */
	public function cards_in_space( int $space_id, string $type, int $limit = 500, int $before_id = 0 ): array {
		global $wpdb;

		if ( $space_id <= 0 || '' === $type ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, link_url, link_meta FROM {$wpdb->prefix}bn_posts WHERE space_id = %d AND type = %s AND ( %d = 0 OR id < %d ) ORDER BY id DESC LIMIT %d",
				$space_id,
				$type,
				$before_id,
				$before_id,
				max( 1, $limit )
			),
			ARRAY_A
		);

		return array_map(
			static function ( $row ): array {
				$meta = json_decode( (string) ( $row['link_meta'] ?? '' ), true );
				return array(
					'id'        => (int) ( $row['id'] ?? 0 ),
					'link_url'  => (string) ( $row['link_url'] ?? '' ),
					'link_meta' => is_array( $meta ) ? $meta : array(),
				);
			},
			$rows
		);
	}

	/**
	 * Move every card of one type out of a space and onto the site-wide feed.
	 *
	 * For a space that is about to be deleted while some of its cards point at
	 * content that outlives it (a published article): the cards keep their ids,
	 * dates, reactions and comments, and become public site-wide cards, so the
	 * space teardown that follows no longer finds them. One indexed UPDATE
	 * (space_type_feed); each moved card's cache is dropped.
	 *
	 * @since 1.3.0
	 *
	 * @param int    $space_id Space being emptied.
	 * @param string $type     Card type to move (e.g. 'article').
	 * @return int Cards moved.
	 */
	public function move_space_type_to_site( int $space_id, string $type ): int {
		global $wpdb;

		if ( $space_id <= 0 || '' === $type ) {
			return 0;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = array_map(
			'intval',
			(array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}bn_posts WHERE space_id = %d AND type = %s", $space_id, $type ) )
		);
		if ( array() === $ids ) {
			return 0;
		}

		$moved = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}bn_posts SET space_id = NULL, privacy = IF( privacy = 'members', privacy, 'public' ), updated_at = UTC_TIMESTAMP() WHERE space_id = %d AND type = %s",
				$space_id,
				$type
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		foreach ( $ids as $id ) {
			wp_cache_delete( 'post_' . $id, self::CACHE_GROUP );
		}

		return is_int( $moved ) ? $moved : 0;
	}

	/**
	 * Move the given cards from one status to another and tell every reader.
	 *
	 * Shared by the two transitions above. The update is guarded on $from again, so
	 * a card a moderator moved in between is left alone. Each moved card's cached
	 * row is dropped and its space's feed is told it changed, as a delete does;
	 * without that a withdrawn or restored card kept its old status for the cache's
	 * life.
	 *
	 * @param array<int,array{id:string|int,space_id:string|int|null}> $rows Cards to move.
	 * @param string                                                   $from Status they must still be in.
	 * @param string                                                   $to   Status to move them to.
	 * @return int Rows moved.
	 */
	private function move_status( array $rows, string $from, string $to ): int {
		$ids = array_values( array_filter( array_map( static fn( $row ) => (int) $row['id'], $rows ) ) );
		if ( empty( $ids ) ) {
			return 0;
		}

		global $wpdb;
		$in = implode( ',', $ids );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is an int-mapped id list.
		$moved = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}bn_posts SET status = %s, updated_at = UTC_TIMESTAMP() WHERE id IN ({$in}) AND status = %s", $to, $from ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$spaces = array();
		foreach ( $rows as $row ) {
			wp_cache_delete( 'post_' . (int) $row['id'], self::CACHE_GROUP );
			if ( ! empty( $row['space_id'] ) ) {
				$spaces[ (int) $row['space_id'] ] = true;
			}
		}
		foreach ( array_keys( $spaces ) as $space_id ) {
			/** Documented in create(). */
			do_action( 'buddynext_space_posts_changed', $space_id );
		}

		ExploreService::flush_decks();
		return is_int( $moved ) ? $moved : 0;
	}

	/**
	 * The posts carrying a media file, in the given statuses.
	 *
	 * One indexed lookup through bn_post_media, whatever the number of statuses
	 * (card 10344434252).
	 *
	 * @param int    $media_id    Media id.
	 * @param string ...$statuses Post statuses to match.
	 * @return int[] Post ids.
	 */
	public function ids_with_media( int $media_id, string ...$statuses ): array {
		$statuses = array_values( array_filter( $statuses, static fn( string $status ): bool => '' !== $status ) );
		if ( $media_id <= 0 || empty( $statuses ) ) {
			return array();
		}
		global $wpdb;
		$in = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is a placeholder list.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.id FROM {$wpdb->prefix}bn_post_media pm INNER JOIN {$wpdb->prefix}bn_posts p ON p.id = pm.post_id WHERE pm.media_id = %d AND p.status IN ({$in})",
				array_merge( array( $media_id ), $statuses )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * The document posts of one member that carry a given document, published ones unless asked otherwise.
	 *
	 * A document post keeps its file in link_meta (doc_id), not in media_ids, so
	 * bn_post_media does not know it. The author's own document posts are a
	 * short list, found through the author index; the JSON match runs on those
	 * rows only.
	 *
	 * @param int    $author_id Post author (the document's owner).
	 * @param int    $doc_id    Document media id.
	 * @param string $status    Post status.
	 * @return array<int,array{id:int,privacy:string,space_id:int}>
	 */
	public function document_posts( int $author_id, int $doc_id, string $status = 'published' ): array {
		if ( $author_id <= 0 || $doc_id <= 0 ) {
			return array();
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, privacy, space_id FROM {$wpdb->prefix}bn_posts
				  WHERE user_id = %d AND type = 'document' AND status = %s
				    AND link_meta IS NOT NULL AND JSON_VALID( link_meta )
				    AND CAST( JSON_UNQUOTE( JSON_EXTRACT( link_meta, '$.doc_id' ) ) AS UNSIGNED ) = %d
				  ORDER BY id DESC LIMIT 20",
				$author_id,
				$status,
				$doc_id
			),
			ARRAY_A
		);

		return array_map(
			static fn( array $row ): array => array(
				'id'       => (int) $row['id'],
				'privacy'  => (string) $row['privacy'],
				'space_id' => (int) $row['space_id'],
			),
			(array) $rows
		);
	}

	/**
	 * Record which media a post carries in bn_post_media.
	 *
	 * Called wherever bn_posts.media_ids is written: post create, the v63
	 * backfill, and remove_media_id() through its own delete.
	 *
	 * @param int   $post_id   Post id.
	 * @param int[] $media_ids Media ids the post carries.
	 * @return void
	 */
	public function index_media( int $post_id, array $media_ids ): void {
		$media_ids = array_values( array_unique( array_filter( array_map( 'absint', $media_ids ) ) ) );
		if ( $post_id <= 0 || empty( $media_ids ) ) {
			return;
		}
		global $wpdb;
		$rows = implode( ',', array_fill( 0, count( $media_ids ), '(%d,%d)' ) );
		$args = array();
		foreach ( $media_ids as $media_id ) {
			$args[] = $post_id;
			$args[] = $media_id;
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $rows is a (%d,%d) placeholder list.
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->prefix}bn_post_media (post_id, media_id) VALUES {$rows}", $args ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	}

	/**
	 * Drop one media id from a post's media_ids.
	 *
	 * @param int $post_id  Post id.
	 * @param int $media_id Media id to drop.
	 * @return int[] The media ids the post still holds.
	 */
	public function remove_media_id( int $post_id, int $media_id ): array {
		$post = $this->get( $post_id );
		if ( null === $post ) {
			return array();
		}
		$ids       = array_map( 'intval', (array) ( $post['media_ids'] ?? array() ) );
		$remaining = array_values( array_diff( $ids, array( $media_id ) ) );
		if ( count( $remaining ) !== count( $ids ) ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$wpdb->prefix . 'bn_posts',
				array(
					'media_ids'  => empty( $remaining ) ? null : wp_json_encode( $remaining ),
					'updated_at' => current_time( 'mysql', true ),
				),
				array( 'id' => $post_id )
			);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->delete(
				$wpdb->prefix . 'bn_post_media',
				array(
					'post_id'  => $post_id,
					'media_id' => $media_id,
				),
				array( '%d', '%d' )
			);
			wp_cache_delete( "post_{$post_id}", self::CACHE_GROUP );
		}
		return $remaining;
	}

	/**
	 * Withdraw a post whose media are all gone, or bring it back.
	 *
	 * Withdraw flips published -> draft and stamps link_meta.media_withdrawn, so
	 * restore only republishes posts this withdrew, never a member's own draft (a
	 * cancelled schedule is also 'draft'). Same id, date, reactions and comments.
	 *
	 * @param int  $post_id   Post id.
	 * @param bool $withdrawn True to withdraw, false to restore.
	 * @return bool Whether the post moved.
	 */
	public function set_media_withdrawn( int $post_id, bool $withdrawn ): bool {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$moved = $withdrawn
			? $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->prefix}bn_posts SET status = 'draft', updated_at = UTC_TIMESTAMP(),
					 link_meta = JSON_SET( IF( link_meta IS NOT NULL AND JSON_VALID( link_meta ), link_meta, '{}' ), '$.media_withdrawn', 1 )
					 WHERE id = %d AND status = 'published'",
					$post_id
				)
			)
			: $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->prefix}bn_posts SET status = 'published', updated_at = UTC_TIMESTAMP(),
					 link_meta = NULLIF( JSON_REMOVE( link_meta, '$.media_withdrawn' ), JSON_OBJECT() )
					 WHERE id = %d AND status = 'draft' AND link_meta IS NOT NULL AND JSON_VALID( link_meta )
					   AND JSON_EXTRACT( link_meta, '$.media_withdrawn' ) IS NOT NULL",
					$post_id
				)
			);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $moved > 0 ) {
			wp_cache_delete( "post_{$post_id}", self::CACHE_GROUP );
		}
		return $moved > 0;
	}

	/**
	 * Delete every post of a type whose `link_meta` carries an integer field equal
	 * to a value — e.g. remove all of an integration's cards for one source entity
	 * by the id it stamped on them.
	 *
	 * A bridge stores the partner id in link_meta at publish (an event_id, a
	 * course_id). When that entity is deleted, matching by the id is exact and
	 * safe, where a link_url prefix match is not (query-string permalinks collide).
	 * JSON_UNQUOTE(JSON_EXTRACT) reads the field whether it was stored numeric or
	 * quoted; scoped to a bounded, indexed `type` so the JSON read never scans the
	 * whole table.
	 *
	 * @param string    $type     Post type to scope to (e.g. 'event').
	 * @param string    $meta_key link_meta field name (e.g. 'event_id').
	 * @param int|int[] $value Value, or values, to match (many in ONE query, so a bulk delete is not one scan per id).
	 * @return int Rows removed.
	 */
	public function delete_by_link_meta_int( string $type, string $meta_key, int|array $value ): int {
		$values = array_values( array_filter( array_map( 'absint', (array) $value ) ) );
		if ( '' === $type || '' === $meta_key || array() === $values ) {
			return 0;
		}

		global $wpdb;

		// Resolve the matching posts FIRST, then route them through the shared
		// cascade. The old bare `DELETE FROM bn_posts` removed the post rows and
		// left every child row (comment reactions, notifications, reports, poll
		// data, shares, bookmarks, hashtags) orphaned — the exact class card
		// 10264292876 exists to close, on the one delete path that never used the
		// cascade. Reading id + space_id also lets the per-post hook fire so the
		// search index and other buddynext_post_deleted listeners drop the card.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, space_id, user_id FROM {$wpdb->prefix}bn_posts
				 WHERE type = %s
				   AND link_meta IS NOT NULL
				   AND JSON_VALID( link_meta )
				   AND CAST( JSON_UNQUOTE( JSON_EXTRACT( link_meta, %s ) ) AS UNSIGNED ) IN ( " . implode( ',', array_fill( 0, count( $values ), '%d' ) ) . ' )',
				array_merge( array( $type, '$.' . $meta_key ), $values )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( empty( $rows ) ) {
			return 0;
		}

		$post_ids  = array_map( static fn( array $r ): int => (int) $r['id'], $rows );
		$authors   = array_combine( $post_ids, array_map( static fn( array $r ): int => (int) $r['user_id'], $rows ) );
		$space_ids = array();
		foreach ( $rows as $r ) {
			$sid = (int) $r['space_id'];
			if ( $sid > 0 ) {
				$space_ids[ $sid ] = true;
			}
		}

		// Clear children, then the post rows themselves (chunked to match), inside
		// one transaction so a mid-sweep failure on THE bulk path — the thousands-of-
		// comments delete the transaction was justified by — rolls back all-or-
		// nothing rather than orphaning children (card 10264292876). Guarded against
		// the test harness for the same reason delete() is.
		$bn_use_txn = ! defined( 'WP_TESTS_DOMAIN' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in is an absint-mapped id list, injection-safe.
		if ( $bn_use_txn ) {
			$wpdb->query( 'START TRANSACTION' );
		}
		$bn_comments_by_post = array();
		$bn_swept            = $this->cascade_post_children( $post_ids, $bn_comments_by_post );

		$deleted      = 0;
		$bn_delete_ok = true;
		foreach ( array_chunk( $post_ids, self::CASCADE_CHUNK ) as $chunk ) {
			$chunk  = array_map( 'absint', $chunk );
			$in     = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$result = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}bn_posts WHERE id IN ({$in})", $chunk ) );
			if ( false === $result ) {
				$bn_delete_ok = false;
				break;
			}
			$deleted += (int) $result;
		}

		if ( ! $bn_swept || ! $bn_delete_ok ) {
			if ( $bn_use_txn ) {
				$wpdb->query( 'ROLLBACK' );
			}
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			return 0;
		}
		if ( $bn_use_txn ) {
			$wpdb->query( 'COMMIT' );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange

		// Bust caches and fire the delete hook per post so listeners (search index,
		// trending, streaks, webhooks, hashtags, embeddings, analytics) clean up —
		// a system delete, so user id 0.
		foreach ( $post_ids as $pid ) {
			wp_cache_delete( "post_{$pid}", self::CACHE_GROUP );
			/** Documented in delete(). */
			do_action( 'buddynext_post_deleted', $pid, 0, $authors[ $pid ] ?? 0 );
		}
		$this->announce_comments_deleted( $bn_comments_by_post );

		// One invalidation per affected space (documented in create()).
		foreach ( array_keys( $space_ids ) as $sid ) {
			do_action( 'buddynext_space_posts_changed', $sid );
		}

		return $deleted;
	}

	/**
	 * Whether a member may take part in a post: react, share, save, vote.
	 *
	 * The one rule for the offer: the website card and the feed's viewer_state.can_interact
	 * both ask here. They hold "React, share, bookmark and vote" (a suspended member does
	 * not), are not banned from the post's Space, and the post is published. Each feature's own
	 * switch and the commenting rule (CommentService::viewer_can_comment()) are separate.
	 *
	 * @since 1.3.5
	 *
	 * @param array<string,mixed> $post   Post row (`status`, `space_id`).
	 * @param int                 $viewer Member (0 = guest).
	 * @return bool
	 */
	public static function viewer_can_interact( array $post, int $viewer ): bool {
		if ( $viewer <= 0 || empty( self::STATUSES[ (string) ( $post['status'] ?? 'published' ) ]['readable'] ) ) {
			return false;
		}
		$space_id = (int) ( $post['space_id'] ?? 0 );
		if ( $space_id > 0 && buddynext_service( 'permissions' )->is_space_banned( $viewer, $space_id ) ) {
			return false;
		}
		if ( self::seen_past_a_rule( $post, $viewer ) ) {
			return false;
		}
		return buddynext_can( $viewer, 'buddynext-feed/interact' );
	}

	/**
	 * Whether a member reads this post only because of what they run, so may look but not take part:
	 * whoever moderates the space or the site sees past a block, and a moderator opens a reported post.
	 *
	 * @since 1.3.6
	 *
	 * @param array<string,mixed> $post   Post row.
	 * @param int                 $viewer Viewer.
	 * @return bool
	 */
	public static function seen_past_a_rule( array $post, int $viewer ): bool {
		$author = (int) ( $post['user_id'] ?? 0 );
		// Only those two meet a post past a block; everyone else never gets the card, so nothing is asked.
		$may_see_past = (int) ( $post['space_id'] ?? 0 ) > 0 || buddynext_service( 'moderation' )->sees_hidden_authors( $viewer );
		if ( $may_see_past && $author > 0 && $author !== $viewer && null !== \BuddyNext\Moderation\InteractionGuard::author_refusal( $viewer, $author ) ) {
			return true;
		}

		return self::opened_for_review( $post, $viewer ) && null !== buddynext_service( 'post_service' )->visibility_error( (int) $post['id'], $viewer );
	}

	/**
	 * Whether a member may react to a post or vote in its poll: viewer_can_interact(), and the
	 * post's Space is not archived. Sharing and saving an archived post stay open.
	 *
	 * @since 1.3.6
	 *
	 * @param array<string,mixed> $post   Post row (`status`, `space_id`).
	 * @param int                 $viewer Member (0 = guest).
	 * @return bool
	 */
	public static function viewer_can_react( array $post, int $viewer ): bool {
		$space_id = (int) ( $post['space_id'] ?? 0 );
		return self::viewer_can_interact( $post, $viewer )
			&& ( $space_id <= 0 || ! buddynext_service( 'spaces' )->is_archived( $space_id ) );
	}

	/**
	 * Why a member may not pin this post, or null when they may.
	 *
	 * The one rule for "may this member pin this post": pin() refuses with it and
	 * the feed's viewer_state.can_pin reports it, so the control and the route can
	 * never disagree. Reads only the post row, so it costs nothing per feed card.
	 * The per-member pin limit is NOT part of it: that is a count, answered by
	 * pin() with an actionable pin_limit_reached error.
	 *
	 * @param array<string,mixed> $post    Hydrated post (user_id, space_id, status).
	 * @param int                 $user_id Member asking.
	 * @return WP_Error|null
	 */
	public static function pin_refusal( array $post, int $user_id ): ?WP_Error {
		// Pinning is PROFILE-ONLY. Space posts are featured through Announcements
		// (admin-controlled, expiring, dismissible), so a post in a space can never
		// be pinned — refuse it explicitly rather than silently no-op.
		if ( (int) ( $post['space_id'] ?? 0 ) > 0 ) {
			return new WP_Error(
				'pin_not_allowed_in_space',
				__( 'Posts in a space cannot be pinned. Use an announcement to feature a post.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		// Own post only. A member's profile pins are their own curation — no admin
		// or moderator pins another member's post. assert_owner() is deliberately
		// NOT used: its admin escape hatch would rearrange how a member presents
		// themselves on their own profile.
		if ( $user_id <= 0 || (int) ( $post['user_id'] ?? 0 ) !== $user_id ) {
			return new WP_Error( 'not_post_owner', __( 'You are not the owner of this post.', 'buddynext' ) );
		}

		// Only a published post can be pinned: a draft, a scheduled or held post,
		// or one hidden by reports is not on the profile to be featured.
		if ( 'published' !== (string) ( $post['status'] ?? '' ) ) {
			return new WP_Error( 'pin_not_published', __( 'Only a published post can be pinned.', 'buddynext' ), array( 'status' => 409 ) );
		}

		return null;
	}

	/**
	 * Pin a post to the author's own profile.
	 *
	 * Profile-only: spaces surface important content through Announcements, not
	 * pins, so a post that lives in a space cannot be pinned.
	 *
	 * @param int $post_id Post to pin.
	 * @param int $user_id Requesting user (must be the post owner).
	 * @return true|WP_Error
	 */
	public function pin( int $post_id, int $user_id ): bool|WP_Error {
		$post = $this->get( $post_id );
		if ( null === $post ) {
			return new WP_Error( 'post_not_found', __( 'Post not found.', 'buddynext' ), array( 'status' => 404 ) );
		}

		$refusal = self::pin_refusal( $post, $user_id );
		if ( null !== $refusal ) {
			return $refusal;
		}

		global $wpdb;

		/**
		 * Filter the maximum number of pinned posts allowed per scope.
		 *
		 * Free behaviour: 1 pin per scope (profile or space). Pro can raise this
		 * limit for premium members by returning a higher integer.
		 *
		 * @since 1.0.0
		 *
		 * @param int      $limit    Maximum pinned posts allowed. Default 1.
		 * @param int|null $space_id Space ID when pinning inside a space, null for profile pins.
		 * @param int      $user_id  The user performing the pin action.
		 */
		// $space_id is always null now (pinning is profile-only); passed for the
		// filter's stable 3-arg signature so Pro can still raise a member's cap.
		$pin_limit = (int) apply_filters( 'buddynext_post_pin_limit', 1, null, $user_id );

		// One ceiling for everyone, whatever a plan or a filter asks for. 0 used to
		// mean unlimited (and administrators had no limit), and a profile then
		// opened on a wall of pinned posts with the recent ones out of sight.
		$pin_limit = $pin_limit > 0 ? min( $pin_limit, self::PIN_CEILING ) : self::PIN_CEILING;

		if ( $pin_limit > 0 ) {
			// Count only PUBLISHED profile pins this author already holds, excluding
			// this post (so re-pinning an already-pinned post is idempotent, not a
			// false cap hit). A trashed/pending post must never consume a pin slot.
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$pinned_count = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts
					 WHERE user_id = %d AND is_pinned = 1 AND space_id IS NULL
					   AND status = 'published' AND id <> %d",
					$user_id,
					$post_id
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			if ( $pinned_count >= $pin_limit ) {
				$error = new WP_Error(
					'pin_limit_reached',
					sprintf(
						/* translators: %d: the maximum number of pinned posts allowed in this scope. */
						_n(
							'You have reached the maximum of %d pinned post.',
							'You have reached the maximum of %d pinned posts.',
							$pin_limit,
							'buddynext'
						),
						$pin_limit
					)
				);

				/**
				 * Filter the WP_Error returned when a member hits a plan-driven limit.
				 *
				 * Fired at every write path whose cap can be supplied by a membership
				 * plan (currently pinned posts and spaces created). Free ships no plans,
				 * so standalone behaviour is the unfiltered error — which already names
				 * the limit. Pro hooks this to rewrite the message so it also names the
				 * member's plan as the reason and attaches an `upgrade_url` to the error
				 * data, turning a bare refusal into an actionable one.
				 *
				 * Listeners MUST return a WP_Error.
				 *
				 * @since 1.0.8
				 *
				 * @param WP_Error $error     The limit-reached error.
				 * @param string   $limit_key Which limit was hit: 'pinned_posts' | 'spaces_created'.
				 * @param int      $limit     The cap that was reached.
				 * @param int      $user_id   The member who hit the cap.
				 */
				return apply_filters( 'buddynext_plan_limit_error', $error, 'pinned_posts', $pin_limit, $user_id );
			}
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'bn_posts',
			array(
				'is_pinned'  => 1,
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $post_id ),
			array( '%d', '%s' ),
			array( '%d' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		wp_cache_delete( "post_{$post_id}", self::CACHE_GROUP );

		// A pin change alters what a cached feed shows for this post, so refresh the
		// author's feed cache.
		if ( function_exists( 'buddynext_service' ) ) {
			buddynext_service( 'feed_cache' )->invalidate_writer( (int) $post['user_id'] );
		}

		return true;
	}

	/**
	 * Unpin a post.
	 *
	 * @param int $post_id Post to unpin.
	 * @param int $user_id Requesting user (must be owner).
	 * @return true|WP_Error
	 */
	public function unpin( int $post_id, int $user_id ): bool|WP_Error {
		$post = $this->get( $post_id );
		if ( null === $post ) {
			return new WP_Error( 'post_not_found', __( 'Post not found.', 'buddynext' ), array( 'status' => 404 ) );
		}

		// Owner only, mirroring pin(): a member's profile pins are their own
		// curation, so no admin/moderator unpin of another member's post.
		// assert_owner() is not used — its admin escape hatch would bypass this.
		if ( (int) $post['user_id'] !== $user_id ) {
			return new WP_Error( 'not_post_owner', __( 'You are not the owner of this post.', 'buddynext' ) );
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'bn_posts',
			array(
				'is_pinned'  => 0,
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $post_id ),
			array( '%d', '%s' ),
			array( '%d' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		wp_cache_delete( "post_{$post_id}", self::CACHE_GROUP );

		// Mirror pin(): refresh the author's feed cache after the pin state changes.
		$bn_unpinned = $this->get( $post_id );
		if ( $bn_unpinned && function_exists( 'buddynext_service' ) ) {
			buddynext_service( 'feed_cache' )->invalidate_writer( (int) ( $bn_unpinned['user_id'] ?? 0 ) );
		}

		return true;
	}

	/**
	 * Increment the share_count for a post (floor 0).
	 *
	 * @param int         $post_id Target post.
	 * @param int         $delta   +1 or -1.
	 * @param string|null $at      UTC time of the share, for a +1. Null means now.
	 */
	public function adjust_share_count( int $post_id, int $delta, ?string $at = null ): void {
		if ( $delta > 0 ) {
			$this->increment_counter( $post_id, 'share_count', $at );
		} else {
			$this->decrement_counter( $post_id, 'share_count' );
		}
	}

	/**
	 * Counter columns on bn_posts that may be incremented/decremented.
	 *
	 * @var string[]
	 */
	private const COUNTER_COLUMNS = array( 'comment_count', 'reaction_count', 'share_count' );

	/**
	 * Increment a bn_posts counter column by 1 and bust the post cache.
	 *
	 * Single home for the denormalised engagement counters — callers in
	 * CommentService, ReactionService and the WPMediaVerse bridge route here
	 * instead of writing bn_posts directly.
	 *
	 * @param int         $post_id Post id.
	 * @param string      $column  One of self::COUNTER_COLUMNS.
	 * @param string|null $at      UTC time of the engaging record. Null means now.
	 */
	public function increment_counter( int $post_id, string $column, ?string $at = null ): void {
		if ( $post_id <= 0 || ! in_array( $column, self::COUNTER_COLUMNS, true ) ) {
			return;
		}

		global $wpdb;
		$stamp = \BuddyNext\Core\Backdate::resolve( $at );
		// A new reaction/comment/share marks the post as freshly active — bump
		// last_activity_at so the "Active" feed surfaces it. Decrement does not
		// (removing engagement is not activity). GREATEST: an older backdated
		// record never moves a post backwards, and a live one still lands on now.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}bn_posts SET {$column} = {$column} + 1, last_activity_at = GREATEST( COALESCE( last_activity_at, %s ), %s ), updated_at = GREATEST( updated_at, %s ) WHERE id = %d",
				$stamp,
				$stamp,
				$stamp,
				$post_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		wp_cache_delete( "post_{$post_id}", self::CACHE_GROUP );
	}

	/**
	 * Decrement a bn_posts counter column by 1 (never below zero) and bust cache.
	 *
	 * @param int    $post_id Post id.
	 * @param string $column  One of self::COUNTER_COLUMNS.
	 */
	public function decrement_counter( int $post_id, string $column ): void {
		if ( $post_id <= 0 || ! in_array( $column, self::COUNTER_COLUMNS, true ) ) {
			return;
		}

		global $wpdb;
		// GREATEST(1, col) - 1 floors at zero WITHOUT underflowing the UNSIGNED
		// column (col - 1 when col is 0 wraps to a huge value on unsigned).
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare( "UPDATE {$wpdb->prefix}bn_posts SET {$column} = GREATEST(1, {$column}) - 1, updated_at = UTC_TIMESTAMP() WHERE id = %d", $post_id )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		wp_cache_delete( "post_{$post_id}", self::CACHE_GROUP );
	}

	/**
	 * Reconcile reaction_count and comment_count on bn_posts from actual rows.
	 *
	 * Authoritative drift-correction shared by the daily cron (all posts) and by
	 * GDPR erasure (scoped to affected posts). Counters are maintained
	 * incrementally on every write, so this is a safety-net reconcile only.
	 *
	 * Uses LEFT JOIN + COALESCE so a post whose counter has drifted above zero
	 * but has zero actual reactions/comments is reset to 0 — an INNER JOIN can
	 * never reach those rows. The WHERE guard limits writes to genuinely drifted
	 * rows, keeping the pass cheap on large tables; when $post_ids is given the
	 * inner aggregates are scoped too so erasure never scans the whole table.
	 *
	 * @param int[] $post_ids Optional. Limit reconcile to these posts; empty = all.
	 * @return void
	 */
	public function recount_counters( array $post_ids = array() ): void {
		global $wpdb;

		$post_ids = array_values( array_unique( array_filter( array_map( 'intval', $post_ids ) ) ) );

		$scope_outer  = '';
		$scope_inner  = '';
		$scope_shares = '';
		if ( array() !== $post_ids ) {
			$ids_in       = implode( ',', $post_ids );
			$scope_outer  = " AND p.id IN ({$ids_in})";
			$scope_inner  = " AND object_id IN ({$ids_in})";
			$scope_shares = " AND post_id IN ({$ids_in})";
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// bn_reactions uses object_type + object_id (not post_id).
		$wpdb->query(
			"UPDATE {$wpdb->prefix}bn_posts p
			 LEFT JOIN (
			     SELECT object_id, COUNT(*) AS cnt
			       FROM {$wpdb->prefix}bn_reactions
			      WHERE object_type = 'post'{$scope_inner}
			      GROUP BY object_id
			 ) r ON r.object_id = p.id
			 SET p.reaction_count = COALESCE(r.cnt, 0), p.updated_at = UTC_TIMESTAMP()
			 WHERE p.reaction_count <> COALESCE(r.cnt, 0){$scope_outer}"
		);

		// bn_comments uses object_type + object_id (not post_id).
		$wpdb->query(
			"UPDATE {$wpdb->prefix}bn_posts p
			 LEFT JOIN (
			     SELECT object_id, COUNT(*) AS cnt
			       FROM {$wpdb->prefix}bn_comments
			      WHERE is_deleted = 0
			        AND is_hidden = 0
			        AND object_type = 'post'{$scope_inner}
			      GROUP BY object_id
			 ) c ON c.object_id = p.id
			 SET p.comment_count = COALESCE(c.cnt, 0), p.updated_at = UTC_TIMESTAMP()
			 WHERE p.comment_count <> COALESCE(c.cnt, 0){$scope_outer}"
		);

		// bn_shares uses post_id. Reconciled here too (S2(c)) so share_count — a hot
		// per-event counter — has the same nightly self-heal as reaction/comment,
		// instead of drifting until an admin clicks the manual recount button.
		$wpdb->query(
			"UPDATE {$wpdb->prefix}bn_posts p
			 LEFT JOIN (
			     SELECT post_id, COUNT(*) AS cnt
			       FROM {$wpdb->prefix}bn_shares
			      WHERE 1 = 1{$scope_shares}
			      GROUP BY post_id
			 ) s ON s.post_id = p.id
			 SET p.share_count = COALESCE(s.cnt, 0), p.updated_at = UTC_TIMESTAMP()
			 WHERE p.share_count <> COALESCE(s.cnt, 0){$scope_outer}"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		foreach ( $post_ids as $pid ) {
			wp_cache_delete( "post_{$pid}", self::CACHE_GROUP );
		}
	}

	/**
	 * Return a post's author id, or 0 if the post does not exist.
	 *
	 * @param int $post_id Post id.
	 * @return int
	 */
	public function get_author_id( int $post_id ): int {
		if ( $post_id <= 0 ) {
			return 0;
		}

		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT user_id FROM {$wpdb->prefix}bn_posts WHERE id = %d", $post_id )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Schedule a post: set status='scheduled' and the future scheduled_at.
	 *
	 * Owns the bn_posts status/scheduled_at write so the Pro scheduled-posts
	 * feature does not reach into Free's table directly. Callers do their own
	 * ownership/validation checks first.
	 *
	 * @param int    $post_id      Post id.
	 * @param string $scheduled_at UTC datetime (Y-m-d H:i:s).
	 * @return bool
	 */
	public function set_schedule( int $post_id, string $scheduled_at ): bool {
		if ( $post_id <= 0 || '' === $scheduled_at ) {
			return false;
		}

		// A PUBLISHED post is not schedulable, and this guard is the fix for a LIVE bug.
		//
		// This wrote status='scheduled' unconditionally. The route that reaches it
		// (POST /posts/{id}/schedule) is guarded only by post_owner_permission, and its caller
		// checks ownership and that the datetime is in the future — neither checks what the post
		// currently IS. So any post owner could take a post that is already live, "schedule" it,
		// and have it silently pulled OUT of the feed. Not a future trap: a shipped route
		// anyone can hit today.
		//
		// Scheduling is a transition from not-yet-public. Draft and scheduled qualify;
		// published does not.
		$current = $this->get( $post_id );

		if ( null === $current || ! in_array( (string) ( $current['status'] ?? '' ), array( 'draft', 'scheduled' ), true ) ) {
			return false;
		}

		$poll_end = (string) ( $current['poll_options'][0]['end_date'] ?? '' );
		if ( '' !== $poll_end && null !== $this->poll_opens_after_end( $poll_end, $scheduled_at ) ) {
			return false;
		}

		$pin_expiry = 'announcement' === ( $current['type'] ?? '' ) ? (string) ( $current['site_pin_expires_at'] ?? '' ) : '';
		if ( is_wp_error( $this->schedule_window_error( $scheduled_at, $pin_expiry ) ) ) {
			return false;
		}

		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->update(
			$wpdb->prefix . 'bn_posts',
			array(
				'status'       => 'scheduled',
				'scheduled_at' => $scheduled_at,
				'updated_at'   => current_time( 'mysql', true ),
			),
			array( 'id' => $post_id ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		wp_cache_delete( "post_{$post_id}", self::CACHE_GROUP );

		// Re-point the on-demand publisher at the (possibly new) earliest due post.
		ScheduledPostsPublisher::arm();

		return false !== $updated;
	}

	/**
	 * Cancel a schedule: revert status to 'draft' and clear scheduled_at.
	 *
	 * @param int $post_id Post id.
	 * @return bool
	 */
	public function clear_schedule( int $post_id ): bool {
		if ( $post_id <= 0 ) {
			return false;
		}

		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->update(
			$wpdb->prefix . 'bn_posts',
			array(
				'status'       => 'draft',
				'scheduled_at' => null,
				'updated_at'   => current_time( 'mysql', true ),
			),
			array( 'id' => $post_id ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		wp_cache_delete( "post_{$post_id}", self::CACHE_GROUP );

		// One fewer scheduled post — re-arm (or disarm when none remain).
		ScheduledPostsPublisher::arm();

		return false !== $updated;
	}

	/**
	 * Publish a (scheduled) post: set status='published' and clear its schedule.
	 *
	 * Bumps created_at + last_activity_at to the publish time (UTC) so a post
	 * that was scheduled days ago surfaces fresh in the feed when it goes live
	 * rather than at its original, now-buried position. scheduled_at is cleared
	 * because a live post that still carries one reads as pending to every client
	 * of the post shape. The one publish write for both the cron and Publish Now.
	 *
	 * @param int $post_id Post id.
	 * @return bool True only when a row was published; false for a missing post.
	 */
	public function mark_published( int $post_id ): bool {
		if ( $post_id <= 0 ) {
			return false;
		}

		$now = current_time( 'mysql', true );

		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->update(
			$wpdb->prefix . 'bn_posts',
			array(
				'status'           => 'published',
				'scheduled_at'     => null,
				'created_at'       => $now,
				'last_activity_at' => $now,
				'updated_at'       => $now,
			),
			array( 'id' => $post_id ),
			array( '%s', '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		wp_cache_delete( "post_{$post_id}", self::CACHE_GROUP );

		// update() returns 0 when no row matched; that is a missing post, not a publish.
		return (int) $updated > 0;
	}

	/**
	 * Publish a SCHEDULED post immediately, at now.
	 *
	 * Free owned every other publish transition and this one was missing, so Pro's "Publish
	 * Now" button hand-rolled a raw UPDATE — and hand-rolled it differently. It set status and
	 * cleared scheduled_at, and never touched created_at. Feeds order by `created_at DESC`, so
	 * the post went live at the moment it was COMPOSED: schedule something on the 1st for the
	 * 20th, hit Publish Now on the 5th, and it appears buried under four days of feed. The
	 * author pressed a button called Publish Now and nobody saw the post.
	 *
	 * Every other publish path already bumps the timestamp for exactly this reason —
	 * mark_published() (the cron), approve_pending() (moderation). The convention was
	 * established everywhere except the one button whose name promises it.
	 *
	 * Clearing scheduled_at is load-bearing, not tidiness: a post left with a future
	 * scheduled_at is a post the scheduling layer still believes is pending.
	 *
	 * @param int $post_id Post to publish.
	 * @return bool True when the row was updated. False also when the author may no longer post there.
	 */
	public function publish_scheduled_now( int $post_id ): bool {
		$post = (array) $this->get( $post_id );
		if ( ! ScheduledPostsPublisher::author_may_publish( (int) ( $post['user_id'] ?? 0 ), (int) ( $post['space_id'] ?? 0 ) ) ) {
			return false;
		}
		if ( ! $this->approve_files( $post_id ) ) {
			return false;
		}
		if ( ! $this->mark_published( $post_id ) ) {
			return false;
		}

		// Re-arm: the cron event may still be pointing at a post that is no longer scheduled.
		// set_schedule() and clear_schedule() both re-arm; this is the third transition and
		// must too.
		ScheduledPostsPublisher::arm();

		/**
		 * Fires when a scheduled post is published ahead of its schedule.
		 *
		 * @since 1.0.8
		 *
		 * @param int $post_id The post that went live.
		 */
		do_action( 'buddynext_scheduled_post_published', $post_id );

		return true;
	}

	/**
	 * Hold a scheduled post whose time has come while a file in it still waits for approval.
	 *
	 * @since 1.3.6
	 *
	 * @param int $post_id Post id.
	 * @return bool True when the post is now held.
	 */
	public function hold_for_files( int $post_id ): bool {
		$post = $this->get( $post_id );
		if ( ! is_array( $post ) || ! \BuddyNext\Media\MediaClient::awaiting_approval( self::file_ids( $post ) ) ) {
			return false;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$held = $wpdb->update(
			$wpdb->prefix . 'bn_posts',
			array(
				'status'       => 'pending',
				'scheduled_at' => null,
			),
			array( 'id' => $post_id )
		);
		wp_cache_delete( "post_{$post_id}", self::CACHE_GROUP );

		return (bool) $held;
	}

	/**
	 * Approve the files of a post that is being published: approving the post approves what it shows.
	 *
	 * Only for whoever may approve files in MediaVerse. Any member can own a Space, so a Space's owner or moderator
	 * may approve its posts but not the uploads the site checks first.
	 *
	 * @since 1.3.6
	 *
	 * @param int $post_id Post id.
	 * @phpstan-impure Approving the last file publishes the post.
	 *
	 * @return bool False while a file of the post still waits for somebody who may approve it.
	 */
	private function approve_files( int $post_id ): bool {
		$waiting = \BuddyNext\Media\MediaClient::awaiting_approval( self::file_ids( (array) $this->get( $post_id ) ) );
		if ( ! $waiting ) {
			return true;
		}
		$service = \BuddyNext\Media\MediaClient::moderation();
		if ( ! is_object( $service ) || ! method_exists( $service, 'approve' ) || ! current_user_can( 'moderate_mvs_media' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- The engine registers it.
			return false;
		}
		foreach ( $waiting as $media_id ) {
			$service->approve( $media_id, get_current_user_id() );
		}

		return true;
	}

	/**
	 * Whether a post belongs to an archived Space, which takes no new posts.
	 *
	 * @since 1.3.6
	 *
	 * @param int $post_id Post id.
	 * @return bool
	 */
	public function in_archived_space( int $post_id ): bool {
		$space_id = (int) ( $this->get( $post_id )['space_id'] ?? 0 );

		return $space_id > 0 && buddynext_service( 'spaces' )->is_archived( $space_id );
	}

	/**
	 * Approve a held ('pending') post: publish it now and run the live
	 * side-effects (feed fan-out, notifications, indexing, mentions) that were
	 * deferred at creation. The post is timestamped to the approval moment so it
	 * surfaces as fresh content rather than being buried at its authored time.
	 *
	 * @param int  $post_id Post id.
	 * @param bool $read    False when only its files were approved, so nobody has read the words yet.
	 * @return bool True when a pending post was approved. False also while its Space is archived: the post waits.
	 */
	public function approve_pending( int $post_id, bool $read = true ): bool {
		if ( $post_id <= 0 || $this->in_archived_space( $post_id ) ) {
			return false;
		}

		// The last file's approval publishes the post through this same method, so there may be nothing left to do.
		if ( 'pending' === (string) ( $this->get( $post_id )['status'] ?? '' ) ) {
			if ( ! $this->approve_files( $post_id ) ) {
				return false;
			}
			if ( 'published' === (string) ( $this->get( $post_id )['status'] ?? '' ) ) {
				return true;
			}
		}

		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT user_id, space_id, type, content, link_url, status FROM {$wpdb->prefix}bn_posts WHERE id = %d LIMIT 1",
				$post_id
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) || 'pending' !== ( $row['status'] ?? '' ) ) {
			return false;
		}

		$now     = current_time( 'mysql', true );
		$updated = $wpdb->update(
			$wpdb->prefix . 'bn_posts',
			array(
				'status'           => 'published',
				'created_at'       => $now,
				'last_activity_at' => $now,
				'updated_at'       => $now,
			),
			array( 'id' => $post_id ),
			array( '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( false === $updated ) {
			return false;
		}

		wp_cache_delete( "post_{$post_id}", self::CACHE_GROUP );

		$author = (int) $row['user_id'];
		if ( $read ) {
			$this->run_post_published_effects(
				$post_id,
				$author,
				(string) $row['type'],
				array(
					'content'  => (string) ( $row['content'] ?? '' ),
					'space_id' => (int) ( $row['space_id'] ?? 0 ),
					'link_url' => $row['link_url'] ?? null,
				)
			);
		} else {
			$this->run_published_effects( $post_id ); // Meets the word rules now, as a scheduled post does.
		}

		/**
		 * Fires when a held post is approved by a moderator.
		 *
		 * @param int $post_id Post id.
		 * @param int $author  Author user id.
		 */
		do_action( 'buddynext_post_approved', $post_id, $author );

		return true;
	}

	/**
	 * Reject a held ('pending') post: soft-delete it (status='deleted') so it
	 * never goes live, and announce the decision for notification + audit.
	 *
	 * @param int    $post_id Post id.
	 * @param string $reason  Optional reason shown to the author.
	 * @return bool True when a pending post was rejected.
	 */
	public function reject_pending( int $post_id, string $reason = '' ): bool {
		if ( $post_id <= 0 ) {
			return false;
		}

		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT user_id, status FROM {$wpdb->prefix}bn_posts WHERE id = %d LIMIT 1",
				$post_id
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) || 'pending' !== ( $row['status'] ?? '' ) ) {
			return false;
		}

		$updated = $wpdb->update(
			$wpdb->prefix . 'bn_posts',
			array(
				'status'     => 'deleted',
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $post_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( false === $updated ) {
			return false;
		}

		wp_cache_delete( "post_{$post_id}", self::CACHE_GROUP );

		/**
		 * Fires when a held post is rejected by a moderator.
		 *
		 * @param int    $post_id Post id.
		 * @param int    $author  Author user id.
		 * @param string $reason  Optional reason.
		 */
		do_action( 'buddynext_post_rejected', $post_id, (int) $row['user_id'], $reason );

		return true;
	}

	/**
	 * Count posts awaiting pre-moderation approval, optionally scoped to a set
	 * of spaces (for space-scoped moderators). Uses COUNT(*) — never list-then-count.
	 *
	 * @param array<int,int> $space_ids Limit to these space ids (empty = all).
	 * @return int
	 */
	public function count_pending( array $space_ids = array() ): int {
		global $wpdb;
		$space_ids = array_values( array_filter( array_map( 'absint', $space_ids ) ) );
		// The IN (...) placeholder string is built internally from a fixed count of %d tokens (one per absint'd id); phpcs cannot see the interpolated placeholders.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		if ( empty( $space_ids ) ) {
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts WHERE status = 'pending'" );
		}
		$placeholders = implode( ',', array_fill( 0, count( $space_ids ), '%d' ) );
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts WHERE status = 'pending' AND space_id IN ($placeholders)",
				$space_ids
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	}

	/**
	 * Count draft announcements, optionally scoped to given spaces.
	 *
	 * The sibling of `count_pending()` above, and deliberately identical in shape:
	 * same argument, same empty-means-site-wide rule, same prepared IN (...) build.
	 * A consumer that has learned one has learned the other.
	 *
	 * Exists because the data was already there and only raw SQL could reach it -
	 * `bn_posts` carries `space_id`, `status` and `is_announcement` with indexes on
	 * all three, so an owner dashboard wanting "3 drafts waiting" either wrote its
	 * own query against another plugin's table or did without. Neither is a thing
	 * BuddyNext should make a consumer choose between.
	 *
	 * Announcements are matched on `is_announcement = 1` AND `type = 'announcement'`,
	 * the same pair `FeedService::list_all_announcements()` uses. Either alone is a
	 * near-miss: the column is the flag, the type is what the composer writes, and a
	 * row can carry one without the other after a type change.
	 *
	 * @since 1.1.6
	 *
	 * @param array<int,int> $space_ids Space ids to scope to. Empty counts site-wide.
	 * @return int
	 */
	public function count_draft_announcements( array $space_ids = array() ): int {
		global $wpdb;

		$space_ids = array_values( array_filter( array_map( 'absint', $space_ids ) ) );

		// The IN (...) placeholder string is built internally from a fixed count of %d tokens (one per absint'd id); phpcs cannot see the interpolated placeholders.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		if ( empty( $space_ids ) ) {
			return (int) $wpdb->get_var(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts
				 WHERE status = 'draft' AND is_announcement = 1 AND type = 'announcement'"
			);
		}

		$placeholders = implode( ',', array_fill( 0, count( $space_ids ), '%d' ) );

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}bn_posts
				 WHERE status = 'draft' AND is_announcement = 1 AND type = 'announcement'
				   AND space_id IN ($placeholders)",
				$space_ids
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
	}

	/**
	 * List posts awaiting pre-moderation approval (oldest first), hydrated with
	 * author + space for the review queue. Paginated per the scale contract.
	 *
	 * @param int            $limit     Max rows (1-100).
	 * @param int            $offset    Offset for pagination.
	 * @param array<int,int> $space_ids Limit to these space ids (empty = all).
	 * @return array<int,array<string,mixed>>
	 */
	public function get_pending_for_review( int $limit = 50, int $offset = 0, array $space_ids = array() ): array {
		$limit     = max( 1, min( 100, $limit ) );
		$offset    = max( 0, $offset );
		$space_ids = array_values( array_filter( array_map( 'absint', $space_ids ) ) );

		global $wpdb;
		// The IN (...) placeholder string is built internally from a fixed count of %d tokens; phpcs miscounts the interpolated placeholders vs the $params array (LIMIT/OFFSET + ids).
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$space_sql = '';
		$params    = array();
		if ( ! empty( $space_ids ) ) {
			$space_sql = ' AND p.space_id IN (' . implode( ',', array_fill( 0, count( $space_ids ), '%d' ) ) . ')';
			$params    = $space_ids;
		}
		$params[] = $limit;
		$params[] = $offset;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.id, p.user_id, p.space_id, p.type, p.content, p.link_url, p.media_ids, p.link_meta, p.created_at,
				        u.display_name AS author_name, s.name AS space_name
				 FROM {$wpdb->prefix}bn_posts p
				 LEFT JOIN {$wpdb->users} u ON u.ID = p.user_id
				 LEFT JOIN {$wpdb->prefix}bn_spaces s ON s.id = p.space_id
				 WHERE p.status = 'pending'{$space_sql}
				 ORDER BY p.created_at ASC
				 LIMIT %d OFFSET %d",
				$params
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * List a member's OWN posts that are held for pre-moderation approval, so the
	 * author can see what is waiting (the front-end "pending review" surface).
	 * Newest first.
	 *
	 * @param int $user_id Author user id.
	 * @param int $limit   Max rows (1-100).
	 * @return array<int,array<string,mixed>>
	 */
	public function get_pending_by_author( int $user_id, int $limit = 50 ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		$limit = max( 1, min( 100, $limit ) );

		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, space_id, type, content, link_url, created_at
				 FROM {$wpdb->prefix}bn_posts
				 WHERE user_id = %d AND status = 'pending'
				 ORDER BY created_at DESC
				 LIMIT %d",
				$user_id,
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * List posts in a given status, oldest scheduled first (capped per scale contract).
	 *
	 * @param string $status Post status (e.g. 'scheduled').
	 * @param int    $limit  Max rows.
	 * @return array<int,array<string,mixed>>
	 */
	public function get_posts_by_status( string $status, int $limit = 50 ): array {
		$status = sanitize_key( $status );
		if ( '' === $status ) {
			return array();
		}
		$limit = max( 1, min( 100, $limit ) );

		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, user_id, space_id, type, content, privacy, status, scheduled_at, created_at
				 FROM {$wpdb->prefix}bn_posts
				 WHERE status = %s
				 ORDER BY scheduled_at ASC
				 LIMIT %d",
				$status,
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Paginated, filterable activity query for the admin Activity screen.
	 *
	 * Big-site ready: LIMIT/OFFSET on the page, a dedicated COUNT for the total,
	 * every WHERE column indexed (status_scheduled, space_feed, user_feed,
	 * post_created), and the author search bounded by the users table's own
	 * indexes. Content search is a LIKE scan, kept cheap by pagination and the
	 * other filters narrowing the set first. Returns raw rows; the caller batches
	 * author lookups to avoid an N+1.
	 *
	 * @param array{search?:string,type?:string,status?:string,space_id?:int,author_id?:int,date_from?:string,date_to?:string,page?:int,per_page?:int} $args Filters + paging.
	 * @return array{items:array<int,array<string,mixed>>,total:int}
	 */
	public function admin_query( array $args ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'bn_posts';

		$per_page = max( 1, min( 100, (int) ( $args['per_page'] ?? 25 ) ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$offset   = ( $page - 1 ) * $per_page;

		$where  = array( '1=1' );
		$params = array();

		$status = sanitize_key( (string) ( $args['status'] ?? '' ) );
		if ( '' !== $status && isset( self::STATUSES[ $status ] ) ) {
			$where[]  = 'p.status = %s';
			$params[] = $status;
		}

		$type = sanitize_key( (string) ( $args['type'] ?? '' ) );
		if ( '' !== $type ) {
			$where[]  = 'p.type = %s';
			$params[] = $type;
		}

		$space_id = (int) ( $args['space_id'] ?? 0 );
		if ( $space_id > 0 ) {
			$where[]  = 'p.space_id = %d';
			$params[] = $space_id;
		}

		$author_id = (int) ( $args['author_id'] ?? 0 );
		if ( $author_id > 0 ) {
			$where[]  = 'p.user_id = %d';
			$params[] = $author_id;
		}

		$date_from = (string) ( $args['date_from'] ?? '' );
		if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date_from ) ) {
			$where[]  = 'p.created_at >= %s';
			$params[] = $date_from . ' 00:00:00';
		}

		$date_to = (string) ( $args['date_to'] ?? '' );
		if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date_to ) ) {
			$where[]  = 'p.created_at <= %s';
			$params[] = $date_to . ' 23:59:59';
		}

		$search = trim( (string) ( $args['search'] ?? '' ) );
		if ( '' !== $search ) {
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where[]  = '( p.content LIKE %s OR p.user_id IN ( SELECT ID FROM ' . $wpdb->users . ' WHERE user_login LIKE %s OR display_name LIKE %s ) )';
			$params[] = $like;
			$params[] = $like;
			$params[] = '%' . $wpdb->esc_like( wp_kses_normalize_entities( $search ) ) . '%'; // WordPress stores a name's & as &amp;.
		}

		$where_sql = implode( ' AND ', $where );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders are built dynamically with $params.
		$count_sql = "SELECT COUNT(*) FROM {$table} p WHERE {$where_sql}";
		$total     = (int) ( $params
			? $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) )
			: $wpdb->get_var( $count_sql ) );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.id, p.user_id, p.space_id, p.type, p.content, p.status, p.is_announcement,
						p.reaction_count, p.comment_count, p.share_count, p.created_at, p.edited_at
				 FROM {$table} p
				 WHERE {$where_sql}
				 ORDER BY p.created_at DESC
				 LIMIT %d OFFSET %d",
				array_merge( $params, array( $per_page, $offset ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		return array(
			'items' => is_array( $rows ) ? $rows : array(),
			'total' => $total,
		);
	}

	/**
	 * Fetch an active announcement post, or null if the id is not an announcement.
	 *
	 * @param int $post_id Post id.
	 * @return array<string,mixed>|null
	 */
	public function get_announcement( int $post_id ): ?array {
		if ( $post_id <= 0 ) {
			return null;
		}

		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}bn_posts WHERE id = %d AND is_announcement = 1 AND type = 'announcement' LIMIT 1",
				$post_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return ! empty( $row ) ? $row : null;
	}

	/**
	 * Is this row an announcement that is still running?
	 *
	 * Flagged as an announcement and not past its end time. Ending one (by hand
	 * or when its time runs out) only stamps the end time.
	 *
	 * @param array<string,mixed> $row Raw bn_posts row.
	 * @return bool
	 */
	public static function is_live_announcement( array $row ): bool {
		if ( 1 !== (int) ( $row['is_announcement'] ?? 0 ) ) {
			return false;
		}
		$expires = (string) ( $row['site_pin_expires_at'] ?? '' );
		return '' === $expires || strtotime( $expires . ' UTC' ) > time();
	}

	/**
	 * Why a member may not create an announcement, or null when they may.
	 *
	 * Announcements must be switched on. Site-wide needs the announce permission
	 * (community admins by default); a Space announcement needs the Space owner
	 * or moderator role. create() and the posts route both ask this.
	 *
	 * @param int $user_id  Author.
	 * @param int $space_id Target Space (0 = site-wide).
	 * @return WP_Error|null
	 */
	public function announcement_refusal( int $user_id, int $space_id = 0 ): ?WP_Error {
		// The feed only shows announcements while the toggle is on, so one accepted while it is off would never surface.
		$off = buddynext_feature_refusal( 'announcements', 'feature_disabled', __( 'Announcements are turned off for this community.', 'buddynext' ) );
		if ( $off ) {
			return $off;
		}

		$can_announce = $space_id > 0
			? buddynext_can( $user_id, 'buddynext-moderate-space', array( 'space_id' => $space_id ) )
			: buddynext_can( $user_id, 'buddynext-feed/announce' );

		/**
		 * Filter whether a user may create an announcement.
		 *
		 * @param bool $can_announce Default: the buddynext-feed/announce ability site-wide, or a moderator of the target space.
		 * @param int  $user_id      Author.
		 * @param int  $space_id     Target space (0 = site-wide).
		 */
		if ( ! (bool) apply_filters( 'buddynext_can_create_announcement', $can_announce, $user_id, $space_id ) ) {
			return new WP_Error(
				'forbidden',
				__( 'You do not have permission to create this announcement.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		return null;
	}

	/**
	 * End an announcement by expiring its site pin now. Returns true if a row changed.
	 *
	 * @param int $post_id Post id.
	 * @return bool
	 */
	public function end_announcement( int $post_id ): bool {
		if ( $post_id <= 0 ) {
			return false;
		}

		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		// Stamp the end time and keep is_announcement: the post stays an
		// announcement on record (Engagement > Announcements lists it as Ended),
		// and hydrate() reports it as no longer live, so its card drops the
		// banner and End button. This used to clear the flag instead, which made
		// every announcement ended from its card vanish from the admin list.
		$updated = $wpdb->update(
			$wpdb->prefix . 'bn_posts',
			array(
				'site_pin_expires_at' => gmdate( 'Y-m-d H:i:s' ),
				'updated_at'          => current_time( 'mysql', true ),
			),
			array(
				'id'              => $post_id,
				'is_announcement' => 1,
			),
			array( '%s', '%s' ),
			array( '%d', '%d' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( $updated ) {
			wp_cache_delete( "post_{$post_id}", self::CACHE_GROUP );

			// The announcement candidate lists are cached per scope, and this writer only
			// has a post id — it does not know which space the announcement belonged to.
			// A version bump invalidates every scope at once rather than guessing a key.
			FeedService::flush_announcement_ids();
		}

		return (bool) $updated;
	}

	/**
	 * Resolve the safeguard service from the container.
	 *
	 * Returns the container-bound instance when the helper is available,
	 * or a fresh instance as a fallback (e.g. unit-test contexts).
	 *
	 * @return SafeguardService
	 */
	private static function get_safeguard(): SafeguardService {
		if ( function_exists( 'buddynext_service' ) ) {
			return buddynext_service( 'safeguard' );
		}

		return new SafeguardService();
	}

	/**
	 * Whether the author currently has an active suspension.
	 *
	 * Resolves the moderation service from the container when available and
	 * falls back to a fresh instance otherwise (e.g. unit-test contexts). Any
	 * failure to resolve the service degrades to "not suspended" so the post
	 * path never fatals when moderation is unavailable.
	 *
	 * @param int $user_id Author user ID.
	 * @return bool True when the user has an active, unexpired suspension.
	 */
	private function is_author_suspended( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}

		$moderation = function_exists( 'buddynext_service' )
			? buddynext_service( 'moderation' )
			: new ModerationService();

		if ( ! $moderation instanceof ModerationService ) {
			return false;
		}

		return $moderation->is_suspended( $user_id );
	}

	/**
	 * Check whether the given user owns the given post.
	 *
	 * @param int $post_id Post ID.
	 * @param int $user_id User ID to check.
	 * @return true|WP_Error True if owner; WP_Error('not_post_owner') otherwise.
	 */
	private function assert_owner( int $post_id, int $user_id ): bool|WP_Error {
		$post = $this->get( $post_id );

		if ( null === $post ) {
			return new WP_Error( 'post_not_found', __( 'Post not found.', 'buddynext' ), array( 'status' => 404 ) );
		}

		// The post owner may manage their own post; "Edit anyone's post or
		// comment" (site administrators and community admins by default) may
		// manage any member's post they can read - see may_edit_others().
		if ( (int) $post['user_id'] !== $user_id && ! $this->may_edit_others( $post_id, $user_id ) ) {
			return new WP_Error(
				'not_post_owner',
				__( 'You are not the owner of this post.', 'buddynext' )
			);
		}

		return true;
	}

	/**
	 * Whether a user may edit or hide another member's post.
	 *
	 * "Edit anyone's post or comment" is delegable, but seeing private content
	 * stays a site-administrator power: anyone else holding it may act only on a
	 * post visibility_error() already lets them read. Without this, an edit
	 * request (whose response returns the full row) read any post by id.
	 *
	 * @param int $post_id Post ID.
	 * @param int $user_id Acting user ID.
	 * @return bool
	 */
	public function may_edit_others( int $post_id, int $user_id ): bool {
		if ( $user_id <= 0 || ! buddynext_can( $user_id, 'buddynext-feed/edit-any-post' ) ) {
			return false;
		}
		return user_can( $user_id, 'manage_options' ) || null === $this->visibility_error( $post_id, $user_id );
	}

	/**
	 * Whether a member may delete a post: the author, whoever holds "Delete anyone's post", and the
	 * owner and moderators of the space it is in. Deletion only; editing and hiding ask
	 * can_moderate_post().
	 *
	 * @since 1.3.6
	 *
	 * @param array<string,mixed> $post      Post row (user_id, space_id).
	 * @param int                 $user_id   Acting member.
	 * @return bool
	 */
	public static function may_delete( array $post, int $user_id ): bool {
		$author_id = (int) ( $post['user_id'] ?? 0 );

		return $user_id > 0 && $author_id > 0
			&& ( $author_id === $user_id
				|| buddynext_can( $user_id, 'buddynext-feed/delete-any-post' )
				|| buddynext_service( 'privacy' )->runs_space( $user_id, (int) ( $post['space_id'] ?? 0 ) ) );
	}

	/**
	 * Whether a user may moderate (remove) a post they do not own.
	 *
	 * Site admins can remove any post; a space owner or moderator can remove
	 * posts inside the space they moderate (resolved through PermissionService,
	 * which also honours moderator scoping). Also gates editing and hiding, so
	 * the "Delete anyone's post" capability is NOT read here: delete() adds it
	 * for deletion alone.
	 *
	 * @param int $post_id Post ID.
	 * @param int $user_id Acting user ID.
	 * @return bool
	 */
	private function can_moderate_post( int $post_id, int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}

		if ( $this->may_edit_others( $post_id, $user_id ) ) {
			return true;
		}

		$post     = $this->get( $post_id );
		$space_id = $post ? (int) ( $post['space_id'] ?? 0 ) : 0;

		if ( $space_id > 0 && function_exists( 'buddynext_service' ) ) {
			return (bool) buddynext_service( 'permissions' )->can(
				$user_id,
				'buddynext-moderate-space',
				array( 'space_id' => $space_id )
			);
		}

		return false;
	}

	/**
	 * Hide a post from the feed, or restore it — the moderator action behind the
	 * admin Activity screen's bulk Hide/Restore.
	 *
	 * Hiding flips a published post to 'under_review', the exact state the feed
	 * already suppresses and the report auto-hide uses; restoring flips it back.
	 * Only a published post can be hidden and only an under_review one restored, so
	 * a post already in the target state (or deleted by someone else) is a no-op
	 * reported as done, never an error. Busts the post cache, records the action in
	 * the moderation log with the acting admin, and fires the same
	 * buddynext_post_auto_hidden / buddynext_post_restored hooks the report path
	 * uses. Restoring does NOT touch the post's open reports.
	 *
	 * @param int  $post_id  Post to hide or restore.
	 * @param bool $hidden   True to hide (publish → under_review), false to restore.
	 * @param int  $actor_id The moderator/admin acting.
	 * @return bool|WP_Error True when done (including a no-op); WP_Error if the
	 *                       actor may not moderate the post.
	 */
	public function set_hidden( int $post_id, bool $hidden, int $actor_id ): bool|WP_Error {
		if ( ! $this->can_moderate_post( $post_id, $actor_id ) ) {
			return new WP_Error(
				'cannot_moderate_post',
				__( 'You do not have permission to moderate this post.', 'buddynext' ),
				array( 'status' => 403 )
			);
		}

		global $wpdb;

		$from = $hidden ? 'published' : 'under_review';
		$to   = $hidden ? 'under_review' : 'published';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$changed = (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}bn_posts SET status = %s, updated_at = UTC_TIMESTAMP() WHERE id = %d AND status = %s",
				$to,
				$post_id,
				$from
			)
		);

		if ( $changed > 0 ) {
			wp_cache_delete( "post_{$post_id}", 'buddynext_posts' );
			$this->log_hidden_action( $post_id, $hidden ? 'post_hidden' : 'post_restored', $actor_id );

			if ( $hidden ) {
				do_action( 'buddynext_post_auto_hidden', $post_id );
			} else {
				do_action( 'buddynext_post_restored', $post_id, $actor_id );
			}
		}

		return true;
	}

	/**
	 * Record a Hide/Restore in the moderation log with the acting admin, scoped to
	 * the post's space so the space Moderation tab shows it.
	 *
	 * @param int    $post_id  Post acted on.
	 * @param string $action   'post_hidden' or 'post_restored'.
	 * @param int    $actor_id The acting admin/moderator.
	 * @return void
	 */
	private function log_hidden_action( int $post_id, string $action, int $actor_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$space_id = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT space_id FROM {$wpdb->prefix}bn_posts WHERE id = %d", $post_id )
		);

		( new \BuddyNext\Moderation\ModerationLogService() )->log(
			$actor_id,
			$action,
			array(
				'post_id'  => $post_id,
				'space_id' => $space_id,
			)
		);
	}

	/**
	 * Why a poll cannot take this end time, or null when it can.
	 *
	 * A past deadline publishes a poll nobody can vote on, and a malformed one used to
	 * be stored as no deadline at all, so the poll silently never closed.
	 *
	 * @param mixed  $end_date     Requested UTC "Y-m-d H:i:s" deadline; empty = no deadline.
	 * @param string $scheduled_at UTC time the post goes live, if it is scheduled.
	 * @return WP_Error|null
	 */
	private function poll_end_error( $end_date, string $scheduled_at = '' ): ?WP_Error {
		if ( null === $end_date || '' === $end_date ) {
			return null;
		}

		$parsed = is_string( $end_date ) ? \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $end_date, new \DateTimeZone( 'UTC' ) ) : false;
		if ( false === $parsed || $parsed->format( 'Y-m-d H:i:s' ) !== $end_date ) {
			return new WP_Error(
				'invalid_poll_end_date',
				__( 'That poll end time is not a valid date and time.', 'buddynext' ),
				array( 'status' => 422 )
			);
		}

		if ( $parsed->getTimestamp() <= time() ) {
			return new WP_Error(
				'poll_end_in_past',
				__( 'Pick a poll end time in the future.', 'buddynext' ),
				array( 'status' => 422 )
			);
		}

		return $this->poll_opens_after_end( $end_date, $scheduled_at );
	}

	/**
	 * Refuse a publish time in the past, or an announcement expiry at or before its publish time.
	 *
	 * A publish time up to 60 seconds old counts as "now" (clock skew between browser and server).
	 * An expiry is compared with the publish time, or with now when the post is not scheduled.
	 *
	 * @param string $scheduled_at UTC publish time; '' = publish now.
	 * @param string $expires_at   UTC announcement expiry; '' = none.
	 * @return WP_Error|null
	 */
	private function schedule_window_error( string $scheduled_at, string $expires_at ): ?WP_Error {
		$now     = time();
		$publish = $now;

		if ( '' !== trim( $scheduled_at ) ) {
			$publish = strtotime( $scheduled_at );
			if ( false === $publish ) {
				return new WP_Error( 'invalid_schedule', __( 'That is not a valid date and time.', 'buddynext' ), array( 'status' => 400 ) );
			}
			if ( $publish < $now - 60 ) {
				return new WP_Error( 'schedule_in_past', __( 'Choose a publish time in the future.', 'buddynext' ), array( 'status' => 400 ) );
			}
		}

		$expires = '' === trim( $expires_at ) ? false : strtotime( $expires_at );
		if ( false !== $expires && $expires <= max( $publish, $now ) ) {
			return new WP_Error( 'announcement_expiry_before_publish', __( 'The announcement must end after it is published.', 'buddynext' ), array( 'status' => 400 ) );
		}

		return null;
	}

	/**
	 * Refuse a publish time at or after the poll's deadline: it would go live already closed.
	 *
	 * @param string $end_date     UTC poll deadline.
	 * @param string $scheduled_at UTC time the post goes live ('' = now).
	 * @return WP_Error|null
	 */
	private function poll_opens_after_end( string $end_date, string $scheduled_at ): ?WP_Error {
		$opens = '' === $scheduled_at ? false : strtotime( $scheduled_at . ' UTC' );
		if ( false === $opens || $opens < strtotime( $end_date . ' UTC' ) ) {
			return null;
		}

		return new WP_Error(
			'poll_end_before_publish',
			__( 'The poll would end before the post is published. Pick a later end time or an earlier publish time.', 'buddynext' ),
			array( 'status' => 422 )
		);
	}

	/**
	 * Insert poll options for a new poll post.
	 *
	 * @param int      $post_id  Post ID.
	 * @param string[] $options  Option texts (ordered as provided).
	 * @param string   $end_date Optional UTC "Y-m-d H:i:s" deadline; stored on
	 *                           every option row (poll-level value) so vote() and
	 *                           the renderer can read it without a separate table.
	 *                           Empty string = no deadline (open indefinitely).
	 */
	private function insert_poll_options( int $post_id, array $options, string $end_date = '' ): void {
		global $wpdb;

		// create() has already refused anything but a valid future deadline.
		$end_value = '' !== $end_date ? $end_date : null;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		foreach ( array_values( $options ) as $i => $raw ) {
			// Accept both flat string values and associative arrays with label/text keys.
			if ( is_array( $raw ) ) {
				$text = (string) ( $raw['label'] ?? $raw['text'] ?? $raw['option_text'] ?? '' );
			} else {
				$text = (string) $raw;
			}
			if ( '' === trim( $text ) ) {
				continue;
			}
			$wpdb->insert(
				$wpdb->prefix . 'bn_poll_options',
				array(
					'post_id'       => $post_id,
					'option_text'   => $text,
					'display_order' => $i,
					'vote_count'    => 0,
					'end_date'      => $end_value,
				),
				array( '%d', '%s', '%d', '%d', '%s' )
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Decode a column that is JSON in the database but may arrive already decoded.
	 *
	 * Hydrate() documents a RAW wpdb row, but real callers pass it the output of
	 * get(), which is itself hydrated — live_announcement_row() does exactly that.
	 * The old `json_decode( (string) $value )` then ran over an ARRAY, which
	 * stringifies to the literal "Array", fails to parse, and returns null. So an
	 * announcement carrying media silently lost it: get() reported media_ids [702]
	 * while active_announcement() reported null for the same post.
	 *
	 * Passing through an already-decoded value makes hydrate() idempotent, which is
	 * the property those callers were assuming all along.
	 *
	 * @param mixed $value Raw JSON string, an already-decoded value, or null.
	 * @return mixed Decoded value, or null when absent/unparseable.
	 */
	private static function decode_json_field( $value ) {
		if ( is_string( $value ) ) {
			return json_decode( $value, true );
		}

		return is_array( $value ) ? $value : null;
	}

	/**
	 * Hydrate a raw database row into a post array.
	 *
	 * Decodes JSON fields and casts integer columns. For poll posts, fetches
	 * and attaches poll_options. Safe to call on an already-hydrated row.
	 *
	 * @param array $row Raw associative row from wpdb.
	 * @return array
	 */
	public function hydrate( array $row ): array {
		$post = array(
			'id'                   => (int) $row['id'],
			'user_id'              => (int) $row['user_id'],
			'space_id'             => isset( $row['space_id'] ) ? (int) $row['space_id'] : null,
			'shared_post_id'       => isset( $row['shared_post_id'] ) ? (int) $row['shared_post_id'] : null,
			'type'                 => $row['type'] ?? 'text',
			'content'              => $row['content'] ?? '',
			'media_ids'            => self::decode_json_field( $row['media_ids'] ?? null ),
			'link_url'             => $row['link_url'] ?? null,
			'link_meta'            => self::decode_json_field( $row['link_meta'] ?? null ),
			'privacy'              => $row['privacy'] ?? 'public',
			'reaction_count'       => (int) ( $row['reaction_count'] ?? 0 ),
			'comment_count'        => (int) ( $row['comment_count'] ?? 0 ),
			'share_count'          => (int) ( $row['share_count'] ?? 0 ),
			'is_pinned'            => (int) ( $row['is_pinned'] ?? 0 ),
			// Live, not merely flagged: an announcement past its end time (ended by
			// hand or run its course) keeps the column for the admin record, but
			// every card, API reader and app must treat it as an ordinary post.
			'is_announcement'      => self::is_live_announcement( $row ) ? 1 : 0,
			'content_warning'      => (bool) ( $row['content_warning'] ?? false ),
			'content_warning_type' => $row['content_warning_type'] ?? null,
			'members_only'         => (bool) ( $row['members_only'] ?? false ),
			// Lifecycle status (published | pending | scheduled | draft). Feeds only
			// ever return published rows, but the create response exposes it so the
			// composer can tell when pre-moderation held a post instead of publishing.
			'status'               => $row['status'] ?? 'published',
			// Optional columns — defaulted so hydrate() tolerates partial rows
			// (feed/hashtag SELECTs that omit them) without an undefined-key notice.
			'site_pin_expires_at'  => $row['site_pin_expires_at'] ?? null,
			'edited_at'            => $row['edited_at'] ?? null,
			'scheduled_at'         => $row['scheduled_at'] ?? null,
			'created_at'           => $row['created_at'] ?? '',
			'updated_at'           => $row['updated_at'] ?? null,
		);

		// The space's type, so a card can tell a genuinely narrowed audience from
		// one the space does not enforce (an open space treats 'space_members' as
		// public — owner decision, card 10313019984 — so its lock badge would lie).
		// Prefer a joined column; otherwise read it from SpaceService::get(), which
		// is object-cached per space and invalidated when a space is updated — so a
		// feed spanning several spaces costs one cached lookup each (never one per
		// post) AND never serves a stale type after an open→private change, which a
		// process-lifetime static memo would.
		// The space's name and slug ride the same cached read, so a client can head a
		// card "Alice ▸ Design Guild" and link the space without a lookup per card
		// (the feed pages prime every space on the page in one query first).
		$space = null;
		if ( $post['space_id'] && function_exists( 'buddynext_service' ) ) {
			$space = buddynext_service( 'spaces' )->get( (int) $post['space_id'] );
		}
		if ( isset( $row['space_type'] ) ) {
			$post['space_type'] = (string) $row['space_type'];
		} else {
			$post['space_type'] = is_array( $space ) ? (string) ( $space['type'] ?? '' ) : '';
		}
		$post['space_name'] = is_array( $space ) ? \BuddyNext\Profile\FieldType::plain_text( (string) ( $space['name'] ?? '' ) ) : '';
		$post['space_slug'] = is_array( $space ) ? (string) ( $space['slug'] ?? '' ) : '';

		if ( 'poll' === ( $row['type'] ?? '' ) ) {
			$post['poll_options'] = $this->fetch_poll_options( (int) $row['id'] );
		}

		return self::with_live_source( $post );
	}

	/**
	 * A blog article card shows its source post as it is now, not as it was at publish.
	 *
	 * Applied on every read, cached or not: get() caches the hydrated post, and with a
	 * persistent object cache that copy kept an edited title or a cover added after
	 * publishing off the card until the cache expired.
	 *
	 * @param array $post Hydrated post.
	 * @return array
	 */
	private static function with_live_source( array $post ): array {
		if ( BlogPostListener::TYPE === ( $post['type'] ?? '' ) && is_array( $post['link_meta'] ?? null ) ) {
			$post['link_meta'] = BlogPostListener::live_link_meta( $post['link_meta'] );
		}

		// A text-only card type (job, discussion) never shows a picture, even on a card made before that rule: dropped here, on every read, so the feed, REST, the app and Explore agree and the stored row is left alone.
		if ( is_array( $post['link_meta'] ?? null ) && IntegrationActivity::is_text_only( (string) ( $post['type'] ?? '' ) ) ) {
			unset( $post['link_meta']['image'], $post['link_meta']['thumbnail'], $post['link_meta']['thumb'] );
		}

		return $post;
	}

	/**
	 * Fetch poll options for a given post.
	 *
	 * @param int $post_id Poll post ID.
	 * @return array[]
	 */
	private function fetch_poll_options( int $post_id ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, option_text, display_order, vote_count, end_date
				 FROM {$wpdb->prefix}bn_poll_options
				 WHERE post_id = %d
				 ORDER BY display_order ASC",
				$post_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_map(
			fn( $r ) => array(
				'id'            => (int) $r['id'],
				'option_text'   => $r['option_text'],
				'display_order' => (int) $r['display_order'],
				'vote_count'    => (int) $r['vote_count'],
				'end_date'      => $r['end_date'] ?? null,
			),
			(array) $rows
		);
	}

	/**
	 * Public accessor for Open Graph metadata extraction.
	 *
	 * Wraps the private fetch_og_meta() so the REST controller can build a live
	 * link-preview card while the user is composing — without exposing the
	 * private static directly. Returns the same shape (title/description/thumbnail),
	 * with empty strings when the URL is unreachable or carries no OG tags.
	 *
	 * @param string $url URL to fetch.
	 * @return array{title: string, description: string, thumbnail: string}
	 */
	public function og_meta( string $url ): array {
		$url = esc_url_raw( $url );
		if ( '' === $url ) {
			return array(
				'title'       => '',
				'description' => '',
				'thumbnail'   => '',
			);
		}

		return self::fetch_og_meta( $url );
	}

	/**
	 * Cached oEmbed player HTML for a link URL, or '' when not embeddable.
	 *
	 * Lets the feed render YouTube/Vimeo/etc. as a player instead of a plain
	 * link card. Uses `discover => false` so only WordPress's registered oEmbed
	 * providers are honoured — no arbitrary URL fetch (SSRF-safe). Result is
	 * cached in a 12h transient keyed by URL because bn_posts are not WP posts,
	 * so WP's per-post oEmbed cache never applies here.
	 *
	 * @param string $url Link URL.
	 * @return string oEmbed HTML, or '' if the URL has no registered provider.
	 */
	public static function oembed_html( string $url ): string {
		$url = trim( $url );
		if ( '' === $url || ! function_exists( 'wp_oembed_get' ) ) {
			return '';
		}

		$key    = 'bn_oembed_' . md5( $url );
		$cached = get_transient( $key );
		if ( false !== $cached ) {
			return (string) $cached;
		}

		$result = wp_oembed_get( $url, array( 'discover' => false ) );
		$html   = is_string( $result ) ? $result : '';
		set_transient( $key, $html, 12 * HOUR_IN_SECONDS );

		return $html;
	}

	/**
	 * Wire the async link-preview worker. Called once from Plugin::init().
	 *
	 * @return void
	 */
	public static function register_async(): void {
		add_action( self::LINK_META_HOOK, array( self::class, 'resolve_link_meta' ), 10, 1 );
	}

	/**
	 * Queue a link post's preview scrape so it runs outside the member's request.
	 *
	 * Deliberately has NO inline fallback. Every other async seam in the plugin
	 * (search indexing, hashtags) falls back to running inline when no scheduler
	 * is available, because the work is local and cheap. This work is neither: it
	 * is an HTTP request to a third-party server, and running it inline is exactly
	 * the defect being fixed. A preview that never resolves costs the member a
	 * plain link card; a preview fetched inline can cost them their post.
	 *
	 * So on a host with no Action Scheduler AND no working cron, link_meta stays
	 * empty and the card renders as a bare link — degraded, never broken, and the
	 * post itself is already saved either way.
	 *
	 * @param int $post_id Post ID to resolve.
	 * @return void
	 */
	private static function dispatch_link_meta( int $post_id ): void {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::LINK_META_HOOK, array( $post_id ), 'buddynext' );
			return;
		}

		if ( ! wp_next_scheduled( self::LINK_META_HOOK, array( $post_id ) ) ) {
			wp_schedule_single_event( time() + 1, self::LINK_META_HOOK, array( $post_id ) );
		}
	}

	/**
	 * Signature that marks a link preview as resolved by this server for this URL.
	 *
	 * /link-preview returns it and the composer sends it back inside link_meta, so
	 * create() can tell the page's own words from text a client typed, with no
	 * stored state. Values are normalised the way member_post_data() stores them.
	 *
	 * @param string $url  Link URL.
	 * @param array  $meta Preview (title, description, thumbnail).
	 * @return string
	 */
	public static function preview_signature( string $url, array $meta ): string {
		return wp_hash(
			(string) wp_json_encode(
				array(
					esc_url_raw( $url ),
					sanitize_text_field( (string) ( $meta['title'] ?? '' ) ),
					sanitize_text_field( (string) ( $meta['description'] ?? '' ) ),
					esc_url_raw( (string) ( $meta['thumbnail'] ?? '' ) ),
				)
			),
			'nonce'
		);
	}

	/**
	 * Blank a link preview's title and description when they hit a banned word.
	 *
	 * The text comes from the linked page, so it meets only the site list and the
	 * post's Space list (never the safeguard filter chain: no strike, AI or paid
	 * check for words the member did not write), and a hit hides it rather than
	 * refusing the post. The keys stay as empty strings so the async scrape never runs
	 * again and puts the banned text back; the link and thumbnail are kept.
	 *
	 * @param array $meta     Link preview (title, description, thumbnail).
	 * @param int   $space_id Post Space, 0 for the site feed.
	 * @return array
	 */
	private static function without_banned_preview_text( array $meta, int $space_id ): array {
		$text = trim( (string) ( $meta['title'] ?? '' ) . "\n" . (string) ( $meta['description'] ?? '' ) );
		if ( '' === $text ) {
			return $meta;
		}

		if ( self::get_safeguard()->has_banned_word( $text, $space_id ) ) {
			$meta['title']       = '';
			$meta['description'] = '';
		}

		return $meta;
	}

	/**
	 * Resolve a queued link preview and store it on the post.
	 *
	 * Re-reads the row rather than trusting queued data: the post may have been
	 * deleted, edited, or had its preview removed between queueing and running.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public static function resolve_link_meta( int $post_id ): void {
		$post_id = absint( $post_id );
		if ( $post_id < 1 ) {
			return;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT space_id, link_url, link_meta FROM {$wpdb->prefix}bn_posts WHERE id = %d",
				$post_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		// Deleted while queued.
		if ( null === $row ) {
			return;
		}

		$url = (string) ( $row['link_url'] ?? '' );
		if ( '' === $url ) {
			return;
		}

		// Already resolved — by an edit, or by a duplicate job. Never overwrite:
		// update() lets an author REMOVE a preview, and re-scraping over that
		// would put back what they took off.
		$existing = (string) ( $row['link_meta'] ?? '' );
		if ( '' !== $existing && 'null' !== $existing && '[]' !== $existing ) {
			return;
		}

		$meta = self::without_banned_preview_text( self::fetch_og_meta( $url ), (int) $row['space_id'] );

		// The URL yielded nothing usable (unreachable, no OG tags, SSRF-rejected).
		// Leave link_meta empty so the card renders as a plain link instead of an
		// empty preview shell.
		if ( '' === $meta['title'] && '' === $meta['description'] && '' === $meta['thumbnail'] ) {
			return;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'bn_posts',
			array(
				'link_meta'  => wp_json_encode( $meta ),
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $post_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		self::flush_cache( $post_id );

		/**
		 * Fires after a queued link preview resolves and is stored on the post.
		 *
		 * The post was already visible without it, so anything that renders or
		 * caches a link card listens here to pick up the late arrival.
		 *
		 * @since 1.1.2
		 *
		 * @param int                                                     $post_id Post ID.
		 * @param array{title: string, description: string, thumbnail: string} $meta    Resolved preview.
		 */
		do_action( 'buddynext_post_link_meta_resolved', $post_id, $meta );
	}

	/**
	 * Fetch Open Graph metadata from a URL.
	 *
	 * Uses wp_remote_get with a 5s timeout. Extracts og:title, og:description,
	 * og:image from <meta> tags. Falls back to <title> tag.
	 *
	 * Runs OFF the member's request path — from resolve_link_meta() (queued) or
	 * the explicit /link-preview endpoint, where the member is waiting on a
	 * preview and nothing else. Never call it before saving a post: WP_Http
	 * forwards only 'timeout' to Requests, so the connect/DNS phase runs to
	 * Requests' own 10s default and a host that cannot resolve blocks past the
	 * 5s set here.
	 *
	 * The picture's size is recorded once beside its address (thumb_w, thumb_h), so a card can choose
	 * its layout without loading a third-party image to find out; see thumbnail_size().
	 *
	 * @param string $url URL to fetch.
	 * @return array{title: string, description: string, thumbnail: string, thumb_w?: int, thumb_h?: int}
	 */
	private static function fetch_og_meta( string $url ): array {
		$meta = self::scrape_og_meta( $url );
		if ( '' !== $meta['thumbnail'] && ! isset( $meta['thumb_w'] ) ) {
			$meta += self::thumbnail_size( $meta['thumbnail'] );
		}
		return $meta;
	}

	/**
	 * Width and height of a remote picture, from a byte-range read of its first 64 KB.
	 *
	 * One short request at fetch time, the only moment the remote host is asked; nothing is copied or
	 * stored but the two numbers, in the post's own link_meta. Same SSRF guard as the page fetch.
	 * Returns [] when the size cannot be read, so the card treats the picture as unmeasured.
	 *
	 * @param string $image Picture URL.
	 * @return array{thumb_w?: int, thumb_h?: int}
	 */
	private static function thumbnail_size( string $image ): array {
		if ( ! self::url_is_safe_for_fetch( $image ) ) {
			return array();
		}
		$response = wp_remote_get(
			$image,
			array(
				'timeout'             => 3,
				'redirection'         => 2,
				'limit_response_size' => 65536,
				'headers'             => array( 'Range' => 'bytes=0-65535' ),
			)
		);
		if ( is_wp_error( $response ) || ! in_array( (int) wp_remote_retrieve_response_code( $response ), array( 200, 206 ), true ) ) {
			return array();
		}
		$size = @getimagesizefromstring( (string) wp_remote_retrieve_body( $response ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a truncated or non-image body returns false.
		return is_array( $size ) && $size[0] > 0 && $size[1] > 0 ? array(
			'thumb_w' => (int) $size[0],
			'thumb_h' => (int) $size[1],
		) : array();
	}

	/**
	 * Read the page's Open Graph tags (see fetch_og_meta()).
	 *
	 * @param string $url URL to fetch.
	 * @return array{title: string, description: string, thumbnail: string, thumb_w?: int, thumb_h?: int}
	 */
	private static function scrape_og_meta( string $url ): array {
		$meta = array(
			'title'       => '',
			'description' => '',
			'thumbnail'   => '',
		);

		// Authoritative metadata for embeddable URLs (YouTube, Vimeo, …) comes from
		// the provider's oEmbed endpoint, not the page scrape. Many providers serve
		// a degraded document to server-side fetchers — YouTube, for instance,
		// returns a static <title> of "- YouTube" with no og:title — which would
		// otherwise be stored as the post's link title. Seed title/thumbnail from
		// oEmbed (registered providers only, so SSRF-safe); the OG scrape below
		// only fills what the provider did not supply.
		$oembed            = self::oembed_meta( $url );
		$meta['title']     = $oembed['title'];
		$meta['thumbnail'] = $oembed['thumbnail'];

		// SSRF guard. The URL is user-supplied (post content / link meta), so we must
		// not let it point the server at internal hosts. url_is_safe_for_fetch()
		// rejects non-http(s) schemes and any host resolving into a private or
		// reserved range, link-local 169.254.0.0/16 (cloud metadata) included.
		//
		// This comment used to add that wp_http_validate_url() does NOT block
		// 169.254 on its own. Measured on WP 7.1, it does - along with CGNAT,
		// TEST-NETs, multicast and reserved space - and core applies it to every
		// redirect hop. Our guard still has to be the one that decides, because we
		// support WP 6.9+ and core's list has grown over releases, but the old
		// sentence was wrong and someone would have relied on it.
		if ( ! self::url_is_safe_for_fetch( $url ) ) {
			return $meta;
		}

		// Every redirect hop is re-validated; see the method for why not
		// 'redirection' => 0.
		$response = self::fetch_following_validated_redirects( $url );

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return $meta;
		}

		$body = wp_remote_retrieve_body( $response );
		if ( '' === $body ) {
			return $meta;
		}

		// Parse with DOMDocument/DOMXPath so extraction is robust to attribute
		// order, quote style, self-closing slashes, and extra attributes — the
		// hand-rolled regex only matched two of the many valid orderings.
		$xpath = self::html_xpath( $body );
		if ( null === $xpath ) {
			return $meta;
		}

		// Only fall back to the scraped title when oEmbed gave us nothing — a good
		// provider title must not be clobbered by a degraded page <title>.
		if ( '' === $meta['title'] ) {
			$title = self::xpath_first( $xpath, '//meta[@property="og:title"]/@content' );
			if ( '' === $title ) {
				$node = $xpath->query( '//title' )->item( 0 );
				// textContent is a native PHP DOMNode property, not a plugin-owned variable.
				$title = $node ? $node->textContent : ''; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			}
			$meta['title'] = html_entity_decode( trim( $title ), ENT_QUOTES, 'UTF-8' ); // decode-ok: link preview text from the page; stored as text, printed with esc_html()/esc_attr().
		}

		$description = self::xpath_first( $xpath, '//meta[@property="og:description"]/@content' );
		if ( '' === $description ) {
			$description = self::xpath_first( $xpath, '//meta[@name="description"]/@content' );
		}
		$meta['description'] = html_entity_decode( trim( $description ), ENT_QUOTES, 'UTF-8' ); // decode-ok: link preview text from the page; stored as text, printed with esc_html()/esc_attr().

		if ( '' === $meta['thumbnail'] ) {
			$image             = self::xpath_first( $xpath, '//meta[@property="og:image"]/@content' );
			$meta['thumbnail'] = esc_url_raw( trim( $image ) );

			// The page's own declared size, when it gives one: no request needed.
			$bn_w = (int) self::xpath_first( $xpath, '//meta[@property="og:image:width"]/@content' );
			$bn_h = (int) self::xpath_first( $xpath, '//meta[@property="og:image:height"]/@content' );
			if ( '' !== $meta['thumbnail'] && $bn_w > 0 && $bn_h > 0 ) {
				$meta['thumb_w'] = $bn_w;
				$meta['thumb_h'] = $bn_h;
			}
		}

		return $meta;
	}

	/**
	 * Resolve title + thumbnail from a URL's registered oEmbed provider.
	 *
	 * Used by fetch_og_meta() to prefer authoritative provider metadata over a
	 * page scrape for embeddable links (YouTube, Vimeo, etc.). Honours only
	 * WordPress's registered providers (no discovery), so it never fetches an
	 * arbitrary user-supplied endpoint — SSRF-safe by construction.
	 *
	 * @param string $url Link URL.
	 * @return array{title: string, thumbnail: string} Empty strings when the URL
	 *               has no registered provider or the fetch fails.
	 */
	private static function oembed_meta( string $url ): array {
		$out = array(
			'title'     => '',
			'thumbnail' => '',
		);

		$url = trim( $url );
		if ( '' === $url || ! function_exists( '_wp_oembed_get_object' ) ) {
			return $out;
		}

		$oembed   = _wp_oembed_get_object();
		$provider = $oembed->get_provider( $url, array( 'discover' => false ) );
		if ( empty( $provider ) ) {
			return $out;
		}

		$data = $oembed->fetch( $provider, $url );
		if ( false === $data ) {
			return $out;
		}

		if ( ! empty( $data->title ) ) {
			$out['title'] = html_entity_decode( trim( (string) $data->title ), ENT_QUOTES, 'UTF-8' ); // decode-ok: link preview text from the page; stored as text, printed with esc_html()/esc_attr().
		}
		if ( ! empty( $data->thumbnail_url ) ) {
			$out['thumbnail'] = esc_url_raw( (string) $data->thumbnail_url );
		}

		return $out;
	}

	/**
	 * Resolve a hostname to its IP addresses through the SYSTEM resolver.
	 *
	 * Deliberately NOT dns_get_record(). That function takes no timeout argument
	 * — there is no value you can pass to bound it — and under PHP-FPM it blocked
	 * for 60 SECONDS per call, while the same lookup through the system resolver
	 * returned in 0.00s. WP-CLI does not reproduce it (0.02s there), which is why
	 * every command-line measurement of this path looked healthy while the
	 * browser hung: og_meta() timed at 0.3-0.6s on the CLI and ~60s under FPM.
	 * Anything calling it inherits the resolver's entire retry ladder and nothing
	 * downstream can defend against that. It is what made GET /link-preview hang
	 * (so no preview card ever rendered in the composer) and, before create() was
	 * made async, what left a member sitting on "Posting…".
	 *
	 * It also queries DNS directly and ignores /etc/hosts, so a hosts-file alias,
	 * a container alias, or split-horizon DNS is unresolvable to it while being
	 * instant for every other part of the stack — staging behind internal DNS,
	 * not only local dev.
	 *
	 * getaddrinfo(), via socket_addrinfo_lookup(), IS the system resolver and
	 * covers both address families. gethostbynamel() is the fallback where
	 * ext-sockets is absent; it is IPv4-only, so an IPv6-only host resolves to
	 * nothing and the caller fails CLOSED — the correct direction for an SSRF
	 * guard, which is why the guard itself is unchanged.
	 *
	 * @param string $host Hostname to resolve.
	 * @return string[] Resolved IP addresses; empty when the host does not resolve.
	 */
	private static function resolve_host( string $host ): array {
		$ips = array();

		if ( function_exists( 'socket_addrinfo_lookup' ) && function_exists( 'socket_addrinfo_explain' ) ) {
			// Both lookups return FALSE (not an empty array) for a host that does
			// not resolve — and `(array) false` is `array( false )`, not `array()`.
			// Casting straight into a foreach therefore yields one iteration with
			// a boolean, and socket_addrinfo_explain( false ) throws a TypeError
			// that `@` cannot suppress: a member pasting http://[::1]/ fataled the
			// request. Hence the explicit is_array()/instanceof guards.
			$addrs = @socket_addrinfo_lookup( $host ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( is_array( $addrs ) ) {
				foreach ( $addrs as $addr ) {
					$info = @socket_addrinfo_explain( $addr ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					$ip   = $info['ai_addr']['sin_addr'] ?? ( $info['ai_addr']['sin6_addr'] ?? '' );
					if ( '' !== $ip ) {
						$ips[] = (string) $ip;
					}
				}
			}
		}

		if ( empty( $ips ) ) {
			// Suppressed for the same reason as above; is_array() for the same
			// `(array) false` hazard.
			$v4 = @gethostbynamel( $host ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( is_array( $v4 ) ) {
				foreach ( $v4 as $ip ) {
					$ips[] = (string) $ip;
				}
			}
		}

		return array_values( array_unique( array_filter( $ips ) ) );
	}

	/**
	 * Fetch a URL, re-checking OUR SSRF guard on every redirect hop.
	 *
	 * `wp_remote_get()` follows up to five redirects by itself, and the guard at the
	 * call site only ever saw the FIRST url. A page on a perfectly ordinary host
	 * could answer `302 Location: http://169.254.169.254/latest/meta-data/` and the
	 * server would follow it - reachable by any logged-in member through the
	 * link-preview route.
	 *
	 * WordPress does mitigate this already: `WP_Http::handle_redirects()` runs
	 * `wp_http_validate_url()` on every hop, and on WP 7.1 that rejects the same
	 * ranges we do. But we support 6.9+, core's list has grown over releases, and
	 * that branch covers IPv4 only - so the plugin should not depend on which core
	 * happens to be underneath it.
	 *
	 * `'redirection' => 0` alone would have been the cheap fix and a bad one: it
	 * breaks previews for every URL that redirects, which is most of them
	 * (http->https, trailing slash, link shorteners, campaign redirects). The hops
	 * are followed here instead, each validated before it is requested.
	 *
	 * @since 1.1.6
	 *
	 * @param string $url Already-validated starting URL.
	 * @return array<string,mixed>|\WP_Error Response, or WP_Error when a hop is refused.
	 */
	private static function fetch_following_validated_redirects( string $url ) {
		$args = array(
			'timeout'             => 5,
			'user-agent'          => 'BuddyNext/1.0 (Link Preview)',
			'reject_unsafe_urls'  => true,
			'limit_response_size' => 2 * MB_IN_BYTES,
			// Followed here instead, one validated hop at a time.
			'redirection'         => 0,
		);

		/**
		 * How many redirects a link preview may follow.
		 *
		 * Matches the WordPress default. Set to zero on a site that would rather
		 * follow none at all.
		 *
		 * @since 1.1.6
		 *
		 * @param int    $hops Maximum redirects.
		 * @param string $url  Starting URL.
		 */
		$max_hops = (int) apply_filters( 'buddynext_link_preview_max_redirects', 5, $url );

		for ( $hop = 0; $hop <= $max_hops; $hop++ ) {
			$response = wp_remote_get( $url, $args );

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );

			if ( ! in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ) {
				return $response;
			}

			$location = trim( (string) wp_remote_retrieve_header( $response, 'location' ) );

			if ( '' === $location ) {
				return $response;
			}

			// A Location may be relative; resolve it against the URL just requested.
			$next = \WP_Http::make_absolute_url( $location, $url );

			if ( ! self::url_is_safe_for_fetch( $next ) ) {
				return new \WP_Error(
					'unsafe_redirect',
					__( 'The link redirected somewhere we will not follow.', 'buddynext' )
				);
			}

			$url = $next;
		}

		return new \WP_Error( 'too_many_redirects', __( 'The link redirected too many times.', 'buddynext' ) );
	}

	/**
	 * Decide whether a user-supplied URL is safe for the server to fetch.
	 *
	 * Blocks SSRF by requiring an http/https scheme and resolving the host to
	 * its IP(s), rejecting any that fall in a private (RFC1918) or reserved
	 * range. FILTER_FLAG_NO_RES_RANGE covers loopback (127/8, ::1), link-local
	 * (169.254/16 — cloud metadata), and other reserved blocks; NO_PRIV_RANGE
	 * covers 10/8, 172.16/12, 192.168/16 and fc00::/7. Unresolvable hosts are
	 * rejected too. (TOCTOU/DNS-rebinding is mitigated further by passing
	 * reject_unsafe_urls to wp_remote_get.)
	 *
	 * The guard is unchanged; only the resolution call behind it moved — see
	 * resolve_host() for why dns_get_record() could not stay.
	 *
	 * @param string $url URL to validate.
	 * @return bool True when the URL is a public http(s) destination.
	 */
	private static function url_is_safe_for_fetch( string $url ): bool {
		$parts = wp_parse_url( $url );
		if ( empty( $parts['scheme'] ) || ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) ) {
			return false;
		}
		if ( empty( $parts['host'] ) ) {
			return false;
		}

		$host = $parts['host'];
		$ips  = array();

		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			$ips[] = $host;
		} else {
			$ips = self::resolve_host( $host );
		}

		if ( empty( $ips ) ) {
			return false;
		}

		foreach ( $ips as $ip ) {
			if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Build a DOMXPath over an HTML body, suppressing libxml parse warnings.
	 *
	 * @param string $body Raw HTML.
	 * @return \DOMXPath|null Null when DOM is unavailable or the body won't parse.
	 */
	private static function html_xpath( string $body ): ?\DOMXPath {
		if ( ! class_exists( '\DOMDocument' ) ) {
			return null;
		}
		$dom  = new \DOMDocument();
		$prev = libxml_use_internal_errors( true );
		// The XML encoding hint forces UTF-8 so multibyte content is not mangled.
		$loaded = $dom->loadHTML( '<?xml encoding="UTF-8">' . $body, LIBXML_NOERROR | LIBXML_NOWARNING );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );

		return $loaded ? new \DOMXPath( $dom ) : null;
	}

	/**
	 * Return the value of the first node matching an XPath query, or ''.
	 *
	 * @param \DOMXPath $xpath Document XPath.
	 * @param string    $query XPath expression.
	 * @return string
	 */
	private static function xpath_first( \DOMXPath $xpath, string $query ): string {
		$nodes = $xpath->query( $query );
		if ( false === $nodes || 0 === $nodes->length ) {
			return '';
		}
		return (string) $nodes->item( 0 )->nodeValue;
	}
}
