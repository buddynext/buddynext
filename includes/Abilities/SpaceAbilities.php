<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Space abilities: what a member does with Spaces (find, join, leave, see who is
 * in them) and what a Space manager does every day (join requests, bans, roles).
 *
 * Each ability runs the Spaces REST route as the current user (see Registry), so
 * secret Spaces stay invisible to non-members and Space roles decide who manages.
 *
 * @package BuddyNext\Abilities
 */

declare( strict_types=1 );

namespace BuddyNext\Abilities;

use BuddyNext\Core\PageRouter;
use BuddyNext\REST\ResponseSchema;

/**
 * Registers the buddynext-spaces category and its abilities.
 */
final class SpaceAbilities {

	/**
	 * Add the Spaces category and abilities to the registry.
	 *
	 * @param Registry $registry The shared registry.
	 */
	public function register( Registry $registry ): void {

		$space_id   = array(
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => __( 'The Space ID.', 'buddynext' ),
		);
		$user_id    = array(
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => __( 'The member\'s user ID.', 'buddynext' ),
		);
		$page       = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		$space      = Registry::output(
			array(
				'id'                => array( 'type' => 'integer' ),
				'name'              => array( 'type' => 'string' ),
				'slug'              => array( 'type' => 'string' ),
				'description'       => array( 'type' => 'string' ),
				'type'              => array( 'type' => 'string' ),
				'member_count'      => array( 'type' => 'integer' ),
				'join_method'       => array( 'type' => 'string' ),
				'membership_status' => array( 'type' => 'string' ),
				'url'               => array( 'type' => 'string' ),
			),
			array( 'id', 'name' )
		);
		$directory  = Registry::output(
			array(
				'items'       => array(
					'type'  => 'array',
					'items' => $space,
				),
				'total'       => array( 'type' => 'integer' ),
				'total_pages' => array( 'type' => 'integer' ),
				'page'        => array( 'type' => 'integer' ),
			),
			array( 'items', 'total' )
		);
		$list_input = Registry::input(
			array(
				'search'   => array( 'type' => 'string' ),
				'type'     => array(
					'type'        => 'string',
					'description' => __( 'A Space type slug.', 'buddynext' ),
				),
				'orderby'  => array(
					'type' => 'string',
					'enum' => array( 'popular', 'active', 'newest', 'alphabetical' ),
				),
				'per_page' => $page + array( 'maximum' => 50 ),
				'page'     => $page,
			)
		);
		$in_space   = static fn( array $more = array(), array $required = array( 'id', 'user_id' ) ): array => Registry::input(
			array(
				'id'      => $space_id,
				'user_id' => $user_id,
			) + $more,
			$required
		);

		$registry->add(
			'buddynext-spaces/list-spaces',
			array(
				'label'         => __( 'Find Spaces', 'buddynext' ),
				'description'   => __( 'Returns one page of the Spaces directory the current user may see. Secret Spaces appear only to their members.', 'buddynext' ),
				'readonly'      => true,
				'member_text'   => true,
				'destructive'   => false,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'GET', '/buddynext/v1/spaces' ),
				'fixed'         => array( 'paginate' => '1' ),
				'more'          => Registry::screen(
					'spaces',
					'directory',
					array(
						'search' => 's',
						'type'   => 'type',
					)
				),
				'input_schema'  => $list_input,
				'output_schema' => $directory,
			)
		);

