<?php
/**
 * Kiểm tra bản dịch, lớp 2 và 3 (lớp 1: qa.php).
 *
 * Bảng {prefix}db_tr_review: bản dịch mới nhất của mỗi (loại, ID gốc, ngôn ngữ) cùng trạng thái kiểm tra.
 *   checking  chờ máy kiểm tra (việc "review" trong hàng đợi)
 *   fix       máy kiểm tra / luật thấy lỗi: đang dịch lại kèm góp ý
 *   human     cần người duyệt (vẫn lỗi sau MAX_ROUNDS lần dịch lại, hoặc lỗi nặng sau mọi lần thử)
 *   pass      máy kiểm tra không thấy lỗi
 *   approved  người duyệt đồng ý / sửa tay
 *   stale     bản gốc đã đổi, bản dịch này bỏ
 *
 * Bài viết (post): bản dịch chỉ được lưu và đăng khi pass/approved; trong lúc chờ, bản dịch cũ (nếu có) giữ nguyên.
 * Chuyên mục, chữ giao diện, dữ liệu coin/sàn: lưu ngay khi qua lớp 1 (trang không bị trống chữ), kiểm tra sau;
 * thấy lỗi thì tự dịch lại. Lỗi nặng ở lần thử cuối: không lưu, chờ người duyệt.
 *
 * Việc "review" ưu tiên giao cho máy khác máy đã dịch (cột avoid của hàng đợi, plugin Máy dịch AI quyết định).
 */
defined( 'ABSPATH' ) || exit;

final class DB_ML_Review {
	const DB_VER = '1';
	const MAX_ROUNDS = 1;   // số lần tự dịch lại theo góp ý của máy kiểm tra (2 vòng: ~40% công dịch bài, vòng 2 phần lớn vẫn sang người duyệt)
	const PRIORITY = 20;    // sau chuyên mục/chữ (10), trước bài (30): bài đang chờ được đăng sớm
	const TYPES = array( 'post', 'term', 'string', 'data' );
	const SLUG = 'db-tr-review';
	const MANUAL = 'Dịch tay (Claude)';
	const STATUS = array( 'human' => 'Cần người duyệt', 'verify' => 'Chờ AI thẩm định', 'checking' => 'Chờ máy kiểm tra', 'fix' => 'Đang dịch lại', 'pass' => 'Máy kiểm tra đạt', 'approved' => 'Người duyệt đồng ý', 'stale' => 'Bản gốc đã đổi', 'auto' => 'Đã tự đăng (còn lời chê)' );

	public static function table() { global $wpdb; return $wpdb->prefix . 'db_tr_review'; }

