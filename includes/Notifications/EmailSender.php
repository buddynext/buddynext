<?php // phpcs:disable WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- PSR-4 naming used throughout this plugin.
/**
 * Email sender for BuddyNext notifications.
 *
 * Sends transactional notification emails respecting per-user preferences.
 * Handles immediate dispatch, queuing for digest frequencies, and generates
 * HMAC-signed unsubscribe URLs.
 *
 * @package BuddyNext\Notifications
 */

declare( strict_types=1 );

namespace BuddyNext\Notifications;

/**
 * Sends notification emails and manages unsubscribe links.
 */
class EmailSender {

	/**
	 * Template rows already fetched during this send run, keyed by type.
	 *
	 * @var array<string, object|null>
	 */
	private array $template_memo = array();

	/**
	 * Notification preference service.
	 *
	 * @var NotificationPrefService
	 */
	private NotificationPrefService $pref_service;

	/**
	 * Notification pref catalogue (authoritative can_email gate).
	 *
	 * @var NotificationPrefCatalogue
	 */
	private NotificationPrefCatalogue $catalogue;

	/**
	 * Transactional account-email types.
	 *
	 * These are not member notification preferences: they bypass the catalogue
	 * gate, the master email channel toggle, and per-type frequency prefs, and
	 * they send immediately (no Action Scheduler defer) because the member is
	 * typically waiting on them. Their template row still governs content and
	 * enabled=0 still suppresses the send. email_change_confirm is deliberately
	 * absent — it targets the CANDIDATE address and dispatches directly through
	 * send_with_identity() in VerificationListener.
	 *
	 * @var string[]
	 */
	private const TRANSACTIONAL_TYPES = array( 'email_verify', 'welcome' );

	/**
	 * The transactional set, extended by whatever else must not be opt-out-able.
	 *
	 * The constant above is the core set and stays private; this is the door for
	 * types Pro owns. Pro's upcoming-renewal notice is the case that opened it:
	 * EU and California auto-renewal rules require advance notice before a card is
	 * charged for a new term, so making that notice a member preference makes
	 * compliance something the member can revoke.
	 *
	 * Do NOT reach for this to make ordinary notifications unavoidable. Everything
	 * here bypasses the member's own choices, which is defensible only when the
	 * message is a legal or account-integrity obligation rather than a message the
	 * site wants to send.
	 *
	 * @since 1.1.5
	 *
	 * @return string[]
	 */
	private function transactional_types(): array {
		/**
		 * Filter the notification types that bypass member email preferences.
		 *
		 * @since 1.1.5
		 *
		 * @param string[] $types Transactional notification type keys.
		 */
		$types = (array) apply_filters( 'buddynext_transactional_notification_types', self::TRANSACTIONAL_TYPES );

		return array_values( array_unique( array_filter( array_map( 'strval', $types ) ) ) );
	}

	/**
	 * Composed-email types: owner-authored campaign/drip mail whose subject and
	 * body ARE the message (no template row, no per-type preference). These are
	 * exempt from the can_email pref gate — but the exemption is keyed on this
	 * explicit allowlist, NEVER on mere presence of inline content, so a
	 * partner mirror (suite.*, jt.*) that happens to carry a subject/body can
	 * never bypass the partner-email gate.
	 *
	 * @var string[]
	 */
	private const COMPOSED_EMAIL_TYPES = array( 'bn.broadcast', 'bn.drip_step' );

	/**
	 * Moderation notices to a member about their own account (a strike, a suspension, an appeal's outcome). They
	 * carry no unsubscribe link: a footer offering to stop a suspension notice reads as a joke, and the member's
	 * notification settings still decide whether the mail is sent.
	 *
	 * @var string[]
	 */
	private const MODERATION_NOTICE_TYPES = array( 'bn.strike_issued', 'bn.strike_warning', 'bn.user_warned', 'bn.member_suspended', 'bn.user_unsuspended', 'bn.appeal_resolved' );

	/**
	 * Constructor.
	 *
	 * @param NotificationPrefService   $pref_service Notification preference service.
	 * @param NotificationPrefCatalogue $catalogue    Pref catalogue (can_email gate).
	 */
	public function __construct( NotificationPrefService $pref_service, NotificationPrefCatalogue $catalogue ) {
		$this->pref_service = $pref_service;
		$this->catalogue    = $catalogue;
	}

	/**
	 * Whether digest emails are switched on site-wide.
	 *
	 * THE single source of truth for the Settings → Notifications → "Digest
	 * frequency" master switch (option `buddynext_digest_frequency`). 'never'
	 * means the owner has turned every digest run off: the daily/weekly digest
	 * crons early-return, so a member's per-type "Daily"/"Weekly" choice cannot
	 * deliver anything. The notification-preferences UI reads this to stop
	 * offering those chips (and to explain why an already-stored Daily/Weekly
	 * value is dormant) instead of silently accepting a dead choice.
	 *
	 * Consumed by CronService::digests_disabled() and templates/settings/notifications.php.
	 *
	 * @return bool True when digests may be sent, false when the owner disabled them.
	 */
	public static function digests_enabled(): bool {
		return 'never' !== (string) get_option( 'buddynext_digest_frequency', 'weekly' );
	}

