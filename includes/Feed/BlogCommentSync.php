<?php
/**
 * Two-way comment sync between a published post and its feed card.
 *
 * A member publishes an article, it appears in the feed, and the conversation
 * then splits in two: replies under the blog post and replies under the feed
 * card, neither aware of the other. On a platform people came to for blogging
 * that is the wrong outcome - it is one article and it should have one
 * discussion, wherever a member happens to be standing.
 *
 * So a comment left on the post shows up under the card, and a comment left on
 * the card shows up under the post. The pair then stays one comment: an edit,
 * a reply, a takedown or a moderation decision on either side reaches the other.
 * On the post a WordPress moderation status (held, spam, trash) hides the card
 * copy until it is approved again; a permanent delete removes it. On the card an
 * edit rewrites the post copy and a delete moves it to the trash.
 *
 * The mechanism is the one the Jetonomy forum bridge already uses for
 * discussion cards: `bn_comments.sync_reply_id` holds the paired id, resolved
 * forward with get_sync_reply_id() and backward with find_by_sync_reply_id(),
 * so no second mapping table is needed and either direction can find its twin.
 *
 * @package BuddyNext\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Feed;

use BuddyNext\Comments\CommentService;
use BuddyNext\Contracts\ListenerInterface;

/**
 * Mirrors comments between a WordPress post and its BuddyNext feed card.
 */
class BlogCommentSync implements ListenerInterface {

	/**
	 * Non-persistent cache group: a per-request memo, never shared across requests.
	 */
	private const REQUEST_CACHE_GROUP = 'buddynext_request';

	/**
	 * Re-entrancy guard.
	 *
	 * Each direction of the sync fires the hook the OTHER direction listens on:
	 * inserting a WP comment fires wp_insert_comment, creating a BN comment
	 * fires buddynext_comment_created. Without this flag the first comment
	 * would bounce between the two forever.
	 *
	 * @var bool
	 */
	private static $syncing = false;

	/**
	 * The post a classic form submission (wp_handle_comment_submission()) is for,
	 * until its wp_new_comment() starts. 0 = not a classic submission.
	 *
	 * @var int
	 */
	private static $classic_post = 0;

	/**
	 * Per-request has_card() answers, keyed by post id.
	 *
	 * @var array<int,bool>
	 */
	private static array $card_memo = array();

	/**
	 * Run a write that must not echo back through the sync handlers, and always lift the guard.
	 *
	 * @param callable $write The cross-boundary write.
	 * @return void
	 */
	private static function quiet( callable $write ): void {
		self::$syncing = true;
		try {
			$write();
		} finally {
			self::$syncing = false;
		}
	}

