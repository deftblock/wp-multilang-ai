<?php
// Một trang chỉ một URL (multilang/includes/routing.php: canonical_path, đường dẫn đã tách mã ngôn ngữ).
$GLOBALS['db_test_options']['permalink_structure'] = '/%postname%';
$_SERVER['REQUEST_METHOD'] = 'GET';
eq( 'dấu / cuối thừa -> bỏ', '/crypto/bitcoin', DB_ML_Routing::canonical_path( '/crypto/bitcoin/' ) );
eq( 'nhiều dấu / cuối -> bỏ hết', '/tin-tuc/bitcoin', DB_ML_Routing::canonical_path( '/tin-tuc/bitcoin//' ) );
eq( 'trang chủ ngôn ngữ giữ nguyên', null, DB_ML_Routing::canonical_path( '/' ) );
eq( 'URL chuẩn -> null', null, DB_ML_Routing::canonical_path( '/crypto/bitcoin' ) );
eq( 'wp-admin/wp-json không đụng', null, DB_ML_Routing::canonical_path( '/wp-json/x/' ) );
eq( '/sitemap.xml -> /sitemap_index.xml', '/sitemap_index.xml', DB_ML_Routing::canonical_path( '/sitemap.xml' ) );
eq( 'sitemap con giữ nguyên', null, DB_ML_Routing::canonical_path( '/coin-sitemap1.xml' ) );
$_SERVER['REQUEST_METHOD'] = 'POST';
eq( 'POST không chuyển hướng', null, DB_ML_Routing::canonical_path( '/crypto/bitcoin/' ) );
$_SERVER['REQUEST_METHOD'] = 'GET';
$GLOBALS['db_test_options']['permalink_structure'] = '/%postname%/';
eq( 'permalink có dấu / cuối -> không bỏ', null, DB_ML_Routing::canonical_path( '/crypto/bitcoin/' ) );
unset( $GLOBALS['db_test_options']['permalink_structure'] );

// Mã ngôn ngữ không bị cắt hai lần: lúc WordPress phân tích URL, home_url() không mang mã (/vi/vitalik-… từng thành "talik-…" -> 404).
$db_cur = DB_ML::$current;
DB_ML::$current = 'en'; // trong test tiếng Việt là mặc định, home_url không có mã
// Lặp lại đúng cách WP::parse_request() bỏ phần đường dẫn của home_url() khỏi REQUEST_URI
$db_strip = function ( $uri ) {
	$home = trim( (string) parse_url( DB_ML_Links::home_url( 'https://example.test', '' ), PHP_URL_PATH ), '/' );
	$uri = trim( $uri, '/' );
	return $home === '' ? $uri : trim( preg_replace( '|^' . preg_quote( $home, '|' ) . '|i', '', $uri ), '/' );
};
eq( 'parse_start trả nguyên giá trị', true, DB_ML_Routing::parse_start( true ) );
eq( 'slug bắt đầu bằng mã ngôn ngữ giữ nguyên', 'energy-ai', $db_strip( '/energy-ai' ) );
eq( 'parse_end trả nguyên danh sách', array( 'p' ), DB_ML_Routing::parse_end( array( 'p' ) ) );
eq( 'phân tích xong: home_url có mã ngôn ngữ lại', 'https://example.test/en/', DB_ML_Links::home_url( 'https://example.test', '' ) );
DB_ML_Routing::parse_start( false );
eq( 'plugin khác tự xử lý URL: không bật', false, DB_ML_Routing::$parsing );
DB_ML::$current = $db_cur;
