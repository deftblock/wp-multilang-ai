<?php
// Đường dẫn gốc trang dữ liệu (multilang/includes/data.php): mọi ngôn ngữ, kể cả tiếng Việt, dùng chung đường dẫn gốc
// tiếng Anh (/vi/crypto/…, /zh/crypto/…); đường dẫn nội bộ vẫn là tiếng Việt (/tien-dien-tu/…).
$langs = array( 'vi', 'en', 'zh', 'ko', 'ja', 'zh-tw', 'es', 'pt', 'ru', 'tr', 'de', 'fr' );

eq( 'en: /crypto/ -> nội bộ', '/tien-dien-tu/btc/', DB_ML_Data::to_internal( '/crypto/btc/', 'en' ) );
eq( 'en: phân trang /page/2 -> /trang/2', '/tien-dien-tu/trang/2', DB_ML_Data::to_internal( '/crypto/page/2', 'en' ) );
eq( 'zh: đường dẫn gốc tiếng Anh', '/tien-dien-tu/x', DB_ML_Data::to_internal( '/crypto/x', 'zh' ) );
eq( 'vi: đường dẫn gốc tiếng Anh', '/lich-su-kien/', DB_ML_Data::to_internal( '/events/', 'vi' ) );
eq( 'đường dẫn bản địa cũ không còn nhận (có thể là slug chuyên mục)', '/eventos/x', DB_ML_Data::to_internal( '/eventos/x', 'es' ) );
eq( 'đường dẫn không phải trang dữ liệu giữ nguyên', '/tin-tuc/abc/', DB_ML_Data::to_internal( '/tin-tuc/abc/', 'en' ) );

eq( 'to_lang en', '/crypto/btc/', DB_ML_Data::to_lang( '/tien-dien-tu/btc/', 'en' ) );
eq( 'to_lang en phân trang', '/crypto/page/3', DB_ML_Data::to_lang( '/tien-dien-tu/trang/3', 'en' ) );
eq( 'to_lang ja dùng đường dẫn tiếng Anh', '/events/', DB_ML_Data::to_lang( '/lich-su-kien/', 'ja' ) );
eq( 'to_lang vi dùng đường dẫn tiếng Anh', '/crypto/', DB_ML_Data::to_lang( '/tien-dien-tu/', 'vi' ) );

foreach ( $langs as $l ) {
	foreach ( array( '/tien-dien-tu/btc/', '/san-giao-dich/', '/lich-su-kien/', '/nhan-vat/a/', '/kien-thuc/x/' ) as $p ) {
		eq( "khứ hồi $l $p", $p, DB_ML_Data::to_internal( DB_ML_Data::to_lang( $p, $l ), $l ) );
	}
}

eq( 'wrong_base: /vi/tien-dien-tu/ -> /crypto/', '/crypto/btc/', DB_ML_Data::wrong_base( '/tien-dien-tu/btc/', 'vi' ) );
eq( 'wrong_base: /zh/tien-dien-tu/ -> /crypto/', '/crypto/btc/', DB_ML_Data::wrong_base( '/tien-dien-tu/btc/', 'zh' ) );
eq( 'wrong_base: đường dẫn đúng -> null', null, DB_ML_Data::wrong_base( '/crypto/btc/', 'zh' ) );
eq( 'wrong_base: không phải trang dữ liệu -> null', null, DB_ML_Data::wrong_base( '/tin-tuc/abc/', 'en' ) );

t( 'is_base: crypto ở mọi ngôn ngữ', DB_ML_Data::is_base( 'crypto', 'ja' ) && DB_ML_Data::is_base( 'crypto', 'vi' ) );
t( 'is_base: đường dẫn tiếng Việt luôn là đường dẫn gốc', DB_ML_Data::is_base( 'tien-dien-tu', 'de' ) );
t( 'is_base: đường dẫn bản địa cũ là slug thường', ! DB_ML_Data::is_base( 'イベント', 'ja' ) );

// Đường dẫn gốc không trùng nhau
eq( 'đường dẫn gốc không trùng', count( DB_ML_Data::BASES ), count( array_unique( DB_ML_Data::BASES ) ) );
