<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Abilities for the rest of the admin screens: Spaces and their categories,
 * profile fields, member types and roles, the review queue, strikes and warnings,
 * webhooks, invites, member accounts and the maintenance tools.
 *
 * Each ability runs the REST route its screen's action has (see Registry).
 *
 * @package BuddyNext\Abilities
 * @since   1.3.5
 */

declare( strict_types=1 );

namespace BuddyNext\Abilities;

use BuddyNext\Admin\AdminActionsController;
use BuddyNext\Admin\NavManager;
use BuddyNext\Admin\ToolsTab;

/**
 * Registers the site owner's management abilities.
 */
final class AdminAbilities {

	/**
	 * Add the abilities to the registry.
	 *
	 * @param Registry $registry The shared registry.
	 */
	public function register( Registry $registry ): void {
		$text    = array( 'type' => 'string' );
		$maybe   = array( 'type' => array( 'string', 'null' ) );
		$whole   = array( 'type' => 'integer' );
		$yes_no  = array( 'type' => 'boolean' );
		$number  = array( 'type' => array( 'integer', 'string', 'null' ) ); // Row columns come as strings or numbers.
		$id      = static fn( string $what ): array => array(
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => $what,
		);
		$choice  = static fn( array $of ): array => array(
			'type' => 'string',
			'enum' => $of,
		);
		$list_of = static fn( array $item ): array => array(
			'type'  => 'array',
			'items' => $item,
		);
		$pages   = array(
			'per_page' => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 100,
			),
			'page'     => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
		);
		$answers = static fn( string $key, array $type ): array => Registry::output( array( $key => $type ), array( $key ) );
		$paged   = static fn( array $item ): array => Registry::output(
			array(
				'items' => $list_of( $item ),
				'total' => $whole,
			),
			array( 'items', 'total' )
		);
		$member  = array( 'id' => $id( __( 'The member\'s user ID.', 'buddynext' ) ) );
		$space   = array( 'id' => $id( __( 'The Space ID.', 'buddynext' ) ) );
		$post    = array( 'id' => $id( __( 'The post ID.', 'buddynext' ) ) );

		// Spaces.
		$space_fields = array(
			'name'        => $text,
			'slug'        => $text,
			'type'        => $choice( \BuddyNext\Spaces\SpaceTypeRegistry::instance()->keys() ),
			'description' => $text,
			'category_id' => $whole + array(
				'minimum'     => 0,
				'description' => __( 'From list-space-categories. 0 for none.', 'buddynext' ),
			),
			'parent_id'   => $whole + array(
				'minimum'     => 0,
				'description' => __( 'Makes it a sub-space of this Space. 0 for none.', 'buddynext' ),
			),
		);
		$space_row    = Registry::output(
			array(
				'id'          => $number,
				'name'        => $text,
				'slug'        => $text,
				'type'        => $text,
				'description' => $maybe,
			),
			array( 'id', 'name', 'slug' )
		);
		$registry->add_route( 'buddynext-spaces/create-space', __( 'Create a Space', 'buddynext' ), __( 'Creates a Space. You become its owner.', 'buddynext' ), array( 'POST', '/buddynext/v1/spaces' ), Registry::CREATE, $space_fields, array( 'name' ), $space_row );
		$registry->add_route( 'buddynext-spaces/update-space', __( 'Change a Space', 'buddynext' ), __( 'Changes a Space. What you leave out stays as it is.', 'buddynext' ), array( 'PUT', '/buddynext/v1/spaces/{id}' ), Registry::UPDATE, $space + $space_fields + array( 'rules' => $text ), array( 'id' ), $space_row );
		$registry->add_route( 'buddynext-spaces/delete-space', __( 'Delete a Space', 'buddynext' ), __( 'Deletes a Space for good, with its posts and member list. archive-space keeps them.', 'buddynext' ), array( 'DELETE', '/buddynext/v1/spaces/{id}' ), Registry::REMOVE, $space, array( 'id' ), $answers( 'deleted', $yes_no ) );
		$registry->add_route( 'buddynext-spaces/archive-space', __( 'Archive a Space', 'buddynext' ), __( 'Closes a Space for new activity and keeps everything in it.', 'buddynext' ), array( 'POST', '/buddynext/v1/spaces/{id}/archive' ), Registry::UPDATE, $space, array( 'id' ), $answers( 'archived', $yes_no ) );
		$registry->add_route( 'buddynext-spaces/unarchive-space', __( 'Open an archived Space again', 'buddynext' ), __( 'Opens an archived Space again.', 'buddynext' ), array( 'DELETE', '/buddynext/v1/spaces/{id}/archive' ), Registry::UPDATE, $space, array( 'id' ), $answers( 'archived', $yes_no ) );
		$registry->add_route( 'buddynext-spaces/transfer-space', __( 'Give a Space a new owner', 'buddynext' ), __( 'Makes another active member of the Space its owner.', 'buddynext' ), array( 'POST', '/buddynext/v1/spaces/{id}/transfer' ), array( false, true, false, false ), $space + array( 'new_owner_id' => $id( __( 'User ID of the new owner, already a member of the Space.', 'buddynext' ) ) ), array( 'id', 'new_owner_id' ), $answers( 'transferred', $yes_no ) );
		$featured = Registry::output(
			array(
				'ids'   => $list_of( $whole ),
				'limit' => $whole,
			),
			array( 'ids' )
		);
		$registry->add_route( 'buddynext-spaces/list-featured-spaces', __( 'List the featured Spaces', 'buddynext' ), __( 'The Spaces shown first in the directory, in order.', 'buddynext' ), array( 'GET', '/buddynext/v1/settings/featured-spaces' ), Registry::READ, array(), array(), $featured );
		$registry->add_route( 'buddynext-spaces/set-featured-spaces', __( 'Choose the featured Spaces', 'buddynext' ), __( 'Sets the whole list of featured Spaces, in order. An empty list features none.', 'buddynext' ), array( 'POST', '/buddynext/v1/settings/featured-spaces' ), Registry::UPDATE, array( 'ids' => $list_of( $whole ) ), array( 'ids' ), $featured );
		$filling = array(
			'running' => $yes_no,
			'pending' => $whole + array( 'description' => __( 'Members still to be added.', 'buddynext' ) ),
		);
		$registry->add_route( 'buddynext-spaces/get-auto-join-progress', __( 'See how adding everyone to a Space goes', 'buddynext' ), __( 'Whether a Space takes in every member, and how many are still to be added.', 'buddynext' ), array( 'GET', '/buddynext/v1/spaces/{id}/auto-join/apply' ), Registry::READ, $space, array( 'id' ), Registry::output( array( 'enabled' => $yes_no ) + $filling, array( 'enabled', 'pending' ) ) );
		$registry->add_route( 'buddynext-spaces/run-auto-join', __( 'Add everyone to a Space', 'buddynext' ), __( 'Adds existing members to a Space that every member joins. Large communities finish in the background.', 'buddynext' ), array( 'POST', '/buddynext/v1/spaces/{id}/auto-join/apply' ), Registry::UPDATE, $space, array( 'id' ), Registry::output( array( 'added' => $whole ) + $filling, array( 'added' ) ), array( 'confirm' => true ) );

