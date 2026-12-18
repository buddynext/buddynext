<?php
/**
 * The admin toast takes the front-end shell's options object too.
 *
 * A partner plugin calling window.bnToast( msg, { tone: 'error' } ) in wp-admin got
 * bn-toast--[object Object] with role=status: grey and never announced. The admin
 * script now reads both shapes, like the front-end shell.
 *
 * Runs the real dialog script in node against a minimal DOM.
 *
 * @package BuddyNext\Tests\Admin
 */

namespace BuddyNext\Tests\Admin;

/**
 * Admin bnToast signatures.
 */
class AdminToastSignatureTest extends \WP_UnitTestCase {

	/**
	 * Show a toast with $args (JS argument list) and read its class, role and timer.
	 *
	 * @param string $args Arguments after the message, as JS.
	 * @return array{cls:string,role:string,timeout:mixed}
	 */
	private function toast( string $args ): array {
		$node = trim( (string) shell_exec( 'command -v node' ) );
		if ( '' === $node ) {
			$this->markTestSkipped( 'node is not available.' );
		}
		$shim   = 'function E(t){return{tagName:t,children:[],attrs:{},style:{},dataset:{},className:"",textContent:"",innerHTML:"",offsetWidth:0,'
			. 'setAttribute(k,v){this.attrs[k]=v;if(k==="class")this.className=v},getAttribute(k){return this.attrs[k]},removeAttribute(k){delete this.attrs[k]},'
			. 'appendChild(c){this.children.push(c);return c},insertBefore(c){this.children.push(c);return c},addEventListener(){},removeEventListener(){},'
			. 'focus(){},remove(){},contains(){return false},closest(){return null},querySelector(){return null},querySelectorAll(){return[]},'
			. 'classList:{add(){},remove(){},contains(){return false}}}}'
			. 'global.document={createElement:E,body:E("body"),getElementById(){return null},addEventListener(){},removeEventListener(){},readyState:"complete",activeElement:null,querySelector(){return null},querySelectorAll(){return[]}};'
			. 'global.window=global;global.wp={i18n:{__:s=>s}};let lastMs=null;global.setTimeout=(f,ms)=>{if(ms>=1000)lastMs=ms;return 0};'
			. 'function find(n,c){const cls=String(n.className||n.attrs&&n.attrs["class"]||"");if(cls.split(" ").includes(c))return n;for(const k of n.children||[]){const f=find(k,c);if(f)return f}return null}';
		$script = $shim . (string) file_get_contents( BUDDYNEXT_DIR . 'assets/js/admin/bn-admin-dialogs.js' ) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the real script under test.
			. "\nwindow.bnToast('Could not save'{$args});const t=find(document.body,'bn-toast');"
			. 'console.log(JSON.stringify({cls:String(t.className||t.attrs["class"]),role:t.attrs.role,timeout:lastMs}));';
		$file   = tempnam( sys_get_temp_dir(), 'bnt' );
		file_put_contents( $file, $script ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- temp runner.
		$out = (string) shell_exec( escapeshellarg( $node ) . ' ' . escapeshellarg( $file ) . ' 2>&1' );
		unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- temp runner.
		$data = json_decode( trim( $out ), true );
		$this->assertIsArray( $data, $out );
		return $data;
	}

	/**
	 * The front-end options object makes an announced error toast.
	 *
	 * @return void
	 */
	public function test_options_object_error_is_an_alert(): void {
		$t = $this->toast( ", { tone: 'error' }" );
		$this->assertStringContainsString( 'bn-toast--error', $t['cls'] );
		$this->assertStringNotContainsString( 'object', $t['cls'] );
		$this->assertSame( 'alert', $t['role'] );
	}

	/**
	 * Front-end tone names map to the admin's: danger is an error, warn a warning.
	 *
	 * @return void
	 */
	public function test_front_end_tone_names_map(): void {
		$this->assertStringContainsString( 'bn-toast--error', $this->toast( ", { type: 'danger' }" )['cls'] );
		$this->assertStringContainsString( 'bn-toast--warning', $this->toast( ", 'warn'" )['cls'] );
		$this->assertSame( 3000, $this->toast( ", { tone: 'success', timeout: 3000 }" )['timeout'] );
	}

	/**
	 * The older positional call still works.
	 *
	 * @return void
	 */
	public function test_positional_call_still_works(): void {
		$t = $this->toast( ", 'success', 2500" );
		$this->assertStringContainsString( 'bn-toast--success', $t['cls'] );
		$this->assertSame( 'status', $t['role'] );
		$this->assertSame( 2500, $t['timeout'] );
	}
}
