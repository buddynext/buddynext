<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Member abilities: what an assistant may read or do about community members.
 *
 * @package BuddyNext\Abilities
 */

declare( strict_types=1 );

namespace BuddyNext\Abilities;

/**
 * Registers the buddynext-members category and its abilities.
 */
final class MemberAbilities {

	/**
	 * Add the members category and abilities to the registry.
	 *
	 * @param Registry $registry The shared registry.
	 */
	public function register( Registry $registry ): void {
		$registry->add_category(
			'buddynext-members',
			__( 'BuddyNext members', 'buddynext' ),
			__( 'Read community member profiles.', 'buddynext' )
		);

		$registry->add(
			'buddynext-members/get-profile',
			array(
				'label'         => __( 'Get a member profile', 'buddynext' ),
				'description'   => __( 'Returns a member\'s profile as the current user may see it. A member the viewer may not see (blocked, or outside the member\'s profile audience) answers "Member not found", as on the profile page.', 'buddynext' ),
				'category'      => 'buddynext-members',
				'readonly'      => true,
				'rest'          => array( 'GET', '/buddynext/v1/users/{id}/profile' ),
				'input_schema'  => array(
					'type'                 => 'object',
					'properties'           => array(
						'id' => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => __( 'The member\'s user ID.', 'buddynext' ),
						),
					),
					'required'             => array( 'id' ),
					'additionalProperties' => false,
				),
				'output_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'user_id'         => array( 'type' => 'integer' ),
						'display_name'    => array( 'type' => 'string' ),
						'avatar_url'      => array( 'type' => 'string' ),
						'follower_count'  => array( 'type' => 'integer' ),
						'following_count' => array( 'type' => 'integer' ),
						'post_count'      => array( 'type' => 'integer' ),
						'is_self'         => array( 'type' => 'boolean' ),
						'is_following'    => array( 'type' => 'boolean' ),
					),
					'required'   => array( 'user_id', 'display_name' ),
				),
			)
		);
	}
}
