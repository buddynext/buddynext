<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Demo data seeder + one-click cleanup.
 *
 * WHY THIS EXISTS
 * ───────────────
 * A fresh BuddyNext install is empty, so every surface (directory, spaces,
 * feed, profiles) reads as broken on first run. This service populates a
 * realistic community — members with profile-field values + bundled avatars
 * and covers, spaces of every type with memberships, posts carrying hashtags,
 * comments, reactions, follows and connections — so the product can be
 * evaluated end-to-end with zero manual setup, fully offline.
 *
 * SINGLE ENGINE
 * ─────────────
 * The CLI command (`wp buddynext demo …`) and the admin button both call this
 * one service — there is no second code path to drift. Everything created is
 * recorded in the `bn_demo_manifest` option; cleanup replays that manifest in
 * reverse and deletes exactly what was seeded (and nothing else). Demo users
 * also carry a `bn_demo` usermeta flag as a belt-and-braces safety net.
 *
 * OFFLINE IMAGES
 * ──────────────
 * Avatars, covers and photos are public-domain (CC0) pictures bundled in
 * assets/demo/ — no network fetch, no Gravatar, no third-party placeholder
 * service. Each is stored through ImageStorageService (per-owner WebP folders),
 * exactly like a real upload, so the demo exercises the production image path.
 *
 * @package BuddyNext\Demo
 */

declare( strict_types=1 );

namespace BuddyNext\Demo;

use BuddyNext\Comments\CommentService;
use BuddyNext\Feed\BookmarkService;
use BuddyNext\Feed\PollService;
use BuddyNext\Feed\PostService;
use BuddyNext\Feed\ShareService;
use BuddyNext\Hashtags\HashtagListener;
use BuddyNext\Hashtags\HashtagService;
use BuddyNext\Media\Galleries;
use BuddyNext\Media\MediaClient;
use BuddyNext\Media\ImageStorageService;
use BuddyNext\Profile\ProfileService;
use BuddyNext\Reactions\ReactionService;
use BuddyNext\SocialGraph\ConnectionService;
use BuddyNext\SocialGraph\FollowService;
use BuddyNext\Spaces\SpaceCategoryService;
use BuddyNext\Spaces\SpaceMemberService;
use BuddyNext\Spaces\SpaceService;

/**
 * Seeds and removes a realistic demo community.
 */
class DemoDataService {

	/**
	 * Option key holding the manifest of everything this service created.
	 */
	private const MANIFEST_OPTION = 'bn_demo_manifest';

	/**
	 * Usermeta flag marking a demo-seeded user (cleanup safety net).
	 */
	private const USER_FLAG = 'bn_demo';

	/**
	 * How many recent posts each member bookmarks.
	 */
	private const BOOKMARKS_PER_MEMBER = 3;

	/**
	 * The reactions the demo spreads over the posts.
	 */
	private const REACTIONS = array( 'like', 'love', 'haha', 'wow', 'sad', 'angry' );

	/**
	 * The parts of the demo, in the order they are built. Each is a build_*() method.
	 */
	private const STEPS = array( 'members', 'spaces', 'posts', 'albums', 'conversations', 'people', 'extras' );

	/**
	 * Seconds of work in one call when the caller asks for single steps.
	 */
	private const STEP_SECONDS = 15;

	/**
	 * Queued jobs that reach a person or another site; none is queued for demo content.
	 */
	private const MUTED_JOBS = array(
		'buddynext_send_notification_email',
		'buddynext_async_space_post_fanout',
		'buddynext_async_space_post_emails',
		'buddynext_async_announcement_fanout',
		'buddynext_webhook_deliver',
		'buddynext_webhook_deliver_one',
		'buddynextpro_push_send',
		'mvs_deliver_webhook',
		PostService::LINK_META_HOOK,
	);

	/**
	 * What was made so far: the ids per kind for cleanup, the plan, `done` (row key =>
	 * id, so a repeated step never makes a row twice) and `next_step`.
	 *
	 * @var array<string,mixed>
	 */
	private array $manifest = array();

	/**
	 * Progress callback.
	 *
	 * @var callable
	 */
	private $say;

	/**
	 * When a single step has to end, or 0 for no limit.
	 *
	 * @var int
	 */
	private int $deadline = 0;

