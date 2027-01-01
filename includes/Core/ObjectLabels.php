<?php
/**
 * Human-readable labels for moderation objects.
 *
 * @package BuddyNext\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Core;

/**
 * Resolves a (object_type, object_id) pair to something a moderator can act on.
 *
 * The member side of this problem was solved once, in buddynext_member_label():
 * an admin table's identity column has to say WHO, and a bare "#409" says
 * nothing. The OBJECT side was never swept, so two moderation surfaces printed
 * the raw pair — the report queue rendered "User #519" (the moderator has to
 * decide whether to strike or suspend that person, with no name to judge), and
 * the moderation log rendered "post #4046" for a post that no longer exists,
 * indistinguishable from one that does.
 *
 * That second half became load-bearing when bn_mod_log stopped being deleted
 * alongside its target (Basecamp 10233672699): audit rows now deliberately
 * outlive their objects, so "this target is gone" is information the log has to
 * carry rather than imply.
 *
 * Honesty rule: this NEVER claims a target is deleted for a type BuddyNext
 * cannot check. Messages live in the WPMediaVerse engine and the moderation
 * layer is extensible (buddynext_content_removal_handled lets an add-on claim
 * its own object type), so an unrecognised type is labelled without any
 * existence claim, and the buddynext_object_label filter lets whoever owns that
 * type answer properly.
 *
 * @since 1.1.6
 */
final class ObjectLabels {

	/**
	 * The kinds a report queue can be narrowed to, for wp-admin and Community Admin alike.
	 *
	 * @since 1.3.6
	 *
	 * @return array<string,string> Object type => plural label.
	 */
	public static function report_type_labels(): array {
		$labels = array(
			'post'    => __( 'Posts', 'buddynext' ),
			'comment' => __( 'Comments', 'buddynext' ),
			'user'    => __( 'Members', 'buddynext' ),
			'space'   => __( 'Spaces', 'buddynext' ),
		);
		if ( \BuddyNext\Media\MediaClient::available() ) {
			$labels['message'] = __( 'Messages', 'buddynext' );
			$labels['media']   = __( 'Media', 'buddynext' );
		}

		return $labels;
	}

	/**
	 * Resolved existence, keyed "type:id". True = alive, false = gone.
	 *
	 * @var array<string, bool>
	 */
	private static array $exists = array();

	/**
	 * Resolved display names for types that have one, keyed "type:id".
	 *
	 * @var array<string, string>
	 */
	private static array $names = array();

	/**
	 * Types this plugin owns and can therefore make an existence claim about.
	 *
	 * Each maps to its table and, where the type has a human name worth showing
	 * instead of an id, the column holding it.
	 *
	 * @var array<string, array{table:string, name_column:?string}>
	 */
	private const OWNED = array(
		'post'    => array(
			'table'       => 'bn_posts',
			'name_column' => null,
		),
		'comment' => array(
			'table'       => 'bn_comments',
			'name_column' => null,
		),
		'space'   => array(
			'table'       => 'bn_spaces',
			'name_column' => 'name',
		),
	);

	/**
	 * Resolve one object to a label.
	 *
	 * @param string $object_type Object type slug.
	 * @param int    $object_id   Object id.
	 * @return string Plain text; callers still escape at output.
	 */
	public static function label( string $object_type, int $object_id ): string {
		$object_type = sanitize_key( $object_type );

		if ( '' === $object_type || $object_id <= 0 ) {
			return "\u{2014}";
		}

		// A reported "user" IS a member, so it gets the member vocabulary rather
		// than a second, subtly different one.
		if ( 'user' === $object_type ) {
			$label = buddynext_member_label( $object_id );
		} elseif ( isset( self::OWNED[ $object_type ] ) ) {
			$label = self::owned_label( $object_type, $object_id );
		} elseif ( 'appeal' === $object_type ) {
			/* translators: %d: appeal id */
			$label = sprintf( __( 'Appeal #%d', 'buddynext' ), $object_id );
		} else {
			// Not ours to judge. Name it, claim nothing about whether it lives.
			$label = sprintf( '%s #%d', ucfirst( $object_type ), $object_id );
		}

		/**
		 * Filters the label for a moderation object.
		 *
		 * An extension that claims an object type through
		 * buddynext_content_removal_handled should also name it here, or its
		 * reports and log rows show a bare "Thing #12" to the moderator.
		 *
		 * @since 1.1.6
		 *
		 * @param string $label       Resolved label.
		 * @param string $object_type Object type slug.
		 * @param int    $object_id   Object id.
		 */
		return (string) apply_filters( 'buddynext_object_label', $label, $object_type, $object_id );
	}

