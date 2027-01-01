<?php
/**
 * BuddyNext template part: space-requests-link.
 *
 * The way from a space's Members screens to the people waiting to join. Shown only when someone is
 * waiting, to whoever can answer them.
 *
 * @package BuddyNext
 * @since   1.3.6
 *
 * @var int    $space_id   Required. Space ID.
 * @var string $space_slug Required. Space slug.
 * @var int    $viewer_id  Required. Viewer.
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

if ( ! buddynext_can( (int) $viewer_id, 'buddynext-manage-space', array( 'space_id' => (int) $space_id ) ) ) {
	return;
}

$bn_waiting = buddynext_service( 'space_members' )->count_pending_requests( (int) $space_id );
if ( $bn_waiting <= 0 ) {
	return;
}
?>
<p class="bn-space-requests-link">
	<a class="bn-btn" data-variant="secondary" data-size="sm" href="<?php echo esc_url( add_query_arg( 'bn_mtab', 'pending', buddynext_space_moderation_url( (string) $space_slug ) ) ); ?>">
		<?php buddynext_icon( 'user-plus' ); ?>
		<?php
		/* translators: %s: number of people waiting to join the space. */
		echo esc_html( sprintf( _n( '%s join request', '%s join requests', $bn_waiting, 'buddynext' ), number_format_i18n( $bn_waiting ) ) );
		?>
	</a>
</p>