		$settings = array(
			'type'                 => 'object',
			'additionalProperties' => array( 'type' => array( 'string', 'integer', 'boolean', 'array' ) ),
			'description'          => __( 'Setting => value, such as { "who_can_post": "mods", "auto_join_on_signup": true }. get-space lists them under fields.', 'buddynext' ),
		);
		$registry->add_route( 'buddynext-spaces/update-space-settings', __( 'Change a Space\'s settings', 'buddynext' ), __( 'Changes who can post and invite, join approval, auto-join, banned words and the Space\'s own fields. What you leave out stays as it is.', 'buddynext' ), array( 'POST', '/buddynext/v1/spaces/{id}/fields' ), Registry::UPDATE, $space + array( 'fields' => $settings ), array( 'id', 'fields' ), $answers( 'saved', array( 'type' => array( 'object', 'array' ) ) + $settings ) );
		$link = Registry::output(
			array(
				'invite_link' => array(
					'type'       => array( 'object', 'null' ),
					'properties' => array( 'url' => $text ),
				),
			),
			array( 'invite_link' )
		);
		$registry->add_route( 'buddynext-spaces/get-invite-link', __( 'Get a Space\'s invite link', 'buddynext' ), __( 'The link anyone can use to join a Space, when it has one.', 'buddynext' ), array( 'GET', '/buddynext/v1/spaces/{id}/invite-link' ), Registry::READ, $space, array( 'id' ), $link );
		$registry->add_route(
			'buddynext-spaces/create-invite-link',
			__( 'Create a Space\'s invite link', 'buddynext' ),
			__( 'Makes a new link anyone can use to join a Space. An earlier link stops working.', 'buddynext' ),
			array( 'POST', '/buddynext/v1/spaces/{id}/invite-link' ),
			array( false, true, false, false ),
			$space + array(
				'expires'  => $choice( array( '1d', '7d', '30d', 'never' ) ),
				'max_uses' => $whole + array(
					'enum'        => array( 0, 1, 10, 100 ),
					'description' => __( '0 for no limit.', 'buddynext' ),
				),
			),
			array( 'id' ),
			$link
		);
		$registry->add_route( 'buddynext-spaces/delete-invite-link', __( 'Turn off a Space\'s invite link', 'buddynext' ), __( 'The link stops working. Members who used it stay.', 'buddynext' ), array( 'DELETE', '/buddynext/v1/spaces/{id}/invite-link' ), Registry::REMOVE, $space, array( 'id' ), $link );

		$category     = array(
			'name'        => $text,
			'description' => $text,
			'color'       => $text,
			'text_color'  => $text,
			'show_in_dir' => $yes_no,
			'level'       => $choice( array( 'both', 'main', 'sub' ) ),
			'sort_order'  => $whole,
		);
		$category_id  = array( 'id' => $id( __( 'The category ID, from list-space-categories.', 'buddynext' ) ) );
		$category_row = Registry::output(
			array(
				'id'   => $number,
				'name' => $text,
				'slug' => $text,
			),
			array( 'id', 'name' )
		);
		$registry->add_route( 'buddynext-spaces/list-space-categories', __( 'List Space categories', 'buddynext' ), __( 'The categories Spaces can be filed under.', 'buddynext' ), array( 'GET', '/buddynext/v1/space-categories' ), Registry::READ, array( 'level' => $choice( array( 'main', 'sub' ) ) ), array(), $category_row, array( 'list' => true ) );
		$registry->add_route( 'buddynext-spaces/create-space-category', __( 'Create a Space category', 'buddynext' ), __( 'Adds a category for Spaces.', 'buddynext' ), array( 'POST', '/buddynext/v1/space-categories' ), Registry::CREATE, $category, array( 'name' ), $category_row );
		$registry->add_route( 'buddynext-spaces/update-space-category', __( 'Change a Space category', 'buddynext' ), __( 'Changes a category. What you leave out stays as it is.', 'buddynext' ), array( 'PUT', '/buddynext/v1/space-categories/{id}' ), Registry::UPDATE, $category_id + $category, array( 'id' ), $category_row );
		$registry->add_route( 'buddynext-spaces/delete-space-category', __( 'Delete a Space category', 'buddynext' ), __( 'Deletes an empty category. Move its Spaces to another one first.', 'buddynext' ), array( 'DELETE', '/buddynext/v1/space-categories/{id}' ), Registry::REMOVE, $category_id, array( 'id' ), $answers( 'done', $yes_no ) );