	/**
	 * Register both directions.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'wp_insert_comment', array( $this, 'sync_wp_comment_to_card' ), 10, 2 );
		add_action( 'transition_comment_status', array( $this, 'sync_wp_status_to_card' ), 10, 3 );
		add_action( 'edit_comment', array( $this, 'sync_wp_edit_to_card' ), 10, 1 );
		add_action( 'buddynext_comment_created', array( $this, 'sync_card_comment_to_post' ), 10, 4 );
		add_action( 'buddynext_comment_updated', array( $this, 'sync_card_edit_to_post' ), 10, 1 );
		add_action( 'buddynext_comment_deleted', array( $this, 'sync_card_delete_to_post' ), 10, 1 );
		add_action( 'pre_get_comments', array( $this, 'hide_hidden_commenters' ) );
		add_filter( 'comment_feed_where', array( $this, 'hide_hidden_commenters_in_feed' ), 10, 2 );
		add_filter( 'rest_request_before_callbacks', array( $this, 'hide_hidden_comment_in_rest' ), 10, 3 );
		add_filter( 'the_posts', array( $this, 'prime_hidden_comment_counts' ) );
		add_filter( 'get_comments_number', array( $this, 'visible_comments_number' ), 10, 2 );
		wp_cache_add_non_persistent_groups( array( self::REQUEST_CACHE_GROUP ) );
		// One callback for both write doors that carry the parent before the insert (the classic form refuses instead).
		add_filter( 'preprocess_comment', array( $this, 'unthread_hidden_parent' ) );
		add_filter( 'rest_preprocess_comment', array( $this, 'unthread_hidden_parent' ) );
		add_action( 'pre_comment_on_post', array( $this, 'mark_classic_submission' ) );
		add_filter( 'pre_comment_approved', array( $this, 'guard_post_comment' ), 10, 2 );
	}

	/**
	 * Member comment reads leave out members hidden from the viewer, as the
	 * card's thread does (PrivacyService read rule): on the front end, admin-ajax
	 * and REST (/wp/v2/comments runs the same query). The wp-admin comment
	 * screens are moderation and list everyone; typed comments (reviews, order
	 * notes) keep their own rules.
	 *
	 * A read of one article applies only when it has a card. A wider read (several
	 * posts, a post_parent scope, Recent Comments across the site) applies
	 * outright: checking each post's card would cost more than the filter.
	 *
	 * Set as author__not_in, a query var, so WordPress's comment-query cache is
	 * keyed by it and one viewer's list is never served to another. Cron and
	 * WP-CLI are not a member reading, so they are left alone.
	 *
	 * shortcut: the viewer's hidden list goes inline into the SQL and the cache
	 * key, sized by their blocks plus the site's hidden members; switch to a
	 * comments_clauses subquery (the NOT IN form) if a site hides thousands.
	 *
	 * @param \WP_Comment_Query $query The query, before it runs.
	 * @return void
	 */
	public function hide_hidden_commenters( $query ): void {
		if ( ! $this->is_member_read() ) {
			return;
		}

		$vars = $query->query_vars;
		if ( ! in_array( (string) ( $vars['type'] ?? '' ), array( '', 'all', 'comment', 'comments' ), true ) || ! empty( $vars['type__in'] ) ) {
			return;
		}

		$post_ids = array_values( array_unique( array_filter( array_map( 'intval', array_merge( array( $vars['post_id'] ?? 0 ), (array) ( $vars['post__in'] ?? array() ) ) ) ) ) );
		if ( 1 === count( $post_ids ) && empty( $vars['post_parent'] ) && ! $this->has_card( $post_ids[0] ) ) {
			return;
		}

		$hidden = $this->hidden_commenters();
		if ( array() !== $hidden ) {
			$query->query_vars['author__not_in'] = array_values( array_unique( array_merge( array_map( 'intval', (array) ( $vars['author__not_in'] ?? array() ) ), $hidden ) ) );
		}
	}

	/**
	 * The comment feeds (/comments/feed/ and an article's own feed) build their
	 * SQL without WP_Comment_Query, so they get the same rule here: an article's
	 * feed when it has a card, the site-wide feed outright.
	 *
	 * @param string          $where WHERE clause.
	 * @param \WP_Query|mixed $query The feed query.
	 * @return string
	 */
	public function hide_hidden_commenters_in_feed( $where, $query ) {
		global $wpdb;
		if ( ! $this->is_member_read() ) {
			return $where;
		}
		if ( $query instanceof \WP_Query && $query->is_singular() && ! $this->has_card( (int) ( $query->posts[0]->ID ?? 0 ) ) ) {
			return $where;
		}
		$hidden = $this->hidden_commenters();
		return array() === $hidden ? $where : $where . " AND {$wpdb->comments}.user_id NOT IN ( " . implode( ', ', array_map( 'intval', $hidden ) ) . ' )';
	}

