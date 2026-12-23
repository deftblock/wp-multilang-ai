<?php
// Regex thay cụm (multilang/includes/ui.php: sub_regexes): mọi regex phải biên dịch được, không mất cụm, giữ thứ tự dài trước.
$keys = array();
for ( $i = 0; $i < 900; $i++ ) { $keys[] = str_repeat( 'đồng tiền điện tử ', 25 ) . $i; } // ~700 byte mỗi cụm
$keys[] = 'giá (USD)/ngày';
$keys[] = 'giá';
$res = DB_ML_UI::sub_regexes( $keys );
$bad = 0;
foreach ( $res as $re ) { if ( @preg_match( $re, 'x' ) === false ) { $bad++; } }
eq( 'mọi regex biên dịch được', 0, $bad );
$miss = 0;
foreach ( array( $keys[0], $keys[450], $keys[899], 'giá (USD)/ngày', 'giá' ) as $k ) {
	$hit = false;
	foreach ( $res as $re ) { if ( preg_match( $re, $k, $m ) ) { $hit = $m[1] === $k; break; } }
	if ( ! $hit ) { $miss++; }
}
eq( 'không mất cụm, cụm dài khớp trước', 0, $miss );
eq( 'không cắt giữa chữ', 0, preg_match( end( $res ), 'giáo' ) );
eq( 'danh sách rỗng', array(), DB_ML_UI::sub_regexes( array() ) );