	/**
	 * The demo rows, worded by a content pack if one is there.
	 *
	 * @param array<string,string> $profile business, audience, tone and language.
	 * @return array<string,array<int,mixed>>
	 */
	public static function content( array $profile = array() ): array {
		$own = require BUDDYNEXT_DIR . 'content/demo/community.php';
		/**
		 * The demo content of a Wbcom product. A content pack returns the same rows worded
		 * for another business or language; the shape is in content/demo/community.php.
		 *
		 * @since 1.3.5
		 * @param array  $own     The rows.
		 * @param string $product Product slug, here 'buddynext'.
		 * @param array  $profile business, audience, tone and language.
		 */
		$worded  = apply_filters( 'wbcom_demo_content', $own, 'buddynext', $profile ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- One filter for the content packs of every Wbcom product.
		$content = is_array( $worded ) ? $worded : $own;
		$filled  = array(
			'members'       => array( 'login' => '', 'name' => '', 'headline' => '', 'pronouns' => '', 'location' => '', 'job' => '', 'note' => '', 'topics' => array(), 'profile' => array() ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- The shape of one row.
			'spaces'        => array( 'name' => '', 'slug' => '', 'members' => 0, 'type' => 'open', 'desc' => '', 'category' => '', 'parent' => '', 'image' => '' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- The shape of one row.
			'posts'         => array( 'type' => 'text', 'author' => 0, 'space' => '', 'content' => '', 'url' => '', 'link_meta' => array(), 'image' => '', 'options' => array(), 'of' => 0, 'pinned' => false, 'report' => array() ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- The shape of one row.
			'albums'        => array( 'space' => '', 'author' => 0, 'title' => '', 'description' => '', 'images' => array() ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- The shape of one row.
			'conversations' => array( 'a' => 0, 'b' => 1, 'with' => array(), 'title' => '', 'messages' => array() ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- The shape of one row.
		);
		foreach ( $filled as $kind => $row_shape ) {
			$rows             = array_filter( (array) ( $content[ $kind ] ?? $own[ $kind ] ), 'is_array' );
			$content[ $kind ] = array_values( array_map( static fn( array $row ): array => $row + $row_shape, $rows ) );
		}
		// Replies answer the comments they were written for, so a pack that words only the comments gets none.
		$worded              = ( $content['comments'] ?? array() ) !== $own['comments'] && ( $content['replies'] ?? array() ) === $own['replies'];
		$content['replies']  = $worded ? array() : array_filter( (array) ( $content['replies'] ?? array() ), 'is_string' );
		$content['comments'] = array_values( array_filter( (array) ( $content['comments'] ?? array() ), 'is_string' ) );

		// Photos, albums and messages run on WPMediaVerse.
		if ( null === MediaClient::upload() ) {
			$content['posts']  = array_filter( $content['posts'], static fn( array $row ): bool => 'photo' !== $row['type'] ); // Keeps the places `of` points at.
			$content['albums'] = array();
		}
		if ( null === MediaClient::messaging() ) {
			$content['conversations'] = array();
		}
		return $content;
	}

	/**
	 * Whether demo content is there, all of it or a part.
	 */
	public function is_seeded(): bool {
		$manifest = $this->record();
		return ! empty( $manifest['users'] ) || ! empty( $manifest['spaces'] ) || ! empty( $manifest['posts'] ) || null !== $this->next_step();
	}

	/**
	 * What was made, for the demo state.
	 *
	 * @return array<string,mixed>
	 */
	public function record(): array {
		$manifest = get_option( self::MANIFEST_OPTION, array() );
		return is_array( $manifest ) ? $manifest : array();
	}

	/**
	 * The step that comes next, or null when nothing is left to do.
	 */
	public function next_step(): ?string {
		$next = $this->record()['next_step'] ?? null;
		return is_string( $next ) ? $next : null;
	}

	/**
	 * A short summary of what is installed, for the admin UI.
	 *
	 * @return array<string,int>
	 */
	public function summary(): array {
		$m = $this->record();
		return array(
			'users'  => count( $m['users'] ?? array() ),
			'spaces' => count( $m['spaces'] ?? array() ),
			'posts'  => count( $m['posts'] ?? array() ),
			'fields' => count( $m['fields'] ?? array() ),
			'groups' => count( $m['groups'] ?? array() ),
		);
	}

	/**
	 * Short-circuit wp_mail() when every recipient is a demo address.
	 *
	 * Demo members, ours and those other plugins add, use the reserved `.invalid`
	 * and `example.test` domains, which can never be delivered, so a welcome mail, digest or notice to them is only noise (and a
	 * bounce on a real mail setup). Registered for the whole request lifetime,
	 * because queued mail to demo members runs long after the seeder returns.
	 *
	 * @param bool|null           $short_circuit Filter value.
	 * @param array<string,mixed> $atts          wp_mail() arguments.
	 * @return bool|null True to skip sending, otherwise the incoming value.
	 */
	public static function skip_demo_mail( $short_circuit, $atts ) {
		$to = array_filter( array_map( 'trim', is_array( $atts['to'] ?? null ) ? $atts['to'] : explode( ',', (string) ( $atts['to'] ?? '' ) ) ) );
		if ( empty( $to ) ) {
			return $short_circuit;
		}
		foreach ( $to as $addr ) {
			if ( ! preg_match( '/(\.invalid|@example\.test)$/i', rtrim( (string) $addr, '> ' ) ) ) {
				return $short_circuit;
			}
		}
		return true;
	}

	/**
	 * Build the demo community. A finished demo is left alone; an unfinished one goes on
	 * where it stopped.
	 *
	 * @param callable|null       $log     Optional progress callback( string $message ).
	 * @param array<string,mixed> $options kinds (kind => how many), people (user ids who take
	 *                                     part instead of demo members), start (UTC time of the
	 *                                     oldest post), profile, single_step (do one step, then
	 *                                     return), greet_owner (default true: some members follow
	 *                                     the site owner and ask to connect).
	 * @return array<string,int> Summary counts.
	 */
	public function seed( ?callable $log = null, array $options = array() ): array {
		$this->say      = $log ?? static function (): void {};
		$this->manifest = $this->record();
		$single         = ! empty( $options['single_step'] );

		if ( $this->is_seeded() && null === $this->next_step() ) {
			( $this->say )( 'Demo data already installed. Run cleanup first.' );
			return $this->summary();
		}

		if ( ! $this->is_seeded() ) {
			$people         = array_map( 'intval', (array) ( $options['people'] ?? array() ) );
			$this->manifest = array(
				'created_at' => time(),
				'build'      => BUDDYNEXT_VERSION . '-' . gmdate( 'YmdHis' ),
				'next_step'  => self::STEPS[0],
				'plan'       => array(
					'kinds'       => array_map( 'intval', (array) ( $options['kinds'] ?? array() ) ),
					'start'       => (int) ( $options['start'] ?? time() - 90 * DAY_IN_SECONDS ),
					'profile'     => (array) ( $options['profile'] ?? array() ),
					'greet_owner' => (bool) ( $options['greet_owner'] ?? true ),
				),
				'cast'       => $people,
				'done'       => array(),
				'groups'     => array(),
				'fields'     => array(),
				'users'      => array(),
				'spaces'     => array(),
				'posts'      => array(),
				'media'      => array(),
			);
			$this->save();
		}

		$this->deadline = $single ? time() + self::STEP_SECONDS : 0;
		$content        = self::content( (array) $this->manifest['plan']['profile'] );
		$unmute         = $this->mute();
		try {
			do {
				$step = (string) $this->manifest['next_step'];
				( $this->say )( sprintf( 'Building %s…', $step ) );
				if ( ! $this->{'build_' . $step}( $content ) ) {
					break; // Out of time: the same step goes on in the next call.
				}
				$at                          = (int) array_search( $step, self::STEPS, true );
				$this->manifest['next_step'] = self::STEPS[ $at + 1 ] ?? null;
				$this->save();
			} while ( ! $single && null !== $this->manifest['next_step'] );
		} finally {
			$unmute();
		}

		// Photo posts, albums and messages run on WPMediaVerse. Without it the owner would
		// conclude that BuddyNext does not do those things, so say why they are missing.
		if ( null === $this->manifest['next_step'] && null === MediaClient::upload() ) {
			( $this->say )( 'Skipped photo posts, space albums and direct messages: WPMediaVerse is not active.' );
			( $this->say )( 'Install and activate it, then run cleanup and seed again for the full demo.' );
		}

		return $this->summary();
	}

	/**
	 * Keep the seeding to the site: no email, webhook, push or link preview fetch, and no
	 * notice to a real account. Rate limits, made for live members, do not count either.
	 *
	 * @return callable Undo.
	 */
	private function mute(): callable {
		$filters = array(
			// true, as skip_demo_mail() answers: false reads as a failed send and warns the owner that email is broken.
			array( 'pre_wp_mail', '__return_true', 1 ),
			array( 'buddynext_rate_limit_exempt', '__return_true', 1 ),
			array( 'option_buddynext_comment_rate_limit', '__return_zero', 1 ),
			array( 'default_option_buddynext_comment_rate_limit', '__return_zero', 1 ),
			array( 'option_buddynext_report_rate_limit', '__return_zero', 1 ),
			array( 'default_option_buddynext_report_rate_limit', '__return_zero', 1 ),
			array( 'pre_as_enqueue_async_action', static fn( $pre, $hook ) => in_array( $hook, self::MUTED_JOBS, true ) ? 0 : $pre, 2 ),
			array( 'pre_as_schedule_single_action', static fn( $pre, $when, $hook ) => in_array( $hook, self::MUTED_JOBS, true ) ? 0 : $pre, 3 ),
			array( 'pre_schedule_event', static fn( $pre, $event ) => in_array( $event->hook ?? '', self::MUTED_JOBS, true ) ? false : $pre, 2 ),
			array( 'buddynext_notification_should_send', fn( $send, $data ) => $send && $this->may_notify( (int) ( $data['recipient_id'] ?? 0 ) ), 2 ),
		);
		foreach ( $filters as list( $hook, $callback, $args ) ) {
			add_filter( $hook, $callback, PHP_INT_MAX, $args );
		}
		return static function () use ( $filters ): void {
			foreach ( $filters as list( $hook, $callback ) ) {
				remove_filter( $hook, $callback, PHP_INT_MAX );
			}
		};
	}

	/**
	 * Demo members get notices; so does the owner who asked to be greeted.
	 *
	 * @param int $user_id Recipient.
	 */
	private function may_notify( int $user_id ): bool {
		return in_array( $user_id, (array) ( $this->manifest['users'] ?? array() ), true )
			|| ( ! empty( $this->manifest['plan']['greet_owner'] ) && $user_id === $this->resolve_owner_id() );
	}

	/**
	 * Keep the record on the site, so an interrupted build can go on and be removed.
	 */
	private function save(): void {
		update_option( self::MANIFEST_OPTION, $this->manifest, false );
	}

	/**
	 * Record a row the moment it exists.
	 *
	 * @param string $key    The row, such as space:book-club.
	 * @param int    $id     Its id.
	 * @param string $bucket The list cleanup removes it from.
	 * @param mixed  $entry  What cleanup needs; the id by default.
	 */
	private function made( string $key, int $id, string $bucket, $entry = null ): void {
		$this->manifest['done'][ $key ] = $id;
		$this->manifest[ $bucket ][]    = $entry ?? $id;
		$this->save();
	}

	/**
	 * The id of a row that was made before, or 0.
	 *
	 * @param string $key The row.
	 */
	private function done( string $key ): int {
		return (int) ( $this->manifest['done'][ $key ] ?? 0 );
	}

	/**
	 * Whether a single step has used its time.
	 */
	private function out_of_time(): bool {
		return $this->deadline > 0 && time() >= $this->deadline;
	}

	/**
	 * As many rows of a kind as were asked for.
	 *
	 * @param string           $kind Kind.
	 * @param array<int,mixed> $rows All rows.
	 * @return array<int,mixed>
	 */
	private function wanted( string $kind, array $rows ): array {
		return array_slice( $rows, 0, $this->manifest['plan']['kinds'][ $kind ] ?? count( $rows ), true );
	}

	/**
	 * A moment in the demo's life, so what it makes does not all read "just now".
	 *
	 * @param float $share 0 = the start date, 1 = now.
	 * @return string UTC datetime.
	 */
	private function at( float $share ): string {
		$start = (int) $this->manifest['plan']['start'];
		return gmdate( 'Y-m-d H:i:s', (int) ( $start + $share * max( 0, (int) $this->manifest['created_at'] - $start ) ) );
	}

	/**
	 * Members with a face, a cover and a filled-in profile.
	 *
	 * The people the caller sent take the first places in the cast and keep their own
	 * profile. They stand in for demo members unless a number of members was asked for.
	 *
	 * @param array<string,array<int,mixed>> $content Demo rows.
	 */
	private function build_members( array $content ): bool {
		$people  = count( array_diff( $this->manifest['cast'], $this->manifest['users'] ) );
		$default = max( 0, count( $content['members'] ) - $people );
		$want    = $this->manifest['plan']['kinds']['members'] ?? $default;

		$storage  = new ImageStorageService();
		$profiles = new ProfileService();
		$types    = buddynext_service( 'member_types' );
		foreach ( array_slice( $content['members'], 0, $want ) as $i => $member ) {
			$key = 'member:' . $member['login'];
			if ( $this->done( $key ) > 0 ) {
				continue;
			}
			if ( $this->out_of_time() ) {
				return false;
			}
			$user_id = '' === $member['login'] ? 0 : $this->create_member( $member );
			if ( $user_id <= 0 ) {
				continue;
			}
			$this->manifest['cast'][] = $user_id;
			$this->made( $key, $user_id, 'users' );

			// The WordPress account is as old as the oldest post.
			wp_update_user(
				array(
					'ID'              => $user_id,
					'user_registered' => gmdate( 'Y-m-d H:i:s', $this->manifest['plan']['start'] ),
				)
			);
			$this->store_bundled( $storage, 'avatar', 'user', $user_id, 'avatars/' . $this->portrait( $member['login'], $i ) );
			$this->store_bundled( $storage, 'cover', 'user', $user_id, sprintf( 'covers/cover-%02d.webp', ( $i % 8 ) + 1 ) );

			// Two sentences that complement the headline above them instead of repeating it:
			// what they do, then who they are.
			$bio = trim(
				( '' !== $member['job'] && '' !== $member['location'] ? $member['job'] . ' based in ' . $member['location'] . '. ' : '' )
				. ( '' !== $member['note'] ? 'Into ' . lcfirst( $member['note'] ) . '.' : '' )
			);
			$profiles->save_profile(
				$user_id,
				array(
					'headline' => $member['headline'],
					'bio'      => $bio,
					'location' => $member['location'],
					'pronouns' => $member['pronouns'],
				) + (array) $member['profile']
			);

			// A type the site does not have (the owner removed it) is left out.
			$type = $types->get_by_slug( (string) ( $member['type'] ?? '' ) );
			if ( null !== $type ) {
				$types->assign_type( $user_id, (int) $type['id'] );
			}
		}
		return true;
	}

	/**
	 * The member's own portrait, or one of the bundled faces for a member a content pack added.
	 *
	 * @param string $login Login in the demo rows.
	 * @param int    $i     Place in the cast.
	 */
	private function portrait( string $login, int $i ): string {
		$own = str_replace( '_', '-', sanitize_key( $login ) ) . '.webp';
		if ( is_readable( BUDDYNEXT_DIR . 'assets/demo/avatars/' . $own ) ) {
			return $own;
		}
		$faces = array_map( 'basename', (array) glob( BUDDYNEXT_DIR . 'assets/demo/avatars/*.webp' ) );
		return $faces ? $faces[ $i % count( $faces ) ] : $own;
	}

	/**
	 * Spaces of every type with their categories, covers and members, and the interests
	 * of the demo members, which are space categories.
	 *
	 * @param array<string,array<int,mixed>> $content Demo rows.
	 */
	private function build_spaces( array $content ): bool {
		$cast = $this->manifest['cast'];
		$rows = $this->wanted( 'spaces', $content['spaces'] );
		if ( empty( $cast ) || empty( $rows ) ) {
			return true;
		}

		// A category the site lacks is made, so no demo space is without one.
		$categories = new SpaceCategoryService();
		$cat_ids    = array_map( 'intval', array_column( $categories->get_all(), 'id', 'slug' ) );
		foreach ( array_unique( array_filter( array_column( $rows, 'category' ) ) ) as $slug ) {
			if ( isset( $cat_ids[ $slug ] ) ) {
				continue;
			}
			$cat_id = $categories->create(
				array(
					'name' => ucwords( str_replace( '-', ' ', $slug ) ),
					'slug' => $slug,
				)
			);
			if ( ! is_wp_error( $cat_id ) ) {
				$cat_ids[ $slug ] = (int) $cat_id;
				$this->made( 'category:' . $slug, (int) $cat_id, 'space_categories' );
			}
		}

		$profiles = new ProfileService();
		foreach ( $content['members'] as $member ) {
			$user_id   = $this->done( 'member:' . $member['login'] );
			$interests = array_values( array_intersect_key( $cat_ids, array_flip( (array) $member['topics'] ) ) );
			if ( $user_id > 0 && array() !== $interests ) {
				$profiles->save_profile( $user_id, array( 'interests' => $interests ) );
			}
		}

		$storage = new ImageStorageService();
		$spaces  = new SpaceService();
		$members = new SpaceMemberService();
		foreach ( $rows as $i => $space ) {
			$parent = '' === $space['parent'] ? 0 : $this->done( 'space:' . $space['parent'] );
			if ( $this->done( 'space:' . $space['slug'] ) > 0 || ( '' !== $space['parent'] && 0 === $parent ) ) {
				continue;
			}
			if ( $this->out_of_time() ) {
				return false;
			}
			$owner_id = $cast[ $i % count( $cast ) ];
			$space_id = $spaces->create(
				$owner_id,
				array(
					'name'        => $space['name'],
					'slug'        => $space['slug'],
					'type'        => $space['type'],
					'description' => $space['desc'],
					'category_id' => $cat_ids[ $space['category'] ] ?? 0,
					'created_at'  => $this->at( 0 ),
				) + ( $parent > 0 ? array( 'parent_id' => $parent ) : array() )
			);
			if ( is_wp_error( $space_id ) ) {
				( $this->say )( sprintf( 'Space %s was left out: %s', $space['name'], $space_id->get_error_message() ) );
				continue;
			}
			$this->made( 'space:' . $space['slug'], $space_id, 'spaces' );

			$image = '' !== $space['image'] ? (string) $space['image'] : sprintf( 'covers/cover-%02d.webp', ( ( $i + 3 ) % 8 ) + 1 );
			$this->store_bundled( $storage, 'avatar', 'space', $space_id, $image );
			$this->store_bundled( $storage, 'cover', 'space', $space_id, $image );
			$spaces->update(
				$space_id,
				$owner_id,
				array(
					'avatar_url'      => $storage->variation_url( 'avatar', 'space', $space_id, 'full' ),
					'cover_image_url' => $storage->variation_url( 'cover', 'space', $space_id, 'full' ),
				)
			);

			// The cast is rotated, so spaces differ in who joined as well as in how many.
			if ( 'secret' !== $space['type'] ) {
				$others = array_diff( array_merge( array_slice( $cast, $i % count( $cast ) ), array_slice( $cast, 0, $i % count( $cast ) ) ), array( $owner_id ) );
				// Everyone is in before the first post; the first to join helps to run the busier spaces.
				$joining = array_slice( $others, 0, (int) $space['members'] );
				foreach ( $joining as $n => $member_id ) {
					$members->join( $space_id, $member_id, $this->at( 0.001 * ( $n + 1 ) ) );
				}
				if ( count( $joining ) >= 5 ) {
					$members->change_role( $space_id, $joining[0], 'moderator', $owner_id );
				}
				// Someone is waiting to be let in, so the requests list of a private space is not empty.
				$waiting = array_slice( $others, count( $joining ), 1 );
				if ( 'private' === $space['type'] && array() !== $waiting ) {
					$members->request_join( $space_id, $waiting[0] );
				}
			}
		}
		return true;
	}

	/**
	 * Posts of every kind with comments, reactions and votes, from the start date to today.
	 *
	 * @param array<string,array<int,mixed>> $content Demo rows, newest post first.
	 */
	private function build_posts( array $content ): bool {
		$cast = $this->manifest['cast'];
		if ( empty( $cast ) ) {
			return true;
		}
		$rows    = $this->wanted( 'posts', $content['posts'] );
		$dated   = max( 1, count( array_filter( $rows, static fn( array $row ): bool => 'share' !== $row['type'] ) ) );
		$now     = (int) $this->manifest['created_at'];
		$span    = max( HOUR_IN_SECONDS, $now - (int) $this->manifest['plan']['start'] );
		$place   = array_flip( array_keys( $rows ) );
		$age_of  = static fn( int $i ): int => (int) ( $span * min( 1, ( ( $place[ $i ] + 0.5 ) / $dated ) ** 1.6 ) ); // More of it lately than long ago.
		$posts   = new PostService();
		$shares  = new ShareService();
		$members = new SpaceMemberService();
		$handles = array();
		foreach ( $content['members'] as $member ) {
			$user = get_userdata( $this->done( 'member:' . $member['login'] ) );
			// Without that member the text keeps the name and loses the @, so no stranger is mentioned.
			$handles[ '@' . $member['login'] ] = $user ? '@' . $user->user_nicename : $member['name'];
		}
		$tags = buddynext_feature_enabled( 'hashtags' ) ? new HashtagListener( new HashtagService() ) : null;

		foreach ( $rows as $i => $row ) {
			if ( $this->done( 'post:' . $i ) > 0 ) {
				continue;
			}
			if ( $this->out_of_time() ) {
				return false;
			}
			$author_id = $cast[ (int) $row['author'] % count( $cast ) ];
			if ( 'share' === $row['type'] ) {
				$shared  = $this->done( 'post:' . (int) $row['of'] );
				$post_id = $shared > 0 ? $shares->share( $author_id, $shared, (string) $row['content'], gmdate( 'Y-m-d H:i:s', $now - intdiv( $age_of( (int) $row['of'] ), 2 ) ) ) : 0;
			} else {
				$space_id = '' === $row['space'] ? 0 : $this->done( 'space:' . $row['space'] );
				$data     = array(
					// Without its space a post is for everyone, and nobody in the cast may announce to the whole site.
					'type'       => 'announcement' === $row['type'] && $space_id <= 0 ? 'text' : $row['type'],
					'content'    => strtr( $row['content'], $handles ),
					'created_at' => gmdate( 'Y-m-d H:i:s', $now - $age_of( $i ) ),
				);
				if ( $space_id > 0 ) {
					$data += array(
						'space_id' => $space_id,
						'privacy'  => 'space_members',
					);
					// Only the owner or a moderator may announce in a space.
					if ( 'announcement' === $row['type'] || ! $members->is_member( $space_id, $author_id ) ) {
						$author_id = (int) ( ( new SpaceService() )->get( $space_id )['owner_id'] ?? $author_id );
					}
				}
				if ( 'link' === $row['type'] ) {
					// Signed like a resolved preview, so nothing is fetched for it.
					$data['link_url']  = $row['url'];
					$data['link_meta'] = $row['link_meta'] + array( 'sig' => PostService::preview_signature( $row['url'], $row['link_meta'] ) );
				} elseif ( 'poll' === $row['type'] ) {
					$data['options'] = $row['options'];
				} elseif ( 'photo' === $row['type'] ) {
					$media_id = $this->upload_bundled_media( (string) $row['image'], $author_id, $space_id, $data['created_at'] );
					if ( $media_id <= 0 ) {
						continue;
					}
					$this->made( 'photo:' . $i, $media_id, 'media' );
					$data['media_ids'] = array( $media_id );
				}
				$post_id = $posts->create( $author_id, $data );
			}
			if ( is_wp_error( $post_id ) || (int) $post_id <= 0 ) {
				if ( is_wp_error( $post_id ) ) {
					( $this->say )( sprintf( 'Post %d was left out: %s', $i + 1, $post_id->get_error_message() ) );
				}
				continue;
			}
			$this->made(
				'post:' . $i,
				(int) $post_id,
				'posts',
				array(
					'id'     => (int) $post_id,
					'author' => $author_id,
				)
			);
			$this->engage_post( (int) $post_id, $i, $cast, $content['comments'], $content['replies'] );
			if ( $row['pinned'] ) {
				$posts->pin( (int) $post_id, $author_id );
			}
			if ( ! empty( $row['report'] ) ) {
				$reporter = $cast[ (int) ( $row['report']['by'] ?? 0 ) % count( $cast ) ];
				buddynext_service( 'moderation' )->report( $reporter, 'post', (int) $post_id, (string) ( $row['report']['reason'] ?? 'other' ), 0, (string) ( $row['report']['notes'] ?? '' ) );
			}
			if ( 'poll' === $row['type'] ) {
				$this->vote_on( (int) $post_id, $cast );
			}
			// Tags are read by a queued job; do it now, so a tag clicked right after exists.
			if ( null !== $tags ) {
				$tags->async_index_hashtags( 'post', (int) $post_id, '' );
			}
		}
		return true;
	}

	/**
	 * Votes from everyone, most of them on the first options.
	 *
	 * @param int   $post_id Poll post.
	 * @param int[] $cast    Voters.
	 */
	private function vote_on( int $post_id, array $cast ): void {
		$polls   = new PollService();
		$options = array_column( (array) ( ( new PostService() )->get( $post_id )['poll_options'] ?? array() ), 'id' );
		foreach ( $options ? $cast : array() as $i => $user_id ) {
			$polls->vote( $user_id, $post_id, (int) $options[ min( $i % 5, $i % 3, count( $options ) - 1 ) ] );
		}
	}

	/**
	 * Ingest a bundled demo image through the real upload path.
	 *
	 * Shared by the media posts and the space albums. The copy-to-tempfile dance
	 * is not incidental: handle() may move or unlink tmp_name, and the bundled
	 * repo asset has to survive for the next seed.
	 *
	 * @param string $rel       Path under assets/demo/.
	 * @param int    $author_id Uploading member.
	 * @param int    $space_id  Space the file belongs to (0 = personal). A space file takes
	 *                          space-scoped privacy, so it stays out of site-wide Explore.
	 * @param string $when      UTC time of the upload.
	 * @return int Media ID, or 0 when the engine is absent or the file is unusable.
	 */
	private function upload_bundled_media( string $rel, int $author_id, int $space_id, string $when ): int {
		$uploader = MediaClient::available() ? MediaClient::upload() : null;
		if ( ! is_object( $uploader ) || ! method_exists( $uploader, 'handle' ) ) {
			return 0;
		}

		$src = BUDDYNEXT_DIR . 'assets/demo/' . $rel;
		if ( ! is_readable( $src ) ) {
			return 0;
		}

		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$tmp = wp_tempnam( basename( $rel ) );
		// copy() can emit a warning on a transient temp-write failure; the return
		// value is the real signal and is checked here.
		if ( ! $tmp || ! @copy( $src, $tmp ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure handled via the checked return value.
			return 0;
		}

		$media_id = $uploader->handle(
			array(
				'tmp_name' => $tmp,
				'name'     => basename( $rel ),
				'type'     => 'image/webp',
				'size'     => (int) filesize( $tmp ),
				'error'    => 0,
			),
			$author_id,
			array( 'created_at' => $when ) + ( $space_id > 0 ? array( 'space_id' => $space_id ) : array() )
		);

		if ( file_exists( $tmp ) ) {
			wp_delete_file( $tmp );
		}

		return is_wp_error( $media_id ) ? 0 : (int) $media_id;
	}

	/**
	 * Photo albums inside spaces and on profiles.
	 *
	 * An album has its own photos rather than borrowing those of the posts. It goes
	 * through the BuddyNext media client; no writes to WPMediaVerse's own records.
	 *
	 * @param array<string,array<int,mixed>> $content Demo rows.
	 */
	private function build_albums( array $content ): bool {
		$albums = MediaClient::available() ? MediaClient::albums() : null;
		if ( ! is_object( $albums ) || ! method_exists( $albums, 'create' ) || ! method_exists( $albums, 'add_items' ) ) {
			return true;
		}

		$rows = $this->wanted( 'albums', $content['albums'] );
		$now  = (int) $this->manifest['created_at'];
		$span = max( HOUR_IN_SECONDS, $now - (int) $this->manifest['plan']['start'] );
		foreach ( $rows as $i => $row ) {
			$space_id = $this->done( 'space:' . $row['space'] );
			if ( '' === $row['space'] ) {
				$owner_id = (int) ( $this->manifest['cast'][ (int) $row['author'] % max( 1, count( $this->manifest['cast'] ) ) ] ?? 0 );
			} else {
				// Authored by the space owner, who could really create it.
				$owner_id = $space_id > 0 ? (int) ( ( new SpaceService() )->get( $space_id )['owner_id'] ?? 0 ) : 0;
			}
			// Spread over the demo's timeline like the posts, so albums do not all read "just now".
			$when = gmdate( 'Y-m-d H:i:s', $now - (int) ( $span * ( (int) $i + 1 ) / ( count( $rows ) + 1 ) ) );
			if ( $owner_id <= 0 || $this->done( 'album:' . $i ) > 0 ) {
				continue;
			}
			if ( $this->out_of_time() ) {
				return false;
			}

			$items = array();
			foreach ( (array) $row['images'] as $n => $image ) {
				$key      = "album:{$i}:{$n}";
				$media_id = $this->done( $key );
				if ( 0 === $media_id ) {
					$media_id = $this->upload_bundled_media( (string) $image, $owner_id, $space_id, $when );
					if ( $media_id > 0 ) {
						$this->made( $key, $media_id, 'media' );
					}
				}
				$items[] = $media_id;
			}
			$items = array_values( array_filter( $items ) );
			if ( empty( $items ) ) {
				continue;
			}

			$album_id = $albums->create(
				$owner_id,
				array(
					'title'       => $row['title'],
					'description' => $row['description'],
					'privacy'     => $space_id > 0 ? 'space' : 'public',
					'created_at'  => $when,
				)
			);
			if ( is_wp_error( $album_id ) || (int) $album_id <= 0 ) {
				continue;
			}
			$album_id = (int) $album_id;
			$this->made( 'album:' . $i, $album_id, 'albums' );
			$albums->add_items( $album_id, $items );

			if ( method_exists( $albums, 'set_cover' ) ) {
				$albums->set_cover( $album_id, $items[0] );
			}
			if ( $space_id > 0 ) {
				// The space's Media tab is on by default, but a site can store it as off; then
				// nobody could open the album.
				update_space_meta( $space_id, 'mvs_media_tab', '1' );
				Galleries::assign_album_to_space( $album_id, $space_id );
			}
		}
		return true;
	}

	/**
	 * Direct messages, only between the demo's own members: nothing is written in the name
	 * of a real account, and removing the members removes the threads.
	 *
	 * @param array<string,array<int,mixed>> $content Demo rows.
	 */
	private function build_conversations( array $content ): bool {
		$messaging = MediaClient::messaging();
		if ( ! is_object( $messaging ) || ! method_exists( $messaging, 'find_or_create_conversation' ) || ! method_exists( $messaging, 'send_message' ) ) {
			return true;
		}
		foreach ( $this->wanted( 'conversations', $content['conversations'] ) as $i => $row ) {
			$places = array_merge( array( $row['a'], $row['b'] ), (array) $row['with'] );
			$who    = array_map( fn( $place ): int => $this->done( 'member:' . ( $content['members'][ $place ]['login'] ?? '' ) ), $places );
			$group  = count( $who ) > 2;
			if ( min( $who ) <= 0 || count( array_unique( $who ) ) !== count( $who ) || ( $group && ! method_exists( $messaging, 'create_group_conversation' ) ) || $this->done( 'conversation:' . $i ) > 0 ) {
				continue;
			}
			$talked_at       = strtotime( $this->at( ( $i + 1 ) / ( count( $content['conversations'] ) + 1 ) ) . ' UTC' );
			$opts            = array( 'created_at' => gmdate( 'Y-m-d H:i:s', $talked_at ) );
			$conversation_id = $group
				? (int) $messaging->create_group_conversation( $who[0], array_slice( $who, 1 ), (string) $row['title'], $opts )
				: (int) ( $messaging->find_or_create_conversation( $who[0], $who[1], $opts )['conversation_id'] ?? 0 );
			if ( $conversation_id <= 0 ) {
				continue;
			}
			$this->made( 'conversation:' . $i, $conversation_id, 'conversations' );
			foreach ( array_values( (array) $row['messages'] ) as $n => $text ) {
				$messaging->send_message(
					$conversation_id,
					$who[ $n % count( $who ) ],
					array(
						'content'    => (string) $text,
						'created_at' => gmdate( 'Y-m-d H:i:s', $talked_at + ( $n + 1 ) * 7 * MINUTE_IN_SECONDS ),
					)
				);
			}
		}
		return true;
	}

	/**
	 * Who follows and knows whom, what they saved, and a welcome for the site owner.
	 *
	 * @param array<string,array<int,mixed>> $content Demo rows.
	 */
	private function build_people( array $content ): bool {
		$cast  = $this->manifest['cast'];
		$count = count( $cast );
		foreach ( $cast as $i => $user_id ) {
			$met = $this->at( ( $i + 1 ) / ( $count + 1 ) );
			$this->follow( $user_id, $cast[ ( $i + 1 ) % $count ], $met );
			$this->follow( $user_id, $cast[ ( $i + 2 ) % $count ], $met );
			$this->connect( $user_id, $cast[ ( $i + 2 ) % $count ], $met );
		}

		$post_ids  = array_column( $this->manifest['posts'], 'id' );
		$per       = min( self::BOOKMARKS_PER_MEMBER, count( $post_ids ) );
		$bookmarks = new BookmarkService();
		foreach ( $post_ids ? $cast : array() as $i => $user_id ) {
			for ( $b = 0; $b < $per; $b++ ) {
				$post_id = $post_ids[ ( $i + $b ) % count( $post_ids ) ];
				if ( ! $bookmarks->is_bookmarked( $user_id, $post_id ) ) {
					$bookmarks->bookmark( $user_id, $post_id, $this->at( 1 - ( $i + $b ) / ( $count + $per ) / 10 ) );
				}
			}
		}

		if ( buddynext_feature_enabled( 'hashtags' ) ) {
			$hashtags = new HashtagService();
			$slugs    = array_values( array_unique( array_merge( ...array_map( static fn( array $row ): array => $hashtags->extract( (string) $row['content'] ), array_values( $content['posts'] ) ) ) ) );
			$ids      = array_values( array_filter( array_map( static fn( string $slug ): int => (int) ( $hashtags->get_by_slug( $slug )['id'] ?? 0 ), $slugs ) ) );
			// Only the demo's own members: nobody else's feed changes.
			foreach ( $ids ? $this->manifest['users'] : array() as $i => $user_id ) {
				foreach ( array( 0, 1, 2 ) as $n ) {
					$hashtags->follow( $user_id, $ids[ ( $i * 2 + $n ) % count( $ids ) ] );
				}
			}
		}

		if ( $this->manifest['plan']['greet_owner'] ) {
			$this->greet_owner( $cast );
		}
		return true;
	}

	/**
	 * What add-ons bring to the demo.
	 *
	 * @param array<string,array<int,mixed>> $content Demo rows.
	 */
	private function build_extras( array $content ): bool {
		unset( $content );
		$extras = (array) ( $this->manifest['extras'] ?? array() );
		/**
		 * Add the demo content of an add-on, after the community itself. Name the kind on
		 * buddynext_demo_kinds, make its rows here and take them away on buddynext_demo_remove.
		 *
		 * @since 1.3.5
		 * @param array<string,int[]> $extras  Kind => ids made. A kind that is there was made in an earlier call.
		 * @param array<string,int>   $kinds   How many were asked for; a kind that is missing gets its default.
		 * @param int[]               $members The demo's own members, never a real account.
		 */
		$this->manifest['extras'] = (array) apply_filters( 'buddynext_demo_extras', $extras, $this->manifest['plan']['kinds'], $this->manifest['users'] );
		return true;
	}

	/**
	 * One member follows another. Between two real accounts it is recorded, because
	 * cleanup deletes neither of them.
	 *
	 * @param int         $follower_id  Who follows.
	 * @param int         $following_id Whom.
	 * @param string|null $when         UTC time, or null for now.
	 */
	private function follow( int $follower_id, int $following_id, ?string $when = null ): void {
		$follows = new FollowService();
		if ( $follower_id === $following_id || $follows->is_following( $follower_id, $following_id ) ) {
			return;
		}
		if ( true === $follows->follow( $follower_id, $following_id, $when ) && $this->both_real( $follower_id, $following_id ) ) {
			$this->made( "follow:{$follower_id}:{$following_id}", 1, 'follows', array( $follower_id, $following_id ) );
		}
	}

	/**
	 * Two members are connected; recorded as in follow().
	 *
	 * @param int         $from_id Who asks.
	 * @param int         $to_id   Who accepts.
	 * @param string|null $when    UTC time of the request, or null for now.
	 */
	private function connect( int $from_id, int $to_id, ?string $when = null ): void {
		$connections = new ConnectionService();
		if ( $from_id === $to_id || true !== $connections->send_request( $from_id, $to_id, '', $when ) ) {
			return;
		}
		$connections->accept_request( $to_id, $from_id );
		if ( $this->both_real( $from_id, $to_id ) ) {
			$this->made( "connection:{$from_id}:{$to_id}", 1, 'connections', array( $from_id, $to_id ) );
		}
	}

	/**
	 * Whether neither of two accounts is a demo member.
	 *
	 * @param int $a User.
	 * @param int $b User.
	 */
	private function both_real( int $a, int $b ): bool {
		return array() === array_intersect( array( $a, $b ), $this->manifest['users'] );
	}

	/**
	 * Connect the site owner to the demo community, so the person who looks at it has
	 * followers, a bell with something in it and a personal feed.
	 *
	 * Two requests stay pending on purpose: something to do. Removing the demo members
	 * takes all of it away again.
	 *
	 * @param int[] $cast The cast.
	 */
	private function greet_owner( array $cast ): void {
		$owner_id = $this->resolve_owner_id();
		if ( $owner_id <= 0 || count( $cast ) < 8 ) {
			return;
		}
		foreach ( array_slice( $cast, 0, 5 ) as $member_id ) {
			$this->follow( $member_id, $owner_id );
		}
		foreach ( array_slice( $cast, 2, 4 ) as $member_id ) {
			$this->follow( $owner_id, $member_id );
		}
		$this->connect( $cast[0], $owner_id );
		foreach ( array_slice( $cast, 5, 2 ) as $member_id ) {
			( new ConnectionService() )->send_request( $member_id, $owner_id );
		}
	}

	/**
	 * The person who will be looking at this demo.
	 *
	 * Seeding runs from two places: the Tools screen, where the current user IS
	 * the owner, and WP-CLI, where there is no current user at all. Falling back
	 * to the first administrator keeps `wp buddynext demo seed` useful instead of
	 * silently skipping the one member who matters.
	 */
	private function resolve_owner_id(): int {
		$current = get_current_user_id();
		if ( $current > 0 ) {
			return $current;
		}

		$admins = get_users(
			array(
				'role'    => 'administrator',
				'number'  => 1,
				'orderby' => 'ID',
				'order'   => 'ASC',
				'fields'  => 'ID',
			)
		);

		return empty( $admins ) ? 0 : (int) $admins[0];
	}

	/**
	 * Generate (or top up to) a fresh MICRO community of synthetic members with a
	 * realistic social graph — built for repeatable local/Docker testing, not for
	 * the polished customer demo.
	 *
	 * Every member it creates carries the same `bn_demo` flag seed() uses, so the
	 * existing `demo cleanup` removes scale data too. What it wires:
	 *   - N synthetic members (login `bn_demo_scale_{n}`, default avatars).
	 *   - A clustered follow graph (ring neighbours + cross-links) so
	 *     friends-of-friends "who to follow" suggestions actually surface.
	 *   - Accepted AND pending connections, so the connection/follow request
	 *     inboxes have data to test against.
	 *   - Member-type assignments on a slice, space memberships on any existing
	 *     demo spaces, and a light scatter of posts so the feed is alive.
	 * Finally it flushes the suggestion + object caches. Idempotent per login, so
	 * re-running tops up to $target rather than duplicating.
	 *
	 * @param int           $target Total scale members to ensure exist (1..5000).
	 * @param callable|null $log   Optional progress callback( string $message ).
	 * @return array<string,int> Counts created.
	 */
	public function scale( int $target, ?callable $log = null ): array {
		$say    = $log ?? static function (): void {};
		$target = max( 1, min( 5000, $target ) );

		$follows       = buddynext_service( 'follows' );
		$connections   = buddynext_service( 'connections' );
		$space_members = buddynext_service( 'space_members' );
		$member_types  = buddynext_service( 'member_types' );

		$firsts = array( 'Alex', 'Sam', 'Jordan', 'Taylor', 'Morgan', 'Casey', 'Riley', 'Jamie', 'Avery', 'Quinn', 'Devon', 'Rowan', 'Noor', 'Kai', 'Luca', 'Mira', 'Ivo', 'Zara', 'Theo', 'Nadia', 'Omar', 'Lena', 'Diego', 'Yara', 'Finn' );
		$lasts  = array( 'Rivera', 'Chen', 'Kobayashi', 'Okafor', 'Silva', 'Nguyen', 'Patel', 'Larsson', 'Haddad', 'Ross', 'Bauer', 'Costa', 'Mensah', 'Reyes', 'Vidal', 'Kaur', 'Osei', 'Marin', 'Blum', 'Ferrari' );
		$roles  = array( 'Community builder', 'Indie maker', 'Frontend developer', 'Product designer', 'Writer', 'Photographer', 'Runner', 'Open-source contributor', 'Data nerd', 'Musician' );
		$cities = array( 'Berlin', 'Lisbon', 'Austin', 'Toronto', 'Nairobi', 'Manila', 'Delhi', 'Osaka', 'Amsterdam', 'Bogota' );

		// 1) Members ---------------------------------------------------------
		$ids     = array();
		$created = 0;
		for ( $n = 1; $n <= $target; $n++ ) {
			$existing = get_user_by( 'login', 'bn_demo_scale_' . $n );
			if ( $existing ) {
				$ids[] = (int) $existing->ID;
				continue;
			}
			$uid = $this->create_member(
				array(
					'login'    => 'scale_' . $n,
					'name'     => $firsts[ $n % count( $firsts ) ] . ' ' . $lasts[ intdiv( $n, count( $firsts ) ) % count( $lasts ) ],
					'headline' => $roles[ $n % count( $roles ) ],
					'job'      => $roles[ $n % count( $roles ) ],
					'location' => $cities[ $n % count( $cities ) ],
				)
			);
			if ( $uid > 0 ) {
				$ids[] = $uid;
				++$created;
				if ( 0 === $created % 100 ) {
					$say( sprintf( '  … %d members created', $created ) );
				}
			}
		}
		$count = count( $ids );
		if ( $count < 2 ) {
			$say( 'Not enough members to build a graph.' );
			return array( 'members' => $count );
		}
		$say( sprintf( 'Members: %d (new: %d)', $count, $created ) );

		// 2) Clustered follow graph (ring neighbours + two cross-links) so the
		// friends-of-friends signal has second-degree overlap to work with.
		$follow_edges = 0;
		foreach ( $ids as $i => $uid ) {
			$targets = array(
				$ids[ ( $i + 1 ) % $count ],
				$ids[ ( $i + 2 ) % $count ],
				$ids[ ( $i + 3 ) % $count ],
				$ids[ ( $i * 7 + 3 ) % $count ],
				$ids[ ( $i * 13 + 5 ) % $count ],
			);
			foreach ( array_unique( $targets ) as $t ) {
				if ( (int) $t !== (int) $uid && ! is_wp_error( $follows->follow( (int) $uid, (int) $t ) ) ) {
					++$follow_edges;
				}
			}
		}
		$say( sprintf( 'Follows: %d edges', $follow_edges ) );

		// 3) Connections — accepted (for the connections list) + pending (for the
		// request inbox). send_request() returns true on a fresh pending row.
		$accepted = 0;
		$pending  = 0;
		foreach ( $ids as $i => $uid ) {
			$peer = $ids[ ( $i + 8 ) % $count ];
			if ( (int) $peer !== (int) $uid && true === $connections->send_request( (int) $uid, (int) $peer ) ) {
				if ( true === $connections->accept_request( (int) $peer, (int) $uid ) ) {
					++$accepted;
				}
			}
			$pend = $ids[ ( $i * 5 + 9 ) % $count ];
			if ( (int) $pend !== (int) $uid && ! $connections->are_connected( (int) $uid, (int) $pend )
				&& true === $connections->send_request( (int) $uid, (int) $pend ) ) {
				++$pending;
			}
		}
		$say( sprintf( 'Connections: %d accepted, %d pending', $accepted, $pending ) );

		// 4) Member types on ~1 in 6; space memberships on existing demo spaces.
		$type_rows = is_object( $member_types ) && method_exists( $member_types, 'get_all' ) ? (array) $member_types->get_all() : array();
		$type_ids  = array_values( array_filter( array_map( static fn( $t ) => (int) ( $t['id'] ?? 0 ), $type_rows ) ) );
		$typed     = 0;
		if ( $type_ids ) {
			foreach ( $ids as $i => $uid ) {
				if ( 0 === $i % 6 ) {
					$member_types->assign_type( (int) $uid, $type_ids[ $i % count( $type_ids ) ], 1 );
					++$typed;
				}
			}
		}
		$manifest    = get_option( self::MANIFEST_OPTION, array() );
		$space_ids   = is_array( $manifest ) ? array_map( 'absint', (array) ( $manifest['spaces'] ?? array() ) ) : array();
		$space_joins = 0;
		if ( $space_ids && is_object( $space_members ) && method_exists( $space_members, 'join' ) ) {
			foreach ( $ids as $i => $uid ) {
				$sid = $space_ids[ $i % count( $space_ids ) ];
				if ( ! is_wp_error( $space_members->join( (int) $sid, (int) $uid ) ) ) {
					++$space_joins;
				}
			}
		}
		$say( sprintf( 'Member types: %d assigned. Space joins: %d.', $typed, $space_joins ) );

		// 5) A light scatter of posts so the feed is not empty.
		$posts         = new PostService();
		$created_posts = array();
		$snippets      = array( 'Just joined, excited to be here!', 'Anyone else testing at scale today?', 'Sharing a quick note with the community.', 'Loving the new activity feed.', 'What is everyone working on this week?' );
		foreach ( $ids as $i => $uid ) {
			if ( 0 !== $i % 4 ) {
				continue;
			}
			$res = $posts->create(
				(int) $uid,
				array(
					'type'    => 'text',
					'content' => $snippets[ $i % count( $snippets ) ],
				)
			);
			if ( ! is_wp_error( $res ) ) {
				$created_posts[] = array(
					'id'     => (int) $res,
					'author' => (int) $uid,
				);
			}
		}
		$post_ids = count( $created_posts );
		$say( sprintf( 'Posts: %d', $post_ids ) );

		// Record what we made in the SAME manifest seed() uses, so `demo cleanup`
		// replays and removes scale data too (the bn_demo flag alone is only the
		// safety net — cleanup iterates the manifest).
		$manifest          = is_array( $manifest ) ? $manifest : array();
		$manifest['users'] = array_values( array_unique( array_merge( (array) ( $manifest['users'] ?? array() ), array_map( 'intval', $ids ) ) ) );
		$manifest['posts'] = array_merge( (array) ( $manifest['posts'] ?? array() ), $created_posts );
		update_option( self::MANIFEST_OPTION, $manifest, false );

		// 6) Bust the per-viewer suggestion caches + object cache so the fresh
		// graph is reflected immediately.
		if ( is_object( $follows ) && method_exists( $follows, 'flush_suggestions_for' ) ) {
			foreach ( $ids as $uid ) {
				$follows->flush_suggestions_for( (int) $uid );
			}
		}
		wp_cache_flush();

		return array(
			'members'              => $count,
			'members_created'      => $created,
			'follows'              => $follow_edges,
			'connections_accepted' => $accepted,
			'connections_pending'  => $pending,
			'member_types'         => $typed,
			'space_joins'          => $space_joins,
			'posts'                => $post_ids,
		);
	}

	/**
	 * Remove everything the seeder created, in reverse order, then drop the
	 * manifest. Safe to call when nothing is installed.
	 *
	 * @param callable|null $log Optional progress callback( string $message ).
	 * @return array<string,int> Counts of what was removed.
	 */
	public function cleanup( ?callable $log = null ): array {
		$say      = $log ?? static function (): void {};
		$manifest = $this->record();

		// Taking the demo away tells nobody either.
		$this->manifest = $manifest;
		$unmute         = $this->mute();

		$removed = array(
			'posts'  => 0,
			'spaces' => 0,
			'users'  => 0,
			'fields' => 0,
			'groups' => 0,
		);

		$posts         = new PostService();
		$storage       = new ImageStorageService();
		$profiles      = new ProfileService();
		$space_service = new SpaceService();

		// Tags the demo posts carry, read BEFORE the posts go: only these registry
		// rows may be pruned below, never an unrelated unused tag the owner made.
		global $wpdb;
		$demo_post_ids = array_values(
			array_filter(
				array_map(
					static fn( $e ): int => (int) ( is_array( $e ) ? ( $e['id'] ?? 0 ) : $e ),
					(array) ( $manifest['posts'] ?? array() )
				)
			)
		);
		$demo_tag_ids  = array();
		if ( ! empty( $demo_post_ids ) ) {
			$in = implode( ',', array_fill( 0, count( $demo_post_ids ), '%d' ) );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$demo_tag_ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT hashtag_id FROM {$wpdb->prefix}bn_post_hashtags WHERE object_type = 'post' AND post_id IN ($in)", $demo_post_ids ) ) );
			// phpcs:enable
		}

		// Posts (cascade removes their comments/reactions in PostService::delete).
		// Delete these BEFORE the authors so the ownership check still passes.
		$say( 'Removing posts…' );
		foreach ( (array) ( $manifest['posts'] ?? array() ) as $entry ) {
			$post_id = (int) ( is_array( $entry ) ? ( $entry['id'] ?? 0 ) : $entry );
			$author  = (int) ( is_array( $entry ) ? ( $entry['author'] ?? 0 ) : 0 );
			if ( $post_id <= 0 ) {
				continue;
			}
			$result = $posts->delete( $post_id, $author > 0 ? $author : get_current_user_id() );
			if ( ! is_wp_error( $result ) ) {
				++$removed['posts'];
			}
		}

		// Media rows (uploaded photos): delete_cascade through the WPMediaVerse
		// repo — the engine owns the wp_mvs_* tables + files, so this is the
		// API-correct teardown that leaves no orphaned media on the go-live reset.
		$demo_media = array_map( 'intval', (array) ( $manifest['media'] ?? array() ) );
		if ( ! empty( $demo_media ) && MediaClient::available() ) {
			$repo = MediaClient::repo();
			if ( is_object( $repo ) && method_exists( $repo, 'delete_cascade' ) ) {
				$say( 'Removing media…' );
				foreach ( $demo_media as $mid ) {
					$repo->delete_cascade( $mid );
				}
			}
		}

		// Space albums. The media inside them is deleted separately above; this
		// removes the album post itself, which would otherwise survive as an
		// empty collection pointing at a space that is about to be deleted too.
		$demo_albums = array_values( array_filter( array_map( 'intval', (array) ( $manifest['albums'] ?? array() ) ) ) );
		if ( ! empty( $demo_albums ) ) {
			$say( 'Removing space albums…' );
			foreach ( $demo_albums as $album_id ) {
				if ( 'mvs_album' === get_post_type( $album_id ) ) {
					wp_delete_post( $album_id, true );
				}
			}
		}

		// Spaces (and their per-owner image folders).
		$say( 'Removing spaces…' );
		foreach ( (array) ( $manifest['spaces'] ?? array() ) as $space_id ) {
			$space_id = (int) $space_id;
			$space    = $space_service->get( $space_id );
			$owner_id = $space ? (int) $space['owner_id'] : get_current_user_id();
			$storage->delete( 'avatar', 'space', $space_id );
			$storage->delete( 'cover', 'space', $space_id );
			if ( ! is_wp_error( $space_service->delete( $space_id, $owner_id ) ) ) {
				++$removed['spaces'];
			}
		}

		// Users (and their image folders). Reassign authored content is moot —
		// their posts were already removed above.
		// Categories this seeder created (starter categories are never touched).
		$bn_demo_cats = (array) ( $manifest['space_categories'] ?? array() );
		if ( ! empty( $bn_demo_cats ) ) {
			$say( 'Removing demo space categories…' );
			$bn_cat_service = new SpaceCategoryService();
			foreach ( array_map( 'absint', $bn_demo_cats ) as $bn_cat_id ) {
				if ( $bn_cat_id > 0 ) {
					$bn_cat_service->delete( $bn_cat_id );
				}
			}
		}

		// Follows and connections between real accounts that stood in for demo members.
		foreach ( (array) ( $manifest['follows'] ?? array() ) as $pair ) {
			( new FollowService() )->unfollow( (int) $pair[0], (int) $pair[1] );
		}
		foreach ( (array) ( $manifest['connections'] ?? array() ) as $pair ) {
			( new ConnectionService() )->remove_connection( (int) $pair[0], (int) $pair[1] );
		}

		$say( 'Removing members…' );
		foreach ( (array) ( $manifest['users'] ?? array() ) as $user_id ) {
			$user_id = (int) $user_id;
			// Safety net: only delete users we flagged as demo accounts.
			if ( ! get_user_meta( $user_id, self::USER_FLAG, true ) ) {
				continue;
			}
			// buddynext_remove_member() below runs the UserCleanupListener purge,
			// which now purges this member's profile values, bookmarks, follows,
			// connections, space memberships and notifications platform-wide — so
			// the demo cleanup no longer needs per-table passes for those.
			$storage->delete( 'avatar', 'user', $user_id );
			$storage->delete( 'cover', 'user', $user_id );
			if ( buddynext_remove_member( $user_id ) ) {
				++$removed['users'];
			}
		}

		// Prune the registry rows the demo created that now have NO links and NO
		// followers, once the demo members and what they followed are gone. Tags a real member follows, still-linked tags and tags that
		// were never part of the demo are never touched.
		if ( ! empty( $demo_tag_ids ) ) {
			$in = implode( ',', array_fill( 0, count( $demo_tag_ids ), '%d' ) );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$wpdb->query(
				$wpdb->prepare(
					"DELETE h FROM {$wpdb->prefix}bn_hashtags h
					 LEFT JOIN {$wpdb->prefix}bn_post_hashtags ph ON ph.hashtag_id = h.id
					 LEFT JOIN {$wpdb->prefix}bn_hashtag_follows hf ON hf.hashtag_id = h.id
					 WHERE ph.hashtag_id IS NULL AND hf.hashtag_id IS NULL AND h.id IN ($in)",
					$demo_tag_ids
				)
			);
			// phpcs:enable
		}

		if ( ! empty( $manifest['extras'] ) ) {
			/**
			 * Take away what an add-on made on buddynext_demo_extras. The demo members are gone by now.
			 *
			 * @since 1.3.5
			 * @param array<string,int[]> $extras Kind => ids.
			 */
			do_action( 'buddynext_demo_remove', (array) $manifest['extras'] );
		}

		// Profile field definitions + group.
		$say( 'Removing profile fields…' );
		foreach ( (array) ( $manifest['fields'] ?? array() ) as $field_id ) {
			$profiles->delete_field( (int) $field_id );
			++$removed['fields'];
		}
		foreach ( (array) ( $manifest['groups'] ?? array() ) as $gid ) {
			$profiles->delete_group( (int) $gid );
			++$removed['groups'];
		}

		// Bookmarks + DM threads need no explicit pass here, all via platform
		// hooks: deleting demo posts cascades their bookmark rows
		// (PostService::delete); wp_delete_user fires BN's UserCleanupListener
		// (remaining per-user bookmarks) AND WPMediaVerse's UserDeletionService,
		// which clears the members' conversation participation + messages and
		// sweeps any now-empty conversation thread. Nothing is left orphaned.
		// Reshares (bn_shares) need no explicit pass: PostService::delete() above
		// cascades the share rows when the demo posts are removed (it deletes
		// bn_shares by post_id), so the go-live reset clears them through the API.

		delete_option( self::MANIFEST_OPTION );
		$unmute();
		$say( 'Demo data removed.' );

		return $removed;
	}

	// ── Private helpers ────────────────────────────────────────────────────

	/**
	 * Apply varied engagement (comments + reactions) to one post so every
	 * activity type - text, link/oEmbed, poll, reshare - carries the same kind
	 * of social proof. $seq drives the busy/quiet spread so Top/Active sorts
	 * have something to rank.
	 *
	 * @param int      $post_id  Target post.
	 * @param int      $seq      Sequence index (drives variation).
	 * @param int[]    $user_ids Who takes part.
	 * @param string[] $texts    Comment texts.
	 * @param string[] $replies  The post author's answer to the text at the same place.
	 * @return void
	 */
	private function engage_post( int $post_id, int $seq, array $user_ids, array $texts, array $replies = array() ): void {
		$comments  = new CommentService();
		$reactions = new ReactionService();
		$n         = count( $user_ids );
		if ( 0 === $n || array() === $texts ) {
			return;
		}
		$busy      = ( 0 === $seq % 4 );
		$quiet     = ( 0 === $seq % 5 );
		$comment_n = $quiet ? 0 : ( $busy ? 4 : 1 + ( $seq % 2 ) );
		$react_n   = $quiet ? 0 : min( $n, $busy ? 6 : 2 + ( $seq % 3 ) );
		// Engagement lands after the post and before now (never "just now" under a
		// post from days ago): each item is a few minutes later than the last,
		// capped at the current time.
		$post      = ( new PostService() )->get( $post_id );
		$post_ts   = is_array( $post ) && ! empty( $post['created_at'] ) ? (int) strtotime( $post['created_at'] . ' UTC' ) : time();
		$stamp_for = static fn( int $step ): string => gmdate( 'Y-m-d H:i:s', min( time(), $post_ts + ( $step + 1 ) * 17 * 60 ) );
		for ( $c = 0; $c < $comment_n; $c++ ) {
			$commenter = $user_ids[ ( $seq + $c + 1 ) % $n ];
			$which     = ( $seq + $c ) % count( $texts );
			$made      = $comments->create( $commenter, 'post', $post_id, $texts[ $which ], null, $stamp_for( $c ) );
			$author_id = (int) ( $post['user_id'] ?? 0 );
			// The author answers the first comment on a busy post.
			if ( $busy && 0 === $c && isset( $replies[ $which ] ) && is_int( $made ) && $author_id > 0 && $author_id !== $commenter ) {
				$comments->create( $author_id, 'post', $post_id, $replies[ $which ], $made, $stamp_for( $comment_n ) );
			}
		}
		for ( $r = 0; $r < $react_n; $r++ ) {
			$reactor = $user_ids[ ( $seq + $r + 2 ) % $n ];
			$reactions->react( $reactor, 'post', $post_id, self::REACTIONS[ ( $seq + $r ) % count( self::REACTIONS ) ], $stamp_for( $r ) );
		}
	}

	/**
	 * Create a single demo member, flagged for safe cleanup.
	 *
	 * @param array<string,string|array<int,string>|array<string,string>> $member Roster entry.
	 * @return int New user ID, or 0 on failure / already-exists.
	 */
	private function create_member( array $member ): int {
		// A readable handle (profile URLs and @mentions show it); the demo marker is
		// the USER_FLAG meta, not the login. A real member who already holds the
		// handle keeps it, and the demo account takes the prefixed form instead.
		$login = (string) $member['login'];
		if ( username_exists( $login ) ) {
			$login = 'bn_demo_' . $login;
		}
		if ( username_exists( $login ) ) {
			return 0;
		}
		$email = $member['login'] . '@buddynext-demo.invalid';

		// A bio that COMPLEMENTS the one-line headline instead of repeating it:
		// composed from the roster's job/location (no new data needed), so the
		// member card never renders the headline twice. Empty when there is
		// nothing to add - the header then shows the headline alone.
		$bio = '';
		if ( '' !== $member['job'] && '' !== $member['location'] ) {
			$bio = $member['job'] . ' based in ' . $member['location'] . '.';
		}

		$user_id = wp_insert_user(
			array(
				'user_login'   => $login,
				'user_email'   => $email,
				'user_pass'    => wp_generate_password( 24, true ),
				'display_name' => $member['name'],
				'description'  => $bio,
				'role'         => 'subscriber',
			)
		);
		if ( is_wp_error( $user_id ) ) {
			return 0;
		}
		update_user_meta( $user_id, self::USER_FLAG, 1 );
		update_user_meta( $user_id, 'bn_headline', $member['headline'] );
		// Demo members are established community members, not first-time visitors:
		// mark onboarding complete so they land on the feed (not the wizard).
		update_user_meta( $user_id, 'bn_onboarding_complete', '1' );
		// Mark email verified so demo members can post/comment even when the site
		// has the email-verification gate enabled (else POST /posts 403s by design).
		update_user_meta( $user_id, 'buddynext_email_verified', '1' );
		return (int) $user_id;
	}

	/**
	 * Store a bundled offline image for an owner through ImageStorageService.
	 *
	 * The bundled picture is read directly as the source — ImageStorageService
	 * generates the WebP variations into the owner's folder and never touches
	 * the bundled file.
	 *
	 * @param ImageStorageService $storage  Storage service.
	 * @param string              $kind     'avatar' | 'cover'.
	 * @param string              $owner    'user' | 'space'.
	 * @param int                 $id       Owner ID.
	 * @param string              $rel_path Path under assets/demo/.
	 * @return void
	 */
	private function store_bundled( ImageStorageService $storage, string $kind, string $owner, int $id, string $rel_path ): void {
		$src = BUDDYNEXT_DIR . 'assets/demo/' . $rel_path;
		if ( ! is_readable( $src ) ) {
			return;
		}
		$stored = $storage->store( $src, $kind, $owner, $id );
		if ( is_wp_error( $stored ) ) {
			return;
		}
		if ( 'user' === $owner ) {
			// Through the same service the profile upload flow uses, so seeded
			// media resolves identically to a real upload and the storage keys
			// stay owned in one place (no demo-only shim).
			$avatars = new \BuddyNext\Profile\AvatarService();
			if ( 'avatar' === $kind ) {
				$avatars->save_avatar_url( (int) $id, esc_url_raw( (string) $stored ) );
			} else {
				$avatars->save_cover_url( (int) $id, (string) $stored );
			}
		}
	}
}