	/**
	 * Whether an object still exists, when BuddyNext is in a position to know.
	 *
	 * Returns null for a type this plugin does not own (a message, or a type an
	 * add-on claimed), because "I cannot check" and "it is gone" are different
	 * answers and a caller must not treat them alike.
	 *
	 * @since 1.1.6
	 *
	 * @param string $object_type Object type slug.
	 * @param int    $object_id   Object id.
	 * @return bool|null True alive, false gone, null unknowable.
	 */
	public static function exists( string $object_type, int $object_id ): ?bool {
		$object_type = sanitize_key( $object_type );

		if ( '' === $object_type || $object_id <= 0 ) {
			return null;
		}

		if ( 'user' === $object_type ) {
			return (bool) get_userdata( $object_id );
		}

		$key = $object_type . ':' . $object_id;

		if ( ! isset( self::OWNED[ $object_type ] ) ) {
			if ( array_key_exists( $key, self::$exists ) ) {
				return ! empty( self::$exists[ $key ] );
			}

			/**
			 * Lets the plugin that owns an object type say whether one exists.
			 *
			 * BuddyNext can only vouch for its own types. A partner that owns
			 * another (WPMediaVerse: 'message', 'media') answers here so a report,
			 * reaction or comment aimed at an id that does not exist is refused
			 * instead of writing a row about nothing. Leave it null when the type
			 * is not yours: "cannot tell" must not be read as "gone".
			 *
			 * @since 1.2.5
			 *
			 * @param bool|null $exists      Null when nobody has answered.
			 * @param string    $object_type Object type slug.
			 * @param int       $object_id   Object id.
			 */
			$answer = apply_filters( 'buddynext_object_exists', null, $object_type, $object_id );
			if ( null === $answer ) {
				return null;
			}

			self::$exists[ $key ] = (bool) $answer;

			return (bool) $answer;
		}

		if ( ! array_key_exists( $key, self::$exists ) ) {
			self::prime( array( array( $object_type, $object_id ) ) );
		}

		return ! empty( self::$exists[ $key ] );
	}

	/**
	 * Label an object this plugin owns, tombstoning it when it is gone.
	 *
	 * @param string $object_type Object type slug.
	 * @param int    $object_id   Object id.
	 * @return string
	 */
	private static function owned_label( string $object_type, int $object_id ): string {
		$key = $object_type . ':' . $object_id;

		if ( ! array_key_exists( $key, self::$exists ) ) {
			self::prime( array( array( $object_type, $object_id ) ) );
		}

		$alive = ! empty( self::$exists[ $key ] );
		$name  = (string) ( self::$names[ $key ] ?? '' );

		if ( ! $alive ) {
			return self::deleted_label( $object_type, $object_id );
		}

		if ( '' !== $name ) {
			return $name;
		}

		return sprintf( '%s #%d', ucfirst( $object_type ), $object_id );
	}

	/**
	 * The tombstone wording, matching buddynext_member_label()'s shape.
	 *
	 * The id stays in parentheses because it is the only handle a moderator has
	 * left for chasing the row once the object is gone.
	 *
	 * @param string $object_type Object type slug.
	 * @param int    $object_id   Object id.
	 * @return string
	 */
	private static function deleted_label( string $object_type, int $object_id ): string {
		switch ( $object_type ) {
			case 'post':
				/* translators: %d: id of a post that no longer exists. */
				return sprintf( __( 'Deleted post (#%d)', 'buddynext' ), $object_id );
			case 'comment':
				/* translators: %d: id of a comment that no longer exists. */
				return sprintf( __( 'Deleted comment (#%d)', 'buddynext' ), $object_id );
			case 'space':
				/* translators: %d: id of a space that no longer exists. */
				return sprintf( __( 'Deleted space (#%d)', 'buddynext' ), $object_id );
		}

		/* translators: 1: object type, 2: id of an object that no longer exists. */
		return sprintf( __( 'Deleted %1$s (#%2$d)', 'buddynext' ), $object_type, $object_id );
	}

