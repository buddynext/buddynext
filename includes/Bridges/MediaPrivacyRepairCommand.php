<?php
/**
 * WP-CLI: bring already-stored media privacy back in line with its post.
 *
 * BuddyNext derives each attached file's privacy from the post it belongs to, on
 * create and on edit (WPMediaVerseBridge::on_post_privacy_changed). That is live
 * and verified for new posts. It does nothing for media ALREADY stored under a
 * post whose audience it never matched, on a site that ran an earlier version —
 * those keep serving at whatever level they were uploaded with until someone
 * re-saves each post by hand.
 *
 * Two generations of that problem, and this repairs both:
 *
 *   1. The "Only me" leak (card 10244775795). Nothing ever sent a privacy at
 *      upload, so the file fell to the default `public` — a private post whose
 *      photo was listed on Explore and served to anonymous visitors.
 *   2. The space leak (card 10251770663). `space_members` collapsed onto
 *      `members`, so a photo posted into a SECRET space was readable by any
 *      signed-in member of the site. That one needs more than a privacy write:
 *      `space` privacy only means anything when the file is ON that space's
 *      drive, so this moves it there too.
 *
 * It also closes (1.3.6) the files of posts that were taken down or never published, documents whose post is
 * less open than they are, and files uploaded or linked straight into a members-only space.
 *
 * Only ever tightens. A file already at the level its post implies is skipped, so
 * the command is idempotent and safe to run repeatedly.
 *
 * @package BuddyNext\Bridges
 */

declare( strict_types=1 );

namespace BuddyNext\Bridges;

defined( 'ABSPATH' ) || exit;

use WP_CLI;

/**
 * Reconciles stored media privacy with the posts the media hangs off.
 */
class MediaPrivacyRepairCommand {

	/**
	 * Rows read per batch, so a large site does not load every post at once.
	 */
	private const CHUNK = 200;

	/**
	 * Report or repair media whose privacy does not match its post.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Report what would change and write nothing.
	 *
	 * ## EXAMPLES
	 *
	 *     wp buddynext reconcile-media-privacy --dry-run
	 *     wp buddynext reconcile-media-privacy
	 *
	 * @param array $args       Positional args (unused — WP-CLI signature).
	 * @param array $assoc_args Associative args.
	 * @return void
	 */
	public function __invoke( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- WP-CLI signature.
		unset( $args );

		// Both partner classes are guarded HERE, in the same body that names them,
		// and the resolved dependencies are passed down. `reconcile()` used to name
		// them itself while relying on this guard one frame up, which reads as a
		// bare cross-plugin call in every audit and would become a real fatal the
		// moment anything else called it.
		if ( ! class_exists( '\\WPMediaVerse\\Core\\Plugin' )
			|| ! class_exists( '\\WPMediaVerse\\Services\\PrivacyService' ) ) {
			WP_CLI::error( 'WPMediaVerse is not active, so there is no media store to reconcile.' );
			// WP_CLI::error() exits, but static analysis does not know that, so the
			// guard would not narrow the class for the calls below without this.
			return;
		}

		$dry_run = isset( $assoc_args['dry-run'] );
		$result  = self::run( $dry_run );
		if ( null === $result ) {
			WP_CLI::error( 'WPMediaVerse is not active, so there is no media store to reconcile.' );
			return;
		}

		foreach ( $result['changes'] as $line ) {
			WP_CLI::log( '  ' . $line );
		}

		foreach ( $result['skips'] as $line ) {
			WP_CLI::warning( $line );
		}

		$summary = sprintf(
			'%s %d media across %d posts; %d already correct, %d skipped.',
			$dry_run ? 'Would tighten' : 'Tightened',
			$result['changed'],
			$result['posts'],
			$result['correct'],
			$result['skipped']
		);

		if ( $dry_run ) {
			WP_CLI::log( '' );
			WP_CLI::success( $summary . ' Re-run without --dry-run to apply.' );
			return;
		}

		WP_CLI::success( $summary );
	}