		// Profile fields.
		$group       = array(
			'label'      => $text,
			'visibility' => $text,
			'sort_order' => $whole,
			'intro'      => $text,
		);
		$field       = array(
			'label'            => $text,
			'type'             => $text + array( 'description' => __( 'For example text, textarea, select, date or url. See list-profile-fields.', 'buddynext' ) ),
			'options'          => $list_of( $text ) + array( 'description' => __( 'The choices of a select, radio or checkbox field.', 'buddynext' ) ),
			'description'      => $text,
			'placeholder'      => $text,
			'width'            => $choice( array( 'auto', 'half', 'full' ) ),
			'is_required'      => $yes_no,
			'is_searchable'    => $yes_no,
			'show_on_register' => $yes_no,
			'show_in_header'   => $yes_no,
			'is_active'        => $yes_no,
			'visibility'       => $choice( array( 'public', 'members', 'followers', 'connections', 'private' ) ),
			'sort_order'       => $whole,
			'group_id'         => $whole + array( 'minimum' => 1 ),
		);
		$group_id    = array( 'id' => $id( __( 'The group ID, from list-profile-fields.', 'buddynext' ) ) );
		$field_id    = array( 'id' => $id( __( 'The field ID, from list-profile-fields.', 'buddynext' ) ) );
		$direction   = array( 'direction' => $choice( array( 'up', 'down' ) ) );
		$new_id      = $answers( 'id', $whole );
		$group_shape = Registry::output(
			array(
				'id'     => $whole,
				'label'  => $text,
				'fields' => $list_of(
					Registry::output(
						array(
							'id'        => $whole,
							'field_key' => $text,
							'label'     => $text,
							'type'      => $text,
						),
						array( 'id', 'label', 'type' )
					)
				),
			),
			array( 'id', 'label', 'fields' )
		);
		$registry->add_route( 'buddynext-members/list-profile-fields', __( 'List profile fields', 'buddynext' ), __( 'The profile field groups with their fields.', 'buddynext' ), array( 'GET', '/buddynext/v1/profile-fields' ), Registry::READ, array(), array(), $answers( 'groups', $list_of( $group_shape ) ) );
		$registry->add_route( 'buddynext-members/create-profile-field', __( 'Create a profile field', 'buddynext' ), __( 'Adds a field members fill in on their profile.', 'buddynext' ), array( 'POST', '/buddynext/v1/profile-fields' ), Registry::CREATE, array( 'field_key' => $text + array( 'description' => __( 'Short unique key, such as favourite_book.', 'buddynext' ) ) ) + $field, array( 'field_key', 'label', 'group_id' ), $new_id );
		$registry->add_route( 'buddynext-members/update-profile-field', __( 'Change a profile field', 'buddynext' ), __( 'Changes a field. What you leave out stays as it is. A new type converts what members already filled in.', 'buddynext' ), array( 'PUT', '/buddynext/v1/profile-fields/{id}' ), Registry::UPDATE, $field_id + $field, array( 'id' ), $answers( 'updated', $yes_no ) );
		$registry->add_route( 'buddynext-members/delete-profile-field', __( 'Delete a profile field', 'buddynext' ), __( 'Deletes a field and what every member filled in. Built-in fields cannot be deleted.', 'buddynext' ), array( 'DELETE', '/buddynext/v1/profile-fields/{id}' ), Registry::REMOVE, $field_id, array( 'id' ), $answers( 'deleted', $yes_no ) );
		$registry->add_route( 'buddynext-members/move-profile-field', __( 'Move a profile field', 'buddynext' ), __( 'Moves a field one place up or down in its group.', 'buddynext' ), array( 'POST', '/buddynext/v1/profile-fields/{id}/reorder' ), Registry::CREATE, $field_id + $direction, array( 'id', 'direction' ), $answers( 'reordered', $yes_no ) );
		$registry->add_route(
			'buddynext-members/create-profile-group',
			__( 'Create a profile field group', 'buddynext' ),
			__( 'Adds a section for profile fields. In a repeater members can add several entries, such as jobs.', 'buddynext' ),
			array( 'POST', '/buddynext/v1/profile-groups' ),
			Registry::CREATE,
			array(
				'group_key' => $text,
				'type'      => $choice( array( 'flat', 'repeater' ) ),
			) + $group,
			array( 'group_key', 'label' ),
			$new_id
		);
		$registry->add_route( 'buddynext-members/update-profile-group', __( 'Change a profile field group', 'buddynext' ), __( 'Changes a group. What you leave out stays as it is.', 'buddynext' ), array( 'PUT', '/buddynext/v1/profile-groups/{id}' ), Registry::UPDATE, $group_id + $group, array( 'id' ), $answers( 'updated', $yes_no ) );
		$registry->add_route( 'buddynext-members/delete-profile-group', __( 'Delete a profile field group', 'buddynext' ), __( 'Deletes a group with its fields and what members filled in. Built-in groups cannot be deleted.', 'buddynext' ), array( 'DELETE', '/buddynext/v1/profile-groups/{id}' ), Registry::REMOVE, $group_id, array( 'id' ), $answers( 'deleted', $yes_no ) );
		$registry->add_route( 'buddynext-members/move-profile-group', __( 'Move a profile field group', 'buddynext' ), __( 'Moves a group one place up or down.', 'buddynext' ), array( 'POST', '/buddynext/v1/profile-groups/{id}/reorder' ), Registry::CREATE, $group_id + $direction, array( 'id', 'direction' ), $answers( 'reordered', $yes_no ) );

