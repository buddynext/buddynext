<?php
/**
 * The Wbcom Collection offer: one card on the Add-ons page, one line on the Upgrade page.
 *
 * @package BuddyNext\Admin
 */

declare( strict_types=1 );

namespace BuddyNext\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the offer. Never both on one screen: the Upgrade page sells Pro, the Add-ons page the Collection.
 */
final class CollectionOffer {

	/** When the sale ends: 12 January 2027, 23:59:59 India time. */
	private const SALE_ENDS = '2027-01-12T18:29:59Z';

	private const SALE_CODE = 'XMASSALE';

	/** Product logos shown on the card, from assets/img/companions/. */
	private const LOGOS = array( 'buddynext', 'wpmediaverse', 'jetonomy', 'wb-gamification', 'learnomy', 'eventonomy', 'wb-listora', 'wp-career-board' );

	/** The paid plugins in the Collection: folder of the free plugin => name of its Pro edition. */
	private const PRO = array(
		'buddynext'       => 'BuddyNext Pro',
		'wpmediaverse'    => 'MediaVerse Pro',
		'jetonomy'        => 'Jetonomy Pro',
		'learnomy'        => 'Learnomy Pro',
		'eventonomy'      => 'Eventonomy Pro',
		'wb-listora'      => 'Listora Pro',
		'wp-career-board' => 'WP Career Board Pro',
	);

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
	 * The Collection card, worded for what this site already has. The sale line and code show only
	 * while the sale runs, and a site with every Pro plugin sees no card.
	 *
	 * @param int|null      $now   Unix time, defaults to now.
	 * @param string[]|null $owned Keys of self::PRO present here, defaults to the plugins folder.
	 * @return void
	 */
	public static function render_card( ?int $now = null, ?array $owned = null ): void {
		$owned ??= self::owned();
		$has     = array_intersect_key( self::PRO, array_flip( $owned ) );
		if ( count( $has ) === count( self::PRO ) ) {
			return;
		}
		?>
		<section class="bn-offer" aria-labelledby="bn-offer-title">
			<div class="bn-offer__body">
				<?php if ( self::on_sale( $now ) ) : ?>
					<p class="bn-offer__sale"><?php esc_html_e( 'Limited time: 25% off', 'buddynext' ); ?></p>
				<?php endif; ?>
				<h2 class="bn-offer__title" id="bn-offer-title"><?php esc_html_e( 'The whole Wbcom Collection. One lifetime license.', 'buddynext' ); ?></h2>
				<p class="bn-offer__desc">
					<?php
					if ( $has ) {
						/* translators: %s: list of product names, e.g. BuddyNext Pro and Jetonomy Pro. */
						echo esc_html( sprintf( __( 'You already have %s. The Collection adds every other Pro plugin and our community themes. Pay once.', 'buddynext' ), wp_sprintf( '%l', $has ) ) );
					} else {
						esc_html_e( 'BuddyNext Pro, forums, media, courses, events, listings, jobs and our community themes. Pay once.', 'buddynext' );
					}
					?>
				</p>
				<div class="bn-offer__logos" aria-hidden="true">
					<?php foreach ( $has ? array_keys( array_diff_key( self::PRO, $has ) ) : self::LOGOS as $logo ) : ?>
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
				/* translators: %s: coupon code. */
				esc_html__( 'Limited time: 25%% off Pro with code %s', 'buddynext' ),
				'<code>' . esc_html( self::SALE_CODE ) . '</code>'
			);
			?>
		</p>
		<?php
	}

	/**
	 * The Pro plugins present on this site, switched on or not.
	 *
	 * @return string[]
	 */
	private static function owned(): array {
		return array_values(
			array_filter(
				array_keys( self::PRO ),
				static fn( string $slug ): bool => file_exists( WP_PLUGIN_DIR . "/{$slug}-pro/{$slug}-pro.php" )
			)
		);
	}
}