	/**
	 * Tighten every attached media file that is wider than its post, in one go (WP-CLI, tests).
	 *
	 * It only ever narrows, so running it again changes nothing.
	 *
	 * @param bool $dry_run Report without writing.
	 * @return array{posts:int,changed:int,correct:int,skipped:int,changes:string[],skips:string[]}|null Null when MediaVerse is not active.
	 */
	public static function run( bool $dry_run = false ): ?array {
		if ( ! self::ready() ) {
			return null;
		}
		$command = new self();
		$next    = array( 'posts', 0 );
		while ( $next ) {
			$next = $command->step( $dry_run, ...$next );
		}

		return $command->result;
	}

	/**
	 * The same work for a while, so a site that already holds files stored too widely is repaired in the
	 * background, however large it is, without its owner opening a terminal.
	 *
	 * @since 1.3.6
	 *
	 * @param int    $seconds Stop after the step that passes this.
	 * @param string $phase   Where to go on: posts, documents or spaces ('' to start).
	 * @param int    $after   Last id that is done.
	 * @return array{0:string,1:int}|array{}|null Where to go on, empty when all is done, null when MediaVerse is not active.
	 */
	public static function run_for( int $seconds, string $phase = '', int $after = 0 ): ?array {
		if ( ! self::ready() ) {
			return null;
		}
		$command = new self();
		$next    = array( '' !== $phase ? $phase : 'posts', $after );
		$until   = time() + $seconds;
		do {
			$next = $command->step( false, ...$next );
		} while ( $next && time() < $until );

		return $next;
	}

	/**
	 * Whether MediaVerse is there with what the repair needs.
	 *
	 * @return bool
	 */
	private static function ready(): bool {
		return \BuddyNext\Media\MediaClient::available() && is_object( \BuddyNext\Media\MediaClient::repo() ) && is_callable( self::MORE_RESTRICTIVE );
	}

	/**
	 * Hook the background run answers.
	 */
	public const HOOK = 'buddynext_reconcile_media_privacy';

	/**
	 * MediaVerse's ordering of the privacy levels.
	 */
	private const MORE_RESTRICTIVE = array( '\\WPMediaVerse\\Services\\PrivacyService', 'more_restrictive' );

	/**
	 * What was done so far.
	 *
	 * @var array{posts:int,changed:int,correct:int,skipped:int,changes:string[],skips:string[]}
	 */
	private array $result = array(
		'posts'   => 0,
		'changed' => 0,
		'correct' => 0,
		'skipped' => 0,
		'changes' => array(),
		'skips'   => array(),
	);

	/**
	 * Levels a dry run gave files so far, so a later step starts from them as the real run does.
	 *
	 * @var array<int,string>
	 */
	private array $levels = array();

	/**
	 * One batch of one phase.
	 *
	 * @param bool   $dry_run Report without writing.
	 * @param string $phase   posts, documents or spaces.
	 * @param int    $after   Last id that is done.
	 * @return array{0:string,1:int}|array{} The next batch, empty when all is done.
	 */
	private function step( bool $dry_run, string $phase, int $after ): array {
		if ( 'spaces' === $phase ) {
			$last = $this->narrow_spaces( $dry_run, $after );

			return $last ? array( 'spaces', $last ) : array();
		}

		list( $plan, $last ) = 'documents' === $phase ? $this->plan_documents( $after ) : $this->plan_photos( $after );
		foreach ( $plan as $media_id => $decision ) {
			$outcome = $this->reconcile_one( \BuddyNext\Media\MediaClient::repo(), (int) $media_id, $decision['target'], $decision['space_id'], $decision['author'], $dry_run );
			if ( 'correct' === $outcome['state'] ) {
				++$this->result['correct'];
			} elseif ( 'skip' === $outcome['state'] ) {
				++$this->result['skipped'];
				$this->result['skips'][] = $outcome['message'];
			} else {
				$this->changed( $outcome['message'] );
			}
		}

		return $last ? array( $phase, $last ) : array( 'documents' === $phase ? 'spaces' : 'documents', 0 );
	}

