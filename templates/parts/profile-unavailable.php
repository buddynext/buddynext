<?php
/**
 * A profile that cannot be shown: no such member, or one hidden from this viewer.
 *
 * Served with a 404 status by PageRouter::dispatch_hub_template(), inside the
 * community layout. Both cases render exactly this page, with nothing about the
 * member, so it never confirms that a hidden profile exists.
 *
 * Overridable: copy to {theme}/buddynext/parts/profile-unavailable.php.
 *
 * @package BuddyNext
 */

defined( 'ABSPATH' ) || exit;

?>
<div class="bn-profile-unavailable">
	<?php
	buddynext_get_template(
		'parts/empty-state.php',
		array(
			'icon'      => 'users',
			'title'     => __( "This profile isn't available", 'buddynext' ),
			'body'      => __( 'The link may be wrong, or the profile is no longer here.', 'buddynext' ),
			'cta_url'   => \BuddyNext\Core\PageRouter::hub_url( 'buddynext_slug_people', 'buddynext_page_people' ),
			'cta_label' => __( 'Browse members', 'buddynext' ),
		)
	);
	?>
</div>
