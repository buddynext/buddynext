<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * REST: admin screen buttons that had only a form behind them.
 *
 * GET    /buddynext/v1/admin/pending-members
 * POST   /buddynext/v1/admin/members/{id}/verify
 * POST   /buddynext/v1/admin/members/{id}/password-reset
 * PUT    /buddynext/v1/admin/members/{id}/account
 * GET    /buddynext/v1/admin/members/export
 * GET    /buddynext/v1/admin/invites
 * POST   /buddynext/v1/admin/invites
 * POST   /buddynext/v1/admin/invites/{id}/resend
 * DELETE /buddynext/v1/admin/invites/{id}
 * POST   /buddynext/v1/admin/tools/{tool}
 * POST   /buddynext/v1/admin/emails/test
 * GET    /buddynext/v1/admin/navigation
 * PUT    /buddynext/v1/admin/navigation
 *
 * @package BuddyNext\Admin
 * @since   1.3.5
 */

declare( strict_types=1 );

namespace BuddyNext\Admin;

use BuddyNext\Admin\Members\ApprovalManager;
use BuddyNext\Admin\Members\MemberExport;
use BuddyNext\Onboarding\InviteService;
use BuddyNext\Profile\Handle;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Admin actions for the site administrator; each runs the code its screen runs.
 */
final class AdminActionsController {

	/**
	 * Register the routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		$id    = array(
			'id' => array(
				'type'     => 'integer',
				'minimum'  => 1,
				'required' => true,
			),
		);
		$pages = array(
			'page' => array(
				'type'    => 'integer',
				'minimum' => 1,
				'default' => 1,
			),
		);
		$this->route( '/admin/pending-members', 'GET', 'pending_members', $pages );
		$this->route( '/admin/members/(?P<id>\d+)/verify', 'POST', 'verify_member', $id );
		$this->route( '/admin/members/(?P<id>\d+)/password-reset', 'POST', 'send_password_reset', $id );
		$this->route(
			'/admin/members/(?P<id>\d+)/account',
			'PUT',
			'update_account',
			$id + array(
				'email'  => array( 'type' => 'string' ),
				'handle' => array( 'type' => 'string' ),
			)
		);
		$text = array(
			'type'              => 'string',
			'default'           => '',
			'sanitize_callback' => 'sanitize_text_field',
		);
		$this->route(
			'/admin/members/export',
			'GET',
			'export_members',
			array(
				'cursor'      => array(
					'type'    => 'integer',
					'minimum' => 0,
					'default' => 0,
				),
				'search'      => $text,
				'role'        => $text,
				'member_type' => $text,
				'status'      => array(
					'type'    => 'string',
					'enum'    => array( '', 'active', 'suspended', 'shadow_banned' ),
					'default' => '',
				),
			)
		);
		$this->route(
			'/admin/invites',
			'GET',
			'list_invites',
			$pages + array(
				'status'   => array(
					'type'    => 'string',
					'enum'    => array( 'pending', 'expired', 'registered', 'bounced', 'all' ),
					'default' => 'pending',
				),
				'per_page' => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 100,
					'default' => 20,
				),
			)
		);
		$this->route(
			'/admin/invites',
			'POST',
			'send_invites',
			array(
				'people' => array(
					'type'     => 'array',
					'required' => true,
					'minItems' => 1,
					'maxItems' => 50,
					'items'    => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'properties'           => array(
							'email'      => array(
								'type'     => 'string',
								'required' => true,
							),
							'first_name' => array( 'type' => 'string' ),
						),
					),
				),
			)
		);
		$this->route( '/admin/invites/(?P<id>\d+)/resend', 'POST', 'resend_invite', $id );
		$this->route( '/admin/invites/(?P<id>\d+)', 'DELETE', 'revoke_invite', $id );
		$this->route(
			'/admin/tools/(?P<tool>[a-z-]+)',
			'POST',
			'run_tool',
			array(
				'tool' => array(
					'type'     => 'string',
					'enum'     => ToolsTab::TOOLS,
					'required' => true,
				),
				'what' => array(
					'type' => 'string',
					'enum' => ToolsTab::COUNTERS,
				),
			)
		);
		$this->route(
			'/admin/emails/test',
			'POST',
			'send_test_email',
			array(
				'template' => array(
					'type'     => 'string',
					'required' => true,
				),
				'email'    => array(
					'type'    => 'string',
					'default' => '',
				),
			)
		);
		$scope = array(
			'scope' => array(
				'type'     => 'string',
				'enum'     => NavManager::scopes(),
				'required' => true,
			),
		);
		$this->route( '/admin/navigation', 'GET', 'get_navigation', $scope );
		$this->route( '/admin/navigation', 'PUT', 'update_navigation', $scope + self::navigation_args() );
	}

	/**
	 * Register one administrator route.
	 *
	 * @param string               $path   Path under buddynext/v1.
	 * @param string               $method HTTP method.
	 * @param string               $does   Method of this class.
	 * @param array<string, mixed> $args   Arguments.
	 * @return void
	 */
	private function route( string $path, string $method, string $does, array $args ): void {
		register_rest_route(
			'buddynext/v1',
			$path,
			array(
				'methods'             => $method,
				'callback'            => array( $this, $does ),
				'permission_callback' => array( $this, 'permission_check' ),
				'args'                => $args,
			)
		);
	}

