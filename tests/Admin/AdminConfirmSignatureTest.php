<?php
/**
 * The admin confirm dialog takes the front-end shell's bnConfirm keys too.
 *
 * Learnomy's lrnConfirm (and any add-on following the documented shell signature)
 * calls window.bnConfirm( { title, body, tone, confirmLabel } ). In wp-admin that is
 * assets/js/admin/bn-admin-dialogs.js, which read only message / okLabel: the course
 * Publish confirm showed "Please confirm" over an empty body (card 10611345681).
 *
 * Runs the real dialog script in node against a minimal DOM.
 *
 * @package BuddyNext\Tests\Admin
 */

namespace BuddyNext\Tests\Admin;

/**
 * Admin bnConfirm option keys.
 */
class AdminConfirmSignatureTest extends \WP_UnitTestCase {

	/**
	 * Open the dialog with $opts (a JS object literal) and read what it shows.
	 *
	 * @param string $opts Options as a JS object literal.
	 * @return array{body:string,ok:string,cls:string}
	 */
	private function open( string $opts ): array {
		$node = trim( (string) shell_exec( 'command -v node' ) );
		if ( '' === $node ) {
			$this->markTestSkipped( 'node is not available.' );
		}
		$shim   = 'function E(t){return{tagName:t,children:[],attrs:{},style:{},dataset:{},className:"",textContent:"",innerHTML:"",'
			. 'setAttribute(k,v){this.attrs[k]=v},getAttribute(k){return this.attrs[k]},removeAttribute(k){delete this.attrs[k]},'
			. 'appendChild(c){this.children.push(c);return c},insertBefore(c){this.children.push(c);return c},addEventListener(){},removeEventListener(){},'
			. 'focus(){},remove(){},contains(){return false},closest(){return null},querySelector(){return null},querySelectorAll(){return[]},'
			. 'classList:{add(){},remove(){},contains(){return false}}}}'
			. 'global.document={createElement:E,body:E("body"),getElementById(){return null},addEventListener(){},removeEventListener(){},readyState:"complete",activeElement:null,querySelector(){return null},querySelectorAll(){return[]}};'
			. 'global.window=global;global.wp={i18n:{__:s=>s}};global.setTimeout=()=>0;'
			. 'function find(n,c){if(n.className&&String(n.className).split(" ").includes(c))return n;for(const k of n.children||[]){const f=find(k,c);if(f)return f}return null}';
		$script = $shim . (string) file_get_contents( BUDDYNEXT_DIR . 'assets/js/admin/bn-admin-dialogs.js' )
			. "\nwindow.bnConfirm({$opts});const b=document.body;"
			. 'console.log(JSON.stringify({body:find(b,"bn-dialog__body").textContent,ok:find(b,"bn-dialog__ok").textContent,cls:find(b,"bn-dialog").className}));';
		$file   = tempnam( sys_get_temp_dir(), 'bnc' );
		file_put_contents( $file, $script );
		$out = (string) shell_exec( escapeshellarg( $node ) . ' ' . escapeshellarg( $file ) . ' 2>&1' );
		unlink( $file );
		$data = json_decode( trim( $out ), true );
		$this->assertIsArray( $data, $out );
		return $data;
	}

	/**
	 * The shell's keys reach the dialog.
	 *
	 * @return void
	 */
	public function test_shell_keys_fill_the_dialog(): void {
		$d = $this->open( "{title:'Publish this course?',body:'It goes live for students now.',confirmLabel:'Publish',tone:'default'}" );
		$this->assertSame( 'It goes live for students now.', $d['body'], 'The body text was dropped.' );
		$this->assertSame( 'Publish', $d['ok'] );
		$this->assertStringContainsString( 'bn-dialog--neutral', $d['cls'] );
	}

	/**
	 * The admin dialog's own keys still work.
	 *
	 * @return void
	 */
	public function test_admin_keys_still_work(): void {
		$d = $this->open( "{title:'Reset',message:'Settings go back to defaults.',okLabel:'Reset',tone:'danger'}" );
		$this->assertSame( 'Settings go back to defaults.', $d['body'] );
		$this->assertSame( 'Reset', $d['ok'] );
		$this->assertStringContainsString( 'bn-dialog--danger', $d['cls'] );
	}
}
