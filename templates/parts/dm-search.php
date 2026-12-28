<?php
/**
 * BuddyNext template part: dm-search.
 *
 * Search inside the open conversation, revealed by a Search button (actions.toggleSearch).
 *
 * @package BuddyNext
 * @since   1.3.6
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;
?>
<div class="bn-dm-search" data-bn-dm-search data-wp-bind--hidden="!context.searchOpen">
	<div class="bn-dm-search__bar">
		<?php buddynext_icon( 'search', 'bn-dm-search__icon' ); ?>
		<input
			type="search"
			class="bn-dm-search__input"
			data-bn-dm-search-input
			placeholder="<?php esc_attr_e( 'Search messages…', 'buddynext' ); ?>"
			aria-label="<?php esc_attr_e( 'Search messages in this conversation', 'buddynext' ); ?>"
			data-wp-on--input="actions.searchMessages"
		>
	</div>
	<ul class="bn-dm-search__results" data-bn-dm-search-results data-empty-text="<?php esc_attr_e( 'No matching messages.', 'buddynext' ); ?>" aria-live="polite"></ul>
</div>
