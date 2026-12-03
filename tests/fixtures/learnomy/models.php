<?php
/**
 * Minimal stand-ins for the Learnomy models RestHoldGate reads, so the paid-enrolment
 * rule can be tested without Learnomy installed. Each test sets the rows it needs.
 *
 * @package BuddyNext\Tests
 */

declare( strict_types=1 );

namespace Learnomy\Models;

/**
 * Subscription rows by user, and Learnomy's own free-tier rule.
 */
class Subscription {

	/**
	 * Active rows the next lookup returns.
	 *
	 * @var array<int,object>
	 */
	public static array $rows = array();

	/**
	 * Active subscriptions for a member (Learnomy: active, trialing, past_due).
	 *
	 * @param int $user_id Member.
	 * @return array<int,object>
	 */
	public static function get_active_for_user( int $user_id ): array {
		return array_values( array_filter( self::$rows, static fn( $row ) => (int) $row->user_id === $user_id ) );
	}

	/**
	 * Learnomy's rule: a free provider or an amount of zero or less.
	 *
	 * @param object $sub Row.
	 * @return bool
	 */
	public static function is_free_tier( object $sub ): bool {
		return 'free' === strtolower( (string) ( $sub->payment_provider ?? '' ) ) || ( isset( $sub->amount ) && (float) $sub->amount <= 0.0 );
	}
}

/**
 * Plan-course map.
 */
class MembershipPlanCourse {

	/**
	 * Pairs "plan:course".
	 *
	 * @var array<int,string>
	 */
	public static array $pairs = array();

	/**
	 * Whether a plan covers a course.
	 *
	 * @param int $plan_id   Plan.
	 * @param int $course_id Course.
	 * @return bool
	 */
	public static function has_course( int $plan_id, int $course_id ): bool {
		return in_array( $plan_id . ':' . $course_id, self::$pairs, true );
	}
}

/**
 * Transactions.
 */
class Transaction {

	/**
	 * Rows.
	 *
	 * @var array<int,object>
	 */
	public static array $rows = array();

	/**
	 * Course rows for a member, newest first.
	 *
	 * @param int        $user_id    Member.
	 * @param array<int> $course_ids Courses.
	 * @param int        $limit      Max.
	 * @return array<int,object>
	 */
	public static function get_for_user_courses( int $user_id, array $course_ids, int $limit = 50 ): array {
		return array_slice( array_values( array_filter( self::$rows, static fn( $r ) => (int) $r->user_id === $user_id && in_array( (int) ( $r->course_id ?? 0 ), $course_ids, true ) ) ), 0, $limit );
	}

	/**
	 * Rows for a subscription.
	 *
	 * @param int $subscription_id Subscription.
	 * @param int $limit           Max.
	 * @return array<int,object>
	 */
	public static function get_for_subscription( int $subscription_id, int $limit = 100 ): array {
		return array_slice( array_values( array_filter( self::$rows, static fn( $r ) => (int) ( $r->subscription_id ?? 0 ) === $subscription_id ) ), 0, $limit );
	}
}
