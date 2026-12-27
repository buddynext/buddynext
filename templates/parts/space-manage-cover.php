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
<div class="bn-sh-cover<?php echo '' !== $bn_cover_url ? ' has-image' : ''; ?>">
	<?php
	if ( '' !== $bn_cover_url ) :
		?>
		<img
			src="<?php echo esc_url( $bn_cover_url ); ?>"
			alt="<?php echo esc_attr( (string) ( $space->name ?? '' ) ); ?>"
			loading="lazy"
			style="<?php echo esc_attr( \BuddyNext\Spaces\SpaceService::cover_frame_style( (int) ( $space->id ?? 0 ) ) ); ?>"
		>
	<?php endif; ?>
</div>