	/**
	 * Send an email for a notification type to a user, respecting preferences.
	 *
	 * Checks the user's email_freq preference before dispatching:
	 * - 'off'             → no action
	 * - 'daily'|'weekly'  → no immediate send; the digest cron builds + sends from the
	 *                       recorded notifications. Fires buddynext_queue_email_digest
	 *                       as an addon extension point only (core keeps no queue).
	 *                       When the owner has disabled digests (digests_enabled()
	 *                       is false) NOTHING is delivered for these frequencies —
	 *                       the prefs UI surfaces that state rather than letting the
	 *                       member pick an option that quietly sends nothing.
	 * - 'immediate'       → fetches template, renders, and sends
	 *
	 * @param int    $user_id           Recipient user ID.
	 * @param string $notification_type Notification type key.
	 * @param array  $data              Notification data payload.
	 * @param bool   $defer             When true (default) an immediate email is
	 *                                  enqueued via Action Scheduler so it never
	 *                                  blocks the originating request. Pass false
	 *                                  from a context that is ALREADY an async AS
	 *                                  worker (e.g. the batched space-post email
	 *                                  stage) so the send happens inline instead of
	 *                                  spawning one sub-action per recipient.
	 * @return void
	 */
	public function send( int $user_id, string $notification_type, array $data, bool $defer = true ): void {
		if ( $user_id <= 0 || '' === $notification_type ) {
			return;
		}

		// Transactional account emails: skip the notification-preference
		// machinery entirely and send inline — see TRANSACTIONAL_TYPES.
		if ( in_array( $notification_type, self::transactional_types(), true ) ) {
			$this->send_now( $user_id, $notification_type, $data );
			return;
		}

		// Authoritative gate: can_email (mirrored partner notifications are collected
		// only; the partner plugin owns its emails), the master email channel and the
		// per-type frequency.
		if ( ! $this->pref_service->email_wanted( $user_id, $notification_type ) ) {
			return;
		}

		$email_freq = $this->pref_service->get_pref( $user_id, $notification_type )['email_freq'] ?? 'immediate';

		if ( 'daily' === $email_freq || 'weekly' === $email_freq ) {
			// No immediate email: the notification is already persisted in
			// bn_notifications, and the daily/weekly cron (CronService::handle_*_digest)
			// builds + sends the batched digest from there + bn_notification_prefs,
			// logging to bn_email_log. Core keeps NO per-user queue — a dead,
			// never-read buddynext_digest_queue_* usermeta accumulator was removed.
			//
			// When the owner has set Digest frequency = "Disabled" the crons
			// early-return, so this branch delivers nothing at all. We do NOT
			// silently promote it to an immediate send: the owner switched digest
			// mail off and the member asked for batched mail, so sending one email
			// per event would defy both. The prefs UI instead stops offering
			// Daily/Weekly and flags any stored Daily/Weekly type as dormant, so
			// the member can see the state and choose Immediate or Off.
			/**
			 * Extension point: a notification was routed to digest delivery. Core needs
			 * no queue (the digest cron reads bn_notifications); an addon may hook this
			 * to drive its own digest pipeline.
			 *
			 * @param int    $user_id           Recipient user ID.
			 * @param string $notification_type Notification type key.
			 * @param array  $data              Notification data payload (includes email_freq key).
			 */
			do_action( 'buddynext_queue_email_digest', $user_id, $notification_type, array_merge( $data, array( 'email_freq' => $email_freq ) ) );
			return;
		}

		// A message email is for somebody who is away: one per unread chat, and only when it is still unread after a
		// while (EmailDispatchListener::on_send_notification_email()).
		if ( 'bn.new_message' === $notification_type && $defer && function_exists( 'as_schedule_single_action' ) ) {
			if ( empty( $data['grouped'] ) ) {
				as_schedule_single_action(
					time() + 15 * MINUTE_IN_SECONDS,
					'buddynext_send_notification_email',
					array(
						'user_id'           => $user_id,
						'notification_type' => $notification_type,
						'data'              => $data,
					),
					'buddynext'
				);
			}
			return;
		}

		// Immediate send — dispatch asynchronously via Action Scheduler when
		// available so it does not block the current request. Skipped when the
		// caller is already an AS worker ($defer = false): it sends inline below
		// rather than spawning one sub-action per recipient.
		if ( $defer && function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action(
				'buddynext_send_notification_email',
				array(
					'user_id'           => $user_id,
					'notification_type' => $notification_type,
					'data'              => $data,
				),
				'buddynext'
			);
			return;
		}

		// Fallback: send synchronously when Action Scheduler is not loaded.
		$this->send_now( $user_id, $notification_type, $data );
	}

	/**
	 * Perform the actual template render and wp_mail() dispatch.
	 *
	 * Called directly by the Action Scheduler callback or as a synchronous
	 * fallback when Action Scheduler is not available.
	 *
	 * @param int    $user_id           Recipient user ID.
	 * @param string $notification_type Notification type key.
	 * @param array  $data              Notification data payload.
	 * @param bool   $is_retry          True when this is the single scheduled retry, so it does not schedule another.
	 * @return bool True when the email was handed off to wp_mail(), false otherwise.
	 */
	public function send_now( int $user_id, string $notification_type, array $data, bool $is_retry = false ): bool {
		// Render in the recipient's language: their own profile locale when set, else the
		// site's. Every __() below (the unsubscribe line, the brand wrapper) and every
		// unedited template field (EmailDefaults::localise) then reads in that language.
		return self::in_recipient_locale( $user_id, fn() => $this->send_in_locale( $user_id, $notification_type, $data, $is_retry ) );
	}