	/**
	 * Only a site administrator.
	 *
	 * @return true|WP_Error
	 */
	public function permission_check() {
		return current_user_can( 'manage_options' ) ? true : new WP_Error( 'rest_forbidden', __( 'You do not have permission to do that.', 'buddynext' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Members who wait for approval, newest first, 50 a page, with what they answered at sign-up.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function pending_members( WP_REST_Request $request ): WP_REST_Response {
		$queue = new ApprovalManager();
		$items = array();
		foreach ( $queue->pending_users( (int) $request['page'] ) as $user ) {
			$items[] = array(
				'id'         => (int) $user->ID,
				'name'       => (string) $user->display_name,
				'login'      => (string) $user->user_login,
				'email'      => (string) $user->user_email,
				'registered' => (string) $user->user_registered,
				'answers'    => $queue->submitted_fields( (int) $user->ID ),
			);
		}
		return new WP_REST_Response(
			array(
				'items' => $items,
				'total' => ApprovalManager::pending_count(),
			)
		);
	}

	/**
	 * Mark a member's email address as confirmed.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function verify_member( WP_REST_Request $request ) {
		$user = get_userdata( (int) $request['id'] );
		if ( ! $user ) {
			return $this->no_member();
		}
		( new \BuddyNext\Auth\VerificationService() )->mark_verified( $user->ID );
		return new WP_REST_Response( array( 'verified' => true ) );
	}

	/**
	 * Email a member a link to choose a new password.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function send_password_reset( WP_REST_Request $request ) {
		$user = $this->editable_member( (int) $request['id'] );
		if ( is_wp_error( $user ) ) {
			return $user;
		}
		if ( get_current_user_id() === $user->ID ) {
			return new WP_Error( 'buddynext_own_account', __( 'Change your own password on your WordPress profile.', 'buddynext' ), array( 'status' => 400 ) );
		}
		$problem = Members::send_password_reset( $user );
		if ( 'reset_limited' === $problem ) {
			return new WP_Error( 'buddynext_reset_limited', __( 'This member was sent several links in the last 15 minutes. Try again later.', 'buddynext' ), array( 'status' => 429 ) );
		}
		if ( '' !== $problem ) {
			return new WP_Error( 'buddynext_reset_failed', __( 'The email could not be sent.', 'buddynext' ), array( 'status' => 500 ) );
		}
		return new WP_REST_Response( array( 'sent' => true ) );
	}

	/**
	 * Change a member's email address or handle. Both are checked before either is saved.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_account( WP_REST_Request $request ) {
		$user = $this->editable_member( (int) $request['id'] );
		if ( is_wp_error( $user ) ) {
			return $user;
		}
		if ( null === $request['email'] && null === $request['handle'] ) {
			return new WP_Error( 'buddynext_nothing_to_change', __( 'Send an email address or a handle.', 'buddynext' ), array( 'status' => 400 ) );
		}
		$email = null === $request['email'] ? $user->user_email : sanitize_email( (string) $request['email'] );
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'buddynext_bad_email', __( 'That is not a valid email address.', 'buddynext' ), array( 'status' => 400 ) );
		}
		$owner = email_exists( $email );
		if ( $owner && $owner !== $user->ID ) {
			return new WP_Error( 'buddynext_email_taken', __( 'Another account uses that email address.', 'buddynext' ), array( 'status' => 409 ) );
		}
		if ( null !== $request['handle'] ) {
			$handle = sanitize_title( (string) $request['handle'] );
			$set    = '' === $handle ? Handle::reset( $user->ID ) : Handle::set( $user->ID, $handle, true );
			if ( is_wp_error( $set ) ) {
				$set->add_data( array( 'status' => 409 ) );
				return $set;
			}
		}
		if ( $email !== $user->user_email ) {
			$saved = wp_update_user(
				array(
					'ID'         => $user->ID,
					'user_email' => $email,
				)
			);
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
		}
		return new WP_REST_Response(
			array(
				'id'     => $user->ID,
				'email'  => $email,
				'handle' => Handle::current( $user->ID ),
			)
		);
	}

	/**
	 * One page of the member list as CSV text, 500 members, with the columns of the export file.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function export_members( WP_REST_Request $request ): WP_REST_Response {
		ob_start();
		$next = ( new MemberExport() )->export_members_csv(
			array(
				'search'      => (string) $request['search'],
				'role'        => (string) $request['role'],
				'member_type' => (string) $request['member_type'],
				'status'      => (string) $request['status'],
			),
			(int) $request['cursor']
		);
		return new WP_REST_Response(
			array(
				'csv'         => (string) ob_get_clean(),
				'has_more'    => $next > 0,
				'next_cursor' => $next > 0 ? $next : null,
			)
		);
	}

	/**
	 * Invites, newest first. The link in the email is a key to an account, so it is left out.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function list_invites( WP_REST_Request $request ): WP_REST_Response {
		$service = new InviteService();
		$status  = (string) $request['status'];
		return new WP_REST_Response(
			array(
				'items' => array_map(
					static fn( array $row ): array => array(
						'id'         => (int) $row['id'],
						'email'      => (string) $row['email'],
						'status'     => (string) $row['status'],
						'space_id'   => (int) ( $row['space_id'] ?? 0 ),
						'created_at' => (string) $row['created_at'],
						'expires_at' => (string) $row['expires_at'],
					),
					$service->get_invites( $status, (int) $request['page'], (int) $request['per_page'] )
				),
				'total' => $service->count_invites( $status ),
			)
		);
	}

	/**
	 * Invite people by email. Each address gets its own answer (see InviteService::create()).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function send_invites( WP_REST_Request $request ): WP_REST_Response {
		$service = new InviteService();
		$results = array();
		foreach ( (array) $request['people'] as $person ) {
			$made      = $service->create( (string) $person['email'], sanitize_text_field( (string) ( $person['first_name'] ?? '' ) ) );
			$results[] = array(
				'email'     => (string) $person['email'],
				'status'    => $made['status'],
				'invite_id' => $made['invite_id'],
			);
		}
		return new WP_REST_Response(
			array(
				'invited' => count( array_filter( $results, static fn( array $one ): bool => in_array( $one['status'], array( 'sent', 'queued' ), true ) ) ),
				'results' => $results,
			)
		);
	}

	/**
	 * Send an invite again with a new link.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function resend_invite( WP_REST_Request $request ) {
		return ( new InviteService() )->resend( (int) $request['id'] )
			? new WP_REST_Response( array( 'sent' => true ) )
			: new WP_Error( 'buddynext_invite_not_sent', __( 'Could not resend the invite: it may no longer exist, or the email could not be sent.', 'buddynext' ), array( 'status' => 404 ) );
	}

	/**
	 * Take an invite back.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function revoke_invite( WP_REST_Request $request ) {
		return ( new InviteService() )->revoke( (int) $request['id'] )
			? new WP_REST_Response( array( 'revoked' => true ) )
			: new WP_Error( 'buddynext_no_invite', __( 'Could not revoke the invite: it may no longer exist.', 'buddynext' ), array( 'status' => 404 ) );
	}

	/**
	 * Run one of the maintenance tools.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function run_tool( WP_REST_Request $request ) {
		$tool = (string) $request['tool'];
		if ( 'recount' === $tool && ! $request['what'] ) {
			/* translators: %s: names of counters. */
			return new WP_Error( 'buddynext_recount_what', sprintf( __( 'Say what to count again: %s.', 'buddynext' ), implode( ', ', ToolsTab::COUNTERS ) ), array( 'status' => 400 ) );
		}
		return new WP_REST_Response( array( 'done' => true ) + ToolsTab::run( $tool, (string) $request['what'] ) );
	}

	/**
	 * Send one of the email templates to an address, with sample content.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function send_test_email( WP_REST_Request $request ) {
		$editor   = new EmailEditor();
		$template = (string) $request['template'];
		$known    = array_merge( ...array_values( array_map( 'array_keys', $editor->get_catalogue() ) ) );
		if ( ! in_array( $template, $known, true ) ) {
			/* translators: %s: names of email templates. */
			return new WP_Error( 'buddynext_no_template', sprintf( __( 'No such email. Use one of: %s', 'buddynext' ), implode( ', ', $known ) ), array( 'status' => 400 ) );
		}
		return $editor->send_test( $template, (string) $request['email'] )
			? new WP_REST_Response( array( 'sent' => true ) )
			: new WP_Error( 'buddynext_test_not_sent', __( 'The test email could not be sent. Check the address and the site\'s email settings.', 'buddynext' ), array( 'status' => 400 ) );
	}

	/**
	 * What a change to a menu takes; the update-navigation ability offers the same.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function navigation_args(): array {
		$text = array( 'type' => 'string' );
		$flag = array( 'type' => 'boolean' );
		return array(
			'tabs' => array(
				'type'  => 'array',
				'items' => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'slug' ),
					'properties'           => array(
						'slug'           => $text,
						'label'          => $text,
						'order'          => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 999,
						),
						'hidden'         => $flag,
						'visibility'     => array(
							'type' => 'string',
							'enum' => array( 'all', 'logged_in', 'admins', 'cap' ),
						),
						'capability'     => $text,
						'login_required' => $flag,
						'guest_label'    => $text,
						'url'            => $text,
						'remove'         => $flag,
					),
				),
			),
			'add'  => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'label', 'url' ),
				'properties'           => array(
					'label' => $text,
					'url'   => $text,
				),
			),
		);
	}

	/**
	 * The tabs of one menu, in order.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_navigation( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'tabs' => array_map(
					static fn( array $tab ): array => array(
						'slug'           => (string) $tab['slug'],
						'label'          => (string) ( $tab['label'] ?? '' ),
						'order'          => (int) ( $tab['order'] ?? 10 ),
						'hidden'         => ! empty( $tab['hidden'] ),
						'visibility'     => (string) ( $tab['visibility'] ?? 'all' ),
						'login_required' => ! empty( $tab['login_required'] ),
						'parent'         => (string) ( $tab['parent'] ?? '' ),
						'url'            => (string) ( $tab['url'] ?? '' ),
						'custom'         => ! empty( $tab['custom'] ),
					),
					( new NavManager() )->get_tabs_for_scope( (string) $request['scope'] )
				),
			)
		);
	}

	/**
	 * Change, hide, move, add or remove tabs of one menu.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_navigation( WP_REST_Request $request ) {
		$done = ( new NavManager() )->change_tabs( (string) $request['scope'], (array) $request['tabs'], (array) $request['add'] );
		return is_wp_error( $done ) ? $done : $this->get_navigation( $request );
	}

	/**
	 * A member this administrator may edit.
	 *
	 * @param int $user_id User ID.
	 * @return \WP_User|WP_Error
	 */
	private function editable_member( int $user_id ) {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return $this->no_member();
		}
		return Members::can_edit_member( $user_id ) ? $user : new WP_Error( 'rest_forbidden', __( 'You do not have permission to edit this member.', 'buddynext' ), array( 'status' => 403 ) );
	}

	/**
	 * The answer for a member who does not exist.
	 *
	 * @return WP_Error
	 */
	private function no_member(): WP_Error {
		return new WP_Error( 'buddynext_no_member', __( 'Member not found.', 'buddynext' ), array( 'status' => 404 ) );
	}
}
