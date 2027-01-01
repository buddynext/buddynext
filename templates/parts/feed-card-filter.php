<?php
/**
 * Feed "Show" menu: narrow a feed to the cards of one partner (events, jobs, discussions ...).
 *
 * One entry per card type an active partner publishes, so it renders nothing on a site without one. The
 * choice lives in the address (?card_type=), read by IntegrationActivity::requested_type(), so it can be
 * shared and the back button works. feed/store.js opens the chosen address; without it, Apply submits.
 *
 * Belongs inside the feed's router region, so a region swap keeps it in step with the list.
 *
 * @package BuddyNext
 * @since   1.3.6
 *
 * @var bool     $is_empty Optional. The list is empty: a chosen type says so below the menu, a mixed feed gets no menu. Default false.
 * @var string[] $skip     Optional. Card types this page already offers another way. Default [].
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

$bn_cf_type  = \BuddyNext\Feed\IntegrationActivity::requested_type();
$bn_cf_types = \BuddyNext\Feed\IntegrationActivity::filter_types();
$bn_cf_types = array_diff_key( $bn_cf_types, array_flip( array_diff( (array) ( $skip ?? array() ), array( $bn_cf_type ) ) ) );
// Nothing on offer, or an empty mixed feed: nothing to narrow.
if ( ! $bn_cf_types || ( '' === $bn_cf_type && ! empty( $is_empty ) ) ) {
	return;
}
$bn_cf_all = remove_query_arg( array( 'card_type', 'cursor', 'shown', 'new_after' ) );
?>
<form class="bn-feed-card-filter" method="get" action="<?php echo esc_url( strtok( $bn_cf_all, '?' ) ); ?>">
	<?php
	// The address's own choices (the home tab, for one) survive a submit without JavaScript.
	wp_parse_str( (string) wp_parse_url( $bn_cf_all, PHP_URL_QUERY ), $bn_cf_keep );
	foreach ( array_filter( $bn_cf_keep, 'is_scalar' ) as $bn_cf_name => $bn_cf_value ) :
		?>
		<input type="hidden" name="<?php echo esc_attr( (string) $bn_cf_name ); ?>" value="<?php echo esc_attr( (string) $bn_cf_value ); ?>">
	<?php endforeach; ?>
	<label class="bn-feed-card-filter__label" for="bn-feed-card-type"><?php esc_html_e( 'Show', 'buddynext' ); ?></label>
	<select id="bn-feed-card-type" class="bn-select" name="card_type" autocomplete="off">
		<option value=""><?php esc_html_e( 'Everything', 'buddynext' ); ?></option>
		<?php foreach ( $bn_cf_types as $bn_cf_key => $bn_cf_card ) : ?>
			<option value="<?php echo esc_attr( (string) $bn_cf_key ); ?>" <?php selected( $bn_cf_type, (string) $bn_cf_key ); ?>><?php echo esc_html( $bn_cf_card['label'] ); ?></option>
		<?php endforeach; ?>
	</select>
	<noscript><button type="submit" class="bn-btn" data-variant="secondary"><?php esc_html_e( 'Apply', 'buddynext' ); ?></button></noscript>
</form>
<?php
if ( '' !== $bn_cf_type && ! empty( $is_empty ) ) {
	buddynext_get_template(
		'parts/empty-state.php',
		array(
			'icon'      => $bn_cf_types[ $bn_cf_type ]['icon'],
			'title'     => __( 'Nothing here yet', 'buddynext' ),
			/* translators: %s: card type chosen in the Show menu, e.g. "Event". */
			'body'      => sprintf( __( 'No posts to show for "%s".', 'buddynext' ), $bn_cf_types[ $bn_cf_type ]['label'] ),
			'cta_url'   => $bn_cf_all,
			'cta_label' => __( 'Show everything', 'buddynext' ),
		)
	);
}