	/**
	 * /wp/v2/comments/<id> reads one comment by id (get_comment(), no query to
	 * filter): a hidden member's comment on a carded article answers exactly as
	 * an id that is not there, for every method.
	 *
	 * @param mixed            $response Response so far.
	 * @param array            $handler  Route handler.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public function hide_hidden_comment_in_rest( $response, $handler, $request ) {
		if ( null !== $response || ! $request instanceof \WP_REST_Request || ! preg_match( '#^/wp/v2/comments/(\d+)$#', $request->get_route(), $m ) || ! $this->is_member_read() ) {
			return $response;
		}
		$comment = get_comment( (int) $m[1] );
		if ( ! $comment instanceof \WP_Comment || (int) $comment->user_id <= 0 || ! $this->has_card( (int) $comment->comment_post_ID )
			|| ! buddynext_service( 'privacy' )->is_hidden_from( (int) $comment->user_id, get_current_user_id() ) ) {
			return $response;
		}
		// Core's own answer for a missing comment id, so the two cannot be told apart.
		return new \WP_Error( 'rest_comment_invalid_id', translate( 'Invalid comment ID.', 'default' ), array( 'status' => 404 ) ); // phpcs:ignore WordPress.WP.I18n.LowLevelTranslationFunction -- core's string, core's domain.
	}

	/**
	 * Prime the hidden comment counts of a loop's articles in one grouped query,
	 * so each "N comments" below costs nothing (visible_comments_number()).
	 *
	 * @param mixed $posts Posts the query found.
	 * @return mixed
	 */
	public function prime_hidden_comment_counts( $posts ) {
		if ( ! is_array( $posts ) || array() === $posts || ! $this->is_member_read() || array() === $this->hidden_commenters() ) {
			return $posts;
		}
		$ids = array();
		foreach ( $posts as $post ) {
			if ( $post instanceof \WP_Post && (int) $post->comment_count > 0 ) {
				$ids[] = (int) $post->ID;
			}
		}
		if ( array() !== $ids ) {
			$this->hidden_comment_counts( $ids );
		}
		return $posts;
	}

	/**
	 * An article's "N comments" leaves out comments by members hidden from the
	 * viewer, as its list does; a total that counted them would tell the member
	 * hidden comments exist. Core's comment_count is site-wide, so this
	 * subtracts per viewer (none for staff or the author: their hidden list is empty).
	 *
	 * @param int|string $count   Core's count.
	 * @param int        $post_id Post.
	 * @return int|string
	 */
	public function visible_comments_number( $count, $post_id ) {
		if ( (int) $count <= 0 || ! $this->is_member_read() || array() === $this->hidden_commenters() ) {
			return $count;
		}
		// shortcut: posts from get_posts() (suppress_filters, so never through the_posts) are not primed and
		// cost one query each; a widget listing many articles should prime them with prime_hidden_comment_counts().
		$hidden = $this->hidden_comment_counts( array( (int) $post_id ) );
		return max( 0, (int) $count - (int) ( $hidden[ (int) $post_id ] ?? 0 ) );
	}

	/**
	 * Approved comments by members hidden from the viewer, per carded article.
	 * Posts already counted this request cost nothing; the rest share one query.
	 *
	 * @param int[] $post_ids Posts.
	 * @return array<int,int> Post id => hidden comments (0 when none or not carded).
	 */
	private function hidden_comment_counts( array $post_ids ): array {
		global $wpdb;
		$key = 'hidden_comment_counts_' . get_current_user_id();
		// cache-ttl-only: a per-request memo in a non-persistent group, gone when the request ends.
		$memo = wp_cache_get( $key, self::REQUEST_CACHE_GROUP );
		$memo = is_array( $memo ) ? $memo : array();
		$todo = array_values( array_diff( array_map( 'intval', $post_ids ), array_keys( $memo ) ) );
		if ( array() === $todo ) {
			return $memo;
		}
		$memo += array_fill_keys( $todo, 0 );

		$hidden = array_map( 'intval', $this->hidden_commenters() );
		$carded = BlogPostListener::carded_where( 'c.comment_post_ID' );
		// Matches core's comment_count: approved, not notes.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $carded is BlogPostListener's prepared fragment; the IN lists are %d placeholders.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.comment_post_ID AS post_id, COUNT(*) AS hidden
				   FROM {$wpdb->comments} c
				  WHERE c.comment_post_ID IN ( " . implode( ', ', array_fill( 0, count( $todo ), '%d' ) ) . " )
				    AND c.comment_approved = '1' AND c.comment_type != 'note'
				    AND c.user_id IN ( " . implode( ', ', array_fill( 0, count( $hidden ), '%d' ) ) . " )
				    AND {$carded}
				  GROUP BY c.comment_post_ID",
				array_merge( $todo, $hidden )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		foreach ( (array) $rows as $row ) {
			$memo[ (int) $row->post_id ] = (int) $row->hidden;
		}
		wp_cache_set( $key, $memo, self::REQUEST_CACHE_GROUP );
		return $memo;
	}

