<?php
/**
 * The Space's own cover on its Manage and Settings pages, framed as on the Space page.
 *
 * @package BuddyNext
 *
 * @var object $space Space row.
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

$bn_cover_url = (string) ( $space->cover_image_url ?? '' );
?>
<div class="bn-sh-cover">
	<?php
	if ( '' !== $bn_cover_url ) :
		$bn_cover_focal = \BuddyNext\Spaces\SpaceService::cover_focal( (int) ( $space->id ?? 0 ) );
		?>
		<img
			src="<?php echo esc_url( $bn_cover_url ); ?>"
			alt="<?php echo esc_attr( (string) ( $space->name ?? '' ) ); ?>"
			loading="lazy"
			style="<?php echo esc_attr( sprintf( 'object-fit:cover;object-position:%s%% %s%%;transform:scale(%s);transform-origin:center;', $bn_cover_focal['x'], $bn_cover_focal['y'], $bn_cover_focal['zoom'] ) ); ?>"
		>
	<?php endif; ?>
</div>