		// Member types, approval and roles.
		$type_fields = array(
			'name'        => $text,
			'description' => $text,
			'color'       => $text,
			'text_color'  => $text,
			'sort_order'  => $whole,
			'show_in_dir' => $yes_no,
			'self_select' => $whole + array(
				'enum'        => array( 0, 1, 2 ),
				'description' => __( '0: only an administrator sets it. 1: members choose it. 2: members choose it once.', 'buddynext' ),
			),
		);
		$type_slug   = array( 'slug' => $text + array( 'description' => __( 'The member type, from list-member-types.', 'buddynext' ) ) );
		$type_row    = Registry::output(
			array(
				'id'   => $number,
				'slug' => $text,
				'name' => $text,
			),
			array( 'slug', 'name' )
		);
		$registry->add_route( 'buddynext-members/list-member-types', __( 'List member types', 'buddynext' ), __( 'The kinds of member on this site.', 'buddynext' ), array( 'GET', '/buddynext/v1/member-types' ), Registry::READ, array(), array(), $type_row, array( 'list' => true ) );
		$registry->add_route( 'buddynext-members/create-member-type', __( 'Create a member type', 'buddynext' ), __( 'Adds a kind of member, such as Mentor.', 'buddynext' ), array( 'POST', '/buddynext/v1/member-types' ), Registry::CREATE, array( 'slug' => $text ) + $type_fields, array( 'slug', 'name' ), $type_row );
		$registry->add_route( 'buddynext-members/update-member-type', __( 'Change a member type', 'buddynext' ), __( 'Changes a member type. What you leave out stays as it is.', 'buddynext' ), array( 'PUT', '/buddynext/v1/member-types/{slug}' ), Registry::UPDATE, $type_slug + $type_fields, array( 'slug' ), $type_row );
		$registry->add_route( 'buddynext-members/delete-member-type', __( 'Delete a member type', 'buddynext' ), __( 'Deletes a member type. Members who had it stay, without a type.', 'buddynext' ), array( 'DELETE', '/buddynext/v1/member-types/{slug}' ), Registry::REMOVE, $type_slug, array( 'slug' ), $answers( 'deleted', $yes_no ) );
		$registry->add_route( 'buddynext-members/set-member-type', __( 'Set a member\'s type', 'buddynext' ), __( 'Gives a member a type.', 'buddynext' ), array( 'PUT', '/buddynext/v1/users/{id}/member-type' ), Registry::UPDATE, $member + array( 'type_slug' => $text ), array( 'id', 'type_slug' ), Registry::output( array( 'slug' => $text ) ) );
		$registry->add_route( 'buddynext-members/clear-member-type', __( 'Remove a member\'s type', 'buddynext' ), __( 'Takes a member\'s type away.', 'buddynext' ), array( 'DELETE', '/buddynext/v1/users/{id}/member-type' ), Registry::REMOVE, $member, array( 'id' ), $answers( 'removed', $yes_no ) );
		$registry->add_route( 'buddynext-members/approve-member', __( 'Approve a new member', 'buddynext' ), __( 'Lets in a member who is waiting for approval. They get an email.', 'buddynext' ), array( 'POST', '/buddynext/v1/auth/approve/{id}' ), array( false, false, true, true ), $member, array( 'id' ), $answers( 'approved', $yes_no ) );
		$registry->add_route( 'buddynext-members/set-community-role', __( 'Set a member\'s community role', 'buddynext' ), __( 'Makes someone a member, a community moderator or a community admin. Their WordPress role stays.', 'buddynext' ), array( 'PUT', '/buddynext/v1/community-admin/members/{id}/role' ), Registry::REMOVE, $member + array( 'role' => $choice( array( 'member', 'moderator', 'admin' ) ) ), array( 'id', 'role' ), $answers( 'role', $text ) );

