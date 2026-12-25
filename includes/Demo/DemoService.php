<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * The demo for REST and the abilities: what is there, build it in short steps, remove it.
 *
 * @package BuddyNext\Demo
 */

declare( strict_types=1 );

namespace BuddyNext\Demo;

use WP_Error;

/**
 * Checks the input and words the answer; DemoDataService does the work.
 */
final class DemoService {

	/**
	 * The kinds of content that can be asked for.
	 *
	 * @param array<string,string> $profile Content pack profile.
	 * @return array<int, array{id:string, label:string, default:int, max:int}>
	 */
	public function kinds( array $profile = array() ): array {
		$labels  = array(
			'members'       => __( 'Members with a photo, a cover and a filled-in profile', 'buddynext' ),
			'spaces'        => __( 'Spaces of every type, with members and categories', 'buddynext' ),
			'posts'         => __( 'Posts, links, photos, a poll and shares, with comments, replies, mentions and reactions', 'buddynext' ),
			'albums'        => __( 'Photo albums in spaces and on a profile', 'buddynext' ),
			'conversations' => __( 'Direct messages and a group chat between demo members', 'buddynext' ),
		);
		$content = DemoDataService::content( $profile );
		$kinds   = array();
		foreach ( $labels as $id => $label ) {
			$count = count( $content[ $id ] );
			if ( $count > 0 ) {
				$kinds[] = array(
					'id'      => $id,
					'label'   => $label,
					'default' => $count,
					'max'     => $count,
				);
			}
		}
		/**
		 * The kinds of demo content. An add-on names what it makes on buddynext_demo_extras.
		 *
		 * @since 1.3.5
		 * @param array<int, array{id:string, label:string, default:int, max:int}> $kinds The kinds.
		 */
		return array_values( (array) apply_filters( 'buddynext_demo_kinds', $kinds ) );
	}

	/**
	 * What demo content is on the site.
	 *
	 * @return array{present:bool, complete:bool, next_step:?string, counts:array<string,int>, build:string}
	 */
	public function state(): array {
		$builder = new DemoDataService();
		$next    = $builder->next_step();
		return array(
			'present'   => $builder->is_seeded(),
			'complete'  => $builder->is_seeded() && null === $next,
			'next_step' => $next,
			'counts'    => array_map( 'count', self::ids( $builder->record() ) ),
			'build'     => (string) ( $builder->record()['build'] ?? '' ),
		);
	}

