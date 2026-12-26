<?php
/**
 * Block template: Profile Fields (v2 design system).
 *
 * Static profile metadata, wrapped in .bn-card so it sits in the profile
 * sidebar alongside other v2 surfaces.
 *
 * Variables:
 *   int    $user_id WordPress user ID, resolved and privacy-checked by the block.
 *   string $group   Field group slug to filter by ('' = all groups).
 *
 * @package BuddyNext
 */

defined( 'ABSPATH' ) || exit;

$user_id   = $user_id ?? 0;
$group     = $group ?? '';
$viewer_id = get_current_user_id();

if ( ! $user_id ) {
	return;
}

$profile_svc = buddynext_service( 'profiles' );
$profile     = $profile_svc->get_profile( $user_id, $viewer_id );

if ( ! $profile ) {
	return;
}

$fields = $profile['fields'] ?? array();

if ( $group ) {
	$fields = array_filter(
		$fields,
		static function ( $field ) use ( $group ) {
			return isset( $field['group_name'] ) && $field['group_name'] === $group;
		}
	);
}
?>
<section 
<?php
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- get_block_wrapper_attributes() escapes its own output.
echo get_block_wrapper_attributes(
	array(
		'class'        => 'bn-card bn-block-profile-fields',
		'data-user-id' => (string) absint( $user_id ),
	)
);
// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
?>
>
	<?php if ( empty( $fields ) ) : ?>
		<?php
		buddynext_get_template(
			'parts/empty-state.php',
			array(
				'icon'  => 'user',
				'title' => __( 'No profile info', 'buddynext' ),
				'body'  => __( 'There is nothing to display yet.', 'buddynext' ),
			)
		);
		?>
	<?php else : ?>
		<dl class="bn-profile-fields-list">
			<?php
			foreach ( $fields as $key => $field ) :
				if ( empty( $field['value'] ) ) {
					continue;
				}

				$field_type  = (string) ( $field['type'] ?? '' );
				$field_value = $field['value'] ?? '';

				// The same escaped display the About tab shows: labels for choices, chips for a
				// multi-choice, a link for a URL. Empty when nothing is displayable.
				$default_html = \BuddyNext\Profile\FieldType::render_display( $field, $field_value );

				/**
				 * Filter the rendered HTML for a single profile-field value in this block.
				 *
				 * $default_html is FieldType::render_display(), the same display the profile's About
				 * tab shows, so a field type's own display (buddynext_field_render_display) is already
				 * in it. Change it here only for this block. It is escaped; return safe HTML.
				 *
				 * @since 1.1.0
				 *
				 * @param string               $default_html Default escaped HTML.
				 * @param string               $type         Field type slug.
				 * @param array<string, mixed> $field        Full field row.
				 * @param mixed                $value        Current value.
				 * @param int                  $user_id      User whose profile is being rendered.
				 */
				$rendered_html = apply_filters(
					'buddynext_profile_field_render',
					$default_html,
					$field_type,
					$field,
					$field_value,
					(int) $user_id
				);
				if ( '' === trim( (string) $rendered_html ) ) {
					continue;
				}
				?>
				<div class="bn-profile-field">
					<dt class="bn-profile-field__label">
						<?php echo esc_html( isset( $field['label'] ) ? \BuddyNext\Profile\FieldType::view_label( $field ) : ucfirst( (string) $key ) ); ?>
					</dt>
					<dd class="bn-profile-field__value">
						<?php echo wp_kses_post( $rendered_html ); ?>
					</dd>
				</div>
			<?php endforeach; ?>
		</dl>
	<?php endif; ?>
</section>
