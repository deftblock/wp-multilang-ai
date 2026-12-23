<?php
/**
 * Lỗi đã học (19/12): bảng quy tắc sửa lỗi dịch dùng chung cho mọi máy dịch.
 *
 * 1. Máy local (Qwen) dịch hỏng một đoạn: gửi kèm bản sai lên (POST /failsegs, bảng db_tw_failsegs) trước khi báo lỗi việc.
 * 2. Máy Claude Haiku nhận việc lỗi, hỏi các bản sai của việc đó (GET /failsegs?job=), dịch đúng xong thì so bản sai với bản đúng
 *    để rút quy tắc: tên viết sai (비트마인 -> BitMine), cụm chữ lạ bị sót (不受证券… -> tiếng Anh) và gửi lên (POST /fixes).
 * 3. Mọi máy tải bảng quy tắc (GET /fixes) và áp vào bản dịch trước khi kiểm tra: gặp lại lỗi cũ thì tự sửa, không cần AI.
 *    Số lần tự sửa gửi về qua POST /fixes-hits. Quy tắc sai thì xoá ở trang Máy dịch AI.
 */
defined( 'ABSPATH' ) || exit;

final class DB_TW_Fixes {
	const DB_VER = '1';
	const KINDS  = array( 'name' => 'Tên viết sai', 'frag' => 'Cụm chữ lạ bị sót', 'term' => 'Cụm dịch sai' );

