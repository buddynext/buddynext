<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Moderation abilities: the site owner's and moderators' daily work (the reports
 * queue, suspensions, appeals) and the read-only community overview.
 *
 * Each ability runs the moderation REST route as the current user (see Registry),
 * so the Roles & Capabilities map decides who may act, and the guards those routes
 * hold (the site owner can never be suspended) apply unchanged.
 *
 * @package BuddyNext\Abilities
 */

declare( strict_types=1 );

namespace BuddyNext\Abilities;

use BuddyNext\Moderation\ModerationService;
use BuddyNext\REST\ResponseSchema;

/**
 * Registers the buddynext-moderation and buddynext-community categories and abilities.
 */
final class ModerationAbilities {

	/**
	 * Add the moderation and community categories and abilities to the registry.
	 *
	 * @param Registry $registry The shared registry.
	 */
	public function register( Registry $registry ): void {

		$id        = static fn( string $what ): array => array(
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => $what,
		);
		$page      = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		$maybe     = array( 'type' => array( 'string', 'null' ) );
		$number    = array( 'type' => array( 'integer', 'string', 'null' ) ); // Row columns come as strings or numbers.
		$queue     = static fn( array $item ): array => Registry::output(
			array(
				'items' => array(
					'type'  => 'array',
					'items' => $item,
				),
				'total' => array( 'type' => 'integer' ),
			),
			array( 'items', 'total' )
		);
		$report_id = Registry::input( array( 'id' => $id( __( 'The report ID.', 'buddynext' ) ) ), array( 'id' ) );
		$decide    = Registry::input(
			array(
				'id'   => $id( __( 'The appeal ID.', 'buddynext' ) ),
				'note' => array( 'type' => 'string' ),
			),
			array( 'id' )
		);
		$decision  = Registry::output(
			array(
				'appeal_id' => array( 'type' => 'integer' ),
				'decision'  => array( 'type' => 'string' ),
			),
			array( 'decision' )
		);

		$registry->add(
			'buddynext-moderation/list-reports',
			array(
				'label'         => __( 'List the reports queue', 'buddynext' ),
				'description'   => __( 'Returns one page of open reports the current user may review, oldest first; pass space_id for one Space\'s queue.', 'buddynext' ),
				'readonly'      => true,
				'member_text'   => true,
				'destructive'   => false,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'GET', '/buddynext/v1/reports/queue' ),
				'more'          => Registry::screen(
					'moderation',
					'reports',
					array(
						'object_type' => 'mod_type',
						'reason'      => 'mod_reason',
					)
				),
				'input_schema'  => Registry::input(
					array(
						'space_id'    => $id( __( 'Only reports in this Space.', 'buddynext' ) ),
						'object_type' => array( 'type' => 'string' ),
						'reason'      => array( 'type' => 'string' ),
						'per_page'    => $page + array( 'maximum' => 100 ),
						'page'        => $page,
					)
				),
				'output_schema' => $queue(
					Registry::output(
						array(
							'id'            => array( 'type' => 'integer' ),
							'object_type'   => array( 'type' => 'string' ),
							'object_id'     => $number,
							'reason'        => array( 'type' => 'string' ),
							'notes'         => $maybe,
							'status'        => array( 'type' => 'string' ),
							'space_id'      => $number,
							'report_count'  => $number,
							'offender_id'   => $number,
							'offender_name' => $maybe,
							'created_at'    => array( 'type' => 'string' ),
						),
						array( 'id' )
					)
				),
			)
		);