	public static function install() {
		if ( get_option( 'db_ml_review_db' ) === self::DB_VER ) { return; }
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( 'CREATE TABLE ' . self::table() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			obj_type varchar(10) NOT NULL,
			obj_id bigint(20) unsigned NOT NULL,
			lang varchar(5) NOT NULL,
			src_hash char(32) NOT NULL DEFAULT '',
			data longtext NULL,
			applied tinyint(1) NOT NULL DEFAULT 0,
			status varchar(10) NOT NULL DEFAULT 'checking',
			issues longtext NULL,
			rounds tinyint(3) unsigned NOT NULL DEFAULT 0,
			by_id bigint(20) unsigned NOT NULL DEFAULT 0,
			by_name varchar(80) NOT NULL DEFAULT '',
			reviewer varchar(80) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY obj (obj_type,obj_id,lang),
			KEY st (status,updated_at)
		) {$wpdb->get_charset_collate()};" );
		update_option( 'db_ml_review_db', self::DB_VER, false );
	}

	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'install' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_post_db_tr_review', array( __CLASS__, 'action' ) );
	}

	private static function now() { return current_time( 'mysql', true ); }

	/** Máy đang gửi kết quả: {id, name} (plugin Máy dịch AI) */
	private static function machine() {
		$m = apply_filters( 'db_ml_worker_machine', null );
		return is_array( $m ) ? $m + array( 'id' => 0, 'name' => '' ) : array( 'id' => 0, 'name' => '' );
	}

	public static function row( $type, $obj_id, $lang ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE obj_type=%s AND obj_id=%d AND lang=%s', $type, $obj_id, $lang ) );
	}

	public static function get( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id=%d', $id ) );
	}

	private static function ready() { return (bool) get_option( 'db_ml_review_db' ); }

	/* ---------- Bản gốc hiện tại ---------- */

	/**
	 * Trường gốc, ngôn ngữ gốc và hash hiện tại của một mục, hoặc null nếu không còn.
	 * Hash cùng cách tính với lúc xếp việc dịch (queue_post, queue_term, string(), DB_ML_Data).
	 */
	public static function source_state( $type, $obj_id ) {
		global $wpdb;
		if ( $type === 'post' ) {
			$p = get_post( $obj_id );
			if ( ! $p || $p->post_status === 'trash' ) { return null; }
			$f = DB_ML_Queue::post_payload( $p );
			return array( 'src' => $f, 'from' => DB_ML::post_lang( $p ), 'hash' => DB_ML_Queue::hash( $f ) );
		}
		if ( $type === 'term' ) {
			$t = get_term( (int) $obj_id );
			if ( ! $t || is_wp_error( $t ) ) { return null; }
			$f = DB_ML_Queue::term_payload( $t );
			return array( 'src' => $f, 'from' => DB_ML::term_lang( $t->term_id ), 'hash' => DB_ML_Queue::hash( $f ) );
		}
		if ( $type === 'string' ) {
			$s = $wpdb->get_var( $wpdb->prepare( 'SELECT src FROM ' . DB_ML_Queue::strings_table() . ' WHERE id=%d', $obj_id ) );
			return $s === null ? null : array( 'src' => array( 'text' => $s ), 'from' => 'vi', 'hash' => md5( $s ) );
		}
		if ( $type === 'data' ) {
			$okey = $wpdb->get_var( $wpdb->prepare( 'SELECT okey FROM ' . DB_ML_Data::table() . ' WHERE id=%d', $obj_id ) );
			$s = $okey ? DB_ML_Data::source( $okey ) : null;
			$d = $s ? DB_ML_Data::job_payload( (int) $obj_id ) : null;
			return $d ? array( 'src' => $d, 'from' => $s['from'], 'hash' => DB_ML_Data::hash_of( $s['value'] ) ) : null;
		}
		return null;
	}

	/* ---------- Lớp 1: khi máy chủ nhận bản dịch ---------- */

	/**
	 * Gọi trong DB_ML_Queue::complete() trước khi lưu.
	 * @return null|WP_Error|array  null = loại không kiểm tra; WP_Error = trả việc về dịch lại (kèm lý do);
	 *                               array{hold: bool, status: string, issues: array}
	 */
	public static function gate( $job, array $data ) {
		if ( ! self::ready() || ! in_array( $job->obj_type, self::TYPES, true ) ) { return null; }
		$st = self::source_state( $job->obj_type, (int) $job->obj_id );
		if ( ! $st ) { return null; }
		$pp = DB_ML_QA::pairs( $job->obj_type, $st['src'], $data );
		$issues = DB_ML_QA::check( $pp, $job->lang, $st['from'] );
		$hard = DB_ML_QA::hard( $issues );
		if ( $hard ) {
			if ( (int) $job->attempts < DB_ML_Queue::MAX_TRY ) {
				// Góp ý cho lần dịch sau (job_payload gửi kèm), rồi trả việc về hàng đợi
				self::save( $job, $data, 'fix', $hard, false );
				return new WP_Error( 'qa', '[Kiểm tra tự động] ' . DB_ML_QA::summary( $hard ) );
			}
			// Hết lượt mà vẫn lỗi nặng: có máy Claude Haiku thì báo lỗi việc (việc vào danh sách lỗi, máy Haiku tự nhận làm lại),
			// không giữ chờ người duyệt (19/12). Không có máy Haiku: giữ cho người duyệt như cũ.
			// Không còn bước người duyệt (20/12): lỗi nặng (sót tiếng Việt, sai số…) không được đăng, việc báo lỗi như máy Haiku
			return new WP_Error( 'qa', '[Kiểm tra tự động] ' . DB_ML_QA::summary( $hard ) );
		}
		// Qua lớp 1 mà loại này không cần máy kiểm tra (lớp 2), hoặc không có máy nào kiểm tra được: lưu ngay, không giữ bài
		if ( ! self::needs_ai( $job ) || ! self::reviewer_available() ) { return null; }
		return array( 'hold' => $job->obj_type === 'post', 'status' => 'checking', 'issues' => $issues );
	}

	/**
	 * Bản dịch lại đã qua lớp 1 và được lưu mà không cần máy kiểm tra (gate() trả null): đóng dòng "Đang dịch lại" của cùng
	 * bản gốc. Không có bước này dòng kẹt ở "fix" mãi dù bản dịch mới đã hiện trên trang.
	 */
	public static function passed( $job ) {
		if ( ! self::ready() ) { return; }
		$c = self::row( $job->obj_type, (int) $job->obj_id, $job->lang );
		if ( $c && $c->status === 'fix' && $c->src_hash === $job->src_hash ) {
			self::set( $c->id, array( 'status' => 'pass', 'applied' => 1, 'issues' => '[]', 'reviewer' => 'Kiểm tra tự động' ) );
		}
	}

	/** Dòng kiểm tra còn mở (fix/checking/human) của bản gốc cũ trong khi bản dịch đã theo bản gốc $hash -> "Bản gốc đã đổi" */
	public static function stale_if_old( $type, $obj_id, $lang, $hash ) {
		if ( ! self::ready() ) { return; }
		$c = self::row( $type, $obj_id, $lang );
		if ( $c && $c->src_hash !== $hash && in_array( $c->status, array( 'fix', 'checking', 'human' ), true ) ) { self::set( $c->id, array( 'status' => 'stale' ) ); }
	}

	/** Có máy đang hoạt động nhận được việc kiểm tra (plugin Máy dịch AI trả lời qua bộ lọc; không có plugin = không) */
	public static function reviewer_available() {
		static $ok = null;
		if ( $ok === null ) { $ok = (bool) apply_filters( 'db_ml_review_available', false ); }
		return $ok;
	}

	/**
	 * Gỡ bản dịch kẹt ở "Chờ máy kiểm tra": việc kiểm tra đã lỗi hết lượt thử, hoặc chờ quá 6 giờ mà không còn máy
	 * nào kiểm tra được. Bản đang bị giữ (bài chưa đăng, applied=0) -> "Cần người duyệt" (người duyệt cho qua là đăng);
	 * bản đã hiện trên trang (chữ giao diện, chuyên mục, dữ liệu: applied=1) -> đóng lại, không làm ngập trang kiểm duyệt.
	 * Việc review còn chờ của các bản đã đóng tự bị bỏ khi có máy nhận (job_payload chỉ nhận trạng thái checking).
	 * @return int số bản đã chuyển
	 */
	public static function release_stuck() {
		if ( ! self::ready() ) { return 0; }
		global $wpdb;
		$n = 0;
		$now = self::now();
		$j = DB_ML_Queue::table();
		$n += (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " r JOIN $j j ON j.obj_type='review' AND j.obj_id=r.id AND j.lang=r.lang
			SET r.status='pass', r.reviewer=%s, r.updated_at=%s WHERE r.status='checking' AND r.applied=1 AND j.status='failed'",
			'Máy kiểm tra lỗi hết lượt thử', $now ) );
		if ( ! self::reviewer_available() ) {
			$n += (int) $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET status='pass', reviewer=%s, updated_at=%s WHERE status='checking' AND applied=1 AND updated_at < %s",
				'Không có máy kiểm tra', $now, gmdate( 'Y-m-d H:i:s', time() - 6 * HOUR_IN_SECONDS ) ) );
		}
		// Bản đang giữ (bài chưa đăng) mà việc kiểm tra hỏng hết lượt / không còn máy kiểm tra: đăng luôn (đã qua lớp 1), không chờ người
		$held = $wpdb->get_results( 'SELECT r.* FROM ' . self::table() . " r JOIN $j j ON j.obj_type='review' AND j.obj_id=r.id AND j.lang=r.lang
			WHERE r.status='checking' AND r.applied=0 AND j.status='failed' LIMIT 50" );
		if ( ! self::reviewer_available() ) {
			$held = array_merge( $held, $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE status='checking' AND applied=0 AND updated_at < %s LIMIT 50",
				gmdate( 'Y-m-d H:i:s', time() - 6 * HOUR_IN_SECONDS ) ) ) );
		}
		foreach ( $held as $c ) { self::auto_resolve( $c, '[]', 'Không có máy kiểm tra' ); $n++; }
		return $n;
	}

	/**
	 * Có cần máy kiểm tra (lớp 2) không. Mặc định bỏ cho mô tả CoinGecko (khoá d:…): gốc tiếng Anh của bên thứ ba,
	 * nhiều và ít rủi ro; lớp 1 (rỗng, lẫn ngôn ngữ, số tiền/năm lệch) vẫn chạy. Đổi được qua bộ lọc db_ml_review_ai.
	 */
	public static function needs_ai( $job ) {
		$need = true;
		if ( $job->obj_type === 'data' ) {
			global $wpdb;
			$okey = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT okey FROM ' . DB_ML_Data::table() . ' WHERE id=%d', (int) $job->obj_id ) );
			$need = strpos( $okey, 'd:' ) !== 0;
		}
		return (bool) apply_filters( 'db_ml_review_ai', $need, $job );
	}

	/**
	 * Lời báo của máy kiểm tra cho một đoạn là báo nhầm: chỉ nói về số tiền hoặc ngày tháng, mà lớp 1 so bằng phép tính
	 * thấy khớp. Model nhỏ hay báo sai kiểu "36,6 tỷ = 366亿 sai", "12/9/2025 -> 12 September 2025 sai ngày".
	 */
	/**
	 * Lời báo của máy kiểm tra chắc chắn là nhầm: trích đoạn "sai" không có trong bản dịch (tự bịa), hoặc chê ngày tháng
	 * "chưa tới / tương lai" khi ngày tháng khớp bản gốc (máy kiểm tra không biết hôm nay), hoặc chỉ chê cách phiên âm tên.
	 */
	public static function ai_noise( $src, $out, $problem, $quote, $from, $lang, $fix = '' ) {
		$quote = trim( (string) $quote );
		$norm = function ( $x ) { return preg_replace( '/[\s\p{P}]+/u', '', mb_strtolower( wp_strip_all_tags( (string) $x ) ) ); };
		// Câu "sửa" mà máy kiểm tra đề xuất trùng y đoạn nó trích từ bản dịch: chê mà không chỉ ra được cách sửa nào khác
		$nf = $norm( $fix );
		if ( mb_strlen( $nf ) >= 6 && $nf === $norm( $quote ) ) { return true; }
		// Chê con số "thiếu / dịch sai" trong khi lớp 1 so bằng phép tính thấy mọi số liệu khớp bản gốc
		// ("Số tiền 50 tỷ USD bị thiếu" mà bản dịch có "50 milyar dolar"; "3 triệu không được dịch đúng" mà có "trois millions")
		if ( preg_match( '/\d/u', $problem ) && preg_match( '/thiếu|không được dịch|dịch sai|sai số|missing|incorrect/iu', $problem )
			&& ! preg_match( '/tên|người|nghĩa|ngày|tháng|năm|quý|tăng|giảm|name|person|meaning|date|year/iu', $problem )
			&& DB_ML_QA::amounts_match( $src, $out, $from, $lang ) ) { return true; }
		if ( $quote !== '' ) {
			$nq = preg_replace( '/[\s\p{P}]+/u', '', mb_strtolower( wp_strip_all_tags( $quote ) ) );
			$nt = preg_replace( '/[\s\p{P}]+/u', '', mb_strtolower( wp_strip_all_tags( (string) $out ) ) );
			if ( $nq !== '' && mb_strpos( $nt, $nq ) === false ) { return true; }
		}
		if ( preg_match( '/chưa (tới|đến|xảy ra)|tương lai|尚未到来|未来|還沒|尚未到來|미래|아직 오지|в будущем|not yet (come|happened)|in the future/iu', $problem )
			&& DB_ML_QA::dates_match( $src, $out, $from, $lang ) ) { return true; }
		// Lời chê tự mâu thuẫn về số: cùng một con số (kèm đơn vị) nhắc lại ở cả hai vế ("10億應為10億", "100억이 100억으로 잘못")
		// trong khi số liệu bản dịch đã khớp bản gốc
		if ( preg_match_all( '/\d[\d.,]*\s*(?:億|亿|万|萬|억|만|tỷ|triệu|billion|million|%)?/u', $problem, $mm ) ) {
			$nums = array_map( function ( $x ) { return preg_replace( '/\s+/u', '', $x ); }, $mm[0] );
			if ( count( $nums ) !== count( array_unique( $nums ) ) && DB_ML_QA::amounts_match( $src, $out, $from, $lang ) ) { return true; }
		}
		// Chỉ chê cách phiên âm / ký tự của tên (フアン/ファン, 'Huang' viết khác), không nói sai người hay sai nghĩa
		if ( preg_match( '/phiên âm|cách viết tên|表記|音译|音譯|표기|transliterat|spelling of (the )?name/iu', $problem )
			&& ! preg_match( '/nghĩa|thiếu|thừa|sai người|khác người|meaning|missing|different (person|company)/iu', $problem ) ) { return true; }
		return false;
	}

	public static function false_alarm( $src, $out, $problem, $from, $lang ) {
		$meaning = '/ý nghĩa|nghĩa|thiếu|thừa|tên|meaning|missing|name/iu';
		if ( DB_ML_QA::amounts_match( $src, $out, $from, $lang )
			&& preg_match( '/số|tiền|giá trị|phần trăm|%|đơn vị|amount|number|金额|金額|数字|數字|单位|單位|금액|숫자|단위|сумма|число|единиц|cantidad|importe|valor|betrag|zahl|montant|nombre|tutar|sayı/iu', $problem )
			&& ! preg_match( '/ngày|năm|tháng|quý|date|year|tăng|giảm/iu', $problem ) && ! preg_match( $meaning, $problem ) ) { return true; }
		if ( DB_ML_QA::dates_match( $src, $out, $from, $lang )
			&& preg_match( '/ngày|tháng|năm|thời gian|thời điểm|niêm yết|ra đời|date|month|year|time|时间|時間|日期|年份|年度|날짜|시점|연도|년도|дата|год|срок|fecha|año|data|ano|datum|jahr|année|tarih|yıl/iu', $problem )
			&& ! preg_match( '/số tiền|giá|phần trăm|%|tăng|giảm|amount|price/iu', $problem ) && ! preg_match( $meaning, $problem ) ) { return true; }
		return false;
	}

	/**
	 * Lọc lại bản đang chờ người duyệt bằng false_alarm() (wp multilang review-refilter).
	 * Chỉ xét bản mà mọi lỗi đều do máy kiểm tra báo (không có lỗi tự động nặng hay góp ý của người).
	 * @return array{seen:int, pass:int, less:int, same:int}
	 */
	public static function refilter( $dry = false ) {
		global $wpdb;
		$out = array( 'seen' => 0, 'pass' => 0, 'less' => 0, 'same' => 0 );
		foreach ( $wpdb->get_results( 'SELECT * FROM ' . self::table() . " WHERE status='human'" ) as $c ) {
			$issues = (array) json_decode( (string) $c->issues, true );
			if ( ! $issues || array_filter( $issues, function ( $i ) { return ( $i['level'] ?? '' ) !== 'ai'; } ) ) { continue; }
			$st = self::source_state( $c->obj_type, (int) $c->obj_id );
			if ( ! $st || $st['hash'] !== $c->src_hash ) { continue; }
			$out['seen']++;
			$pp = DB_ML_QA::pairs( $c->obj_type, $st['src'], (array) json_decode( (string) $c->data, true ) );
			$by_label = array();
			foreach ( $pp['pairs'] as $p ) { $by_label[ $p[0] ] = $p; }
			$keep = array();
			foreach ( $issues as $i ) {
				$p = $by_label[ $i['where'] ?? '' ] ?? null;
				if ( $p && ( self::false_alarm( $p[1], $p[2], (string) ( $i['problem'] ?? '' ), $st['from'], $c->lang )
					|| self::ai_noise( $p[1], $p[2], (string) ( $i['problem'] ?? '' ), (string) ( $i['quote'] ?? '' ), $st['from'], $c->lang, (string) ( $i['fix'] ?? '' ) ) ) ) { continue; }
				$keep[] = $i;
			}
			if ( count( $keep ) === count( $issues ) ) { $out['same']++; continue; }
			if ( $keep ) {
				$out['less']++;
				if ( ! $dry ) { self::set( $c->id, array( 'issues' => wp_json_encode( $keep, JSON_UNESCAPED_UNICODE ) ) ); }
				continue;
			}
			$out['pass']++;
			if ( $dry ) { continue; }
			self::set( $c->id, array( 'status' => 'pass', 'issues' => '[]', 'reviewer' => 'Lọc lại tự động' ) );
			if ( ! (int) $c->applied ) {
				$res = self::apply( $c );
				if ( is_wp_error( $res ) ) { self::set( $c->id, array( 'status' => 'human', 'issues' => (string) $c->issues ) ); }
			}
		}
		return $out;
	}

	/** Lỗi nặng về cỡ số của cả bản dịch (DB_ML_QA::scale_issues) */
	private static function scale_errors( array $pp, $from, $lang ) {
		$out = array();
		foreach ( $pp['pairs'] as $p ) {
			foreach ( DB_ML_QA::scale_issues( (string) $p[1], (string) $p[2], $from, $lang ) as $msg ) {
				$out[] = array( 'level' => 'hard', 'where' => $p[0], 'problem' => $msg, 'src' => mb_substr( $p[1], 0, 400 ), 'out' => mb_substr( $p[2], 0, 400 ) );
			}
		}
		return $out;
	}

	/** Lưu bản dịch vào bảng kiểm tra; trạng thái checking thì xếp việc review */
	public static function save( $job, array $data, $status, array $issues, $applied ) {
		global $wpdb;
		$m = self::machine();
		if ( ! (int) $m['id'] && $m['name'] === '' ) { $m['name'] = self::MANUAL; } // nộp từ máy chủ (WP-CLI), không qua máy dịch: bản dịch tay
		$now = self::now();
		$old = self::row( $job->obj_type, (int) $job->obj_id, $job->lang );
		// Đếm vòng dịch lại theo cùng bản gốc; bản gốc đổi thì đếm lại từ đầu
		$rounds = $old && $old->src_hash === $job->src_hash ? (int) $old->rounds : 0;
		$wpdb->query( $wpdb->prepare(
			'INSERT INTO ' . self::table() . ' (obj_type,obj_id,lang,src_hash,data,applied,status,issues,rounds,by_id,by_name,reviewer,created_at,updated_at)
			 VALUES (%s,%d,%s,%s,%s,%d,%s,%s,%d,%d,%s,%s,%s,%s)
			 ON DUPLICATE KEY UPDATE src_hash=VALUES(src_hash), data=VALUES(data), applied=VALUES(applied), status=VALUES(status), issues=VALUES(issues),
			   rounds=VALUES(rounds), by_id=VALUES(by_id), by_name=VALUES(by_name), reviewer=\'\', updated_at=VALUES(updated_at)',
			$job->obj_type, $job->obj_id, $job->lang, $job->src_hash, wp_json_encode( $data, JSON_UNESCAPED_UNICODE ), $applied ? 1 : 0, $status,
			wp_json_encode( array_values( $issues ), JSON_UNESCAPED_UNICODE ), $rounds, (int) $m['id'], substr( (string) $m['name'], 0, 80 ), '', $now, $now ) );
		if ( $status === 'checking' ) {
			$c = self::row( $job->obj_type, (int) $job->obj_id, $job->lang );
			if ( $c ) { self::queue_review( $c ); }
		}
	}

	/**
	 * Mức ưu tiên của việc kiểm tra / thẩm định một bản dịch (số nhỏ làm trước). Bài viết bị giữ, chưa hiện trên trang
	 * (applied=0), đi trước mọi việc khác kể cả dịch bài mới; chữ và dữ liệu đã hiện thì $default. 19/12: bài chờ 20-50 giờ vì
	 * xếp chung hàng với dữ liệu coin đã hiện (75% lượt kiểm tra). Bản en trước: các ngôn ngữ khác chờ nó qua kiểm tra mới được dịch.
	 * Dưới 10 để bộ xếp nhóm của Máy dịch AI giữ nguyên (keep()). Bài biên tập viên vừa sửa (DB_ML_Hooks::rush): làm ngay.
	 */
	public static function held_priority( $type, $lang, $applied, $rush, $default ) {
		if ( $rush ) { return 1; }
		if ( $type !== 'post' || $applied ) { return $default; }
		return $lang === 'en' ? 8 : 9;
	}

	private static function queue_review( $c ) {
		global $wpdb;
		$pri = self::held_priority( $c->obj_type, $c->lang, (bool) (int) $c->applied, (bool) get_transient( 'db_ml_rush_' . $c->obj_type . '_' . (int) $c->obj_id ), self::PRIORITY );
		DB_ML_Queue::enqueue( 'review', (int) $c->id, $c->lang, $c->src_hash, $pri );
		// Máy đã dịch không tự kiểm tra bản của mình (khi còn máy khác nhận được việc kiểm tra)
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . DB_ML_Queue::table() . " SET avoid=%d WHERE obj_type='review' AND obj_id=%d AND lang=%s", (int) $c->by_id, (int) $c->id, $c->lang ) );
	}

	/** Góp ý gửi kèm việc dịch lại (null nếu không có) */
	public static function feedback( $type, $obj_id, $lang, $hash ) {
		if ( ! self::ready() || ! in_array( $type, self::TYPES, true ) ) { return null; }
		$c = self::row( $type, (int) $obj_id, $lang );
		if ( ! $c || $c->status !== 'fix' || $c->src_hash !== $hash ) { return null; }
		$out = array();
		foreach ( (array) json_decode( (string) $c->issues, true ) as $i ) {
			$line = ( $i['where'] ?? '' ) . ': ' . ( $i['problem'] ?? '' );
			if ( ! empty( $i['src'] ) ) { $line .= ' | Source: ' . mb_substr( $i['src'], 0, 200 ); }
			if ( ! empty( $i['out'] ) ) { $line .= ' | Wrong translation: ' . mb_substr( $i['out'], 0, 200 ); }
			if ( ! empty( $i['fix'] ) ) { $line .= ' | Suggested: ' . mb_substr( $i['fix'], 0, 200 ); }
			$out[] = $line;
			if ( count( $out ) >= 8 ) { break; }
		}
		return $out ?: null;
	}

	/** Bài đã có bản dịch đang chờ kiểm tra / chờ người duyệt cho đúng bản gốc này: không xếp dịch lại */
	public static function is_open( $type, $obj_id, $lang, $hash ) {
		if ( ! self::ready() ) { return false; }
		$c = self::row( $type, (int) $obj_id, $lang );
		return $c && $c->src_hash === $hash && in_array( $c->status, array( 'checking', 'human', 'verify' ), true );
	}

	public static function status_of( $type, $obj_id, $lang ) {
		if ( ! self::ready() ) { return null; }
		$c = self::row( $type, (int) $obj_id, $lang );
		return $c ? $c->status : null;
	}

	/* ---------- Lớp 2: việc review cho worker ---------- */

	/** Payload việc review: các cặp đoạn gốc / dịch, gợi ý của lớp 1. null = không còn việc (dòng bị xoá) */
	public static function job_payload( $cid ) {
		$c = self::get( $cid );
		if ( ! $c || $c->status !== 'checking' ) { return null; }
		$st = self::source_state( $c->obj_type, (int) $c->obj_id );
		if ( ! $st || $st['hash'] !== $c->src_hash ) { self::set( $c->id, array( 'status' => 'stale' ) ); return null; }
		$pp = DB_ML_QA::pairs( $c->obj_type, $st['src'], (array) json_decode( (string) $c->data, true ) );
		$pairs = array();
		foreach ( $pp['pairs'] as $i => $p ) { $pairs[] = array( 'i' => $i + 1, 'label' => $p[0], 'src' => $p[1], 'out' => $p[2] ); }
		$hints = array();
		foreach ( (array) json_decode( (string) $c->issues, true ) as $i ) { $hints[] = ( $i['where'] ?? '' ) . ': ' . ( $i['problem'] ?? '' ); }
		return array( 'kind' => $c->obj_type, 'from' => $st['from'], 'pairs' => $pairs, 'hints' => array_slice( $hints, 0, 10 ) );
	}

	/**
	 * Kết quả máy kiểm tra: {errors: [{i, problem, fix}]}
	 * Không lỗi -> đạt (bài: lưu và đăng). Có lỗi -> dịch lại kèm góp ý, quá MAX_ROUNDS -> người duyệt.
	 */
	public static function complete_review( $cid, $hash, array $data ) {
		$c = self::get( $cid );
		if ( ! $c || $c->status !== 'checking' || $c->src_hash !== $hash ) { return true; }
		$st = self::source_state( $c->obj_type, (int) $c->obj_id );
		if ( ! $st || $st['hash'] !== $c->src_hash ) { self::set( $c->id, array( 'status' => 'stale' ) ); return true; }
		if ( ! isset( $data['errors'] ) || ! is_array( $data['errors'] ) ) { return new WP_Error( 'review', 'Kết quả kiểm tra thiếu danh sách lỗi' ); }
		$pp = DB_ML_QA::pairs( $c->obj_type, $st['src'], (array) json_decode( (string) $c->data, true ) );
		$errs = array();
		foreach ( $data['errors'] as $e ) {
			$i = (int) ( $e['i'] ?? 0 );
			$p = $pp['pairs'][ $i - 1 ] ?? null;
			$problem = trim( sanitize_text_field( (string) ( $e['problem'] ?? '' ) ) );
			if ( ! $p || $problem === '' ) { continue; }
			// Lời báo viết bằng chữ của một ngôn ngữ thứ ba (bài ja mà góp ý tiếng Hàn…): máy kiểm tra đang lạc, bỏ
			if ( self::alien_script( $problem, $c->lang, (string) $p[2] ) ) { continue; }
			if ( self::ai_noise( $p[1], $p[2], $problem, (string) ( $e['quote'] ?? '' ), $st['from'], $c->lang, (string) ( $e['fix'] ?? '' ) ) ) { continue; }
			// Lời báo chỉ về số tiền / ngày tháng mà lớp 1 so bằng phép tính thấy khớp: báo nhầm, bỏ
			if ( self::false_alarm( $p[1], $p[2], $problem, $st['from'], $c->lang ) ) { continue; }
			$errs[] = array( 'level' => 'ai', 'where' => $p[0], 'problem' => mb_substr( $problem, 0, 300 ), 'quote' => mb_substr( sanitize_text_field( (string) ( $e['quote'] ?? '' ) ), 0, 300 ), 'src' => mb_substr( $p[1], 0, 400 ), 'out' => mb_substr( $p[2], 0, 400 ),
				'fix' => mb_substr( trim( sanitize_textarea_field( (string) ( $e['fix'] ?? '' ) ) ), 0, 1000 ) );
		}
		// Máy kiểm tra hay bỏ lọt số sai cỡ: so bằng phép tính lần nữa (bản vào hàng chờ trước khi có luật này)
		$errs = array_merge( $errs, self::scale_errors( $pp, $st['from'], $c->lang ) );
		$reviewer = substr( (string) self::machine()['name'], 0, 80 );
		if ( ! $errs ) {
			self::set( $c->id, array( 'status' => 'pass', 'reviewer' => $reviewer ) );
			if ( ! (int) $c->applied ) {
				$res = self::apply( $c );
				if ( is_wp_error( $res ) ) {
					self::set( $c->id, array( 'status' => 'human', 'issues' => wp_json_encode( array( array( 'level' => 'hard', 'where' => 'Lưu', 'problem' => 'Không lưu được bản dịch: ' . $res->get_error_message() ) ), JSON_UNESCAPED_UNICODE ) ) );
				}
			}
			return true;
		}
		$issues = wp_json_encode( $errs, JSON_UNESCAPED_UNICODE );
		// Máy kiểm tra chê: chưa dịch lại / chưa sang người duyệt ngay mà để AI thẩm định từng lời chê trước (19/12: 96% bản bị giữ
		// chỉ vì lời chê chung chung, nhiều lời chê nhầm). Cả bản dịch tay: lời chê xác nhận thì sang máy Claude Haiku.
		if ( (int) $c->by_id || apply_filters( 'db_ml_api_available', false ) ) {
			self::set( $c->id, array( 'status' => 'verify', 'issues' => $issues, 'reviewer' => $reviewer ) );
			self::queue_verify( $c );
			return true;
		}
		// Bản dịch tay: không xếp máy local dịch lại cả bài (máy từng thất bại chính bài này) -> người duyệt / người dịch sửa đúng đoạn bị báo
		if ( ! (int) $c->by_id ) {
			self::auto_resolve( $c, $issues, $reviewer );
			return true;
		}
		if ( (int) $c->rounds < self::MAX_ROUNDS ) {
			self::set( $c->id, array( 'status' => 'fix', 'issues' => $issues, 'rounds' => (int) $c->rounds + 1, 'reviewer' => $reviewer ) );
			DB_ML_Queue::enqueue( $c->obj_type, (int) $c->obj_id, $c->lang, $c->src_hash );
		} else {
			self::auto_resolve( $c, $issues, $reviewer );
		}
		return true;
	}

	/* ---------- Lớp 3: AI thẩm định lời chê (19/12) ---------- */

	public static function queue_verify( $c ) {
		$rush = (bool) get_transient( 'db_ml_rush_' . $c->obj_type . '_' . (int) $c->obj_id );
		DB_ML_Queue::enqueue( 'verify', (int) $c->id, $c->lang, $c->src_hash, self::held_priority( $c->obj_type, $c->lang, (bool) (int) $c->applied, $rush, DB_ML_Queue::PRIORITY['verify'] ) );
	}

	/** Từng lời chê kèm đoạn gốc / đoạn dịch đầy đủ: {from, items: [{n, where, src, out, problem, quote, fix}]} */
	public static function verify_payload( $cid ) {
		$c = self::get( $cid );
		if ( ! $c || $c->status !== 'verify' ) { return null; }
		$st = self::source_state( $c->obj_type, (int) $c->obj_id );
		if ( ! $st || $st['hash'] !== $c->src_hash ) { self::set( $c->id, array( 'status' => 'stale' ) ); return null; }
		$pp = DB_ML_QA::pairs( $c->obj_type, $st['src'], (array) json_decode( (string) $c->data, true ) );
		$by = array();
		foreach ( $pp['pairs'] as $p ) { $by[ $p[0] ] = $p; }
		$items = array();
		foreach ( (array) json_decode( (string) $c->issues, true ) as $n => $i ) {
			$p = $by[ $i['where'] ?? '' ] ?? null;
			$items[] = array( 'n' => $n, 'where' => (string) ( $i['where'] ?? '' ), 'src' => $p ? $p[1] : (string) ( $i['src'] ?? '' ), 'out' => $p ? $p[2] : (string) ( $i['out'] ?? '' ),
				'problem' => (string) ( $i['problem'] ?? '' ), 'quote' => (string) ( $i['quote'] ?? '' ), 'fix' => (string) ( $i['fix'] ?? '' ), 'level' => (string) ( $i['level'] ?? '' ) );
		}
		return array( 'from' => $st['from'], 'items' => $items );
	}

	private static function norm( $s ) { return preg_replace( '/[\s\p{P}]+/u', '', mb_strtolower( wp_strip_all_tags( (string) $s ) ) ); }

	/**
	 * Kết quả thẩm định {verdicts: [{n, real, quote, missing, why}]}. Lời chê chỉ được giữ khi AI xác nhận đúng VÀ trích được
	 * nguyên văn chỗ sai trong bản dịch (quote) hoặc chỗ bị bỏ sót trong bản gốc (missing). Hết lời chê -> đạt, đăng. Còn lời chê
	 * đã xác nhận -> dịch lại kèm góp ý (tối đa MAX_ROUNDS + 1 vòng), quá -> người duyệt, chỉ với lời chê đã xác nhận.
	 * Lời chê không phải của máy kiểm tra AI (lỗi tự động) giữ nguyên.
	 */
	public static function complete_verify( $cid, $hash, array $data ) {
		$c = self::get( $cid );
		if ( ! $c || $c->status !== 'verify' || $c->src_hash !== $hash ) { return true; }
		if ( ! isset( $data['verdicts'] ) || ! is_array( $data['verdicts'] ) ) { return new WP_Error( 'review', 'Kết quả thẩm định thiếu danh sách' ); }
		$pl = self::verify_payload( $cid );
		if ( ! $pl ) { return true; }
		$v = array();
		foreach ( $data['verdicts'] as $x ) { if ( isset( $x['n'] ) ) { $v[ (int) $x['n'] ] = $x; } }
		$issues = (array) json_decode( (string) $c->issues, true );
		$keep = array();
		foreach ( $pl['items'] as $it ) {
			$i = $issues[ $it['n'] ] ?? null;
			if ( ! $i ) { continue; }
			if ( ( $i['level'] ?? '' ) !== 'ai' ) { $keep[] = $i; continue; }
			$x = $v[ $it['n'] ] ?? null;
			if ( ! $x || empty( $x['real'] ) ) { continue; } // AI bác lời chê
			$q = self::norm( $x['quote'] ?? '' );
			$miss = self::norm( $x['missing'] ?? '' );
			$ok = ( $q !== '' && mb_strpos( self::norm( $it['out'] ), $q ) !== false ) || ( $miss !== '' && mb_strpos( self::norm( $it['src'] ), $miss ) !== false );
			if ( ! $ok ) { continue; } // không trích được chỗ sai có thật: không tính
			$i['problem'] = mb_substr( trim( (string) ( $i['problem'] ?? '' ) . ( ! empty( $x['why'] ) ? ' — ' . sanitize_text_field( (string) $x['why'] ) : '' ) ), 0, 400 );
			if ( ! empty( $x['quote'] ) ) { $i['quote'] = mb_substr( sanitize_text_field( (string) $x['quote'] ), 0, 300 ); }
			$i['verified'] = 1;
			$keep[] = $i;
		}
		$st = self::source_state( $c->obj_type, (int) $c->obj_id );
		if ( $st && $st['hash'] === $c->src_hash ) {
			$seen = array_column( $keep, 'problem' );
			foreach ( self::scale_errors( DB_ML_QA::pairs( $c->obj_type, $st['src'], (array) json_decode( (string) $c->data, true ) ), $st['from'], $c->lang ) as $i ) {
				if ( ! in_array( $i['problem'], $seen, true ) ) { $keep[] = $i; }
			}
		}
		$reviewer = substr( (string) self::machine()['name'], 0, 80 ) . ' (thẩm định)';
		if ( ! $keep ) {
			self::set( $c->id, array( 'status' => 'pass', 'issues' => '[]', 'reviewer' => $reviewer ) );
			if ( ! (int) $c->applied ) {
				$res = self::apply( $c );
				if ( is_wp_error( $res ) ) {
					self::set( $c->id, array( 'status' => 'human', 'issues' => wp_json_encode( array( array( 'level' => 'hard', 'where' => 'Lưu', 'problem' => 'Không lưu được bản dịch: ' . $res->get_error_message() ) ), JSON_UNESCAPED_UNICODE ) ) );
				}
			}
			return true;
		}
		$enc = wp_json_encode( array_values( $keep ), JSON_UNESCAPED_UNICODE );
		// Bản dịch tay (by_id 0): máy Mac không dịch lại (từng thất bại chính bài này) -> thẳng máy Claude Haiku
		if ( ! (int) $c->by_id ) {
			if ( ! self::to_api( $c, $enc, 'bản dịch tay có lời chê đã xác nhận' ) ) { self::auto_resolve( $c, $enc, $reviewer ); }
			return true;
		}
		if ( (int) $c->rounds <= self::MAX_ROUNDS ) {
			self::set( $c->id, array( 'status' => 'fix', 'issues' => $enc, 'rounds' => (int) $c->rounds + 1, 'reviewer' => $reviewer ) );
			DB_ML_Queue::enqueue( $c->obj_type, (int) $c->obj_id, $c->lang, $c->src_hash );
		} elseif ( ! self::to_api( $c, $enc, 'lời chê đã xác nhận sau 2 vòng dịch lại' ) ) {
			self::auto_resolve( $c, $enc, $reviewer );
		}
		return true;
	}

	/**
	 * Không còn bước người duyệt (20/12): bản dịch còn lời chê sau mọi vòng tự xử lý. Tự sửa theo câu sửa của máy kiểm tra
	 * (thay đúng đoạn bị chê), sửa xong vẫn phải qua kiểm tra tự động lớp 1; không sửa được thì đăng bản hiện có (bản cuối,
	 * đã qua lớp 1 và đã dịch lại theo góp ý). Lời chê còn lại giữ ở trạng thái "auto" để xem lại khi cần, không chặn đăng.
	 */
	public static function auto_resolve( $c, $issues_json, $reviewer ) {
		$issues = array_values( (array) json_decode( (string) $issues_json, true ) );
		$st = self::source_state( $c->obj_type, (int) $c->obj_id );
		if ( ! $st || $st['hash'] !== $c->src_hash ) { self::set( $c->id, array( 'status' => 'stale' ) ); return; }
		$data = (array) json_decode( (string) $c->data, true );
		list( $patched, $left ) = self::patch_fixes( $data, $issues, $c->lang );
		$note = 'đăng bản tốt nhất';
		if ( count( $left ) < count( $issues ) ) {
			$hard = DB_ML_QA::hard( DB_ML_QA::check( DB_ML_QA::pairs( $c->obj_type, $st['src'], $patched ), $c->lang, $st['from'] ) );
			if ( ! $hard ) {
				$data = $patched;
				$note = $left ? 'tự sửa một phần theo góp ý' : 'tự sửa theo góp ý';
			} else {
				$left = $issues;
			}
		}
		// Bản cuối vẫn lỗi nặng ở lớp 1 (bản giữ từ trước khi bỏ người duyệt): không đăng, dịch lại từ đầu (hết lượt thì việc báo lỗi)
		if ( DB_ML_QA::hard( DB_ML_QA::check( DB_ML_QA::pairs( $c->obj_type, $st['src'], $data ), $c->lang, $st['from'] ) ) ) {
			self::set( $c->id, array( 'status' => 'stale', 'reviewer' => mb_substr( $reviewer . ' → lỗi nặng, dịch lại', 0, 80 ) ) );
			DB_ML_Queue::enqueue( $c->obj_type, (int) $c->obj_id, $c->lang, $c->src_hash );
			return;
		}
		self::set( $c->id, array( 'status' => $left ? 'auto' : 'pass', 'data' => wp_json_encode( $data, JSON_UNESCAPED_UNICODE ),
			'issues' => wp_json_encode( $left, JSON_UNESCAPED_UNICODE ), 'reviewer' => mb_substr( trim( $reviewer . ' → ' . $note ), 0, 80 ) ) );
		if ( (int) $c->applied ) {
			// Bản đã hiện trên trang (chữ giao diện, dữ liệu…): chỉ lưu lại khi có sửa
			if ( $note !== 'đăng bản tốt nhất' ) { DB_ML_Queue::apply( $c->obj_type, (int) $c->obj_id, $c->lang, $c->src_hash, $data ); }
			return;
		}
		$res = self::apply( self::get( $c->id ) );
		if ( is_wp_error( $res ) ) {
			self::set( $c->id, array( 'status' => 'human', 'issues' => wp_json_encode( array( array( 'level' => 'hard', 'where' => 'Lưu', 'problem' => 'Không lưu được bản dịch: ' . $res->get_error_message() ) ), JSON_UNESCAPED_UNICODE ) ) );
		}
	}

	/**
	 * Thay đoạn bị chê (quote) bằng câu sửa (fix) trong các trường chữ của bản dịch. Câu sửa dài hơn hẳn đoạn trích thì coi là
	 * câu sửa cả đoạn (thay cả "out"). Chỉ thay khi đoạn cần thay xuất hiện đúng một lần; câu sửa có thẻ HTML hoặc còn tiếng
	 * Việt thì bỏ. @return array{0: array, 1: array} bản đã sửa, các lời chê chưa sửa được
	 */
	private static function patch_fixes( array $data, array $issues, $lang ) {
		$left = array();
		foreach ( $issues as $i ) {
			$fix = trim( (string) ( $i['fix'] ?? '' ) );
			$quote = trim( (string) ( $i['quote'] ?? '' ) );
			$out = trim( (string) ( $i['out'] ?? '' ) );
			if ( ( $i['level'] ?? '' ) !== 'ai' || $fix === '' || $quote === '' || strpos( $fix, '<' ) !== false
				|| ( class_exists( 'DB_ML_UI' ) && DB_ML_UI::has_vi( $fix ) && ! DB_ML_UI::has_vi( $out ) ) ) { $left[] = $i; continue; }
			$from = mb_strlen( $fix ) <= 2.5 * mb_strlen( $quote ) + 20 ? $quote : ( mb_strlen( $out ) < 400 ? $out : '' );
			if ( $from === '' || $from === $fix ) { $left[] = $i; continue; }
			$hits = 0; $key = null;
			foreach ( $data as $k => $v ) {
				if ( ! is_string( $v ) || in_array( $k, array( 'slug', 'post_type', 'focus_kw' ), true ) ) { continue; }
				$c = substr_count( $v, $from );
				if ( $c ) { $hits += $c; $key = $k; }
			}
			if ( $hits !== 1 ) { $left[] = $i; continue; }
			$data[ $key ] = str_replace( $from, $fix, $data[ $key ] );
		}
		return array( $data, $left );
	}

	/**
	 * Chuyển bản dịch còn lỗi cho máy Claude Haiku (máy chỉ làm việc lỗi): dòng kiểm tra sang "Đang dịch lại" kèm lời chê
	 * (gửi theo việc làm góp ý), việc dịch về hàng đợi có ghi lỗi nên máy Mac nhường, máy Haiku nhận. Bản của máy Haiku chỉ qua
	 * kiểm tra tự động rồi đăng (translate-workers review_ai). false = không có máy Haiku đang chạy.
	 */
	public static function to_api( $c, $issues_json, $why ) {
		if ( ! apply_filters( 'db_ml_api_available', false ) ) { return false; }
		global $wpdb;
		self::set( $c->id, array( 'status' => 'fix', 'issues' => $issues_json, 'reviewer' => 'Chuyển Claude Haiku' ) );
		DB_ML_Queue::enqueue( $c->obj_type, (int) $c->obj_id, $c->lang, $c->src_hash );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . DB_ML_Queue::table() . " SET error=%s, attempts=%d WHERE obj_type=%s AND obj_id=%d AND lang=%s AND status='pending'",
			'[Chuyển Claude Haiku] ' . $why, max( 0, DB_ML_Queue::MAX_TRY - 2 ), $c->obj_type, (int) $c->obj_id, $c->lang ) );
		return true;
	}

	/** Bản đang chờ người duyệt (máy dịch, không phải bản dịch tay): chuyển hết cho máy Claude Haiku. @return int */
	public static function human_to_api( $limit = 3000 ) {
		global $wpdb;
		$n = 0;
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE status='human' LIMIT %d", $limit ) ) as $c ) {
			if ( ! in_array( $c->lang, DB_ML_Queue::targets(), true ) ) { continue; }
			$issues = (array) json_decode( (string) $c->issues, true );
			// Chỉ có lời chê của máy kiểm tra AI: thẩm định trước (bác hết thì đăng luôn, khỏi tốn máy Haiku)
			if ( $issues && ! array_filter( $issues, function ( $i ) { return ( $i['level'] ?? '' ) !== 'ai'; } ) ) {
				self::set( $c->id, array( 'status' => 'verify', 'rounds' => 0 ) );
				self::queue_verify( $c );
				$n++;
				continue;
			}
			$st = self::source_state( $c->obj_type, (int) $c->obj_id );
			if ( ! $st || $st['hash'] !== $c->src_hash ) { self::set( $c->id, array( 'status' => 'stale' ) ); continue; }
			if ( self::to_api( $c, (string) $c->issues, 'bản chờ người duyệt' ) ) { $n++; }
		}
		return $n;
	}

	/**
	 * Bản đang chờ người duyệt chỉ vì lời chê của máy kiểm tra AI: đưa sang AI thẩm định (wp multilang review-verify-backlog).
	 * @return int số bản chuyển
	 */
	public static function verify_backlog( $limit = 2000 ) {
		global $wpdb;
		$n = 0;
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE status='human' AND by_id>0 LIMIT %d", $limit ) ) as $c ) {
			$issues = (array) json_decode( (string) $c->issues, true );
			if ( ! $issues || array_filter( $issues, function ( $i ) { return ( $i['level'] ?? '' ) !== 'ai'; } ) ) { continue; }
			if ( ! in_array( $c->lang, DB_ML_Queue::targets(), true ) ) { continue; }
			self::set( $c->id, array( 'status' => 'verify', 'rounds' => 0 ) );
			self::queue_verify( $c );
			$n++;
		}
		return $n;
	}

	/**
	 * Lời báo lỗi chứa chữ không thuộc tiếng Việt (Latinh) cũng không thuộc ngôn ngữ đích: Hangul ngoài ko,
	 * kana ngoài ja, chữ Hán ngoài zh/zh-tw/ja, Kirin ngoài ru. Bản gốc là tiếng Việt nên lời báo đúng chỉ dùng hai loại chữ đó.
	 * Ngoại lệ: đoạn chữ lạ có nguyên trong bản dịch ($out) là trích lỗi lọt chữ (VD "lẫn chữ Hán: 明显"), giữ lời báo.
	 */
	private static function alien_script( $text, $lang, $out = '' ) {
		$rules = array(
			'/\p{Hangul}/u'                => array( 'ko' ),
			'/[\p{Hiragana}\p{Katakana}]/u' => array( 'ja' ),
			'/\p{Han}/u'                   => array( 'zh', 'zh-tw', 'ja' ),
			'/\p{Cyrillic}/u'              => array( 'ru' ),
		);
		foreach ( $rules as $re => $ok ) {
			if ( in_array( $lang, $ok, true ) ) { continue; }
			$run = substr( $re, 0, -2 ) . '+/u'; // cả cụm chữ liền nhau
			if ( ! preg_match_all( $run, (string) $text, $m ) ) { continue; }
			foreach ( $m[0] as $w ) {
				if ( mb_strpos( $out, $w ) === false ) { return true; }
			}
		}
		return false;
	}

	private static function set( $id, array $f ) {
		global $wpdb;
		$wpdb->update( self::table(), $f + array( 'updated_at' => self::now() ), array( 'id' => $id ) );
	}

	/** Lưu bản dịch đang giữ (bài chờ đạt, hoặc bản bị giữ vì lỗi nặng mà người duyệt cho qua) */
	public static function apply( $c ) {
		$res = DB_ML_Queue::apply( $c->obj_type, (int) $c->obj_id, $c->lang, $c->src_hash, (array) json_decode( (string) $c->data, true ) );
		if ( is_wp_error( $res ) ) { return $res; }
		self::set( $c->id, array( 'applied' => 1 ) );
		return true;
	}

	/* ---------- Kiểm tra lại bản dịch đã có (wp multilang review-backfill) ---------- */

	/**
	 * Đưa một bản dịch đang có vào quy trình kiểm tra: lớp 1 ngay, rồi xếp việc cho máy kiểm tra.
	 * Bản đang hiện trên trang giữ nguyên; lỗi thì tự dịch lại như bản dịch mới.
	 * @return string trạng thái (human|checking|skip)
	 */
	public static function backfill_one( $type, $obj_id, $lang, array $data, $ai = true ) {
		$st = self::source_state( $type, $obj_id );
		if ( ! $st ) { return 'skip'; }
		$cur = self::row( $type, $obj_id, $lang );
		if ( $cur && $cur->src_hash === $st['hash'] && $cur->status !== 'stale' ) { return 'skip'; } // đã trong quy trình
		$job = (object) array( 'obj_type' => $type, 'obj_id' => $obj_id, 'lang' => $lang, 'src_hash' => $st['hash'], 'attempts' => 0 );
		$issues = DB_ML_QA::check( DB_ML_QA::pairs( $type, $st['src'], $data ), $lang, $st['from'] );
		if ( DB_ML_QA::hard( $issues ) ) {
			self::save( $job, $data, 'fix', DB_ML_QA::hard( $issues ), true );
			DB_ML_Queue::enqueue( $type, $obj_id, $lang, $st['hash'] );
			return 'fix';
		}
		if ( ! $ai ) { return 'ok'; }
		self::save( $job, $data, 'checking', $issues, true );
		return 'checking';
	}

	/* ---------- Lớp 3: trang Kiểm duyệt bản dịch ---------- */

	public static function menu() {
		global $wpdb;
		if ( ! self::ready() ) { return; }
		$n = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table() . " WHERE status='human'" );
		$badge = $n ? ' <span class="awaiting-mod">' . $n . '</span>' : '';
		$parent = class_exists( 'DB_TW' ) ? DB_TW::SLUG : 'tools.php';
		add_submenu_page( $parent, 'Kiểm duyệt bản dịch', 'Kiểm duyệt bản dịch' . $badge, 'edit_others_posts', self::SLUG, array( __CLASS__, 'page' ) );
	}

	private static function url( $args = array() ) { return add_query_arg( $args, admin_url( 'admin.php?page=' . self::SLUG ) ); }

	public static function action() {
		if ( ! current_user_can( 'edit_others_posts' ) ) { wp_die( 'Không có quyền.' ); }
		check_admin_referer( 'db_tr_review' );
		$c = self::get( (int) ( $_POST['id'] ?? 0 ) );
		$do = sanitize_key( $_POST['do'] ?? '' );
		$back = wp_get_referer() ?: self::url();
		$msg = '';
		if ( $c ) {
			$note = trim( sanitize_textarea_field( wp_unslash( $_POST['note'] ?? '' ) ) );
			if ( $do === 'approve' || $do === 'approve_edit' ) {
				$res = (int) $c->applied ? true : self::apply( $c );
				if ( is_wp_error( $res ) ) {
					$msg = 'Không lưu được: ' . $res->get_error_message();
				} else {
					self::set( $c->id, array( 'status' => 'approved', 'reviewer' => substr( wp_get_current_user()->display_name, 0, 80 ) ) );
					$msg = 'Đã duyệt.';
					if ( $do === 'approve_edit' && $c->obj_type === 'post' ) {
						$tid = DB_ML::post_translation( (int) $c->obj_id, $c->lang );
						if ( $tid ) { wp_safe_redirect( get_edit_post_link( $tid, 'url' ) ); exit; }
					}
				}
			} elseif ( $do === 'retranslate' ) {
				$issues = (array) json_decode( (string) $c->issues, true );
				if ( $note !== '' ) { array_unshift( $issues, array( 'level' => 'human', 'where' => 'Người duyệt', 'problem' => $note ) ); }
				self::set( $c->id, array( 'status' => 'fix', 'rounds' => 0, 'issues' => wp_json_encode( $issues, JSON_UNESCAPED_UNICODE ) ) );
				DB_ML_Queue::enqueue( $c->obj_type, (int) $c->obj_id, $c->lang, $c->src_hash );
				$msg = 'Đã gửi dịch lại kèm góp ý.';
			} elseif ( $do === 'save_text' && $c->obj_type === 'string' ) {
				$text = wp_unslash( (string) ( $_POST['text'] ?? '' ) );
				$res = DB_ML_Queue::apply( 'string', (int) $c->obj_id, $c->lang, $c->src_hash, array( 'text' => $text ) );
				if ( is_wp_error( $res ) ) {
					$msg = 'Không lưu được: ' . $res->get_error_message();
				} else {
					self::set( $c->id, array( 'status' => 'approved', 'applied' => 1, 'data' => wp_json_encode( array( 'text' => $text ), JSON_UNESCAPED_UNICODE ), 'reviewer' => substr( wp_get_current_user()->display_name, 0, 80 ) ) );
					$msg = 'Đã lưu bản sửa.';
				}
			} elseif ( $do === 'recheck' ) {
				self::set( $c->id, array( 'status' => 'checking' ) );
				self::queue_review( self::get( $c->id ) );
				$msg = 'Đã gửi máy kiểm tra lại.';
			}
		}
		set_transient( 'db_tr_review_msg_' . get_current_user_id(), $msg, 60 );
		wp_safe_redirect( $back );
		exit;
	}

	private static function form( $c, $do, $label, $cls = 'button button-small', $extra = '' ) {
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin:0 4px 4px 0">'
			. '<input type="hidden" name="action" value="db_tr_review"><input type="hidden" name="do" value="' . esc_attr( $do ) . '"><input type="hidden" name="id" value="' . (int) $c->id . '">'
			. wp_nonce_field( 'db_tr_review', '_wpnonce', true, false ) . $extra . '<button class="' . esc_attr( $cls ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/** Tên dễ đọc của mục được dịch */
	private static function label( $c ) {
		global $wpdb;
		if ( $c->obj_type === 'post' ) {
			$p = get_post( (int) $c->obj_id );
			return $p ? '<a href="' . esc_url( get_edit_post_link( $p->ID ) ) . '">' . esc_html( wp_trim_words( $p->post_title, 14 ) ) . '</a>' : 'Bài #' . (int) $c->obj_id;
		}
		if ( $c->obj_type === 'term' ) {
			$t = get_term( (int) $c->obj_id );
			return $t && ! is_wp_error( $t ) ? 'Chuyên mục “' . esc_html( $t->name ) . '”' : 'Chuyên mục #' . (int) $c->obj_id;
		}
		if ( $c->obj_type === 'string' ) {
			$s = $wpdb->get_var( $wpdb->prepare( 'SELECT src FROM ' . DB_ML_Queue::strings_table() . ' WHERE id=%d', $c->obj_id ) );
			return 'Chữ giao diện <code>' . esc_html( mb_strimwidth( (string) $s, 0, 120, '…' ) ) . '</code>';
		}
		$k = $wpdb->get_var( $wpdb->prepare( 'SELECT okey FROM ' . DB_ML_Data::table() . ' WHERE id=%d', $c->obj_id ) );
		return 'Dữ liệu <code>' . esc_html( (string) $k ) . '</code>';
	}

	public static function page() {
		global $wpdb;
		self::install();
		$t = self::table();
		$view = sanitize_key( $_GET['view'] ?? 'human' ); // phpcs:ignore
		if ( ! isset( self::STATUS[ $view ] ) ) { $view = 'human'; }
		$lang = sanitize_key( $_GET['lang'] ?? '' ); // phpcs:ignore
		$type = sanitize_key( $_GET['type'] ?? '' ); // phpcs:ignore
		$counts = $wpdb->get_results( "SELECT status, COUNT(*) n FROM $t GROUP BY 1", OBJECT_K );
		echo '<div class="wrap db-trr"><h1>Kiểm duyệt bản dịch</h1>';
		$msg = get_transient( 'db_tr_review_msg_' . get_current_user_id() );
		if ( $msg ) { delete_transient( 'db_tr_review_msg_' . get_current_user_id() ); echo '<div class="notice notice-info"><p>' . esc_html( $msg ) . '</p></div>'; }
		echo '<p class="description">Mỗi bản dịch qua 3 lớp: (1) máy chủ kiểm tra tự động (rỗng, lẫn ngôn ngữ, còn tiếng Việt, số tiền/năm lệch); (2) một máy dịch khác đối chiếu từng đoạn với bản gốc; thấy lỗi thì tự dịch lại kèm góp ý, tối đa ' . (int) self::MAX_ROUNDS . ' lần; (3) vẫn lỗi thì chờ ở đây. <strong>Bản dịch bài viết chỉ được đăng khi đạt</strong>; chữ giao diện, chuyên mục, dữ liệu hiện ngay và được sửa sau.</p>';
		echo '<ul class="subsubsub">';
		$links = array();
		foreach ( self::STATUS as $k => $l ) {
			$links[] = '<li><a href="' . esc_url( self::url( array( 'view' => $k ) ) ) . '"' . ( $view === $k ? ' class="current"' : '' ) . '>' . esc_html( $l ) . ' <span class="count">(' . number_format_i18n( (int) ( $counts[ $k ]->n ?? 0 ) ) . ')</span></a>';
		}
		echo implode( ' | </li>', $links ) . '</li></ul>';
		echo '<form method="get" style="clear:both;margin:8px 0"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><input type="hidden" name="view" value="' . esc_attr( $view ) . '">';
		echo '<select name="type"><option value="">Mọi loại</option>';
		foreach ( array( 'post' => 'Bài viết', 'term' => 'Chuyên mục', 'string' => 'Chữ giao diện', 'data' => 'Dữ liệu coin/sàn' ) as $k => $l ) { echo '<option value="' . esc_attr( $k ) . '"' . selected( $type, $k, false ) . '>' . esc_html( $l ) . '</option>'; }
		echo '</select> <select name="lang"><option value="">Mọi ngôn ngữ</option>';
		foreach ( DB_ML_Queue::TARGETS as $l ) { echo '<option value="' . esc_attr( $l ) . '"' . selected( $lang, $l, false ) . '>' . esc_html( strtoupper( $l ) ) . '</option>'; }
		echo '</select> <button class="button">Lọc</button></form>';

		$where = $wpdb->prepare( 'status=%s', $view );
		if ( $type ) { $where .= $wpdb->prepare( ' AND obj_type=%s', $type ); }
		if ( $lang ) { $where .= $wpdb->prepare( ' AND lang=%s', $lang ); }
		$per = 30;
		$paged = max( 1, (int) ( $_GET['paged'] ?? 1 ) ); // phpcs:ignore
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $t WHERE $where" );
		$rows = $wpdb->get_results( "SELECT * FROM $t WHERE $where ORDER BY obj_type='post' DESC, updated_at DESC LIMIT " . ( ( $paged - 1 ) * $per ) . ", $per" );
		if ( ! $rows ) { echo '<p>Không có bản dịch nào ở mục này.</p></div>'; self::styles(); return; }
		foreach ( $rows as $c ) { self::item( $c ); }
		if ( $total > $per ) {
			echo '<p>' . paginate_links( array( 'base' => add_query_arg( 'paged', '%#%' ), 'format' => '', 'current' => $paged, 'total' => (int) ceil( $total / $per ) ) ) . '</p>';
		}
		echo '</div>';
		self::styles();
	}

	private static function item( $c ) {
		$issues = (array) json_decode( (string) $c->issues, true );
		$st = self::source_state( $c->obj_type, (int) $c->obj_id );
		echo '<div class="db-trr-item"><div class="db-trr-head"><strong>' . esc_html( strtoupper( $c->lang ) ) . '</strong> · ' . self::label( $c );
		echo ' <span class="description">· dịch bởi ' . esc_html( $c->by_name ?: '?' ) . ( $c->reviewer ? ' · kiểm tra bởi ' . esc_html( $c->reviewer ) : '' ) . ' · đã dịch lại ' . (int) $c->rounds . ' lần · ' . esc_html( human_time_diff( strtotime( $c->updated_at . ' UTC' ) ) ) . ' trước';
		echo (int) $c->applied ? ' · <em>đang hiện trên trang</em>' : ' · <em>chưa đăng</em>';
		echo '</span></div>';
		if ( $issues ) {
			echo '<table class="widefat db-trr-iss"><thead><tr><th style="width:110px">Chỗ</th><th>Lỗi</th><th>Bản gốc</th><th>Bản dịch</th><th>Gợi ý sửa</th></tr></thead><tbody>';
			foreach ( array_slice( $issues, 0, 20 ) as $i ) {
				$lv = $i['level'] ?? '';
				echo '<tr class="lv-' . esc_attr( $lv ) . '"><td>' . esc_html( $i['where'] ?? '' ) . '<br><span class="description">' . esc_html( array( 'hard' => 'tự động · nặng', 'soft' => 'tự động · nghi ngờ', 'ai' => 'máy kiểm tra', 'human' => 'người duyệt' )[ $lv ] ?? $lv ) . '</span></td>';
				echo '<td>' . esc_html( $i['problem'] ?? '' ) . '</td><td>' . esc_html( $i['src'] ?? '' ) . '</td><td>' . esc_html( $i['out'] ?? '' ) . '</td><td>' . esc_html( $i['fix'] ?? '' ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}
		// Toàn bộ bản gốc / bản dịch theo từng đoạn
		if ( $st && $c->data ) {
			$pp = DB_ML_QA::pairs( $c->obj_type, $st['src'], (array) json_decode( (string) $c->data, true ) );
			if ( $pp['pairs'] && ( $c->obj_type !== 'string' || ! $issues ) ) {
				$bad = array_flip( array_map( function ( $i ) { return $i['where'] ?? ''; }, $issues ) );
				echo '<details' . ( $c->obj_type === 'string' ? ' open' : '' ) . '><summary>Xem toàn bộ bản gốc và bản dịch (' . count( $pp['pairs'] ) . ' đoạn)</summary><table class="widefat db-trr-all"><tbody>';
				foreach ( $pp['pairs'] as $p ) {
					echo '<tr' . ( isset( $bad[ $p[0] ] ) ? ' class="bad"' : '' ) . '><td style="width:90px">' . esc_html( $p[0] ) . '</td><td>' . esc_html( $p[1] ) . '</td><td>' . esc_html( $p[2] ) . '</td></tr>';
				}
				echo '</tbody></table></details>';
			}
			if ( ! $pp['aligned'] ) { echo '<p class="bad">' . esc_html( $pp['note'] ) . '</p>'; }
		} elseif ( ! $st ) {
			echo '<p class="description">Bản gốc không còn.</p>';
		}
		if ( in_array( $c->status, array( 'human', 'pass', 'checking', 'fix' ), true ) ) {
			echo '<div class="db-trr-actions">';
			if ( $c->status !== 'approved' ) {
				echo self::form( $c, 'approve', (int) $c->applied ? 'Bản này đúng' : 'Duyệt và đăng', 'button button-primary button-small' );
				if ( $c->obj_type === 'post' ) { echo self::form( $c, 'approve_edit', (int) $c->applied ? 'Sửa tay bản dịch' : 'Đăng rồi sửa tay' ); }
			}
			echo self::form( $c, 'retranslate', 'Dịch lại kèm góp ý', 'button button-small', '<input type="text" name="note" placeholder="Góp ý cho máy dịch (không bắt buộc)" style="width:320px">' );
			if ( $c->status === 'human' ) { echo self::form( $c, 'recheck', 'Cho máy kiểm tra lại' ); }
			if ( $c->obj_type === 'string' ) {
				$cur = (array) json_decode( (string) $c->data, true );
				echo self::form( $c, 'save_text', 'Lưu bản sửa', 'button button-small', '<input type="text" name="text" value="' . esc_attr( (string) ( $cur['text'] ?? '' ) ) . '" style="width:320px">' );
			}
			echo '</div>';
		}
		echo '</div>';
	}

	private static function styles() {
		echo '<style>
.db-trr-item{background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:10px 14px;margin:12px 0;max-width:1400px}
.db-trr-head{margin-bottom:8px}
.db-trr-iss td,.db-trr-all td{vertical-align:top;font-size:13px;word-break:break-word}
.db-trr-iss tr.lv-hard td:nth-child(2),.db-trr .bad{color:#b32d2e}
.db-trr-all tr.bad td{background:#fcf0f1}
.db-trr details{margin:8px 0}.db-trr-actions{margin-top:8px}
</style>';
	}
}
