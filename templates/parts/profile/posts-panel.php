<?php
/**
 * BuddyNext template part: profile post-list panel (posts / scheduled / pending / likes).
 *
 * The registry content seam for the three profile post-card tabs. One
 * parameterized panel — an optional owner composer (Posts only), then the
 * post-card list, then the per-kind empty state. Rendered by ProfileNav's
 * posts/scheduled/pending/likes `render` callables, which self-fetch the rows; this part
 * only paints the bundle it is handed (no reveal wrapper).
 *
 * @package BuddyNext
 *
 * @var string       $kind         Required. 'posts' | 'scheduled' | 'pending' | 'likes'.
 *                                'pending' has no empty state: its tab only exists while
 *                                the count is above zero, so the list is never empty.
 * @var array        $posts        Post arrays for the list.
 * @var array        $pager        Optional FeedWindow::links() result: Load more / older posts.
 * @var int          $viewer_id    Current viewer user ID.
 * @var bool         $is_owner     Whether the viewer owns this profile.
 * @var string       $display_name Profile display name (empty states).
 * @var WP_User|null $current_user Current WP_User (composer guard, Posts only).
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

$bn_pl_kind     = isset( $kind ) ? (string) $kind : 'posts';
$bn_pl_posts    = isset( $posts ) && is_array( $posts ) ? $posts : array();
$bn_pl_viewer   = isset( $viewer_id ) ? (int) $viewer_id : 0;
$bn_pl_is_owner = ! empty( $is_owner );
$bn_pl_name     = isset( $display_name ) ? (string) $display_name : '';
$bn_pl_user     = isset( $current_user ) ? $current_user : null;
$bn_pl_subject  = isset( $subject_id ) ? (int) $subject_id : 0;
$bn_pl_pager    = isset( $pager ) && is_array( $pager ) ? $pager : array();

// Posts tab: the owner posts directly from their activity tab via the shared
// composer (same Interactivity context as the home feed).
if ( 'posts' === $bn_pl_kind && $bn_pl_is_owner ) :
	buddynext_get_template(
		'partials/composer.php',
		array(
			'space_id'        => null,
			'current_user_id' => $bn_pl_viewer,
		)
	);
endif;

// Router region around the list + its Load more, as on the home feed: the router
// hydrates what it swaps, so paging never yields dead cards. It wraps the empty state
// too, so the owner's first post can be drawn in without a reload (feed/store.js
// bnShowPosted).
$bn_pl_region = (bool) apply_filters( 'buddynext_feed_client_pagination', true )
	? ' data-wp-interactive="buddynext/feed" data-wp-router-region="buddynext/feed"'
	: '';
echo '<div class="bn-feed-region"' . $bn_pl_region . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static attribute string.

// Not on a feed the viewer may not see: there is nothing to narrow.
$bn_pl_card_type = '';
if ( 'posts' === $bn_pl_kind && ( $bn_pl_is_owner || buddynext_service( 'privacy' )->can_view_activity( $bn_pl_viewer, $bn_pl_subject ) ) ) {
	$bn_pl_card_type = \BuddyNext\Feed\IntegrationActivity::requested_type();
	buddynext_get_template( 'parts/feed-card-filter.php', array( 'is_empty' => empty( $bn_pl_posts ) ) );
}

if ( ! empty( $bn_pl_posts ) ) :
	// Every per-viewer question the cards ask (reaction, bookmark, space ban,
	// author follow state) answered for the page up front, as the home feed does.
	buddynext_service( 'feed' )->prime_viewer_state( $bn_pl_posts, $bn_pl_viewer );
	// Wrap in .bn-feed-stack so cards get the same vertical gap as the main feeds
	// (.bn-post-card carries no margin — spacing comes from the stack's gap).
	echo '<div class="bn-feed-stack">';
	foreach ( $bn_pl_posts as $bn_pl_post ) {
		$bn_pl_post = (array) $bn_pl_post;
		// Decode media_ids JSON string for the post-card partial.
		if ( isset( $bn_pl_post['media_ids'] ) && is_string( $bn_pl_post['media_ids'] ) ) {
			$bn_pl_post['media_ids'] = json_decode( $bn_pl_post['media_ids'], true );
		}
		buddynext_get_template(
			'partials/post-card.php',
			array(
				'post'            => $bn_pl_post,
				'current_user_id' => $bn_pl_viewer,
				'context'         => 'profile',
			)
		);
	}
	echo '</div>';
	buddynext_get_template( 'parts/feed-load-more.php', $bn_pl_pager );
elseif ( '' === $bn_pl_card_type ) :
	// Per-kind empty state.
	if ( 'scheduled' === $bn_pl_kind ) {
		$bn_pl_icon  = 'clock';
		$bn_pl_empty = __( 'You have no scheduled posts.', 'buddynext' );
	} elseif ( 'likes' === $bn_pl_kind ) {
		$bn_pl_icon  = 'heart';
		$bn_pl_empty = __( 'No liked posts yet.', 'buddynext' );
	} else {
		$bn_pl_icon  = 'edit';
		$bn_pl_empty = $bn_pl_is_owner
			? __( 'You have not posted anything yet.', 'buddynext' )
			/* translators: %s: member display name. */
			: sprintf( __( '%s has not posted anything yet.', 'buddynext' ), $bn_pl_name );
	}

	// An empty list because the account is PRIVATE is not the same as an empty
	// list because the member has never posted, and saying the wrong one is not a
	// cosmetic slip.
	//
	// A member with ten posts, viewed by someone who does not follow them, was
	// told "… has not posted anything yet." That is untrue, it makes an active
	// member look inactive, and it removes the only reason a visitor had to send
	// a follow request - the feed is correctly hidden, and then the page argues
	// there is nothing behind it.
	//
	// Instagram and X both say the honest thing instead ("This account is
	// private. Follow to see their photos.", "These posts are protected."), which
	// explains the emptiness AND names the next step. Same here.
	$bn_pl_private = false;
	if ( ! $bn_pl_is_owner && $bn_pl_subject > 0 && function_exists( 'buddynext_service' ) ) {
		$bn_pl_private = ! buddynext_service( 'privacy' )->can_view_activity( $bn_pl_viewer, $bn_pl_subject );
	}

	if ( $bn_pl_private ) {
		$bn_pl_icon  = 'lock';
		$bn_pl_empty = __( 'This account is private.', 'buddynext' );
	}

	// Muted, as the feed does it: the viewer's mute hides this member's posts from
	// them everywhere, so the empty list says so and offers Unmute, instead of
	// claiming the member has never posted.
	$bn_pl_muted = ! $bn_pl_private && 'posts' === $bn_pl_kind && ! $bn_pl_is_owner && $bn_pl_viewer > 0 && $bn_pl_subject > 0
		&& buddynext_service( 'blocks' )->is_muted( $bn_pl_viewer, $bn_pl_subject );
	if ( $bn_pl_muted ) {
		$bn_pl_icon = 'bell-off';
		/* translators: %s: member display name. */
		$bn_pl_empty = sprintf( __( 'You muted %s.', 'buddynext' ), $bn_pl_name );
	}
	?>
	<div class="bn-empty-state"
		<?php if ( $bn_pl_muted ) : ?>
			data-relation="mute"
			data-user-id="<?php echo absint( $bn_pl_subject ); ?>"
			data-bn-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>"
			data-bn-reload
		<?php endif; ?>
	>
		<div class="bn-empty-icon" aria-hidden="true"><?php buddynext_icon( $bn_pl_icon ); ?></div>
		<div class="bn-empty-title"><?php echo esc_html( $bn_pl_empty ); ?></div>
		<?php if ( $bn_pl_private ) : ?>
			<div class="bn-empty-sub"><?php esc_html_e( 'Follow this member to see their posts.', 'buddynext' ); ?></div>
		<?php elseif ( $bn_pl_muted ) : ?>
			<div class="bn-empty-sub"><?php esc_html_e( 'Their posts are hidden from you. Unmute to see them again.', 'buddynext' ); ?></div>
			<button type="button" class="bn-btn" data-variant="secondary" data-bn-relation-remove>
				<?php esc_html_e( 'Unmute', 'buddynext' ); ?>
			</button>
		<?php endif; ?>
	</div>
	<?php
endif;

\BuddyNext\Core\IconService::print_region_sprite(); // Shapes travel with the swapped region.
echo '</div>'; // .bn-feed-region
