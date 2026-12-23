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

use BuddyNext\Core\PageRouter;
use BuddyNext\REST\ResponseSchema;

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

		$registry->add(
			'buddynext-search/search-community',
			array(
				'label'         => __( 'Search the community', 'buddynext' ),
				'description'   => __( 'Searches posts, members and Spaces the current user may see. Without type, returns the top matches grouped by type; with type (post, user or space), returns one page of that type.', 'buddynext' ),
				'readonly'      => true,
				'member_text'   => true,
				'destructive'   => false,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'GET', '/buddynext/v1/search' ),
				'more'          => static fn( array $input ): string => PageRouter::search_url( (string) $input['q'] ),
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
						'results' => ResponseSchema::search_result()['properties']['results'],
						'items'   => ResponseSchema::search_result()['properties']['results']['properties']['types']['items']['properties']['results'],
						'total'   => array( 'type' => 'integer' ),
					)
				),
			)
		);

		// Off means gone: no hashtag abilities while Hashtags is switched off.
		if ( buddynext_feature_enabled( 'hashtags' ) ) {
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
					'readonly'      => true,
					'destructive'   => false,
					'idempotent'    => true,
					'open_world'    => false,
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
					'readonly'      => false,
					'destructive'   => false,
					'idempotent'    => true,
					'open_world'    => false,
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
					'readonly'      => false,
					'destructive'   => true,
					'idempotent'    => true,
					'open_world'    => false,
					'rest'          => array( 'DELETE', '/buddynext/v1/hashtags/{slug}/follow' ),
					'input_schema'  => $slug,
					'output_schema' => $following,
				)
			);
		}

		// Off means gone: no onboarding ability while Onboarding is switched off.
		if ( buddynext_feature_enabled( 'onboarding' ) ) {
			$registry->add(
				'buddynext-onboarding/get-onboarding-status',
				array(
					'label'         => __( 'Read my onboarding status', 'buddynext' ),
					'description'   => __( 'Returns whether the current member has finished the welcome steps, the step they are on, and the steps in order.', 'buddynext' ),
					'readonly'      => true,
					'destructive'   => false,
					'idempotent'    => true,
					'open_world'    => false,
					'rest'          => array( 'GET', '/buddynext/v1/me/onboarding' ),
					'input_schema'  => Registry::input( array() ),
					'output_schema' => Registry::output(
						array(
							'complete'       => array( 'type' => 'boolean' ),
							'step'           => array( 'type' => 'integer' ),
							'total'          => array( 'type' => 'integer' ),
							'steps'          => ResponseSchema::me_onboarding()['properties']['steps'],
							'profile_fields' => array(
								'type'                 => 'object',
								'additionalProperties' => array( 'type' => 'boolean' ),
							),
						),
						array( 'complete', 'step' )
					),
				)
			);
		}
	}
}
