<?php
/**
 * Terms consent row shared by email sign-up and social sign-up completion.
 *
 * Names only the documents a logged-out visitor can open: each URL comes from
 * RegistrationPolicy::legal_page_url(), which returns '' for a draft, private or
 * password-protected page. With no readable document the row is not printed;
 * the server binds the terms requirement to the same test, so nothing is demanded.
 *
 * Template override: copy to {theme}/buddynext/auth/parts/legal-consent.php.
 *
 * @package BuddyNext
 * @since   1.3.4
 *
 * @var string $error_id DOM id of the error message the checkbox points at.
 */

defined( 'ABSPATH' ) || exit;

$bn_lc_error = isset( $error_id ) ? (string) $error_id : 'bn-signup-terms-error';
$bn_lc_links = array();
foreach (
	array(
		array( (int) get_option( 'buddynext_terms_page_id', 0 ), __( 'Terms of Service', 'buddynext' ) ),
		array( (int) get_option( 'wp_page_for_privacy_policy', 0 ), __( 'Privacy Policy', 'buddynext' ) ),
	) as $bn_lc_doc
) {
	$bn_lc_url = \BuddyNext\Auth\RegistrationPolicy::legal_page_url( $bn_lc_doc[0] );
	if ( '' !== $bn_lc_url ) {
		$bn_lc_links[] = '<a href="' . esc_url( $bn_lc_url ) . '" target="_blank" rel="noopener">' . esc_html( $bn_lc_doc[1] ) . '</a>';
	}
}
if ( array() === $bn_lc_links ) {
	return;
}
?>
<div class="bn-auth-field">
	<label class="bn-auth-check">
		<input type="checkbox"
			name="terms_agreed"
			aria-describedby="<?php echo esc_attr( $bn_lc_error ); ?>"
			data-wp-bind--aria-invalid="state.termsInvalid"
			data-wp-bind--checked="context.termsAgreed"
			data-wp-bind--disabled="state.submitting"
			data-wp-on--change="actions.toggleTerms" />
		<span>
			<?php
			echo wp_kses(
				2 === count( $bn_lc_links )
					? sprintf(
						/* translators: 1: Terms of Service link, 2: Privacy Policy link */
						__( 'I agree to the %1$s and %2$s.', 'buddynext' ),
						$bn_lc_links[0],
						$bn_lc_links[1]
					)
					: sprintf(
						/* translators: %s: link to the one legal document a visitor can read. */
						__( 'I agree to the %s.', 'buddynext' ),
						$bn_lc_links[0]
					),
				array(
					'a' => array(
						'href'   => array(),
						'target' => array(),
						'rel'    => array(),
					),
				)
			);
			?>
		</span>
	</label>
	<span class="bn-auth-field__msg" id="<?php echo esc_attr( $bn_lc_error ); ?>"
		data-wp-bind--hidden="!state.termsError"
		data-wp-text="state.termsError"></span>
</div>
