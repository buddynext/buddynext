<?php
/**
 * BuddyNext — repair for member handles that cannot be mentioned.
 *
 * A `user_nicename` holding characters the mention parsers stop at — an email
 * address, typically, written straight into the column by a migration — makes
 * that member silently unmentionable. BuddyNext never writes such a value
 * ({@see \BuddyNext\Profile\Handle} for why); it only arrives by import.
 *
 * This is the ONE implementation of finding and repairing them. The WP-CLI
 * command, the admin warning's count, and the admin "Repair" button all call it,
 * so the three entry points cannot drift — the same rows are found and normalised
 * the same way whichever door the owner comes through.
 *
 * @package BuddyNext\Profile
 */

declare( strict_types=1 );

namespace BuddyNext\Profile;

/**
 * Finds and normalises unmentionable member handles.
 */
final class HandleRepair {

	/**
	 * Rows scanned per chunk. A community may hold many thousands of members.
	 */
	private const CHUNK = 500;

	/**
	 * Most renames per upgrade batch. Each rename checks the handle history (a
	 * LIKE over every member's history, ~50 ms at 100k members), so a batch of
	 * fully email-shaped members stops here and the next batch resumes after it.
	 */
	private const RENAME_BATCH = 50;

	/**
	 * Seconds one upgrade batch may run before it stops and the chain resumes
	 * after the last member it reached.
	 */
	private const TIME_BUDGET = 20;

	/**
	 * Transient the Members screen caches the count in.
	 */
	public const COUNT_CACHE = 'bn_unmentionable_handles';

	/**
	 * Members whose nicename falls outside the handle contract.
	 *
	 * Filtered in PHP rather than by a SQL character class: collation decides what
	 * a range like `a-z` means in MySQL, so a REGEXP alone could disagree with the
	 * PCRE the parsers actually run. SQL narrows to candidates, PHP decides.
	 *
	 * @param int $limit Hard ceiling on rows returned (0 = no limit).
	 * @return array<int,array{ID:int,user_nicename:string}>
	 */
	public function find_unsafe( int $limit = 0 ): array {
		global $wpdb;

		$out     = array();
		$offset  = 0;
		$fetched = 0;

		do {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$batch = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID, user_nicename FROM {$wpdb->users}
					 WHERE user_nicename REGEXP '[^a-zA-Z0-9_-]'
					 ORDER BY ID ASC LIMIT %d OFFSET %d",
					self::CHUNK,
					$offset
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			$batch = (array) $batch;

			foreach ( $batch as $row ) {
				if ( ! Handle::is_safe( (string) $row['user_nicename'] ) ) {
					$out[] = array(
						'ID'            => (int) $row['ID'],
						'user_nicename' => (string) $row['user_nicename'],
					);
					if ( $limit > 0 && count( $out ) >= $limit ) {
						return $out;
					}
				}
			}

			$offset += self::CHUNK;
			$fetched = count( $batch );
		} while ( self::CHUNK === $fetched );

		return $out;
	}

	/**
	 * How many members cannot be mentioned, cached.
	 *
	 * The condition only changes on import or repair, so re-scanning a large
	 * roster on every admin render — for an answer that is almost always zero —
	 * would be wasteful. Both writers of the underlying data clear this key.
	 *
	 * @param bool $fresh Skip the cache and recount.
	 * @return int
	 */
	public function count_unsafe( bool $fresh = false ): int {
		if ( ! $fresh ) {
			$cached = get_transient( self::COUNT_CACHE );
			if ( false !== $cached ) {
				return (int) $cached;
			}
		}

		$count = count( $this->find_unsafe() );
		set_transient( self::COUNT_CACHE, $count, 12 * HOUR_IN_SECONDS );

		return $count;
	}

