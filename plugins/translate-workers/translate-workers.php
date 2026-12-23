<?php
/**
 * Plugin Name: Máy dịch AI
 * Update URI: false
 * Description: Quản lý các máy tính chạy AI dịch (worker + Ollama) kết nối với DeftBlock: cách kết nối, trạng thái từng máy, hàng đợi dịch, việc lỗi; thêm, khoá, thu hồi máy bằng token riêng. Cần plugin Đa ngôn ngữ.
 * Version: 0.3.0
 * Author: DeftBlock
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * Kết nối (do plugin Đa ngôn ngữ cung cấp, xem multilang/includes/api.php):
 *   Máy local chủ động gọi HTTPS tới /wp-json/deftblock-tr/v1/ (claim -> result/results/fail), WordPress không gọi vào máy.
 * Plugin này thêm:
 *   - Bảng {prefix}db_tw_machines: mỗi máy một token riêng (chỉ lưu sha256), bật/khoá từng máy.
 *     Token cũ (option db_ml_worker_token) được nhập thành máy "Mac chính" khi cài.
 *   - Nhịp tim: mỗi lần máy gọi API, ghi lần cuối liên lạc, IP, việc đang làm, số việc xong/lỗi,
 *     thông tin máy gửi trong header X-DB-Worker-Info (JSON: host, model, ver, ollama, only, ram_gb).
 *   - POST /ping: máy báo còn sống khi Ollama chưa sẵn sàng (lúc đó máy không nhận việc).
 *   - POST /progress: trong lúc dịch, worker báo tiến độ mỗi 10 giây (phần đang dịch, ký tự xong/tổng,
 *     số lần gọi model, token/giây). Trang quản trị hỏi admin-ajax mỗi 4 giây để cập nhật bảng máy.
 *   - Phân công: máy chủ quyết định loại việc mỗi máy nhận (ô "Loại việc giao cho máy này", có hiệu lực ngay,
 *     qua bộ lọc db_ml_claim_types). Máy ưu tiên (option db_tw_primary, một hoặc nhiều máy): loại việc giao cho
 *     chúng chỉ các máy ưu tiên đang hoạt động cùng chia nhau làm; máy ưu tiên nào tắt thì máy ưu tiên còn lại làm tiếp,
 *     máy khác làm phần còn lại và chỉ làm thay khi không còn máy ưu tiên nào hoạt động.
 *   - Trang quản trị "Máy dịch AI".
 */
defined( 'ABSPATH' ) || exit;

final class DB_TW {
	const SLUG     = 'db-workers';
	const DB_VER   = '2';
	const NS       = 'deftblock-tr/v1';
	const ONLINE   = 180;  // giây không liên lạc -> coi là mất kết nối (worker hỏi việc mỗi 30 giây khi rảnh)
	const BUSY_MAX = 1800; // giữ việc quá 30 phút -> máy chủ tự trả việc về hàng đợi (DB_ML_Queue::CLAIM_TTL)
	const BUSY_SEEN = 600; // đang giữ việc nhưng quá 10 phút không liên lạc (worker mới gọi /extend mỗi 5 phút) -> mất kết nối
	const TYPES    = array( 'post' => 'Bài viết', 'term' => 'Chuyên mục', 'string' => 'Chữ giao diện', 'data' => 'Dữ liệu coin/sàn',
		'news' => 'Tiêu đề tin (Theo dõi tin)', 'newsbody' => 'Nội dung tin (Theo dõi tin)', 'newsref' => 'Bản tham khảo trong bài nháp',
		'review' => 'Kiểm tra bản dịch', 'verify' => 'AI thẩm định lời chê' );
	const LANGS    = array( 'en', 'zh', 'ko', 'ja', 'zh-tw', 'es', 'pt', 'ru', 'tr', 'de', 'fr', 'vi' );
	const INFO_KEYS = array( 'host', 'model', 'ver', 'ollama', 'only', 'ram_gb', 'os', 'ctx', 'caps' );
	/** Loại việc chỉ giao cho worker tự khai làm được (header X-DB-Worker-Info, khoá caps): worker cũ không biết làm */
	const NEED_CAPS = array( 'review', 'verify' );
	const DEFAULT_MODEL = 'qwen3:30b-a3b-instruct-2507-q4_K_M';
	const PRIMARY_OPT = 'db_tw_primary'; // danh sách id máy ưu tiên (bản cũ lưu một số nguyên; 0 / rỗng = không có)

	/** Máy của yêu cầu REST hiện tại (đặt trong auth, dùng trong after) */
	private static $machine = null;

	public static function table() { global $wpdb; return $wpdb->prefix . 'db_tw_machines'; }
	private static function jobs() { return class_exists( 'DB_ML_Queue' ) ? DB_ML_Queue::table() : ''; }
	private static function now() { return current_time( 'mysql', true ); }
	/** Bảng đã tạo (bất kỳ phiên bản): token từng máy dùng được ngay cả khi chưa nâng cấp cột */
	private static function ready() { return (bool) get_option( 'db_tw_db_ver' ); }
	private static function hash( $token ) { return hash( 'sha256', (string) $token ); }