	public static function table() { global $wpdb; return $wpdb->prefix . 'db_tw_fixes'; }
	public static function segs() { global $wpdb; return $wpdb->prefix . 'db_tw_failsegs'; }

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'admin_post_db_tw_fix_del', array( __CLASS__, 'delete' ) );
	}

	public static function install() {
		if ( get_option( 'db_tw_fix_db' ) === self::DB_VER ) { return; }
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();
		dbDelta( 'CREATE TABLE ' . self::table() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			lang varchar(5) NOT NULL,
			bad varchar(190) NOT NULL,
			good text NOT NULL,
			kind varchar(10) NOT NULL DEFAULT '',
			hits int(10) unsigned NOT NULL DEFAULT 0,
			job_id bigint(20) unsigned NOT NULL DEFAULT 0,
			machine varchar(80) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY lang_bad (lang,bad)
		) $c;" );
		dbDelta( 'CREATE TABLE ' . self::segs() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			job_id bigint(20) unsigned NOT NULL,
			lang varchar(5) NOT NULL,
			src_hash char(32) NOT NULL,
			src mediumtext NOT NULL,
			out_text mediumtext NOT NULL,
			err text NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY job_src (job_id,lang,src_hash)
		) $c;" );
		update_option( 'db_tw_fix_db', self::DB_VER, false );
	}

	private static function now() { return current_time( 'mysql', true ); }

	private static function machine_name() {
		$m = apply_filters( 'db_ml_worker_machine', null );
		return is_array( $m ) ? substr( (string) ( $m['name'] ?? '' ), 0, 80 ) : '';
	}

	public static function routes() {
		if ( ! class_exists( 'DB_ML_API' ) ) { return; }
		self::install();
		$auth = array( 'DB_ML_API', 'auth' );
		register_rest_route( DB_TW::NS, '/fixes', array(
			array( 'methods' => 'GET', 'permission_callback' => $auth, 'callback' => array( __CLASS__, 'get_fixes' ) ),
			array( 'methods' => 'POST', 'permission_callback' => $auth, 'callback' => array( __CLASS__, 'add_fixes' ) ),
		) );
		register_rest_route( DB_TW::NS, '/fixes-hits', array( 'methods' => 'POST', 'permission_callback' => $auth, 'callback' => array( __CLASS__, 'hits' ) ) );
		register_rest_route( DB_TW::NS, '/failsegs', array(
			array( 'methods' => 'GET', 'permission_callback' => $auth, 'callback' => array( __CLASS__, 'get_segs' ) ),
			array( 'methods' => 'POST', 'permission_callback' => $auth, 'callback' => array( __CLASS__, 'add_segs' ) ),
		) );
	}

	/** Mọi quy tắc: [{lang, bad, good, kind}] */
	public static function get_fixes() {
		global $wpdb;
		self::cleanup();
		$rows = $wpdb->get_results( 'SELECT lang, bad, good, kind FROM ' . self::table() . ' ORDER BY lang, CHAR_LENGTH(bad) DESC', ARRAY_A );
		return array( 'fixes' => $rows ?: array() );
	}

	/** {items: [{lang, bad, good, kind, job}]} */
	public static function add_fixes( WP_REST_Request $r ) {
		global $wpdb;
		$n = 0;
		$now = self::now();
		foreach ( (array) $r->get_param( 'items' ) as $it ) {
			$lang = sanitize_key( (string) ( $it['lang'] ?? '' ) );
			$bad = trim( wp_strip_all_tags( (string) ( $it['bad'] ?? '' ) ) );
			$good = trim( wp_strip_all_tags( (string) ( $it['good'] ?? '' ) ) );
			$kind = isset( self::KINDS[ $it['kind'] ?? '' ] ) ? $it['kind'] : '';
			if ( $lang === '' || $kind === '' || $bad === '' || $good === '' || $bad === $good || mb_strlen( $bad ) < 2 || mb_strlen( $bad ) > 120 ) { continue; }
			$n += (int) $wpdb->query( $wpdb->prepare( 'INSERT INTO ' . self::table() . ' (lang, bad, good, kind, job_id, machine, created_at, updated_at)
				VALUES (%s, %s, %s, %s, %d, %s, %s, %s) ON DUPLICATE KEY UPDATE good=VALUES(good), kind=VALUES(kind), updated_at=VALUES(updated_at)',
				$lang, $bad, $good, $kind, (int) ( $it['job'] ?? 0 ), self::machine_name(), $now, $now ) ) > 0;
		}
		return array( 'ok' => $n );
	}

	/** {items: [{lang, bad, n}]}: số lần máy đã tự sửa bằng quy tắc (không gọi AI) */
	public static function hits( WP_REST_Request $r ) {
		global $wpdb;
		foreach ( (array) $r->get_param( 'items' ) as $it ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET hits=hits+%d WHERE lang=%s AND bad=%s',
				max( 0, min( 1000, (int) ( $it['n'] ?? 0 ) ) ), sanitize_key( (string) ( $it['lang'] ?? '' ) ), (string) ( $it['bad'] ?? '' ) ) );
		}
		return array( 'ok' => true );
	}

	/** {job, items: [{lang, src, out, error}]}: bản sai của máy local cho một việc */
	public static function add_segs( WP_REST_Request $r ) {
		global $wpdb;
		$job = (int) $r->get_param( 'job' );
		if ( ! $job ) { return array( 'ok' => 0 ); }
		$n = 0;
		foreach ( array_slice( (array) $r->get_param( 'items' ), 0, 30 ) as $it ) {
			$src = (string) ( $it['src'] ?? '' );
			$out = (string) ( $it['out'] ?? '' );
			if ( $src === '' || $out === '' || strlen( $src ) > 20000 || strlen( $out ) > 20000 ) { continue; }
			$n += (int) $wpdb->query( $wpdb->prepare( 'REPLACE INTO ' . self::segs() . ' (job_id, lang, src_hash, src, out_text, err, created_at) VALUES (%d, %s, %s, %s, %s, %s, %s)',
				$job, sanitize_key( (string) ( $it['lang'] ?? '' ) ), md5( $src ), $src, $out, substr( (string) ( $it['error'] ?? '' ), 0, 1000 ), self::now() ) ) > 0;
		}
		return array( 'ok' => $n );
	}

	/** ?job=: [{lang, src, out, error}] */
	public static function get_segs( WP_REST_Request $r ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT lang, src, out_text AS `out`, err AS error FROM ' . self::segs() . ' WHERE job_id=%d', (int) $r->get_param( 'job' ) ), ARRAY_A );
		return array( 'segs' => $rows ?: array() );
	}

	/** Bản sai của việc đã xong hoặc quá 14 ngày: xoá (tối đa 1 lần / giờ) */
	private static function cleanup() {
		if ( get_transient( 'db_tw_failsegs_gc' ) || ! class_exists( 'DB_ML_Queue' ) ) { return; }
		set_transient( 'db_tw_failsegs_gc', 1, HOUR_IN_SECONDS );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE s FROM ' . self::segs() . ' s LEFT JOIN ' . DB_ML_Queue::table() . " j ON j.id=s.job_id
			WHERE j.id IS NULL OR j.status='done' OR s.created_at < %s", gmdate( 'Y-m-d H:i:s', time() - 14 * DAY_IN_SECONDS ) ) );
	}

	public static function delete() {
		check_admin_referer( 'db_tw_fix_del' );
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Không có quyền.' ); }
		global $wpdb;
		$wpdb->delete( self::table(), array( 'id' => (int) ( $_POST['fix'] ?? 0 ) ) );
		wp_safe_redirect( admin_url( 'admin.php?page=' . DB_TW::SLUG . '#db-tw-fixes' ) );
		exit;
	}

	/** Bảng "Lỗi đã học" trong trang Máy dịch AI */
	public static function admin_box() {
		global $wpdb;
		self::install();
		$rows = $wpdb->get_results( 'SELECT * FROM ' . self::table() . ' ORDER BY updated_at DESC LIMIT 300' );
		$total_hits = (int) $wpdb->get_var( 'SELECT SUM(hits) FROM ' . self::table() );
		echo '<h2 id="db-tw-fixes">Lỗi đã học (tự sửa, không cần AI)</h2>';
		echo '<p class="description">Mỗi khi Claude Haiku sửa xong một việc máy Mac dịch hỏng, máy so bản sai với bản đúng và ghi lại quy tắc ở đây. Các máy dịch tải bảng này về và tự thay trước khi kiểm tra: gặp lại lỗi cũ thì không phải gọi AI. ';
		echo 'Đã tự sửa <b>' . number_format_i18n( $total_hits ) . '</b> lần. Quy tắc sai thì bấm Xoá.</p>';
		echo '<table class="widefat striped" style="max-width:1200px"><thead><tr><th style="width:60px">Ngôn ngữ</th><th>Bản dịch viết</th><th>Thay bằng</th><th style="width:140px">Loại</th><th style="width:90px">Đã tự sửa</th><th style="width:160px">Học từ</th><th style="width:70px"></th></tr></thead><tbody>';
		if ( ! $rows ) { echo '<tr><td colspan="7">Chưa có quy tắc nào.</td></tr>'; }
		foreach ( (array) $rows as $f ) {
			printf( '<tr><td>%s</td><td><code>%s</code></td><td><code>%s</code></td><td>%s</td><td>%s</td><td>%s<br><small>%s</small></td><td><form method="post" action="%s" onsubmit="return confirm(\'Xoá quy tắc này?\')"><input type="hidden" name="action" value="db_tw_fix_del"><input type="hidden" name="fix" value="%d">%s<button class="button button-small">Xoá</button></form></td></tr>',
				esc_html( strtoupper( $f->lang ) ), esc_html( $f->bad ), esc_html( $f->good ), esc_html( self::KINDS[ $f->kind ] ?? $f->kind ),
				number_format_i18n( (int) $f->hits ), esc_html( $f->machine ?: '—' ), esc_html( ( $f->job_id ? '#' . (int) $f->job_id . ' · ' : '' ) . get_date_from_gmt( $f->created_at, 'd/m H:i' ) ),
				esc_url( admin_url( 'admin-post.php' ) ), (int) $f->id, wp_nonce_field( 'db_tw_fix_del', '_wpnonce', true, false ) );
		}
		echo '</tbody></table>';
		if ( class_exists( 'DB_ML_Numfix' ) ) { DB_ML_Numfix::admin_box(); } // quy ước số, tự sửa bằng code (21/12)
	}
}
DB_TW_Fixes::init();
