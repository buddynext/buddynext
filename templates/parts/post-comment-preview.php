<?php
/**
 * BuddyNext template part: post-comment-preview.
 *
 * The one comment a feed card shows under its action bar: the most reacted, else the newest
 * (CommentService::previews_for_posts, primed once per page). The bubble, Reply and "View all N
 * comments" are links to the post's own page, so they work without script; the post-card store
 * intercepts a plain click and opens the thread in place, which hides the preview.
 *
 * @package BuddyNext
 * @since   1.3.1
 *
 * @var array  $preview       Preview comment ({ id, author: { id, display_name, avatar_url }, content, created_at }).
 * @var int    $bn_post_id    Post ID.
 * @var int    $comment_count Total comments on the post.
 * @var string $post_url      The post's own page.
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

$bn_pv       = isset( $preview ) && is_array( $preview ) ? $preview : array();
$bn_pv_pid   = isset( $bn_post_id ) ? absint( $bn_post_id ) : 0;
$bn_pv_total = isset( $comment_count ) ? absint( $comment_count ) : 0;
$bn_pv_url   = isset( $post_url ) ? (string) $post_url : '';
$bn_pv_text  = trim( (string) ( $bn_pv['content'] ?? '' ) );
$bn_pv_name  = (string) ( $bn_pv['author']['display_name'] ?? '' );

// A comment with no text (a photo only) and no name has nothing to show.
if ( 0 === $bn_pv_pid || '' === $bn_pv_url || ( '' === $bn_pv_text && '' === $bn_pv_name ) ) {
	return;
}
$bn_pv_avatar = (string) ( $bn_pv['author']['avatar_url'] ?? '' );
?>
<div
	class="bn-comment-preview"
	data-wp-bind--hidden="state.previewHidden"
	data-comment-preview="<?php echo absint( $bn_pv_pid ); ?>"
>
	<a class="bn-comment-preview__avatar" href="<?php echo esc_url( $bn_pv_url ); ?>" data-wp-on--click="actions.openThreadFromPreview" tabindex="-1" aria-hidden="true" aria-label="<?php echo esc_attr( $bn_pv_name ); ?>">
		<?php if ( '' !== $bn_pv_avatar ) : ?>
			<img src="<?php echo esc_url( $bn_pv_avatar ); ?>" alt="" width="28" height="28" loading="lazy" decoding="async">
		<?php else : ?>
			<?php echo esc_html( \BuddyNext\Profile\AvatarService::initials_for( $bn_pv_name ) ); ?>
		<?php endif; ?>
	</a>
	<div class="bn-comment-preview__main">
		<a class="bn-comment-preview__bubble" href="<?php echo esc_url( $bn_pv_url ); ?>" data-wp-on--click="actions.openThreadFromPreview">
			<span class="bn-comment-preview__name"><?php echo esc_html( $bn_pv_name ); ?></span>
			<span class="bn-comment-preview__text"><?php echo esc_html( $bn_pv_text ); ?></span>
		</a>
		<div class="bn-comment-preview__meta">
			<a class="bn-comment-preview__reply" href="<?php echo esc_url( $bn_pv_url ); ?>" data-wp-on--click="actions.openThreadFromPreview"><?php esc_html_e( 'Reply', 'buddynext' ); ?></a>
			<span class="bn-comment-preview__time"><?php echo esc_html( buddynext_time_ago( (string) ( $bn_pv['created_at'] ?? '' ) ) ); ?></span>
		</div>
		<?php if ( $bn_pv_total >= 2 ) : ?>
			<a class="bn-comment-preview__all" href="<?php echo esc_url( $bn_pv_url ); ?>" data-wp-on--click="actions.openThreadFromPreview">
				<?php
				/* translators: %d: number of comments on the post. */
				echo esc_html( sprintf( __( 'View all %d comments', 'buddynext' ), $bn_pv_total ) );
				?>
			</a>
		<?php endif; ?>
	</div>
</div>
