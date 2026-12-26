<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * REST API router.
 *
 * Registers the buddynext/v1 namespace and delegates route registration
 * to each controller.
 *
 * @package BuddyNext\REST
 */

declare( strict_types=1 );

namespace BuddyNext\REST;

use BuddyNext\Admin\SlugCheckController;
use BuddyNext\Realtime\RealtimeController;
use BuddyNext\Outbound\AccessWebhookController;
use BuddyNext\Auth\AuthController;
use BuddyNext\Auth\TwoFactorController;
use BuddyNext\App\AppConfigController;
use BuddyNext\Onboarding\InviteController;
use BuddyNext\Onboarding\OnboardingController;
use BuddyNext\SocialGraph\BlockController;
use BuddyNext\Feed\BookmarkController;
use BuddyNext\Feed\ComposerDraftController;
use BuddyNext\SocialGraph\ConnectionController;
use BuddyNext\Feed\FeedController;
use BuddyNext\SocialGraph\FollowController;
use BuddyNext\Nav\ShellNavController;
use BuddyNext\Feed\PollController;
use BuddyNext\Feed\PostController;
use BuddyNext\Profile\MemberDirectoryController;
use BuddyNext\Profile\ProfileController;
use BuddyNext\Search\SearchController;
use BuddyNext\Feed\ShareController;
use BuddyNext\Comments\CommentController;
use BuddyNext\Hashtags\HashtagController;
use BuddyNext\MemberTypes\MemberTypeController;
use BuddyNext\Moderation\ModerationController;
use BuddyNext\CommunityAdmin\RoleController;
use BuddyNext\Notifications\NotificationController;
use BuddyNext\Outbound\OutboundWebhookController;
use BuddyNext\Reactions\ReactionController;
use BuddyNext\Spaces\SpaceCategoryController;
use BuddyNext\Spaces\SpaceController;

/**
 * Hooks REST controllers into rest_api_init.
 */
class Router {

	/**
	 * Attach the registration callback to rest_api_init.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'rest_allowed_cors_headers', array( $this, 'allow_request_headers' ) );
		add_filter( 'rest_exposed_cors_headers', array( $this, 'expose_response_headers' ) );
		ConditionalGet::register();
	}

	/**
	 * Allow the request headers a web client sends cross-origin.
	 *
	 * Idempotency-Key: a web client replaying its offline outbox sends it on
	 * create routes. If-None-Match: a web client revalidates a cached read
	 * (ConditionalGet). Without them in Access-Control-Allow-Headers the browser
	 * refuses the preflight. Native apps do not preflight and are not affected.
	 *
	 * @param mixed $headers Allowed request headers.
	 * @return array<int, string>
	 */
	public function allow_request_headers( $headers ): array {
		return self::add_headers( $headers, array( Idempotency::HEADER, 'If-None-Match' ) );
	}

	/**
	 * Expose ETag, X-BN-Next-Cursor and Retry-After to a cross-origin web client.
	 *
	 * ETag is sent back as If-None-Match. X-BN-Next-Cursor is the only cursor a
	 * cursor-paged list returns (body stays a bare array), so without it a browser
	 * app never sees past page one. Retry-After tells a throttled client (429)
	 * how long to wait.
	 *
	 * @param mixed $headers Exposed response headers.
	 * @return array<int, string>
	 */
	public function expose_response_headers( $headers ): array {
		return self::add_headers( $headers, array( 'ETag', 'X-BN-Next-Cursor', 'Retry-After' ) );
	}

	/**
	 * Append each header once; another plugin may already add it, and names are case-insensitive.
	 *
	 * @param mixed              $headers Current list.
	 * @param array<int, string> $add     Headers to add.
	 * @return array<int, string>
	 */
	private static function add_headers( $headers, array $add ): array {
		$headers = is_array( $headers ) ? array_values( $headers ) : array();
		$present = array_map( 'strtolower', $headers );
		foreach ( $add as $name ) {
			if ( ! in_array( strtolower( $name ), $present, true ) ) {
				$headers[] = $name;
				$present[] = strtolower( $name );
			}
		}
		return $headers;
	}

	/**
	 * Register all buddynext/v1 routes.
	 *
	 * Called by rest_api_init.
	 */
	public function register_routes(): void {
		/**
		 * Fires before BuddyNext registers its REST routes.
		 *
		 * Lets extensions register their own routes under the buddynext/v1
		 * namespace, or wrap core controllers, in the same rest_api_init pass.
		 */
		do_action( 'buddynext_rest_init' );

		( new AccessWebhookController() )->register_routes();
		( new RoleController() )->register_routes();
		( new \BuddyNext\CommunityAdmin\OverviewController() )->register_routes();
		( new \BuddyNext\Profile\PortfolioController() )->register_routes();
		( new \BuddyNext\Spaces\SpaceLinksController() )->register_routes();
		( new AuthController() )->register_routes();
		( new TwoFactorController() )->register_routes();
		( new InviteController() )->register_routes();
		( new OnboardingController() )->register_routes();
		( new FollowController() )->register_routes();
		( new ShellNavController() )->register_routes();
		( new AppConfigController() )->register_routes();
		( new ConnectionController() )->register_routes();
		( new BlockController() )->register_routes();
		( new PostController() )->register_routes();
		( new FeedController() )->register_routes();
		( new PollController() )->register_routes();
		( new BookmarkController() )->register_routes();
		( new ComposerDraftController() )->register_routes();
		( new ShareController() )->register_routes();
		( new ProfileController() )->register_routes();
		( new MemberDirectoryController() )->register_routes();
		( new SearchController() )->register_routes();
		( new SpaceCategoryController() )->register_routes();
		( new SpaceController() )->register_routes();
		( new NotificationController() )->register_routes();
		( new ReactionController() )->register_routes();
		( new CommentController() )->register_routes();
		( new HashtagController() )->register_routes();
		( new ModerationController() )->register_routes();
		( new MemberTypeController( buddynext_service( 'member_types' ) ) )->register_routes();
		if ( buddynext_service( 'features' )->is_enabled( 'webhooks' ) ) {
			( new OutboundWebhookController( buddynext_service( 'webhooks' ) ) )->register_routes();
		}
		( new SlugCheckController() )->register_routes();
		( new \BuddyNext\Admin\Settings\SettingsController() )->register_routes();
		( new \BuddyNext\Admin\AdminActionsController() )->register_routes();
		( new \BuddyNext\Onboarding\SetupController() )->register_routes();
		( new \BuddyNext\Demo\DemoController() )->register_routes();
		( new RealtimeController() )->register_routes();
		( new \BuddyNext\Media\MediaController() )->register_routes();
		( new \BuddyNext\Integrations\CompanionController() )->register_routes();

		/**
		 * Fires after all BuddyNext core REST routes are registered.
		 *
		 * Use for routes that must register after core (e.g. to override or
		 * decorate a core endpoint).
		 */
		do_action( 'buddynext_rest_routes_registered' );
	}
}
