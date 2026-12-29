<?php
/**
 * Gamification "Kudos" profile tab.
 *
 * Peer recognition, in the BuddyNext shell (no trip to /gamification/):
 *
 *  - The kudos a member has received (KudosEngine::get_received).
 *  - A "give kudos" form when viewing someone else's profile — posts to the giver's
 *    session via admin-post (web) with a matching REST route for the app.
 *
 * wb-gamification owns the kudos engine (rate limits, point awards, moderation);
 * BuddyNext only renders the surface and forwards the send.
 *
 * @package BuddyNext\Profile
 */

declare( strict_types=1 );

namespace BuddyNext\Profile;

/**
 * Renders the Kudos profile tab + handles the give action.
 */
class GamificationKudos {

	private const TAB_SLUG = 'kudos';
	private const NONCE    = 'bn_give_kudos';

	/**
	 * Wire the tab, the web give-handler, and the REST route (gamification only).
	 *
	 * @return void
	 */
	public function register(): void {
		if ( ! function_exists( 'wb_gam_send_kudos' ) ) {
			return;
		}
		add_action( 'buddynext_register_nav', array( $this, 'register_nav' ) );
		add_action( 'admin_post_bn_give_kudos', array( $this, 'handle_give_kudos' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
		// WB Gamification's own routes and forms send kudos too. Its before-kudos filter is the one door they all pass
		// through, so the same refusal holds there (a suspended or blocked member cannot reach another member).
		add_filter( 'wb_gam_before_kudos', array( self::class, 'gate_partner_send' ), 10, 3 );
	}

	/**
	 * Why a member may not send kudos to another member right now, or null when they may.
	 *
	 * One rule for every way kudos is sent: a suspended member is locked out of reaching other members, a
	 * suspended member receives none, and nobody sends kudos across a block, in either direction. A block answers like any other invalid receiver, so
	 * it does not tell the sender that they were blocked.
	 *
	 * @since 1.3.0
	 *
	 * @param int $giver    Member sending.
	 * @param int $receiver Member receiving.
	 * @return \WP_Error|null
	 */
	public static function refusal( int $giver, int $receiver ): ?\WP_Error {
		if ( $giver <= 0 || $receiver <= 0 ) {
			return null;
		}

		$moderation = buddynext_service( 'moderation' );
		if ( $moderation instanceof \BuddyNext\Moderation\ModerationService && $moderation->is_suspended( $giver ) ) {
			return \BuddyNext\Moderation\ModerationService::suspension_error( __( 'Your account is suspended and cannot send kudos.', 'buddynext' ) );
		}

		// A suspended member earns nothing while suspended, and kudos pays its receiver through a path that
		// skips WB Gamification's earning gate, so the kudos is refused here. It answers like a block, so the
		// sender is not told about another member's suspension. A member who does not exist or is waiting for deletion
		// gets the same answer, so it does not reveal the wait.
		$blocks = buddynext_service( 'blocks' );
		if ( false === get_userdata( $receiver ) || ( $receiver !== $giver && AccountDeletionService::is_paused( $receiver ) )
			|| ( $moderation instanceof \BuddyNext\Moderation\ModerationService && $moderation->is_suspended( $receiver ) )
			|| ( $blocks instanceof \BuddyNext\SocialGraph\BlockService && $blocks->is_blocking_either( $giver, $receiver ) ) ) {
			return new \WP_Error( 'invalid_receiver', __( 'You cannot send kudos to that member.', 'buddynext' ), array( 'status' => 400 ) );
		}

		return null;
	}

	/**
	 * Apply refusal() to kudos sent through WB Gamification's own routes.
	 *
	 * @since 1.3.0
	 *
	 * @param true|\WP_Error $gate     Answer so far.
	 * @param int            $giver    Member sending.
	 * @param int            $receiver Member receiving.
	 * @return true|\WP_Error
	 */
	public static function gate_partner_send( $gate, $giver = 0, $receiver = 0 ) {
		if ( is_wp_error( $gate ) ) {
			return $gate;
		}

		return self::refusal( (int) $giver, (int) $receiver ) ?? $gate;
	}

	/**
	 * Whether Kudos is switched on in WB Gamification (Settings > Modules).
	 *
	 * The engine owns the switch; BuddyNext only follows it, so a site that turns
	 * Kudos off loses the tab and the give paths everywhere (card 10344054799).
	 * Engines without ModuleToggles have no switch, so Kudos is on.
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		return ! function_exists( 'wb_gam_is_module_enabled' ) || wb_gam_is_module_enabled( 'kudos' );
	}

	/**
	 * Register the Kudos tab (shown on every member profile).
	 *
	 * @param \BuddyNext\Nav\NavRegistry $registry Shared nav registry.
	 * @return void
	 */
	public function register_nav( \BuddyNext\Nav\NavRegistry $registry ): void {
		$registry->register(
			array(
				'id'        => self::TAB_SLUG,
				'surface'   => 'profile',
				'layer'     => 'primary',
				'parent'    => GamificationAchievements::PARENT_SLUG,
				'label'     => __( 'Kudos', 'buddynext' ),
				'icon'      => 'heart',
				'priority'  => 30,
				'condition' => static fn( \BuddyNext\Nav\NavContext $c ): bool =>
					buddynext_integration_enabled( 'gamification', 'nav' ) && $c->subject_id > 0 && self::enabled(),
				'url'       => static fn( \BuddyNext\Nav\NavContext $c ): string =>
					trailingslashit( \BuddyNext\Core\PageRouter::profile_url( $c->subject_id ) ) . self::TAB_SLUG . '/',
				'count'     => static fn( \BuddyNext\Nav\NavContext $c ): int =>
					function_exists( 'wb_gam_get_kudos_received_count' )
						? (int) wb_gam_get_kudos_received_count( $c->subject_id )
						: 0,
				'render'    => function ( \BuddyNext\Nav\NavContext $c ): void {
					$this->render_panel( $c->subject_id );
				},
			)
		);
	}

	/**
	 * Render the Kudos panel: give form (for other members) + received feed.
	 *
	 * @param int $member_id Profile being viewed.
	 * @return void
	 */
	public function render_panel( int $member_id ): void {
		if ( $member_id <= 0 ) {
			return;
		}

		$viewer   = get_current_user_id();
		$is_self  = $viewer > 0 && $viewer === $member_id;
		$can_give = $viewer > 0 && ! $is_self;
		// wb-gamification 1.6.5+ never refuses appreciation; the one refusal left is
		// its spam ceiling. When that applies the form cannot succeed, so it is not
		// offered at all - no dead form, no notice (card 10343809008).
		if ( $can_give && function_exists( 'wb_gam_can_send_kudos' ) && ! wb_gam_can_send_kudos( $viewer ) ) {
			$can_give = false;
		}

		// A suspended member cannot reach other members, so the form is not offered (the suspension banner says why).
		if ( $can_give && null !== self::refusal( $viewer, $member_id ) ) {
			$can_give = false;
		}

		echo '<div class="bn-gam-kudos">';

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only display of a redirect result flag.
		$err = isset( $_GET['kudos_err'] ) ? sanitize_text_field( wp_unslash( $_GET['kudos_err'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( '' !== $err ) {
			echo '<div class="bn-notice bn-notice--error">' . esc_html( $this->error_message( $err ) ) . '</div>';
		}

		if ( $can_give ) {
			// Like a Like button: once given, show the state, not the form again.
			// A repeat inside the engine's window is delivered but earns no points,
			// so the form returns only once that window has passed.
			$given = $this->recent_kudos_time( $viewer, $member_id );
			if ( 0 !== $given ) {
				$this->render_given_state( $member_id, $given );
			} else {
				$this->render_give_form( $member_id );
			}
		}

		$this->render_received( $member_id, $is_self );

		echo '</div>';
	}

	/**
	 * When the viewer last gave this member kudos, inside the engine's repeat window.
	 *
	 * Uses the engine's own window filter so the tab and the points rule agree.
	 *
	 * @param int $viewer    Giver.
	 * @param int $member_id Receiver.
	 * @return int Timestamp; -1 when recent but not in the latest received rows; 0 when none.
	 */
	private function recent_kudos_time( int $viewer, int $member_id ): int {
		if ( ! function_exists( 'wb_gam_has_recent_kudos' ) ) {
			return 0;
		}
		$window = (int) apply_filters( 'wb_gam_kudos_per_receiver_cooldown_seconds', HOUR_IN_SECONDS, $viewer, $member_id );
		if ( $window <= 0 || ! wb_gam_has_recent_kudos( $viewer, $member_id, $window ) ) {
			return 0;
		}
		$rows = function_exists( 'wb_gam_get_kudos_received' ) ? (array) wb_gam_get_kudos_received( $member_id, 20 ) : array();
		foreach ( $rows as $row ) {
			if ( (int) ( $row['giver_id'] ?? 0 ) === $viewer && ! empty( $row['created_at'] ) ) {
				return max( 1, \BuddyNext\Core\Dates::utc_timestamp( (string) $row['created_at'] ) );
			}
		}
		return -1;
	}

	/**
	 * "You gave {name} kudos · 5 mins ago", shown in place of the form.
	 *
	 * @param int $member_id Receiver.
	 * @param int $when      Timestamp, or -1 when only known to be recent.
	 * @return void
	 */
	private function render_given_state( int $member_id, int $when ): void {
		$name = (string) get_the_author_meta( 'display_name', $member_id );

		echo '<div class="bn-card bn-gam-kudos__given" role="status">';
		if ( function_exists( 'buddynext_icon' ) ) {
			buddynext_icon( 'heart' );
		}
		echo '<span>' . esc_html(
			sprintf(
				/* translators: %s: member display name. */
				__( 'You gave %s kudos', 'buddynext' ),
				$name
			)
		);
		echo ' <span class="bn-gam-kudos__time">' . esc_html(
			$when > 0
				? sprintf(
					/* translators: %s: human-readable time difference. */
					__( '· %s ago', 'buddynext' ),
					human_time_diff( $when )
				)
				: __( '· recently', 'buddynext' )
		) . '</span></span>';
		echo '</div>';
	}

	/**
	 * The "give kudos to this member" form (web → admin-post).
	 *
	 * @param int $member_id Receiver.
	 * @return void
	 */
	private function render_give_form( int $member_id ): void {
		$name = (string) get_the_author_meta( 'display_name', $member_id );

		echo '<form class="bn-card bn-gam-kudos__form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="bn_give_kudos" />';
		echo '<input type="hidden" name="receiver_id" value="' . esc_attr( (string) $member_id ) . '" />';
		wp_nonce_field( self::NONCE );

		echo '<label class="bn-gam-kudos__form-label" for="bn-kudos-msg">' . esc_html(
			sprintf(
				/* translators: %s: member display name. */
				__( 'Give kudos to %s', 'buddynext' ),
				$name
			)
		) . '</label>';
		echo '<textarea id="bn-kudos-msg" name="message" class="bn-input" rows="2" maxlength="255" placeholder="' . esc_attr__( 'Say something nice (optional)', 'buddynext' ) . '"></textarea>';
		echo '<button type="submit" class="bn-btn" data-variant="primary">' . esc_html__( 'Send kudos', 'buddynext' ) . '</button>';
		echo '</form>';
	}

	/**
	 * The received-kudos feed.
	 *
	 * @param int  $member_id Receiver.
	 * @param bool $is_self   Whether the viewer is the profile owner.
	 * @return void
	 */
	private function render_received( int $member_id, bool $is_self ): void {
		$rows = function_exists( 'wb_gam_get_kudos_received' )
			? wb_gam_get_kudos_received( $member_id, 20 )
			: array();

		echo '<div class="bn-card bn-gam-points__panel">';
		echo '<div class="bn-widget-title">';
		if ( function_exists( 'buddynext_icon' ) ) {
			buddynext_icon( 'heart' );
		}
		echo ' ' . esc_html__( 'Kudos received', 'buddynext' );
		echo '</div>';

		if ( empty( $rows ) ) {
			echo '<p class="bn-achievements__empty">' . esc_html(
				$is_self
					? __( 'No kudos yet: keep helping others and it will come.', 'buddynext' )
					: __( 'No kudos yet: be the first to recognise them.', 'buddynext' )
			) . '</p>';
			echo '</div>';
			return;
		}

		// Kudos from a member hidden from the viewer (PrivacyService read rule) is not shown, one batch.
		$hidden = array_flip( buddynext_service( 'privacy' )->hidden_member_ids( get_current_user_id(), array_map( 'intval', array_column( $rows, 'giver_id' ) ) ) );
		echo '<ul class="bn-gam-kudos__feed" role="list">';
		foreach ( $rows as $row ) {
			$giver_id = (int) ( $row['giver_id'] ?? 0 );
			if ( isset( $hidden[ $giver_id ] ) ) {
				continue;
			}
			$giver_name = (string) ( $row['giver_name'] ?? __( 'Someone', 'buddynext' ) );
			$message    = isset( $row['message'] ) ? (string) $row['message'] : '';
			$when       = ! empty( $row['created_at'] ) ? \BuddyNext\Core\Dates::utc_timestamp( (string) $row['created_at'] ) : 0;

			echo '<li class="bn-gam-kudos__item">';
			echo '<img class="bn-gam-kudos__avatar" src="' . esc_url( get_avatar_url( $giver_id, array( 'size' => 72 ) ) ) . '" alt="" loading="lazy" width="36" height="36" />';
			echo '<div class="bn-gam-kudos__body">';
			echo '<span class="bn-gam-kudos__from">' . esc_html(
				sprintf(
					/* translators: %s: giver display name. */
					__( '%s gave kudos', 'buddynext' ),
					$giver_name
				)
			);
			if ( $when > 0 ) {
				echo ' <span class="bn-gam-kudos__time">' . esc_html(
					sprintf(
						/* translators: %s: human-readable time difference. */
						__( '· %s ago', 'buddynext' ),
						human_time_diff( $when )
					)
				) . '</span>';
			}
			echo '</span>';
			if ( '' !== $message ) {
				echo '<span class="bn-gam-kudos__msg">' . esc_html( $message ) . '</span>';
			}
			echo '</div>';
			echo '</li>';
		}
		echo '</ul>';
		echo '</div>';
	}

	/**
	 * Handle the web give-kudos form: send, then redirect back to the Kudos tab.
	 *
	 * @return void
	 */
	public function handle_give_kudos(): void {
		check_admin_referer( self::NONCE );

		$receiver = isset( $_POST['receiver_id'] ) ? absint( wp_unslash( $_POST['receiver_id'] ) ) : 0;
		$message  = isset( $_POST['message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['message'] ) ) : '';
		$giver    = get_current_user_id();

		$tab_url = $receiver > 0
			? trailingslashit( \BuddyNext\Core\PageRouter::profile_url( $receiver ) ) . self::TAB_SLUG . '/'
			: home_url( '/' );

		$result = $this->give( $giver, $receiver, $message );
		if ( is_wp_error( $result ) ) {
			wp_safe_redirect( add_query_arg( 'kudos_err', rawurlencode( $result->get_error_code() ), $tab_url ) );
			exit;
		}

		// The tab now shows "You gave X kudos" in place of the form.
		wp_safe_redirect( $tab_url );
		exit;
	}

	/**
	 * Register the REST give route (app coverage).
	 *
	 * @return void
	 */
	public function register_rest_routes(): void {
		register_rest_route(
			'buddynext/v1',
			'/kudos',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'rest_give_kudos' ),
				'permission_callback' => static fn(): bool => is_user_logged_in(),
				'args'                => array(
					'receiver_id' => array(
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					'message'     => array(
						'required'          => false,
						'sanitize_callback' => 'sanitize_textarea_field',
					),
				),
			)
		);
	}

	/**
	 * REST: give kudos to a member.
	 *
	 * @param \WP_REST_Request $request Request (receiver_id, message).
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function rest_give_kudos( \WP_REST_Request $request ) {
		$result = $this->give(
			get_current_user_id(),
			absint( $request['receiver_id'] ),
			(string) ( $request['message'] ?? '' )
		);
		if ( is_wp_error( $result ) ) {
			$codes = array(
				'invalid_receiver' => 400,
				'kudos_off'        => 403,
			);
			$data  = $result->get_error_data();
			if ( ! is_array( $data ) || empty( $data['status'] ) ) {
				$result->add_data( array( 'status' => $codes[ $result->get_error_code() ] ?? 429 ) );
			}
			return $result;
		}
		return new \WP_REST_Response( array( 'sent' => true ), 201 );
	}

	/**
	 * Shared send guard used by both the web and REST paths.
	 *
	 * @param int    $giver    Giver user ID.
	 * @param int    $receiver Receiver user ID.
	 * @param string $message  Optional message.
	 * @return true|\WP_Error
	 */
	private function give( int $giver, int $receiver, string $message ) {
		// Checked here as well as in register(): a site on WB Gamification older than
		// 1.6.5 has no wb_gam_send_kudos(), and no future caller of give() may fatal on it.
		if ( ! self::enabled() || ! function_exists( 'wb_gam_send_kudos' ) ) {
			return new \WP_Error( 'kudos_off', __( 'Kudos is turned off on this community.', 'buddynext' ) );
		}
		if ( $giver <= 0 || $receiver <= 0 || $giver === $receiver || ! get_userdata( $receiver ) ) {
			return new \WP_Error( 'invalid_receiver', __( 'You cannot send kudos to that member.', 'buddynext' ) );
		}

		$refused = self::refusal( $giver, $receiver );
		if ( null !== $refused ) {
			return $refused;
		}

		$result = wb_gam_send_kudos( $giver, $receiver, $message );
		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Human message for a give-kudos error code.
	 *
	 * @param string $code Error code.
	 * @return string
	 */
	private function error_message( string $code ): string {
		switch ( $code ) {
			case 'invalid_receiver':
			case 'wb_gam_kudos_self':
			case 'wb_gam_kudos_invalid_user':
				return __( 'You cannot send kudos to that member.', 'buddynext' );
			case 'forbidden':
				return __( 'Your account is suspended and cannot send kudos.', 'buddynext' );
			case 'kudos_off':
			case 'wb_gam_module_disabled':
				return __( 'Kudos is turned off on this community.', 'buddynext' );
			case 'wb_gam_kudos_daily_ceiling':
				return __( 'You have given a lot of kudos today. Try again tomorrow.', 'buddynext' );
			case 'wb_gam_kudos_busy':
				return __( 'Kudos is busy right now. Please try again in a moment.', 'buddynext' );
			default:
				return __( 'Could not send kudos right now. Try again.', 'buddynext' );
		}
	}
}
