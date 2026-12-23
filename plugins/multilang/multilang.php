<?php
/**
 * Plugin Name: Đa ngôn ngữ
 * Update URI: false
 * Description: Đa ngôn ngữ cho DeftBlock: tiếng Việt là bản gốc trong CMS, các bản en/zh/ko/ja liên kết với bài gốc. Ngôn ngữ mặc định không có tiền tố URL, các ngôn ngữ khác ở /xx/.
 * Version: 0.1.0
 * Author: DeftBlock
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: multilang
 *
 * Lưu trữ:
 *   - taxonomy ẩn db_lang (en, vi, zh, ko, ja) gán cho bài thuộc DB_ML::post_types()
 *   - post meta _db_tr_group = ID bài tiếng Việt gốc (bài gốc cũng mang meta này = chính nó)
 *   - term meta _db_lang, _db_tr_group cho chuyên mục / thẻ
 * Định tuyến: tiền tố /xx/ được tách khỏi REQUEST_URI trước khi WordPress phân tích URL.
 */
defined( 'ABSPATH' ) || exit;

require __DIR__ . '/includes/core.php';
require __DIR__ . '/includes/routing.php';
require __DIR__ . '/includes/query.php';
require __DIR__ . '/includes/links.php';
require __DIR__ . '/includes/sync.php';
require __DIR__ . '/includes/queue.php';
require __DIR__ . '/includes/qa.php';
require __DIR__ . '/includes/numfix.php'; // tự sửa số sai cỡ / sai dấu phân cách bằng code (21/12)
require __DIR__ . '/includes/review.php';
require __DIR__ . '/includes/hooks.php';
require __DIR__ . '/includes/terms.php';
require __DIR__ . '/includes/menus.php';
require __DIR__ . '/includes/api.php';
require __DIR__ . '/includes/ui.php';
require __DIR__ . '/includes/data.php';
require __DIR__ . '/includes/seo.php';
require __DIR__ . '/includes/termmap.php'; // chuyên mục/thẻ theo ngôn ngữ trong khối tagDiv, template, ajax
require __DIR__ . '/includes/front.php';
require __DIR__ . '/includes/admin.php';
require __DIR__ . '/includes/localnames.php'; // tên bản địa chuẩn cho máy dịch (danh sách, gom tên mới, tra Wikipedia, duyệt)
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require __DIR__ . '/includes/cli.php';
}

DB_ML_Routing::boot();
add_action( 'init', array( 'DB_ML', 'register' ), 5 );
add_action( 'init', array( 'DB_ML_Query', 'init' ) );
add_action( 'init', array( 'DB_ML_Links', 'init' ) );
add_action( 'init', array( 'DB_ML_Front', 'init' ) );
add_action( 'init', array( 'DB_ML_Admin', 'init' ) );
add_action( 'init', array( 'DB_ML_Hooks', 'init' ) );
add_action( 'init', array( 'DB_ML_Menus', 'init' ) );
DB_ML_API::init();
DB_ML_Names::init();
add_filter( 'option_td_011', array( 'DB_ML_UI', 'theme_map' ) );
add_action( 'init', array( 'DB_ML_UI', 'init' ), 20 );
add_action( 'init', array( 'DB_ML_Data', 'init' ), 6 );
add_action( 'init', array( 'DB_ML_SEO', 'init' ) );
// Chữ mẫu trong plugin dữ liệu (tiêu đề khối có {biến}): dịch theo ngôn ngữ đang xem
add_filter( 'db_ml_text', function ( $s, $ctx = 'tpl' ) {
	$l = DB_ML::current();
	$plain = preg_replace( '/\{[a-z_]+\}|%(\d+\$)?[sd]/', '', (string) $s );
	// Chỉ mẫu còn {biến}: chuỗi đã điền tên cụ thể để tầng hiển thị (ui.php) dịch theo mẫu, tránh mỗi coin một mục
	if ( $l === DB_ML::SOURCE || is_admin() || $plain === (string) $s || ! preg_match( DB_ML_UI::VI_RE, $plain ) ) { return $s; }
	return DB_ML_Queue::string( $s, $l, $ctx ?: 'tpl' );
}, 10, 2 );
// Đổi phiên bản từ điển giao diện: gom lại, ghi một lần cuối request (một lô /results có thể có hàng chục chuỗi)
add_action( 'db_ml_string_translated', function () {
	static $queued = false;
	if ( $queued ) { return; }
	$queued = true;
	add_action( 'shutdown', function () { update_option( 'db_ml_ui_ver', time(), false ); } );
} );
foreach ( array( 'added_term_meta', 'updated_term_meta', 'deleted_term_meta' ) as $db_ml_h ) {
	add_action( $db_ml_h, array( 'DB_ML', 'term_meta_changed' ), 10, 3 );
}
add_action( 'delete_term', array( 'DB_ML', 'flush_term_translations' ) );
add_action( 'admin_init', array( 'DB_ML_Queue', 'install' ) );
// Worker gọi API trước khi có ai mở trang quản trị: nâng cấp bảng (cột avoid, bảng kiểm tra) ngay ở REST
add_action( 'rest_api_init', array( 'DB_ML_Queue', 'install' ), 1 );
add_action( 'rest_api_init', array( 'DB_ML_Review', 'install' ), 1 );
DB_ML_Review::init();
register_activation_hook( __FILE__, array( 'DB_ML_Queue', 'install' ) );
register_activation_hook( __FILE__, array( 'DB_ML_Review', 'install' ) );