	public static function init() {
		add_filter( 'db_ml_worker_auth', array( __CLASS__, 'auth' ), 10, 3 );
		add_filter( 'db_ml_claim_types', array( __CLASS__, 'claim_types' ), 10, 2 );
		add_filter( 'db_ml_claim_avoid', array( __CLASS__, 'claim_avoid' ) );
		add_filter( 'db_ml_review_available', array( __CLASS__, 'review_available' ) );
		add_filter( 'db_ml_claim_no_retry', array( __CLASS__, 'claim_no_retry' ) );
		add_filter( 'db_ml_claim_where', array( __CLASS__, 'claim_where' ) );
		// Có máy API (Claude Haiku) đang chạy: bản dịch còn lỗi sau mọi vòng tự sửa chuyển cho nó, không chờ người duyệt (19/12)
		add_filter( 'db_ml_api_available', function ( $ok ) {
			if ( ! self::ready() ) { return $ok; }
			$all = self::machines();
			foreach ( $all as $x ) { if ( self::is_api( $x ) && self::available( $x ) && self::allowed_types( $x, $all ) ) { return true; } }
			return false;
		} );
		add_filter( 'db_ml_review_ai', array( __CLASS__, 'review_ai' ), 20, 2 );
		add_filter( 'db_ml_worker_machine', function () { return self::$machine ? array( 'id' => (int) self::$machine->id, 'name' => self::$machine->name ) : null; } );
		add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'after' ), 10, 3 );
		add_action( 'rest_api_init', array( __CLASS__, 'maybe_install' ), 5 );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_install' ) );
		add_action( 'wp_ajax_db_tw_live', array( __CLASS__, 'ajax_live' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_db_tw', array( __CLASS__, 'action' ) );
		add_filter( 'db_ml_job_priority', array( __CLASS__, 'job_priority' ), 10, 4 );
	}

	/* ------------------------------------------------------------------ cài đặt */

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( "CREATE TABLE " . self::table() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(80) NOT NULL DEFAULT '',
			token_hash char(64) NOT NULL DEFAULT '',
			token_hint varchar(8) NOT NULL DEFAULT '',
			legacy tinyint(1) NOT NULL DEFAULT 0,
			enabled tinyint(1) NOT NULL DEFAULT 1,
			cfg text NULL,
			created_at datetime NOT NULL,
			last_seen datetime NULL,
			last_ip varchar(45) NOT NULL DEFAULT '',
			last_action varchar(20) NOT NULL DEFAULT '',
			info text NULL,
			cur_jobs text NULL,
			cur_since datetime NULL,
			done_total int(10) unsigned NOT NULL DEFAULT 0,
			fail_total int(10) unsigned NOT NULL DEFAULT 0,
			day date NULL,
			done_day int(10) unsigned NOT NULL DEFAULT 0,
			fail_day int(10) unsigned NOT NULL DEFAULT 0,
			last_error text NULL,
			last_error_at datetime NULL,
			progress text NULL,
			progress_at datetime NULL,
			recent text NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY token_hash (token_hash)
		) " . $wpdb->get_charset_collate() . ';' );
		update_option( 'db_tw_db_ver', self::DB_VER, false );
		// Token cũ của plugin Đa ngôn ngữ -> máy "Mac chính" (để thấy trạng thái, khoá hoặc đổi token được)
		$old = (string) get_option( 'db_ml_worker_token', '' );
		if ( $old !== '' && ! $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table() . ' WHERE token_hash=%s', self::hash( $old ) ) ) ) {
			$wpdb->insert( self::table(), array(
				'name' => 'Mac chính', 'token_hash' => self::hash( $old ), 'token_hint' => substr( $old, -4 ), 'legacy' => 1,
				'cfg' => wp_json_encode( array( 'model' => self::DEFAULT_MODEL ) ), 'created_at' => self::now(),
			) );
		}
	}

	public static function maybe_install() {
		if ( get_option( 'db_tw_db_ver' ) !== self::DB_VER ) { self::install(); }
	}

	/**
	 * Số máy đang hoạt động (liên lạc trong ONLINE giây, chưa khoá) nhận được loại việc $type ('' = bất kỳ).
	 * Plugin khác dùng để chọn dịch bằng máy local hay dự phòng.
	 */
	public static function online_count( $type = '' ) {
		if ( ! self::ready() ) { return 0; }
		global $wpdb;
		$n = 0;
		$all = self::machines();
		$cut = time() - self::ONLINE;
		foreach ( $all as $m ) {
			if ( ! (int) $m->enabled || ! $m->last_seen || strtotime( $m->last_seen . ' UTC' ) < $cut ) { continue; }
			$info = json_decode( (string) $m->info, true ) ?: array();
			if ( isset( $info['ollama'] ) && ! $info['ollama'] ) { continue; }
			if ( $type === '' ) { $n++; continue; }
			// Loại việc máy chủ giao (phân công, máy ưu tiên) và loại worker tự giới hạn trong worker.json
			$only = (array) ( $info['only'] ?? array() );
			if ( in_array( $type, self::allowed_types( $m, $all ), true ) && ( ! $only || in_array( $type, $only, true ) ) ) { $n++; }
		}
		return $n;
	}

	/* ------------------------------------------------------------------ phân công việc */

	/** Mọi loại việc hàng đợi biết (kể cả loại của plugin khác) */
	private static function all_types() {
		$t = array_keys( self::TYPES );
		if ( class_exists( 'DB_ML_Queue' ) ) { $t = array_merge( $t, DB_ML_Queue::types() ); }
		return array_values( array_unique( $t ) );
	}

	/** Loại việc giao cho máy ở trang quản trị (ô “Loại việc nhận”; để trống = mọi loại) */
	public static function assigned( $m ) {
		$cfg = json_decode( (string) $m->cfg, true ) ?: array();
		$only = array_values( (array) ( $cfg['only'] ?? array() ) );
		if ( $only === array( 'none' ) ) { return array(); }
		return $only ?: self::all_types();
	}

	/** Id các máy ưu tiên (option cũ là một số nguyên vẫn đọc được) */
	public static function primary_ids() {
		$v = get_option( self::PRIMARY_OPT, array() );
		return array_values( array_unique( array_filter( array_map( 'intval', is_array( $v ) ? $v : array( $v ) ) ) ) );
	}

	public static function is_primary( $m ) { return in_array( (int) $m->id, self::primary_ids(), true ); }

	private static function set_primary( $id, $on ) {
		$ids = array_diff( self::primary_ids(), array( (int) $id ) );
		if ( $on ) { $ids[] = (int) $id; }
		update_option( self::PRIMARY_OPT, array_values( $ids ), false );
	}

	/** Máy đang hoạt động: chưa khoá, Ollama chạy, đang dịch hoặc liên lạc trong ONLINE giây */
	public static function available( $m ) {
		return in_array( self::status( $m )[0], array( 'busy', 'idle' ), true );
	}

	/**
	 * Loại việc máy $m được nhận lúc này.
	 * Máy ưu tiên: mọi loại được giao (các máy ưu tiên cùng nhận, máy nào hỏi trước lấy trước).
	 * Máy khác: bỏ các loại mà ít nhất một máy ưu tiên đang hoạt động đảm nhận; máy ưu tiên nào khoá, tắt hoặc
	 * mất kết nối thì không tính, nên loại việc chỉ nó đảm nhận được máy khác tự làm thay.
	 */
	public static function allowed_types( $m, $machines = null ) {
		$own = self::assigned( $m );
		$pids = self::primary_ids();
		if ( ! $pids || in_array( (int) $m->id, $pids, true ) ) { return $own; }
		$held = array();
		foreach ( $machines ?? self::machines() as $x ) {
			if ( in_array( (int) $x->id, $pids, true ) && self::available( $x ) ) { $held = array_merge( $held, self::assigned( $x ) ); }
		}
		// Kiểm tra bản dịch không giữ riêng cho máy ưu tiên: máy khác phải kiểm tra được bản máy ưu tiên dịch
		return array_values( array_diff( $own, array_diff( $held, array( 'review' ) ) ) );
	}

	/** Bộ lọc db_ml_claim_types: máy chủ quyết định loại việc của máy đang hỏi (giao với loại worker tự xin) */
	public static function claim_types( $types, $request ) {
		$m = self::$machine;
		if ( ! $m || ! self::ready() ) { return $types; }
		$allowed = self::allowed_types( $m );
		// Việc cần khả năng mới (kiểm tra bản dịch): chỉ worker khai trong caps của lần gọi này
		$info = json_decode( (string) self::read_info( $request ), true ) ?: array();
		$allowed = array_diff( $allowed, array_diff( self::NEED_CAPS, (array) ( $info['caps'] ?? array() ) ) );
		return array_values( $types === null ? $allowed : array_intersect( (array) $types, $allowed ) );
	}

	/** Máy làm được việc kiểm tra bản dịch (worker mới, được giao loại việc này) */
	/** Bộ lọc db_ml_review_available: còn máy đang hoạt động kiểm tra được bản dịch (không thì bài không bị giữ chờ kiểm tra) */
	public static function review_available( $ok ) {
		if ( ! self::ready() ) { return $ok; }
		$all = self::machines();
		foreach ( $all as $x ) {
			if ( self::available( $x ) && self::can_review( $x, $all ) ) { return true; }
		}
		return false;
	}

	public static function can_review( $m, $machines = null ) {
		$info = json_decode( (string) $m->info, true ) ?: array();
		return in_array( 'review', (array) ( $info['caps'] ?? array() ), true ) && in_array( 'review', self::allowed_types( $m, $machines ), true );
	}

	/**
	 * Bộ lọc db_ml_claim_avoid: id máy đang hỏi nếu còn máy khác đang hoạt động kiểm tra được bản dịch
	 * (khi đó máy này không nhận việc kiểm tra bản do chính nó dịch), 0 nếu chỉ còn mỗi máy này.
	 */
	public static function claim_avoid( $me ) {
		$m = self::$machine;
		if ( ! $m || ! self::ready() ) { return $me; }
		$all = self::machines();
		foreach ( $all as $x ) {
			if ( (int) $x->id !== (int) $m->id && self::available( $x ) && self::can_review( $x, $all ) ) { return (int) $m->id; }
		}
		return 0;
	}

	/** RAM máy tự khai (worker gửi kèm mỗi lần gọi): đo độ mạnh, máy nhiều RAM chạy model lớn hơn */
	private static function ram( $m ) {
		$info = json_decode( (string) $m->info, true ) ?: array();
		return (float) ( $info['ram_gb'] ?? 0 );
	}

	/**
	 * Bộ lọc db_ml_claim_no_retry: loại việc mà máy đang hỏi không nhận lại khi việc đã hỏng lần trước,
	 * vì có máy mạnh hơn (nhiều RAM hơn) đang hoạt động và được làm loại đó. Máy mạnh tắt thì máy yếu làm lại như cũ.
	 */
	/** Máy dịch bằng API (Claude…): nhận biết qua model máy tự khai (worker gửi trong X-DB-Worker-Info) */
	public static function is_api( $m ) {
		$info = json_decode( (string) ( $m->info ?? '' ), true ) ?: array();
		return strpos( (string) ( $info['model'] ?? '' ), 'claude-' ) === 0;
	}

	/** Bản do máy API dịch: không xếp việc kiểm tra lớp 2 (máy local không phải kiểm tra / dịch lại); lớp 1 vẫn chạy */
	public static function review_ai( $need, $job ) {
		$m = self::$machine;
		if ( ! $m || ! self::is_api( $m ) ) { return $need; }
		// Đã qua lớp 1: đóng bản ghi kiểm tra cũ của mục này (vd. "đang dịch lại" theo góp ý của máy khác) thành "đạt"
		// (applied=1: gate() trả null nên bản dịch này được lưu ngay)
		if ( class_exists( 'DB_ML_Review' ) && get_option( 'db_ml_review_db' ) ) {
			global $wpdb;
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . DB_ML_Review::table() . " SET status='pass', applied=1, rounds=0, by_id=%d, by_name=%s, reviewer=%s, src_hash=%s, updated_at=%s
				WHERE obj_type=%s AND obj_id=%d AND lang=%s AND status IN ('fix','checking')",
				(int) $m->id, substr( (string) $m->name, 0, 80 ), 'Máy API: chỉ kiểm tra tự động', (string) $job->src_hash, self::now(), $job->obj_type, (int) $job->obj_id, $job->lang ) );
		}
		return false;
	}

	/**
	 * Máy local không nhận lại việc mà máy API đang chạy đã làm hỏng (lỗi ghi "[tên máy API] …"): để máy API làm lại,
	 * khỏi tốn thời gian dịch trên máy local. Máy API tắt thì máy local làm thay. Lỗi "từ chối" của Claude thì máy local nhận.
	 */
	/**
	 * Máy API (Claude Haiku) chỉ làm việc lỗi (option db_tw_api_errors_only, mặc định bật, 19/12): việc mà máy Mac đã báo lỗi
	 * (đang chờ dịch lại hoặc đã vào danh sách "Việc lỗi"). Việc thường do máy Mac dịch (miễn phí).
	 */
	public static function api_errors_only() { return (bool) get_option( 'db_tw_api_errors_only', 1 ); }

	public static function claim_where( $sql ) {
		$m = self::$machine;
		if ( ! $m || ! self::ready() ) { return $sql; }
		if ( self::is_api( $m ) ) {
			if ( ! self::api_errors_only() ) { return $sql; }
			global $wpdb;
			$jobs = self::jobs();
			// Việc máy Mac làm hỏng hẳn (danh sách "Việc lỗi"): đưa về hàng đợi cho máy API, còn 2 lượt thử. Việc máy API này đã làm
			// hỏng (lỗi ghi "[tên máy API]") hoặc Claude từ chối: để nguyên cho người xem. Tối đa 1 lần / 2 phút.
			if ( $jobs && ! get_transient( 'db_tw_api_requeue' ) ) {
				set_transient( 'db_tw_api_requeue', 1, 2 * MINUTE_IN_SECONDS );
				$wpdb->query( $wpdb->prepare( "UPDATE $jobs SET status='pending', attempts=LEAST(attempts, %d), claimed_at=NULL
					WHERE status='failed' AND error IS NOT NULL AND error <> '' AND error NOT LIKE %s AND error NOT LIKE %s",
					max( 0, DB_ML_Queue::MAX_TRY - 2 ), $wpdb->esc_like( '[' . $m->name . ']' ) . '%', '%' . $wpdb->esc_like( 'Claude từ chối' ) . '%' ) );
			}
			return $sql . " AND error IS NOT NULL AND error <> ''";
		}
		global $wpdb;
		$all = self::machines();
		$api_types = array();
		foreach ( $all as $x ) {
			if ( (int) $x->id === (int) $m->id || ! self::is_api( $x ) || ! self::available( $x ) ) { continue; }
			$sql .= $wpdb->prepare( ' AND (error IS NULL OR error NOT LIKE %s OR error LIKE %s)', $wpdb->esc_like( '[' . $x->name . ']' ) . '%', '%' . $wpdb->esc_like( 'Claude từ chối' ) . '%' );
			$api_types = array_merge( $api_types, self::allowed_types( $x, $all ) );
		}
		$api_types = array_values( array_unique( array_intersect( $api_types, self::all_types() ) ) );
		if ( $api_types ) {
			// Việc máy local đã làm hỏng một lượt (còn lưu lỗi) thuộc loại máy API được làm: để máy API làm lại, khỏi để model local
			// thử thêm 3 lượt rồi vẫn hỏng (18/12: thiếu tên, lẫn chữ Hán, rơi thẻ lặp lại y hệt). Máy API tắt thì máy local làm như cũ.
			$in = "'" . implode( "','", array_map( 'esc_sql', $api_types ) ) . "'";
			$sql .= " AND NOT (error IS NOT NULL AND error <> '' AND error NOT LIKE '%Claude từ chối%' AND obj_type IN ($in))";
			// Dữ liệu coin/sàn/RWA (trừ tiếng Trung) để máy API dịch: chỉ khi máy API được giao loại "data" và không ở chế độ chỉ làm
			// việc lỗi (trước đây áp dụng với mọi máy API, nên máy Claude chỉ dịch bài viết thì việc dữ liệu bị bỏ không ai làm)
			if ( in_array( 'data', $api_types, true ) && ! self::api_errors_only() ) { $sql .= " AND NOT (obj_type='data' AND lang NOT IN ('zh','zh-tw'))"; }
		}
		return $sql;
	}

	public static function claim_no_retry( $types ) {
		$m = self::$machine;
		if ( ! $m || ! self::ready() ) { return $types; }
		$all = self::machines();
		$mine = self::ram( $m );
		$out = array();
		foreach ( $all as $x ) {
			if ( (int) $x->id !== (int) $m->id && self::available( $x ) && self::ram( $x ) > $mine ) {
				$out = array_merge( $out, self::allowed_types( $x, $all ) );
			}
		}
		return array_values( array_unique( array_merge( (array) $types, $out ) ) );
	}

	/* ------------------------------------------------------------------ API */

	/**
	 * Bộ lọc db_ml_worker_auth (multilang/includes/api.php). Token của máy trong bảng quyết định;
	 * token không có trong bảng giữ kết quả kiểm tra token cũ.
	 */
	public static function auth( $ok, $given, $request ) {
		self::$machine = null;
		$given = (string) $given;
		if ( $given === '' || ! self::ready() ) { return $ok; }
		global $wpdb;
		$m = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE token_hash=%s', self::hash( $given ) ) );
		if ( ! $m ) { return $ok; }
		if ( ! (int) $m->enabled ) { return false; }
		self::$machine = $m;
		return true;
	}

	public static function routes() {
		if ( ! class_exists( 'DB_ML_API' ) ) { return; }
		register_rest_route( self::NS, '/ping', array(
			'methods' => 'POST', 'permission_callback' => array( 'DB_ML_API', 'auth' ),
			'callback' => function () { return array( 'ok' => true, 'name' => self::$machine ? self::$machine->name : '', 'time' => time() ); },
		) );
		register_rest_route( self::NS, '/progress', array(
			'methods' => 'POST', 'permission_callback' => array( 'DB_ML_API', 'auth' ), 'callback' => array( __CLASS__, 'progress' ),
		) );
	}

	/**
	 * Tiến độ việc đang dịch: {ids, part, done, total, calls, retries, tps, chat, elapsed}.
	 * Bỏ qua nếu không còn là việc máy đang giữ (yêu cầu đến trễ sau khi đã gửi kết quả).
	 */
	public static function progress( WP_REST_Request $request ) {
		$m = self::$machine;
		if ( ! $m ) { return array( 'ok' => false ); }
		$cur = array_filter( array_map( 'intval', explode( ',', (string) $m->cur_jobs ) ) );
		$ids = array_map( 'intval', (array) $request->get_param( 'ids' ) );
		if ( ! array_intersect( $ids, $cur ) ) { return array( 'ok' => false, 'stale' => true ); }
		$p = array();
		foreach ( array( 'done', 'total', 'calls', 'retries', 'chat', 'elapsed' ) as $k ) {
			$v = $request->get_param( $k );
			if ( is_numeric( $v ) ) { $p[ $k ] = max( 0, (int) $v ); }
		}
		$tps = $request->get_param( 'tps' );
		if ( is_numeric( $tps ) ) { $p['tps'] = round( (float) $tps, 1 ); }
		$p['part'] = substr( sanitize_text_field( (string) $request->get_param( 'part' ) ), 0, 40 );
		global $wpdb;
		$wpdb->update( self::table(), array( 'progress' => wp_json_encode( $p ), 'progress_at' => self::now() ), array( 'id' => $m->id ) );
		return array( 'ok' => true );
	}

	/** Sau mỗi yêu cầu của máy: ghi nhịp tim, việc đang làm, đếm xong/lỗi, gắn tên máy vào lỗi của việc. */
	public static function after( $response, $handler, $request ) {
		$m = self::$machine;
		$route = (string) $request->get_route();
		$base = '/' . self::NS . '/';
		if ( ! $m || strpos( $route, $base ) !== 0 ) { return $response; }
		self::$machine = null;
		global $wpdb;
		$action = substr( $route, strlen( $base ) );
		$data = $response instanceof WP_REST_Response ? $response->get_data() : $response;
		$err = is_wp_error( $response ) ? $response : ( $response instanceof WP_REST_Response && $response->is_error() ? $response->as_error() : null );

		$cur = array_filter( array_map( 'intval', explode( ',', (string) $m->cur_jobs ) ) );
		$cur_changed = false;
		$done = 0; $fail = 0; $last_error = null; $touched = array();
		if ( $action === 'claim' && ! $err && is_array( $data ) ) {
			// Worker chỉ hỏi việc mới khi đã làm xong việc cũ: thay danh sách việc đang làm
			$cur = array();
			foreach ( (array) ( $data['jobs'] ?? array() ) as $j ) {
				if ( ( $j['type'] ?? '' ) !== 'skip' && ! empty( $j['id'] ) ) { $cur[] = (int) $j['id']; }
			}
			$cur_changed = 'claim';
		} elseif ( $action === 'result' ) {
			$touched = array( (int) $request->get_param( 'id' ) );
			if ( $err ) { $fail = 1; $last_error = $err->get_error_message(); } else { $done = 1; }
		} elseif ( $action === 'results' ) {
			foreach ( (array) $request->get_param( 'items' ) as $it ) {
				if ( ! empty( $it['id'] ) ) { $touched[] = (int) $it['id']; }
			}
			$done = is_array( $data ) ? (int) ( $data['ok'] ?? 0 ) : 0;
			$fail = max( 0, count( $touched ) - $done );
			if ( $fail && self::jobs() && $touched ) {
				$last_error = $wpdb->get_var( 'SELECT error FROM ' . self::jobs() . ' WHERE id IN (' . implode( ',', $touched ) . ") AND status<>'done' AND error IS NOT NULL ORDER BY updated_at DESC LIMIT 1" );
			}
		} elseif ( $action === 'fail' ) {
			$touched = array( (int) $request->get_param( 'id' ) );
			$fail = 1;
			$last_error = (string) $request->get_param( 'error' );
		}
		if ( $touched ) {
			$cur = array_values( array_diff( $cur, $touched ) );
			$cur_changed = $cur_changed ?: 'done';
			// Ghi tên máy vào lỗi của việc để biết máy nào làm hỏng
			if ( $fail && self::jobs() ) {
				$wpdb->query( $wpdb->prepare(
					'UPDATE ' . self::jobs() . " SET error=CONCAT(%s, error) WHERE id IN (" . implode( ',', array_map( 'intval', $touched ) ) . ") AND status<>'done' AND error IS NOT NULL AND error NOT LIKE %s",
					'[' . $m->name . '] ', $wpdb->esc_like( '[' ) . '%'
				) );
			}
		}

		$day = wp_date( 'Y-m-d' );
		$now = self::now();
		$set = array(
			$wpdb->prepare( 'last_seen=%s, last_ip=%s, last_action=%s', $now, substr( (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ), 0, 45 ), substr( $action, 0, 20 ) ),
			// MariaDB gán từ trái sang phải: cột day phải đứng sau done_day/fail_day
			$wpdb->prepare( 'done_total=done_total+%d, fail_total=fail_total+%d, done_day=IF(day=%s, done_day+%d, %d), fail_day=IF(day=%s, fail_day+%d, %d), day=%s',
				$done, $fail, $day, $done, $done, $day, $fail, $fail, $day ),
		);
		if ( $cur_changed ) {
			$set[] = 'progress=NULL, progress_at=NULL';
			$set[] = $wpdb->prepare( 'cur_jobs=%s', implode( ',', $cur ) );
			if ( ! $cur ) { $set[] = 'cur_since=NULL'; } elseif ( $cur_changed === 'claim' ) { $set[] = $wpdb->prepare( 'cur_since=%s', $now ); }
		}
		$info = self::read_info( $request );
		if ( $info !== null ) { $set[] = $wpdb->prepare( 'info=%s', $info ); }
		if ( $touched ) {
			// Vừa xong: giữ 8 lần gần nhất để trang quản trị hiện máy vừa làm gì
			$recent = json_decode( (string) $m->recent, true ) ?: array();
			array_unshift( $recent, array(
				'at' => time(), 'ids' => array_slice( $touched, 0, 3 ), 'n' => count( $touched ), 'ok' => $done, 'fail' => $fail,
				'secs' => $m->cur_since ? max( 0, time() - strtotime( $m->cur_since . ' UTC' ) ) : null,
			) );
			$set[] = $wpdb->prepare( 'recent=%s', wp_json_encode( array_slice( $recent, 0, 8 ) ) );
		}
		if ( $last_error !== null && $last_error !== '' ) { $set[] = $wpdb->prepare( 'last_error=%s, last_error_at=%s', substr( $last_error, 0, 2000 ), $now ); }
		$wpdb->query( 'UPDATE ' . self::table() . ' SET ' . implode( ', ', $set ) . $wpdb->prepare( ' WHERE id=%d', $m->id ) );
		return $response;
	}

	/** Header X-DB-Worker-Info: JSON ngắn worker tự khai. Chỉ giữ các khoá đã biết. */
	private static function read_info( $request ) {
		$raw = (string) $request->get_header( 'x_db_worker_info' );
		if ( $raw === '' ) { return null; }
		$in = json_decode( $raw, true );
		if ( ! is_array( $in ) ) { return null; }
		$out = array();
		foreach ( self::INFO_KEYS as $k ) {
			if ( ! array_key_exists( $k, $in ) ) { continue; }
			$v = $in[ $k ];
			if ( is_bool( $v ) || is_int( $v ) || is_float( $v ) ) { $out[ $k ] = $v; }
			elseif ( is_array( $v ) ) { $out[ $k ] = array_slice( array_map( function ( $x ) { return substr( sanitize_text_field( (string) $x ), 0, 20 ); }, $v ), 0, 8 ); }
			else { $out[ $k ] = substr( sanitize_text_field( (string) $v ), 0, 100 ); }
		}
		return wp_json_encode( $out );
	}

	/* ------------------------------------------------------------------ thao tác quản trị */

	private static function new_token() { return wp_generate_password( 48, false, false ); }

	/** Cấu hình worker.json cho một máy (token chỉ có lúc vừa tạo) */
	private static function config_json( $token, array $cfg ) {
		// Loại việc không ghi vào đây: máy chủ phân công theo trang quản trị, đổi lúc nào có hiệu lực lúc đó
		$c = array( 'url' => untrailingslashit( home_url() ), 'token' => $token );
		if ( ! empty( $cfg['model'] ) && $cfg['model'] !== self::DEFAULT_MODEL ) { $c['model'] = $cfg['model']; }
		if ( ! empty( $cfg['num_ctx'] ) ) { $c['num_ctx'] = (int) $cfg['num_ctx']; }
		return wp_json_encode( $c, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	private static function flash( $msg, $extra = array() ) {
		// Có thể chứa token thô (file cấu hình): chỉ giữ 60 giây, đủ cho lần chuyển trang ngay sau thao tác
		set_transient( 'db_tw_flash_' . get_current_user_id(), array( 'msg' => $msg ) + $extra, 60 );
	}

	private static function read_cfg_from_post() {
		$only = array_values( array_intersect( array_keys( self::TYPES ), array_map( 'sanitize_key', (array) ( $_POST['only'] ?? array() ) ) ) );
		if ( count( $only ) === count( self::TYPES ) ) { $only = array(); } // chọn hết = mọi loại
		elseif ( ! $only ) { $only = array( 'none' ); }                     // bỏ chọn hết = không giao việc nào
		$model = preg_replace( '/[^a-zA-Z0-9:._\-\/]/', '', (string) ( $_POST['model'] ?? '' ) );
		$ctx = (int) ( $_POST['num_ctx'] ?? 0 );
		return array( 'only' => $only, 'model' => $model ?: self::DEFAULT_MODEL, 'num_ctx' => $ctx >= 2048 && $ctx <= 65536 ? $ctx : 0 );
	}

	public static function action() {
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Không có quyền.' ); }
		check_admin_referer( 'db_tw' );
		self::maybe_install();
		global $wpdb;
		$t = self::table();
		$do = sanitize_key( $_POST['do'] ?? '' );
		$id = (int) ( $_POST['id'] ?? 0 );
		$m = $id ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t WHERE id=%d", $id ) ) : null;

		switch ( $do ) {
			case 'add':
				$name = substr( sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ), 0, 80 ) ?: 'Máy mới';
				$cfg = self::read_cfg_from_post();
				$token = self::new_token();
				$wpdb->insert( $t, array( 'name' => $name, 'token_hash' => self::hash( $token ), 'token_hint' => substr( $token, -4 ), 'cfg' => wp_json_encode( $cfg ), 'created_at' => self::now() ) );
				self::flash( "Đã thêm máy “{$name}”. Token chỉ hiện một lần dưới đây.", array( 'name' => $name, 'config' => self::config_json( $token, $cfg ), 'model' => $cfg['model'] ) );
				break;
			case 'save':
				if ( ! $m ) { break; }
				$name = substr( sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ), 0, 80 ) ?: $m->name;
				$wpdb->update( $t, array( 'name' => $name, 'cfg' => wp_json_encode( self::read_cfg_from_post() ) ), array( 'id' => $m->id ) );
				self::flash( "Đã lưu máy “{$name}”. Loại việc nhận có hiệu lực ngay. Model / ngữ cảnh mới chỉ có hiệu lực khi bạn cập nhật worker.json trên máy đó." );
				break;
			case 'primary':
				if ( ! $m ) { break; }
				if ( self::is_primary( $m ) ) {
					self::set_primary( $m->id, false );
					self::flash( self::primary_ids() ? "Đã bỏ ưu tiên “{$m->name}”. Các máy ưu tiên còn lại vẫn giữ việc của chúng." : "Đã bỏ máy ưu tiên. Các máy chia việc theo loại việc nhận của từng máy." );
				} else {
					self::set_primary( $m->id, true );
					$n = count( self::primary_ids() );
					self::flash( "“{$m->name}” là máy ưu tiên" . ( $n > 1 ? " (đang có {$n} máy ưu tiên, cùng chia việc)" : '' ) . ": loại việc giao cho máy ưu tiên chỉ các máy ưu tiên đang hoạt động làm; máy ưu tiên nào tắt thì máy ưu tiên còn lại làm tiếp, máy khác chỉ làm thay khi không còn máy ưu tiên nào chạy." );
				}
				break;
			case 'toggle':
				if ( ! $m ) { break; }
				$wpdb->update( $t, array( 'enabled' => (int) $m->enabled ? 0 : 1 ), array( 'id' => $m->id ) );
				if ( (int) $m->enabled ) {
					self::release( $m );
					// Khoá máy token cũ: xoá luôn option (mở lại vẫn chạy nhờ mã băm trong bảng)
					if ( (int) $m->legacy ) { delete_option( 'db_ml_worker_token' ); }
				}
				self::flash( (int) $m->enabled ? "Đã khoá “{$m->name}”: máy này không gọi được API nữa, việc nó đang giữ đã trả về hàng đợi." : "Đã mở lại “{$m->name}”." );
				break;
			case 'regen':
				if ( ! $m ) { break; }
				$token = self::new_token();
				$wpdb->update( $t, array( 'token_hash' => self::hash( $token ), 'token_hint' => substr( $token, -4 ), 'legacy' => 0 ), array( 'id' => $m->id ) );
				if ( (int) $m->legacy ) { delete_option( 'db_ml_worker_token' ); } // token cũ hết hiệu lực hẳn
				$cfg = json_decode( (string) $m->cfg, true ) ?: array();
				self::flash( "Đã tạo token mới cho “{$m->name}”. Token cũ hết hiệu lực ngay: cập nhật worker.json trên máy đó.", array( 'name' => $m->name, 'config' => self::config_json( $token, $cfg ), 'model' => $cfg['model'] ?? self::DEFAULT_MODEL ) );
				break;
			case 'delete':
				if ( ! $m ) { break; }
				self::release( $m );
				$wpdb->delete( $t, array( 'id' => $m->id ) );
				if ( (int) $m->legacy ) { delete_option( 'db_ml_worker_token' ); }
				if ( self::is_primary( $m ) ) { self::set_primary( $m->id, false ); }
				self::flash( "Đã xoá máy “{$m->name}”. Token của nó không còn dùng được." );
				break;
			case 'release':
				if ( ! $m ) { break; }
				$n = self::release( $m );
				self::flash( "Đã trả {$n} việc “{$m->name}” đang giữ về hàng đợi." );
				break;
			case 'order':
				$order = array_values( array_intersect( array_map( 'sanitize_key', (array) ( $_POST['order'] ?? array() ) ), array_keys( self::GROUPS ) ) );
				$order = array_merge( $order, array_diff( array_keys( self::GROUPS ), $order ) ); // nhóm thiếu: xếp cuối
				update_option( self::ORDER_OPT, $order, false );
				delete_transient( 'db_tw_group_counts' );
				$n = self::reorder_pending();
				self::flash( 'Đã lưu thứ tự ưu tiên và sắp xếp lại ' . number_format_i18n( $n ) . ' việc đang chờ. Việc mới xếp hàng cũng theo thứ tự này.' );
				break;
			case 'retry':
				// Giữ lỗi cũ: việc đã hỏng thì máy mạnh hơn (nếu đang chạy) làm lại; làm xong lỗi tự xoá
				if ( ! self::jobs() ) { break; }
				$job = (int) ( $_POST['job'] ?? 0 );
				$n = $job
					? $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::jobs() . " SET status='pending', attempts=0, claimed_at=NULL WHERE id=%d AND status='failed'", $job ) )
					: $wpdb->query( 'UPDATE ' . self::jobs() . " SET status='pending', attempts=0, claimed_at=NULL WHERE status='failed'" );
				self::flash( "Đã đưa {$n} việc lỗi về hàng đợi." );
				break;
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	/** Trả các việc máy đang giữ về hàng đợi (khi khoá/xoá máy hoặc máy đã tắt) */
	private static function release( $m ) {
		global $wpdb;
		$ids = array_filter( array_map( 'intval', explode( ',', (string) $m->cur_jobs ) ) );
		$n = 0;
		if ( $ids && self::jobs() ) {
			$n = (int) $wpdb->query( 'UPDATE ' . self::jobs() . " SET status='pending', claimed_at=NULL, attempts=GREATEST(attempts-1,0) WHERE status='claimed' AND id IN (" . implode( ',', $ids ) . ')' );
		}
		$wpdb->update( self::table(), array( 'cur_jobs' => '', 'cur_since' => null ), array( 'id' => $m->id ) );
		return $n;
	}


	/* ------------------------------------------------------------------ thứ tự ưu tiên công việc */

	const ORDER_OPT = 'db_tw_job_order';

	/** Nhóm công việc (mô tả chung, dễ hiểu) — kéo thả trong trang quản trị để chọn nhóm nào dịch trước */
	const GROUPS = array(
		'string'   => array( 'Chữ giao diện', 'Menu, nút bấm, nhãn, thông báo… những chữ cố định trên mọi trang. Ngắn, dịch rất nhanh.' ),
		'term'     => array( 'Chuyên mục và thẻ', 'Tên và mô tả chuyên mục, thẻ: cần có trước để menu và trang chuyên mục hiển thị đúng ngôn ngữ.' ),
		'review'   => array( 'Kiểm tra bản dịch', 'Máy đọc lại bản đã dịch để tìm lỗi (sót chữ, sai số liệu) và cho dịch lại khi cần.' ),
		'post'     => array( 'Bài viết và trang', 'Bài tin tức, các trang (giới thiệu, liên hệ…), hồ sơ nhân vật, tổ chức, quỹ đầu tư.' ),
		'news'     => array( 'Tin từ nguồn ngoài', 'Tiêu đề và nội dung tin lấy về ở mục Theo dõi tin, bản tham khảo trong bài nháp (dịch sang tiếng Việt).' ),
		'listpage' => array( 'Trang danh sách', 'Mô tả SEO của các trang danh sách: tiền điện tử, sàn giao dịch, token hóa, danh mục…' ),
		'coin_top' => array( 'Tiền điện tử: 100 coin lớn nhất', 'Bài giới thiệu, mô tả và SEO trên trang của các coin hạng 1–100.' ),
		'coin'     => array( 'Tiền điện tử: các coin còn lại', 'Như trên, cho các coin từ hạng 101 trở đi (hạng cao hơn được làm trước).' ),
		'exchange' => array( 'Sàn giao dịch', 'Giới thiệu, phí, mô tả và SEO trên trang của các sàn giao dịch.' ),
		'asset'    => array( 'Token hóa và cổ phiếu', 'Giới thiệu, thông tin nhanh và SEO trên trang tài sản token hóa và cổ phiếu.' ),
	);
	const ORDER_DEFAULT = array( 'string', 'term', 'review', 'post', 'news', 'listpage', 'coin_top', 'coin', 'exchange', 'asset' );

	public static function order() {
		$o = get_option( self::ORDER_OPT );
		$o = is_array( $o ) ? array_values( array_intersect( $o, array_keys( self::GROUPS ) ) ) : self::ORDER_DEFAULT;
		return array_merge( $o, array_diff( array_keys( self::GROUPS ), $o ) );
	}

	/**
	 * Nhóm và bậc phụ (0–4, nhỏ làm trước) của một việc.
	 * Bậc phụ: bản en trước các ngôn ngữ khác; dữ liệu coin/sàn theo hạng (1–100, 101–300, 301–1000, còn lại).
	 */
	public static function group_of( $type, $id, $lang ) {
		static $cache = array();
		$k = $type . ':' . $id . ':' . $lang;
		if ( isset( $cache[ $k ] ) ) { return $cache[ $k ]; }
		$en = $lang === 'en' ? 0 : 1;
		$g = null; $sub = $en;
		if ( in_array( $type, array( 'string', 'term', 'post', 'review' ), true ) ) {
			$g = $type;
		} elseif ( in_array( $type, array( 'news', 'newsbody', 'newsref' ), true ) ) {
			$g = 'news';
		} elseif ( $type === 'data' && class_exists( 'DB_ML_Data' ) ) {
			global $wpdb;
			$okey = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT okey FROM ' . DB_ML_Data::table() . ' WHERE id=%d', $id ) );
			$g = self::data_group( $okey );
			$sub = self::data_tier( $okey ) + $en;
		}
		return $cache[ $k ] = $g ? array( $g, min( 4, $sub ) ) : null;
	}

	private static function data_group( $okey ) {
		$p = explode( ':', $okey );
		if ( $p[0] === 'd' ) {
			if ( ( $p[1] ?? '' ) === 'exchange' ) { return 'exchange'; }
			return self::data_tier( $okey ) === 0 ? 'coin_top' : 'coin';
		}
		$pt = get_post_type( (int) ( $p[1] ?? 0 ) );
		if ( $pt === 'page' ) { return 'listpage'; }
		if ( $pt === 'exchange' ) { return 'exchange'; }
		if ( $pt === 'rwa' || $pt === 'stock' ) { return 'asset'; }
		if ( $pt === 'coin' ) { return self::data_tier( $okey ) === 0 ? 'coin_top' : 'coin'; }
		return null;
	}

	/** 0: hạng 1–100 (hoặc trang), 1: 101–300, 2: 301–1000, 3: còn lại — theo DB_ML_Data::priority() */
	private static function data_tier( $okey ) {
		$t = (int) DB_ML_Data::priority( $okey, 'en' ) - 40;
		return $t <= 0 ? 0 : ( $t <= 2 ? 1 : ( $t <= 4 ? 2 : 3 ) );
	}

	/** Giữ nguyên số ưu tiên: bài vừa sửa (<10) và bài viết đang chờ bản tiếng Anh (>=60). Mọi việc khác (kể cả việc đang hoãn) theo bảng thứ tự. */
	private static function keep( $pri, $type ) { return $pri < 10 || ( $type === 'post' && $pri >= 60 ); }

	/** Số ưu tiên của nhóm: vị trí i -> 10 + 5i (+ bậc phụ). */
	public static function job_priority( $pri, $type, $id, $lang ) {
		if ( self::keep( (int) $pri, $type ) ) { return $pri; }
		$g = self::group_of( $type, $id, $lang );
		if ( ! $g ) { return $pri; }
		static $pos = null;
		if ( $pos === null ) { $pos = array_flip( self::order() ); }
		return 10 + 5 * (int) $pos[ $g[0] ] + $g[1];
	}

	/** Áp thứ tự hiện tại cho mọi việc đang chờ (trừ bài vừa sửa và việc phải chờ bản en). Trả số việc đổi. */
	public static function reorder_pending() {
		global $wpdb;
		$t = self::jobs();
		if ( ! $t ) { return 0; }
		$by = array(); $n = 0;
		$last = 0;
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, obj_type, obj_id, lang, priority FROM $t WHERE status='pending' AND id > %d ORDER BY id LIMIT 5000", $last ) );
			foreach ( $rows as $r ) {
				$last = (int) $r->id;
				$p = (int) $r->priority;
				if ( self::keep( $p, $r->obj_type ) ) { continue; }
				$new = self::job_priority( 10, $r->obj_type, (int) $r->obj_id, $r->lang );
				if ( $new !== $p ) { $by[ $new ][] = (int) $r->id; }
			}
		} while ( count( $rows ) === 5000 );
		foreach ( $by as $pri => $ids ) {
			foreach ( array_chunk( $ids, 1000 ) as $chunk ) {
				$n += (int) $wpdb->query( "UPDATE $t SET priority=" . (int) $pri . " WHERE status='pending' AND id IN (" . implode( ',', $chunk ) . ')' );
			}
		}
		return $n;
	}

	/** Số việc đang chờ theo nhóm (lưu tạm 5 phút) */
	private static function group_counts() {
		$c = get_transient( 'db_tw_group_counts' );
		if ( is_array( $c ) ) { return $c; }
		global $wpdb;
		$t = self::jobs();
		$c = array_fill_keys( array_keys( self::GROUPS ), 0 );
		foreach ( $wpdb->get_results( "SELECT obj_type, COUNT(*) n FROM $t WHERE status IN ('pending','claimed') AND obj_type<>'data' GROUP BY obj_type" ) as $r ) {
			$g = self::group_of( $r->obj_type, 0, 'en' );
			if ( $g ) { $c[ $g[0] ] += (int) $r->n; }
		}
		if ( class_exists( 'DB_ML_Data' ) ) {
			$rows = $wpdb->get_results( "SELECT d.okey, COUNT(*) n FROM $t j JOIN " . DB_ML_Data::table() . " d ON d.id=j.obj_id WHERE j.obj_type='data' AND j.status IN ('pending','claimed') GROUP BY d.okey" );
			foreach ( $rows as $r ) {
				$g = self::data_group( $r->okey );
				if ( $g ) { $c[ $g ] += (int) $r->n; }
			}
		}
		set_transient( 'db_tw_group_counts', $c, 5 * MINUTE_IN_SECONDS );
		return $c;
	}

	private static function order_section() {
		wp_enqueue_script( 'jquery-ui-sortable' );
		$counts = self::group_counts();
		echo '<h2 id="db-tw-order">Thứ tự ưu tiên công việc</h2>';
		echo '<p class="description">Kéo các dòng lên/xuống (hoặc bấm ▲ ▼) rồi bấm <strong>Lưu thứ tự</strong>. Nhóm ở trên được các máy dịch làm trước. '
			. 'Áp dụng ngay cho việc đang chờ và cả việc mới xếp hàng. Trong mỗi nhóm, bản tiếng Anh làm trước các ngôn ngữ khác; coin/sàn hạng cao làm trước. '
			. 'Hai trường hợp không đổi: bài biên tập viên vừa sửa (luôn làm ngay) và bản dịch đang chờ bản tiếng Anh xong.</p>';
		echo self::form_open( 'order' ); // phpcs:ignore
		echo '<table class="widefat striped db-tw-order"><thead><tr><th style="width:36px"></th><th style="width:40px">#</th><th>Loại công việc</th><th>Gồm những gì</th><th style="width:110px">Đang chờ</th><th style="width:70px"></th></tr></thead><tbody id="db-tw-order-rows">';
		foreach ( self::order() as $i => $g ) {
			list( $name, $desc ) = self::GROUPS[ $g ];
			echo '<tr><td class="db-tw-drag" title="Kéo để đổi thứ tự">☰</td><td class="db-tw-pos">' . ( $i + 1 ) . '</td><td><strong>' . esc_html( $name ) . '</strong><input type="hidden" name="order[]" value="' . esc_attr( $g ) . '"></td>'
				. '<td>' . esc_html( $desc ) . '</td><td>' . ( $counts[ $g ] ? number_format_i18n( $counts[ $g ] ) . ' việc' : '—' ) . '</td>'
				. '<td><button type="button" class="button button-small db-tw-up" aria-label="Lên">▲</button> <button type="button" class="button button-small db-tw-down" aria-label="Xuống">▼</button></td></tr>';
		}
		echo '</tbody></table><p><button type="submit" class="button button-primary">Lưu thứ tự</button> <span class="description">Số việc đang chờ cập nhật 5 phút một lần.</span></p></form>';
		echo '<style>.db-tw-order .db-tw-drag{cursor:move;font-size:16px;color:#787c82;text-align:center}.db-tw-order tr.ui-sortable-helper{background:#f0f6fc;display:table}.db-tw-order .ui-sortable-placeholder{visibility:visible!important;background:#f6f7f7}</style>';
		echo "<script>jQuery(function($){var tb=$('#db-tw-order-rows');function num(){tb.find('tr').each(function(i){ $(this).find('.db-tw-pos').text(i+1); });}"
			. "if(tb.sortable){tb.sortable({handle:'.db-tw-drag',axis:'y',update:num,helper:function(e,tr){tr.children().each(function(){ $(this).width($(this).width()); });return tr;}});}"
			. "tb.on('click','.db-tw-up',function(){var r=$(this).closest('tr');r.prev().before(r);num();});"
			. "tb.on('click','.db-tw-down',function(){var r=$(this).closest('tr');r.next().after(r);num();});});</script>";
	}

	/* ------------------------------------------------------------------ trang quản trị */

	public static function menu() {
		$lost = 0;
		if ( self::ready() ) {
			foreach ( self::machines() as $m ) { if ( in_array( self::status( $m )[0], array( 'lost', 'warn' ), true ) ) { $lost++; } }
		}
		$badge = $lost ? ' <span class="awaiting-mod">' . $lost . '</span>' : '';
		add_menu_page( 'Máy dịch AI', 'Máy dịch AI' . $badge, 'manage_options', self::SLUG, array( __CLASS__, 'page' ), 'dashicons-desktop', 81 );
	}

	private static function machines() {
		global $wpdb;
		return $wpdb->get_results( 'SELECT * FROM ' . self::table() . ' ORDER BY enabled DESC, id' ) ?: array();
	}

	/** [mã, nhãn] trạng thái của một máy */
	public static function status( $m ) {
		if ( ! (int) $m->enabled ) { return array( 'off', 'Đã khoá' ); }
		if ( ! $m->last_seen ) { return array( 'new', 'Chưa kết nối' ); }
		$age = time() - strtotime( $m->last_seen . ' UTC' );
		$info = json_decode( (string) $m->info, true ) ?: array();
		// Đang giữ việc và vẫn liên lạc gần đây (việc dài: worker gọi /extend, nên không giới hạn theo cur_since)
		// Hoặc mới nhận việc chưa quá BUSY_MAX: worker/máy chủ chưa có /extend, /progress thì im lặng suốt lúc dịch
		$busy = (string) $m->cur_jobs !== '' && ( $age <= self::BUSY_SEEN
			|| ( $m->cur_since && time() - strtotime( $m->cur_since . ' UTC' ) < self::BUSY_MAX ) );
		if ( $busy ) { return array( 'busy', 'Đang dịch' ); }
		if ( $age > self::ONLINE ) { return array( 'lost', 'Mất kết nối' ); }
		if ( isset( $info['ollama'] ) && ! $info['ollama'] ) { return array( 'warn', 'Ollama chưa sẵn sàng' ); }
		return array( 'idle', 'Chờ việc' );
	}

	private static function ago( $utc ) {
		if ( ! $utc ) { return '—'; }
		$ts = strtotime( $utc . ' UTC' );
		return esc_html( human_time_diff( $ts, time() ) . ' trước' );
	}

	private static function form_open( $do, $id = 0, $confirm = '' ) {
		$h = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline"' . ( $confirm ? ' onsubmit="return confirm(' . esc_attr( wp_json_encode( $confirm ) ) . ')"' : '' ) . '>';
		$h .= '<input type="hidden" name="action" value="db_tw"><input type="hidden" name="do" value="' . esc_attr( $do ) . '">';
		if ( $id ) { $h .= '<input type="hidden" name="id" value="' . (int) $id . '">'; }
		return $h . wp_nonce_field( 'db_tw', '_wpnonce', true, false );
	}

	private static function button( $do, $id, $label, $confirm = '', $class = 'button button-small' ) {
		return self::form_open( $do, $id, $confirm ) . '<button class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form> ';
	}

	/** Ô chọn loại việc + model + ngữ cảnh, dùng cho form thêm và sửa máy */
	private static function cfg_fields( array $cfg ) {
		$only = (array) ( $cfg['only'] ?? array() );
		$h = '<p><strong>Loại việc giao cho máy này</strong> <span class="description">(có hiệu lực ngay)</span>: ';
		foreach ( self::TYPES as $k => $label ) {
			$h .= '<label style="margin-right:12px"><input type="checkbox" name="only[]" value="' . esc_attr( $k ) . '"' . checked( ! $only || in_array( $k, $only, true ), true, false ) . '> ' . esc_html( $label ) . '</label>';
		}
		$h .= '</p><p><label><strong>Model Ollama:</strong> <input type="text" name="model" class="regular-text" value="' . esc_attr( $cfg['model'] ?? self::DEFAULT_MODEL ) . '"></label> ';
		$h .= '<label style="margin-left:12px"><strong>Ngữ cảnh (num_ctx):</strong> <input type="number" name="num_ctx" min="0" max="65536" step="1024" style="width:90px" value="' . esc_attr( (int) ( $cfg['num_ctx'] ?? 0 ) ?: '' ) . '" placeholder="16384"></label></p>';
		return $h;
	}

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) { return; }
		self::maybe_install();
		global $wpdb;
		$jobs = self::jobs();
		echo '<div class="wrap db-tw"><h1>Máy dịch AI</h1>';
		self::styles();

		if ( ! $jobs ) {
			echo '<div class="notice notice-error"><p>Cần bật plugin <strong>Đa ngôn ngữ</strong>: hàng đợi và API dịch nằm ở đó.</p></div></div>';
			return;
		}
		if ( ! defined( 'DB_ML_API::AUTH_FILTER' ) ) {
			echo '<div class="notice notice-warning"><p>Plugin Đa ngôn ngữ chưa có bộ lọc <code>db_ml_worker_auth</code>: token riêng của từng máy chưa dùng được.</p></div>';
		}

		$flash = get_transient( 'db_tw_flash_' . get_current_user_id() );
		if ( $flash ) {
			delete_transient( 'db_tw_flash_' . get_current_user_id() );
			echo '<div class="notice notice-success"><p>' . esc_html( $flash['msg'] ) . '</p>';
			if ( ! empty( $flash['config'] ) ) { self::setup_steps( $flash ); }
			echo '</div>';
		}

		echo '<p class="db-tw-livebar"><label><input type="checkbox" id="db-tw-auto" checked> Cập nhật trực tiếp (4 giây một lần)</label> <span class="description" id="db-tw-stamp"></span></p>';
		echo '<div id="db-tw-live">';
		self::live();
		echo '</div>';
		self::failed_table();
		if ( class_exists( 'DB_TW_Fixes' ) ) { DB_TW_Fixes::admin_box(); }
		self::order_section();
		self::add_form();
		self::how_it_works( self::machines() );
		echo '</div>';
		self::live_script();
	}

	/** Phần trang cập nhật trực tiếp: thẻ tổng quan, bảng máy, hàng đợi */
	private static function live() {
		global $wpdb;
		$jobs = self::jobs();
		$machines = self::machines();
		$stats = $wpdb->get_results( "SELECT obj_type, lang, status, COUNT(*) n FROM $jobs GROUP BY 1,2,3" );
		$hour = $wpdb->get_results( $wpdb->prepare( "SELECT obj_type, COUNT(*) n FROM $jobs WHERE status='done' AND updated_at >= %s GROUP BY 1", gmdate( 'Y-m-d H:i:s', time() - 3600 ) ), OBJECT_K );
		$m_ = array(); $tot = array( 'pending' => 0, 'claimed' => 0, 'done' => 0, 'failed' => 0 );
		foreach ( $stats as $s ) { $m_[ $s->obj_type ][ $s->lang ][ $s->status ] = (int) $s->n; $tot[ $s->status ] = ( $tot[ $s->status ] ?? 0 ) + (int) $s->n; }
		$online = 0;
		foreach ( $machines as $m ) { if ( in_array( self::status( $m )[0], array( 'busy', 'idle' ), true ) ) { $online++; } }
		$rate = array_sum( array_map( function ( $r ) { return (int) $r->n; }, $hour ) );

		// Tổng quan
		echo '<div class="db-tw-cards">';
		self::card( 'Máy đang hoạt động', $online . ' / ' . count( array_filter( $machines, function ( $m ) { return (int) $m->enabled; } ) ) );
		self::card( 'Việc đang chờ', number_format_i18n( $tot['pending'] ) );
		self::card( 'Đang được dịch', number_format_i18n( $tot['claimed'] ) );
		self::card( 'Xong trong 60 phút qua', number_format_i18n( $rate ) );
		self::card( 'Việc lỗi', number_format_i18n( $tot['failed'] ), $tot['failed'] ? 'bad' : '' );
		$eta = self::eta( $m_ );
		if ( ! $eta['left'] ) {
			self::card( 'Ước tính hoàn thành', 'Xong hết', 'ok' );
		} elseif ( ! $eta['online'] ) {
			self::card( 'Ước tính hoàn thành', 'Không có máy chạy', 'bad', 'Bật một máy dịch để hàng đợi chạy tiếp' );
		} else {
			self::card( 'Ước tính hoàn thành', '~' . self::dur( $eta['total'] ), 'eta',
				'Khoảng ' . wp_date( 'H:i d/m', time() + (int) $eta['total'] ) . ' · ' . $eta['online'] . ' máy' );
		}
		echo '</div>';

		self::machines_table( $machines );
		self::assign_table( $machines, $m_ );
		self::queue_table( $m_, $eta );
	}

	/* ------------------------------------------------------------------ ước tính thời gian */

	/** Giây trung bình cho một việc mỗi loại khi chưa có số đo */
	const DEFAULT_SECS = array( 'post' => 180, 'newsbody' => 60, 'newsref' => 60, 'news' => 5, 'term' => 2, 'string' => 2, 'data' => 25, 'review' => 30, 'verify' => 20 );

	/**
	 * Giây máy cần cho một việc mỗi loại, đo trên việc xong 3 ngày qua.
	 * Worker lấy chữ giao diện theo lô: các việc cùng lần nhận (cùng claimed_at) chạy nối nhau,
	 * nên thời gian của cả lô là việc xong sau cùng, chia đều cho số việc trong lô.
	 */
	private static function speeds() {
		global $wpdb;
		$jobs = self::jobs();
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT obj_type, SUM(mx) s, SUM(n) n FROM (
				SELECT obj_type, claimed_at, COUNT(*) n, LEAST(3600, GREATEST(0, MAX(TIMESTAMPDIFF(SECOND, claimed_at, updated_at)))) mx
				FROM $jobs WHERE status='done' AND claimed_at IS NOT NULL AND updated_at >= %s GROUP BY obj_type, claimed_at
			) b GROUP BY obj_type",
			gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS )
		), OBJECT_K );
		$out = self::DEFAULT_SECS;
		foreach ( $rows as $k => $r ) {
			if ( (int) $r->n >= 5 ) { $out[ $k ] = max( 0.5, (float) $r->s / (int) $r->n ); }
		}
		return $out;
	}

	/**
	 * Ước tính thời gian còn lại: việc đang chờ × giây mỗi việc, chia cho số máy đang chạy nhận loại đó.
	 * Tổng: các máy làm song song, nên tổng giây máy / số máy đang chạy, nhưng không sớm hơn loại chậm nhất (loại chỉ ít máy nhận).
	 * Trả về left (số việc còn), online, total (giây), types[type] = [left, secs, machines, eta].
	 */
	private static function eta( $m_ ) {
		$secs = self::speeds();
		$online = self::online_count();
		$out = array( 'left' => 0, 'online' => $online, 'total' => 0, 'types' => array() );
		$work = 0;
		foreach ( $m_ as $type => $langs ) {
			$left = 0;
			foreach ( $langs as $c ) { $left += ( $c['pending'] ?? 0 ) + ( $c['claimed'] ?? 0 ); }
			if ( ! $left ) { continue; }
			$sec = $secs[ $type ] ?? 30;
			$n = self::online_count( $type );
			$out['types'][ $type ] = array( 'left' => $left, 'secs' => $sec, 'machines' => $n, 'eta' => $n ? $left * $sec / $n : null );
			$out['left'] += $left;
			$work += $left * $sec;
		}
		// Loại nào chỉ ít máy nhận thì tổng không thể xong sớm hơn loại đó
		$slowest = 0;
		foreach ( $out['types'] as $t ) { if ( $t['eta'] !== null ) { $slowest = max( $slowest, $t['eta'] ); } }
		$out['total'] = $online ? max( $work / $online, $slowest ) : null;
		return $out;
	}

	/** 5400 → "1 giờ 30 phút" */
	private static function dur( $s ) {
		$s = (int) round( $s );
		if ( $s < 90 ) { return 'dưới 2 phút'; }
		$m = (int) round( $s / 60 );
		if ( $m < 60 ) { return $m . ' phút'; }
		$h = intdiv( $m, 60 ); $m %= 60;
		if ( $h < 24 ) { return $h . ' giờ' . ( $m ? ' ' . $m . ' phút' : '' ); }
		$d = intdiv( $h, 24 ); $h %= 24;
		return $d . ' ngày' . ( $h ? ' ' . $h . ' giờ' : '' );
	}

	private static function type_names( array $keys ) {
		return implode( ', ', array_map( function ( $k ) { return self::TYPES[ $k ] ?? $k; }, $keys ) );
	}

	/** Bảng phân công: mỗi loại việc lúc này do máy nào làm, máy nào dự phòng */
	private static function assign_table( $machines, $m_ ) {
		$on = array_filter( $machines, function ( $m ) { return (int) $m->enabled; } );
		if ( ! $on ) { return; }
		$pids = self::primary_ids();
		echo '<h2>Phân công việc</h2><table class="widefat striped db-tw-assign"><thead><tr><th>Loại việc</th><th>Đang chờ</th><th>Máy làm lúc này</th><th>Dự phòng</th></tr></thead><tbody>';
		foreach ( self::TYPES as $k => $label ) {
			$now = array(); $backup = array();
			foreach ( $on as $m ) {
				if ( ! in_array( $k, self::assigned( $m ), true ) ) { continue; }
				$name = esc_html( $m->name ) . ( in_array( (int) $m->id, $pids, true ) ? ' ★' : '' );
				if ( ! in_array( $k, self::allowed_types( $m, $machines ), true ) ) { $backup[] = $name . ' <span class="description">(khi máy ưu tiên tắt)</span>'; continue; }
				if ( in_array( $k, self::NEED_CAPS, true ) && ! in_array( $k, (array) ( ( json_decode( (string) $m->info, true ) ?: array() )['caps'] ?? array() ), true ) ) {
					$backup[] = $name . ' <span class="description">(worker cũ, cần cập nhật worker)</span>';
					continue;
				}
				$now[] = self::available( $m ) ? $name : $name . ' <span class="description">(' . esc_html( self::status( $m )[1] ) . ')</span>';
			}
			$pending = 0;
			foreach ( (array) ( $m_[ $k ] ?? array() ) as $c ) { $pending += (int) ( $c['pending'] ?? 0 ); }
			$none = ! $now ? '<span class="bad">Không máy nào nhận</span>' : implode( ', ', $now );
			echo '<tr><td><strong>' . esc_html( $label ) . '</strong></td><td>' . number_format_i18n( $pending ) . '</td><td>' . $none . '</td><td>' . ( $backup ? implode( ', ', $backup ) : '—' ) . '</td></tr>';
		}
		echo '</tbody></table><p class="description">Đổi loại việc của từng máy ở nút “Sửa” trong bảng máy, có hiệu lực ngay. ';
		echo $pids ? 'Máy ★ là máy ưu tiên (chọn được nhiều máy): loại việc giao cho chúng chỉ các máy ưu tiên đang hoạt động cùng chia nhau làm; máy ưu tiên nào tắt thì máy ưu tiên còn lại làm tiếp, máy khác làm phần còn lại và chỉ làm thay khi không còn máy ưu tiên nào chạy.' : 'Chưa có máy ưu tiên: các máy cùng nhận loại việc chung, máy nào hỏi trước lấy trước.';
		echo '</p>';
	}

	public static function ajax_live() {
		if ( ! current_user_can( 'manage_options' ) ) { wp_send_json_error( null, 403 ); }
		check_ajax_referer( 'db_tw_live' );
		if ( ! self::jobs() ) { wp_send_json_error(); }
		ob_start();
		self::live();
		wp_send_json_success( array( 'html' => ob_get_clean(), 't' => time() ) );
	}

	/**
	 * Hỏi admin-ajax mỗi 4 giây, thay vùng #db-tw-live (không tải lại cả trang). Tạm dừng khi tab ẩn,
	 * khi đang mở ô “Sửa” hoặc đang thao tác trong vùng đó. Ô [data-t0] đếm giây tại chỗ giữa hai lần hỏi.
	 */
	private static function live_script() {
		$url = add_query_arg( array( 'action' => 'db_tw_live', '_ajax_nonce' => wp_create_nonce( 'db_tw_live' ) ), admin_url( 'admin-ajax.php' ) );
		?>
<script>
(function () {
	var box = document.getElementById('db-tw-live'), auto = document.getElementById('db-tw-auto'), stamp = document.getElementById('db-tw-stamp');
	var url = <?php echo wp_json_encode( $url ); ?>, off = <?php echo (int) time(); ?> - Date.now() / 1000, busy = false, fails = 0;
	function fmt(s) {
		var h = Math.floor(s / 3600), m = Math.floor(s % 3600 / 60), x = s % 60;
		return (h ? h + ':' + (m < 10 ? '0' : '') : '') + m + ':' + (x < 10 ? '0' : '') + x;
	}
	function tick() {
		var now = Date.now() / 1000 + off;
		box.querySelectorAll('[data-t0]').forEach(function (e) { e.textContent = fmt(Math.max(0, Math.floor(now - e.getAttribute('data-t0')))); });
	}
	function load() {
		if (busy || !auto.checked || document.hidden) { return; }
		var a = document.activeElement;
		if ((a && a !== document.body && box.contains(a) && /INPUT|TEXTAREA|SELECT|BUTTON/.test(a.tagName)) || box.querySelector('details[open]')) { return; }
		busy = true;
		fetch(url, { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (j) {
			if (!j || !j.success) { throw 0; }
			box.innerHTML = j.data.html;
			off = j.data.t - Date.now() / 1000;
			fails = 0;
			tick();
			stamp.textContent = 'cập nhật lúc ' + new Date().toLocaleTimeString('vi-VN');
		}).catch(function () {
			stamp.textContent = ++fails > 2 ? 'không cập nhật được, tải lại trang để kiểm tra đăng nhập' : '';
		}).then(function () { busy = false; });
	}
	setInterval(load, 4000);
	setInterval(tick, 1000);
	document.addEventListener('visibilitychange', load);
	auto.addEventListener('change', load);
	tick();
})();
</script>
		<?php
	}

	private static function card( $label, $value, $cls = '', $note = '' ) {
		echo '<div class="db-tw-card ' . esc_attr( $cls ) . '"><div class="v">' . esc_html( $value ) . '</div><div class="l">' . esc_html( $label ) . '</div>'
			. ( $note !== '' ? '<div class="n">' . esc_html( $note ) . '</div>' : '' ) . '</div>';
	}

	private static function machines_table( $machines ) {
		global $wpdb;
		echo '<h2>Các máy</h2>';
		if ( ! $machines ) { echo '<p>Chưa có máy nào. Thêm máy ở mục <a href="#db-tw-add">Thêm máy</a>.</p>'; return; }
		echo '<table class="widefat striped"><thead><tr><th>Máy</th><th>Trạng thái</th><th>Liên lạc lần cuối</th><th>Máy tính / model</th><th>Đang làm</th><th>Tổng</th><th>Lỗi gần nhất</th><th></th></tr></thead><tbody>';
		$open_fail = self::open_fails();
		foreach ( $machines as $m ) {
			list( $code, $label ) = self::status( $m );
			$info = json_decode( (string) $m->info, true ) ?: array();
			$cfg = json_decode( (string) $m->cfg, true ) ?: array();
			$today = $m->day === wp_date( 'Y-m-d' );

			$ids = array_slice( array_filter( array_map( 'intval', explode( ',', (string) $m->cur_jobs ) ) ), 0, 5 );
			$cur = $ids ? self::doing( $m, $ids ) : '—';
			$cur .= self::recent( $m );

			$pc = array();
			if ( ! empty( $info['host'] ) ) { $pc[] = '<strong>' . esc_html( $info['host'] ) . '</strong>'; }
			if ( ! empty( $info['ram_gb'] ) ) { $pc[] = esc_html( $info['ram_gb'] . ' GB RAM' ); }
			$pc[] = '<code>' . esc_html( $info['model'] ?? ( $cfg['model'] ?? self::DEFAULT_MODEL ) ) . '</code>';
			$given = (array) ( $cfg['only'] ?? array() );
			$pc[] = 'Được giao: ' . esc_html( $given === array( 'none' ) ? 'không việc nào' : ( $given ? self::type_names( $given ) : 'mọi loại' ) );
			$lost = array_diff( self::assigned( $m ), self::allowed_types( $m, $machines ) );
			if ( $lost ) { $pc[] = '<span class="description">Đang nhường máy ưu tiên: ' . esc_html( self::type_names( $lost ) ) . '</span>'; }
			if ( ! empty( $info['only'] ) ) { $pc[] = '<span class="description">worker.json chỉ xin: ' . esc_html( self::type_names( (array) $info['only'] ) ) . '</span>'; }
			if ( ! empty( $info['ver'] ) ) { $pc[] = '<span class="description">worker ' . esc_html( $info['ver'] ) . '</span>'; }

			echo '<tr>';
			$is_primary = self::is_primary( $m );
			echo '<td><strong>' . esc_html( $m->name ) . '</strong>' . ( $is_primary ? ' <span class="db-tw-prim">★ Ưu tiên</span>' : '' ) . '<br><span class="description">token …' . esc_html( $m->token_hint ) . ( (int) $m->legacy ? ' (token cũ)' : '' ) . '</span></td>';
			echo '<td><span class="db-tw-st ' . esc_attr( $code ) . '">' . esc_html( $label ) . '</span></td>';
			echo '<td>' . self::ago( $m->last_seen ) . ( $m->last_ip ? '<br><span class="description">' . esc_html( $m->last_ip ) . '</span>' : '' ) . '</td>';
			echo '<td>' . implode( '<br>', $pc ) . '</td>';
			echo '<td>' . $cur . '</td>';
			// Tổng việc xong; lỗi chỉ đếm việc còn hỏng (đã làm lại xong thì không tính)
			echo '<td>' . number_format_i18n( (int) $m->done_total )
				. ( $today && $m->done_day ? '<br><span class="description">+' . number_format_i18n( (int) $m->done_day ) . ' hôm nay</span>' : '' )
				. ( ! empty( $open_fail[ $m->name ] ) ? '<br><span class="bad">' . number_format_i18n( (int) $open_fail[ $m->name ] ) . ' lỗi</span>' : '' ) . '</td>';
			echo '<td class="db-tw-err">' . ( $m->last_error ? esc_html( wp_trim_words( $m->last_error, 25 ) ) . '<br><span class="description">' . self::ago( $m->last_error_at ) . '</span>' : '—' ) . '</td>';
			echo '<td class="db-tw-actions">';
			echo self::button( 'primary', $m->id, $is_primary ? 'Bỏ ưu tiên' : 'Đặt ưu tiên', $is_primary ? '' : 'Đặt “' . $m->name . '” làm máy ưu tiên? Loại việc giao cho máy ưu tiên chỉ các máy ưu tiên đang hoạt động làm (có thể chọn nhiều máy, máy nào tắt thì máy kia làm tiếp).', $is_primary ? 'button button-small' : 'button button-small button-primary' );
			echo self::button( 'toggle', $m->id, (int) $m->enabled ? 'Khoá' : 'Mở khoá', (int) $m->enabled ? 'Khoá máy này? Nó sẽ không gọi được API, việc đang giữ trả về hàng đợi.' : '' );
			echo self::button( 'regen', $m->id, 'Token mới', 'Tạo token mới? Token đang dùng trên máy này hết hiệu lực ngay.' );
			if ( $ids ) { echo self::button( 'release', $m->id, 'Trả việc', 'Trả các việc máy này đang giữ về hàng đợi? Chỉ nên làm khi máy đã tắt.' ); }
			echo self::button( 'delete', $m->id, 'Xoá', 'Xoá máy “' . $m->name . '”? Token của nó không dùng được nữa.', 'button button-small button-link-delete' );
			echo '<details><summary>Sửa</summary>' . self::form_open( 'save', $m->id );
			echo '<p><label><strong>Tên:</strong> <input type="text" name="name" value="' . esc_attr( $m->name ) . '"></label></p>' . self::cfg_fields( $cfg );
			echo '<p><button class="button button-primary button-small">Lưu</button></p></form></details>';
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Số việc còn đang ở trạng thái lỗi (chưa sửa), theo máy (tên trong [ ] đầu lỗi = máy làm hỏng lần cuối).
	 * Việc đã đưa về hàng đợi (thử lại, tự thử lại, nguồn đổi) thì không tính; lỗi lại tới mức “failed” thì hiện lại.
	 */
	private static function open_fails() {
		global $wpdb;
		if ( ! self::jobs() ) { return array(); }
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT SUBSTRING_INDEX(SUBSTRING(error, 2), '] ', 1) AS m, COUNT(*) AS n FROM " . self::jobs() . " WHERE status='failed' AND error LIKE %s GROUP BY m",
			$wpdb->esc_like( '[' ) . '%'
		) );
		$out = array();
		foreach ( (array) $rows as $r ) { $out[ (string) $r->m ] = (int) $r->n; }
		return $out;
	}

	/** Ô “Đang làm”: việc đang giữ, phần đang dịch, thanh tiến độ, tốc độ (worker từ 2026.12.11c gửi /progress) */
	private static function doing( $m, $ids ) {
		global $wpdb;
		$all = count( array_filter( explode( ',', (string) $m->cur_jobs ) ) );
		$rows = $wpdb->get_results( 'SELECT id, obj_type, obj_id, lang FROM ' . self::jobs() . ' WHERE id IN (' . implode( ',', $ids ) . ')' );
		$h = '';
		if ( $all > 1 ) {
			$types = array_unique( array_map( function ( $r ) { return ( self::TYPES[ $r->obj_type ] ?? $r->obj_type ) . ' → ' . strtoupper( $r->lang ); }, $rows ) );
			$h .= '<strong>' . (int) $all . ' việc</strong> · ' . esc_html( implode( ', ', $types ) );
		} elseif ( $rows ) {
			$r = $rows[0];
			$h .= '<span class="description">#' . (int) $r->id . ' ' . esc_html( ( self::TYPES[ $r->obj_type ] ?? $r->obj_type ) . ' → ' . strtoupper( $r->lang ) ) . '</span><br>' . self::job_label( $r );
		}
		$since = $m->cur_since ? strtotime( $m->cur_since . ' UTC' ) : 0;
		$p = json_decode( (string) $m->progress, true );
		$fresh = is_array( $p ) && $m->progress_at && strtotime( $m->progress_at . ' UTC' ) >= $since;
		if ( $fresh && ! empty( $p['total'] ) ) {
			$pct = min( 100, (int) floor( 100 * (int) $p['done'] / max( 1, (int) $p['total'] ) ) );
			$h .= '<div class="db-tw-bar"><span style="width:' . $pct . '%"></span></div>';
			$line = array();
			if ( ! empty( $p['part'] ) ) { $line[] = '<strong>' . esc_html( $p['part'] ) . '</strong>'; }
			$line[] = $pct . '%';
			$el = (int) ( $p['elapsed'] ?? 0 );
			if ( $pct >= 5 && $pct < 100 && $el > 0 ) {
				$left = (int) round( $el * ( 100 - $pct ) / $pct );
				$line[] = 'còn ~' . ( $left < 90 ? $left . ' giây' : round( $left / 60 ) . ' phút' );
			}
			$h .= '<div>' . implode( ' · ', $line ) . '</div>';
		}
		$meta = array();
		if ( $since ) { $meta[] = 'đã chạy <span data-t0="' . (int) $since . '"></span>'; }
		if ( $fresh ) {
			if ( ! empty( $p['calls'] ) ) { $meta[] = (int) $p['calls'] . ' lần gọi model'; }
			if ( ! empty( $p['tps'] ) ) { $meta[] = esc_html( number_format_i18n( (float) $p['tps'], 1 ) ) . ' token/giây'; }
			if ( ! empty( $p['retries'] ) ) { $meta[] = '<span class="bad">' . (int) $p['retries'] . ' lần dịch lại</span>'; }
			if ( isset( $p['chat'] ) ) {
				// chat: giây model đã chạy cho lần gọi hiện tại, tính tới lúc báo; cộng thêm thời gian từ lúc báo
				$meta[] = 'model đang trả lời <span data-t0="' . (int) ( strtotime( $m->progress_at . ' UTC' ) - (int) $p['chat'] ) . '"></span>';
			}
			$meta[] = 'báo ' . self::ago( $m->progress_at );
		} elseif ( $since ) {
			$meta[] = '<span title="Worker cũ chưa gửi tiến độ, hoặc việc mới bắt đầu dưới 10 giây">chưa có tiến độ</span>';
		}
		return $h . '<div class="description">' . implode( ' · ', $meta ) . '</div>';
	}

	/** Mấy việc vừa xong / lỗi gần nhất của máy */
	private static function recent( $m ) {
		global $wpdb;
		$recent = array_slice( json_decode( (string) $m->recent, true ) ?: array(), 0, 3 );
		if ( ! $recent ) { return ''; }
		$ids = array();
		foreach ( $recent as $e ) { $ids = array_merge( $ids, array_map( 'intval', (array) ( $e['ids'] ?? array() ) ) ); }
		$rows = $ids ? $wpdb->get_results( 'SELECT id, obj_type, obj_id, lang FROM ' . self::jobs() . ' WHERE id IN (' . implode( ',', array_unique( $ids ) ) . ')', OBJECT_K ) : array();
		$h = '<ul class="db-tw-recent">';
		foreach ( $recent as $e ) {
			$ok = (int) ( $e['fail'] ?? 0 ) === 0;
			$first = $rows[ (int) ( ( $e['ids'] ?? array( 0 ) )[0] ?? 0 ) ] ?? null;
			$what = $first ? ( self::TYPES[ $first->obj_type ] ?? $first->obj_type ) . ' → ' . strtoupper( $first->lang ) : 'việc';
			$label = (int) $e['n'] > 1
				? esc_html( (int) $e['ok'] . '/' . (int) $e['n'] . ' ' . $what )
				: ( $first ? self::job_label( $first ) . ' <span class="description">(' . esc_html( $what ) . ')</span>' : '#' . (int) ( $e['ids'][0] ?? 0 ) );
			$secs = isset( $e['secs'] ) && $e['secs'] !== null ? ' trong ' . ( $e['secs'] < 90 ? (int) $e['secs'] . ' giây' : round( $e['secs'] / 60 ) . ' phút' ) : '';
			$h .= '<li><span class="' . ( $ok ? 'ok' : 'bad' ) . '">' . ( $ok ? '✓' : '✗' ) . '</span> ' . $label . '<span class="description">' . esc_html( $secs ) . ', ' . self::ago( gmdate( 'Y-m-d H:i:s', (int) $e['at'] ) ) . '</span></li>';
		}
		return $h . '</ul>';
	}

	private static function queue_table( $m_, $eta ) {
		echo '<h2>Hàng đợi dịch</h2><table class="widefat striped db-tw-q"><thead><tr><th>Loại</th>';
		foreach ( self::LANGS as $l ) { echo '<th>' . esc_html( strtoupper( $l ) ) . '</th>'; }
		echo '<th>Mỗi việc mất</th><th>Ước tính còn</th></tr></thead><tbody>';
		foreach ( self::TYPES as $k => $label ) {
			$pending = 0;
			echo '<tr><td><strong>' . esc_html( $label ) . '</strong></td>';
			foreach ( self::LANGS as $l ) {
				$c = $m_[ $k ][ $l ] ?? array();
				$pending += ( $c['pending'] ?? 0 ) + ( $c['claimed'] ?? 0 );
				$parts = array();
				foreach ( array( 'pending' => 'chờ', 'claimed' => 'đang dịch', 'done' => 'xong', 'failed' => 'lỗi' ) as $st => $vn ) {
					if ( ! empty( $c[ $st ] ) ) { $parts[] = '<span class="q-' . $st . '">' . number_format_i18n( $c[ $st ] ) . ' ' . $vn . '</span>'; }
				}
				echo '<td>' . ( $parts ? implode( '<br>', $parts ) : '—' ) . '</td>';
			}
			$t = $eta['types'][ $k ] ?? null;
			if ( ! $pending || ! $t ) {
				$left = 'xong hết'; $per = '—';
			} else {
				$per = $t['secs'] < 60 ? round( $t['secs'], $t['secs'] < 10 ? 1 : 0 ) . ' giây' : round( $t['secs'] / 60, 1 ) . ' phút';
				$left = $t['eta'] === null ? 'chưa có máy nhận' : '~' . self::dur( $t['eta'] ) . ( $t['machines'] > 1 ? ' (' . $t['machines'] . ' máy)' : '' );
			}
			echo '<td>' . esc_html( $per ) . '</td><td>' . esc_html( $left ) . '</td></tr>';
		}
		echo '</tbody></table><p class="description">Thời gian mỗi việc đo trên các việc xong trong 3 ngày qua (chưa đủ số đo thì dùng số ước chừng). “Ước tính còn” của một loại là khi các máy chỉ làm loại đó; việc ưu tiên cao (bài viết, tin) chạy trước nên loại ưu tiên thấp như dữ liệu coin/sàn sẽ xong muộn hơn. Ô “Ước tính hoàn thành” ở trên tính cho toàn bộ hàng đợi.</p>';
	}

	private static function job_label( $r ) {
		global $wpdb;
		if ( $r->obj_type === 'review' && class_exists( 'DB_ML_Review' ) ) {
			$c = DB_ML_Review::get( (int) $r->obj_id );
			return $c ? 'Kiểm tra: ' . self::job_label( (object) array( 'obj_type' => $c->obj_type, 'obj_id' => $c->obj_id, 'lang' => $c->lang ) ) : 'Kiểm tra #' . (int) $r->obj_id;
		}
		if ( ( $r->obj_type === 'news' || $r->obj_type === 'newsbody' ) && class_exists( 'DB_News_Watch' ) ) {
			$t = $wpdb->get_var( $wpdb->prepare( 'SELECT title FROM ' . DB_News_Watch::table() . ' WHERE id=%d', $r->obj_id ) );
			return $t !== null ? esc_html( wp_trim_words( $t, 14 ) ) : 'Tin #' . (int) $r->obj_id . ' (đã xoá)';
		}
		if ( $r->obj_type === 'post' || $r->obj_type === 'newsref' ) {
			$p = get_post( (int) $r->obj_id );
			return $p ? '<a href="' . esc_url( get_edit_post_link( $p->ID ) ) . '">' . esc_html( wp_trim_words( $p->post_title, 12 ) ) . '</a>' : 'Bài #' . (int) $r->obj_id . ' (đã xoá)';
		}
		if ( $r->obj_type === 'term' ) {
			$t = get_term( (int) $r->obj_id );
			return $t && ! is_wp_error( $t ) ? esc_html( $t->name ) : 'Chuyên mục #' . (int) $r->obj_id;
		}
		if ( $r->obj_type === 'string' ) {
			$s = $wpdb->get_var( $wpdb->prepare( 'SELECT src FROM ' . DB_ML_Queue::strings_table() . ' WHERE id=%d', $r->obj_id ) );
			return '<code>' . esc_html( mb_strimwidth( (string) $s, 0, 140, '…' ) ) . '</code>';
		}
		if ( $r->obj_type === 'data' && class_exists( 'DB_ML_Data' ) ) {
			$k = $wpdb->get_var( $wpdb->prepare( 'SELECT okey FROM ' . DB_ML_Data::table() . ' WHERE id=%d', $r->obj_id ) );
			return '<code>' . esc_html( (string) $k ) . '</code>';
		}
		return '#' . (int) $r->obj_id;
	}

	private static function failed_table() {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT * FROM ' . self::jobs() . " WHERE status='failed' ORDER BY updated_at DESC LIMIT 100" );
		echo '<h2>Việc lỗi</h2>';
		if ( ! $rows ) { echo '<p>Không có việc lỗi.</p>'; return; }
		echo '<p>' . self::button( 'retry', 0, 'Thử lại tất cả', 'Đưa tất cả việc lỗi về hàng đợi?', 'button' ) . '<span class="description">Một việc bị đánh dấu lỗi sau ' . (int) DB_ML_Queue::MAX_TRY . ' lần thử. Tên trong [ ] là máy đã làm.</span></p>';
		echo '<table class="widefat striped"><thead><tr><th>Việc</th><th>Nội dung</th><th>Lỗi</th><th>Lúc</th><th></th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			echo '<tr><td>#' . (int) $r->id . '<br>' . esc_html( ( self::TYPES[ $r->obj_type ] ?? $r->obj_type ) . ' → ' . strtoupper( $r->lang ) ) . '</td>';
			echo '<td>' . self::job_label( $r ) . '</td>';
			echo '<td class="db-tw-err">' . esc_html( (string) $r->error ) . '</td>';
			echo '<td>' . self::ago( $r->updated_at ) . '</td>';
			echo '<td>' . self::form_open( 'retry' ) . '<input type="hidden" name="job" value="' . (int) $r->id . '"><button class="button button-small">Thử lại</button></form></td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function add_form() {
		echo '<h2 id="db-tw-add">Thêm máy</h2><div class="db-tw-box">' . self::form_open( 'add' );
		echo '<p><label><strong>Tên máy:</strong> <input type="text" name="name" class="regular-text" placeholder="VD: Mac mini M6" required></label></p>';
		echo self::cfg_fields( array() );
		echo '<p class="description">Máy ít RAM nên dùng model nhỏ hơn (16 GB: <code>qwen3:8b</code>, ngữ cảnh 8192) và chỉ nhận “Dữ liệu coin/sàn”, “Chữ giao diện”, tin, để bài viết vẫn do máy chạy model lớn dịch.</p>';
		echo '<p><button class="button button-primary">Tạo máy và token</button></p></form></div>';
	}

	/** Hướng dẫn cài cho máy vừa tạo, kèm worker.json (chỉ hiện một lần) */
	private static function setup_steps( $f ) {
		$model = $f['model'] ?? self::DEFAULT_MODEL;
		echo '<ol class="db-tw-steps">';
		echo '<li>Cài <a href="https://ollama.com/download" target="_blank" rel="noopener">Ollama</a>, rồi tải model: <pre>ollama pull ' . esc_html( $model ) . '</pre></li>';
		echo '<li>Chép thư mục <code>worker/</code> của dự án sang máy đó (ví dụ <code>~/deftblock-worker</code>). Cần <code>/usr/bin/python3</code> (cài bằng <code>xcode-select --install</code>).</li>';
		echo '<li>Tạo file cấu hình với nội dung dưới đây (token chỉ hiện lần này):<pre>mkdir -p ~/.config/deftblock && nano ~/.config/deftblock/worker.json && chmod 600 ~/.config/deftblock/worker.json</pre><textarea readonly rows="9" class="large-text code" onclick="this.select()">' . esc_textarea( $f['config'] ) . '</textarea></li>';
		echo '<li>Chạy thử một vòng: <pre>cd ~/deftblock-worker && python3 worker.py --once --max=1</pre></li>';
		echo '<li>Cho chạy nền khi đăng nhập: <pre>cd ~/deftblock-worker && sed -e "s#__WORKER_DIR__#$PWD#g" -e "s#__HOME__#$HOME#g" com.deftblock.translate-worker.plist &gt; ~/Library/LaunchAgents/com.deftblock.translate-worker.plist && launchctl load ~/Library/LaunchAgents/com.deftblock.translate-worker.plist</pre></li>';
		echo '</ol>';
	}

	private static function how_it_works( $machines ) {
		$ttl = defined( 'DB_ML_Queue::CLAIM_TTL' ) ? (int) DB_ML_Queue::CLAIM_TTL / 60 : 30;
		$legacy = get_option( 'db_ml_worker_token' ) ? 'còn hiệu lực (máy “token cũ”)' : 'đã tắt';
		echo '<h2>Cách kết nối</h2><details class="db-tw-box"><summary><strong>Xem sơ đồ và chi tiết</strong></summary>';
		echo '<pre class="db-tw-diagram">Máy local (worker.py + Ollama)                       WordPress (' . esc_html( wp_parse_url( home_url(), PHP_URL_HOST ) ) . ')
──────────────────────────────                       ─────────────────────────────
worker.py ── HTTPS POST /claim ───────────────────►  đưa việc đang chờ, đánh dấu “claimed”
   │       ◄──────────────── nội dung tiếng Việt ──
   ▼
Ollama 127.0.0.1:11434 (chỉ trong máy, dịch tại chỗ)
   │
worker.py ── HTTPS POST /result, /results ────────►  kiểm tra, lưu bản dịch, “done”
          ── HTTPS POST /fail ────────────────────►  ghi lỗi, trả việc về hàng đợi
          ── HTTPS POST /ping (khi Ollama chưa chạy) ► chỉ báo còn sống</pre>';
		echo '<ul class="ul-disc">';
		echo '<li><strong>Chiều kết nối:</strong> máy local luôn chủ động gọi lên. WordPress không gọi vào máy, nên máy không cần mở cổng, IP tĩnh hay tên miền.</li>';
		echo '<li><strong>Địa chỉ API:</strong> <code>' . esc_html( rest_url( self::NS . '/' ) ) . '</code></li>';
		echo '<li><strong>Xác thực:</strong> header <code>X-DB-Token</code>. Mỗi máy một token, chỉ lưu mã băm sha256; khoá hoặc xoá một máy không ảnh hưởng máy khác. Token cũ (<code>db_ml_worker_token</code>): ' . esc_html( $legacy ) . '.</li>';
		echo '<li><strong>Thông tin máy:</strong> worker gửi kèm header <code>X-DB-Worker-Info</code> (tên máy, model, phiên bản, Ollama có chạy không).</li>';
		echo '<li><strong>Cấu hình trên máy:</strong> <code>~/.config/deftblock/worker.json</code> (url, token, và tuỳ chọn only, model, num_ctx). Chạy nền bằng launchd <code>~/Library/LaunchAgents/com.deftblock.translate-worker.plist</code>, log ở <code>~/Library/Logs/deftblock-worker.log</code>.</li>';
		echo '<li><strong>Nhiều máy cùng lúc:</strong> nhận việc bằng <code>UPDATE … WHERE status=\'pending\'</code> nên mỗi việc chỉ một máy lấy được. Bản zh/ko/ja của bài chờ bản en xong.</li>';
		echo '<li><strong>Phân công:</strong> khi máy hỏi việc, máy chủ chỉ đưa loại việc giao cho máy đó (xem bảng “Phân công việc”). Máy ưu tiên giữ riêng loại việc của nó khi đang hoạt động; máy khác tự làm thay khi nó im quá ' . (int) ( self::ONLINE / 60 ) . ' phút.</li>';
		echo '<li><strong>Máy tắt giữa chừng:</strong> việc đang giữ tự quay về hàng đợi sau ' . (int) $ttl . ' phút (hoặc bấm “Trả việc”). Mỗi việc thử tối đa ' . (int) DB_ML_Queue::MAX_TRY . ' lần.</li>';
		echo '<li><strong>Trạng thái:</strong> “Mất kết nối” khi máy im quá ' . (int) ( self::ONLINE / 60 ) . ' phút mà không giữ việc nào.</li>';
		echo '</ul></details>';
	}

	private static function styles() {
		echo '<style>
.db-tw-cards{display:flex;gap:12px;flex-wrap:wrap;margin:16px 0}
.db-tw-card{background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:12px 16px;min-width:150px}
.db-tw-card .v{font-size:24px;font-weight:600;line-height:1.2}.db-tw-card .l{color:#646970}
.db-tw-card .n{color:#646970;font-size:12px;margin-top:2px}.db-tw-card.eta{border-color:#2271b1}.db-tw-card.eta .v{color:#2271b1}.db-tw-card.ok .v{color:#008a20}
.db-tw-card.bad .v,.db-tw .bad{color:#b32d2e}
.db-tw-st{display:inline-block;padding:2px 8px;border-radius:10px;font-weight:600;white-space:nowrap}
.db-tw-st.busy{background:#d1f0dc;color:#0a5c2b}.db-tw-st.idle{background:#e6f0fa;color:#124a7a}
.db-tw-st.warn{background:#fcf0d0;color:#7a4a00}.db-tw-st.lost{background:#fbe0e0;color:#8a1f1f}
.db-tw-st.off,.db-tw-st.new{background:#ececec;color:#50575e}
.db-tw-err{max-width:340px;word-break:break-word;font-size:12px}
.db-tw-actions form{margin:0 2px 4px 0}.db-tw-actions details{margin-top:4px}
.db-tw-box{background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:8px 16px;max-width:1000px}
.db-tw-diagram{background:#f6f7f7;padding:12px;overflow:auto;font-size:12px}
.db-tw-steps pre{background:#f6f7f7;padding:6px 10px;overflow:auto;white-space:pre-wrap}
.db-tw-bar{height:6px;background:#e6e6e6;border-radius:3px;margin:6px 0 3px;max-width:260px;overflow:hidden}
.db-tw-bar span{display:block;height:100%;background:#2e9e5b;transition:width .8s}
.db-tw-recent{margin:6px 0 0;font-size:12px}.db-tw-recent li{margin:0}.db-tw-recent .ok{color:#0a5c2b}
.db-tw-livebar{margin:8px 0 0}
.db-tw-prim{display:inline-block;padding:1px 7px;border-radius:10px;background:#fff3c4;color:#7a5a00;font-size:11px;font-weight:600}
.db-tw-assign td{vertical-align:top}
.db-tw-q .q-failed{color:#b32d2e}.db-tw-q .q-claimed{color:#0a5c2b}.db-tw-q .q-done{color:#646970}
</style>';
	}
}

DB_TW::init();
require_once __DIR__ . '/learned-fixes.php'; // Lỗi đã học: quy tắc sửa lỗi dịch dùng chung (19/12)
register_activation_hook( __FILE__, array( 'DB_TW', 'install' ) );