	/**
	 * Count one change and keep the first 25 lines for the report.
	 *
	 * @param string $line What changed.
	 * @return void
	 */
	private function changed( string $line ): void {
		++$this->result['changed'];
		if ( count( $this->result['changes'] ) < 25 ) {
			$this->result['changes'][] = $line;
		}
	}

	/**
	 * What each attached file in the next batch of posts should be stored at.
	 *
	 * Only a post that is not open to everyone is examined. A public post's media is meant to be
	 * public, so there is nothing to tighten and touching it could only loosen
	 * something a member deliberately set narrower by hand.
	 *
	 * One file can hang off several posts. Deciding it per post would let the last post walked
	 * win, so every such post is read with the batch and the file is settled once, on the most
	 * restrictive, in the batch that holds the first of them.
	 *
	 * @param int $after Last post id that is done.
	 * @return array{0:array<int,array{target:string,space_id:int,author:int}>,1:int} Plan by media id, and the last post id (0 = no more).
	 */
	private function plan_photos( int $after ): array {
		global $wpdb;

		$select = "SELECT id, user_id, status, privacy, members_only, space_id, media_ids, link_meta
			   FROM {$wpdb->prefix}bn_posts
			  WHERE ( privacy <> 'public' OR space_id > 0 OR members_only = 1 OR status IN ( 'draft', 'scheduled', 'pending', 'deleted' )
			          OR user_id IN ( SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = 'bn_account_private' AND meta_value = '1' ) )
			    AND media_ids IS NOT NULL AND media_ids <> '' AND media_ids <> '[]'";
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- $select and the placeholder list are built here; every value is bound.
		$batch = (array) $wpdb->get_results( $wpdb->prepare( "{$select} AND id > %d ORDER BY id ASC LIMIT %d", $after, self::CHUNK ), ARRAY_A );
		if ( ! $batch ) {
			return array( array(), 0 );
		}
		$last  = (int) end( $batch )['id'];
		$count = count( $batch );
		$files = array();
		foreach ( $batch as $post ) {
			$files += array_flip( self::media_of( $post ) );
		}
		$posts = array_column( $batch, null, 'id' );
		foreach ( array_chunk( array_keys( $files ), self::CHUNK ) as $ids ) {
			$in     = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$posts += array_column( (array) $wpdb->get_results( $wpdb->prepare( "{$select} AND id IN ( SELECT post_id FROM {$wpdb->prefix}bn_post_media WHERE media_id IN ( {$in} ) )", ...$ids ), ARRAY_A ), null, 'id' );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
		ksort( $posts );
		$this->result['posts'] += $count;

		$plan = array();
		$done = array();
		foreach ( $posts as $post_id => $post ) {
			$author   = (int) $post['user_id'];
			$space_id = (int) $post['space_id'];
			$target   = WPMediaVerseBridge::media_privacy_for_post( (string) $post['privacy'], $space_id, $author, ! empty( $post['members_only'] ) );
			// Not published yet, or taken down, so only its author may open its files. A card its media source
			// withdrew is a draft too, and comes back with the file.
			$unpublished = in_array( $post['status'], array( 'draft', 'scheduled', 'pending', 'deleted' ), true )
				&& ! str_contains( (string) $post['link_meta'], '"media_withdrawn"' );
			if ( $unpublished ) {
				$target = 'private';
			}
			foreach ( self::media_of( $post ) as $media_id ) {
				if ( ! isset( $files[ $media_id ] ) || isset( $done[ $media_id ] ) ) {
					continue;
				}
				if ( $post_id <= $after ) {
					$done[ $media_id ] = true; // Settled in an earlier batch.
					continue;
				}
				if ( 'public' === $target // Nothing can be wider than public.
					|| WPMediaVerseBridge::owned_by_other( $media_id, $author )
					|| ( $unpublished && WPMediaVerseBridge::shown_elsewhere( $media_id, $author ) ) ) {
					continue;
				}
				if ( isset( $plan[ $media_id ] ) && (string) call_user_func( self::MORE_RESTRICTIVE, $plan[ $media_id ]['target'], $target ) === $plan[ $media_id ]['target'] ) {
					continue;
				}
				$plan[ $media_id ] = array(
					'target'   => $target,
					'space_id' => $space_id,
					'author'   => $author,
				);
			}
		}

		return array( $plan, $last );
	}

	/**
	 * The media ids a post row carries.
	 *
	 * @param array<string,mixed> $post Row with media_ids.
	 * @return int[]
	 */
	private static function media_of( array $post ): array {
		$ids = json_decode( (string) $post['media_ids'], true );

		return is_array( $ids ) ? array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) : array();
	}

