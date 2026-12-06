<?php // phpcs:disable Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.VariableComment.Missing -- concise, self-describing test methods.
/**
 * A link preview's title and description meet the same word lists as the post body; a hit drops them, never the post.
 *
 * @package BuddyNext\Tests\Feed
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Feed;

use BuddyNext\Core\Installer;
use BuddyNext\Feed\PostService;
use BuddyNext\Spaces\SpaceService;

class LinkPreviewBannedWordsTest extends \WP_UnitTestCase {

	private int $owner;
	private int $listed;
	private int $other;

	public function set_up(): void {
		parent::set_up();
		Installer::run();
		$this->owner = self::factory()->user->create();
		$spaces      = new SpaceService();
		foreach ( array( 'listed', 'other' ) as $prop ) {
			$this->{$prop} = (int) $spaces->create( $this->owner, array( 'name' => "Preview $prop", 'slug' => "preview-$prop-" . wp_rand( 1000, 99999 ), 'type' => 'open' ) );
		}
		update_space_meta( $this->listed, 'banned_words', 'zzspaceword' );
		update_option( 'buddynext_banned_words', 'zzsiteword' );
		add_filter( 'buddynext_rate_limit_exempt', '__return_true' );
	}

	public function tear_down(): void {
		delete_option( 'buddynext_banned_words' );
		remove_filter( 'buddynext_rate_limit_exempt', '__return_true' );
		parent::tear_down();
	}

	/** A composer post: the preview carries the signature /link-preview returned for it. */
	private function post( int $space_id, string $title, string $description, bool $signed = true ) {
		$url  = 'https://example.com/a-' . wp_rand();
		$meta = array( 'title' => $title, 'description' => $description, 'thumbnail' => 'https://example.com/pic.jpg' );
		if ( $signed ) {
			$meta['sig'] = PostService::preview_signature( $url, $meta );
		}
		return ( new PostService() )->create(
			$this->owner,
			array(
				'type'      => 'link',
				'content'   => 'Worth a read ' . wp_rand(),
				'privacy'   => 'public',
				'space_id'  => $space_id,
				'link_url'  => $url,
				'link_meta' => $meta,
			)
		);
	}

	public function test_link_preview_endpoint_signs_what_it_resolved(): void {
		wp_set_current_user( $this->owner );
		$page = static fn() => array( 'response' => array( 'code' => 200, 'message' => 'OK' ), 'headers' => array( 'content-type' => 'text/html' ), 'body' => '<html><head><meta property="og:title" content="Page title"></head></html>', 'cookies' => array(), 'filename' => null );
		add_filter( 'pre_http_request', $page );
		$request = new \WP_REST_Request( 'GET', '/buddynext/v1/link-preview' );
		$request->set_param( 'url', 'https://example.com/signed' );
		$data = rest_get_server()->dispatch( $request )->get_data();
		remove_filter( 'pre_http_request', $page );
		$this->assertSame( PostService::preview_signature( 'https://example.com/signed', $data ), $data['sig'] ?? null );
	}

	public function test_a_signed_title_with_markup_and_odd_spacing_still_matches(): void {
		$id = $this->post( 0, "Tom &amp; Jerry <b>live</b>  50%20 off\n", ' Caf\u{e9} "quoted" ' );
		$this->assertNotSame( '', $this->preview( $id )['title'] ?? '', 'Normalising the stored text broke the signature.' );
	}

	public function test_unsigned_preview_text_on_a_link_is_never_stored(): void {
		$seen  = array();
		$check = static function ( $verdict, $user_id, $content ) use ( &$seen ) {
			$seen[] = (string) $content;
			return $verdict;
		};
		add_filter( 'buddynext_safeguard_check', $check, 10, 3 );
		$forged = $this->post( 0, 'a zzforged title', 'typed by a client', false );
		$meta   = array( 'title' => 'a zzforged title', 'description' => '', 'thumbnail' => '' );
		$meta['sig'] = PostService::preview_signature( 'https://example.com/other', $meta );
		$moved  = ( new PostService() )->create( $this->owner, array( 'type' => 'link', 'content' => 'Moved ' . wp_rand(), 'privacy' => 'public', 'link_url' => 'https://example.com/b-' . wp_rand(), 'link_meta' => $meta ) );
		remove_filter( 'buddynext_safeguard_check', $check, 10 );

		foreach ( array( $forged, $moved ) as $id ) {
			$this->assertIsInt( $id );
			$this->assertSame( array(), $this->preview( $id ), 'Client-typed preview text was stored.' );
		}
		$this->assertSame( array(), array_values( array_filter( $seen, static fn( $c ) => str_contains( $c, 'zzforged' ) ) ), 'Unstored text was scanned.' );
	}

	public function test_typed_preview_text_without_a_link_meets_the_whole_safeguard_chain(): void {
		$seen  = array();
		$check = static function ( $verdict, $user_id, $content ) use ( &$seen ) {
			$seen[] = (string) $content;
			return str_contains( (string) $content, 'zzchainword' ) ? new \WP_Error( 'chain', 'no', array( 'status' => 422 ) ) : $verdict;
		};
		add_filter( 'buddynext_safeguard_check', $check, 10, 3 );
		$result = ( new PostService() )->create( $this->owner, array( 'type' => 'text', 'content' => 'Plain body ' . wp_rand(), 'privacy' => 'public', 'link_meta' => array( 'title' => 'a zzchainword title' ) ) );
		remove_filter( 'buddynext_safeguard_check', $check, 10 );

		$this->assertNotEmpty( array_filter( $seen, static fn( $c ) => str_contains( $c, 'zzchainword' ) ), 'The chain never saw member-typed text.' );
		$this->assertWPError( $result, 'A chain block on member-typed text published.' );
	}

	private function preview( int $id ): array {
		return (array) ( ( new PostService() )->get( $id )['link_meta'] ?? array() );
	}

	private function assert_published_without_preview_text( $id, string $message ): void {
		$this->assertIsInt( $id, $message . ' The post was refused.' );
		$meta = $this->preview( $id );
		$this->assertSame( '', (string) ( $meta['title'] ?? '' ), $message . ' The title stayed.' );
		$this->assertSame( '', (string) ( $meta['description'] ?? '' ), $message . ' The description stayed.' );
		$this->assertSame( 'https://example.com/pic.jpg', (string) ( $meta['thumbnail'] ?? '' ), $message . ' The thumbnail was dropped.' );
		$this->assertStringStartsWith( 'https://example.com/a-', (string) ( ( new PostService() )->get( $id )['link_url'] ?? '' ), $message . ' The link was dropped.' );
	}

	public function test_a_site_list_hit_in_the_preview_publishes_the_post_without_the_preview_text(): void {
		foreach ( array( array( 'a zzsiteword title', 'fine' ), array( 'fine', 'a zzsiteword description' ) ) as $preview ) {
			$this->assert_published_without_preview_text( $this->post( 0, $preview[0], $preview[1] ), 'Site list.' );
		}
	}

	public function test_a_space_list_hit_drops_the_preview_text_in_that_space_only(): void {
		$this->assert_published_without_preview_text( $this->post( $this->listed, 'fine', 'a zzspaceword description' ), 'Space list.' );
		$this->assertSame( 'a zzspaceword description', $this->preview( $this->post( $this->other, 'fine', 'a zzspaceword description' ) )['description'] ?? '', 'Another Space inherited the list.' );
		$this->assertSame( 'a zzspaceword title', $this->preview( $this->post( 0, 'a zzspaceword title', 'fine' ) )['title'] ?? '', 'The site feed inherited a Space list.' );
	}

	public function test_a_banned_word_in_the_body_still_refuses_the_post(): void {
		$result = ( new PostService() )->create( $this->owner, array( 'type' => 'text', 'content' => 'a zzsiteword body', 'privacy' => 'public' ) );
		$this->assertWPError( $result );
	}

	public function test_the_queued_scrape_drops_a_banned_page_title_too(): void {
		$id = ( new PostService() )->create( $this->owner, array( 'type' => 'link', 'content' => 'Scraped ' . wp_rand(), 'privacy' => 'public', 'space_id' => $this->listed, 'link_url' => 'https://example.com/s-' . wp_rand() ) );
		$this->assertIsInt( $id );
		$page = static fn() => array( 'response' => array( 'code' => 200, 'message' => 'OK' ), 'headers' => array( 'content-type' => 'text/html' ), 'body' => '<html><head><meta property="og:title" content="a zzspaceword page"><meta property="og:description" content="fine"><meta property="og:image" content="https://example.com/pic.jpg"></head></html>', 'cookies' => array(), 'filename' => null );
		add_filter( 'pre_http_request', $page );
		PostService::resolve_link_meta( $id );
		remove_filter( 'pre_http_request', $page );
		$meta = $this->preview( $id );
		$this->assertSame( 'https://example.com/pic.jpg', (string) ( $meta['thumbnail'] ?? '' ), 'The scrape did not run.' );
		$this->assertSame( '', (string) ( $meta['title'] ?? '' ), 'The scraped banned title stayed.' );
	}

	public function test_signed_and_scraped_preview_text_never_reaches_the_safeguard_filter_chain(): void {
		$seen  = array();
		$check = static function ( $verdict, $user_id, $content ) use ( &$seen ) {
			$seen[] = (string) $content;
			return str_contains( (string) $content, 'zzfilterword' ) ? new \WP_Error( 'strike', 'no' ) : $verdict;
		};
		add_filter( 'buddynext_safeguard_check', $check, 10, 3 );
		$id = $this->post( $this->listed, 'a zzfilterword page', 'fine' );
		$scraped = ( new PostService() )->create( $this->owner, array( 'type' => 'link', 'content' => 'Scraped ' . wp_rand(), 'privacy' => 'public', 'link_url' => 'https://example.com/f-' . wp_rand() ) );
		$page = static fn() => array( 'response' => array( 'code' => 200, 'message' => 'OK' ), 'headers' => array( 'content-type' => 'text/html' ), 'body' => '<html><head><meta property="og:title" content="a zzfilterword page"><meta property="og:image" content="https://example.com/pic.jpg"></head></html>', 'cookies' => array(), 'filename' => null );
		add_filter( 'pre_http_request', $page );
		PostService::resolve_link_meta( (int) $scraped );
		remove_filter( 'pre_http_request', $page );
		remove_filter( 'buddynext_safeguard_check', $check, 10 );

		$this->assertSame( array(), array_values( array_filter( $seen, static fn( $c ) => str_contains( $c, 'zzfilterword' ) ) ), 'A safeguard callback ran on preview text.' );
		$this->assertSame( 'a zzfilterword page', $this->preview( $id )['title'] ?? '', 'A filter verdict blanked the preview on create.' );
		$this->assertSame( 'a zzfilterword page', $this->preview( (int) $scraped )['title'] ?? '', 'A filter verdict blanked the scraped preview.' );
	}

	public function test_a_clean_preview_still_publishes_with_its_title(): void {
		$id = $this->post( $this->listed, 'A clean title', 'A clean description' );
		$this->assertIsInt( $id );
		$this->assertSame( 'A clean title', ( new PostService() )->get( $id )['link_meta']['title'] ?? '' );
	}
}
