<?php
/**
 * A video attached in a chat message keeps the poster the browser captured.
 *
 * @package BuddyNext\Tests\Bridges
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Bridges;

use BuddyNext\Bridges\WPMediaVerseBridge;

/**
 * @covers \BuddyNext\Bridges\WPMediaVerseBridge::stage_chat_poster
 */
class ChatVideoPosterTest extends \WP_UnitTestCase {

	/**
	 * Fake poster service: records the media ids it was asked to stage a frame for.
	 *
	 * @var object
	 */
	private $poster;

	/**
	 * Install the fake engine services.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->poster = new class() {
			/**
			 * Media ids staged.
			 *
			 * @var int[]
			 */
			public $staged = array();

			/**
			 * Stage a captured frame.
			 *
			 * @param int    $id  Media id.
			 * @param string $tmp Temp file.
			 * @return string
			 */
			public function stage_client_frame( int $id, string $tmp ): string {
				$this->staged[] = $id;
				return $tmp;
			}
		};
		$repo         = new class() {
			/**
			 * No poster made yet.
			 *
			 * @param int    $id  Media id.
			 * @param string $key Field.
			 * @return string
			 */
			public function get_raw( int $id, string $key ): string {
				unset( $id, $key );
				return '';
			}
		};
		add_filter(
			'buddynext_media_service',
			fn( $resolved, $key ) => 'poster' === $key ? $this->poster : ( 'media_repository' === $key ? $repo : $resolved ),
			10,
			2
		);
	}

	/**
	 * Run the route filter for a request.
	 *
	 * @param string $route   Route.
	 * @param array  $data    Response data.
	 * @param bool   $with_file Whether the request carries a captured frame.
	 * @return void
	 */
	private function fire( string $route, array $data, bool $with_file ): void {
		$request = new \WP_REST_Request( 'POST', $route );
		if ( $with_file ) {
			$tmp = wp_tempnam( 'poster.jpg' );
			file_put_contents( $tmp, 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$request->set_file_params(
				array(
					'thumbnail' => array(
						'tmp_name' => $tmp,
						'error'    => 0,
					),
				)
			);
		}
		( new WPMediaVerseBridge() )->stage_chat_poster( new \WP_REST_Response( $data ), array(), $request );
	}

	/**
	 * The captured frame is staged for the media the chat route made.
	 */
	public function test_the_chat_upload_stages_the_captured_frame(): void {
		$this->fire( '/mvs/v1/messages/upload', array( 'media_id' => 77 ), true );
		$this->assertSame( array( 77 ), $this->poster->staged );
	}

	/**
	 * Nothing is staged without a frame, without a media id, or on another route.
	 */
	public function test_nothing_is_staged_without_a_frame_an_id_or_the_route(): void {
		$this->fire( '/mvs/v1/messages/upload', array( 'media_id' => 77 ), false );
		$this->fire( '/mvs/v1/messages/upload', array(), true );
		$this->fire( '/mvs/v1/media', array( 'media_id' => 77 ), true );
		$this->assertSame( array(), $this->poster->staged );
	}
}
