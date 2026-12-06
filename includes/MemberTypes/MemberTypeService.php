<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * BuddyNext Member Type service.
 *
 * Manages member type definitions and user assignments.
 *
 * Scale design — 100 k members:
 *   Source of truth : bn_member_type_assignments (join table with audit trail)
 *   Fast read cache : wp_usermeta key=bn_member_type (write-through on every assign)
 *                     Powers WP_User_Query meta_query — no custom JOIN in directory hot path.
 *   Object cache    : CacheService keys bn_member_type_{user_id}, bn_member_types_all,
 *                     bn_member_type_count_{type_id}
 *
 * Free tier enforces one type per user in application code.
 * Pro tier removes that constraint without schema changes.
 *
 * @package BuddyNext\MemberTypes
 */

declare( strict_types=1 );

namespace BuddyNext\MemberTypes;

use BuddyNext\Core\CacheService;
use WP_Error;

/**
 * Handles member type CRUD and user assignment.
 */
class MemberTypeService {

	// ── Cache TTL ─────────────────────────────────────────────────────────────

	/**
	 * Cache lifetime in seconds.
	 */
	private const CACHE_TTL = 3600;

	/**
	 * Object-cache key for get_all_with_counts() (types + per-type member count).
	 */
	private const COUNTS_CACHE_KEY = 'bn_member_types_with_counts';

	/**
	 * Background job that brings a type's holders in line after a delete or a slug
	 * rename: args ( type id, slug at the time ). Wired in CronScheduler::init().
	 *
	 * @since 1.3.1
	 */
	public const HOLDERS_HOOK = 'buddynext_member_type_holders_chunk';

	/**
	 * Holders one job run (or the request itself) handles.
	 *
	 * @since 1.3.1
	 */
	public const HOLDERS_BATCH = 500;

	// ── Constructor ───────────────────────────────────────────────────────────

	/**
	 * Constructor.
	 *
	 * @param CacheService $cache Cache service.
	 */
	public function __construct( private CacheService $cache ) {}

	// ── Type definitions ──────────────────────────────────────────────────────

