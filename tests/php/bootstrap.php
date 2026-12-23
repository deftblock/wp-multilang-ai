<?php
/**
 * Môi trường tối thiểu để chạy các hàm thuần của plugin mà không cần WordPress / cơ sở dữ liệu.
 * Chỉ giả lập những hàm WordPress mà các hàm được kiểm thử gọi tới.
 */
define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'WEEK_IN_SECONDS', 604800 );
define( 'MONTH_IN_SECONDS', 2592000 );
define( 'YEAR_IN_SECONDS', 31536000 );

$GLOBALS['db_test_options'] = array();
function add_action() {}
function add_filter() {}
function add_shortcode() {}
function apply_filters( $tag, $value ) { return $value; }
function do_action() {}
function get_option( $k, $d = false ) { return $GLOBALS['db_test_options'][ $k ] ?? $d; }
function update_option( $k, $v ) { $GLOBALS['db_test_options'][ $k ] = $v; return true; }
function wp_parse_args( $a, $d = array() ) { return array_merge( $d, (array) $a ); }
function wp_strip_all_tags( $s ) { return trim( strip_tags( preg_replace( '@<(script|style)[^>]*?>.*?</\1>@si', '', (string) $s ) ) ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function untrailingslashit( $s ) { return rtrim( (string) $s, '/' ); }
function home_url( $p = '' ) { return 'https://example.test' . $p; }
function esc_attr( $s ) { return esc_html( $s ); }

$root = dirname( __DIR__, 2 ) . '/plugins';
require $root . '/multilang/includes/core.php';
require $root . '/multilang/includes/data.php';
require $root . '/multilang/includes/qa.php';
require $root . '/multilang/includes/routing.php';
require $root . '/multilang/includes/ui.php';
require $root . '/multilang/includes/links.php';
require $root . '/multilang/includes/queue.php';
require $root . '/multilang/includes/review.php';