	/**
	 * Build the demo, one step at a time. Send next_step back as step until it is null.
	 *
	 * @param array<string,mixed> $input kinds, profile, people, start_date, dry_run, step.
	 * @return array<string,mixed>|WP_Error
	 */
	public function seed( array $input ): array|WP_Error {
		$builder = new DemoDataService();
		$step    = (string) ( $input['step'] ?? '' );
		$start   = (string) ( $input['start_date'] ?? '' );
		$people  = array_values( array_unique( array_map( 'intval', (array) ( $input['people'] ?? array() ) ) ) );
		$profile = array_map( 'strval', array_filter( (array) ( $input['profile'] ?? array() ), 'is_scalar' ) );
		$notes   = array();

		$asked = array();
		$kinds = array_column( $this->kinds( $profile ), null, 'id' );
		foreach ( (array) ( $input['kinds'] ?? array() ) as $id => $count ) {
			if ( ! isset( $kinds[ $id ] ) ) {
				/* translators: 1: what was asked for, 2: comma-separated kinds. */
				return $this->refuse( sprintf( __( 'Nothing was added. There is no kind called %1$s here. Kinds: %2$s.', 'buddynext' ), (string) $id, implode( ', ', array_keys( $kinds ) ) ) );
			}
			$count = filter_var( $count, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
			if ( false === $count ) {
				/* translators: %s: kind of content. */
				return $this->refuse( sprintf( __( 'Nothing was added. Send a whole number for %s, 0 or more.', 'buddynext' ), $id ) );
			}
			if ( $count > $kinds[ $id ]['max'] ) {
				/* translators: 1: a number, 2: kind of content. */
				$notes[] = sprintf( __( 'There are %1$d %2$s in the demo, so that is how many you get.', 'buddynext' ), $kinds[ $id ]['max'], $id );
			}
			$asked[ $id ] = min( $count, $kinds[ $id ]['max'] );
		}
		if ( array() === $people && 0 === ( $asked['members'] ?? 1 ) ) {
			return $this->refuse( __( 'Nothing was added. A community needs members: ask for some, or send people.', 'buddynext' ) );
		}
		$started = strtotime( $start . ' UTC' );
		if ( '' !== $start && ( false === $started || gmdate( 'Y-m-d', $started ) !== $start ) ) {
			return $this->refuse( __( 'Nothing was added. Send start_date as a date, such as 2027-01-31.', 'buddynext' ) );
		}
		if ( '' !== $start && $started > time() - DAY_IN_SECONDS ) {
			$start   = '';
			$notes[] = __( 'Posts cannot be dated in the future, so they are spread over the last 90 days.', 'buddynext' );
		}
		$found = array() === $people ? array() : get_users(
			array(
				'include' => $people,
				'fields'  => 'ID',
			)
		);
		if ( count( $found ) !== count( $people ) ) {
			return $this->refuse( __( 'Nothing was added. One of the people is not a user of this site.', 'buddynext' ) );
		}
		if ( '' !== $step && $builder->next_step() !== $step ) {
			return $this->refuse( __( 'Nothing was added. That step is not the next one: read the demo state for it.', 'buddynext' ) );
		}

		if ( $builder->is_seeded() && null === $builder->next_step() ) {
			return $this->answer( array(), array( __( 'Already loaded. Nothing was added.', 'buddynext' ) ) );
		}
		if ( ! empty( $input['dry_run'] ) ) {
			$counts = $asked + array_column( $kinds, 'default', 'id' );
			if ( ! isset( $asked['members'] ) ) {
				$counts['members'] = max( 0, $counts['members'] - count( $people ) );
			}
			return array(
				'dry_run'   => true,
				'created'   => array(),
				'counts'    => $counts,
				'next_step' => null,
				'notes'     => $notes,
			);
		}

		$before = array();
		$built  = self::exclusive(
			static function () use ( $builder, &$before, &$notes, $asked, $people, $profile, $start, $started ): array {
				$before = self::ids( $builder->record() );
				return $builder->seed(
					static function ( string $message ) use ( &$notes ): void {
						if ( str_contains( $message, 'left out' ) || str_starts_with( $message, 'Skipped' ) ) {
							$notes[] = $message;
						}
					},
					array(
						'kinds'       => $asked,
						'people'      => $people,
						'profile'     => $profile,
						'single_step' => true,
						'greet_owner' => false,
					) + ( '' !== $start ? array( 'start' => (int) $started ) : array() )
				);
			}
		);
		if ( is_wp_error( $built ) ) {
			return $built;
		}

		$created = array();
		foreach ( self::ids( $builder->record() ) as $kind => $ids ) {
			$new = array_values( array_diff( $ids, $before[ $kind ] ?? array() ) );
			if ( array() !== $new ) {
				$created[ $kind ] = $new;
			}
		}
		return $this->answer( $created, $notes );
	}

	/**
	 * Build or remove the demo one at a time: a client that asks again must not build it twice, and a removal during a
	 * step would leave behind what that step makes.
	 *
	 * @since 1.3.5
	 *
	 * @param callable $work Builds or removes.
	 * @return mixed What $work returns, or WP_Error when the demo is busy.
	 */
	public static function exclusive( callable $work ) {
		global $wpdb;
		$lock = $wpdb->prefix . 'bn_demo';
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A lock, not data.
			return new WP_Error( 'buddynext_demo_busy', __( 'The demo is being built or removed right now. Try again in a moment.', 'buddynext' ), array( 'status' => 409 ) );
		}
		try {
			return $work();
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A lock, not data.
		}
	}

	/**
	 * Remove what the demo made. The owner's own content and settings stay.
	 *
	 * @return array{removed:array<string,int>, counts:array<string,int>, present:bool}|WP_Error
	 */
	public function remove(): array|WP_Error {
		$before = $this->state()['counts'];
		$gone   = self::exclusive( static fn(): array => ( new DemoDataService() )->cleanup() );
		if ( is_wp_error( $gone ) ) {
			return $gone;
		}
		$state = $this->state();
		return array(
			'removed' => $before,
			'counts'  => $state['counts'],
			'present' => $state['present'],
		);
	}

	/**
	 * The ids in the record, per kind.
	 *
	 * @param array<string,mixed> $record The demo record.
	 * @return array<string,int[]>
	 */
	private static function ids( array $record ): array {
		$posts = array_map( static fn( $post ): int => (int) ( is_array( $post ) ? $post['id'] ?? 0 : $post ), (array) ( $record['posts'] ?? array() ) );
		$ids   = array(
			'members'       => (array) ( $record['users'] ?? array() ),
			'spaces'        => (array) ( $record['spaces'] ?? array() ),
			'posts'         => $posts,
			'photos'        => (array) ( $record['media'] ?? array() ),
			'albums'        => (array) ( $record['albums'] ?? array() ),
			'conversations' => (array) ( $record['conversations'] ?? array() ),
		);
		return array_map( static fn( $made ): array => array_map( 'intval', (array) $made ), $ids + (array) ( $record['extras'] ?? array() ) );
	}

	/**
	 * The answer of a step.
	 *
	 * @param array<string,int[]> $created What this step made.
	 * @param string[]            $notes   What the caller should know.
	 * @return array<string,mixed>
	 */
	private function answer( array $created, array $notes ): array {
		$state = $this->state();
		return array(
			'dry_run'   => false,
			'created'   => $created,
			'counts'    => $state['counts'],
			'next_step' => $state['next_step'],
			'notes'     => $notes,
		);
	}

	/**
	 * A refusal in plain words.
	 *
	 * @param string $message What is wrong.
	 */
	private function refuse( string $message ): WP_Error {
		return new WP_Error( 'buddynext_invalid_demo', $message, array( 'status' => 400 ) );
	}
}
