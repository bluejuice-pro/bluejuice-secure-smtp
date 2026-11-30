<?php
/**
 * Extracts translatable strings into languages/bluejuice-secure-smtp.pot.
 *
 * Development tool, not shipped in the plugin ZIP. Usage: php bin/make-pot.php
 * (WP-CLI users can run `wp i18n make-pot . languages/bluejuice-secure-smtp.pot` instead.)
 *
 * @package BluejuiceSecureSmtp
 */

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

$root      = dirname( __DIR__ );
$domain    = 'bluejuice-secure-smtp';
$functions = array( '__', '_e', 'esc_html__', 'esc_html_e', 'esc_attr__', 'esc_attr_e' );
$entries   = array();

$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
foreach ( $iterator as $file ) {
	$path = $file->getPathname();
	if ( 'php' !== $file->getExtension() || str_contains( $path, '/bin/' ) || str_contains( $path, '/vendor/' ) || str_contains( $path, '/node_modules/' ) ) {
		continue;
	}
	$relative = ltrim( substr( $path, strlen( $root ) ), '/' );
	$tokens   = token_get_all( file_get_contents( $path ) );
	$comment  = '';
	$count    = count( $tokens );

	for ( $i = 0; $i < $count; $i++ ) {
		$token = $tokens[ $i ];
		if ( is_array( $token ) && T_COMMENT === $token[0] && str_contains( $token[1], 'translators:' ) ) {
			$comment = trim( preg_replace( '#^/\*+|\*+/$|^//#', '', $token[1] ) );
			continue;
		}
		if ( ! is_array( $token ) || T_STRING !== $token[0] || ! in_array( $token[1], $functions, true ) ) {
			continue;
		}
		$j = $i + 1;
		while ( $j < $count && is_array( $tokens[ $j ] ) && T_WHITESPACE === $tokens[ $j ][0] ) {
			$j++;
		}
		if ( '(' !== $tokens[ $j ] ) {
			continue;
		}
		$args = array();
		$buf  = null;
		for ( $k = $j + 1; $k < $count; $k++ ) {
			$t = $tokens[ $k ];
			if ( is_array( $t ) && T_CONSTANT_ENCAPSED_STRING === $t[0] ) {
				$literal = $t[1];
				$buf     = "'" === $literal[0]
					? str_replace( array( "\\'", '\\\\' ), array( "'", '\\' ), substr( $literal, 1, -1 ) )
					: stripcslashes( substr( $literal, 1, -1 ) );
			} elseif ( ',' === $t || ')' === $t ) {
				$args[] = $buf;
				$buf    = null;
				if ( ')' === $t ) {
					break;
				}
			} elseif ( ! ( is_array( $t ) && T_WHITESPACE === $t[0] ) ) {
				$buf = $buf ?? false;
			}
		}
		if ( 2 !== count( $args ) || ! is_string( $args[0] ) || $domain !== $args[1] ) {
			fwrite( STDERR, "Skipped non-literal call in {$relative}:{$token[2]}\n" );
			continue;
		}
		$msgid = $args[0];
		if ( ! isset( $entries[ $msgid ] ) ) {
			$entries[ $msgid ] = array(
				'refs'    => array(),
				'comment' => '',
			);
		}
		$entries[ $msgid ]['refs'][] = $relative . ':' . $token[2];
		if ( '' !== $comment ) {
			$entries[ $msgid ]['comment'] = $comment;
			$comment                      = '';
		}
	}
}

// Plugin header fields that WordPress translates.
$main = file_get_contents( $root . '/bluejuice-secure-smtp.php' );
foreach ( array( 'Plugin Name', 'Plugin URI', 'Description', 'Author', 'Author URI' ) as $field ) {
	if ( preg_match( '/^\s*\*\s*' . preg_quote( $field, '/' ) . ':\s*(.+)$/mi', $main, $m ) ) {
		$entries = array( trim( $m[1] ) => array( 'refs' => array(), 'comment' => "{$field} of the plugin" ) ) + $entries;
	}
}

$quote = static function ( string $s ): string {
	$s = addcslashes( $s, "\\\"\t" );
	if ( str_contains( $s, "\n" ) ) {
		$lines = explode( "\n", $s );
		$out   = "\"\"\n";
		foreach ( $lines as $n => $line ) {
			$out .= '"' . $line . ( $n < count( $lines ) - 1 ? '\\n' : '' ) . "\"\n";
		}
		return rtrim( $out, "\n" );
	}
	return '"' . $s . '"';
};

$header  = "# Copyright (C) " . gmdate( 'Y' ) . " Bluejuice\n";
$header .= "# This file is distributed under the GPL-2.0-or-later.\n";
$header .= "msgid \"\"\nmsgstr \"\"\n";
$header .= "\"Project-Id-Version: Bluejuice Secure SMTP\\n\"\n";
$header .= "\"Report-Msgid-Bugs-To: https://wordpress.org/support/plugin/bluejuice-secure-smtp\\n\"\n";
$header .= "\"MIME-Version: 1.0\\n\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n\"Content-Transfer-Encoding: 8bit\\n\"\n";
$header .= "\"POT-Creation-Date: " . gmdate( 'Y-m-d H:i+0000' ) . "\\n\"\n";
$header .= "\"X-Domain: {$domain}\\n\"\n";

$body = '';
foreach ( $entries as $msgid => $entry ) {
	$body .= "\n";
	if ( '' !== $entry['comment'] ) {
		$body .= '#. ' . $entry['comment'] . "\n";
	}
	if ( array() !== $entry['refs'] ) {
		$body .= '#: ' . implode( ' ', $entry['refs'] ) . "\n";
	}
	if ( str_contains( $msgid, '%' ) ) {
		$body .= "#, php-format\n";
	}
	$body .= 'msgid ' . $quote( $msgid ) . "\nmsgstr \"\"\n";
}

file_put_contents( $root . "/languages/{$domain}.pot", $header . $body );
echo count( $entries ) . " strings written to languages/{$domain}.pot\n";
