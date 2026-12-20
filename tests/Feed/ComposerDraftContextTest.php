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

	/**
	 * Evaluate a JS expression against the real draft helpers; returns its JSON value.
	 *
	 * @param string $expr Expression.
	 * @return mixed
	 */
	private function js( string $expr ) {
		$node = trim( (string) shell_exec( 'command -v node' ) );
		if ( '' === $node ) {
			$this->markTestSkipped( 'node is not available.' );
		}
		$js    = (string) file_get_contents( BUDDYNEXT_DIR . 'assets/js/feed/composer.js' );
		$start = (int) strpos( $js, 'function draftContext' );
		$code  = substr( $js, $start, (int) strpos( $js, 'function setDraftStatus' ) - $start );
		$file  = tempnam( sys_get_temp_dir(), 'bnd' );
		file_put_contents( $file, 'global.window={localStorage:{getItem:()=>null,setItem:()=>{},removeItem:()=>{}}};' . $code . 'console.log(JSON.stringify(' . $expr . '));' );
		$out = trim( (string) shell_exec( escapeshellarg( $node ) . ' ' . escapeshellarg( $file ) . ' 2>&1' ) );
		unlink( $file );
		return json_decode( $out, true );
	}

	public function test_site_slot_restores_only_where_it_was_written(): void {
		$this->assertSame(
			array( true, false, true, true, false, false ),
			$this->js( '[slotFits({content:"a",spaceId:7},"space-7"),slotFits({content:"a",spaceId:7},"home"),slotFits({content:"a",spaceId:0},"home"),slotFits({content:"a",spaceId:0},"profile"),slotFits({content:"a",spaceId:0},"space-7"),slotFits({content:" ",spaceId:0},"home")]' )
		);
	}

	public function test_site_slot_wins_over_a_synced_local_copy(): void {
		$r = $this->js( 'pickDraft({content:"old",synced:true,savedAt:5},{content:"app",spaceId:0,savedAt:1},"home")' );
		$this->assertSame( 'app', $r['draft']['content'] );
		$this->assertTrue( $r['store'] );
	}

	public function test_empty_slot_drops_a_copy_the_site_had(): void {
		$r = $this->js( 'pickDraft({content:"posted elsewhere",synced:true,savedAt:5},{},"home")' );
		$this->assertNull( $r['draft'] );
		$this->assertTrue( $r['drop'] );
	}

	public function test_offline_copy_survives_and_is_pushed(): void {
		$r = $this->js( '[pickDraft({content:"offline",savedAt:9},{},"home"),pickDraft({content:"offline",savedAt:9},{content:"older",spaceId:0,savedAt:3},"home"),pickDraft({content:"offline",savedAt:2},{content:"newer",spaceId:0,savedAt:3},"home")]' );
		$this->assertSame( 'offline', $r[0]['draft']['content'] );
		$this->assertTrue( $r[0]['push'] );
		$this->assertSame( 'offline', $r[1]['draft']['content'] );
		$this->assertSame( 'newer', $r[2]['draft']['content'], 'An older offline copy loses to the site.' );
	}

	public function test_slot_for_another_place_leaves_this_copy_alone(): void {
		$r = $this->js( '[pickDraft({content:"home text",synced:true,savedAt:1},{content:"space text",spaceId:7,savedAt:9},"home"),pickDraft(null,{content:"space text",spaceId:7},"home")]' );
		$this->assertSame( 'home text', $r[0]['draft']['content'] );
		$this->assertArrayNotHasKey( 'drop', $r[0] );
		$this->assertNull( $r[1]['draft'] );
	}
}