	/**
	 * Resolve a whole page of objects up front.
	 *
	 * One query per TYPE rather than one per row. A moderation queue renders up
	 * to a page of reports, and resolving each as it is printed is the N+1 the
	 * big-site rules exist to prevent.
	 *
	 * @param array<int, array{0:string, 1:int}> $pairs List of [ type, id ].
	 * @return void
	 */
	public static function prime( array $pairs ): void {
		global $wpdb;

		$by_type  = array();
		$partner  = array();
		$user_ids = array();

		foreach ( $pairs as $pair ) {
			$type = sanitize_key( (string) ( $pair[0] ?? '' ) );
			$id   = (int) ( $pair[1] ?? 0 );

			if ( '' === $type || $id <= 0 ) {
				continue;
			}

			if ( 'user' === $type ) {
				$user_ids[] = $id;
				continue;
			}

			if ( array_key_exists( $type . ':' . $id, self::$exists ) ) {
				continue;
			}

			if ( isset( self::OWNED[ $type ] ) ) {
				$by_type[ $type ][] = $id;
			} else {
				$partner[ $type ][] = $id;
			}
		}

		// Prime WordPress' own user cache so buddynext_member_label()'s
		// get_userdata() calls do not each hit the database.
		if ( ! empty( $user_ids ) ) {
			\BuddyNext\Profile\AvatarService::prime( array_values( array_unique( $user_ids ) ) );
		}

		foreach ( $partner as $type => $ids ) {
			/**
			 * Asks the plugin that owns an object type to resolve a whole page of ids at once.
			 *
			 * The batch half of buddynext_object_exists: an answerer registered with
			 * ObjectLabels::answer_for() reads every id in one query and the answers are
			 * kept for the request, so the per-id exists() calls that follow never query.
			 *
			 * @since 1.3.1
			 *
			 * @param string $type Object type slug.
			 * @param int[]  $ids  Ids not yet resolved in this request.
			 */
			do_action( 'buddynext_object_exists_prime', $type, array_values( array_unique( $ids ) ) );
		}

		foreach ( $by_type as $type => $ids ) {
			$ids = array_values( array_unique( $ids ) );

			$table       = $wpdb->prefix . self::OWNED[ $type ]['table'];
			$name_column = self::OWNED[ $type ]['name_column'];
			$columns     = null === $name_column ? 'id' : 'id, `' . $name_column . '` AS label';

			$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $columns and $table come from the OWNED map (never user input); $placeholders is a counted "%d, ..." list and every id is bound.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT {$columns} FROM {$table} WHERE id IN ( {$placeholders} )",
					...$ids
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

			// Absent ids are recorded as gone, so a second look does not re-query.
			foreach ( $ids as $id ) {
				self::$exists[ $type . ':' . $id ] = false;
			}

			foreach ( (array) $rows as $row ) {
				$key                  = $type . ':' . (int) $row['id'];
				self::$exists[ $key ] = true;
				if ( isset( $row['label'] ) ) {
					self::$names[ $key ] = (string) $row['label'];
				}
			}
		}
	}