		$registry->add(
			'buddynext-moderation/dismiss-report',
			array(
				'label'         => __( 'Dismiss a report', 'buddynext' ),
				'description'   => __( 'Closes a report and leaves the reported content in place.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => true,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'POST', '/buddynext/v1/reports/{id}/dismiss' ),
				'input_schema'  => $report_id,
				'output_schema' => Registry::output( array( 'dismissed' => array( 'type' => 'boolean' ) ), array( 'dismissed' ) ),
			)
		);

		$registry->add(
			'buddynext-moderation/remove-reported-content',
			array(
				'label'         => __( 'Remove reported content', 'buddynext' ),
				'description'   => __( 'Removes the post or comment a report points at and closes the report.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => true,
				'idempotent'    => false,
				'open_world'    => false,
				'rest'          => array( 'POST', '/buddynext/v1/reports/{id}/remove' ),
				'input_schema'  => $report_id,
				'output_schema' => Registry::output( array( 'removed' => array( 'type' => 'boolean' ) ), array( 'removed' ) ),
			)
		);

		$registry->add(
			'buddynext-moderation/suspend-member',
			array(
				'label'         => __( 'Suspend a member', 'buddynext' ),
				'description'   => __( 'Suspends a member with a reason, for duration_days or until lifted. The site owner\'s account can never be suspended.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => true,
				'idempotent'    => false,
				'open_world'    => true,
				'rest'          => array( 'POST', '/buddynext/v1/users/{id}/suspend' ),
				'input_schema'  => Registry::input(
					array(
						'id'            => $id( __( 'The member\'s user ID.', 'buddynext' ) ),
						'reason'        => array(
							'type'        => 'string',
							'description' => __( 'The reason in your own words, shown to the member. Not used when reason_code is sent; one of the two is needed.', 'buddynext' ),
						),
						'reason_code'   => array(
							'type'        => 'string',
							'enum'        => array_keys( ModerationService::suspension_reasons() ),
							'description' => __( 'One of the standard reasons, shown to the member in place of reason.', 'buddynext' ),
						),
						'note'          => array(
							'type'        => 'string',
							'maxLength'   => 300,
							'description' => __( 'Added after the reason_code and shown to the member. Needed with "other".', 'buddynext' ),
						),
						'duration_days' => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => __( 'Leave out for a suspension that lasts until it is lifted.', 'buddynext' ),
						),
						'hide_posts'    => array( 'type' => 'boolean' ),
					),
					array( 'id' )
				),
				'output_schema' => Registry::output( array( 'suspension_id' => array( 'type' => 'integer' ) ), array( 'suspension_id' ) ),
			)
		);

		$registry->add(
			'buddynext-moderation/lift-suspension',
			array(
				'label'         => __( 'Lift a suspension', 'buddynext' ),
				'description'   => __( 'Ends a member\'s active suspension.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => true,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'DELETE', '/buddynext/v1/users/{id}/suspend' ),
				'input_schema'  => Registry::input( array( 'id' => $id( __( 'The member\'s user ID.', 'buddynext' ) ) ), array( 'id' ) ),
				'output_schema' => Registry::output( array( 'suspended' => array( 'type' => 'boolean' ) ), array( 'suspended' ) ),
			)
		);

		$registry->add(
			'buddynext-moderation/list-appeals',
			array(
				'label'         => __( 'List appeals', 'buddynext' ),
				'description'   => __( 'Returns one page of suspension appeals waiting for a decision.', 'buddynext' ),
				'readonly'      => true,
				'member_text'   => true,
				'destructive'   => false,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'GET', '/buddynext/v1/appeals' ),
				'row'           => static fn( array $row ): array => array( 'member' => buddynext_member_label( (int) $row['user_id'] ) ),
				'more'          => Registry::screen( 'moderation', 'appeals' ),
				'input_schema'  => Registry::input(
					array(
						'per_page' => $page + array( 'maximum' => 50 ),
						'page'     => $page,
					)
				),
				'output_schema' => $queue(
					Registry::output(
						array(
							'id'         => array( 'type' => 'integer' ),
							'user_id'    => array( 'type' => 'integer' ),
							'member'     => array( 'type' => 'string' ),
							'message'    => $maybe,
							'status'     => array( 'type' => 'string' ),
							'created_at' => array( 'type' => 'string' ),
						),
						array( 'id' )
					)
				),
			)
		);

		$registry->add(
			'buddynext-moderation/approve-appeal',
			array(
				'label'         => __( 'Approve an appeal', 'buddynext' ),
				'description'   => __( 'Accepts a member\'s appeal, which lifts their suspension, with an optional note to them.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => true,
				'idempotent'    => false,
				'open_world'    => true,
				'rest'          => array( 'POST', '/buddynext/v1/appeals/{id}/approve' ),
				'input_schema'  => $decide,
				'output_schema' => $decision,
			)
		);

		$registry->add(
			'buddynext-moderation/deny-appeal',
			array(
				'label'         => __( 'Deny an appeal', 'buddynext' ),
				'description'   => __( 'Turns down a member\'s appeal; the suspension stays. An optional note goes to the member.', 'buddynext' ),
				'readonly'      => false,
				'destructive'   => true,
				'idempotent'    => false,
				'open_world'    => true,
				'rest'          => array( 'POST', '/buddynext/v1/appeals/{id}/deny' ),
				'input_schema'  => $decide,
				'output_schema' => $decision,
			)
		);

		$registry->add(
			'buddynext-community/get-overview',
			array(
				'label'         => __( 'Read the community overview', 'buddynext' ),
				'description'   => __( 'Returns the numbers on the Community Admin overview: members (total, new today), active Spaces, posts today and yesterday, open and urgent reports, pending join requests.', 'buddynext' ),
				'readonly'      => true,
				'destructive'   => false,
				'idempotent'    => true,
				'open_world'    => false,
				'rest'          => array( 'GET', '/buddynext/v1/community-admin/overview' ),
				'input_schema'  => Registry::input( array() ),
				'output_schema' => ResponseSchema::community_admin_overview(),
			)
		);
	}
}
