<?php
/**
 * The Read mark under the newest message the other member has read.
 *
 * Printed once in its message by parts/dm-message.php, and once in a <template> the
 * thread script copies from when the other member reads on.
 *
 * @package BuddyNext
 * @since   1.3.6
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;
?>
<span class="bn-dm-msg__receipt">
	<?php buddynext_icon( 'check-double' ); ?>
	<span><?php esc_html_e( 'Read', 'buddynext' ); ?></span>
</span>