	/**
	 * What each posted document in the next batch should be stored at. A document post keeps its file in link_meta.
	 *
	 * A document in several posts takes the smallest audience among them, as photos do.
	 *
	 * @param int $after Last post id that is done.
	 * @return array{0:array<int,array{target:string,space_id:int,author:int}>,1:int} Plan by document id, and the last post id (0 = no more).
	 */
	private function plan_documents( int $after ): array {
		global $wpdb;

		$select = "SELECT id, user_id, status, privacy, members_only, space_id, link_meta FROM {$wpdb->prefix}bn_posts
			  WHERE type = 'document' AND status IN ( 'published', 'draft', 'scheduled', 'pending', 'deleted' )";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$batch = (array) $wpdb->get_results( $wpdb->prepare( "{$select} AND id > %d ORDER BY id ASC LIMIT %d", $after, self::CHUNK ), ARRAY_A );
		$plan  = array();
		$seen  = array();
		foreach ( $batch as $row ) {
			++$this->result['posts'];
			$author = (int) $row['user_id'];
			$doc_id = self::document_of( $row );
			if ( $doc_id <= 0 || isset( $seen[ $doc_id ] ) || WPMediaVerseBridge::owned_by_other( $doc_id, $author ) ) {
				continue;
			}
			$seen[ $doc_id ] = true;
			// One that is also in a space's Files answers to that space (see narrow_space_drive()).
			if ( WPMediaVerseBridge::lives_in_space_files( $doc_id ) || WPMediaVerseBridge::linked_to_open_space( $doc_id ) ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$posts = (array) $wpdb->get_results( $wpdb->prepare( "{$select} AND user_id = %d AND JSON_VALID( link_meta ) AND JSON_EXTRACT( link_meta, '$.doc_id' ) = %d ORDER BY id ASC", $author, $doc_id ), ARRAY_A );
			if ( $posts && (int) $posts[0]['id'] <= $after ) {
				continue; // Settled in an earlier batch.
			}
			$target = '';
			foreach ( $posts as $post ) {
				if ( self::document_of( $post ) <= 0 ) {
					continue;
				}
				$asks = 'private';
				if ( 'published' === $post['status'] ) {
					$asks = WPMediaVerseBridge::document_privacy_for_post( (string) $post['privacy'], (int) $post['space_id'], $author, ! empty( $post['members_only'] ) );
				} elseif ( WPMediaVerseBridge::shown_elsewhere( $doc_id, $author ) ) {
					continue;
				}
				if ( '' === $target || '' !== WPMediaVerseBridge::settle_level( $target, $asks ) ) {
					$target = $asks;
				}
			}
			if ( '' !== $target ) {
				$plan[ $doc_id ] = array(
					'target'   => $target,
					'space_id' => 0,
					'author'   => $author,
				);
			}
		}

		return array( $plan, $batch ? (int) end( $batch )['id'] : 0 );
	}

	/**
	 * The document a post carries, 0 for none or one withdrawn with its file.
	 *
	 * @param array<string,mixed> $post Row with link_meta.
	 * @return int
	 */
	private static function document_of( array $post ): int {
		$meta = json_decode( (string) $post['link_meta'], true );

		return is_array( $meta ) && ! isset( $meta['media_withdrawn'] ) ? (int) ( $meta['doc_id'] ?? 0 ) : 0;
	}

	/**
	 * Close the files put straight into the next members-only spaces: they have no post to follow.
	 *
	 * @param bool $dry_run Report without writing.
	 * @param int  $after   Last space id that is done.
	 * @return int Last space id of this batch, 0 when there are no more.
	 */
	private function narrow_spaces( bool $dry_run, int $after ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$space_ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}bn_spaces WHERE id > %d ORDER BY id ASC LIMIT %d", $after, 20 ) ) );
		foreach ( $space_ids as $id ) {
			foreach ( WPMediaVerseBridge::narrow_space_drive( $id, $dry_run, $this->levels ) as $closed ) {
				$this->changed( sprintf( 'media #%d: %s -> %s, in space %d', $closed['id'], $closed['from'], $closed['to'], $id ) );
				if ( $dry_run ) {
					$this->levels[ $closed['id'] ] = $closed['to'];
				} else {
					$this->log_change( $closed['id'], $closed['from'], $closed['to'], $id );
				}
			}
		}

		return $space_ids ? (int) end( $space_ids ) : 0;
	}