	/**
	 * Normalise every unmentionable handle to WordPress's own nicename rules.
	 *
	 * Writes through `wp_update_user()`, not a direct query, so each row ends up
	 * indistinguishable from one core wrote itself — same sanitisation, same cache
	 * invalidation. A handle with nothing usable left (`@@@`) is SKIPPED, never
	 * written as an empty nicename, which would break the member's profile URL.
	 *
	 * @param bool $dry_run Report what would change without writing.
	 * @return array{repaired:int,skipped:int,changes:array<int,array{id:int,from:string,to:string}>,skips:array<int,array{id:int,from:string}>}
	 */
	public function repair_all( bool $dry_run = false ): array {
		$repaired = 0;
		$skipped  = 0;
		$changes  = array();
		$skips    = array();

		foreach ( $this->find_unsafe() as $row ) {
			$user_id = (int) $row['ID'];
			$current = (string) $row['user_nicename'];
			$safe    = Handle::make_safe( $current );

			if ( '' === $safe ) {
				++$skipped;
				$skips[] = array(
					'id'   => $user_id,
					'from' => $current,
				);
				continue;
			}

			$safe = $this->unique_nicename( $safe, $user_id );

			if ( ! $dry_run ) {
				$result = wp_update_user(
					array(
						'ID'            => $user_id,
						'user_nicename' => $safe,
					)
				);

				if ( is_wp_error( $result ) ) {
					++$skipped;
					$skips[] = array(
						'id'   => $user_id,
						'from' => $current,
					);
					continue;
				}
			}

			++$repaired;
			$changes[] = array(
				'id'   => $user_id,
				'from' => $current,
				'to'   => $safe,
			);
		}

		if ( ! $dry_run ) {
			delete_transient( self::COUNT_CACHE );
		}

		return array(
			'repaired' => $repaired,
			'skipped'  => $skipped,
			'changes'  => $changes,
			'skips'    => $skips,
		);
	}

	/**
	 * Members whose BuddyNext handle never reached WordPress's nicename.
	 *
	 * Before 1.1.6 the settings screen wrote `bn_profile_slug` and nothing else, so
	 * a member who renamed themselves ended up with two public identities: BuddyNext
	 * showed the new one on their profile and in mentions, while WordPress core,
	 * `/wp/v2/users`, the author archive and every partner plugin that reads
	 * `user_nicename` kept showing the old one. Both resolve inside BuddyNext, which
	 * is why nobody noticed — the split is only visible from outside it.
	 *
	 * {@see Handle::set()} writes both fields, so no NEW row can diverge; these are
	 * the ones already on disk.
	 *
	 * @since 1.1.6
	 *
	 * @param int $limit Hard ceiling on rows returned (0 = no limit).
	 * @return array<int,array{ID:int,user_nicename:string,handle:string}>
	 */
	public function find_divergent( int $limit = 0 ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT u.ID, u.user_nicename, m.meta_value AS handle
				 FROM {$wpdb->users} u
				 INNER JOIN {$wpdb->usermeta} m
				         ON m.user_id = u.ID AND m.meta_key = %s
				 WHERE m.meta_value <> '' AND m.meta_value <> u.user_nicename
				 ORDER BY u.ID ASC",
				'bn_profile_slug'
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$out = array();

		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'ID'            => (int) $row['ID'],
				'user_nicename' => (string) $row['user_nicename'],
				'handle'        => (string) $row['handle'],
			);

