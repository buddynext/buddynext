<?php
/**
 * Tests for the BuddyNext template loader.
 *
 * @package BuddyNext\Tests\Core
 */

declare( strict_types=1 );

namespace BuddyNext\Tests\Core;

use BuddyNext\Core\TemplateLoader;

/**
 * Verifies template resolution and rendering.
 *
 * @covers \BuddyNext\Core\TemplateLoader
 */
class TemplateLoaderTest extends \WP_UnitTestCase {

	/**
	 * System under test.
	 *
	 * @var TemplateLoader
	 */
	private TemplateLoader $loader;

	/**
	 * Temporary directory for test templates.
	 *
	 * @var string
	 */
	private string $tmp_dir;

	/**
	 * Set up the test environment.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->loader  = new TemplateLoader();
		$this->tmp_dir = sys_get_temp_dir() . '/bn_template_test_' . uniqid( '', true );
		mkdir( $this->tmp_dir, 0755, true );
	}

	/**
	 * Clean up temporary files.
	 */
	public function tear_down(): void {
		parent::tear_down();
		$this->rrmdir( $this->tmp_dir );
	}

	// ── locate() ──────────────────────────────────────────────────────────────

	/**
	 * locate() returns null when the template does not exist anywhere.
	 */
	public function test_locate_returns_null_for_missing_template(): void {
		$result = $this->loader->locate( 'nonexistent/template.php' );
		$this->assertNull( $result );
	}

	/**
	 * locate() returns the plugin path when the plugin template exists.
	 *
	 * Uses a test-only filename so we never collide with a shipped template —
	 * previously this overwrote then unlink()'d `templates/feed/home.php`,
	 * destroying the real production template on every test run.
	 */
	public function test_locate_finds_plugin_template(): void {
		$relative = '__phpunit-locate-plugin-template.php';
		$target   = BUDDYNEXT_DIR . 'templates/' . $relative;

		file_put_contents( $target, '<?php // test' );

		try {
			$result = $this->loader->locate( $relative );
			$this->assertSame( $target, $result );
		} finally {
			if ( file_exists( $target ) ) {
				unlink( $target );
			}
		}
	}

	/**
	 * locate() strips a leading slash from the relative path.
	 */
	public function test_locate_strips_leading_slash(): void {
		// No template exists — just verify no error and returns null.
		$result = $this->loader->locate( '/nonexistent/file.php' );
		$this->assertNull( $result );
	}

	// ── render() ──────────────────────────────────────────────────────────────

	/**
	 * render() outputs no actual template content when the template does not exist.
	 *
	 * In WP_DEBUG mode a HTML comment is emitted; production outputs nothing.
	 * Either way, there should be no meaningful content beyond the debug comment.
	 */
	public function test_render_silent_for_missing_template(): void {
		ob_start();
		$this->loader->render( 'nonexistent/missing.php' );
		$output = ob_get_clean();
		// Strip any debug HTML comment — the meaningful assertion is that no
		// template content was produced.
		$stripped = preg_replace( '/<!--.*?-->/s', '', (string) $output );
		$this->assertSame( '', trim( (string) $stripped ) );
	}

	/**
	 * render() includes the template file and produces its output.
	 */
	public function test_render_includes_template_and_outputs_content(): void {
		$file = $this->tmp_dir . '/test.php';
		file_put_contents( $file, '<?php echo "hello from template"; ?>' );

		// Temporarily override the templates_dir via a filter.
		$loader = $this->make_loader_with_dir( $this->tmp_dir . '/' );

		ob_start();
		$loader->render( 'test.php' );
		$output = ob_get_clean();
		$this->assertSame( 'hello from template', $output );
	}

	/**
	 * render() passes variables into the template scope.
	 */
	public function test_render_passes_variables_to_template(): void {
		$file = $this->tmp_dir . '/vars.php';
		file_put_contents( $file, '<?php echo $greeting . " " . $name; ?>' );

		$loader = $this->make_loader_with_dir( $this->tmp_dir . '/' );

		ob_start();
		$loader->render(
			'vars.php',
			array(
				'greeting' => 'Hello',
				'name'     => 'World',
			)
		);
		$output = ob_get_clean();
		$this->assertSame( 'Hello World', $output );
	}

	/**
	 * render() fires buddynext_before_template before the template.
	 */
	public function test_render_fires_before_template_hook(): void {
		$file = $this->tmp_dir . '/hook.php';
		file_put_contents( $file, '<?php // empty ?>' );

		$loader = $this->make_loader_with_dir( $this->tmp_dir . '/' );
		$fired  = false;

		add_action(
			'buddynext_before_template',
			function () use ( &$fired ) {
				$fired = true;
			}
		);

		$loader->render( 'hook.php' );
		$this->assertTrue( $fired );
	}

	/**
	 * render() fires buddynext_after_template after the template.
	 */
	public function test_render_fires_after_template_hook(): void {
		$file = $this->tmp_dir . '/hook-after.php';
		file_put_contents( $file, '<?php // empty ?>' );

		$loader = $this->make_loader_with_dir( $this->tmp_dir . '/' );
		$fired  = false;

		add_action(
			'buddynext_after_template',
			function () use ( &$fired ) {
				$fired = true;
			}
		);

		$loader->render( 'hook-after.php' );
		$this->assertTrue( $fired );
	}