	/**
	 * A short, plain-text first line of the reported content, so a moderator can
	 * judge a row without opening every item. Returns '' for types with no text
	 * body (a reported member, a media-only post), where the caller falls back to
	 * the type label. Mirrors object_author()'s per-type lookup (card 10297106255).
	 *
	 * @param string $object_type Reported object type.
	 * @param int    $object_id   Reported object ID.
	 * @return string Truncated, tag-stripped first line, or '' when none.
	 */
	public static function excerpt( string $object_type, int $object_id ): string {
		if ( $object_id <= 0 ) {
			return '';
		}
		global $wpdb;
		$content = '';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One row per rendered report; prepared.
		if ( 'message' === $object_type ) {
			// The reported words in full, because there is no link into a private
			// conversation (view_url() below). A photo or voice note may have none.
			$message = \BuddyNext\Media\MediaClient::reported_message( $object_id );
			if ( null === $message ) {
				return '';
			}
			if ( $message['deleted'] && '' === trim( $message['content'] ) ) {
				return __( 'Message withdrawn by the sender, its text is no longer stored', 'buddynext' ); // Unsend erases the words.
			}
			$content = '' !== trim( $message['content'] ) ? $message['content'] : __( 'Message without text', 'buddynext' );
			if ( $message['earlier'] ) {
				/* translators: 1: message text, 2: its wording before each edit. */
				$content = sprintf( __( '%1$s (edited, before: %2$s)', 'buddynext' ), $content, implode( ' / ', $message['earlier'] ) );
			}
			/* translators: %s: message text. */
			return $message['deleted'] ? sprintf( __( '%s (deleted by the sender)', 'buddynext' ), $content ) : $content;
		}
		if ( 'media' === $object_type ) {
			$repo    = \BuddyNext\Media\MediaClient::repo();
			$content = is_object( $repo ) ? (string) $repo->get( $object_id, 'title' ) : '';
		}
		if ( 'post' === $object_type ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT content, type, JSON_UNQUOTE( JSON_EXTRACT( link_meta, '$.title' ) ) AS title FROM {$wpdb->prefix}bn_posts WHERE id = %d", $object_id ), ARRAY_A );
			// A bridged card (discussion, event, job ...) stores boilerplate content
			// ("started a discussion") and its real title in link_meta.
			$content = ! empty( $row['title'] ) && 'null' !== $row['title'] ? (string) $row['title'] : buddynext_member_text( 'post', $object_id, (string) ( $row['content'] ?? '' ) );
			if ( '' === trim( $content ) && 'photo' === ( $row['type'] ?? '' ) ) {
				$content = __( 'Photo post', 'buddynext' );
			}
		} elseif ( 'comment' === $object_type ) {
			$content = buddynext_member_text( 'comment', $object_id, (string) $wpdb->get_var( $wpdb->prepare( "SELECT content FROM {$wpdb->prefix}bn_comments WHERE id = %d", $object_id ) ) );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( '' === $content ) {
			return '';
		}
		$content = trim( (string) preg_replace( '/\s+/', ' ', $content ) );
		if ( '' === $content ) {
			return '';
		}
		return (string) \BuddyNext\Support\Text::trim_width( $content, 80, '…' );
	}

	/**
	 * Resolve a front-end URL for the reported object so a moderator can open
	 * and review the actual content (post permalink, the comment's parent post,
	 * or the reported member's profile). Returns '' when no URL applies.
	 *
	 * Reports carry five object types (post, comment, user, space, message - see
	 * ModerationService). This handled three, and the other two fell through to the
	 * empty case, so the "View content" link was suppressed with no indication that
	 * anything was missing. A moderator asked to judge a reported SPACE had no way
	 * to open it short of guessing the URL or searching by name.
	 *
	 * @param string $object_type Reported object type (post|comment|user|space|message).
	 * @param int    $object_id   Reported object ID.
	 * @return string Front-end URL, or '' when the type has no viewable page.
	 */
	public static function view_url( string $object_type, int $object_id ): string {
		if ( $object_id <= 0 ) {
			return '';
		}

		if ( 'post' === $object_type ) {
			return PageRouter::post_url( $object_id );
		}
		if ( 'user' === $object_type ) {
			return PageRouter::profile_url( $object_id );
		}
		if ( 'space' === $object_type ) {
			return PageRouter::space_url( $object_id );
		}
		if ( 'comment' === $object_type ) {
			global $wpdb;
			// A comment has no standalone page — deep-link to its parent post.
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One row per rendered report; prepared.
			$post_id = (int) $wpdb->get_var(
				$wpdb->prepare( "SELECT object_id FROM {$wpdb->prefix}bn_comments WHERE id = %d AND object_type = 'post'", $object_id )
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return $post_id > 0 ? PageRouter::post_url( $post_id ) : '';
		}

		if ( 'media' === $object_type ) {
			$repo = \BuddyNext\Media\MediaClient::repo();
			return is_object( $repo ) && method_exists( $repo, 'get_permalink' ) ? (string) $repo->get_permalink( $object_id ) : '';
		}

		// 'message' returns '' deliberately, and this is the one type where that is
		// the right answer rather than an oversight. A reported DM has no page a
		// moderator can open, and manufacturing one would expose a private
		// conversation - including the half the reporter did not report - to anyone
		// with the moderation screen. The queue already shows the reported message's
		// excerpt inline, which is the part that was actually reported.
		return '';
	}

	/**
	 * The words on the link view_url() opens, naming what was reported.
	 *
	 * @param string $object_type Reported object type (post|comment|user|space|message).
	 * @return string Translated link text.
	 */
	public static function view_label( string $object_type ): string {
		switch ( $object_type ) {
			case 'user':
				return __( 'View reported member', 'buddynext' );
			case 'post':
				return __( 'View reported post', 'buddynext' );
			case 'comment':
				return __( 'View reported comment', 'buddynext' );
			case 'space':
				return __( 'View reported space', 'buddynext' );
			case 'media':
				return __( 'View reported media', 'buddynext' );
			default:
				return __( 'View reported item', 'buddynext' );
		}
	}

	/**
	 * Answer buddynext_object_exists for one partner type, batched.
	 *
	 * The owner of a type gives one lookup: ids in, the ids that exist out, or null
	 * when it cannot tell (its plugin is off, its table is missing, the read failed).
	 * prime() then resolves a whole page with one call, and a lone exists() call
	 * (a report, a comment) still gets an answer. A type already answered by another
	 * listener is left alone.
	 *
	 * @since 1.3.1
	 *
	 * @param string                        $type   Object type slug.
	 * @param callable(int[]): (int[]|null) $lookup Existing ids among those given, or null for "cannot tell".
	 * @return void
	 */
	public static function answer_for( string $type, callable $lookup ): void {
		add_action(
			'buddynext_object_exists_prime',
			static function ( $primed_type, $ids ) use ( $type, $lookup ): void {
				if ( $type !== $primed_type ) {
					return;
				}
				// Ids another listener already answered are not read twice.
				$ids = array_values( array_filter( array_map( 'intval', (array) $ids ), static fn( int $id ): bool => ! array_key_exists( $type . ':' . $id, self::$exists ) ) );
				if ( ! $ids ) {
					return;
				}
				$found = $lookup( $ids );
				if ( null === $found ) {
					return;
				}
				$found = array_flip( array_map( 'intval', $found ) );
				foreach ( $ids as $id ) {
					self::$exists[ $type . ':' . $id ] = isset( $found[ $id ] );
				}
			},
			10,
			2
		);

		add_filter(
			'buddynext_object_exists',
			static function ( $exists, $object_type, $object_id ) use ( $type, $lookup ) {
				if ( $type !== $object_type || null !== $exists ) {
					return $exists;
				}
				$found = $lookup( array( (int) $object_id ) );

				return null === $found ? $exists : in_array( (int) $object_id, array_map( 'intval', $found ), true );
			},
			10,
			3
		);
	}

	/**
	 * The ids among those given that are WordPress posts of one post type, in one query.
	 *
	 * The answer_for() lookup for a partner type stored as a WordPress post (a job, a
	 * listing). Any status counts as existing: a trashed or drafted item is its owner's
	 * status change to handle, not a delete.
	 *
	 * @since 1.3.1
	 *
	 * @param int[]  $ids       Post ids.
	 * @param string $post_type Post type the ids must have.
	 * @return int[]
	 */
	public static function existing_post_ids( array $ids, string $post_type ): array {
		global $wpdb;

		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}

		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders is a counted "%d, ..." list and every value is bound.
		$found = $wpdb->get_col(
			$wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND ID IN ( {$placeholders} )", $post_type, ...$ids )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		return array_map( 'intval', (array) $found );
	}

	/**
	 * Drop the per-request cache. Test seam.
	 *
	 * @return void
	 */
	public static function flush(): void {
		self::$exists = array();
		self::$names  = array();
	}
}