			if ( $limit > 0 && count( $out ) >= $limit ) {
				break;
			}
		}

		return $out;
	}

	/**
	 * Collapse every divergent member onto a single identity.
	 *
	 * Both directions go through {@see Handle::set()} — the only writer — so the
	 * result is a row indistinguishable from one a member produced themselves,
	 * abandoned identities land in the handle history, and a collision or an
	 * out-of-bounds legacy handle comes back as an error instead of a silent `-2`.
	 *
	 * @since 1.1.6
	 *
	 * @param bool   $dry_run Report what would change without writing.
	 * @param string $prefer  'handle' to keep the BuddyNext handle, 'nicename' to
	 *                        keep WordPress's.
	 * @return array{reconciled:int,skipped:int,changes:array<int,array{id:int,from:string,to:string}>,skips:array<int,array{id:int,from:string,reason:string}>}
	 */
	public function reconcile_all( bool $dry_run = false, string $prefer = 'handle' ): array {
		$reconciled = 0;
		$skipped    = 0;
		$changes    = array();
		$skips      = array();

		foreach ( $this->find_divergent() as $row ) {
			$user_id = (int) $row['ID'];
			$keep    = 'nicename' === $prefer ? $row['user_nicename'] : $row['handle'];
			$lose    = 'nicename' === $prefer ? $row['handle'] : $row['user_nicename'];

			if ( ! $dry_run ) {
				$result = Handle::set( $user_id, $keep );

				if ( is_wp_error( $result ) ) {
					++$skipped;
					$skips[] = array(
						'id'     => $user_id,
						'from'   => $lose,
						'reason' => $result->get_error_message(),
					);
					continue;
				}
			}

			++$reconciled;
			$changes[] = array(
				'id'   => $user_id,
				'from' => $lose,
				'to'   => $keep,
			);
		}

		return array(
			'reconciled' => $reconciled,
			'skipped'    => $skipped,
			'changes'    => $changes,
			'skips'      => $skips,
		);
	}

	/**
	 * Move one batch of members off anything public built from their email address.
	 *
	 * Three cases, each re-read just before the write so a member who changed
	 * something since the scan is left alone:
	 *
	 * - No chosen handle (bn_profile_slug empty) and an email-derived nicename:
	 *   Handle::apply_default() moves them to their default handle.
	 * - A chosen handle whose nicename never followed it (written before 1.1.6,
	 *   when a rename stored only bn_profile_slug) and an email-derived nicename:
	 *   Handle::set() re-applies the chosen handle, so the nicename follows.
	 * - A display name that is an email address: Handle::hide_email_name().
	 *
	 * Old handles stay in the history (reserved, and never answering a lookup
	 * because they are built from the address).
	 *
	 * Keyset over wp_users.ID: at most CHUNK rows scanned, RENAME_BATCH changes
	 * and TIME_BUDGET seconds per call, so the upgrade job holds at any member
	 * count (measured: the scan is ~2 ms per batch at 100k members); a batch that
	 * stops early returns the last member reached, and
	 * UserCleanupListener::on_repair_leftovers() queues the rest.
	 *
	 * @since 1.3.1
	 *
	 * @param int  $after_id Keyset cursor: the last user id already scanned.
	 * @param bool $dry_run  Report only.
	 * @return array{last:int,changes:array<int,array{id:int,from:string,to:string}>,skips:array<int,array{id:int,from:string,reason:string}>}
	 *               `last` is 0 when nothing was left to scan.
	 */
	public function rename_email_shaped( int $after_id, bool $dry_run = false ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT u.ID, u.user_login, u.user_email, u.user_nicename, u.display_name, m.meta_value AS custom
				 FROM {$wpdb->users} u
				 LEFT JOIN {$wpdb->usermeta} m ON m.user_id = u.ID AND m.meta_key = %s
				 WHERE u.ID > %d
				 ORDER BY u.ID ASC LIMIT %d",
				'bn_profile_slug',
				$after_id,
				self::CHUNK
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$out     = array(
			'last'    => 0,
			'changes' => array(),
			'skips'   => array(),
		);
		$started = microtime( true );
		foreach ( $rows as $row ) {
			$user_id     = (int) $row['ID'];
			$out['last'] = $user_id;
			$custom      = (string) $row['custom'];
			$stale       = Handle::is_email_derived( (string) $row['user_nicename'], (string) $row['user_login'], (string) $row['user_email'] )
				&& ( '' === $custom || $custom !== $row['user_nicename'] );
			$email_name  = (bool) is_email( trim( (string) $row['display_name'] ) );
			if ( ! $stale && ! $email_name ) {
				continue;
			}

			// Re-read: the member may have changed their handle or name since the scan.
			clean_user_cache( $user_id );
			$user = get_userdata( $user_id );
			if ( ! $user instanceof \WP_User ) {
				continue;
			}

			if ( $stale ) {
				$this->move_handle( $user, $dry_run, $out );
			}
			if ( $email_name && is_email( trim( (string) $user->display_name ) ) ) {
				$to = 'a name or the handle';
				if ( ! $dry_run ) {
					// The handle move saves the account, and that save already replaces
					// the name (Handle::keep_email_out_of_name()), so read it again.
					Handle::hide_email_name( $user_id );
					$fresh = get_userdata( $user_id );
					if ( ! $fresh instanceof \WP_User || is_email( trim( (string) $fresh->display_name ) ) ) {
						// Refused write, or the member was deleted mid-batch.
						$out['skips'][] = array(
							'id'     => $user_id,
							'from'   => 'display name (an email address)',
							'reason' => __( 'The display name could not be replaced.', 'buddynext' ),
						);
						continue;
					}
					$to = (string) $fresh->display_name;
				}
				$out['changes'][] = array(
					'id'   => $user_id,
					'from' => 'display name (an email address)',
					'to'   => $to,
				);
			}
			if ( count( $out['changes'] ) >= self::RENAME_BATCH || microtime( true ) - $started >= self::TIME_BUDGET ) {
				break;
			}
		}

		return $out;
	}

	/**
	 * Move one member's handle off their address (see rename_email_shaped()).
	 *
	 * @param \WP_User                                                                                                                        $user    Member, freshly read.
	 * @param bool                                                                                                                            $dry_run Report only.
	 * @param array{last:int,changes:array<int,array{id:int,from:string,to:string}>,skips:array<int,array{id:int,from:string,reason:string}>} $out     Batch report.
	 * @return void
	 */
	private function move_handle( \WP_User $user, bool $dry_run, array &$out ): void {
		$user_id = (int) $user->ID;
		$from    = (string) $user->user_nicename;
		$custom  = (string) get_user_meta( $user_id, 'bn_profile_slug', true );
		if ( ! Handle::is_email_derived( $from, (string) $user->user_login, (string) $user->user_email ) || $custom === $from ) {
			return;
		}

		$to = '' === $custom ? Handle::default_for( $user ) : $custom;
		if ( $to === $from ) {
			return;
		}
		if ( ! $dry_run ) {
			$result = '' === $custom ? Handle::apply_default( $user_id, $to ) : Handle::set( $user_id, $custom, true );
			if ( is_wp_error( $result ) && '' !== $custom ) {
				// The chosen handle is taken, reserved or no longer valid: never leave the address-built one.
				$result = Handle::apply_default( $user_id, Handle::default_for( $user ) );
			}
			if ( is_wp_error( $result ) ) {
				$out['skips'][] = array(
					'id'     => $user_id,
					'from'   => $from,
					'reason' => $result->get_error_message(),
				);
				return;
			}
			$fresh = get_userdata( $user_id );
			$to    = $fresh instanceof \WP_User ? (string) $fresh->user_nicename : $to;
		}
		$out['changes'][] = array(
			'id'   => $user_id,
			'from' => $from,
			'to'   => $to,
		);
	}

	/**
	 * A nicename not already taken by a different user.
	 *
	 * Two imported handles can normalise onto the same string — `a.b@corp.com` and
	 * `a-b@corp.com` both reduce to `abcorp-com`. Without this the second write
	 * would collide and core would silently suffix it where nobody saw.
	 *
	 * @param string $base    Candidate nicename.
	 * @param int    $user_id User being repaired.
	 * @return string
	 */
	private function unique_nicename( string $base, int $user_id ): string {
		$candidate = $base;
		$n         = 2;

		while ( true ) {
			$existing = get_user_by( 'slug', $candidate );

			if ( ! $existing || (int) $existing->ID === $user_id ) {
				return $candidate;
			}

			$candidate = $base . '-' . $n;
			++$n;
		}
	}
}
