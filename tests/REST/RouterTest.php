<?php
/**
 * Tests for the REST router's CORS header allowance.
 *
 * @package BuddyNext\Tests\REST
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\REST;

use BuddyNext\REST\Idempotency;
use BuddyNext\REST\Router;

/**
 * A web client's outbox replay sends Idempotency-Key cross-origin, so the header must be allowed.
 *
 * Tested through the filter callback itself: another active plugin (Learnomy 2.5.0) adds the
 * same header site-wide, which would make an end-to-end preflight pass without this code.
 *
 * @covers \BuddyNext\REST\Router::allow_idempotency_header
 */
class RouterTest extends \WP_UnitTestCase {

	public function test_register_hooks_the_cors_filter(): void {
		$router = new Router();
		$router->register();

		$this->assertNotFalse( has_filter( 'rest_allowed_cors_headers', array( $router, 'allow_idempotency_header' ) ) );
	}

	public function test_adds_the_idempotency_header(): void {
		$headers = ( new Router() )->allow_idempotency_header( array( 'X-WP-Nonce', 'Content-Type' ) );

		$this->assertContains( Idempotency::HEADER, $headers );
		$this->assertContains( 'X-WP-Nonce', $headers, 'Existing headers are kept.' );
	}

	public function test_does_not_duplicate_a_header_another_plugin_added(): void {
		$router = new Router();

		$this->assertSame( array( 'Content-Type', 'Idempotency-Key' ), $router->allow_idempotency_header( array( 'Content-Type', 'Idempotency-Key' ) ) );
		// Header names are case-insensitive.
		$this->assertSame( array( 'idempotency-key' ), $router->allow_idempotency_header( array( 'idempotency-key' ) ) );
	}
}
