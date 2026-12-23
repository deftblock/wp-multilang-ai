<?php
// Ngôn ngữ mở cho người đọc (multilang/includes/core.php)
t( 'mặc định mở vi/en/zh/ko/ja', DB_ML::is_open( 'ja' ) && ! DB_ML::is_open( 'es' ) );
eq( 'mã ngôn ngữ vừa cột lang varchar(5)', array(), array_values( array_filter( DB_ML::codes(), function ( $l ) { return strlen( $l ) > 5; } ) ) );
foreach ( DB_ML::languages() as $l => $i ) {
	t( "đủ thông tin ngôn ngữ $l", ! empty( $i['native'] ) && ! empty( $i['locale'] ) && ! empty( $i['hreflang'] ) );
}

// Bài dịch không được có dòng ghi chú "bản dịch có AI hỗ trợ" (yêu cầu của chủ site)
$disc = file_get_contents( dirname( __DIR__, 2 ) . '/plugins/multilang/includes/disclosure.php' );
t( 'không có ghi chú bản dịch hiển thị trên trang', strpos( $disc, "'the_content'" ) === false && strpos( $disc, 'db-tr-note' ) === false );