	/**
	 * render() runs its output through the buddynext_template_html filter when a
	 * callback is attached, so a plugin can transform a template's HTML without
	 * copying it. The filter receives the relative identifier + absolute path.
	 */
	public function test_render_applies_output_filter_when_hooked(): void {
		$file = $this->tmp_dir . '/filterable.php';
		file_put_contents( $file, '<?php echo "raw"; ?>' );

		$loader   = $this->make_loader_with_dir( $this->tmp_dir . '/' );
		$seen_rel = '';
		add_filter(
			'buddynext_template_html',
			function ( string $html, string $relative ) use ( &$seen_rel ): string {
				$seen_rel = $relative;
				return $html . ' + filtered';
			},
			10,
			2
		);

		ob_start();
		$loader->render( 'filterable.php' );
		$output = ob_get_clean();

		$this->assertSame( 'raw + filtered', $output );
		$this->assertSame( 'filterable.php', $seen_rel, 'filter receives the relative identifier' );
	}

	/**
	 * Markup a subscriber returns through a *_html extension filter is passed
	 * through one kses allow-list: script and inline handlers are stripped while
	 * Interactivity directives, classes and inline SVG survive. Covers the
	 * buddynext_template_html seam end to end and asserts every template-part
	 * seam wraps its filter result in the same sanitizer.
	 */
	public function test_filtered_html_seams_strip_script_and_keep_directives(): void {
		$payload = '<span class="bn-x" data-wp-on--click="actions.go" data-wp-bind--hidden="!state.on" onclick="alert(1)">ok'
			. '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M0 0h24"></path></svg></span><script>alert(2)</script>';

		file_put_contents( $this->tmp_dir . '/seam.php', '<?php echo "<p>body</p>"; ?>' );
		$loader = $this->make_loader_with_dir( $this->tmp_dir . '/' );
		add_filter( 'buddynext_template_html', static fn( string $html ): string => $html . $payload );

		ob_start();
		$loader->render( 'seam.php' );
		$output = (string) ob_get_clean();

		$this->assertStringNotContainsString( '<script', $output );
		$this->assertStringNotContainsString( 'onclick', $output );
		$this->assertStringContainsString( '<p>body</p>', $output );
		$this->assertStringContainsString( 'class="bn-x"', $output );
		$this->assertStringContainsString( 'data-wp-on--click="actions.go"', $output );
		$this->assertStringContainsString( 'data-wp-bind--hidden="!state.on"', $output );
		$this->assertStringContainsString( '<path d="M0 0h24"></path></svg>', $output );

		$form = buddynext_kses_filtered_html(
			'<form action="https://evil.example/steal" method="post"><input type="password" name="pw" value="x"><input type="text" name="q"></form>'
			. '<form action="' . esc_url( home_url( '/rsvp/' ) ) . '" method="post"></form><form action="/local/"></form>'
		);
		$this->assertStringNotContainsString( 'evil.example', $form, 'A form may not post off-site.' );
		$this->assertStringNotContainsString( 'type="password"', $form, 'No field may ask for a password.' );
		$this->assertStringContainsString( 'name="q"', $form );
		$this->assertStringContainsString( 'action="' . esc_url( home_url( '/rsvp/' ) ) . '"', $form );
		$this->assertStringContainsString( 'action="/local/"', $form );
		foreach ( array( '/\\\\evil.example/x', 'https:/\\\\evil.example/x', '//evil.example/x', ' //evil.example/x', 'https://evil.example/x' ) as $sneaky ) {
			$out = buddynext_kses_filtered_html( '<form action="' . esc_attr( $sneaky ) . '"></form>' );
			$this->assertStringNotContainsString( 'evil.example', $out, "Off-site action kept: $sneaky" );
		}
		$this->assertStringNotContainsString(
			'evil.example',
			buddynext_kses_filtered_html( '<svg><textarea><p><form action="https://evil.example/x"></form></textarea></svg>' ),
			'A form hidden in svg textarea is still checked.'
		);
		$this->assertStringNotContainsString( 'formaction', buddynext_kses_filtered_html( '<button formaction="https://evil.example/">Go</button>' ) );
		$this->assertStringNotContainsString(
			'data-wp-bind--action',
			buddynext_kses_filtered_html( '<form data-wp-bind--action="state.u"></form><button data-wp-bind--formaction="state.u">Go</button>' )
		);

		$seams = array(
			'parts/member-card.php'                    => array( 'buddynext_avatar_overlay_html', 'buddynext_member_card_meta_html' ),
			'parts/space-members-body.php'             => array( 'buddynext_member_card_meta_html' ),
			'parts/profile-hero.php'                   => array( 'buddynext_avatar_overlay_html', 'buddynext_profile_hero_badges_html' ),
			'parts/search-result-section-members.php'  => array( 'buddynext_search_member_meta_html' ),
			'parts/post-body.php'                      => array( 'buddynext_render_post_body_' ),
			'parts/post-byline.php'                    => array( 'buddynext_post_byline_meta_html' ),
		);
		foreach ( $seams as $file => $hooks ) {
			$source = (string) file_get_contents( BUDDYNEXT_DIR . 'templates/' . $file );
			foreach ( $hooks as $hook ) {
				$applied   = preg_match_all( "/apply_filters\\(\\s*'{$hook}/", $source );
				$sanitized = preg_match_all( "/buddynext_kses_filtered_html\\(\\s*\\(string\\) apply_filters\\(\\s*'{$hook}/", $source );
				$this->assertGreaterThan( 0, $applied, "{$file} no longer applies {$hook}" );
				$this->assertSame( $applied, $sanitized, "{$file}: every {$hook} result must pass through buddynext_kses_filtered_html()" );
			}
		}
	}

