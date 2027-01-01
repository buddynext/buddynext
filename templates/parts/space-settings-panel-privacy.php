<?php
/**
 * BuddyNext template part: space-settings-panel-privacy.
 *
 * Renders the "Privacy" panel inside the space settings shell.
 *
 * @package BuddyNext
 * @since   1.1.0
 *
 * @var object $space            Required. Space row (from `bn_spaces`).
 * @var array  $privacy_settings Required. Bundle:
 * @var array  $classes          Optional. Extra CSS classes appended to `.bn-card`.
 *
 * Fires:
 *   - do_action( 'buddynext_part_space_settings_panel_privacy_before', $args )
 *   - do_action( 'buddynext_part_space_settings_panel_privacy_after',  $args )
 *
 * Filters:
 *   - apply_filters( 'buddynext_part_space_settings_panel_privacy_args',    array $args )
 *   - apply_filters( 'buddynext_part_space_settings_panel_privacy_classes', array $classes, array $args )
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

$args = array(
	'space'            => isset( $space ) ? $space : null,
	'privacy_settings' => isset( $privacy_settings ) && is_array( $privacy_settings ) ? $privacy_settings : array(),
	'classes'          => isset( $classes ) ? (array) $classes : array(),
);

/** Sanitized partial arguments. @var array<string,mixed> $args */
$args = (array) apply_filters( 'buddynext_part_space_settings_panel_privacy_args', $args );

$bn_space = $args['space'];
if ( ! $bn_space ) {
	return;
}


$bn_classes = array_merge( array( 'bn-card', 'bn-space-settings__panel' ), array_filter( (array) $args['classes'], 'is_string' ) );
/** Computed root-class list. @var array<int,string> $bn_classes */
$bn_classes = (array) apply_filters( 'buddynext_part_space_settings_panel_privacy_classes', $bn_classes, $args );
$bn_class   = trim(
	implode(
		' ',
		array_unique(
			array_filter(
				$bn_classes,
				static function ( $c ) {
					return is_string( $c ) && '' !== $c;
				}
			)
		)
	)
);

$bn_registry   = \BuddyNext\Spaces\SpaceTypeRegistry::instance();
$bn_parent     = (int) ( $bn_space->parent_id ?? 0 ) > 0 ? buddynext_service( 'spaces' )->get( (int) $bn_space->parent_id ) : null;
$bn_types      = $bn_registry->all();
$bn_type_texts = array(
	'open'    => __( 'Open: listed in directory, anyone can join', 'buddynext' ),
	'private' => __( 'Private: listed but requires approval to join', 'buddynext' ),
	'secret'  => __( 'Secret: not listed, admin invites only', 'buddynext' ),
);

do_action( 'buddynext_part_space_settings_panel_privacy_before', $args );
?>
<div class="<?php echo esc_attr( $bn_class ); ?>">
	<header class="bn-space-settings__panel-head">
		<h2 class="bn-space-settings__panel-title"><?php esc_html_e( 'Privacy', 'buddynext' ); ?></h2>
		<p class="bn-space-settings__panel-desc"><?php esc_html_e( 'Who can see and join your space.', 'buddynext' ); ?></p>
	</header>

	<div class="bn-space-settings__field">
		<label for="space_type"><?php esc_html_e( 'Space visibility', 'buddynext' ); ?></label>
		<select name="space_type" id="space_type" class="bn-select">
			<?php if ( ! isset( $bn_types[ $bn_space->type ] ) ) : ?>
				<?php // The add-on that brought this type is switched off. Saving the panel without choosing leaves the space hidden. ?>
				<option value="" selected><?php esc_html_e( 'Choose who can see and join', 'buddynext' ); ?></option>
			<?php endif; ?>
			<?php
			foreach ( $bn_types as $bn_type_key => $bn_type ) :
				// A sub-space is never more open than its parent, so the save would refuse these.
				if ( null !== $bn_parent && $bn_type_key !== $bn_registry->type_within( (string) $bn_type_key, (string) $bn_parent['type'] ) ) {
					continue;
				}
				?>
				<option value="<?php echo esc_attr( $bn_type_key ); ?>" <?php selected( $bn_space->type, $bn_type_key ); ?>>
					<?php echo esc_html( $bn_type_texts[ $bn_type_key ] ?? $bn_type['label'] ); ?>
				</option>
			<?php endforeach; ?>
		</select>
		<?php if ( null !== $bn_parent && $bn_registry->privacy_rank( (string) $bn_parent['type'] ) > 0 ) : ?>
			<p class="bn-space-settings__hint"><?php esc_html_e( 'A sub-space cannot be more open than its parent space.', 'buddynext' ); ?></p>
		<?php elseif ( null === $bn_parent && buddynext_service( 'spaces' )->count_subspaces( (int) $bn_space->id ) > 0 ) : ?>
			<p class="bn-space-settings__hint"><?php esc_html_e( 'If you make this space more private, any sub-space that is more open changes with it.', 'buddynext' ); ?></p>
		<?php endif; ?>
	</div>
</div>
<?php
do_action( 'buddynext_part_space_settings_panel_privacy_after', $args );