	/**
	 * Build (and send) an email in the recipient's language.
	 *
	 * The one seam every BuddyNext email goes through: a member's own profile locale
	 * when they have one, else the site's, never the language of whoever triggered the
	 * send (an admin approving, a member inviting). Every __() inside $build and every
	 * unedited template field passed through EmailDefaults::localise() then reads in
	 * that language.
	 *
	 * @param int|string $recipient Member id, or an email address (a member's address uses
	 *                              their locale; anyone else, such as an invitee, gets the site's).
	 * @param callable   $build     Builds and sends the email; its return value is passed back.
	 * @return mixed
	 */
	public static function in_recipient_locale( int|string $recipient, callable $build ): mixed {
		if ( is_string( $recipient ) ) {
			$user      = '' !== $recipient ? get_user_by( 'email', $recipient ) : false;
			$recipient = $user ? (int) $user->ID : 0;
		}
		$switched = $recipient > 0 ? switch_to_user_locale( $recipient ) : switch_to_locale( get_locale() );
		try {
			return $build();
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	/**
	 * Body of send_now(), run inside the recipient's locale.
	 *
	 * @param int                  $user_id           Recipient user ID.
	 * @param string               $notification_type Notification type slug.
	 * @param array<string, mixed> $data              Notification data.
	 * @param bool                 $is_retry          Whether this is the single retry.
	 * @return bool
	 */
	private function send_in_locale( int $user_id, string $notification_type, array $data, bool $is_retry ): bool {
		// The email was queued while its actor existed. If that member has since
		// been deleted (account erased, demo cleanup) the subject would render
		// with no name, so there is nothing left to tell the recipient about.
		$actor_id = isset( $data['sender_id'] ) ? (int) $data['sender_id'] : 0;
		if ( $actor_id > 0 && false === get_userdata( $actor_id ) ) {
			return false;
		}

		// Nothing to or about an account paused for deletion, except messages: those are WPMediaVerse's.
		if ( ! NotificationService::is_message_type( $notification_type )
			&& ( \BuddyNext\Profile\AccountDeletionService::is_paused( $user_id ) || ( $actor_id > 0 && \BuddyNext\Profile\AccountDeletionService::is_paused( $actor_id ) ) ) ) {
			return false;
		}

		// Composed-email path: campaign and drip-step senders author the subject
		// and body per message and pass them in $data. These are first-class
		// emails — the authored content IS the email — so they do not require a
		// seeded bn_email_templates row. Event emails (e.g. bn.new_follower)
		// continue to render from their template row as before. Computed up front
		// because the can_email gate below must know whether this is composed mail.
		$inline_subject = isset( $data['subject'] ) ? (string) $data['subject'] : '';
		$inline_body    = isset( $data['body_html'] ) ? (string) $data['body_html'] : '';
		$has_inline     = '' !== $inline_subject && '' !== $inline_body;

		// A composed campaign/drip email is exempt from the per-type can_email
		// pref gate — the owner explicitly authored and sent it. Keyed on the
		// COMPOSED_EMAIL_TYPES allowlist AND inline content, never on inline
		// presence alone, so a partner mirror can never slip past the gate.
		$composed_exempt = $has_inline && in_array( $notification_type, self::COMPOSED_EMAIL_TYPES, true );

		// Defense-in-depth: honour the can_email gate here too (in case this is
		// ever invoked outside the send() path). Transactional emails and
		// composed campaign/drip emails are exempt — they are not
		// catalogue-governed preferences. The FILTERED set, the same one send()
		// routes here by: a type Pro declares transactional (the renewal notice,
		// the refund receipt) is can_email=false on purpose, and checking the bare
		// constant dropped every one of them right after send() let them through.
		if ( '' !== $notification_type
			&& ! in_array( $notification_type, $this->transactional_types(), true )
			&& ! $composed_exempt
			&& ! $this->catalogue->can_email( $notification_type )
		) {
			return false;
		}

		$template = $this->get_template( $notification_type );
		if ( null !== $template && ! $has_inline ) {
			$template = EmailDefaults::localise( $notification_type, $template );
		}

		if ( null === $template && ! $has_inline ) {
			return false;
		}

		// A disabled template row suppresses its own event emails, but never a
		// composed campaign/drip email that carries its own authored content.
		if ( null !== $template && ! $has_inline && ! (bool) $template->enabled ) {
			return false;
		}

		$user = get_userdata( $user_id );
		if ( false === $user || '' === $user->user_email ) {
			return false;
		}

		$subject_src = $has_inline ? $inline_subject : (string) $template->subject;
		$body_src    = $has_inline ? $inline_body : (string) $template->body_html;

		// The seeded moderation templates end in an unsubscribe paragraph; drop it from the notices that must not offer one.
		if ( in_array( $notification_type, self::MODERATION_NOTICE_TYPES, true ) ) {
			$body_src = (string) preg_replace( '#<p>\s*<a href="\{\{unsubscribe_url\}\}"[^>]*>[^<]*</a>\s*</p>#i', '', $body_src );
		}

		$subject = $this->render( $subject_src, $user_id, $data );
		$body    = $this->render( $body_src, $user_id, $data, true );

		// A member-controlled email always carries a way to turn it off. Many default
		// and owner-edited bodies carry no {{unsubscribe_url}}, so add the link here
		// once instead of relying on every template to remember it.
		if ( false === strpos( $body_src, '{{unsubscribe_url}}' )
			&& ! in_array( $notification_type, $this->transactional_types(), true )
			&& ! in_array( $notification_type, self::COMPOSED_EMAIL_TYPES, true )
			&& ! in_array( $notification_type, self::MODERATION_NOTICE_TYPES, true )
		) {
			$body .= '<p style="margin:24px 0 0;font-size:12px;color:#6b7280;">'
				. sprintf(
					/* translators: %s: link text. */
					esc_html__( 'You get this email because of your notification settings. %s', 'buddynext' ),
					'<a href="' . esc_url( $this->unsubscribe_url( $user_id, $notification_type ) ) . '" style="color:inherit;">'
					. esc_html__( 'Stop emails like this', 'buddynext' ) . '</a>'
				)
				. '</p>';
		}

		// Preview text (inbox preheader): inline data wins, else the template's
		// configured preview_text. Rendered through the same token replacer.
		$preview_src = isset( $data['preview_text'] )
			? (string) $data['preview_text']
			: ( null !== $template ? (string) ( $template->preview_text ?? '' ) : '' );
		$preview     = '' !== $preview_src ? $this->render( $preview_src, $user_id, $data ) : '';

		$headers = self::build_identity_headers();

		$payload = array(
			'to'      => $user->user_email,
			'subject' => $subject,
			'body'    => $this->wrap_email_html( $body, $subject, $preview ),
			'headers' => $headers,
		);

		/**
		 * Filter the email payload immediately before wp_mail() is called.
		 *
		 * Allows Pro to modify recipients, subject, or body before dispatch.
		 * Return an array with 'send' => false to suppress the wp_mail() call —
		 * Pro uses this for broadcast campaign batching where emails are queued
		 * rather than sent inline.
		 *
		 * @since 1.0.0
		 *
		 * @param array  $payload       Email payload: to, subject, body, headers.
		 * @param string $template_slug Notification type slug (matches bn_email_templates.type).
		 * @param array  $context       Original notification data array passed to send_now().
		 */
		$payload = (array) apply_filters( 'buddynext_email_payload', $payload, $notification_type, $data );

		if ( isset( $payload['send'] ) && false === $payload['send'] ) {
			// Pro has captured the email for batch/campaign delivery — skip wp_mail().
			return false;
		}

		$sent = self::send_with_identity(
			$payload['to'],
			$payload['subject'],
			$payload['body'],
			(array) $payload['headers'],
			self::LOG_HANDLED_BY_CALLER
		);

		// One row, with the real type, the known user id, and the TRUTH about
		// whether it sent. This used to log 'sent' unconditionally, so on a host
		// with a broken mailer every one of the 44 transactional types was
		// recorded as delivered while nothing left the box. See
		// LOG_HANDLED_BY_CALLER for why the inner logger has to stand down.
		$this->log_sent( $user_id, $notification_type, $sent ? 'sent' : 'failed', $sent ? null : self::$last_error );

		// Retry once, later, for a failure that may be transient (greylisting, a
		// briefly-down relay). One retry only: the $is_retry guard stops the
		// retry from scheduling its own retry, so a permanently broken mailer
		// costs two attempts, not an unbounded queue.
		if ( ! $sent && ! $is_retry && function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action(
				time() + ( 5 * MINUTE_IN_SECONDS ),
				'buddynext_retry_notification_email',
				array(
					'user_id'           => $user_id,
					'notification_type' => $notification_type,
					'data'              => $data,
				),
				'buddynext'
			);
		}

		// Report the actual wp_mail() outcome so callers (broadcast/drip) can
		// record a truthful sent/failed status instead of assuming success.
		return (bool) $sent;
	}

	/**
	 * Resolve the effective From name for every BuddyNext email.
	 *
	 * Falls back to the Community Name when Settings → Email leaves it blank, so
	 * the sender is always branded (never the bare WordPress default) and the
	 * admin field can surface the same effective value instead of an empty box.
	 * That fallback used to read the WP Site Title directly, which meant an
	 * owner who renamed their community still sent mail as WordPress.
	 *
	 * @return string
	 */
	public static function from_name(): string {
		$name = sanitize_text_field( (string) get_option( 'buddynext_email_from_name', '' ) );
		if ( '' === $name ) {
			$name = wp_specialchars_decode( buddynext_site_name(), ENT_QUOTES ); // decode-ok: the site name as text; escaped at its sink (esc_html/esc_attr in HTML, plain in subjects and headers).
		}
		// Let the admin type {{site_name}} etc. so the From name can track the site.
		return self::apply_global_tokens( $name );
	}

	/**
	 * Resolve the effective From address for every BuddyNext email.
	 *
	 * Falls back to the site admin email when Settings → Email leaves it blank.
	 *
	 * @return string
	 */
	public static function from_address(): string {
		$address = sanitize_email( (string) get_option( 'buddynext_email_from_address', '' ) );
		if ( '' === $address || ! is_email( $address ) ) {
			$address = sanitize_email( (string) get_option( 'admin_email', '' ) );
		}
		return $address;
	}

	/**
	 * Resolve site-wide merge tags in admin-authored email chrome (footer text,
	 * From name). These are the placeholders that don't depend on a recipient, so
	 * they can be filled anywhere — including settings the admin types by hand.
	 *
	 * Supported: {{site_name}}, {{site_url}}, {{current_year}}.
	 *
	 * @param string $text Text possibly containing site-wide tokens.
	 * @return string
	 */
	public static function apply_global_tokens( string $text ): string {
		if ( false === strpos( $text, '{{' ) ) {
			return $text;
		}
		return strtr(
			$text,
			array(
				'{{site_name}}'    => wp_specialchars_decode( buddynext_site_name(), ENT_QUOTES ), // decode-ok: the site name as text; escaped at its sink (esc_html/esc_attr in HTML, plain in subjects and headers).
				'{{site_url}}'     => home_url( '/' ),
				'{{current_year}}' => gmdate( 'Y' ),
			)
		);
	}

	/**
	 * Build the BuddyNext email headers (Content-Type + Reply-To identity).
	 *
	 * The configured Reply-To (Settings → Email) is applied as a header so it
	 * survives any wp_mail_from override and is per-message. Shared by every
	 * BuddyNext outbound email — template notifications and the digest cron —
	 * so the sender identity stays consistent across all of them.
	 *
	 * @param array<int, string> $extra_headers Optional additional headers.
	 * @return array<int, string> Header lines for wp_mail().
	 */
	public static function build_identity_headers( array $extra_headers = array() ): array {
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );

		$reply_to = sanitize_email( (string) get_option( 'buddynext_email_reply_to', '' ) );
		if ( '' !== $reply_to && is_email( $reply_to ) ) {
			$headers[] = 'Reply-To: ' . $reply_to;
		}

		foreach ( $extra_headers as $header ) {
			if ( is_string( $header ) && '' !== $header ) {
				$headers[] = $header;
			}
		}

		return $headers;
	}

	/**
	 * $log_type value meaning "the caller writes its own log row".
	 *
	 * Not a type that is ever stored. send_now() knows the recipient's user id and
	 * the real notification type, so it logs the send itself and passes this to stop
	 * send_with_identity() writing a second, worse row.
	 *
	 * Worse in two ways: it was typed 'transactional' rather than the real event,
	 * and it resolves the recipient by email lookup where the caller already has the
	 * id. Every catalogue-driven email therefore produced TWO rows - one correct,
	 * one phantom - which roughly doubled the apparent send volume in the admin
	 * Email Log and filled its "transactional" filter with copies of every other
	 * event type. Not a double SEND: wp_mail() ran once and members received one
	 * email. The log was the only casualty, and it is the record an owner checks
	 * when they are asked whether an email went out.
	 *
	 * @since 1.1.6
	 *
	 * @var string
	 */
	public const LOG_HANDLED_BY_CALLER = '__caller_logs__';

	/**
	 * The wp_mail_failed error message from the most recent send_with_identity()
	 * call, or null when it succeeded. Captured per-send so a caller that logs on
	 * its own behalf (send_now, the digest cron) can record WHY a send failed
	 * rather than a bare "failed".
	 *
	 * @var string|null
	 */
	private static ?string $last_error = null;

	/**
	 * The reason the most recent send failed, or null when it succeeded.
	 *
	 * @return string|null
	 */
	public static function last_error(): ?string {
		return self::$last_error;
	}

	/**
	 * Dispatch an email through wp_mail() with the BuddyNext sender identity.
	 *
	 * Applies the configured From name and From address (Settings → Email) via
	 * the wp_mail_* filters for the duration of this single dispatch only, then
	 * detaches them so unrelated mail (password resets, etc.) is never affected.
	 * Every BuddyNext outbound email routes through here so the From/Reply-To
	 * identity is identical for template notifications and the digest cron.
	 *
	 * @param string             $to       Recipient email address.
	 * @param string             $subject  Email subject.
	 * @param string             $body     Email body (HTML).
	 * @param array<int, string> $headers  Header lines (use build_identity_headers()).
	 * @param string             $log_type Optional bn_email_log type label for this send.
	 * @return bool True when wp_mail() reports success.
	 */
	public static function send_with_identity( string $to, string $subject, string $body, array $headers, string $log_type = '' ): bool {
		// A subject is plain text. Rows saved before 1.3.1 hold "<" as "&lt;" (sanitize_text_field), which would arrive as the code.
		$subject = str_replace( '&lt;', '<', $subject );

		// Always branded: resolvers fall back to the site name / admin email when
		// the owner hasn't set a custom identity, so no BuddyNext email ever sends
		// as the bare WordPress default.
		$from_name    = self::from_name();
		$from_address = self::from_address();

		// PHP_INT_MAX: BuddyNext is the master plugin for every integration -
		// on ITS OWN sends its configured identity must win over any plugin
		// hooking wp_mail_from* globally (Learnomy's notifier does, at 20, and
		// was stomping the From on every BuddyNext email). These filters exist
		// only for the duration of this one send, so other plugins' emails are
		// never touched. buddynext_email_identity_priority lets a site opt out.
		$bn_identity_priority = (int) apply_filters( 'buddynext_email_identity_priority', PHP_INT_MAX );

		$name_filter = null;
		if ( '' !== $from_name ) {
			$name_filter = static function () use ( $from_name ) {
				return $from_name;
			};
			add_filter( 'wp_mail_from_name', $name_filter, $bn_identity_priority );
		}

		$address_filter = null;
		if ( '' !== $from_address && is_email( $from_address ) ) {
			$address_filter = static function () use ( $from_address ) {
				return $from_address;
			};
			add_filter( 'wp_mail_from', $address_filter, $bn_identity_priority );
		}

		// Make this the authoritative identity path: ensure the HTML Content-Type
		// and the configured Reply-To are present on EVERY send, even when a caller
		// passed only a bare Content-Type header (so the Reply-To setting is wired
		// into all email, not just the ones that call build_identity_headers()).
		$has_ctype    = false;
		$has_reply_to = false;
		foreach ( $headers as $header ) {
			if ( ! is_string( $header ) ) {
				continue;
			}
			if ( 0 === stripos( $header, 'content-type:' ) ) {
				$has_ctype = true;
			}
			if ( 0 === stripos( $header, 'reply-to:' ) ) {
				$has_reply_to = true;
			}
		}
		if ( ! $has_ctype ) {
			$headers[] = 'Content-Type: text/html; charset=UTF-8';
		}
		if ( ! $has_reply_to ) {
			$reply_to = sanitize_email( (string) get_option( 'buddynext_email_reply_to', '' ) );
			if ( '' !== $reply_to && is_email( $reply_to ) ) {
				$headers[] = 'Reply-To: ' . $reply_to;
			}
		}

		// Capture the reason wp_mail() fails. PHPMailer throws internally and WP
		// turns it into the wp_mail_failed action; without listening we only get a
		// bare false, and the log said "sent" for a mail that never left the host.
		self::$last_error = null;
		$capture          = static function ( $wp_error ) {
			if ( $wp_error instanceof \WP_Error ) {
				self::$last_error = $wp_error->get_error_message();
			}
		};
		add_action( 'wp_mail_failed', $capture );

		$sent = wp_mail( $to, $subject, $body, $headers );

		remove_action( 'wp_mail_failed', $capture );

		if ( null !== $name_filter ) {
			remove_filter( 'wp_mail_from_name', $name_filter, $bn_identity_priority );
		}
		if ( null !== $address_filter ) {
			remove_filter( 'wp_mail_from', $address_filter, $bn_identity_priority );
		}

		// Record the send in bn_email_log so identity sends (auth lifecycle,
		// invites, 2FA, reset, test) appear in the log alongside template emails.
		// Both outcomes are logged now: a failed identity send used to leave no
		// row at all (silent), so an owner on a broken mailer saw nothing.
		if ( self::LOG_HANDLED_BY_CALLER !== $log_type ) {
			self::log_identity_send(
				$to,
				'' !== $log_type ? $log_type : 'transactional',
				$sent ? 'sent' : 'failed',
				$sent ? null : self::$last_error
			);
		}

		return $sent;
	}

	/**
	 * Log an identity send to bn_email_log, resolving the recipient to a user id
	 * (0 when the address has no matching account).
	 *
	 * @param string      $to     Recipient email address.
	 * @param string      $type   Log type label.
	 * @param string      $status Delivery status ('sent' or 'failed').
	 * @param string|null $error  Failure reason, or null on success.
	 * @return void
	 */
	private static function log_identity_send( string $to, string $type, string $status = 'sent', ?string $error = null ): void {
		$user    = get_user_by( 'email', $to );
		$user_id = $user instanceof \WP_User ? (int) $user->ID : 0;

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			$wpdb->prefix . 'bn_email_log',
			array(
				'user_id'     => $user_id,
				'type'        => $type,
				'digest_date' => null,
				'status'      => 'failed' === $status ? 'failed' : 'sent',
				'error'       => null !== $error ? mb_substr( $error, 0, 2000 ) : null,
				'sent_at'     => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * Draw a paragraph that holds nothing but a link as the brand button.
	 *
	 * A mail's one main action ("View comment", "Accept invite") is written as its own paragraph with a plain
	 * link; here it becomes the same button the password reset mail has. Links that already carry a style, links
	 * to unsubscribe, and links sitting inside running text are left alone.
	 *
	 * @param string $body      Body HTML.
	 * @param string $brand_esc Escaped brand colour.
	 * @return string
	 */
	private static function buttonize_main_action( string $body, string $brand_esc ): string {
		return (string) preg_replace_callback(
			'#<p>\s*<a (href="[^"]+")(?:\s+(?:target|rel)="[^"]*")*\s*>([^<]{2,60})</a>\s*</p>#i',
			static function ( array $m ) use ( $brand_esc ): string {
				if ( false !== stripos( $m[1], 'unsubscribe' ) || false !== stripos( $m[2], 'unsubscribe' ) ) {
					return $m[0];
				}
				return '<p><a ' . $m[1] . ' style="display:inline-block;background:' . $brand_esc . ';color:#ffffff;text-decoration:none;padding:10px 20px;border-radius:6px;font-weight:600;">' . $m[2] . '</a></p>';
			},
			$body
		);
	}

	/**
	 * The brand colour, mixed step by step towards white or black until text in it can be read on a background.
	 * As left out: brand text on white, or a button fill under white text.
	 *
	 * @param string $brand      Brand colour, #rgb or #rrggbb.
	 * @param string $background Background, #rrggbb.
	 * @param int    $towards    255 to lighten (dark background), 0 to darken (light background).
	 * @return string Hex colour.
	 */
	public static function readable_brand( string $brand, string $background = '#ffffff', int $towards = 0 ): string {
		$hex = ltrim( $brand, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		$rgb   = array_map( 'hexdec', str_split( $hex, 2 ) );
		$color = '#' . $hex;
		$step  = 0;
		while ( $step < 10 && buddynext_readable_text_color( $background, $color ) !== $color ) {
			++$step;
			$color = '#';
			foreach ( $rgb as $channel ) {
				$color .= sprintf( '%02x', (int) round( $channel + ( $towards - $channel ) * $step / 10 ) );
			}
		}

		return $color;
	}

	/**
	 * Give every body link without a colour of its own the brand colour. A colour the owner typed stays.
	 *
	 * Inline, because some mail clients ignore the style block; the class lets the dark rules lighten it.
	 *
	 * @param string $body  Body HTML.
	 * @param string $color Link colour.
	 * @return string
	 */
	private static function color_links( string $body, string $color ): string {
		$tags = new \WP_HTML_Tag_Processor( $body );
		while ( $tags->next_tag( array( 'tag_name' => 'A' ) ) ) {
			$style = rtrim( trim( (string) $tags->get_attribute( 'style' ) ), ';' );
			if ( 1 === preg_match( '/(?<![\w-])color\s*:/i', $style ) ) {
				continue;
			}
			$tags->set_attribute( 'style', ( '' !== $style ? $style . ';' : '' ) . 'color:' . $color . ';' );
			$tags->add_class( 'bn-mail-link' );
		}

		return $tags->get_updated_html();
	}

	/**
	 * Wrap a rendered body in the single, canonical branded email shell.
	 *
	 * THE one wrapper every BuddyNext email passes through — notifications,
	 * digests, auth (verify/registration/2FA), invites, campaigns, drip, and the
	 * admin test send — so all outbound mail is 100% visually consistent. Owners
	 * author only the content; this supplies the chrome (logo/site header, padded
	 * body, footer) using the Appearance logo + brand colour + Settings → Email
	 * footer text.
	 *
	 * Public + static so any send path can call it without an EmailSender
	 * instance.
	 *
	 * Developer hooks:
	 *  - buddynext_email_shell  — replace the WHOLE shell (return HTML with the
	 *    {{email_body}} token where the body goes).
	 *  - buddynext_email_header_html / buddynext_email_footer_html — replace just
	 *    the header or footer block (each gets the subject for context).
	 *
	 * @param string $body      Rendered (token-replaced) body HTML.
	 * @param string $subject   Rendered subject, used as the document title.
	 * @param string $preheader Optional inbox preview text (hidden preheader).
	 * @return string Full branded HTML document.
	 */
	public static function brand_wrap( string $body, string $subject = '', string $preheader = '' ): string {
		$site_name = wp_specialchars_decode( buddynext_site_name(), ENT_QUOTES ); // decode-ok: the site name as text; escaped at its sink (esc_html/esc_attr in HTML, plain in subjects and headers).
		$site_url  = esc_url( home_url( '/' ) );
		$brand     = \BuddyNext\Theme\Appearance::display_brand();

		/**
		 * Filter the BuddyNext email shell. Return HTML containing the literal
		 * token `{{email_body}}` to fully replace the default shell.
		 *
		 * @param string $shell   Default shell HTML (contains {{email_body}}).
		 * @param string $body    Rendered body HTML.
		 * @param string $subject Rendered subject.
		 */
		$shell = (string) apply_filters( 'buddynext_email_shell', '', $body, $subject );
		if ( '' !== $shell && false !== strpos( $shell, '{{email_body}}' ) ) {
			return str_replace( '{{email_body}}', $body, $shell );
		}

		$brand_esc = esc_attr( $brand );
		$year      = esc_html( gmdate( 'Y' ) );

		// Links, the button and the name follow the brand, in a shade that can be read on the white and on the dark card.
		$link_light = self::readable_brand( $brand );
		$link_dark  = self::readable_brand( $brand, '#1f2937', 255 );

		// A paragraph that is only a link is the mail's one main action: draw it as the brand button.
		$body = self::color_links( self::buttonize_main_action( $body, $link_light ), $link_light );

		// Header: the Appearance logo when set (Settings → Appearance), else the
		// site name as a text wordmark. Both link home.
		$logo_url = (string) get_option( 'buddynext_logo_url', '' );
		if ( '' !== $logo_url ) {
			$header_inner = '<a href="' . $site_url . '" style="display:inline-block;text-decoration:none;">'
				. '<img src="' . esc_url( $logo_url ) . '" alt="' . esc_attr( $site_name ) . '" '
				. 'style="max-height:40px;max-width:240px;height:auto;border:0;display:block;"></a>';
		} else {
			// No logo: wordmark in the brand colour (readable on the light header).
			$header_inner = '<a class="bn-mail-link" href="' . $site_url . '" style="color:' . $link_light . ';text-decoration:none;font-size:20px;font-weight:700;">'
				. esc_html( $site_name ) . '</a>';
		}

		/**
		 * Filter the email header block (inside the coloured header cell).
		 *
		 * @param string $header_inner Default header HTML (logo or wordmark link).
		 * @param string $subject      Rendered subject.
		 */
		$header_inner = (string) apply_filters( 'buddynext_email_header_html', $header_inner, $subject );

		// Footer: custom footer text (Settings → Email) or the default © line.
		$custom_footer = trim( (string) get_option( 'buddynext_email_footer_text', '' ) );
		$custom_footer = self::apply_global_tokens( $custom_footer );
		$footer_html   = '' !== $custom_footer
			? nl2br( esc_html( $custom_footer ) )
			: esc_html( sprintf( /* translators: 1: year, 2: site name. */ __( '© %1$s %2$s. All rights reserved.', 'buddynext' ), $year, $site_name ) );
		$footer_html  .= '<br><a href="' . $site_url . '" style="color:#6b7280;"><bdi dir="ltr">' . $site_url . '</bdi></a>';

		/**
		 * Filter the email footer block.
		 *
		 * @param string $footer_html Default footer HTML.
		 * @param string $subject     Rendered subject.
		 */
		$footer_html = (string) apply_filters( 'buddynext_email_footer_html', $footer_html, $subject );

		// Hidden preheader — the inbox preview snippet, taken from the template's
		// "Preview text" setting. Hidden in the body but surfaced by mail clients.
		$preheader      = trim( $preheader );
		$preheader_html = '' !== $preheader
			? '<div style="display:none;max-height:0;overflow:hidden;mso-hide:all;font-size:1px;line-height:1px;color:#f3f4f6;opacity:0;">'
				. esc_html( $preheader ) . '</div>'
			: '';

		// The mail carries its own language and direction (an Arabic site's mail reads right to left), and declares both
		// colour schemes (the dark rules are in the style block below).
		$mail_lang = esc_attr( str_replace( '_', '-', determine_locale() ) );
		$mail_dir  = is_rtl() ? 'rtl' : 'ltr';

		return '<!DOCTYPE html><html lang="' . $mail_lang . '" dir="' . $mail_dir . '"><head><meta charset="utf-8">'
			. '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
			. '<meta name="color-scheme" content="light dark"><meta name="supported-color-schemes" content="light dark">'
			// Dark mode: a client that honours prefers-color-scheme gets a dark card; the inline colours stay the
			// light-safe fallback for every client that does not (Outlook, older Gmail), so the mail never inverts badly.
			// The rule on links without a colour is for the editor previews, which put the body in after this runs.
			. '<style>.bn-mail-body a:not([style*="color"]){color:' . $link_light . ';}'
			. '@media (prefers-color-scheme: dark){'
			. '.bn-mail-bg{background:#111827 !important;}'
			. '.bn-mail-card{background:#1f2937 !important;}'
			. '.bn-mail-head{background:#1f2937 !important;border-color:#374151 !important;}'
			. '.bn-mail-body{color:#e5e7eb !important;}'
			. '.bn-mail-body p,.bn-mail-body li,.bn-mail-body td{color:#e5e7eb !important;}'
			. '.bn-mail-foot{color:#9ca3af !important;border-color:#374151 !important;}'
			. '.bn-mail-foot a{color:#9ca3af !important;}'
			. '.bn-mail-link,.bn-mail-head a:not([style*="color"]),.bn-mail-body a:not([style*="color"]){color:' . $link_dark . ' !important;}'
			. '}</style>'
			. '<title>' . esc_html( $subject ) . '</title></head>'
			. '<body class="bn-mail-bg" style="margin:0;padding:0;background:#f3f4f6;'
			. '-webkit-font-smoothing:antialiased;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;">'
			. $preheader_html
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" class="bn-mail-bg" style="background:#f3f4f6;padding:24px 12px;">'
			. '<tr><td align="center">'
			// Fluid up to 600px so a phone shows the whole card; Outlook, which ignores
			// max-width, gets the fixed 600px ghost table instead.
			. '<!--[if mso]><table role="presentation" width="600" cellpadding="0" cellspacing="0"><tr><td><![endif]-->'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" class="bn-mail-card" '
			. 'style="width:100%;max-width:600px;background:#ffffff;border-radius:12px;overflow:hidden;'
			. 'box-shadow:0 1px 3px rgba(0,0,0,0.08);border-top:3px solid ' . $brand_esc . ';">'
			// Header — light background so any logo (light, dark, or transparent)
			// reads well; a thin brand-colour strip on the card top keeps a touch
			// of branding without a heavy coloured block behind the logo.
			. '<tr><td class="bn-mail-head" style="background:#ffffff;padding:24px 32px;border-bottom:1px solid #e5e7eb;">'
			. $header_inner . '</td></tr>'
			// Body.
			. '<tr><td class="bn-mail-body" style="padding:28px 32px;color:#1f2937;font-size:15px;line-height:1.6;">'
			. $body
			. '</td></tr>'
			// Footer.
			. '<tr><td class="bn-mail-foot" style="padding:20px 32px;border-top:1px solid #e5e7eb;color:#6b7280;font-size:12px;line-height:1.5;">'
			. $footer_html
			. '</td></tr>'
			. '</table><!--[if mso]></td></tr></table><![endif]--></td></tr></table></body></html>';
	}

	/**
	 * Back-compat instance alias for brand_wrap().
	 *
	 * @param string $body      Rendered body HTML.
	 * @param string $subject   Rendered subject.
	 * @param string $preheader Optional inbox preview text.
	 * @return string
	 */
	private function wrap_email_html( string $body, string $subject = '', string $preheader = '' ): string {
		return self::brand_wrap( $body, $subject, $preheader );
	}

	/**
	 * An email subject as typed: one line of plain text, "<" and ">" kept.
	 *
	 * The one cleaner for every subject a person writes (templates, campaigns, drip steps).
	 * sanitize_text_field() turns "I <3 BN" into "I &lt;3 BN", which then arrives as the code.
	 * A subject is a mail header, never HTML, so nothing is escaped here.
	 *
	 * @param mixed $subject Submitted subject.
	 * @return string
	 */
	public static function clean_subject( $subject ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', buddynext_clean_member_text( (string) $subject ) ) );
	}

	/**
	 * Render a template string with placeholder replacement.
	 *
	 * Replaces standard placeholders {{site_name}}, {{site_url}},
	 * {{user_name}}, {{unsubscribe_url}}, plus any key from $data
	 * formatted as {{key_name}}.
	 *
	 * @param string $template Raw template string containing placeholders.
	 * @param int    $user_id  Recipient user ID for personalised tokens.
	 * @param array  $data     Notification data — keys become additional placeholders.
	 * @param bool   $html     True for the HTML body (member text is escaped); false for subject and preheader.
	 * @return string Rendered string with placeholders replaced.
	 */
	private function render( string $template, int $user_id, array $data, bool $html = false ): string {
		$notification_type = (string) ( $data['type'] ?? '' );

		$actor_id   = isset( $data['sender_id'] ) ? (int) $data['sender_id'] : 0;
		$actor_name = $actor_id > 0 ? $this->get_display_name( $actor_id ) : '';

		// Deep link for the email's call-to-action ("See who it is", "View the
		// request", "See the post"). Resolved per notification type against the
		// recipient; falls back to the site home when no specific target exists
		// so the link is never empty.
		$action_url = buddynext_service( 'notification_message' )->email_action_url( $notification_type, $user_id, $data );
		if ( '' === $action_url ) {
			$action_url = home_url( '/' );
		}

		// Personalisation tokens. first_name/user_email come from the recipient
		// account; login_url/current_year are site-wide. These join the existing
		// set so the email composer can offer a consistent CMS-like token list
		// that actually resolves at send time.
		$recipient    = get_userdata( $user_id );
		$display_name = $this->get_display_name( $user_id );
		$first_name   = '';
		if ( $recipient ) {
			$first_name = (string) get_user_meta( $user_id, 'first_name', true );
			if ( '' === $first_name ) {
				$first_name = trim( (string) strtok( $display_name, ' ' ) );
			}
		}

		$tokens = array(
			'{{site_name}}'            => wp_specialchars_decode( buddynext_site_name(), ENT_QUOTES ), // decode-ok: the site name as text; escaped at its sink (esc_html/esc_attr in HTML, plain in subjects and headers).
			'{{site_url}}'             => esc_url( home_url( '/' ) ),
			'{{login_url}}'            => esc_url( \BuddyNext\Core\PageRouter::login_url( '' ) ),
			'{{action_url}}'           => esc_url( $action_url ),
			'{{user_name}}'            => $display_name,
			'{{first_name}}'           => '' !== $first_name ? $first_name : $display_name,
			'{{user_email}}'           => $recipient ? (string) $recipient->user_email : '',
			'{{actor_name}}'           => $actor_name,
			// The message can quote a member's words; in the HTML body it is escaped once here.
			'{{notification_message}}' => $html ? esc_html( (string) ( $data['message'] ?? '' ) ) : (string) ( $data['message'] ?? '' ),
			'{{unsubscribe_url}}'      => $this->unsubscribe_url( $user_id, $notification_type ),
			'{{current_year}}'         => gmdate( 'Y' ),
			'{{recipient_name}}'       => $display_name,
		);

		// A notification about a space names it and links to it, whatever its type,
		// so no space email ships {{space_name}} as text. A caller's own value wins below.
		if ( 'space' === ( $data['object_type'] ?? '' ) && (int) ( $data['object_id'] ?? 0 ) > 0 ) {
			$space_id                 = (int) $data['object_id'];
			$space                    = ( new \BuddyNext\Spaces\SpaceService() )->get( $space_id );
			$tokens['{{space_name}}'] = '' !== (string) ( $space['name'] ?? '' ) ? (string) $space['name'] : __( 'a space', 'buddynext' );
			$tokens['{{space_url}}']  = esc_url( \BuddyNext\Core\PageRouter::space_url( $space_id ) );
		}

		foreach ( $data as $key => $value ) {
			if ( is_scalar( $value ) ) {
				$tokens[ '{{' . $key . '}}' ] = (string) $value;
			}
		}

		// Tokens are text. In the HTML body each is escaped once here (links as URLs); the
		// message was escaped above. The plain-text subject keeps them as they are.
		if ( $html ) {
			foreach ( $tokens as $token => $value ) {
				if ( '{{notification_message}}' === $token ) {
					continue;
				}
				$tokens[ $token ] = str_ends_with( $token, '_url}}' ) ? esc_url( $value ) : esc_html( $value );
			}
		}

		// An empty value takes the space after its token with it, so "Your {{tier_name}}
		// membership" reads "Your membership" when the plan is unknown, in owner-edited
		// templates too, never a doubled word or space.
		foreach ( $tokens as $token => $value ) {
			if ( '' === $value ) {
				$template = str_replace( $token . ' ', '', $template );
			}
		}

		return str_replace( array_keys( $tokens ), array_values( $tokens ), $template );
	}

	/**
	 * Fill a composed email's tokens for one recipient, exactly as send_now()
	 * does, so a test or preview shows what that member would receive.
	 *
	 * @param string $text              Subject or body with {{tokens}}.
	 * @param int    $user_id           Recipient user ID.
	 * @param string $notification_type Email type key.
	 * @return string
	 */
	public function personalise( string $text, int $user_id, string $notification_type ): string {
		return $this->render( $text, $user_id, array( 'type' => $notification_type ) );
	}

	/**
	 * Generate an HMAC-signed unsubscribe URL for a user/type combo.
	 *
	 * URL format:
	 *   {home_url}/?bn_unsub=1&uid={user_id}&type={type}&sig={hmac}
	 *
	 * @param int    $user_id Recipient user ID.
	 * @param string $type    Notification type key.
	 * @return string Signed unsubscribe URL.
	 */
	public function unsubscribe_url( int $user_id, string $type ): string {
		$sig = hash_hmac( 'sha256', "{$user_id}:{$type}", wp_salt( 'auth' ) );

		return add_query_arg(
			array(
				'bn_unsub' => 1,
				'uid'      => $user_id,
				'type'     => rawurlencode( $type ),
				'sig'      => $sig,
			),
			home_url( '/' )
		);
	}

	/**
	 * Verify an unsubscribe HMAC signature.
	 *
	 * Uses hash_equals() for timing-safe comparison.
	 *
	 * @param int    $user_id Recipient user ID.
	 * @param string $type    Notification type key.
	 * @param string $sig     HMAC signature from the URL parameter.
	 * @return bool True when the signature is valid.
	 */
	public function verify_unsub( int $user_id, string $type, string $sig ): bool {
		$expected = hash_hmac( 'sha256', "{$user_id}:{$type}", wp_salt( 'auth' ) );
		return hash_equals( $expected, $sig );
	}

	// ── Private helpers ───────────────────────────────────────────────────────

	/**
	 * Fetch a template row from bn_email_templates by type.
	 *
	 * The stored copy or the default (EmailDefaults::template()); null for a type with neither.
	 *
	 * @param string $type Notification type key.
	 * @return object|null DB row object or null.
	 */
	private function get_template( string $type ): ?object {
		// Memoised PER INSTANCE. send_now() calls this on EVERY send, so a 10,000-recipient
		// broadcast issued 10,000 IDENTICAL queries for the same template row — the template
		// does not vary by recipient, which is the whole point of a template.
		//
		// Instance-scoped, NOT static: a static would survive wp_cache_flush() and outlive the
		// send, so an admin editing a template mid-request would keep sending the old one. The
		// broadcast loop holds one EmailSender, so an instance memo collapses exactly the
		// repetition that was there and nothing more.
		if ( array_key_exists( $type, $this->template_memo ) ) {
			return $this->template_memo[ $type ];
		}

		// The owner's stored copy, else the default rendered from the translation (not stored).
		$row = EmailDefaults::template( $type );

		$this->template_memo[ $type ] = ( null !== $row ) ? $row : null;

		return $this->template_memo[ $type ];
	}

	/**
	 * Write a send record to bn_email_log.
	 *
	 * @param int         $user_id User who received the email.
	 * @param string      $type    Notification type key.
	 * @param string      $status  Delivery status ('sent' or 'failed').
	 * @param string|null $error   Failure reason, or null on success.
	 * @return void
	 */
	private function log_sent( int $user_id, string $type, string $status = 'sent', ?string $error = null ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			$wpdb->prefix . 'bn_email_log',
			array(
				'user_id'     => $user_id,
				'type'        => $type,
				'digest_date' => null,
				'status'      => 'failed' === $status ? 'failed' : 'sent',
				'error'       => null !== $error ? mb_substr( $error, 0, 2000 ) : null,
				'sent_at'     => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * Return the display name for a user, falling back to their handle (never
	 * the login: it is a credential, and often an email address).
	 *
	 * @param int $user_id User ID.
	 * @return string Display name.
	 */
	private function get_display_name( int $user_id ): string {
		$user = get_userdata( $user_id );
		if ( false === $user ) {
			return '';
		}
		return '' !== $user->display_name ? $user->display_name : $user->user_nicename;
	}
}