		// Members: the waiting list, accounts, invites and the member list as a file.
		$sends = array( 'confirm' => true );
		$done  = static fn( string $key ): array => Registry::output( array( $key => array( 'type' => 'boolean' ) ), array( $key ) );
		$registry->add_route(
			'buddynext-members/list-pending-members',
			__( 'List members waiting for approval', 'buddynext' ),
			__( 'New members who wait for approval, 50 a page, with what they answered at sign-up. approve-member lets one in.', 'buddynext' ),
			array( 'GET', '/buddynext/v1/admin/pending-members' ),
			Registry::READ,
			array( 'page' => $pages['page'] ),
			array(),
			$paged(
				Registry::output(
					array(
						'id'         => $whole,
						'name'       => $text,
						'login'      => $text,
						'email'      => $text,
						'registered' => $text,
						'answers'    => $list_of(
							Registry::output(
								array(
									'label' => $text,
									'value' => $text,
								)
							)
						),
					),
					array( 'id', 'email' )
				)
			),
			array( 'member_text' => true )
		);
		$registry->add_route( 'buddynext-members/verify-member', __( 'Confirm a member\'s email address', 'buddynext' ), __( 'Marks the address as confirmed, for a member whose email never arrived.', 'buddynext' ), array( 'POST', '/buddynext/v1/admin/members/{id}/verify' ), Registry::UPDATE, $member, array( 'id' ), $done( 'verified' ) );
		$registry->add_route( 'buddynext-members/send-password-reset', __( 'Send a member a password link', 'buddynext' ), __( 'Emails a member a link to choose a new password.', 'buddynext' ), array( 'POST', '/buddynext/v1/admin/members/{id}/password-reset' ), array( false, false, false, true ), $member, array( 'id' ), $done( 'sent' ), $sends );
		$registry->add_route(
			'buddynext-members/update-member-profile',
			__( 'Change a member\'s profile', 'buddynext' ),
			__( 'Changes a member\'s name and profile fields, with the field keys get-profile returns. What you leave out stays. An unknown key refuses the whole change.', 'buddynext' ),
			array( 'PUT', '/buddynext/v1/users/{id}/profile' ),
			Registry::REMOVE,
			$member + array(
				'display_name' => array(
					'type'      => 'string',
					'minLength' => 1,
				),
				'fields'       => array(
					'type'                 => 'object',
					'additionalProperties' => true,
				),
			),
			array( 'id' ),
			Registry::output(
				array(
					'user_id'      => $whole,
					'display_name' => $text,
				),
				array( 'user_id' )
			),
			array( 'flatten' => 'fields' )
		);
		$registry->add_route(
			'buddynext-members/update-member-account',
			__( 'Change a member\'s email or handle', 'buddynext' ),
			__( 'Changes the address a member signs in with, or their @handle. An empty handle gives them the standard one.', 'buddynext' ),
			array( 'PUT', '/buddynext/v1/admin/members/{id}/account' ),
			array( false, true, true, true ),
			$member + array(
				'email'  => $text,
				'handle' => $text,
			),
			array( 'id' ),
			Registry::output(
				array(
					'id'     => $whole,
					'email'  => $text,
					'handle' => $text,
				),
				array( 'id', 'email', 'handle' )
			)
		);
		$registry->add_route(
			'buddynext-members/export-members',
			__( 'Export members', 'buddynext' ),
			__( 'The member list as CSV text, 500 members a page. Only the first page has the column names. Send next_cursor back as cursor until has_more is false.', 'buddynext' ),
			array( 'GET', '/buddynext/v1/admin/members/export' ),
			Registry::READ,
			array(
				'cursor'      => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
				'search'      => $text,
				'role'        => $text,
				'member_type' => $text,
				'status'      => $choice( array( 'active', 'suspended' ) ),
			),
			array(),
			Registry::output(
				array(
					'csv'         => $text,
					'has_more'    => $yes_no,
					'next_cursor' => array( 'type' => array( 'integer', 'null' ) ),
				),
				array( 'csv', 'has_more' )
			),
			array( 'member_text' => true )
		);
		$invite = array( 'id' => $id( __( 'The invite, from list-invites.', 'buddynext' ) ) );
		$registry->add_route(
			'buddynext-members/list-invites',
			__( 'List invites', 'buddynext' ),
			__( 'People invited by email. The private link is not shown.', 'buddynext' ),
			array( 'GET', '/buddynext/v1/admin/invites' ),
			Registry::READ,
			$pages + array( 'status' => $choice( array( 'pending', 'expired', 'registered', 'bounced', 'all' ) ) ),
			array(),
			$paged(
				Registry::output(
					array(
						'id'         => $whole,
						'email'      => $text,
						'status'     => $text,
						'created_at' => $text,
						'expires_at' => $text,
					),
					array( 'id', 'email', 'status' )
				)
			),
			array( 'more' => Registry::screen( 'members', 'invites', array( 'status' => 'inv_status' ) ) )
		);
		$registry->add_route(
			'buddynext-members/send-invites',
			__( 'Invite people', 'buddynext' ),
			__( 'Emails an invite to up to 50 people. Each address gets its own answer: sent, queued, already_invited, existing_member, invalid, mail_failed or failed.', 'buddynext' ),
			array( 'POST', '/buddynext/v1/admin/invites' ),
			array( false, false, false, true ),
			array(
				'people' => array(
					'type'     => 'array',
					'minItems' => 1,
					'maxItems' => 50,
					'items'    => Registry::input(
						array(
							'email'      => $text,
							'first_name' => $text,
						),
						array( 'email' )
					),
				),
			),
			array( 'people' ),
			Registry::output(
				array(
					'invited' => $whole,
					'results' => $list_of(
						Registry::output(
							array(
								'email'     => $text,
								'status'    => $text,
								'invite_id' => $whole,
							)
						)
					),
				),
				array( 'invited', 'results' )
			),
			$sends
		);
		$registry->add_route( 'buddynext-members/resend-invite', __( 'Send an invite again', 'buddynext' ), __( 'Emails the invite again with a new link. The old link stops working.', 'buddynext' ), array( 'POST', '/buddynext/v1/admin/invites/{id}/resend' ), array( false, false, false, true ), $invite, array( 'id' ), $done( 'sent' ), $sends );
		$registry->add_route( 'buddynext-members/revoke-invite', __( 'Take an invite back', 'buddynext' ), __( 'Deletes an invite, so its link stops working.', 'buddynext' ), array( 'DELETE', '/buddynext/v1/admin/invites/{id}' ), Registry::REMOVE, $invite, array( 'id' ), $done( 'revoked' ) );

