<?php
/**
 * Tests for the REST router's CORS header lists.
 *
 * @package BuddyNext\Tests\REST
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\REST;

use BuddyNext\REST\Idempotency;
use BuddyNext\REST\Router;

/**
 * A web client replays its outbox with Idempotency-Key and revalidates reads with
 * If-None-Match / ETag, all cross-origin, so the CORS answer must allow and expose them.
 *
 * Tested through the filter callbacks themselves: another active plugin (Learnomy 2.5.0) adds
 * the same headers site-wide, which would make an end-to-end preflight pass without this code.
 *
 * @covers \BuddyNext\REST\Router::allow_request_headers
 * @covers \BuddyNext\REST\Router::expose_response_headers
 */
class RouterTest extends \WP_UnitTestCase {

	public function test_register_hooks_both_cors_filters(): void {
		$router = new Router();
		$router->register();

		$this->assertNotFalse( has_filter( 'rest_allowed_cors_headers', array( $router, 'allow_request_headers' ) ) );
		$this->assertNotFalse( has_filter( 'rest_exposed_cors_headers', array( $router, 'expose_response_headers' ) ) );
	}

	public function test_allows_the_idempotency_header(): void {
		$headers = ( new Router() )->allow_request_headers( array( 'X-WP-Nonce', 'Content-Type' ) );

		$this->assertContains( Idempotency::HEADER, $headers );
		$this->assertContains( 'X-WP-Nonce', $headers, 'Existing headers are kept.' );
	}

	public function test_does_not_duplicate_an_idempotency_header_another_plugin_added(): void {
		$headers = ( new Router() )->allow_request_headers( array( 'Content-Type', 'idempotency-key' ) );

		$this->assertSame( 1, count( array_filter( $headers, static fn( $h ) => 'idempotency-key' === strtolower( $h ) ) ) );
	}

	public function test_allows_the_if_none_match_header(): void {
		$headers = ( new Router() )->allow_request_headers( array( 'Content-Type' ) );

		$this->assertContains( 'If-None-Match', $headers );
	}

	public function test_does_not_duplicate_an_if_none_match_header_another_plugin_added(): void {
		$headers = ( new Router() )->allow_request_headers( array( 'If-None-Match', Idempotency::HEADER ) );

		$this->assertSame( array( 'If-None-Match', Idempotency::HEADER ), $headers );
	}

	public function test_exposes_etag(): void {
		$headers = ( new Router() )->expose_response_headers( array( 'X-WP-Total', 'X-WP-TotalPages', 'Link' ) );

		$this->assertContains( 'ETag', $headers );
		$this->assertContains( 'X-WP-Total', $headers, 'Existing headers are kept.' );
	}

	public function test_does_not_duplicate_an_etag_another_plugin_exposed(): void {
		// The ETag another plugin exposed is kept as it wrote it, not added again; the cursor header is still added.
		$this->assertSame( array( 'Link', 'etag', 'X-BN-Next-Cursor', 'Retry-After' ), ( new Router() )->expose_response_headers( array( 'Link', 'etag' ) ) );
	}

	public function test_exposes_the_cursor_header(): void {
		$headers = ( new Router() )->expose_response_headers( array( 'Link' ) );

		$this->assertContains( 'X-BN-Next-Cursor', $headers );
	}

	public function test_exposes_retry_after(): void {
		// A throttled web client (429) reads how long to wait; without this the browser hides it.
		$this->assertContains( 'Retry-After', ( new Router() )->expose_response_headers( array() ) );
	}

	public function test_does_not_duplicate_a_cursor_header_another_plugin_exposed(): void {
		$this->assertSame( array( 'x-bn-next-cursor', 'ETag', 'Retry-After' ), ( new Router() )->expose_response_headers( array( 'x-bn-next-cursor' ) ) );
	}
}