	/**
	 * Is the card refused to this member only because its author is hidden from them?
	 * Any other refusal (a Space they are not in, an audience, a withdrawn card) is not.
	 *
	 * @param int $user_id Member.
	 * @param int $card_id Card.
	 * @return bool
	 */
	private function hidden_author_only( int $user_id, int $card_id ): bool {
		$posts  = buddynext_service( 'post_service' );
		$author = (int) ( $posts->get( $card_id )['user_id'] ?? 0 );
		return $author > 0 && buddynext_service( 'privacy' )->is_hidden_from( $author, $user_id )
			&& null === $posts->visibility_error( $card_id, $user_id, true );
	}

	/**
	 * Is this a member reading? Not the wp-admin moderation screens, cron or WP-CLI.
	 *
	 * @return bool
	 */
	private function is_member_read(): bool {
		return ! ( is_admin() && ! wp_doing_ajax() ) && ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI )
			&& buddynext_is_community_site() && $this->sync_enabled();
	}

	/**
	 * Does this article have a card? Asked several times per page (list, count, feed).
	 *
	 * @param int $post_id Post.
	 * @return bool
	 */
	private function has_card( int $post_id ): bool {
		return self::$card_memo[ $post_id ] ??= $post_id > 0 && $this->card_id_for_post( $post_id ) > 0;
	}

	/**
	 * Members hidden from the current viewer, worked out once per request.
	 *
	 * @return int[]
	 */
	private function hidden_commenters(): array {
		$viewer = get_current_user_id();
		// cache-ttl-only: a per-request memo in a non-persistent group, gone when the request ends.
		$hidden = wp_cache_get( "hidden_commenters_{$viewer}", self::REQUEST_CACHE_GROUP );
		if ( ! is_array( $hidden ) ) {
			$hidden = buddynext_service( 'privacy' )->hidden_member_ids( $viewer );
			wp_cache_set( "hidden_commenters_{$viewer}", $hidden, self::REQUEST_CACHE_GROUP );
		}
		return $hidden;
	}

	/**
	 * Note that a classic form submission (wp-comments-post.php) is under way.
	 *
	 * @param int $post_id Post being commented on.
	 * @return void
	 */
	public function mark_classic_submission( $post_id ): void {
		self::$classic_post = (int) $post_id;
	}

	/**
	 * A reply to a comment whose author is hidden from the replier answers the
	 * way a reply to a missing parent does on that path, so it never tells the
	 * member a hidden account exists.
	 *
	 * Over REST (rest_preprocess_comment) and any direct wp_new_comment()
	 * (preprocess_comment) a missing parent posts, so both a missing and a hidden
	 * parent post the reply unthreaded and answer alike. The classic form refuses
	 * a missing parent before this filter, so there guard_post_comment() gives the
	 * same refusal. A block is refused as a block on every door.
	 *
	 * @param array $commentdata Comment data.
	 * @return array
	 */
	public function unthread_hidden_parent( $commentdata ) {
		$classic            = self::$classic_post > 0 && (int) ( $commentdata['comment_post_ID'] ?? 0 ) === self::$classic_post;
		self::$classic_post = 0;
		if ( $classic ) {
			return $commentdata;
		}
		$parent_id = (int) ( $commentdata['comment_parent'] ?? 0 );
		// REST fills user_id after this filter when the request names no author.
		$user_id = empty( $commentdata['user_id'] ) ? get_current_user_id() : (int) $commentdata['user_id'];
		if ( self::$syncing || $parent_id <= 0 || $user_id <= 0 || ! buddynext_is_community_site() || ! $this->sync_enabled()
			|| ! $this->has_card( (int) ( $commentdata['comment_post_ID'] ?? 0 ) )
		) {
			return $commentdata;
		}
		$parent = get_comment( $parent_id );
		if ( ! $parent instanceof \WP_Comment ) {
			$commentdata['comment_parent'] = 0; // A missing parent answers as a hidden one does.
			return $commentdata;
		}
		$author = (int) $parent->user_id;
		if ( $author > 0 && $author !== $user_id ) {
			$refusal = \BuddyNext\Moderation\InteractionGuard::author_refusal( $user_id, $author );
			if ( is_wp_error( $refusal ) && 'object_not_found' === $refusal->get_error_code() ) {
				$commentdata['comment_parent'] = 0;
			}
		}
		return $commentdata;
	}

	/**
	 * A comment on a post that has a card is an interaction with the card: the
	 * same guard refuses it (blocks either way, a hidden author, a suspension),
	 * and a reply answers to its parent comment's author the same way.
	 *
	 * @param int|string|\WP_Error $approved    Approval status so far.
	 * @param array<string,mixed>  $commentdata Comment data.
	 * @return int|string|\WP_Error
	 */
	public function guard_post_comment( $approved, $commentdata ) {
		$user_id = (int) ( $commentdata['user_id'] ?? 0 );
		$post_id = (int) ( $commentdata['comment_post_ID'] ?? 0 );
		if ( is_wp_error( $approved ) || self::$syncing || $user_id <= 0 || $post_id <= 0 || ! buddynext_is_community_site() || ! $this->sync_enabled() ) {
			return $approved;
		}

		$card_id = $this->card_id_for_post( $post_id );
		if ( $card_id <= 0 ) {
			return $approved;
		}

		$refused = \BuddyNext\Moderation\InteractionGuard::check( $user_id, 'post', $card_id );
		if ( is_wp_error( $refused )
			&& ( in_array( $refused->get_error_code(), array( 'space_banned', 'space_archived' ), true )
				|| ( 'object_not_found' === $refused->get_error_code() && $this->hidden_author_only( $user_id, $card_id ) ) ) ) {
			// A ban or an archived space closes the space, not the site: the comment stays on the article and never reaches the card.
			// The card is hidden from this member only because its author is, and the article is
			// public: refusing would give the hidden state away and close its discussion. What still
			// holds: the member's own suspension and a block with the author.
			$refused = \BuddyNext\Moderation\InteractionGuard::standing_refusal( $user_id, (int) get_post_field( 'post_author', $post_id ) );
		}
		if ( is_wp_error( $refused ) ) {
			return $refused;
		}

		// A reply also answers to its parent comment's author, as on the card thread.
		$parent        = get_comment( (int) ( $commentdata['comment_parent'] ?? 0 ) );
		$parent_author = $parent instanceof \WP_Comment ? (int) $parent->user_id : 0;
		$refusal       = $parent_author > 0 && $parent_author !== $user_id ? \BuddyNext\Moderation\InteractionGuard::author_refusal( $user_id, $parent_author ) : null;
		if ( $refusal instanceof \WP_Error && 'object_not_found' === $refusal->get_error_code() ) {
			// Only the classic form gets here (other paths unthread first): answer exactly as core does a missing parent.
			/** This action is documented in wp-includes/comment.php */
			do_action( 'comment_reply_to_unapproved_comment', $post_id, (int) $parent->comment_ID );
			// Core's own string from core's catalogue, so it reads and translates exactly as core's refusal.
			return new \WP_Error( 'comment_reply_to_unapproved_comment', translate( 'Sorry, replies to unapproved comments are not allowed.', 'default' ), 403 ); // phpcs:ignore WordPress.WP.I18n.LowLevelTranslationFunction -- core's string, core's domain.
		}
		if ( $refusal instanceof \WP_Error ) {
			return new \WP_Error( 'forbidden', __( 'You cannot interact with this content.', 'buddynext' ), array( 'status' => 403 ) );
		}

		return $approved;
	}

	/**
	 * Is mirroring switched on for this request?
	 *
	 * Sync is right for a live conversation and wrong for a bulk replay of one.
	 * A migration importing a post's existing comments onto its card would,
	 * with sync live, mirror every one of them straight back onto the post -
	 * which already has them - and double the thread. The importer switches
	 * this off for the duration of a run, the same way it already suppresses
	 * notification sends and rate limits while replaying history.
	 *
	 * @return bool
	 */
	private function sync_enabled(): bool {
		/**
		 * Filter whether comments mirror between a post and its feed card.
		 *
		 * @param bool $enabled Default true.
		 */
		return (bool) apply_filters( 'buddynext_sync_blog_comments', true );
	}

	/**
	 * A comment on the blog post becomes a comment on its feed card.
	 *
	 * @param int         $comment_id New WP comment id.
	 * @param \WP_Comment $comment    The comment object.
	 * @return void
	 */
	public function sync_wp_comment_to_card( $comment_id, $comment ): void {
		// Switched to another site of a network: the community tables are not there.
		if ( ! buddynext_is_community_site() ) {
			return;
		}
		if ( self::$syncing || ! $this->sync_enabled() || ! $comment instanceof \WP_Comment ) {
			return;
		}

		// Only real, approved, human comments. Pingbacks and trackbacks are not
		// community conversation, and an unapproved or spam comment must never
		// appear in the feed - moderation on the post has to mean something on
		// the card too.
		if ( '1' !== (string) $comment->comment_approved || ( '' !== (string) $comment->comment_type && 'comment' !== (string) $comment->comment_type ) ) {
			return;
		}

		$author_id = (int) $comment->user_id;
		$content   = trim( (string) $comment->comment_content );
		if ( $author_id <= 0 || '' === $content ) {
			return; // A logged-out commenter has no member account to attribute this to.
		}

		$card_id = $this->card_id_for_post( (int) $comment->comment_post_ID );
		if ( $card_id <= 0 ) {
			return; // This post has no feed card - nothing to mirror onto.
		}
		if ( null !== $this->card_copy( (int) $comment_id, $card_id ) ) {
			return; // Already on the card (an approval after an earlier mirror).
		}

		// A reply on the post stays a reply on the card, under the parent's copy.
		$parent    = (int) $comment->comment_parent > 0 ? $this->card_copy( (int) $comment->comment_parent, $card_id ) : null;
		$parent_id = null !== $parent ? (int) $parent['id'] : null;
		self::quiet(
			function () use ( $author_id, $card_id, $comment_id, $content, $parent_id ) {
				$comments = new CommentService();
				// CommentService applies its own permission gate and sanitizes; a
				// WP_Error simply means no mirrored comment.
				// A WordPress comment is markup: converted to plain text once, here.
				$bn_comment_id = $comments->create( $author_id, 'post', $card_id, $content, $parent_id, null, 'html' );
				if ( ! is_wp_error( $bn_comment_id ) && (int) $bn_comment_id > 0 ) {
						$comments->set_sync_reply_id( (int) $bn_comment_id, (int) $comment_id );
				}
			}
		);
	}

	/**
	 * A comment on the feed card becomes a comment on the blog post.
	 *
	 * @param int    $comment_id  New BuddyNext comment id.
	 * @param string $object_type Commented object type.
	 * @param int    $object_id   Commented object id (the feed card).
	 * @param int    $user_id     Comment author.
	 * @return void
	 */
	public function sync_card_comment_to_post( $comment_id, $object_type, $object_id, $user_id ): void {
		if ( self::$syncing || ! $this->sync_enabled() || 'post' !== (string) $object_type ) {
			return;
		}

		$card_id = (int) $object_id;
		$post_id = $this->post_id_for_card( $card_id );
		if ( $post_id <= 0 ) {
			return; // Not an article card.
		}

		$comment = ( new CommentService() )->get( (int) $comment_id );
		$content = null !== $comment ? trim( buddynext_member_text( 'comment', (int) $comment_id, (string) ( $comment['content'] ?? '' ) ) ) : '';
		if ( '' === $content || (int) $user_id <= 0 ) {
			return;
		}

		// Respect the post's own comment status. If the author closed comments
		// on the article, the feed must not reopen them by the back door.
		if ( ! comments_open( $post_id ) ) {
			return;
		}

		$user = get_userdata( (int) $user_id );
		if ( ! $user ) {
			return;
		}

		// A reply on the card stays a reply on the post, under the parent's copy.
		$parent = ! empty( $comment['parent_id'] ) ? $this->post_copy( (int) $comment['parent_id'], $post_id ) : null;

		self::quiet(
			function () use ( $comment_id, $content, $parent, $post_id, $user, $user_id ) {
				// wp_insert_comment() unslashes what it is given, so the text is slashed
				// first or a backslash the member typed would be lost.
				$wp_comment_id = wp_insert_comment(
					wp_slash(
						array(
							'comment_post_ID'      => $post_id,
							'comment_parent'       => null !== $parent ? (int) $parent->comment_ID : 0,
							'user_id'              => (int) $user_id,
							'comment_author'       => $user->display_name,
							'comment_author_email' => $user->user_email,
							// The card's text is plain; the blog's comment is HTML, so it is escaped once here (a typed tag stays text).
							'comment_content'      => buddynext_text_to_html( $content ),
							'comment_type'         => 'comment',
							// Mirrored from a member who already passed the community's own
							// permission gate, so it enters approved rather than sitting in
							// a queue the article author may never look at.
							'comment_approved'     => 1,
						)
					)
				);
				if ( $wp_comment_id ) {
					( new CommentService() )->set_sync_reply_id( (int) $comment_id, (int) $wp_comment_id );
				}
			}
		);
	}

	/**
	 * A moderation decision on the post comment reaches its card copy.
	 *
	 * Held, spam or trash hides the copy (reversible, as it is on the post);
	 * approval shows it again, or mirrors it for the first time when it was held
	 * from the start; a permanent delete takes the copy down for good.
	 *
	 * @param string      $new_status New status: approved, unapproved, spam, trash or delete.
	 * @param string      $old_status Previous status.
	 * @param \WP_Comment $comment    The comment.
	 * @return void
	 */
	public function sync_wp_status_to_card( $new_status, $old_status, $comment ): void {
		unset( $old_status );
		if ( ! buddynext_is_community_site() || self::$syncing || ! $this->sync_enabled() || ! $comment instanceof \WP_Comment ) {
			return;
		}

		$card_id = $this->card_id_for_post( (int) $comment->comment_post_ID );
		if ( $card_id <= 0 ) {
			return;
		}
		$copy = $this->card_copy( (int) $comment->comment_ID, $card_id );

		if ( 'approved' === $new_status ) {
			if ( null === $copy ) {
				$this->sync_wp_comment_to_card( (int) $comment->comment_ID, $comment );
				return;
			}
			$comments = new CommentService();
			self::quiet(
				function () use ( $comment, $comments, $copy ) {
					if ( ! empty( $copy['is_deleted'] ) ) {
						$comments->restore( (int) $copy['id'], (string) $comment->comment_content, 'html' );
					} else {
						$comments->set_hidden( (int) $copy['id'], false );
					}
				}
			);
			return;
		}

		if ( null === $copy || ! empty( $copy['is_deleted'] ) ) {
			return;
		}

		$comments = new CommentService();
		self::quiet(
			function () use ( $comments, $copy, $new_status ) {
				if ( 'delete' === $new_status ) {
						$comments->soft_delete( (int) $copy['id'], 0 );
				} else {
					$comments->set_hidden( (int) $copy['id'], true );
				}
			}
		);
	}

	/**
	 * An edit to the post comment rewrites its card copy.
	 *
	 * Runs as the copy's own author, so CommentService's ownership gate passes and
	 * its content rules (banned words) still apply.
	 *
	 * @param int $comment_id Edited WP comment id.
	 * @return void
	 */
	public function sync_wp_edit_to_card( $comment_id ): void {
		if ( ! buddynext_is_community_site() || self::$syncing || ! $this->sync_enabled() ) {
			return;
		}
		$comment = get_comment( (int) $comment_id );
		if ( ! $comment instanceof \WP_Comment ) {
			return;
		}
		$card_id = $this->card_id_for_post( (int) $comment->comment_post_ID );
		$copy    = $card_id > 0 ? $this->card_copy( (int) $comment->comment_ID, $card_id ) : null;
		$content = trim( (string) $comment->comment_content );
		if ( null === $copy || ! empty( $copy['is_deleted'] ) || '' === $content ) {
			return;
		}

		self::quiet(
			function () use ( $content, $copy ) {
				( new CommentService() )->update( (int) $copy['id'], (int) $copy['user_id'], $content, 'html' );
			}
		);
	}

	/**
	 * An edit on the card rewrites the post copy.
	 *
	 * @param int $comment_id Edited BuddyNext comment id.
	 * @return void
	 */
	public function sync_card_edit_to_post( $comment_id ): void {
		if ( self::$syncing || ! $this->sync_enabled() ) {
			return;
		}
		$wp_comment = $this->post_copy_of( (int) $comment_id );
		$comment    = null !== $wp_comment ? ( new CommentService() )->get( (int) $comment_id ) : null;
		$content    = null !== $comment ? trim( buddynext_member_text( 'comment', (int) $comment_id, (string) ( $comment['content'] ?? '' ) ) ) : '';
		if ( null === $wp_comment || '' === $content ) {
			return;
		}

		self::quiet(
			function () use ( $content, $wp_comment ) {
				wp_update_comment(
					wp_slash(
						array(
							'comment_ID'      => (int) $wp_comment->comment_ID,
							'comment_content' => buddynext_text_to_html( $content ),
						)
					)
				);
			}
		);
	}

	/**
	 * A delete on the card (by its author, an admin or a moderator) moves the post
	 * copy to the trash, so the text is no longer public and can still be restored.
	 *
	 * @param int $comment_id Deleted BuddyNext comment id.
	 * @return void
	 */
	public function sync_card_delete_to_post( $comment_id ): void {
		if ( self::$syncing || ! $this->sync_enabled() ) {
			return;
		}
		$wp_comment = $this->post_copy_of( (int) $comment_id );
		if ( null === $wp_comment || 'trash' === wp_get_comment_status( $wp_comment ) ) {
			return;
		}

		self::quiet(
			function () use ( $wp_comment ) {
				wp_trash_comment( (int) $wp_comment->comment_ID );
			}
		);
	}

	/**
	 * The card copy of a post comment: the card comment whose pair id is it.
	 *
	 * Scoped to the article's card because bn_comments.sync_reply_id also holds
	 * forum reply ids for discussion cards, and the two id ranges overlap.
	 *
	 * @param int $wp_comment_id WP comment id.
	 * @param int $card_id       The post's feed card id.
	 * @return array{id:int,user_id:int,is_deleted:int}|null
	 */
	private function card_copy( int $wp_comment_id, int $card_id ): ?array {
		global $wpdb;

		if ( $wp_comment_id <= 0 || $card_id <= 0 ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, user_id, is_deleted FROM {$wpdb->prefix}bn_comments
				  WHERE sync_reply_id = %d AND object_type = 'post' AND object_id = %d
				  LIMIT 1",
				$wp_comment_id,
				$card_id
			),
			ARRAY_A
		);

		return is_array( $row ) ? array_map( 'intval', $row ) : null;
	}

	/**
	 * The post copy of a card comment, when the card is an article card.
	 *
	 * @param int $comment_id BuddyNext comment id.
	 * @return \WP_Comment|null
	 */
	private function post_copy_of( int $comment_id ): ?\WP_Comment {
		$comment = $comment_id > 0 ? ( new CommentService() )->get( $comment_id ) : null;
		if ( null === $comment || 'post' !== (string) $comment['object_type'] ) {
			return null;
		}
		$post_id = $this->post_id_for_card( (int) $comment['object_id'] );

		return $post_id > 0 ? $this->post_copy( $comment_id, $post_id ) : null;
	}

	/**
	 * The WP comment paired with a card comment, checked to be on the article.
	 *
	 * @param int $comment_id BuddyNext comment id.
	 * @param int $post_id    The article the card was published from.
	 * @return \WP_Comment|null
	 */
	private function post_copy( int $comment_id, int $post_id ): ?\WP_Comment {
		$wp_id      = ( new CommentService() )->get_sync_reply_id( $comment_id );
		$wp_comment = $wp_id > 0 ? get_comment( $wp_id ) : null;

		return $wp_comment instanceof \WP_Comment && (int) $wp_comment->comment_post_ID === $post_id ? $wp_comment : null;
	}

	/**
	 * The feed card for a post, if it has one.
	 *
	 * @param int $post_id WordPress post id.
	 * @return int Feed card id, or 0.
	 */
	private function card_id_for_post( int $post_id ): int {
		// One implementation of the post -> card pairing, owned by the listener
		// that creates it. Two copies of this lookup would be two opinions about
		// which card belongs to which article.
		return BlogPostListener::card_id_for_post( $post_id );
	}

	/**
	 * The post a feed card was published from, if any.
	 *
	 * @param int $card_id Feed card id.
	 * @return int WordPress post id, or 0.
	 */
	private function post_id_for_card( int $card_id ): int {
		global $wpdb;

		if ( $card_id <= 0 ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT type, link_meta FROM {$wpdb->prefix}bn_posts WHERE id = %d LIMIT 1",
				$card_id
			),
			ARRAY_A
		);

		if ( null === $row || BlogPostListener::TYPE !== (string) $row['type'] ) {
			return 0;
		}

		$meta = json_decode( (string) $row['link_meta'], true );

		return is_array( $meta ) ? (int) ( $meta[ BlogPostListener::META_POST_ID ] ?? 0 ) : 0;
	}
}
