<?php
/**
 * The Wbcom Collection offer: one card on the Add-ons page, one line on the Upgrade page.
 *
 * @package BuddyNext\Admin
 */

declare( strict_types=1 );

namespace BuddyNext\Admin;

use BuddyNext\Core\Dates;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the offer. Never both on one screen: the Upgrade page sells Pro, the Add-ons page the Collection.
 */
final class CollectionOffer {

	/** When the sale ends: 12 January 2027, 23:59:59 India time. */
	private const SALE_ENDS = '2027-01-12T18:29:59Z';

	private const SALE_CODE = 'XMASSALE';

	/** Product logos shown on the card, from assets/img/companions/. */
	private const LOGOS = array( 'wpmediaverse', 'jetonomy', 'wb-gamification', 'learnomy', 'eventonomy', 'wb-listora', 'wp-career-board' );

	/**
	 * Whether the sale is running.
	 *
	 * @param int|null $now Unix time, defaults to now.
	 * @return bool
	 */
	public static function on_sale( ?int $now = null ): bool {
		return ( $now ?? time() ) <= (int) strtotime( self::SALE_ENDS );
	}

	/**
	 * The Collection page, tagged with where the click came from.
	 *
	 * @param int|null $now Unix time, defaults to now.
	 * @return string
	 */
	public static function url( ?int $now = null ): string {
		return add_query_arg(
			array(
				'utm_source'   => 'buddynext',
				'utm_medium'   => 'add-ons-page',
				'utm_campaign' => self::on_sale( $now ) ? 'xmas-2026' : 'collection',
			),
			'https://wbcomdesigns.com/downloads/wbcom-collection/'
		);
	}

	/**
	 * The Collection card. The sale line and code show only while the sale runs.
	 *
	 * @param int|null $now Unix time, defaults to now.
	 * @return void
	 */
	public static function render_card( ?int $now = null ): void {
		?>
		<section class="bn-offer" aria-labelledby="bn-offer-title">
			<div class="bn-offer__body">
				<?php if ( self::on_sale( $now ) ) : ?>
					<p class="bn-offer__sale">
						<?php
						/* translators: %s: last day of the sale, e.g. 12 January. */
						echo esc_html( sprintf( __( 'New Year sale: 25%% off until %s', 'buddynext' ), self::last_day() ) );
						?>
					</p>
				<?php endif; ?>
				<h2 class="bn-offer__title" id="bn-offer-title"><?php esc_html_e( 'The whole Wbcom Collection. One lifetime license.', 'buddynext' ); ?></h2>
				<p class="bn-offer__desc"><?php esc_html_e( 'BuddyNext Pro, forums, media, courses, events, listings, jobs and our community themes. Pay once.', 'buddynext' ); ?></p>
				<div class="bn-offer__logos" aria-hidden="true">
					<?php foreach ( self::LOGOS as $logo ) : ?>
						<img src="<?php echo esc_url( BUDDYNEXT_URL . 'assets/img/companions/' . $logo . '.svg' ); ?>" alt="" width="30" height="30" />
					<?php endforeach; ?>
				</div>
			</div>
			<div class="bn-offer__action">
				<a class="bn-offer__button" href="<?php echo esc_url( self::url( $now ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'See the Wbcom Collection', 'buddynext' ); ?></a>
				<?php if ( self::on_sale( $now ) ) : ?>
					<p class="bn-offer__code"><?php esc_html_e( 'Code', 'buddynext' ); ?> <code><?php echo esc_html( self::SALE_CODE ); ?></code></p>
				<?php endif; ?>
			</div>
		</section>
		<?php
	}

	/**
	 * The sale line for the Upgrade page, where the offer is Pro itself. Nothing outside the sale.
	 *
	 * @param int|null $now Unix time, defaults to now.
	 * @return void
	 */
	public static function render_pro_sale_line( ?int $now = null ): void {
		if ( ! self::on_sale( $now ) ) {
			return;
		}
		?>
		<p class="bn-offer bn-offer--line">
			<?php
			printf(
				/* translators: 1: last day of the sale, e.g. 12 January. 2: coupon code. */
				esc_html__( 'New Year sale: 25%% off Pro until %1$s with code %2$s', 'buddynext' ),
				esc_html( self::last_day() ),
				'<code>' . esc_html( self::SALE_CODE ) . '</code>'
			);
			?>
		</p>
		<?php
	}

	/**
	 * The last day of the sale in the site's timezone and language.
	 *
	 * @return string
	 */
	private static function last_day(): string {
		return Dates::date_label( (int) strtotime( self::SALE_ENDS ), _x( 'j F', 'day and month, PHP date format', 'buddynext' ) );
	}
}
