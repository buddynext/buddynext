<?php
/**
 * BuddyNext — Space auto-join resolver.
 *
 * Resolves which spaces a member should be auto-joined to, from the per-space
 * owner settings stored in bn_space_meta:
 *   - `auto_join_on_signup` (bool)        — the master toggle.
 *   - `auto_join_member_types` (csv slugs)— optional member-type filter.
 *
 * Two going-forward paths (see AutoJoinListener):
 *   - At signup → spaces with the toggle on AND no type filter (every new member).
 *   - On member-type assignment → spaces with the toggle on AND the type in the filter.
 *
 * These are infrequent, single-user events, so the small indexed meta lookups run
 * inline (no cache layer / no batching). A bulk "apply to existing members" backfill
 * is intentionally NOT here — it would fan `buddynext_space_member_joined` out across
 * thousands of rows (notification + webhook consumers) and needs a separate
 * Action-Scheduler-batched, notification-suppressed path; tracked as a follow-up.
 *
 * @package BuddyNext\Spaces
 */

declare( strict_types=1 );

namespace BuddyNext\Spaces;

/**
 * Reads the auto-join configuration and lists eligible spaces.
 */
final class AutoJoinService {

	/**
	 * Space meta key holding the member-type filter (comma-joined slugs).
	 */
	private const TYPES_KEY = 'auto_join_member_types';

	/**
	 * Space filters read per batch of the 1.3.1 clean-up step.
	 */
	private const STALE_SLUG_BATCH = 200;

	/**
	 * Spaces that auto-join EVERY new member at signup: the toggle is on and there
	 * is no member-type filter (type-filtered spaces join on type assignment instead,
	 * since a brand-new account has no member type yet).
	 *
	 * @return int[] Space IDs.
	 */
	public function spaces_for_signup(): array {
		$out = array();
		foreach ( $this->enabled_space_ids() as $space_id ) {
			if ( array() === $this->type_filter( $space_id ) ) {
				$out[] = $space_id;
			}
		}
		return $out;
	}

	/**
	 * Spaces that auto-join members of a given member type: the toggle is on and the
	 * type slug is in the space's member-type filter.
	 *
	 * @param string $slug Member-type slug.
	 * @return int[] Space IDs.
	 */
	public function spaces_for_type( string $slug ): array {
		$slug = sanitize_key( $slug );
		if ( '' === $slug ) {
			return array();
		}
		$out = array();
		foreach ( $this->enabled_space_ids() as $space_id ) {
			if ( in_array( $slug, $this->type_filter( $space_id ), true ) ) {
				$out[] = $space_id;
			}
		}
		return $out;
	}

