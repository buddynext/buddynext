<?php
/**
 * A composer draft belongs to the place it was written.
 *
 * Runs the real draft functions from composer.js in node against a fake
 * localStorage, with draft payloads copied from the 1.3.0 save code.
 *
 * @package BuddyNext\Tests
 */

namespace BuddyNext\Tests\Feed;

class ComposerDraftContextTest extends \WP_UnitTestCase {

	/**
	 * Run a scenario; returns what each context restored.
	 *
	 * @param string $stored Legacy or new storage as JSON map key => value.
	 * @param string $save   JS run first, e.g. writing a draft.
	 * @return array<string,mixed>
	 */
	private function run_js( string $stored, string $save = '' ): array {
		$node = trim( (string) shell_exec( 'command -v node' ) );
		if ( '' === $node ) {
			$this->markTestSkipped( 'node is not available.' );
		}
		$js    = (string) file_get_contents( BUDDYNEXT_DIR . 'assets/js/feed/composer.js' );
		$start = (int) strpos( $js, 'function draftContext' );
		$code  = substr( $js, $start, (int) strpos( $js, 'function setDraftStatus' ) - $start );
		$script = "const m=new Map(Object.entries({$stored}));"
			. 'global.window={localStorage:{getItem:k=>m.has(k)?m.get(k):null,setItem:(k,v)=>m.set(k,String(v)),removeItem:k=>m.delete(k)}};'
			. $code . $save
			. 'const r=c=>{const d=readDraft(7,c);return d?d.content:null;};'
			. 'console.log(JSON.stringify({s7:r("space-7"),s8:r("space-8"),home:r("home"),profile:r("profile"),none:r(""),left:[...m.keys()]}));';
		$file = tempnam( sys_get_temp_dir(), 'bnd' );
		file_put_contents( $file, $script );
		$out = (string) shell_exec( escapeshellarg( $node ) . ' ' . escapeshellarg( $file ) . ' 2>&1' );
		unlink( $file );
		$data = json_decode( trim( $out ), true );
		$this->assertIsArray( $data, $out );
		return $data;
	}

	/** Payload exactly as 1.3.0 composer.js writes it: content, privacy, spaceId, savedAt. */
	private function legacy( int $space_id ): string {
		return wp_json_encode( array( 'bn_composer_draft_7' => wp_json_encode( array( 'content' => 'secret note', 'privacy' => 'private', 'spaceId' => $space_id, 'savedAt' => 1 ) ) ) );
	}

	public function test_legacy_space_draft_restores_only_in_that_space(): void {
		$r = $this->run_js( $this->legacy( 7 ), '' );
		$this->assertSame( 'secret note', $r['s7'] );
		$this->assertNull( $r['home'] );
		$this->assertNull( $r['s8'] );
		$this->assertNull( $r['profile'] );
	}

	public function test_legacy_space_draft_is_not_restored_on_home_and_survives_for_its_space(): void {
		$r = $this->run_js( $this->legacy( 7 ), 'readDraft(7,"home");' );
		$this->assertNull( $r['home'] );
		$this->assertSame( 'secret note', $r['s7'], 'Reading elsewhere does not lose it.' );
	}

	public function test_legacy_home_draft_restores_only_on_home(): void {
		$r = $this->run_js( $this->legacy( 0 ), 'readDraft(7,"profile");readDraft(7,"space-7");' );
		$this->assertSame( 'secret note', $r['home'] );
		$this->assertNull( $r['s7'] );
		$this->assertNull( $r['profile'] );
	}

	public function test_legacy_draft_restores_once(): void {
		$r = $this->run_js( $this->legacy( 7 ), 'readDraft(7,"space-7");' );
		$this->assertNotContains( 'bn_composer_draft_7', $r['left'], 'Moved to its context key.' );
	}

	public function test_shape_without_space_id_appears_nowhere_and_is_removed(): void {
		$r = $this->run_js( wp_json_encode( array( 'bn_composer_draft_7' => wp_json_encode( array( 'content' => 'x', 'privacy' => 'public' ) ) ) ), 'readDraft(7,"home");' );
		$this->assertNull( $r['home'] );
		$this->assertNull( $r['s7'] );
		$this->assertSame( array(), $r['left'] );
	}

	public function test_new_drafts_stay_in_their_own_context(): void {
		$r = $this->run_js( '{}', 'writeDraft(7,"space-7",{content:"A",privacy:"private",spaceId:7});writeDraft(7,"home",{content:"H",spaceId:0});' );
		$this->assertSame( 'A', $r['s7'] );
		$this->assertSame( 'H', $r['home'] );
		$this->assertNull( $r['s8'] );
		$this->assertNull( $r['profile'] );
	}

	public function test_unknown_context_fails_closed(): void {
		$r = $this->run_js( $this->legacy( 0 ), '' );
		$this->assertNull( $r['none'] );
	}
}
