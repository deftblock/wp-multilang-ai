<?php
/**
 * Kiểm thử các hàm thuần (không cần WordPress):  php tests/php/run.php
 * Mỗi file tests/php/test-*.php gọi t( 'tên', điều kiện ) / eq( 'tên', mong đợi, thực tế ).
 */
require __DIR__ . '/bootstrap.php';

$GLOBALS['db_t'] = array( 'ok' => 0, 'fail' => 0 );
function t( $name, $cond ) {
	if ( $cond ) { $GLOBALS['db_t']['ok']++; return; }
	$GLOBALS['db_t']['fail']++;
	fwrite( STDERR, "FAIL: $name\n" );
}
function eq( $name, $want, $got ) {
	if ( $want === $got ) { $GLOBALS['db_t']['ok']++; return; }
	$GLOBALS['db_t']['fail']++;
	fwrite( STDERR, "FAIL: $name\n  mong đợi: " . var_export( $want, true ) . "\n  thực tế:  " . var_export( $got, true ) . "\n" );
}

foreach ( glob( __DIR__ . '/test-*.php' ) as $f ) { require $f; }
printf( "%d đạt, %d lỗi\n", $GLOBALS['db_t']['ok'], $GLOBALS['db_t']['fail'] );
exit( $GLOBALS['db_t']['fail'] ? 1 : 0 );