	/**
	 * Write one repaired file to the moderation log, so the owner can see what changed.
	 *
	 * @param int    $media_id File.
	 * @param string $from     Level it had.
	 * @param string $to       Level it has now.
	 * @param int    $space_id Space whose members can still open it, when the caller knows.
	 * @return void
	 */
	private function log_change( int $media_id, string $from, string $to, int $space_id = 0 ): void {
		$repo = \BuddyNext\Media\MediaClient::repo();
		if ( 0 === $space_id && 'space' === $to ) {
			$space_id = (int) $repo->get( $media_id, 'drive_id' );
		} elseif ( 0 === $space_id && 'private' === $to && 'document' === (string) $repo->get( $media_id, 'media_type' ) ) {
			// A private document in a space post is open to that space's members through its link.
			$spaces   = array_unique( array_map( 'intval', array_column( buddynext_service( 'post_service' )->document_posts( (int) $repo->get( $media_id, 'post_author' ), $media_id ), 'space_id' ) ) );
			$space_id = 1 === count( $spaces ) ? (int) reset( $spaces ) : 0;
		}
		$space = $space_id > 0 ? buddynext_service( 'spaces' )->get( $space_id ) : null;

		// "Public", not the picker's "Public: anyone can see".
		$short = static function ( string $level ): string {
			$name = array( '\\WPMediaVerse\\Core\\TemplateHelpers', 'privacy_label' );

			return 'private' === $level ? __( 'only its author', 'buddynext' ) : trim( explode( ':', is_callable( $name ) ? (string) call_user_func( $name, $level ) : $level )[0] );
		};
		$from  = $short( $from );
		/* translators: %s: space name. */
		$to = null !== $space ? sprintf( __( 'the members of %s', 'buddynext' ), $space['name'] ) : $short( $to );
		( new \BuddyNext\Moderation\ModerationLogService() )->log(
			0,
			'close_file',
			array(
				'object_type' => 'media',
				'object_id'   => $media_id,
				/* translators: 1: old privacy level, 2: new privacy level. */
				'note'        => sprintf( __( 'Changed from %1$s to %2$s to match its post or space.', 'buddynext' ), $from, $to ),
			)
		);
	}