		// Upkeep.
		$registry->add_route(
			'buddynext/run-tool',
			__( 'Run a maintenance tool', 'buddynext' ),
			__( 'The buttons of Settings > Tools. recount puts counters right (say which in what), repair-database adds missing tables, restore-emails gives emails nobody edited the current wording, reindex-search rebuilds search in the background, run-queue runs waiting jobs now and flush-cache empties the cache. run-moderation-jobs is Run scheduled moderation jobs now on the moderation log.', 'buddynext' ),
			array( 'POST', '/buddynext/v1/admin/tools/{tool}' ),
			array( false, false, true, true ),
			array(
				'tool' => $choice( ToolsTab::TOOLS ),
				'what' => $choice( ToolsTab::COUNTERS ),
			),
			array( 'tool' ),
			Registry::output(
				array(
					'done'      => $yes_no,
					'changed'   => array( 'type' => array( 'integer', 'null' ) ),
					'remaining' => $whole,
				),
				array( 'done' )
			)
		);
		$registry->add_route(
			'buddynext/send-test-email',
			__( 'Send a test email', 'buddynext' ),
			__( 'Sends one of the community\'s emails with sample content, to the site\'s admin address or the one you give. Template names are the middle part of the email settings, such as bn.new_follower.', 'buddynext' ),
			array( 'POST', '/buddynext/v1/admin/emails/test' ),
			array( false, false, false, true ),
			array(
				'template' => $text,
				'email'    => $text,
			),
			array( 'template' ),
			$done( 'sent' ),
			$sends
		);

		$menu = array( 'scope' => $choice( NavManager::scopes() ) );
		$tabs = Registry::output(
			array(
				'tabs' => $list_of(
					Registry::output(
						array(
							'slug'           => $text,
							'label'          => $text,
							'order'          => $whole,
							'hidden'         => $yes_no,
							'visibility'     => $text,
							'login_required' => $yes_no,
							'parent'         => $text,
							'url'            => $text,
							'custom'         => $yes_no,
						),
						array( 'slug', 'label', 'order', 'hidden' )
					)
				),
			),
			array( 'tabs' )
		);
		$registry->add_route( 'buddynext/get-navigation', __( 'Read a menu', 'buddynext' ), __( 'The tabs of one menu, in order: main, profile, space, mobile or account.', 'buddynext' ), array( 'GET', '/buddynext/v1/admin/navigation' ), Registry::READ, $menu, array( 'scope' ), $tabs );
		$registry->add_route( 'buddynext/update-navigation', __( 'Change a menu', 'buddynext' ), __( 'Renames, hides, moves or removes tabs, or adds a link. Send only the tabs that change, by the slug get-navigation gives. The lowest order comes first, so to move a tab send a number for each tab that must move. Only a link you added can be removed or given another address.', 'buddynext' ), array( 'PUT', '/buddynext/v1/admin/navigation' ), Registry::REMOVE, $menu + AdminActionsController::navigation_args(), array( 'scope' ), $tabs );

