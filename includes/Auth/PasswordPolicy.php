<?php
/**
 * The one password rule for sign-up, reset and change.
 *
 * @package BuddyNext\Auth
 */

declare( strict_types=1 );

namespace BuddyNext\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Members choose a password of at least WordPress's "medium" strength, as WooCommerce asks.
 *
 * The browser scores it with core's zxcvbn and refuses a weak one before it is sent
 * (assets/js/shell/password-strength.js). zxcvbn has no PHP port in core, so the server
 * keeps a floor of the same weaknesses zxcvbn scores lowest: too short, a common
 * password, the member's own name or email, or a short run of one kind of character.
 * A REST client that skips the browser meets that floor.
 */
final class PasswordPolicy {

	/**
	 * Shortest password accepted.
	 */
	public const MIN_LENGTH = 8;

	/**
	 * Below this length a password needs more than one kind of character.
	 */
	private const SINGLE_CLASS_MIN_LENGTH = 12;

	/**
	 * Passwords tried first by every guessing tool, lower-cased.
	 */
	private const COMMON = array(
		'password',
		'password1',
		'password12',
		'password123',
		'passw0rd',
		'p@ssw0rd',
		'p@ssword',
		'pa$$word',
		'12345678',
		'123456789',
		'1234567890',
		'87654321',
		'11111111',
		'00000000',
		'12341234',
		'11223344',
		'1q2w3e4r',
		'1qaz2wsx',
		'qwertyui',
		'qwerty123',
		'qwertyuiop',
		'asdfghjk',
		'asdfghjkl',
		'zxcvbnm1',
		'abcd1234',
		'abc12345',
		'abcdefgh',
		'aa123456',
		'iloveyou',
		'iloveyou1',
		'sunshine',
		'princess',
		'football',
		'baseball',
		'superman',
		'starwars',
		'whatever',
		'trustno1',
		'letmein1',
		'welcome1',
		'welcome123',
		'monkey123',
		'dragon12',
		'master12',
		'shadow12',
		'michael1',
		'jennifer',
		'computer',
		'changeme',
		'admin123',
		'administrator',
		'login123',
		'secret12',
		'qazwsxedc',
		'zaq12wsx',
		'q1w2e3r4',
		'q1w2e3r4t5',
		'test1234',
	);

	/**
	 * Minimum zxcvbn score the browser requires: 0 very weak, 1 weak, 2 fair, 3 medium, 4 strong.
	 *
	 * @return int 0 turns the strength rule off and keeps only the length.
	 */
	public static function min_strength(): int {
		/**
		 * Filters the minimum password strength members must reach (zxcvbn score 0-4).
		 *
		 * WooCommerce's woocommerce_min_password_strength works the same way. 0 keeps
		 * only the minimum length.
		 *
		 * @since 1.3.4
		 *
		 * @param int $strength Default 3 (medium).
		 */
		return max( 0, min( 4, (int) apply_filters( 'buddynext_password_min_strength', 3 ) ) );
	}

	/**
	 * Why a password is refused, or '' when it is accepted.
	 *
	 * @param string   $password    The chosen password.
	 * @param string[] $user_inputs The member's login, email, name: a password made of them is refused.
	 * @return string
	 */
	public static function error( string $password, array $user_inputs = array() ): string {
		// Scored as stored: every caller trims, as wp_authenticate() does at sign-in.
		$password = trim( $password );
		$error    = '';
		if ( strlen( $password ) < self::MIN_LENGTH ) {
			$error = __( 'Use at least 8 characters.', 'buddynext' );
		} elseif ( self::min_strength() > 0 && self::is_weak( $password, $user_inputs ) ) {
			$error = self::weak_message();
		}

		/**
		 * Filters the reason a password is refused ('' accepts it).
		 *
		 * @since 1.3.4
		 *
		 * @param string   $error       Refusal message, or '' when accepted.
		 * @param string   $password    The chosen password.
		 * @param string[] $user_inputs Login, email and name it was checked against.
		 */
		return (string) apply_filters( 'buddynext_password_error', $error, $password, $user_inputs );
	}

	/**
	 * The refusal for a weak password, shared with the browser.
	 *
	 * @return string
	 */
	public static function weak_message(): string {
		return __( 'Choose a stronger password: make it longer, or mix letters, numbers and symbols, and avoid common words and your own name or email.', 'buddynext' );
	}

	/**
	 * Whether a password has one of the weaknesses zxcvbn scores lowest.
	 *
	 * @param string   $password    Password.
	 * @param string[] $user_inputs Login, email, name.
	 * @return bool
	 */
	private static function is_weak( string $password, array $user_inputs ): bool {
		$lower = strtolower( $password );
		if ( in_array( $lower, self::COMMON, true ) ) {
			return true;
		}
		if ( count( array_unique( str_split( $lower ) ) ) < 5 ) {
			return true;
		}

		$classes = (int) preg_match( '/[a-z]/', $password ) + (int) preg_match( '/[A-Z]/', $password ) + (int) preg_match( '/\d/', $password ) + (int) preg_match( '/[^a-zA-Z\d]/', $password );
		if ( $classes < 2 && strlen( $password ) < self::SINGLE_CLASS_MIN_LENGTH ) {
			return true;
		}

		foreach ( $user_inputs as $input ) {
			// The email's name part counts as well as the whole address.
			foreach ( array( (string) $input, (string) strstr( (string) $input, '@', true ) ) as $part ) {
				$part = strtolower( trim( $part ) );
				if ( strlen( $part ) >= 4 && str_contains( $lower, $part ) ) {
					return true;
				}
			}
		}
		return false;
	}
}