	/**
	 * Reconcile a single media row.
	 *
	 * `space` is the case that needs more than a privacy write. The engine honours
	 * it only when the file sits on that space's drive; on a personal drive it
	 * resolves to private, which would tighten correctly but hide the photo from
	 * the very space it was posted in. So the file is moved to the space drive
	 * first — and only when its AUTHOR may still contribute there, asked through
	 * the same access filter MediaVerse itself uses, so this cannot file a member's
	 * media into a space they have since left.
	 *
	 * When the move is not possible the privacy still tightens to `private`, which
	 * fails closed: the author keeps their file, nobody else can read it, and the
	 * leak is shut either way.
	 *
	 * @param object $repo     MediaVerse media repository.
	 * @param int    $media_id Media row.
	 * @param string $target   Privacy the post implies.
	 * @param int    $space_id Space the post belongs to (0 = none).
	 * @param int    $author   Post author.
	 * @param bool   $dry_run  Report without writing.
	 * @return array{state:string,message:string}
	 */
	private function reconcile_one( $repo, int $media_id, string $target, int $space_id, int $author, bool $dry_run ): array {
		if ( ! method_exists( $repo, 'exists' ) || ! $repo->exists( $media_id ) ) {
			return array(
				'state'   => 'skip',
				'message' => sprintf( 'media #%d: no row in the media index (deleted?).', $media_id ),
			);
		}

		$current    = $this->levels[ $media_id ] ?? (string) $repo->get( $media_id, 'privacy' );
		$drive_type = (string) $repo->get( $media_id, 'drive_type' );
		$drive_id   = (int) $repo->get( $media_id, 'drive_id' );

		$needs_move = 'space' === $target && $space_id > 0
			&& ( 'space' !== $drive_type || $drive_id !== $space_id );

		if ( $current === $target && ! $needs_move ) {
			return array(
				'state'   => 'correct',
				'message' => '',
			);
		}

		$move_to_space = false;
		if ( $needs_move ) {
			$level = (string) apply_filters( 'mvs_document_drive_access', 'none', 'space', $space_id, $author );
			if ( in_array( $level, array( 'write', 'own' ), true ) ) {
				$move_to_space = true;
			} else {
				// The author cannot contribute to that space any more, so the file
				// cannot live on its drive. Fail closed rather than leave it readable.
				$target = 'private';
			}
		}

		// Only ever narrower. A file already tighter than its post is left alone.
		// One held by a different crowd (followers on a connections post) is made
		// private, unless it is on its way into the post's space, which MediaVerse
		// moves and levels itself.
		$settle = WPMediaVerseBridge::settle_level( $current, $target );
		if ( '' === $settle && ( $current !== $target || ! $move_to_space ) ) {
			return array(
				'state'   => 'correct',
				'message' => '',
			);
		}
		if ( 'private' === $settle && ! $move_to_space ) {
			$target = 'private';
		}

		if ( $dry_run ) {
			if ( WPMediaVerseBridge::album_decides( $media_id ) ) {
				return array(
					'state'   => 'correct',
					'message' => '',
				);
			}
			$this->levels[ $media_id ] = $target;
		} else {
			// MediaVerse's own writers: the drive move, then its privacy setter, so
			// an album still decides for its photos and a chat file stays locked.
			$stored = WPMediaVerseBridge::apply_media_privacy( $media_id, $target, $move_to_space ? $space_id : 0 );
			if ( 'album' === $stored ) {
				return array(
					'state'   => 'correct',
					'message' => '',
				);
			}
			$target = '' !== $stored ? $stored : $target; // What it holds now, not what was asked.
			$this->log_change( $media_id, $current, $target );
		}

		return array(
			'state'   => 'changed',
			'message' => sprintf(
				'media #%d: %s -> %s%s',
				$media_id,
				'' !== $current ? $current : '(none)',
				$target,
				$move_to_space ? sprintf( ', moved to the space %d drive', $space_id ) : ''
			),
		);
	}
}
