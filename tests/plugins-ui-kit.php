<?php
/**
 * The shared admin design in assets/kit is a copy. This fails when the copy
 * was edited in place: the change belongs in the kit, or the next copy loses
 * it. Needs no WordPress. Usage: php tests/plugins-ui-kit.php
 *
 * This file is a copy too.
 */

$root = dirname( __DIR__ );
$lock = json_decode( (string) file_get_contents( $root . '/plugins-ui-kit.lock.json' ), true );
$bad  = $lock && $lock['files'] ? 0 : 1;
foreach ( $lock['files'] ?? array() as $file => $want ) {
	$path = $root . '/' . $lock['folder'] . '/' . $file;
	$same = is_file( $path ) && hash( 'sha256', str_replace( "\r\n", "\n", file_get_contents( $path ) ) ) === $want;
	echo ( $same ? 'ok   ' : 'FAIL ' ) . $file . ' is the kit ' . $lock['version'] . "\n";
	$bad += $same ? 0 : 1;
}
echo $bad ? "\n$bad FAILED\n" : "\nAll passed\n";
exit( $bad ? 1 : 0 );