		// Review queue, strikes and warnings.
		$row     = Registry::output( array( 'id' => $number ), array( 'id' ) );
		$held    = Registry::output(
			array(
				'id'         => $number,
				'user_id'    => $number,
				'author'     => $text,
				'space_id'   => $number,
				'type'       => $text,
				'content'    => $maybe,
				'link_url'   => $maybe,
				'created_at' => $text,
			),
			array( 'id' )
		);
		$reason  = array( 'reason' => $text );
		$decided = Registry::output(
			array(
				'success' => $yes_no,
				'status'  => $text,
			),
			array( 'success', 'status' )
		);
		$registry->add_route(
			'buddynext-moderation/list-pending-posts',
			__( 'List posts waiting for review', 'buddynext' ),
			__( 'Posts held for review.', 'buddynext' ),
			array( 'GET', '/buddynext/v1/moderation/pending' ),
			Registry::READ,
			$pages,
			array(),
			$paged( $held ),
			array(
				'member_text' => true,
				'row'         => static fn( array $row ): array => array( 'author' => buddynext_member_label( (int) $row['user_id'] ) ),
				'more'        => Registry::screen( 'moderation', 'pending' ),
			)
		);
		$registry->add_route( 'buddynext-moderation/approve-post', __( 'Approve a post', 'buddynext' ), __( 'Publishes a post that waits for review.', 'buddynext' ), array( 'POST', '/buddynext/v1/posts/{id}/approve' ), Registry::UPDATE, $post, array( 'id' ), $decided );
		$registry->add_route( 'buddynext-moderation/reject-post', __( 'Reject a post', 'buddynext' ), __( 'Refuses a post that waits for review.', 'buddynext' ), array( 'POST', '/buddynext/v1/posts/{id}/reject' ), Registry::REMOVE, $post + $reason, array( 'id' ), $decided );
		$registry->add_route(
			'buddynext-moderation/set-content-warning',
			__( 'Put a warning on a post', 'buddynext' ),
			__( 'Covers a post with a warning, or takes the warning off.', 'buddynext' ),
			array( 'PUT', '/buddynext/v1/posts/{id}/content-warning' ),
			Registry::UPDATE,
			$post + array(
				'content_warning'      => $yes_no,
				'content_warning_type' => $choice( array( 'nsfw', 'spoilers', 'violence', 'language' ) ),
			),
			array( 'id', 'content_warning' ),
			$answers( 'content_warning', $yes_no )
		);
		$registry->add_route(
			'buddynext-moderation/get-moderation-log',
			__( 'Read the moderation log', 'buddynext' ),
			__( 'What moderators did, newest first.', 'buddynext' ),
			array( 'GET', '/buddynext/v1/moderation/log' ),
			Registry::READ,
			array(
				'space_id'   => $id( __( 'Only this Space.', 'buddynext' ) ),
				'user_id'    => $id( __( 'Only this member.', 'buddynext' ) ),
				'action'     => $text,
				'since_days' => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 366,
				),
			) + $pages,
			array(),
			$paged(
				Registry::output(
					array(
						'id'          => $number,
						'action'      => $text,
						'note'        => $maybe,
						'moderator'   => $text,
						'member'      => $text,
						'object_type' => $maybe,
						'object_id'   => $number,
						'space_id'    => $number,
						'created_at'  => $text,
					),
					array( 'id', 'action' )
				)
			),
			array(
				'row'  => static fn( array $row ): array => array(
					'moderator' => buddynext_member_label( (int) $row['actor_id'] ),
					'member'    => buddynext_member_label( (int) $row['target_user_id'] ),
				),
				'more' => Registry::screen(
					'moderation',
					'log',
					array(
						'action'   => 'log_action',
						'user_id'  => 'log_target',
						'space_id' => 'log_space',
					)
				),
			)
		);
		$registry->add_route(
			'buddynext-moderation/list-suspension-reasons',
			__( 'List suspension reasons', 'buddynext' ),
			__( 'The reason_code values suspend-member takes.', 'buddynext' ),
			array( 'GET', '/buddynext/v1/moderation/suspension-reasons' ),
			Registry::READ,
			array(),
			array(),
			$answers(
				'items',
				$list_of(
					Registry::output(
						array(
							'code'  => $text,
							'label' => $text,
						),
						array( 'code' )
					)
				)
			)
		);
		$report = array( 'id' => $id( __( 'The report ID.', 'buddynext' ) ) );
		$registry->add_route( 'buddynext-moderation/escalate-report', __( 'Escalate a report', 'buddynext' ), __( 'Passes a report on to the site administrators.', 'buddynext' ), array( 'PUT', '/buddynext/v1/reports/{id}/escalate' ), Registry::UPDATE, $report, array( 'id' ), $answers( 'escalated', $yes_no ) );
		$registry->add_route( 'buddynext-moderation/resolve-report', __( 'Resolve a report', 'buddynext' ), __( 'Closes a report as handled. The content stays as it is.', 'buddynext' ), array( 'PUT', '/buddynext/v1/reports/{id}/resolve' ), Registry::UPDATE, $report, array( 'id' ), $answers( 'resolved', $yes_no ) );
		$registry->add_route(
			'buddynext-moderation/list-strikes',
			__( 'List a member\'s strikes', 'buddynext' ),
			__( 'The strikes a member has.', 'buddynext' ),
			array( 'GET', '/buddynext/v1/users/{id}/strikes' ),
			Registry::READ,
			$member,
			array( 'id' ),
			Registry::output(
				array(
					'count'   => $whole,
					'strikes' => $list_of( $row ),
				),
				array( 'count', 'strikes' )
			)
		);
		$registry->add_route(
			'buddynext-moderation/issue-strike',
			__( 'Give a member a strike', 'buddynext' ),
			__( 'Adds a strike. Enough strikes suspend the member automatically. They are told.', 'buddynext' ),
			array( 'POST', '/buddynext/v1/users/{id}/strikes' ),
			array( false, true, false, true ),
			$member + $reason,
			array( 'id' ),
			Registry::output(
				array(
					'strike_id' => $whole,
					'suspended' => $yes_no,
				),
				array( 'strike_id' )
			)
		);
		$registry->add_route( 'buddynext-moderation/reverse-strike', __( 'Take a strike back', 'buddynext' ), __( 'Takes back a strike.', 'buddynext' ), array( 'POST', '/buddynext/v1/users/{id}/strikes/{strike_id}/reverse' ), Registry::UPDATE, $member + array( 'strike_id' => $id( __( 'The strike ID, from list-strikes.', 'buddynext' ) ) ), array( 'id', 'strike_id' ), $answers( 'reversed', $yes_no ) );
		$registry->add_route(
			'buddynext-moderation/warn-member',
			__( 'Warn a member', 'buddynext' ),
			__( 'Sends a member a warning.', 'buddynext' ),
			array( 'POST', '/buddynext/v1/users/{id}/warn' ),
			array( false, false, false, true ),
			$member + array(
				'message'  => $text + array( 'minLength' => 1 ),
				'space_id' => $id( __( 'The Space it is about.', 'buddynext' ) ),
			),
			array( 'id', 'message' ),
			$answers( 'warned', $yes_no ),
			array( 'confirm' => true )
		);
		$registry->add_route( 'buddynext-moderation/list-warnings', __( 'List a member\'s warnings', 'buddynext' ), __( 'The warnings a member was sent.', 'buddynext' ), array( 'GET', '/buddynext/v1/users/{id}/warnings' ), Registry::READ, $member, array( 'id' ), $row, array( 'list' => true ) );
		$hidden = $answers( 'shadow_banned', $yes_no );
		$registry->add_route( 'buddynext-moderation/get-shadow-ban', __( 'See if a member is shadow banned', 'buddynext' ), __( 'Whether other members cannot see what this member posts.', 'buddynext' ), array( 'GET', '/buddynext/v1/users/{id}/shadow-ban' ), Registry::READ, $member, array( 'id' ), $hidden );
		$registry->add_route( 'buddynext-moderation/shadow-ban-member', __( 'Shadow ban a member', 'buddynext' ), __( 'Hides what a member posts from everyone else, without telling them.', 'buddynext' ), array( 'POST', '/buddynext/v1/users/{id}/shadow-ban' ), Registry::REMOVE, $member, array( 'id' ), $hidden );
		$registry->add_route( 'buddynext-moderation/lift-shadow-ban', __( 'Lift a shadow ban', 'buddynext' ), __( 'Shows a member\'s posts to everyone again.', 'buddynext' ), array( 'DELETE', '/buddynext/v1/users/{id}/shadow-ban' ), Registry::UPDATE, $member, array( 'id' ), $hidden );

		// Webhooks. Their routes exist only while the feature is on.
		if ( ! buddynext_feature_enabled( 'webhooks' ) ) {
			return;
		}
		$hook    = array(
			'url'    => $text + array( 'description' => __( 'Full https:// address that receives the events.', 'buddynext' ) ),
			'events' => $list_of( $text ) + array( 'description' => __( 'Event names, such as post.created. An empty list sends them all.', 'buddynext' ) ),
			'secret' => $text + array( 'description' => __( 'Signing key. Made for you when left out.', 'buddynext' ) ),
		);
		$hook_id = array( 'id' => $id( __( 'The webhook ID, from list-webhooks.', 'buddynext' ) ) );
		$outside = array( false, false, true, true );
		$sent    = Registry::output(
			array(
				'id'            => $number,
				'event'         => $text,
				'status'        => $text,
				'response_code' => $number,
				'response_body' => $maybe,
				'created_at'    => $text,
			),
			array( 'id' )
		);
		$registry->add_route(
			'buddynext/list-webhooks',
			__( 'List webhooks', 'buddynext' ),
			__( 'Outside addresses that receive community events. The signing key is not shown.', 'buddynext' ),
			array( 'GET', '/buddynext/v1/webhooks' ),
			Registry::READ,
			array(),
			array(),
			Registry::output(
				array(
					'id'         => $number,
					'url'        => $text,
					'events'     => $list_of( $text ),
					'has_secret' => $yes_no,
				),
				array( 'id', 'url' )
			),
			array( 'list' => true )
		);
		$registry->add_route(
			'buddynext/create-webhook',
			__( 'Create a webhook', 'buddynext' ),
			__( 'Sends community events, with member details, to an outside address. The answer shows the signing key once.', 'buddynext' ),
			array( 'POST', '/buddynext/v1/webhooks' ),
			array( false, false, false, true ),
			$hook,
			array( 'url', 'events' ),
			Registry::output(
				array(
					'id'     => $whole,
					'secret' => $text,
				),
				array( 'id' )
			),
			array( 'confirm' => true )
		);
		$registry->add_route( 'buddynext/update-webhook', __( 'Change a webhook', 'buddynext' ), __( 'Changes the address, the events or the signing key, or pauses it. What you leave out stays as it is.', 'buddynext' ), array( 'PUT', '/buddynext/v1/webhooks/{id}' ), $outside, $hook_id + $hook + array( 'is_active' => $yes_no ), array( 'id' ), $answers( 'success', $yes_no ), array( 'confirm' => true ) );
		$registry->add_route( 'buddynext/delete-webhook', __( 'Delete a webhook', 'buddynext' ), __( 'Stops sending events to an address.', 'buddynext' ), array( 'DELETE', '/buddynext/v1/webhooks/{id}' ), Registry::REMOVE, $hook_id, array( 'id' ), $answers( 'deleted', $yes_no ) );
		$registry->add_route( 'buddynext/test-webhook', __( 'Test a webhook', 'buddynext' ), __( 'Sends a test event to the address and says whether it arrived.', 'buddynext' ), array( 'POST', '/buddynext/v1/webhooks/{id}/test' ), $outside, $hook_id, array( 'id' ), $answers( 'success', $yes_no ) );
		$registry->add_route( 'buddynext/read-webhook-log', __( 'Read a webhook\'s delivery log', 'buddynext' ), __( 'The latest deliveries to one address.', 'buddynext' ), array( 'GET', '/buddynext/v1/webhooks/{id}/log' ), Registry::READ, $hook_id + $pages, array( 'id' ), $paged( $sent ), array( 'more' => Registry::screen( 'settings', 'webhooks' ) ) );
	}
}