	/**
	 * Carry a member-type rename or delete into every Space's auto-join filter.
	 *
	 * The filter stores type SLUGS, so a rename or delete in MemberTypeService
	 * must rewrite them here. A Space whose filter loses its last type has
	 * auto-join switched off: an empty filter means "every new member", which is
	 * not what its owner chose (owner decision, card 10570367781).
	 *
	 * @since 1.3.1
	 *
	 * @param string      $old_slug The slug being renamed or removed.
	 * @param string|null $new_slug The new slug, or null when the type is deleted.
	 * @return int Spaces whose filter changed.
	 */
	public function rewrite_type_slug( string $old_slug, ?string $new_slug ): int {
		$old_slug = sanitize_key( $old_slug );
		$new_slug = null === $new_slug ? '' : sanitize_key( $new_slug );
		if ( '' === $old_slug || $old_slug === $new_slug ) {
			return 0;
		}

		// The live list (and the Space field sanitizer) must already know the new slug, whatever
		// order the caller cleared its caches in; otherwise the rename would read as a delete.
		( new \BuddyNext\Core\CacheService() )->delete( 'bn_member_types_all' );

		global $wpdb;

		// Only Spaces that set a filter carry this key; the LIKE narrows, the exact match is below.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT bn_space_id, meta_value FROM {$wpdb->bn_spacemeta} WHERE meta_key = %s AND meta_value LIKE %s",
				self::TYPES_KEY,
				'%' . $wpdb->esc_like( $old_slug ) . '%'
			),
			ARRAY_A
		);

		$changed = 0;
		foreach ( $rows as $row ) {
			$slugs = self::parse( (string) $row['meta_value'] );
			if ( ! in_array( $old_slug, $slugs, true ) ) {
				continue;
			}
			$slugs = array_map( static fn( string $s ): string => $s === $old_slug ? $new_slug : $s, $slugs );
			if ( $this->store_filter( (int) $row['bn_space_id'], $slugs ) ) {
				++$changed;
			}
		}

		return $changed;
	}

	/**
	 * Drop slugs of member types that no longer exist from one batch of Space filters.
	 *
	 * A one-off 1.3.1 upgrade step: before 1.3.1 a rename or delete left the old
	 * slug behind, so the filter matched nobody, and the Space settings screen
	 * showed it empty - one save away from auto-joining everyone. Dead slugs are
	 * removed; a filter left empty switches auto-join off, as a delete does now.
	 * Keyset by meta id, STALE_SLUG_BATCH rows per call.
	 *
	 * @since 1.3.1
	 *
	 * @param int $after_id Last meta id the previous batch read.
	 * @return int Last meta id read, or 0 when nothing is left (or a write failed).
	 */
	public function drop_unknown_type_slugs( int $after_id ): int {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT meta_id, bn_space_id, meta_value FROM {$wpdb->bn_spacemeta}
				 WHERE meta_key = %s AND meta_id > %d AND meta_value <> ''
				 ORDER BY meta_id
				 LIMIT %d",
				self::TYPES_KEY,
				$after_id,
				self::STALE_SLUG_BATCH
			),
			ARRAY_A
		);
		if ( array() === $rows ) {
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return 0;
		}

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$live = self::live_slugs();

		foreach ( $rows as $row ) {
			$slugs = self::parse( (string) $row['meta_value'] );
			$kept  = array_values( array_intersect( $slugs, $live ) );
			if ( $kept === $slugs ) {
				continue;
			}
			if ( ! $this->store_filter( (int) $row['bn_space_id'], $kept ) ) {
				// Stop without advancing past a Space that was not repaired.
				error_log( 'BuddyNext: auto-join type clean-up stopped at space ' . (int) $row['bn_space_id'] . ': ' . $wpdb->last_error ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				return 0;
			}
		}

		return (int) end( $rows )['meta_id'];
	}

	/**
	 * Save a Space's auto-join filter; an emptied filter switches auto-join off.
	 *
	 * @param int      $space_id Space ID.
	 * @param string[] $slugs    New filter (blanks dropped).
	 * @return bool False when a write failed.
	 */
	private function store_filter( int $space_id, array $slugs ): bool {
		// Decide emptiness on LIVE types: a filter holding only slugs of deleted types is empty
		// to every reader, and must not stay on.
		$slugs = array_values( array_intersect( array_unique( array_filter( $slugs ) ), self::live_slugs() ) );
		$value = implode( ',', $slugs );
		if ( array() === $slugs ) {
			update_space_meta( $space_id, 'auto_join_on_signup', '0' );
		}
		update_space_meta( $space_id, self::TYPES_KEY, $value );

		// update_metadata() also returns false for an unchanged value, so read back instead. If the
		// field sanitizer dropped a slug, the stored filter is not what was meant: fail closed.
		if ( (string) get_space_meta( $space_id, self::TYPES_KEY, true ) !== $value ) {
			update_space_meta( $space_id, 'auto_join_on_signup', '0' );
			return false;
		}

		return array() !== $slugs || '0' === (string) get_space_meta( $space_id, 'auto_join_on_signup', true );
	}

	/**
	 * Member-type slugs that exist now: the same list the Space settings form offers and
	 * its sanitizer accepts (FieldType::member_type_options()).
	 *
	 * @since 1.3.1
	 *
	 * @return string[]
	 */
	public static function live_slugs(): array {
		return array_map( 'strval', array_keys( \BuddyNext\Profile\FieldType::member_type_options() ) );
	}

	/**
	 * Whether a submitted type filter named types but none of them still exists.
	 *
	 * The field sanitizer drops unknown slugs, so such a submission would be stored
	 * empty, and an empty filter means "every new member". Callers turn auto-join
	 * off instead (fail closed).
	 *
	 * @since 1.3.1
	 *
	 * @param mixed $raw Submitted value: an array of slugs or a comma-joined string.
	 * @return bool
	 */
	public static function names_only_dead_types( mixed $raw ): bool {
		$slugs = is_array( $raw ) ? array_map( 'strval', $raw ) : self::parse( (string) $raw );
		$slugs = array_values( array_filter( array_map( static fn( string $s ): string => sanitize_key( $s ), $slugs ) ) );
		return array() !== $slugs && array() === array_intersect( $slugs, self::live_slugs() );
	}

	/**
	 * Split a stored filter into slugs.
	 *
	 * @param string $raw Comma-joined slugs.
	 * @return string[]
	 */
	private static function parse( string $raw ): array {
		return array_values( array_filter( array_map( 'trim', explode( ',', $raw ) ) ) );
	}

	/**
	 * Space IDs with `auto_join_on_signup` enabled. Indexed meta lookup over the small
	 * set of auto-join spaces; runs only on signup / type-assignment events.
	 *
	 * @return int[]
	 */
	private function enabled_space_ids(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			"SELECT bn_space_id FROM {$wpdb->bn_spacemeta}
			 WHERE meta_key = 'auto_join_on_signup' AND meta_value = '1'"
		);

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * A space's member-type filter as a list of slugs (empty = applies to all).
	 *
	 * @param int $space_id Space ID.
	 * @return string[]
	 */
	private function type_filter( int $space_id ): array {
		return self::parse( (string) get_space_meta( $space_id, self::TYPES_KEY, true ) );
	}
}
