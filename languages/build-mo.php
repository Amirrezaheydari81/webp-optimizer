<?php
/**
 * Minimal gettext .po → .mo compiler (UTF-8, no plurals needed for our catalog).
 *
 * Usage: php build-mo.php
 *
 * @package WebPOptimizer
 */

$po_path = __DIR__ . '/webp-optimizer-fa_IR.po';
$mo_path = __DIR__ . '/webp-optimizer-fa_IR.mo';

$po = file_get_contents( $po_path );
if ( false === $po ) {
	fwrite( STDERR, "Cannot read PO\n" );
	exit( 1 );
}

$entries = array();
$blocks  = preg_split( "/\n\n+/", str_replace( "\r\n", "\n", $po ) );

foreach ( $blocks as $block ) {
	if ( ! preg_match( '/^msgid\s+/m', $block ) ) {
		continue;
	}

	$msgid  = extract_po_string( $block, 'msgid' );
	$msgstr = extract_po_string( $block, 'msgstr' );

	if ( null === $msgid || '' === $msgid || null === $msgstr ) {
		continue;
	}
	$entries[ $msgid ] = $msgstr;
}

write_mo( $entries, $mo_path );
echo 'Wrote ' . count( $entries ) . " strings to {$mo_path}\n";

/**
 * Extract a PO string field (supports concatenated "…" lines).
 *
 * @param string $block Block text.
 * @param string $field msgid|msgstr.
 * @return string|null
 */
function extract_po_string( $block, $field ) {
	if ( ! preg_match( '/^' . preg_quote( $field, '/' ) . '\s+("(?:\\\\.|[^\\\\"])*")(?:\n("(?:\\\\.|[^\\\\"])*"))*/m', $block, $m ) ) {
		return null;
	}
	$raw = $m[0];
	$raw = preg_replace( '/^' . preg_quote( $field, '/' ) . '\s+/', '', $raw );
	$out = '';
	if ( preg_match_all( '/"((?:\\\\.|[^\\\\"])*)"/', $raw, $parts ) ) {
		foreach ( $parts[1] as $part ) {
			$out .= stripcslashes( $part );
		}
	}
	return $out;
}

/**
 * Write a GNU .mo file.
 *
 * @param array  $entries msgid => msgstr.
 * @param string $path    Destination.
 */
function write_mo( array $entries, $path ) {
	ksort( $entries, SORT_STRING );

	$ids        = '';
	$strs       = '';
	$id_table   = array();
	$str_table  = array();

	foreach ( $entries as $id => $str ) {
		$id_table[]  = array( strlen( $ids ), strlen( $id ) );
		$ids        .= $id . "\0";
		$str_table[] = array( strlen( $strs ), strlen( $str ) );
		$strs       .= $str . "\0";
	}

	$n          = count( $entries );
	$key_start  = 28 + 16 * $n;
	$value_start = $key_start + strlen( $ids );

	$mo = pack( 'V*', 0x950412de, 0, $n, 28, 28 + ( 8 * $n ), 0, $key_start );

	foreach ( $id_table as $o ) {
		$mo .= pack( 'VV', $o[1], $key_start + $o[0] );
	}
	foreach ( $str_table as $o ) {
		$mo .= pack( 'VV', $o[1], $value_start + $o[0] );
	}

	$mo .= $ids . $strs;
	file_put_contents( $path, $mo );
}
