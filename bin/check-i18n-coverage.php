<?php
/**
 * I18n coverage gate: every shipped locale must answer every string in the .pot.
 *
 * A .po with an empty or fuzzy msgstr falls back to English, so a member in that
 * language sees a half-translated screen. msgfmt is the authority on what counts
 * as translated (multi-line msgstr and plural forms included); fuzzy is not
 * translated because gettext does not use it.
 *
 * Each .po is measured AFTER an in-memory-equivalent msgmerge against the current
 * .pot (a temp file, the shipped .po is never written), the same merge bin/i18n.sh
 * runs. Counting the .po as it stands let a catalogue that was never merged report
 * 100% while every string added since was missing.
 *
 * The floor lives in .i18n-coverage.json ({"floor_percent": 100}). Lower it only
 * on purpose, in the commit that explains why.
 *
 * Usage: php bin/check-i18n-coverage.php [plugin-dir]
 *
 * @package BuddyNext
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions, WordPress.Security.EscapeOutput, WordPress.WP.GlobalVariablesOverride -- CLI gate: no WordPress bootstrap, terminal output.

$root   = rtrim( $argv[1] ?? dirname( __DIR__ ), '/' );
$domain = basename( $root );
$floor  = 100;
$cfg    = $root . '/.i18n-coverage.json';
if ( is_readable( $cfg ) ) {
	$floor = (float) ( json_decode( (string) file_get_contents( $cfg ), true )['floor_percent'] ?? 100 );
}

$pos = glob( "{$root}/languages/{$domain}-*.po" ) ?: array();
if ( ! $pos ) {
	fwrite( STDERR, "FAIL: no {$domain}-*.po catalogues found in {$root}/languages.\n" );
	exit( 1 );
}

$failed = false;
echo "==> i18n coverage ({$domain}), floor {$floor}%\n";
foreach ( $pos as $po ) {
	$locale = substr( basename( $po, '.po' ), strlen( $domain ) + 1 );
	$tmp    = tempnam( sys_get_temp_dir(), 'bnpo' );
	$pot    = "{$root}/languages/{$domain}.pot";
	shell_exec( 'msgmerge --quiet --no-fuzzy-matching --no-wrap -o ' . escapeshellarg( $tmp ) . ' ' . escapeshellarg( $po ) . ' ' . escapeshellarg( $pot ) . ' 2>&1' );
	$out    = (string) shell_exec( 'msgfmt --statistics -o /dev/null ' . escapeshellarg( $tmp ) . ' 2>&1' );
	unlink( $tmp );
	$count  = static function ( string $label ) use ( $out ): int {
		return preg_match( '/(\d+) ' . $label . '/', $out, $m ) ? (int) $m[1] : 0;
	};
	$done   = $count( 'translated' );
	$fuzzy  = $count( 'fuzzy' );
	$empty  = $count( 'untranslated' );
	$total  = $done + $fuzzy + $empty;
	$pct    = $total ? 100 * $done / $total : 0;
	$ok     = $pct >= $floor;
	$failed = $failed || ! $ok;
	printf( "%s %-6s %5d / %d  (%.1f%%)  untranslated %d, fuzzy %d\n", $ok ? '    ' : 'FAIL', $locale, $done, $total, $pct, $empty, $fuzzy );
}

if ( $failed ) {
	fwrite( STDERR, "\ni18n coverage below the floor: fill the empty and fuzzy msgstr, then run bin/i18n.sh.\n" );
	exit( 1 );
}
echo "    every locale is at or above the floor.\n";
