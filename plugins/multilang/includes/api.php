<?php
/**
 * API cho worker dịch (chạy trên Mac): /wp-json/deftblock-tr/v1/…
 * Xác thực: header "X-DB-Token" = option db_ml_worker_token. Nginx không cache /wp-json/.
 *
 *   POST claim   {limit}                 -> {jobs:[{id,type,lang,hash,data}]}
 *   POST result  {id, hash, data}        -> {ok}   (hash = hash của việc lúc nhận; lệch -> bỏ kết quả)
 *   POST results {items:[{id,hash,data}]} -> {ok: số việc lưu được}
 *   POST extend  {id}                    -> {ok}   (gia hạn việc đang dịch dài, tránh bị trả về hàng đợi)
 *   POST fail    {id, error}             -> {ok}
 *   GET  status                          -> thống kê hàng đợi
 */
defined( 'ABSPATH' ) || exit;

final class DB_ML_API {
	const NS = 'deftblock-tr/v1';

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		$auth = array( __CLASS__, 'auth' );
		register_rest_route( self::NS, '/claim', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'claim' ), 'permission_callback' => $auth ) );
		register_rest_route( self::NS, '/result', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'result' ), 'permission_callback' => $auth ) );
		register_rest_route( self::NS, '/results', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'results' ), 'permission_callback' => $auth ) );
		register_rest_route( self::NS, '/extend', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'extend' ), 'permission_callback' => $auth ) );
		register_rest_route( self::NS, '/fail', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'fail' ), 'permission_callback' => $auth ) );
		register_rest_route( self::NS, '/status', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'status' ), 'permission_callback' => $auth ) );
		register_rest_route( self::NS, '/names', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'names' ), 'permission_callback' => $auth ) );
	}

	/** Có bộ lọc db_ml_worker_auth (plugin Máy dịch AI kiểm tra hằng này) */
	const AUTH_FILTER = true;
	/** Có bộ lọc db_ml_claim_types (máy chủ phân công loại việc cho từng máy) */
	const CLAIM_FILTER = true;

	public static function auth( WP_REST_Request $r ) {
		$token = (string) get_option( 'db_ml_worker_token', '' );
		$given = (string) $r->get_header( 'x_db_token' );
		$ok = $token !== '' && hash_equals( $token, $given );
		// Plugin "Máy dịch AI": mỗi máy một token riêng, khoá được từng máy
		return (bool) apply_filters( 'db_ml_worker_auth', $ok, $given, $r );
	}

	/**
	 * Tên coin, token, sàn để máy dịch giữ nguyên chữ gốc (worker tải mỗi ngày, tự lọc tên trùng từ tiếng Anh thông dụng
	 * bằng từ điển của máy rồi ghi names.json). Trả danh sách thô: [tên, loại, hạng] — coin hạng 1–1500, mọi sàn, tài sản token hoá.
	 */
	public static function names() {
		$out = get_transient( 'db_ml_worker_names' );
		if ( is_array( $out ) ) { return array( 'names' => $out ); }
		global $wpdb;
		$out = array();
		if ( class_exists( 'DB_Coin_Registry' ) ) {
			foreach ( $wpdb->get_results( 'SELECT name, rnk FROM ' . DB_Coin_Registry::table() . " WHERE status='active' AND rnk BETWEEN 1 AND 1500 ORDER BY rnk" ) as $c ) {
				$out[] = array( (string) $c->name, 'coin', (int) $c->rnk );
			}
		}
		foreach ( array( 'exchange', 'rwa' ) as $t ) {
			foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT post_title FROM {$wpdb->posts} WHERE post_type=%s AND post_status='publish'", $t ) ) as $n ) {
				$out[] = array( (string) $n, $t, 0 );
			}
		}
		set_transient( 'db_ml_worker_names', $out, 6 * HOUR_IN_SECONDS );
		return array( 'names' => $out );
	}

	public static function claim( WP_REST_Request $r ) {
		update_option( 'db_ml_worker_seen', time(), false );
		$types = $r->get_param( 'types' );
		$types = $types ? (array) $types : null;
		// Plugin "Máy dịch AI" giới hạn loại việc theo máy (phân công, máy ưu tiên). null = mọi loại, mảng rỗng = không giao việc nào
		$types = apply_filters( 'db_ml_claim_types', $types, $r );
		// Việc kiểm tra bản dịch chỉ giao cho worker tự khai làm được (header X-DB-Worker-Info, khoá caps): worker cũ không biết làm
		$info = json_decode( (string) $r->get_header( 'x_db_worker_info' ), true );
		$caps = (array) ( is_array( $info ) ? ( $info['caps'] ?? array() ) : array() );
		foreach ( array( 'review', 'verify' ) as $need ) { // worker cũ không biết làm việc kiểm tra / thẩm định
			if ( ! in_array( $need, $caps, true ) ) {
				$types = array_values( array_diff( $types === null ? DB_ML_Queue::types() : (array) $types, array( $need ) ) );
			}
		}
		DB_ML_Queue::$src_ok = in_array( 'src', $caps, true );
		if ( is_array( $types ) && ! $types ) { return array( 'jobs' => array() ); }
		return array( 'jobs' => DB_ML_Queue::claim( (int) ( $r->get_param( 'limit' ) ?: 1 ), $types ) );
	}

	public static function result( WP_REST_Request $r ) {
		$data = $r->get_param( 'data' );
		if ( ! is_array( $data ) ) { return new WP_Error( 'bad', 'Thiếu data', array( 'status' => 400 ) ); }
		$hash = $r->get_param( 'hash' );
		$res = DB_ML_Queue::complete( (int) $r->get_param( 'id' ), $data, is_string( $hash ) ? $hash : null );
		if ( is_wp_error( $res ) ) {
			DB_ML_Queue::fail( (int) $r->get_param( 'id' ), $res->get_error_message() );
			// Bản dịch bị từ chối vì nội dung (kiểm tra tự động, thiếu biến, lệch số mục…): 422, không phải lỗi máy chủ
			$content = in_array( $res->get_error_code(), array( 'qa', 'items', 'empty', 'vars', 'review', 'nojob', 'nosrc', 'stale' ), true );
			return new WP_Error( 'save', $res->get_error_message(), array( 'status' => $content ? 422 : 500 ) );
		}
		return array( 'ok' => true, 'stale' => $res === DB_ML_Queue::STALE );
	}

	/** Nhiều kết quả một lần: {items:[{id, hash, data}]} */
	public static function results( WP_REST_Request $r ) {
		$ok = 0;
		foreach ( (array) $r->get_param( 'items' ) as $it ) {
			if ( empty( $it['id'] ) || ! is_array( $it['data'] ?? null ) ) { continue; }
			$res = DB_ML_Queue::complete( (int) $it['id'], $it['data'], isset( $it['hash'] ) && is_string( $it['hash'] ) ? $it['hash'] : null );
			if ( is_wp_error( $res ) ) { DB_ML_Queue::fail( (int) $it['id'], $res->get_error_message() ); } elseif ( $res === true ) { $ok++; } // bỏ kết quả cũ: không tính
		}
		return array( 'ok' => $ok );
	}

	public static function extend( WP_REST_Request $r ) {
		return array( 'ok' => DB_ML_Queue::extend( (int) $r->get_param( 'id' ) ) );
	}

	public static function fail( WP_REST_Request $r ) {
		// release=1: lỗi của máy (mất đăng nhập API, hết tiền…), không phải của bài: trả về hàng đợi, không tính lượt thử
		DB_ML_Queue::fail( (int) $r->get_param( 'id' ), (string) $r->get_param( 'error' ), (bool) $r->get_param( 'release' ) );
		return array( 'ok' => true );
	}

	public static function status() {
		return array( 'stats' => DB_ML_Queue::stats(), 'worker_seen' => (int) get_option( 'db_ml_worker_seen', 0 ) );
	}
}