	/**
	 * A template's own password field survives an add-on's change to that template;
	 * one the add-on brings is still neutralised, and an off-site form loses its action.
	 */
	public function test_filtered_template_keeps_its_own_password_field(): void {
		file_put_contents( $this->tmp_dir . '/login.php', '<form action="/login/"><input type="password" id="own" name="pwd" required></form>' );
		$loader = $this->make_loader_with_dir( $this->tmp_dir . '/' );
		add_filter(
			'buddynext_template_html',
			static fn( string $html ): string => str_replace( 'required', 'required placeholder="Hi"', $html )
				. '<form action="https://evil.example/x"><input type="password" id="theirs"><input type="password" id="own" name="copy"></form>'
		);

		$output = $loader->capture( 'login.php' );

		$this->assertSame( 1, substr_count( $output, 'type="password"' ), 'Only the template\'s own field asks for a password.' );
		$this->assertMatchesRegularExpression( '/<input(?=[^>]*type="password")(?=[^>]*name="pwd")[^>]*placeholder="Hi"/', $output );
		$this->assertStringNotContainsString( 'evil.example', $output );

		// A copy placed before the template's field: another name never gets the type, an exact copy leaves both hidden.
		foreach ( array( 'copy' => 1, 'pwd' => 0 ) as $name => $boxes ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			remove_all_filters( 'buddynext_template_html' );
			add_filter( 'buddynext_template_html', static fn( string $html ): string => '<input type="password" id="own" name="' . $name . '">' . $html );
			$output = $loader->capture( 'login.php' );
			$this->assertSame( $boxes, substr_count( $output, 'type="password"' ) );
			$this->assertDoesNotMatchRegularExpression( '/<input(?=[^>]*type="password")(?=[^>]*name="copy")/', $output );
		}
	}

	/**
	 * With no buddynext_template_html callback attached, the render path is
	 * unbuffered and the output is exactly the template's own markup — no double
	 * output, no buffer leak. Guards the has_filter() fast-path.
	 */
	public function test_render_output_unchanged_without_filter(): void {
		$file = $this->tmp_dir . '/plain.php';
		file_put_contents( $file, '<?php echo "plain output"; ?>' );

		$loader = $this->make_loader_with_dir( $this->tmp_dir . '/' );

		ob_start();
		$loader->render( 'plain.php' );
		$this->assertSame( 'plain output', ob_get_clean() );
	}

	// ── capture() ─────────────────────────────────────────────────────────────

	/**
	 * capture() returns the template output as a string.
	 */
	public function test_capture_returns_template_output_as_string(): void {
		$file = $this->tmp_dir . '/capture.php';
		file_put_contents( $file, '<?php echo "captured"; ?>' );

		$loader = $this->make_loader_with_dir( $this->tmp_dir . '/' );
		$result = $loader->capture( 'capture.php' );
		$this->assertSame( 'captured', $result );
	}

	/**
	 * capture() returns no meaningful content when the template does not exist.
	 *
	 * WP_DEBUG may emit a HTML comment; strip it and verify no template output.
	 */
	public function test_capture_returns_empty_string_for_missing_template(): void {
		$result   = $this->loader->capture( 'nonexistent/missing.php' );
		$stripped = preg_replace( '/<!--.*?-->/s', '', $result );
		$this->assertSame( '', trim( (string) $stripped ) );
	}

	// ── Helpers ───────────────────────────────────────────────────────────────

	/**
	 * Create a TemplateLoader whose default templates directory points to $dir.
	 *
	 * Uses a reflection trick to override the private property.
	 *
	 * @param string $dir Absolute path with trailing slash.
	 * @return TemplateLoader
	 */
	private function make_loader_with_dir( string $dir ): TemplateLoader {
		$loader    = new TemplateLoader();
		$reflector = new \ReflectionObject( $loader );
		$prop      = $reflector->getProperty( 'templates_dir' );
		$prop->setValue( $loader, $dir );
		return $loader;
	}

	/**
	 * Recursively remove a directory.
	 *
	 * @param string $dir Path to remove.
	 * @return void
	 */
	private function rrmdir( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $items as $item ) {
			$item->isDir() ? rmdir( $item->getRealPath() ) : unlink( $item->getRealPath() );
		}
		rmdir( $dir );
	}
}
