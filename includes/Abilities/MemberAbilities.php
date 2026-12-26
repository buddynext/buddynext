<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Member abilities: find and read members, edit my own profile, and manage my
 * connections with other members (follow, connect, block, mute).
 *
 * Each ability runs the members or social-graph REST route as the current user
 * (see Registry), so a member's privacy settings and blocks decide what is
 * returned, exactly as on the site.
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

		$registry->add(
			'buddynext-members/get-profile',
			array(
				'label'         => __( 'Get a member profile', 'buddynext' ),
				'description'   => __( 'Returns a member\'s profile as the current user may see it. A member the viewer may not see (blocked, or outside the member\'s profile audience) answers "Member not found", as on the profile page.', 'buddynext' ),
				'readonly'      => true,
				'member_text'   => true,
				'destructive'   => false,
				'idempotent'    => true,
				'open_world'    => false,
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

		$user_id = array(
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => __( 'The other member\'s user ID.', 'buddynext' ),
		);
		$member  = Registry::input( array( 'id' => $user_id ), array( 'id' ) );
		$flag    = static fn( string $key ): array => Registry::output( array( $key => array( 'type' => 'boolean' ) ), array( $key ) );
		$status  = Registry::output( array( 'status' => array( 'type' => 'string' ) ), array( 'status' ) );

		$registry->add(
			'buddynext-members/search-members',
			array(
				'label'         => __( 'Search members', 'buddynext' ),
				'description'   => __( 'Returns one page of the member directory matching a search, as the current user may see it. Members who hide from the directory, and blocked members, are left out. Pass next_cursor back as cursor for the next page.', 'buddynext' ),
				'readonly'      => true,
				'member_text'   => true,
				'destructive'   => false,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'GET', '/buddynext/v1/members' ),
				'row'           => static fn( array $row ): array => array(
					'id'  => (int) $row['user_id'],
					'url' => (string) $row['profile_url'],
				),
				'more'          => Registry::screen( 'members', 'directory', array( 'search' => 's' ) ),
				'input_schema'  => Registry::input(
					array(
						'search'   => array( 'type' => 'string' ),
						'sort'     => array(
							'type' => 'string',
							'enum' => array( 'newest', 'alphabetical', 'most_active', 'online' ),
						),
						'per_page' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 50,
						),
						'cursor'   => array( 'type' => 'string' ),
					)
				),
				'output_schema' => Registry::output(
					array(
						'items'       => array(
							'type'  => 'array',
							'items' => Registry::output(
								array(
									'id'           => array( 'type' => 'integer' ),
									'display_name' => array( 'type' => 'string' ),
									'handle'       => array( 'type' => 'string' ),
									'headline'     => array( 'type' => array( 'string', 'null' ) ),
									'url'          => array( 'type' => 'string' ),
								)
							),
						),
						'next_cursor' => array( 'type' => array( 'string', 'null' ) ),
						'total'       => array( 'type' => 'integer' ),
					),
					array( 'items' )
				),
			)
		);

		$registry->add(
			'buddynext-members/update-my-profile',
			array(
				'label'         => __( 'Update my profile', 'buddynext' ),
				'description'   => __( 'Changes the current member\'s display name and profile fields. Field keys are the keys get-profile returns; a key the member may not write refuses the whole update and nothing is saved.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => true,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'PUT', '/buddynext/v1/me/profile' ),
				'flatten'       => 'fields',
				'input_schema'  => Registry::input(
					array(
						'display_name' => array(
							'type'      => 'string',
							'minLength' => 1,
						),
						'fields'       => array(
							'type'                 => 'object',
							'minProperties'        => 1,
							'additionalProperties' => true,
							'description'          => __( 'Profile field key => new value, with the keys get-profile returns. An unknown key refuses the whole update.', 'buddynext' ),
						),
					)
				) + array( 'minProperties' => 2 ),
				'output_schema' => Registry::output(
					array(
						'saved'   => array( 'type' => 'boolean' ),
						'errors'  => array( 'type' => array( 'array', 'object' ) ),
						'profile' => Registry::output(
							array(
								'user_id'      => array( 'type' => 'integer' ),
								'display_name' => array( 'type' => 'string' ),
								'avatar_url'   => array( 'type' => 'string' ),
							)
						),
					),
					array( 'saved' )
				),
			)
		);

		$registry->add(
			'buddynext-members/follow-member',
			array(
				'label'         => __( 'Follow a member', 'buddynext' ),
				'description'   => __( 'Follows a member as the current user. A private account receives a follow request instead (pending is true).', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => false,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'POST', '/buddynext/v1/users/{id}/follow' ),
				'input_schema'  => $member,
				'output_schema' => Registry::output(
					array(
						'following' => array( 'type' => 'boolean' ),
						'pending'   => array( 'type' => 'boolean' ),
					),
					array( 'following' )
				),
			)
		);

		$registry->add(
			'buddynext-members/unfollow-member',
			array(
				'label'         => __( 'Unfollow a member', 'buddynext' ),
				'description'   => __( 'Stops following a member.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => true,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'DELETE', '/buddynext/v1/users/{id}/follow' ),
				'input_schema'  => $member,
				'output_schema' => $flag( 'following' ),
			)
		);

		$registry->add(
			'buddynext-members/send-connection-request',
			array(
				'label'         => __( 'Send a connection request', 'buddynext' ),
				'description'   => __( 'Asks a member to connect with the current user, with an optional note. The member\'s "who can connect" setting applies.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => false,
				'idempotent'    => false,
				'open_world'    => true,
				'rest'          => array( 'POST', '/buddynext/v1/users/{id}/connect' ),
				'input_schema'  => Registry::input(
					array(
						'id'   => $user_id,
						'note' => array( 'type' => 'string' ),
					),
					array( 'id' )
				),
				'output_schema' => $status,
			)
		);

		$registry->add(
			'buddynext-members/accept-connection-request',
			array(
				'label'         => __( 'Accept a connection request', 'buddynext' ),
				'description'   => __( 'Accepts the connection request a member sent to the current user.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => false,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'POST', '/buddynext/v1/users/{id}/connect/accept' ),
				'input_schema'  => $member,
				'output_schema' => $status,
			)
		);

		$registry->add(
			'buddynext-members/decline-connection-request',
			array(
				'label'         => __( 'Decline a connection request', 'buddynext' ),
				'description'   => __( 'Declines the connection request a member sent to the current user.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => true,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'POST', '/buddynext/v1/users/{id}/connect/decline' ),
				'input_schema'  => $member,
				'output_schema' => $status,
			)
		);

		$registry->add(
			'buddynext-members/list-my-connections',
			array(
				'label'         => __( 'List my connections', 'buddynext' ),
				'description'   => __( 'Returns one page of the user IDs the current member is connected with. Pass next_cursor back as cursor for the next page.', 'buddynext' ),
				'readonly'      => true,
				'destructive'   => false,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'GET', '/buddynext/v1/me/connections' ),
				'input_schema'  => Registry::input(
					array(
						'per_page' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 100,
						),
						'cursor'   => array( 'type' => 'string' ),
					)
				),
				'output_schema' => Registry::output(
					array(
						'ids'         => array(
							'type'  => 'array',
							'items' => array( 'type' => 'integer' ),
						),
						'total'       => array( 'type' => 'integer' ),
						'next_cursor' => array( 'type' => array( 'string', 'null' ) ),
					),
					array( 'ids' )
				),
			)
		);

		$registry->add(
			'buddynext-members/block-member',
			array(
				'label'         => __( 'Block a member', 'buddynext' ),
				'description'   => __( 'Blocks a member for the current user: each stops seeing the other, and follows and connections between them end.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => true,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'POST', '/buddynext/v1/users/{id}/block' ),
				'input_schema'  => $member,
				'output_schema' => $flag( 'blocked' ),
			)
		);

		$registry->add(
			'buddynext-members/mute-member',
			array(
				'label'         => __( 'Mute a member', 'buddynext' ),
				'description'   => __( 'Hides a member\'s posts from the current user\'s feed without telling them.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => false,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'POST', '/buddynext/v1/users/{id}/mute' ),
				'input_schema'  => $member,
				'output_schema' => $flag( 'muted' ),
			)
		);
	}
}
