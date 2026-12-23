<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Feed abilities: what a member does every day with posts, comments, reactions,
 * bookmarks and notifications.
 *
 * Each ability runs the REST route the feed and notification screens already
 * call, as the current user (see Registry).
 *
 * @package BuddyNext\Abilities
 */

declare( strict_types=1 );

namespace BuddyNext\Abilities;

use BuddyNext\Core\PageRouter;
use BuddyNext\Feed\PostService;

/**
 * Registers the buddynext-feed and buddynext-notifications categories and abilities.
 */
final class FeedAbilities {

	/**
	 * Add the feed and notification categories and abilities to the registry.
	 *
	 * @param Registry $registry The shared registry.
	 */
	public function register( Registry $registry ): void {

		$id      = static fn( string $what ): array => array(
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => $what,
		);
		$post_id = $id( __( 'The post ID.', 'buddynext' ) );
		$page    = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		$post    = Registry::output(
			array(
				'id'            => array( 'type' => 'integer' ),
				'user_id'       => array( 'type' => 'integer' ),
				'type'          => array( 'type' => 'string' ),
				'content'       => array( 'type' => array( 'string', 'null' ) ),
				'privacy'       => array( 'type' => 'string' ),
				'status'        => array( 'type' => 'string' ),
				'comment_count' => array( 'type' => 'integer' ),
				'created_at'    => array( 'type' => array( 'string', 'null' ) ),
			),
			array( 'id' )
		);
		// A post in a list: who wrote it, where, and its page.
		$listed                = $post;
		$listed['properties'] += array(
			'space_id'       => array( 'type' => array( 'integer', 'null' ) ),
			'space_name'     => array( 'type' => array( 'string', 'null' ) ),
			'author'         => Registry::output( array( 'display_name' => array( 'type' => 'string' ) ) ),
			'reaction_count' => array( 'type' => 'integer' ),
			'url'            => array( 'type' => 'string' ),
		);
		$post_url              = static fn( array $row ): array => array( 'url' => PageRouter::post_url( (int) $row['id'] ) );

		$registry->add(
			'buddynext-feed/get-home-feed',
			array(
				'label'         => __( 'Read my home feed', 'buddynext' ),
				'description'   => __( 'Returns one page of the current member\'s home feed, newest first, with only the posts the member may see. Pass next_cursor back as cursor for the next page.', 'buddynext' ),
				'readonly'      => true,
				'member_text'   => true,
				'destructive'   => false,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'GET', '/buddynext/v1/feed/home' ),
				'row'           => $post_url,
				'more'          => static fn(): string => PageRouter::activity_url(),
				'input_schema'  => Registry::input(
					array(
						'filter'   => array(
							'type'    => 'string',
							'enum'    => array( 'for-you', 'following', 'spaces', 'network' ),
							'default' => 'for-you',
						),
						'per_page' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 50,
						),
						'cursor'   => array(
							'type'        => 'string',
							'description' => __( 'The next_cursor from the previous page.', 'buddynext' ),
						),
					)
				),
				'output_schema' => Registry::output(
					array(
						'items'       => array(
							'type'  => 'array',
							'items' => $listed,
						),
						'next_cursor' => array( 'type' => array( 'string', 'null' ) ),
					),
					array( 'items' )
				),
			)
		);

		$registry->add(
			'buddynext-feed/create-post',
			array(
				'label'         => __( 'Create a post', 'buddynext' ),
				'description'   => __( 'Publishes a text post as the current member, on their profile or in a Space they may post in. The community\'s posting rules (approval, rate limits, banned words) apply.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => false,
				'idempotent'    => false,
				'open_world'    => false,
				'rest'          => array( 'POST', '/buddynext/v1/posts' ),
				'input_schema'  => Registry::input(
					array(
						'content'      => array(
							'type'      => 'string',
							'minLength' => 1,
						),
						'space_id'     => $id( __( 'Post in this Space instead of the profile.', 'buddynext' ) ),
						'privacy'      => array(
							'type' => 'string',
							'enum' => PostService::valid_privacy_values(),
						),
						'members_only' => array( 'type' => 'boolean' ),
					),
					array( 'content' )
				),
				'output_schema' => $post,
			)
		);

		$registry->add(
			'buddynext-feed/update-post',
			array(
				'label'         => __( 'Edit my post', 'buddynext' ),
				'description'   => __( 'Changes the text or audience of a post the current member may edit.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => true,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'PUT', '/buddynext/v1/posts/{id}' ),
				'input_schema'  => Registry::input(
					array(
						'id'           => $post_id,
						'content'      => array(
							'type'      => 'string',
							'minLength' => 1,
						),
						'privacy'      => array(
							'type' => 'string',
							'enum' => PostService::valid_privacy_values(),
						),
						'members_only' => array( 'type' => 'boolean' ),
					),
					array( 'id' )
				),
				'output_schema' => $post,
			)
		);

		$registry->add(
			'buddynext-feed/delete-post',
			array(
				'label'         => __( 'Delete my post', 'buddynext' ),
				'description'   => __( 'Deletes a post the current member may delete, with its comments and reactions.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => true,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'DELETE', '/buddynext/v1/posts/{id}' ),
				'input_schema'  => Registry::input( array( 'id' => $post_id ), array( 'id' ) ),
				'output_schema' => Registry::output( array( 'deleted' => array( 'type' => 'boolean' ) ), array( 'deleted' ) ),
			)
		);

		$object  = array(
			'object_type' => array(
				'type' => 'string',
				'enum' => array( 'post', 'comment' ),
			),
			'object_id'   => $id( __( 'The post (or comment) ID.', 'buddynext' ) ),
		);
		$comment = Registry::output(
			array(
				'id'          => array( 'type' => 'integer' ),
				'user_id'     => array( 'type' => 'integer' ),
				'object_type' => array( 'type' => 'string' ),
				'object_id'   => array( 'type' => 'integer' ),
				'content'     => array( 'type' => 'string' ),
				'author_name' => array( 'type' => 'string' ),
				'created_at'  => array( 'type' => 'string' ),
			),
			array( 'id' )
		);
		$thread  = $comment;

		$thread['properties']['replies'] = array(
			'type'  => 'array',
			'items' => $comment,
		);

		$registry->add(
			'buddynext-feed/list-comments',
			array(
				'label'         => __( 'Read the comments on a post', 'buddynext' ),
				'description'   => __( 'Returns one page of a post\'s comments with their replies, as the current user may see them.', 'buddynext' ),
				'readonly'      => true,
				'member_text'   => true,
				'destructive'   => false,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'GET', '/buddynext/v1/comments' ),
				'more'          => static fn( array $input ): string => 'post' === $input['object_type'] ? PageRouter::post_url( (int) $input['object_id'] ) : '',
				'input_schema'  => Registry::input(
					$object + array(
						'per_page' => $page + array( 'maximum' => 50 ),
						'page'     => $page,
					),
					array( 'object_type', 'object_id' )
				),
				'output_schema' => Registry::output(
					array(
						'items' => array(
							'type'  => 'array',
							'items' => $thread,
						),
						'total' => array( 'type' => 'integer' ),
					),
					array( 'items' )
				),
			)
		);

		$registry->add(
			'buddynext-feed/add-comment',
			array(
				'label'         => __( 'Comment on a post', 'buddynext' ),
				'description'   => __( 'Adds a comment to a post as the current member. Pass parent_id to reply to a comment.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => false,
				'idempotent'    => false,
				'open_world'    => false,
				'rest'          => array( 'POST', '/buddynext/v1/comments' ),
				'input_schema'  => Registry::input(
					$object + array(
						'content'   => array(
							'type'      => 'string',
							'minLength' => 1,
						),
						'parent_id' => $id( __( 'The comment being replied to.', 'buddynext' ) ),
					),
					array( 'object_type', 'object_id', 'content' )
				),
				'output_schema' => $comment,
			)
		);

		$registry->add(
			'buddynext-feed/delete-comment',
			array(
				'label'         => __( 'Delete my comment', 'buddynext' ),
				'description'   => __( 'Deletes a comment the current member may delete.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => true,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'DELETE', '/buddynext/v1/comments/{id}' ),
				'input_schema'  => Registry::input( array( 'id' => $id( __( 'The comment ID.', 'buddynext' ) ) ), array( 'id' ) ),
				'output_schema' => Registry::output( array( 'deleted' => array( 'type' => 'boolean' ) ), array( 'deleted' ) ),
			)
		);

		$registry->add(
			'buddynext-feed/toggle-reaction',
			array(
				'label'         => __( 'React to a post or comment', 'buddynext' ),
				'description'   => __( 'Toggles the current member\'s reaction: adds it, switches it to the given reaction, or removes it when the member already reacted with that one. has_reacted tells which.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => false,
				'idempotent'    => false,
				'open_world'    => false,
				'rest'          => array( 'POST', '/buddynext/v1/reactions/toggle' ),
				'input_schema'  => Registry::input(
					$object + array(
						'emoji' => array(
							'type'        => 'string',
							'default'     => 'like',
							'description' => __( 'A reaction type the site has enabled, for example like.', 'buddynext' ),
						),
					),
					array( 'object_type', 'object_id' )
				),
				'output_schema' => Registry::output(
					array(
						'has_reacted' => array( 'type' => 'boolean' ),
						'emoji'       => array( 'type' => array( 'string', 'null' ) ),
						'count'       => array( 'type' => 'integer' ),
					),
					array( 'has_reacted' )
				),
			)
		);

		$bookmarked = Registry::output( array( 'bookmarked' => array( 'type' => 'boolean' ) ), array( 'bookmarked' ) );

		$registry->add(
			'buddynext-feed/bookmark-post',
			array(
				'label'         => __( 'Bookmark a post', 'buddynext' ),
				'description'   => __( 'Saves a post the current member can see to their bookmarks.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => false,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'POST', '/buddynext/v1/posts/{id}/bookmark' ),
				'input_schema'  => Registry::input( array( 'id' => $post_id ), array( 'id' ) ),
				'output_schema' => $bookmarked,
			)
		);

		$registry->add(
			'buddynext-feed/remove-bookmark',
			array(
				'label'         => __( 'Remove a bookmark', 'buddynext' ),
				'description'   => __( 'Removes a post from the current member\'s bookmarks.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => true,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'DELETE', '/buddynext/v1/posts/{id}/bookmark' ),
				'input_schema'  => Registry::input( array( 'id' => $post_id ), array( 'id' ) ),
				'output_schema' => $bookmarked,
			)
		);

		$registry->add(
			'buddynext-feed/list-bookmarks',
			array(
				'label'         => __( 'List my bookmarks', 'buddynext' ),
				'description'   => __( 'Returns one page of the current member\'s bookmarked post IDs, newest first; with expand set to posts, the posts themselves.', 'buddynext' ),
				'readonly'      => true,
				'member_text'   => true,
				'destructive'   => false,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'GET', '/buddynext/v1/me/bookmarks' ),
				'row'           => $post_url,
				'more'          => static fn(): string => PageRouter::bookmarks_url(),
				'input_schema'  => Registry::input(
					array(
						'expand'   => array(
							'type' => 'string',
							'enum' => array( '', 'posts' ),
						),
						'per_page' => $page + array( 'maximum' => 50 ),
						'page'     => $page,
					)
				),
				'output_schema' => Registry::output(
					array(
						'total' => array( 'type' => 'integer' ),
						'ids'   => array(
							'type'  => 'array',
							'items' => array( 'type' => 'integer' ),
						),
						'items' => array(
							'type'  => 'array',
							'items' => $listed,
						),
					)
				),
			)
		);

		$utc = static fn( string $what ): array => array(
			'type'        => 'string',
			'pattern'     => '^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$',
			'description' => $what,
		);

		// Off means gone: with Scheduled posts off, POST /posts publishes now, so a
		// schedule-post call would put the post live early.
		if ( buddynext_feature_enabled( 'scheduled-posts' ) ) {
			$registry->add(
				'buddynext-feed/schedule-post',
				array(
					'label'         => __( 'Schedule a post', 'buddynext' ),
					'description'   => __( 'Saves a text post as the current member to publish at a future time, on their profile or in a Space they may post in. Needs the schedule-post permission; the community\'s posting rules apply.', 'buddynext' ),
					'readonly'      => false,
					'destructive'   => false,
					'idempotent'    => false,
					'open_world'    => false,
					'rest'          => array( 'POST', '/buddynext/v1/posts' ),
					'input_schema'  => Registry::input(
						array(
							'content'      => array(
								'type'      => 'string',
								'minLength' => 1,
							),
							'scheduled_at' => $utc( __( 'When to publish, in UTC as Y-m-d H:i:s. Must be in the future.', 'buddynext' ) ),
							'space_id'     => $id( __( 'Post in this Space instead of the profile.', 'buddynext' ) ),
							'privacy'      => array(
								'type' => 'string',
								'enum' => PostService::valid_privacy_values(),
							),
						),
						array( 'content', 'scheduled_at' )
					),
					'output_schema' => $post,
				)
			);

			$registry->add(
				'buddynext-feed/list-scheduled-posts',
				array(
					'label'         => __( 'List my scheduled posts', 'buddynext' ),
					'description'   => __( 'Returns one page of the current member\'s scheduled posts, soonest first. Pass next_cursor back as cursor for the next page.', 'buddynext' ),
					'readonly'      => true,
					'destructive'   => false,
					'idempotent'    => true,
					'open_world'    => false,
					'rest'          => array( 'GET', '/buddynext/v1/me/scheduled-posts' ),
					'input_schema'  => Registry::input(
						array(
							'per_page' => $page + array( 'maximum' => 100 ),
							'cursor'   => array( 'type' => 'string' ),
						)
					),
					'output_schema' => Registry::output(
						array(
							'items'       => array(
								'type'  => 'array',
								'items' => $post,
							),
							'next_cursor' => array( 'type' => array( 'string', 'null' ) ),
						),
						array( 'items' )
					),
				)
			);
		}

		$registry->add(
			'buddynext-feed/get-my-draft',
			array(
				'label'         => __( 'Read my saved draft', 'buddynext' ),
				'description'   => __( 'Returns the post the current member left unfinished in the composer, or an empty payload when there is none.', 'buddynext' ),
				'readonly'      => true,
				'destructive'   => false,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'GET', '/buddynext/v1/me/drafts' ),
				'input_schema'  => Registry::input( array() ),
				'output_schema' => Registry::output(
					array(
						'payload' => Registry::output(
							array(
								'content'            => array( 'type' => 'string' ),
								'composerType'       => array( 'type' => 'string' ),
								'privacy'            => array( 'type' => 'string' ),
								'spaceId'            => array( 'type' => 'integer' ),
								'savedAt'            => array( 'type' => 'integer' ),
								'linkUrl'            => array( 'type' => 'string' ),
								'pollOptions'        => array(
									'type'  => 'array',
									'items' => array( 'type' => 'string' ),
								),
								'contentWarning'     => array( 'type' => 'boolean' ),
								'contentWarningType' => array( 'type' => 'string' ),
							)
						),
					),
					array( 'payload' )
				),
			)
		);

		// Off means gone: no announcement abilities while Announcements is switched off.
		if ( buddynext_feature_enabled( 'announcements' ) ) {
			$registry->add(
				'buddynext-feed/announce',
				array(
					'label'         => __( 'Post a site-wide announcement', 'buddynext' ),
					'description'   => __( 'Publishes an announcement pinned to the top of every member\'s home feed until it expires or is ended. Needs the announce permission.', 'buddynext' ),
					'readonly'      => false,
					'destructive'   => false,
					'idempotent'    => false,
					'open_world'    => false,
					'rest'          => array( 'POST', '/buddynext/v1/posts' ),
					'fixed'         => array( 'type' => 'announcement' ),
					'input_schema'  => Registry::input(
						array(
							'content'                 => array(
								'type'      => 'string',
								'minLength' => 1,
							),
							'announcement_expires_at' => $utc( __( 'When the announcement ends by itself, in UTC as Y-m-d H:i:s.', 'buddynext' ) ),
						),
						array( 'content' )
					),
					'output_schema' => $post,
				)
			);

			$registry->add(
				'buddynext-feed/end-announcement',
				array(
					'label'         => __( 'End an announcement', 'buddynext' ),
					'description'   => __( 'Ends a site-wide announcement now, so it leaves every home feed. Needs the announce permission.', 'buddynext' ),
					'readonly'      => false,
					'destructive'   => true,
					'idempotent'    => true,
					'open_world'    => false,
					'rest'          => array( 'POST', '/buddynext/v1/feed/announcements/{id}/end' ),
					'input_schema'  => Registry::input( array( 'id' => $id( __( 'The announcement post ID.', 'buddynext' ) ) ), array( 'id' ) ),
					'output_schema' => Registry::output( array( 'ended' => array( 'type' => 'boolean' ) ), array( 'ended' ) ),
				)
			);
		}

		$registry->add(
			'buddynext-notifications/list-notifications',
			array(
				'label'         => __( 'List my notifications', 'buddynext' ),
				'description'   => __( 'Returns one page of the current member\'s notifications, newest first. Pass next_cursor back as cursor for the next page.', 'buddynext' ),
				'readonly'      => true,
				'member_text'   => true,
				'destructive'   => false,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'GET', '/buddynext/v1/me/notifications' ),
				'more'          => static fn(): string => PageRouter::notifications_url(),
				'input_schema'  => Registry::input(
					array(
						'filter'   => array(
							'type' => 'string',
							'enum' => array( 'all', 'unread', 'read', 'reaction', 'comment', 'mention', 'follow', 'space', 'message', 'jobs', 'achievements' ),
						),
						'per_page' => $page + array( 'maximum' => 50 ),
						'cursor'   => array( 'type' => 'string' ),
					)
				),
				'output_schema' => Registry::output(
					array(
						'items'       => array(
							'type'  => 'array',
							'items' => Registry::output(
								array(
									'id'         => array( 'type' => 'integer' ),
									'type'       => array( 'type' => 'string' ),
									'message'    => array( 'type' => 'string' ),
									'actor_name' => array( 'type' => 'string' ),
									'url'        => array( 'type' => 'string' ),
									'is_read'    => array( 'type' => 'boolean' ),
									'created_at' => array( 'type' => 'string' ),
								)
							),
						),
						'next_cursor' => array( 'type' => array( 'string', 'null' ) ),
					),
					array( 'items' )
				),
			)
		);

		$registry->add(
			'buddynext-notifications/get-unread-count',
			array(
				'label'         => __( 'Count my unread notifications', 'buddynext' ),
				'description'   => __( 'Returns how many of the current member\'s notifications are unread, in total and per tab.', 'buddynext' ),
				'readonly'      => true,
				'destructive'   => false,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'GET', '/buddynext/v1/me/notifications/unread-count' ),
				'input_schema'  => Registry::input( array() ),
				'output_schema' => Registry::output(
					array(
						'count'  => array( 'type' => 'integer' ),
						'by_tab' => array(
							'type'                 => 'object',
							'additionalProperties' => array( 'type' => 'integer' ),
						),
					),
					array( 'count' )
				),
			)
		);

		$read = Registry::output( array( 'read' => array( 'type' => 'boolean' ) ), array( 'read' ) );

		$registry->add(
			'buddynext-notifications/mark-notification-read',
			array(
				'label'         => __( 'Mark a notification read', 'buddynext' ),
				'description'   => __( 'Marks one of the current member\'s notifications as read.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => false,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'POST', '/buddynext/v1/me/notifications/{id}/read' ),
				'input_schema'  => Registry::input( array( 'id' => $id( __( 'The notification ID.', 'buddynext' ) ) ), array( 'id' ) ),
				'output_schema' => $read,
			)
		);

		$registry->add(
			'buddynext-notifications/mark-all-notifications-read',
			array(
				'label'         => __( 'Mark all my notifications read', 'buddynext' ),
				'description'   => __( 'Marks every notification of the current member as read.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => false,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'POST', '/buddynext/v1/me/notifications/read-all' ),
				'input_schema'  => Registry::input( array() ),
				'output_schema' => $read,
			)
		);
	}
}
