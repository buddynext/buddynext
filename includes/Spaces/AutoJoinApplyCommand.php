<?php
/**
 * WP-CLI: add existing members to an auto-join Space.
 *
 * @package BuddyNext\Spaces
 * @since   1.3.4
 */

declare( strict_types=1 );

namespace BuddyNext\Spaces;

use WP_CLI;

/**
 * Runs {@see AutoJoinBackfill} for one Space, every page in this process.
 */
class AutoJoinApplyCommand {

	/**
	 * Add the members who signed up before auto-join was switched on for a Space.
	 *
	 * ## OPTIONS
	 *
	 * <space_id>
	 * : The Space to add members to. Auto-join must be on for it.
	 *
	 * [--dry-run]
	 * : Report how many members would be added, without adding them.
	 *
	 * ## EXAMPLES
	 *
	 *     wp buddynext auto-join-apply 12 --dry-run
	 *     wp buddynext auto-join-apply 12
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Associative args.
	 * @return void
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		$space_id = (int) ( $args[0] ?? 0 );
		if ( $space_id <= 0 || null === ( new SpaceService() )->get( $space_id ) ) {
			WP_CLI::error( 'Space not found.' );
		}
		$backfill = new AutoJoinBackfill();
		if ( isset( $assoc_args['dry-run'] ) ) {
			WP_CLI::success( sprintf( '%d existing members would be added.', $backfill->count( $space_id ) ) );
			return;
		}
		$added = $backfill->start( $space_id, true );
		if ( is_wp_error( $added ) ) {
			WP_CLI::error( $added->get_error_message() );
		}
		WP_CLI::success( sprintf( '%d existing members added.', (int) $added ) );
	}
}
