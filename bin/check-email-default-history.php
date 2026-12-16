<?php
/**
 * Every email wording a release ever seeded is a known default.
 *
 * An untouched template a site stored at install goes live again only if the cleanup
 * (EmailDefaults::refresh_unedited()) recognises its wording, so every subject, preheader and
 * body seeded by any release tag must be the current default or listed as an earlier wording
 * (Installer::email_default_history(), Installer::retired_email_defaults(), a renamed type's
 * defaults, or an add-on's on buddynext_email_default_history). Reads the seed list
 * (Installer.php) and the Email Templates catalogue (EmailEditor.php, stored through wpautop())
 * at each tag from git.
 *
 * Usage (WordPress loaded, from the plugin directory):
 *   wp eval-file bin/check-email-default-history.php
 *
 * Exits 1 and lists each wording that is not known.
 *
 * @package BuddyNext
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions, WordPress.Security.EscapeOutput, Squiz.PHP.Eval.Discouraged -- CLI dev check; eval() only reads PHP string literals from this repository's own history.

$bn_root = dirname( __DIR__ );
$bn_tags = array_filter(
	explode( "\n", (string) shell_exec( 'git -C ' . escapeshellarg( $bn_root ) . ' tag --list "v*" --sort=v:refname' ) ),
	static fn( string $tag ): bool => '' !== $tag && version_compare( ltrim( preg_replace( '/-.*$/', '', $tag ), 'v' ), '1.3.2', '<=' )
);

/**
 * A PHP string literal token's value, or null.
 *
 * @param mixed $token Token.
 * @return string|null
 */
$bn_literal = static function ( $token ): ?string {
	return is_array( $token ) && T_CONSTANT_ENCAPSED_STRING === $token[0] ? (string) eval( 'return ' . $token[1] . ';' ) : null;
};

/**
 * Seeded rows in a file: 'type' => slug arrays (seed list) and slug => array( 'subject' ... ) (catalogue).
 *
 * @param string $src PHP source.
 * @return array<string, array<string,string>> type => field => value.
 */
$bn_extract = static function ( string $src ) use ( $bn_literal ): array {
	$tokens = token_get_all( $src );
	$n      = count( $tokens );
	$out    = array();
	$fields = array(
		'subject'      => 'subject',
		'preview_text' => 'preview_text',
		'body_html'    => 'body_html',
		'preview'      => 'preview_text',
		'body'         => 'body_html',
	);
	for ( $i = 0; $i < $n; $i++ ) {
		$value = $bn_literal( $tokens[ $i ] );
		if ( null === $value ) {
			continue;
		}
		$type  = null;
		$start = null;
		$next  = static function ( int $from ) use ( $tokens, $n ): int {
			while ( $from < $n && is_array( $tokens[ $from ] ) && T_WHITESPACE === $tokens[ $from ][0] ) {
				++$from;
			}
			return $from;
		};
		$j     = $next( $i + 1 );
		if ( $j >= $n || ! is_array( $tokens[ $j ] ) || T_DOUBLE_ARROW !== $tokens[ $j ][0] ) {
			continue;
		}
		$k = $next( $j + 1 );
		if ( 'type' === $value && null !== $bn_literal( $tokens[ $k ] ) ) {
			$type  = $bn_literal( $tokens[ $k ] ); // A seed-list row names its type.
			$start = $k;
		} elseif ( preg_match( '/^(bn\.[a-z_]+|email_verify|email_change_confirm|welcome)$/', $value ) && is_array( $tokens[ $k ] ) && T_ARRAY === $tokens[ $k ][0] ) {
			$type  = $value; // A catalogue entry is keyed by its type.
			$start = $k + 1;
		}
		if ( null === $type || ! preg_match( '/^(bn\.[a-z_]+|email_verify|email_change_confirm|welcome)$/', $type ) ) {
			continue;
		}
		$depth = 'type' === $value ? 1 : 0;
		$row   = array();
		for ( $m = $start + 1; $m < $n; $m++ ) {
			$t = $tokens[ $m ];
			if ( '(' === $t ) {
				++$depth;
			} elseif ( ')' === $t ) {
				--$depth;
				if ( $depth <= 0 ) {
					break;
				}
			}
			$key = $bn_literal( $t );
			if ( 'type' === $key ) {
				break;
			}
			if ( null !== $key && isset( $fields[ $key ] ) ) {
				$autop = 'body' === $key; // A catalogue body was seeded through wpautop().
				for ( $q = $m + 1; $q < $n && $q < $m + 12; $q++ ) {
					if ( is_array( $tokens[ $q ] ) && T_STRING === $tokens[ $q ][0] && 'wpautop' === $tokens[ $q ][1] ) {
						$autop = true; // 'body_html' => wpautop( '...' ) in the seed list.
					}
					$v = $bn_literal( $tokens[ $q ] );
					if ( null !== $v ) {
						$row[ $fields[ $key ] ] = $autop ? wpautop( $v ) : $v;
						break;
					}
				}
			}
		}
		if ( isset( $row['subject'] ) && ! isset( $out[ $type ] ) ) {
			$out[ $type ] = $row;
		}
	}
	return $out;
};

$bn_normalise = static fn( string $v ): string => trim( (string) preg_replace( '/>\s+</', '><', str_replace( "\r\n", "\n", $v ) ) );
$bn_known     = ( new ReflectionMethod( \BuddyNext\Notifications\EmailDefaults::class, 'known_defaults' ) )->invoke( null, null );
$bn_renames   = \BuddyNext\Core\Installer::EMAIL_TYPE_RENAMES;
$bn_missing   = array();

$bn_show = static fn( string $tag, string $file ): string => (string) shell_exec( 'git -C ' . escapeshellarg( $bn_root ) . ' show ' . escapeshellarg( $tag . ':' . $file ) . ' 2>/dev/null' );

foreach ( $bn_tags as $bn_tag ) {
	// The seed list, then the catalogue entries it did not cover (seeded from the catalogue through wpautop()).
	$bn_seeded = $bn_extract( $bn_show( $bn_tag, 'includes/Core/Installer.php' ) );
	$bn_seeded = $bn_seeded + $bn_extract( $bn_show( $bn_tag, 'includes/Admin/EmailEditor.php' ) );
	foreach ( array( $bn_seeded ) as $bn_rows ) {
		foreach ( $bn_rows as $bn_type => $bn_row ) {
			$bn_judged = $bn_renames[ $bn_type ] ?? $bn_type;
			foreach ( $bn_row as $bn_field => $bn_value ) {
				if ( ! in_array( $bn_normalise( $bn_value ), $bn_known[ $bn_judged ][ $bn_field ] ?? array(), true ) ) {
					$bn_missing[ "{$bn_type}\t{$bn_field}\t{$bn_value}" ][] = $bn_tag;
				}
			}
		}
	}
}

foreach ( $bn_missing as $bn_key => $bn_in ) {
	list( $bn_type, $bn_field, $bn_value ) = explode( "\t", $bn_key, 3 );
	printf( "%s %s (%s..%s): %s\n", $bn_type, $bn_field, $bn_in[0], end( $bn_in ), $bn_value );
}
printf( "%d release tags read, %d unknown seeded wordings.\n", count( $bn_tags ), count( $bn_missing ) );
exit( array() === $bn_missing ? 0 : 1 );