	/**
	 * Return all member types ordered by sort_order.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_all(): array {
		$cached = $this->cache->get( 'bn_member_types_all' );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'bn_member_types';

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			"SELECT * FROM {$table} ORDER BY sort_order ASC, id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			ARRAY_A
		);

		$types = is_array( $rows ) ? $rows : array();
		$this->cache->set( 'bn_member_types_all', $types, self::CACHE_TTL );

		return $types;
	}

	/**
	 * Return all types with a live member count for each.
	 *
	 * Used by the admin types list table where counts are displayed per row.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function get_all_with_counts(): array {
		// Cached: this runs on the hot member-directory path (every render). The
		// GROUP BY scans the whole assignments table, so without a cache it costs
		// a full-table aggregate per page view at scale. Busted on every type
		// create/update/delete and every assign/remove (see COUNTS_CACHE_KEY busts).
		$cached = $this->cache->get( self::COUNTS_CACHE_KEY );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		global $wpdb;
		$types_table       = $wpdb->prefix . 'bn_member_types';
		$assignments_table = $wpdb->prefix . 'bn_member_type_assignments';

		// COUNT(u.ID) over a LEFT JOIN to wp_users counts only assignment rows that
		// still resolve to a real user — an assignment left behind for a deleted user
		// (orphan) has a NULL u.ID and is skipped, so the admin types table never
		// shows an inflated total. Types with no assignments still appear with 0.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			"SELECT t.*, COUNT(u.ID) AS member_count
			   FROM {$types_table} t
			   LEFT JOIN {$assignments_table} a ON a.type_id = t.id
			   LEFT JOIN {$wpdb->users} u ON u.ID = a.user_id
			  GROUP BY t.id
			  ORDER BY t.sort_order ASC, t.id ASC",
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$rows = is_array( $rows ) ? $rows : array();
		$this->cache->set( self::COUNTS_CACHE_KEY, $rows, self::CACHE_TTL );

		return $rows;
	}

	/**
	 * Find a type by its integer ID.
	 *
	 * @param int $id Type ID.
	 * @return array<string, mixed>|null Null when not found.
	 */
	public function get_by_id( int $id ): ?array {
		global $wpdb;
		$table = $wpdb->prefix . 'bn_member_types';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", $id ),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Find a type by its URL slug.
	 *
	 * @param string $slug Type slug.
	 * @return array<string, mixed>|null Null when not found.
	 */
	public function get_by_slug( string $slug ): ?array {
		global $wpdb;
		$table = $wpdb->prefix . 'bn_member_types';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE slug = %s LIMIT 1", $slug ),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Create a new member type.
	 *
	 * @param array<string, mixed> $data {
	 *     Required: 'slug', 'name'. All others optional.
	 *     @type string $slug        URL-safe identifier. Must be unique.
	 *     @type string $name        Display name.
	 *     @type string $description Optional description.
	 *     @type string $color       Badge background hex. Default '#0073aa'.
	 *     @type string $text_color  Badge text hex. Default '#ffffff'.
	 *     @type string $icon_svg    Inline SVG string. Default ''.
	 *     @type int    $sort_order  Sort position. Default 0.
	 *     @type bool   $show_in_dir Appear as directory tab. Default true.
	 *     @type int    $self_select 0 site team only, 1 member any time, 2 member once. Default 0.
	 * }
	 * @return int|WP_Error New type ID on success.
	 */
	public function create( array $data ): int|WP_Error {
		$validated = $this->validate_type_data( $data );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}

		// Slug uniqueness check.
		if ( $this->get_by_slug( $validated['slug'] ) ) {
			return new WP_Error( 'slug_exists', __( 'A member type with this slug already exists.', 'buddynext' ), array( 'status' => 409 ) );
		}

		global $wpdb;
		$table = $wpdb->prefix . 'bn_member_types';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$inserted = $wpdb->insert(
			$table,
			array(
				'slug'        => $validated['slug'],
				'name'        => $validated['name'],
				'description' => $validated['description'],
				'color'       => $validated['color'],
				'text_color'  => $validated['text_color'],
				'icon_svg'    => $validated['icon_svg'],
				'sort_order'  => $validated['sort_order'],
				'show_in_dir' => $validated['show_in_dir'] ? 1 : 0,
				'self_select' => (int) $validated['self_select'],
				'created_at'  => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! $inserted ) {
			return new WP_Error( 'db_error', __( 'Could not save member type.', 'buddynext' ), array( 'status' => 500 ) );
		}

		$new_id = (int) $wpdb->insert_id;

		$this->cache->delete( 'bn_member_types_all' );
		$this->cache->delete( self::COUNTS_CACHE_KEY );
		// Keep the directory's discovery-gated per-type counts (the "By type" / "By
		// role" facets) in lockstep with this cache — same invalidation events.
		\BuddyNext\Profile\MemberDirectoryService::flush_type_counts();

		$type_data       = $validated;
		$type_data['id'] = $new_id;
		do_action( 'buddynext_member_type_created', $new_id, $type_data );

		return $new_id;
	}

	/**
	 * Update an existing member type.
	 *
	 * @param int                  $id   Type ID.
	 * @param array<string, mixed> $data Fields to update (same keys as create()).
	 * @return true|WP_Error
	 */
	public function update( int $id, array $data ): bool|WP_Error {
		$existing = $this->get_by_id( $id );
		if ( ! $existing ) {
			return new WP_Error( 'not_found', __( 'Member type not found.', 'buddynext' ), array( 'status' => 404 ) );
		}

		// Merge with existing so partial updates work.
		$merged = array_merge( $existing, $data );

		$validated = $this->validate_type_data( $merged );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}

		// Slug uniqueness: if slug changed, check it is not taken.
		if ( $validated['slug'] !== $existing['slug'] ) {
			$conflict = $this->get_by_slug( $validated['slug'] );
			if ( $conflict && (int) $conflict['id'] !== $id ) {
				return new WP_Error( 'slug_exists', __( 'A member type with this slug already exists.', 'buddynext' ), array( 'status' => 409 ) );
			}
		}

		global $wpdb;
		$table = $wpdb->prefix . 'bn_member_types';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$table,
			array(
				'slug'        => $validated['slug'],
				'name'        => $validated['name'],
				'description' => $validated['description'],
				'color'       => $validated['color'],
				'text_color'  => $validated['text_color'],
				'icon_svg'    => $validated['icon_svg'],
				'sort_order'  => $validated['sort_order'],
				'show_in_dir' => $validated['show_in_dir'] ? 1 : 0,
				'self_select' => (int) $validated['self_select'],
			),
			array( 'id' => $id ),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d' ),
			array( '%d' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		// When slug changes, update the usermeta read cache for all assigned users
		// AND cascade the rename into every table that stores the SLUG (not the
		// id) as a foreign key. bn_profile_groups.type_restriction is such a
		// column (Installer: VARCHAR(100), written as sanitize_key of the slug),
		// and ProfileService gates a restricted group with
		// `$g_restriction !== $owner_type_slug` — so leaving the OLD slug behind
		// orphans the restricted section for every assigned member. delete()
		// already maintains this column on type removal; rename must too.
		if ( $validated['slug'] !== $existing['slug'] ) {
			$this->rewrite_profile_group_restrictions( (string) $existing['slug'], (string) $validated['slug'] );
		}

		$this->cache->delete( 'bn_member_types_all' );
		$this->cache->delete( self::COUNTS_CACHE_KEY );
		// Keep the directory's discovery-gated per-type counts (the "By type" / "By
		// role" facets) in lockstep with this cache — same invalidation events.
		\BuddyNext\Profile\MemberDirectoryService::flush_type_counts();

		// After the type cache is cleared: the Space field sanitizer checks slugs against live types,
		// and holders' bn_member_type meta (the directory filter) follows the new slug, first
		// batch now, the rest in background batches.
		if ( $validated['slug'] !== $existing['slug'] ) {
			( new \BuddyNext\Spaces\AutoJoinService() )->rewrite_type_slug( (string) $existing['slug'], (string) $validated['slug'] );
			$this->run_holders_chunk( $id, (string) $existing['slug'] );
		}

		return true;
	}

	/**
	 * Delete a member type and cascade all assignments.
	 *
	 * Side effects:
	 *   - Holders are released in batches (run_holders_chunk(): the first in this request,
	 *     the rest as HOLDERS_HOOK jobs): assignment row and bn_member_type usermeta
	 *     removed, buddynext_member_type_removed fired per holder.
	 *   - bn_profile_groups.type_restriction is cleared for groups scoped to this type.
	 *   - Space auto-join filters drop the slug; a filter left empty turns auto-join off.
	 *   - Fires buddynext_member_type_deleted.
	 *
	 * @param int $id Type ID.
	 * @return true|WP_Error
	 */
	public function delete( int $id ): bool|WP_Error {
		$type = $this->get_by_id( $id );
		if ( ! $type ) {
			return new WP_Error( 'not_found', __( 'Member type not found.', 'buddynext' ), array( 'status' => 404 ) );
		}

		global $wpdb;

		// Clear profile group restrictions that referenced this type's slug —
		// through ProfileService, the owner of bn_profile_groups.type_restriction.
		// It flushes the group/field definition cache the column lives in, so the
		// groups do not stay restricted to a type that no longer exists.
		buddynext_service( 'profiles' )->reassign_type_restriction( $type['slug'], null );

		// Delete the type row.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $wpdb->prefix . 'bn_member_types', array( 'id' => $id ), array( '%d' ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$this->cache->delete( 'bn_member_types_all' );
		$this->cache->delete( self::COUNTS_CACHE_KEY );
		// Keep the directory's discovery-gated per-type counts (the "By type" / "By
		// role" facets) in lockstep with this cache — same invalidation events.
		\BuddyNext\Profile\MemberDirectoryService::flush_type_counts();
		$this->cache->delete( 'bn_member_type_count_' . $id );

		// Spaces that auto-join this type drop it; a Space left with no type turns auto-join off.
		( new \BuddyNext\Spaces\AutoJoinService() )->rewrite_type_slug( (string) $type['slug'], null );

		do_action( 'buddynext_member_type_deleted', $id, $type['slug'] );

		// Holders are released after the type row is gone; until their batch runs,
		// get_user_type() reads them as typeless (it drops a cached type no longer in the list).
		// The first batch runs here, the rest in background batches, so a large type cannot time out.
		$this->run_holders_chunk( $id, (string) $type['slug'] );

		return true;
	}

	/**
	 * Bring one batch of a type's holders in line with the type as it is now.
	 *
	 * Type deleted: each holder's assignment row and bn_member_type meta go, and
	 * buddynext_member_type_removed fires per holder (profile cache, Pro conditional
	 * fields listen). Type still there (a slug rename): each holder's meta is set to
	 * the current slug. Handled rows leave the selection, so a run takes the next
	 * batch from the top. A full batch queues the continuation before it starts, so
	 * a run that dies is redone by that copy.
	 *
	 * @since 1.3.1
	 *
	 * @param int    $type_id Type ID.
	 * @param string $slug    The type's slug when the change was made (the removed hook's value).
	 * @return int Holders handled.
	 */
	public function run_holders_chunk( int $type_id, string $slug ): int {
		global $wpdb;
		$assignments_table = $wpdb->prefix . 'bn_member_type_assignments';
		$type              = $this->get_by_id( $type_id );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( null === $type ) {
			$user_ids = $wpdb->get_col(
				$wpdb->prepare( "SELECT user_id FROM {$assignments_table} WHERE type_id = %d ORDER BY id LIMIT %d", $type_id, self::HOLDERS_BATCH )
			);
		} else {
			$user_ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT a.user_id FROM {$assignments_table} a
					   LEFT JOIN {$wpdb->usermeta} m ON m.user_id = a.user_id AND m.meta_key = 'bn_member_type'
					  WHERE a.type_id = %d AND ( m.meta_value IS NULL OR m.meta_value <> %s )
					  ORDER BY a.id LIMIT %d",
					$type_id,
					(string) $type['slug'],
					self::HOLDERS_BATCH
				)
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$user_ids = array_map( 'intval', (array) $user_ids );
		if ( array() === $user_ids ) {
			return 0;
		}

		if ( count( $user_ids ) === self::HOLDERS_BATCH && ! \BuddyNext\Core\CronScheduler::enqueue_once( self::HOLDERS_HOOK, array( $type_id, $slug ) ) ) {
			// No Action Scheduler: finish in this request rather than leave holders behind.
			$done = $this->release_holders( $type, $type_id, $slug, $user_ids );
			return $done + $this->run_holders_chunk( $type_id, $slug );
		}

		return $this->release_holders( $type, $type_id, $slug, $user_ids );
	}

	/**
	 * Apply a deleted or renamed type to a batch of its holders.
	 *
	 * @param array<string,mixed>|null $type     The type now, null when deleted.
	 * @param int                      $type_id  Type ID.
	 * @param string                   $slug     Slug at the time of the change.
	 * @param int[]                    $user_ids Holders in this batch.
	 * @return int Holders handled.
	 */
	private function release_holders( ?array $type, int $type_id, string $slug, array $user_ids ): int {
		foreach ( $user_ids as $user_id ) {
			if ( null === $type ) {
				delete_user_meta( $user_id, 'bn_member_type', $slug );
				$this->cache->delete( 'bn_member_type_' . $user_id );
				do_action( 'buddynext_member_type_removed', $user_id, $slug );
			} else {
				update_user_meta( $user_id, 'bn_member_type', (string) $type['slug'] );
				$this->cache->delete( 'bn_member_type_' . $user_id );
			}
		}

		if ( null === $type ) {
			global $wpdb;
			$placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->prefix}bn_member_type_assignments WHERE type_id = %d AND user_id IN ({$placeholders})",
					...array_merge( array( $type_id ), $user_ids )
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		}

		return count( $user_ids );
	}

	// ── User assignment ───────────────────────────────────────────────────────

	/**
	 * May this member change the type they currently hold?
	 *
	 * Yes when they hold none, or when the one they hold is changeable any time
	 * (self_select = 1). No when an owner assigned it (self_select = 0: staff,
	 * moderator, verified) or when it is a pick-once type (self_select = 2) they
	 * already picked. Admins bypass this; callers check manage_options first.
	 *
	 * @param int $user_id Member whose type is being changed.
	 * @return bool
	 */
	public function may_change_own_type( int $user_id ): bool {
		$current = $this->get_user_type( $user_id );

		if ( ! is_array( $current ) || empty( $current['slug'] ) ) {
			return true;
		}

		return 1 === (int) $current['self_select'];
	}

	/**
	 * Whether a type row still exists with the same id and slug.
	 *
	 * @param array<string, mixed> $type Type row.
	 * @return bool
	 */
	private function is_current_type( array $type ): bool {
		foreach ( $this->get_all() as $row ) {
			if ( (int) ( $type['id'] ?? 0 ) === (int) $row['id'] ) {
				return (string) ( $type['slug'] ?? '' ) === (string) $row['slug'];
			}
		}
		return false;
	}

	/**
	 * Return the single member type assigned to a user, or null.
	 *
	 * Read path (ordered by speed):
	 *   1. CacheService object cache.
	 *   2. wp_usermeta bn_member_type (indexed, no custom table JOIN).
	 *   3. bn_member_type_assignments JOIN bn_member_types (source of truth).
	 *
	 * @param int $user_id WordPress user ID.
	 * @return array<string, mixed>|null Type row or null when unassigned.
	 */
	public function get_user_type( int $user_id ): ?array {
		$cache_key = 'bn_member_type_' . $user_id;
		$cached    = $this->cache->get( $cache_key );

		// CacheService::get() returns null (not false) on a miss, and set() only
		// ever stores an array or the 'none' sentinel — never null — so a real
		// cache hit is `null !== $cached`. Checking `false !==` treated every
		// miss (null) as a hit and returned null without reading usermeta/the DB.
		if ( 'none' === $cached ) {
			return null;
		}
		// A cached type that is no longer in the type list (deleted, or renamed while this
		// holder waits for its background batch) is stale: read it again below. The list
		// is itself cached and is cleared on every type write, so this adds no query.
		if ( is_array( $cached ) && $this->is_current_type( $cached ) ) {
			return $cached;
		}

		// Fast path: usermeta read cache.
		$slug = (string) get_user_meta( $user_id, 'bn_member_type', true );

		if ( '' !== $slug ) {
			$type = $this->get_by_slug( $slug );
			// A slug no type has is a stale read cache (type deleted or renamed, holders still
			// being updated in the background): fall through to the assignment table.
			if ( null !== $type ) {
				$this->cache->set( $cache_key, $type, self::CACHE_TTL );
				return $type;
			}
		}

		// Slow path: authoritative join table (first access, or usermeta was cleared).
		global $wpdb;
		$types_table       = $wpdb->prefix . 'bn_member_types';
		$assignments_table = $wpdb->prefix . 'bn_member_type_assignments';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT t.* FROM {$types_table} t
				  INNER JOIN {$assignments_table} a ON a.type_id = t.id
				  WHERE a.user_id = %d
				  ORDER BY a.assigned_at ASC
				  LIMIT 1",
				$user_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$type = is_array( $row ) ? $row : null;

		if ( $type ) {
			// Warm the usermeta read cache so future directory queries are fast.
			update_user_meta( $user_id, 'bn_member_type', $type['slug'] );
		}

		$this->cache->set( $cache_key, $type ?? 'none', self::CACHE_TTL );

		return $type;
	}

	/**
	 * Build the public "badge" representation of a user's member type.
	 *
	 * Single source of truth for the { slug, name, icon_svg, color, text_color }
	 * shape consumed by BOTH the member directory and the profile response, so
	 * the two can never drift. Returns null for an unassigned member — a present
	 * key with a null value at the API boundary — never a half-populated object.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return array{slug:string,name:string,icon_svg:string,color:string,text_color:string}|null
	 */
	public function badge_for( int $user_id ): ?array {
		$type = $this->get_user_type( $user_id );
		if ( ! is_array( $type ) || empty( $type['slug'] ) ) {
			return null;
		}
		return array(
			'slug'       => (string) $type['slug'],
			'name'       => (string) ( $type['name'] ?? '' ),
			// Re-sanitised on output so clients can render the badge icon inline
			// exactly like the server member-card.
			'icon_svg'   => self::render_icon_svg( (string) ( $type['icon_svg'] ?? '' ) ),
			'color'      => (string) ( $type['color'] ?? '' ),
			// The readable text colour for that background, exactly as the server
			// member card and profile hero paint it, so every client shows the same pair.
			'text_color' => '' !== (string) ( $type['color'] ?? '' )
				? buddynext_readable_text_color( (string) $type['color'], (string) ( $type['text_color'] ?? '' ) )
				: (string) ( $type['text_color'] ?? '' ),
		);
	}

	/**
	 * Assign a member type to a user.
	 *
	 * Free tier: removes any existing type before assigning (single-type enforcement).
	 * The uq_user_type constraint prevents duplicate assignments under concurrent writes.
	 *
	 * @param int $user_id     WordPress user ID.
	 * @param int $type_id     Type ID to assign.
	 * @param int $assigned_by User ID performing the assignment (0 = self).
	 * @return true|WP_Error
	 */
	public function assign_type( int $user_id, int $type_id, int $assigned_by = 0 ): bool|WP_Error {
		$type = $this->get_by_id( $type_id );
		if ( ! $type ) {
			return new WP_Error( 'not_found', __( 'Member type not found.', 'buddynext' ), array( 'status' => 404 ) );
		}

		if ( ! get_userdata( $user_id ) ) {
			return new WP_Error( 'invalid_user', __( 'Member not found.', 'buddynext' ), array( 'status' => 404 ) );
		}

		// Record the previous type slug for the action hook.
		$previous = $this->get_user_type( $user_id );
		$old_slug = $previous ? (string) $previous['slug'] : '';

		global $wpdb;
		$assignments_table = $wpdb->prefix . 'bn_member_type_assignments';

		// Free-tier single-type enforcement: remove all existing assignments first.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $assignments_table, array( 'user_id' => $user_id ), array( '%d' ) );

		// Insert new assignment. uq_user_type prevents double-write under race conditions.
		$inserted = $wpdb->insert(
			$assignments_table,
			array(
				'user_id'     => $user_id,
				'type_id'     => $type_id,
				'assigned_by' => $assigned_by,
				'assigned_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%d', '%s' )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! $inserted ) {
			return new WP_Error( 'db_error', __( 'Could not assign member type.', 'buddynext' ), array( 'status' => 500 ) );
		}

		// Write-through: keep usermeta in sync for fast WP_User_Query directory filtering.
		update_user_meta( $user_id, 'bn_member_type', $type['slug'] );

		// Bust caches.
		$this->cache->delete( 'bn_member_type_' . $user_id );
		$this->cache->delete( 'bn_member_type_count_' . $type_id );
		$this->cache->delete( self::COUNTS_CACHE_KEY );
		// Keep the directory's discovery-gated per-type counts (the "By type" / "By
		// role" facets) in lockstep with this cache — same invalidation events.
		\BuddyNext\Profile\MemberDirectoryService::flush_type_counts();
		if ( $previous ) {
			$this->cache->delete( 'bn_member_type_count_' . $previous['id'] );
		}

		do_action( 'buddynext_member_type_assigned', $user_id, (string) $type['slug'], $old_slug );

		return true;
	}

	/**
	 * Remove the assigned member type from a user.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return bool True if a type was removed, false if user had no type.
	 */
	public function remove_user_type( int $user_id ): bool {
		$existing = $this->get_user_type( $user_id );

		global $wpdb;
		$assignments_table = $wpdb->prefix . 'bn_member_type_assignments';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$deleted = $wpdb->delete( $assignments_table, array( 'user_id' => $user_id ), array( '%d' ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		delete_user_meta( $user_id, 'bn_member_type' );

		$this->cache->delete( 'bn_member_type_' . $user_id );
		$this->cache->delete( self::COUNTS_CACHE_KEY );
		// Keep the directory's discovery-gated per-type counts (the "By type" / "By
		// role" facets) in lockstep with this cache — same invalidation events.
		\BuddyNext\Profile\MemberDirectoryService::flush_type_counts();
		if ( $existing ) {
			$this->cache->delete( 'bn_member_type_count_' . $existing['id'] );
			do_action( 'buddynext_member_type_removed', $user_id, (string) $existing['slug'] );
		}

		return (bool) $deleted;
	}

	/**
	 * Return the number of users assigned to a specific type.
	 *
	 * Cached to avoid per-request COUNT queries in admin stats.
	 *
	 * @param int $type_id Type ID.
	 * @return int
	 */
	public function get_type_member_count( int $type_id ): int {
		$cache_key = 'bn_member_type_count_' . $type_id;
		$cached    = $this->cache->get( $cache_key );

		// CacheService::get() returns null (not false) on a miss, so checking
		// `false !==` treated every miss as a hit and returned (int) null = 0 —
		// the count was permanently 0. Detect the real miss with `null !==`.
		if ( null !== $cached ) {
			return (int) $cached;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'bn_member_type_assignments';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$count = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE type_id = %d", $type_id )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$this->cache->set( $cache_key, $count, self::CACHE_TTL );

		return $count;
	}

	/**
	 * Return user IDs assigned to a given type slug.
	 *
	 * Used for admin export and bulk operations.
	 * For directory display, prefer WP_User_Query with meta_query on bn_member_type usermeta.
	 *
	 * @param string $slug     Type slug.
	 * @param int    $limit    Max rows. Default 200.
	 * @param int    $offset   Row offset for batching. Default 0.
	 * @return int[]
	 */
	public function get_user_ids_by_type( string $slug, int $limit = 200, int $offset = 0 ): array {
		global $wpdb;
		$assignments_table = $wpdb->prefix . 'bn_member_type_assignments';
		$types_table       = $wpdb->prefix . 'bn_member_types';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT a.user_id
				   FROM {$assignments_table} a
				   INNER JOIN {$types_table} t ON t.id = a.type_id
				   WHERE t.slug = %s
				   ORDER BY a.assigned_at DESC
				   LIMIT %d OFFSET %d",
				$slug,
				$limit,
				$offset
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return is_array( $ids ) ? array_map( 'absint', $ids ) : array();
	}

	/**
	 * Member type names for a set of users, in one query.
	 *
	 * For the Members admin list and the CSV export, which show the type of a whole page of people at once.
	 * A member with no type is absent from the result.
	 *
	 * @param int[] $user_ids User IDs (a page, not the whole site).
	 * @return array<int,string[]> User ID => type names.
	 */
	public function names_for_users( array $user_ids ): array {
		$user_ids = array_values( array_filter( array_map( 'absint', $user_ids ) ) );
		if ( array() === $user_ids ) {
			return array();
		}

		global $wpdb;
		$assignments_table = $wpdb->prefix . 'bn_member_type_assignments';
		$types_table       = $wpdb->prefix . 'bn_member_types';
		$placeholders      = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.user_id, t.name
				   FROM {$assignments_table} a
				   INNER JOIN {$types_table} t ON t.id = a.type_id
				   WHERE a.user_id IN ({$placeholders})
				   ORDER BY t.sort_order ASC, t.id ASC",
				...$user_ids
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		$out = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['user_id'] ][] = (string) $row['name'];
		}
		return $out;
	}

	/**
	 * Run a WP_User_Query only for the members of one type.
	 *
	 * Adds one indexed condition (assignments.type_id) to that single query and removes itself straight after,
	 * so it never touches another query in the request. Paging and the total stay in SQL; there is no loop over
	 * users. An unknown slug returns nothing rather than everyone.
	 *
	 * @param string   $slug Type slug.
	 * @param callable $run  Runs the query; its return value is passed back.
	 * @return mixed
	 */
	public function within_type( string $slug, callable $run ) {
		$type    = '' !== $slug ? $this->get_by_slug( $slug ) : null;
		$type_id = (int) ( $type['id'] ?? 0 );

		$restrict = static function ( \WP_User_Query $query ) use ( $type_id ): void {
			global $wpdb;
			$query->query_where .= $wpdb->prepare(
				" AND {$wpdb->users}.ID IN (SELECT user_id FROM {$wpdb->prefix}bn_member_type_assignments WHERE type_id = %d)",
				$type_id
			);
		};

		add_action( 'pre_user_query', $restrict );
		try {
			return $run();
		} finally {
			remove_action( 'pre_user_query', $restrict );
		}
	}

	// ── Private helpers ───────────────────────────────────────────────────────

	/**
	 * Validate and sanitize type data for create/update.
	 *
	 * @param array<string, mixed> $data Raw input.
	 * @return array<string, mixed>|WP_Error Cleaned data or error.
	 */
	private function validate_type_data( array $data ): array|WP_Error {
		$slug = sanitize_key( (string) ( $data['slug'] ?? '' ) );
		if ( '' === $slug ) {
			return new WP_Error( 'invalid_slug', __( 'Member type slug is required.', 'buddynext' ), array( 'status' => 400 ) );
		}

		$name = sanitize_text_field( (string) ( $data['name'] ?? '' ) );
		if ( '' === $name ) {
			return new WP_Error( 'invalid_name', __( 'Member type name is required.', 'buddynext' ), array( 'status' => 400 ) );
		}

		$color = sanitize_hex_color( (string) ( $data['color'] ?? '#0073aa' ) );
		if ( ! $color ) {
			$color = '#0073aa';
		}

		$text_color = sanitize_hex_color( (string) ( $data['text_color'] ?? '#ffffff' ) );
		if ( ! $text_color ) {
			$text_color = '#ffffff';
		}

		return array(
			'slug'        => $slug,
			'name'        => $name,
			'description' => sanitize_textarea_field( (string) ( $data['description'] ?? '' ) ),
			'color'       => $color,
			'text_color'  => $text_color,
			'icon_svg'    => wp_kses( (string) ( $data['icon_svg'] ?? '' ), self::allowed_svg_tags() ),
			'sort_order'  => (int) ( $data['sort_order'] ?? 0 ),
			'show_in_dir' => ! empty( $data['show_in_dir'] ),
			'self_select' => self::self_select_mode( $data['self_select'] ?? 0 ),
		);
	}

	/**
	 * Who may give a member this type, as stored in `self_select`.
	 *
	 * 0 = the site team only. 1 = the member, and they may change it any time.
	 * 2 = the member picks it once (at sign-up, or the first time on their
	 * profile); after that only the site team changes it.
	 *
	 * @param mixed $value Submitted value (bool or 0/1/2).
	 * @return int
	 */
	public static function self_select_mode( $value ): int {
		$mode = (int) $value;
		return in_array( $mode, array( 0, 1, 2 ), true ) ? $mode : 0;
	}

	/**
	 * Allowed HTML tags for SVG icon sanitisation.
	 *
	 * @return array<string, array<string, bool>>
	 */
	private static function allowed_svg_tags(): array {
		return array(
			'svg'      => array(
				'xmlns'           => true,
				'viewbox'         => true,
				'width'           => true,
				'height'          => true,
				'fill'            => true,
				'stroke'          => true,
				'stroke-width'    => true,
				'stroke-linecap'  => true,
				'stroke-linejoin' => true,
				'aria-hidden'     => true,
			),
			'path'     => array(
				'd'               => true,
				'fill'            => true,
				'stroke'          => true,
				'stroke-width'    => true,
				'stroke-linecap'  => true,
				'stroke-linejoin' => true,
			),
			'circle'   => array(
				'cx'           => true,
				'cy'           => true,
				'r'            => true,
				'fill'         => true,
				'stroke'       => true,
				'stroke-width' => true,
			),
			'rect'     => array(
				'x'      => true,
				'y'      => true,
				'width'  => true,
				'height' => true,
				'rx'     => true,
				'fill'   => true,
			),
			'polyline' => array(
				'points'       => true,
				'fill'         => true,
				'stroke'       => true,
				'stroke-width' => true,
			),
			'line'     => array(
				'x1'           => true,
				'y1'           => true,
				'x2'           => true,
				'y2'           => true,
				'stroke'       => true,
				'stroke-width' => true,
			),
			'g'        => array(
				'fill'   => true,
				'stroke' => true,
			),
		);
	}

	/**
	 * Sanitise a member-type icon SVG for safe frontend output.
	 *
	 * The stored value is already wp_kses-filtered on save, but frontend
	 * surfaces (profile hero, member cards, directory grid) re-filter on output
	 * as defense-in-depth so an admin-supplied SVG can never inject markup the
	 * allowlist forbids. Returns '' for an empty/whitespace string so callers
	 * can render nothing without a separate guard. The result is already
	 * escaped (wp_kses), so callers echo it directly.
	 *
	 * @param string $svg Raw stored icon SVG.
	 * @return string Sanitised SVG markup, or '' when blank.
	 */
	public static function render_icon_svg( string $svg ): string {
		$svg = trim( $svg );
		if ( '' === $svg ) {
			return '';
		}
		return wp_kses( $svg, self::allowed_svg_tags() );
	}

	/**
	 * Cascade a member-type slug rename into bn_profile_groups.type_restriction.
	 *
	 * The type_restriction column stores the member-type SLUG, not its id (see Installer's
	 * schema + ProfileFieldsManager, which saves sanitize_key( $slug )). The
	 * profile group gate compares it against the viewer/owner's CURRENT type slug
	 * (ProfileService::get_profile / get_registration_fields), so a renamed type
	 * whose groups still carry the OLD slug matches nobody — the restricted
	 * section silently disappears for every assigned member. One bounded UPDATE
	 * keeps the two in step; the group/field definition caches are then flushed so
	 * the change is visible on the next request.
	 *
	 * @param string $old_slug Slug the groups are currently restricted to.
	 * @param string $new_slug Slug the type was renamed to.
	 * @return void
	 */
	private function rewrite_profile_group_restrictions( string $old_slug, string $new_slug ): void {
		if ( '' === $old_slug || '' === $new_slug || $old_slug === $new_slug ) {
			return;
		}

		// Re-point restricted groups from the old slug to the new one through
		// ProfileService, the owner of bn_profile_groups.type_restriction. It
		// flushes the group/field definition cache that column lives in, so the
		// rename does not stay invisible until the caches expire.
		buddynext_service( 'profiles' )->reassign_type_restriction( $old_slug, $new_slug );
	}
}
