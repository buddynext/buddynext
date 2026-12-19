<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Growth abilities: how members find their way into the community (search,
 * hashtags) and how far a new member has come (onboarding).
 *
 * Each ability runs the REST route the search page, hashtag pages and the
 * onboarding wizard already call, as the current user (see Registry). An
 * ability whose feature is switched off is not registered.
 *
 * @package BuddyNext\Abilities
 */

declare( strict_types=1 );

namespace BuddyNext\Abilities;

/**
 * Registers the buddynext-search, buddynext-hashtags and buddynext-onboarding categories and abilities.
 */
final class GrowthAbilities {

	/**
	 * Add the search, hashtag and onboarding categories and abilities to the registry.
	 *
	 * @param Registry $registry The shared registry.
	 */
	public function register( Registry $registry ): void {
		$page = array(
			'type'    => 'integer',
			'minimum' => 1,
		);

		$registry->add_category(
			'buddynext-search',
			__( 'Community search', 'buddynext' ),
			__( 'Search posts, members and Spaces.', 'buddynext' )
		);
		$registry->add(
			'buddynext-search/search-community',
			array(
				'label'         => __( 'Search the community', 'buddynext' ),
				'description'   => __( 'Searches posts, members and Spaces the current user may see. Without type, returns the top matches grouped by type; with type (post, user or space), returns one page of that type.', 'buddynext' ),
				'category'      => 'buddynext-search',
				'readonly'      => true,
				'rest'          => array( 'GET', '/buddynext/v1/search' ),
				'input_schema'  => Registry::input(
					array(
						'q'        => array(
							'type'      => 'string',
							'minLength' => 1,
						),
						'type'     => array(
							'type'        => 'string',
							'description' => __( 'One result type, for example post, user or space. Empty for grouped results.', 'buddynext' ),
						),
						'space_id' => $page + array( 'description' => __( 'Only content from this Space.', 'buddynext' ) ),
						'per_page' => $page + array( 'maximum' => 50 ),
						'page'     => $page,
					),
					array( 'q' )
				),
				'output_schema' => Registry::output(
					array(
						'grouped' => array( 'type' => 'boolean' ),
						'results' => array( 'type' => 'object' ),
						'items'   => array( 'type' => 'array' ),
						'total'   => array( 'type' => 'integer' ),
					)
				),
			)
		);

		// Off means gone: no hashtag abilities while Hashtags is switched off.
		if ( buddynext_feature_enabled( 'hashtags' ) ) {
			$registry->add_category(
				'buddynext-hashtags',
				__( 'Community hashtags', 'buddynext' ),
				__( 'See trending hashtags and follow or unfollow them.', 'buddynext' )
			);

			$slug      = Registry::input(
				array(
					'slug' => array(
						'type'        => 'string',
						'minLength'   => 1,
						'description' => __( 'The hashtag, with or without the #.', 'buddynext' ),
					),
				),
				array( 'slug' )
			);
			$following = Registry::output(
				array(
					'following'      => array( 'type' => 'boolean' ),
					'follower_count' => array( 'type' => 'integer' ),
				),
				array( 'following' )
			);

			$registry->add(
				'buddynext-hashtags/list-trending-hashtags',
				array(
					'label'         => __( 'List trending hashtags', 'buddynext' ),
					'description'   => __( 'Returns the hashtags used most in recent posts, busiest first.', 'buddynext' ),
					'category'      => 'buddynext-hashtags',
					'readonly'      => true,
					'list'          => true,
					'rest'          => array( 'GET', '/buddynext/v1/hashtags/trending' ),
					'input_schema'  => Registry::input(
						array(
							'limit' => $page + array( 'maximum' => 50 ),
							'hours' => $page + array(
								'maximum'     => 720,
								'description' => __( 'How many recent hours count. Default 24.', 'buddynext' ),
							),
						)
					),
					'output_schema' => Registry::output(
						array(
							'id'           => array( 'type' => 'integer' ),
							'name'         => array( 'type' => 'string' ),
							'slug'         => array( 'type' => 'string' ),
							'post_count'   => array( 'type' => 'integer' ),
							'recent_count' => array( 'type' => 'integer' ),
						),
						array( 'slug' )
					),
				)
			);

			$registry->add(
				'buddynext-hashtags/follow-hashtag',
				array(
					'label'         => __( 'Follow a hashtag', 'buddynext' ),
					'description'   => __( 'Adds a hashtag to the current member\'s followed hashtags.', 'buddynext' ),
					'category'      => 'buddynext-hashtags',
					'readonly'      => false,
					'idempotent'    => true,
					'rest'          => array( 'POST', '/buddynext/v1/hashtags/{slug}/follow' ),
					'input_schema'  => $slug,
					'output_schema' => $following,
				)
			);

			$registry->add(
				'buddynext-hashtags/unfollow-hashtag',
				array(
					'label'         => __( 'Unfollow a hashtag', 'buddynext' ),
					'description'   => __( 'Removes a hashtag from the current member\'s followed hashtags.', 'buddynext' ),
					'category'      => 'buddynext-hashtags',
					'readonly'      => false,
					'idempotent'    => true,
					'rest'          => array( 'DELETE', '/buddynext/v1/hashtags/{slug}/follow' ),
					'input_schema'  => $slug,
					'output_schema' => $following,
				)
			);
		}

		// Off means gone: no onboarding ability while Onboarding is switched off.
		if ( buddynext_feature_enabled( 'onboarding' ) ) {
			$registry->add_category(
				'buddynext-onboarding',
				__( 'Member onboarding', 'buddynext' ),
				__( 'See how far a member has come through the welcome steps.', 'buddynext' )
			);
			$registry->add(
				'buddynext-onboarding/get-onboarding-status',
				array(
					'label'         => __( 'Read my onboarding status', 'buddynext' ),
					'description'   => __( 'Returns whether the current member has finished the welcome steps, the step they are on, and the steps in order.', 'buddynext' ),
					'category'      => 'buddynext-onboarding',
					'readonly'      => true,
					'rest'          => array( 'GET', '/buddynext/v1/me/onboarding' ),
					'input_schema'  => Registry::input( array() ),
					'output_schema' => Registry::output(
						array(
							'complete'       => array( 'type' => 'boolean' ),
							'step'           => array( 'type' => 'integer' ),
							'total'          => array( 'type' => 'integer' ),
							'steps'          => array( 'type' => 'array' ),
							'profile_fields' => array( 'type' => 'object' ),
						),
						array( 'complete', 'step' )
					),
				)
			);
		}
	}
}
