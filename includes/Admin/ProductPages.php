<?php
/**
 * The two product pages every Wbcom plugin shares: this one, Free vs Pro. Add-ons is in Settings.php.
 *
 * @package BuddyNext\Admin
 */

declare( strict_types=1 );

namespace BuddyNext\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Same markup and wording in every plugin; only the prefix and the rows differ.
 */
final class ProductPages {

	/** Line icons for the use cases (Lucide outlines, 24x24). */
	private const ICONS = array(
		'money'  => 'M2 7a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2z M2 10h20',
		'mail'   => 'M4 5h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2z M22 7l-10 6L2 7',
		'bell'   => 'M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9 M10.3 21a2 2 0 0 0 3.4 0',
		'chart'  => 'M3 3v18h18 M8 17V9 M13 17V5 M18 17v-4',
		'shield' => 'M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z M9 12l2 2 4-4',
		'star'   => 'M12 2l3.1 6.3 6.9 1-5 4.8 1.2 6.9L12 17.8 5.8 21 7 14.1 2 9.3l6.9-1z',
	);

	/**
	 * The Free vs Pro page: one next step that fits this site, what Pro is for, then every feature.
	 *
	 * @param string $buy_url Where Pro is sold.
	 * @return void
	 */
	public static function render_free_vs_pro( string $buy_url ): void {
		$page     = require __DIR__ . '/free-vs-pro.php';
		$pro      = $page['pro'];
		$activate = self::activate_url();
		?>
		<div class="bn-pages">
			<div class="bn-pages__intro">
				<p>
					<?php
					/* translators: %s: Pro product name. */
					echo esc_html( '' !== $activate ? sprintf( __( '%s is installed but not active. Activate it to use everything on this page.', 'buddynext' ), $pro ) : $page['intro'] );
					?>
				</p>
				<?php if ( '' !== $activate ) : ?>
					<?php /* translators: %s: Pro product name. */ ?>
					<a class="bn-pages__button" href="<?php echo esc_url( $activate ); ?>"><?php echo esc_html( sprintf( __( 'Activate %s', 'buddynext' ), $pro ) ); ?></a>
				<?php else : ?>
					<?php /* translators: %s: Pro product name. */ ?>
					<a class="bn-pages__button" href="<?php echo esc_url( $buy_url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( sprintf( __( 'Upgrade to %s', 'buddynext' ), $pro ) ); ?></a>
				<?php endif; ?>
			</div>
			<?php
			if ( '' === $activate ) {
				CollectionOffer::render_pro_sale_line();
			}
			?>
			<?php /* translators: %s: Pro product name. */ ?>
			<h2 class="bn-pages__group"><?php echo esc_html( sprintf( __( 'What you can do with %s', 'buddynext' ), $pro ) ); ?></h2>
			<div class="bn-pages__grid">
				<?php foreach ( $page['uses'] as list( $icon, $use, $text ) ) : ?>
					<div class="bn-pages__card">
						<span class="bn-pages__icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="<?php echo esc_attr( self::ICONS[ $icon ] ); ?>" /></svg></span>
						<h3><?php echo esc_html( $use ); ?></h3>
						<p><?php echo esc_html( $text ); ?></p>
					</div>
				<?php endforeach; ?>
			</div>

			<h2 class="bn-pages__group"><?php esc_html_e( 'Every feature, and what it does for you', 'buddynext' ); ?></h2>
			<div class="bn-pages__panel">
				<table class="bn-pages__table">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Feature', 'buddynext' ); ?></th>
							<th scope="col" class="bn-pages__mark"><?php echo esc_html_x( 'Free', 'plugin edition, not a price', 'buddynext' ); ?></th>
							<th scope="col" class="bn-pages__mark"><?php esc_html_e( 'Pro', 'buddynext' ); ?></th>
						</tr>
					</thead>
					<?php foreach ( $page['groups'] as list( $group, $rows ) ) : ?>
						<tbody>
							<tr><th scope="rowgroup" colspan="3" class="bn-pages__group-row"><?php echo esc_html( $group ); ?></th></tr>
							<?php foreach ( $rows as $row ) : ?>
								<tr<?php echo isset( $row[3] ) ? ' id="' . esc_attr( $row[3] ) . '"' : ''; ?>>
									<th scope="row"><strong><?php echo esc_html( $row[0] ); ?></strong><span class="bn-pages__desc"><?php echo esc_html( $row[1] ); ?></span></th>
									<td class="bn-pages__mark"><?php self::render_mark( $row[2] ); ?></td>
									<td class="bn-pages__mark"><?php self::render_mark( true ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					<?php endforeach; ?>
				</table>
			</div>
			<p class="bn-pages__foot">
				<?php if ( '' === $activate ) : ?>
					<?php
					printf(
						/* translators: %s: link to the customer's account, "your account". */
						esc_html__( 'Already bought it? Download it from %s and upload it under Plugins > Add Plugin.', 'buddynext' ),
						'<a href="https://wbcomdesigns.com/my-account/" target="_blank" rel="noopener noreferrer">' . esc_html__( 'your account', 'buddynext' ) . '</a>'
					);
					?>
				<?php endif; ?>
				<a href="<?php echo esc_url( $page['docs'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Read the docs', 'buddynext' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * A tick or a dash, with words for screen readers.
	 *
	 * @param bool $included Whether the plan has the feature.
	 * @return void
	 */
	private static function render_mark( bool $included ): void {
		if ( $included ) {
			echo '<svg class="bn-pages__tick" viewBox="0 0 24 24" width="16" height="16" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/></svg><span class="screen-reader-text">' . esc_html__( 'Included', 'buddynext' ) . '</span>';
			return;
		}
		echo '<span aria-hidden="true">&mdash;</span><span class="screen-reader-text">' . esc_html__( 'Not included', 'buddynext' ) . '</span>';
	}

	/**
	 * Where to switch Pro on when it is installed but off, or '' when there is nothing to switch on.
	 *
	 * @return string
	 */
	private static function activate_url(): string {
		$action = \BuddyNext\Integrations\CompanionRegistry::pro_action();
		return null === $action || $action['external'] ? '' : (string) $action['url'];
	}
}
