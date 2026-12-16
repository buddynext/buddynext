<?php
/**
 * The "Finish setting up your profile" prompt, shown on a page that opted out of the
 * onboarding redirect (buddynext_onboarding_should_redirect) instead of sending the
 * member to the wizard. It never blocks the page: Continue opens the wizard, Not now
 * hides the prompt for a day (OnboardingListener::handle_snooze()).
 *
 * Variables: $bn_prompt_continue (string) the wizard URL.
 *
 * @package BuddyNext
 */

defined( 'ABSPATH' ) || exit;
?>
<aside class="bn-ob-prompt" aria-labelledby="bn-ob-prompt-title">
	<p id="bn-ob-prompt-title" class="bn-ob-prompt__title"><?php esc_html_e( 'Finish setting up your profile', 'buddynext' ); ?></p>
	<p class="bn-ob-prompt__text"><?php esc_html_e( 'A few quick steps help people find you and show you what matters.', 'buddynext' ); ?></p>
	<div class="bn-ob-prompt__actions">
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="bn_onboarding_snooze">
			<?php wp_nonce_field( 'bn_onboarding_snooze' ); ?>
			<button type="submit" class="bn-btn" data-variant="ghost"><?php esc_html_e( 'Not now', 'buddynext' ); ?></button>
		</form>
		<a class="bn-btn" data-variant="primary" href="<?php echo esc_url( $bn_prompt_continue ); ?>"><?php esc_html_e( 'Continue', 'buddynext' ); ?></a>
	</div>
</aside>