		$registry->add(
			'buddynext-spaces/list-my-spaces',
			array(
				'label'         => __( 'List my Spaces', 'buddynext' ),
				'description'   => __( 'Returns one page of the Spaces the current member belongs to.', 'buddynext' ),
				'readonly'      => true,
				'member_text'   => true,
				'destructive'   => false,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'GET', '/buddynext/v1/spaces' ),
				'fixed'         => array(
					'paginate' => '1',
					'mine'     => '1',
				),
				'more'          => static fn(): string => PageRouter::spaces_url(),
				'input_schema'  => $list_input,
				'output_schema' => $directory,
			)
		);

		$registry->add(
			'buddynext-spaces/get-space',
			array(
				'label'         => __( 'Get a Space', 'buddynext' ),
				'description'   => __( 'Returns one Space as the current user may see it, with the current user\'s membership in it. A secret Space answers "not found" to a non-member.', 'buddynext' ),
				'readonly'      => true,
				'member_text'   => true,
				'destructive'   => false,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'GET', '/buddynext/v1/spaces/{id}' ),
				'input_schema'  => Registry::input( array( 'id' => $space_id ), array( 'id' ) ),
				'output_schema' => $space,
			)
		);

		$registry->add(
			'buddynext-spaces/join-space',
			array(
				'label'         => __( 'Join a Space', 'buddynext' ),
				'description'   => __( 'Joins an open Space, or sends a join request to a private one. A Space that needs a membership plan refuses until the member holds one.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => false,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'POST', '/buddynext/v1/spaces/{id}/join' ),
				'input_schema'  => Registry::input( array( 'id' => $space_id ), array( 'id' ) ),
				'output_schema' => Registry::output(
					array(
						'joined'    => array( 'type' => 'boolean' ),
						'requested' => array( 'type' => 'boolean' ),
						'message'   => array( 'type' => 'string' ),
					)
				),
			)
		);

		$registry->add(
			'buddynext-spaces/leave-space',
			array(
				'label'         => __( 'Leave a Space', 'buddynext' ),
				'description'   => __( 'Removes the current member from a Space they belong to. The owner cannot leave their own Space.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => true,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'POST', '/buddynext/v1/spaces/{id}/leave' ),
				'input_schema'  => Registry::input( array( 'id' => $space_id ), array( 'id' ) ),
				'output_schema' => Registry::output( array( 'left' => array( 'type' => 'boolean' ) ), array( 'left' ) ),
			)
		);

		$registry->add(
			'buddynext-spaces/list-space-members',
			array(
				'label'         => __( 'List a Space\'s members', 'buddynext' ),
				'description'   => __( 'Returns the members of a Space the current user may see, with their Space role. Members hidden from the viewer are left out.', 'buddynext' ),
				'readonly'      => true,
				'member_text'   => true,
				'destructive'   => false,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'GET', '/buddynext/v1/spaces/{id}/members' ),
				'list'          => true,
				'row'           => static fn( array $row ): array => array( 'url' => PageRouter::profile_url( (int) $row['user_id'] ) ),
				'more'          => static fn( array $input ): string => trailingslashit( PageRouter::space_url( (int) $input['id'] ) ) . 'members/',
				'input_schema'  => Registry::input(
					array(
						'id'       => $space_id,
						'search'   => array( 'type' => 'string' ),
						'role'     => array(
							'type' => 'string',
							'enum' => array( 'owner', 'moderator', 'member' ),
						),
						'per_page' => $page + array( 'maximum' => 100 ),
						'cursor'   => array( 'type' => 'string' ),
					),
					array( 'id' )
				),
				'output_schema' => Registry::output(
					array(
						'user_id'      => array( 'type' => 'integer' ),
						'display_name' => array( 'type' => 'string' ),
						'role'         => array( 'type' => 'string' ),
						'joined_at'    => array( 'type' => 'string' ),
						'url'          => array( 'type' => 'string' ),
					),
					array( 'user_id' )
				),
			)
		);

		$registry->add(
			'buddynext-spaces/list-join-requests',
			array(
				'label'         => __( 'List a Space\'s join requests', 'buddynext' ),
				'description'   => __( 'Returns the pending join requests of a Space the current user manages.', 'buddynext' ),
				'readonly'      => true,
				'member_text'   => true,
				'destructive'   => false,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'GET', '/buddynext/v1/spaces/{id}/pending-requests' ),
				'input_schema'  => Registry::input(
					array(
						'id'       => $space_id,
						'per_page' => $page + array( 'maximum' => 100 ),
						'page'     => $page,
					),
					array( 'id' )
				),
				'output_schema' => Registry::output(
					array(
						'items' => array(
							'type'  => 'array',
							'items' => Registry::output( ResponseSchema::spaces_pending_requests()['properties'], array( 'user_id' ) ),
						),
						'total' => array( 'type' => 'integer' ),
					),
					array( 'items' )
				),
			)
		);

		$registry->add(
			'buddynext-spaces/approve-join-request',
			array(
				'label'         => __( 'Approve a join request', 'buddynext' ),
				'description'   => __( 'Lets a member who asked to join into a Space the current user manages.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => false,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'POST', '/buddynext/v1/spaces/{id}/members/{user_id}/approve' ),
				'input_schema'  => $in_space(),
				'output_schema' => Registry::output( array( 'approved' => array( 'type' => 'boolean' ) ), array( 'approved' ) ),
			)
		);

		$registry->add(
			'buddynext-spaces/decline-join-request',
			array(
				'label'         => __( 'Decline a join request', 'buddynext' ),
				'description'   => __( 'Turns down a member\'s request to join a Space the current user manages.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => true,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'POST', '/buddynext/v1/spaces/{id}/members/{user_id}/decline' ),
				'input_schema'  => $in_space(),
				'output_schema' => Registry::output( array( 'declined' => array( 'type' => 'boolean' ) ), array( 'declined' ) ),
			)
		);

		$banned = Registry::output(
			array(
				'banned'   => array( 'type' => 'boolean' ),
				'space_id' => array( 'type' => 'integer' ),
				'user_id'  => array( 'type' => 'integer' ),
			),
			array( 'banned' )
		);

		$registry->add(
			'buddynext-spaces/ban-member',
			array(
				'label'         => __( 'Ban a member from a Space', 'buddynext' ),
				'description'   => __( 'Removes a member from a Space the current user moderates and stops them rejoining. The Space owner cannot be banned.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => true,
				'idempotent'    => false,
				'open_world'    => false,
				'rest'          => array( 'POST', '/buddynext/v1/spaces/{id}/bans' ),
				'input_schema'  => $in_space( array( 'reason' => array( 'type' => 'string' ) ) ),
				'output_schema' => $banned,
			)
		);

		$registry->add(
			'buddynext-spaces/unban-member',
			array(
				'label'         => __( 'Lift a Space ban', 'buddynext' ),
				'description'   => __( 'Lets a banned member join a Space the current user moderates again.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => true,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'DELETE', '/buddynext/v1/spaces/{id}/bans/{user_id}' ),
				'input_schema'  => $in_space(),
				'output_schema' => $banned,
			)
		);

		$registry->add(
			'buddynext-spaces/change-member-role',
			array(
				'label'         => __( 'Change a member\'s Space role', 'buddynext' ),
				'description'   => __( 'Makes a Space member a moderator or a plain member, in a Space whose roles the current user may change.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => true,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'PUT', '/buddynext/v1/spaces/{id}/members/{user_id}/role' ),
				'input_schema'  => $in_space(
					array(
						'role' => array(
							'type' => 'string',
							'enum' => array( 'moderator', 'member' ),
						),
					),
					array( 'id', 'user_id', 'role' )
				),
				'output_schema' => Registry::output( array( 'role' => array( 'type' => 'string' ) ), array( 'role' ) ),
			)
		);

		$registry->add(
			'buddynext-spaces/invite-to-space',
			array(
				'label'         => __( 'Invite someone to a Space', 'buddynext' ),
				'description'   => __( 'Invites a member, by user ID or by @handle, username or email, to a Space the current user may invite to. An email address without an account gets an invitation to join the community and the Space.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => false,
				'idempotent'    => false,
				'open_world'    => true,
				'rest'          => array( 'POST', '/buddynext/v1/spaces/{id}/invite' ),
				'input_schema'  => Registry::input(
					array(
						'id'         => $space_id,
						'user_id'    => $user_id,
						'identifier' => array(
							'type'        => 'string',
							'minLength'   => 1,
							'description' => __( 'A @handle, username or email address, used when user_id is not given.', 'buddynext' ),
						),
					),
					array( 'id' )
				),
				'output_schema' => Registry::output(
					array(
						'invited'       => array( 'type' => 'boolean' ),
						'email_invited' => array( 'type' => 'boolean' ),
						'message'       => array( 'type' => 'string' ),
					)
				),
			)
		);
	}
}
