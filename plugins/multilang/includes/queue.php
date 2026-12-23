<?php
/**
 * Hàng đợi dịch + đồng bộ tự động từ bản gốc (bài viết: tiếng Anh; dữ liệu, chữ giao diện: tiếng Việt).
 *
 * Bảng {prefix}db_tr_jobs: mỗi dòng = (loại, ID nguồn, ngôn ngữ đích).
 *   obj_type: post | term | string | data (dữ liệu coin/sàn, xem data.php)
 *   status:   pending -> claimed -> (done | failed)
 * Bảng {prefix}db_tr_strings: chuỗi ngắn (tiêu đề menu, chữ giao diện…) và bản dịch.
 */
defined( 'ABSPATH' ) || exit;

final class DB_ML_Queue {
	const DB_VER   = '2'; // 2: cột avoid (máy không được nhận việc kiểm tra bản do chính nó dịch)
	const TARGETS  = array( 'en', 'zh', 'ko', 'ja', 'zh-tw', 'es', 'pt', 'ru', 'tr', 'de', 'fr' );
	const MAX_TRY  = 4;
	/** Lỗi tất định (thử lại vẫn hỏng y hệt): chỉ cho MAX_TRY_STUCK lượt, xem fail() */
	const MAX_TRY_STUCK = 2;
	const STUCK_ERRORS  = array( 'thiếu hoặc viết sai (phải viết đúng)', 'thiếu/thừa biến' );
	/** complete() trả giá trị này khi bỏ kết quả cũ (không lưu, không lỗi) */
	const STALE    = 'stale';
	const CLAIM_TTL = 1800; // việc bị giữ quá 30 phút (worker chết) -> trả lại hàng đợi; worker mới gọi /extend mỗi 5 phút khi dịch bài dài

	/** Thứ tự ưu tiên: term/string trước (bài cần term đã dịch), bản en trước (zh/ko/ja dùng slug en) */
	const PRIORITY = array( 'term' => 10, 'string' => 10, 'verify' => 19, 'review' => 20, 'post' => 30, 'data' => 50 );

	/**
	 * Ngôn ngữ đang dịch (tập con của TARGETS, chọn ở trang Ngôn ngữ). Ngôn ngữ tạm dừng không nhận việc dịch mới, bản dịch đã có
	 * vẫn hiện và vẫn được Google lập chỉ mục (khác với "ngôn ngữ mở"). Luôn gồm tiếng Anh: slug và các ngôn ngữ khác dựa vào bản en.
	 */
	public static function targets() {
		$s = DB_ML::settings()['translate'] ?? null;
		if ( ! is_array( $s ) ) { return self::TARGETS; }
		return array_values( array_intersect( self::TARGETS, array_merge( array( 'en' ), $s ) ) );
	}

	/** Ngôn ngữ cần dịch của một bản gốc viết bằng $from. Gốc tiếng Anh: tiếng Việt trước, rồi các ngôn ngữ đang dịch */
	public static function targets_for( $from ) {
		if ( $from === DB_ML::SOURCE ) { return self::targets(); }
		return array_values( array_diff( array_merge( array( DB_ML::SOURCE ), self::targets() ), array( $from ) ) );
	}

	public static function paused() { return array_values( array_diff( self::TARGETS, self::targets() ) ); }

	public static function table() { global $wpdb; return $wpdb->prefix . 'db_tr_jobs'; }
	public static function strings_table() { global $wpdb; return $wpdb->prefix . 'db_tr_strings'; }

	public static function install() {
		if ( get_option( 'db_ml_db_ver' ) === self::DB_VER ) { return; }
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();
		dbDelta( "CREATE TABLE " . self::table() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			obj_type varchar(10) NOT NULL,
			obj_id bigint(20) unsigned NOT NULL,
			lang varchar(5) NOT NULL,
			src_hash char(32) NOT NULL DEFAULT '',
			priority smallint(5) NOT NULL DEFAULT 50,
			status varchar(10) NOT NULL DEFAULT 'pending',
			attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
			error text NULL,
			claimed_at datetime NULL,
			avoid bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY obj (obj_type,obj_id,lang),
			KEY pick (status,priority,id)
		) $c;" );
		dbDelta( "CREATE TABLE " . self::strings_table() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			src_hash char(32) NOT NULL,
			lang varchar(5) NOT NULL,
			context varchar(40) NOT NULL DEFAULT '',
			src text NOT NULL,
			text text NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY sl (src_hash,lang)
		) $c;" );
		update_option( 'db_ml_db_ver', self::DB_VER, false );
	}

	/* ---------- Đưa việc vào hàng đợi ---------- */

	/** Loại việc: 4 loại của plugin này + loại plugin khác đăng ký qua bộ lọc db_ml_job_types (VD: tin của Theo dõi tin). */
	public static function types() {
		return array_values( array_unique( (array) apply_filters( 'db_ml_job_types', array( 'post', 'term', 'string', 'data', 'review', 'verify' ) ) ) );
	}

	/** $priority: số nhỏ làm trước (mặc định theo PRIORITY và ngôn ngữ). */
	public static function enqueue( $type, $id, $lang, $hash, $priority = null ) {
		global $wpdb;
		if ( in_array( $lang, self::paused(), true ) ) { return; } // ngôn ngữ tạm dừng dịch
		$now = current_time( 'mysql', true );
		$pri = $priority !== null ? (int) $priority : ( self::PRIORITY[ $type ] ?? 50 ) + ( $lang === 'en' ? 0 : 5 );
		// Thứ tự nhóm công việc do quản trị chọn (plugin Máy dịch AI). Bài vừa sửa (<10) và việc phải chờ (>=60) giữ nguyên.
		$pri = (int) apply_filters( 'db_ml_job_priority', $pri, $type, (int) $id, $lang );
		// Việc đang dịch mà bản gốc không đổi (lưu lại bài không sửa chữ): giữ nguyên, không bắt dịch lại.
		// MySQL gán từ trái sang phải: các IF đọc status vừa gán, src_hash phải gán sau cùng.
		$wpdb->query( $wpdb->prepare(
			"INSERT INTO " . self::table() . " (obj_type,obj_id,lang,src_hash,priority,status,attempts,created_at,updated_at)
			 VALUES (%s,%d,%s,%s,%d,'pending',0,%s,%s)
			 ON DUPLICATE KEY UPDATE status=IF(status='claimed' AND src_hash=VALUES(src_hash), 'claimed', 'pending'), attempts=IF(status='claimed', attempts, 0), error=IF(status='claimed', error, NULL), claimed_at=IF(status='claimed', claimed_at, NULL), priority=VALUES(priority), src_hash=VALUES(src_hash), updated_at=VALUES(updated_at)",
			$type, $id, $lang, $hash, $pri, $now, $now ) );
	}

	public static function dequeue( $type, $id ) {
		global $wpdb;
		$wpdb->delete( self::table(), array( 'obj_type' => $type, 'obj_id' => $id ) );
	}

	/** Dấu vân tay phần chữ cần dịch của bài */
	public static function post_payload( WP_Post $p ) {
		return array(
			'title'     => $p->post_title,
			'content'   => $p->post_content,
			'excerpt'   => $p->post_excerpt,
			'seo_title' => (string) get_post_meta( $p->ID, 'rank_math_title', true ),
			'seo_desc'  => (string) get_post_meta( $p->ID, 'rank_math_description', true ),
		);
	}

	public static function hash( $data ) { return md5( wp_json_encode( $data ) ); }

	/** Bài gốc đã xuất bản: tạo việc cho ngôn ngữ còn thiếu hoặc đã cũ */
	public static function queue_post( $post_id ) {
		$p = get_post( $post_id );
		if ( ! $p || ! in_array( $p->post_type, DB_ML::post_types(), true ) || ! DB_ML::is_source_post( $p ) || DB_ML_Data::is_shared_page( $p ) ) { return 0; }
		if ( ! in_array( $p->post_status, array( 'publish', 'future', 'private' ), true ) ) { return 0; }
		$h = self::hash( self::post_payload( $p ) );
		$tr = DB_ML::post_translations( $p );
		$n = 0;
		foreach ( self::targets_for( DB_ML::post_lang( $p ) ) as $l ) {
			if ( isset( $tr[ $l ] ) && ( get_post_meta( $tr[ $l ], '_db_tr_hash', true ) === $h || get_post_meta( $tr[ $l ], '_db_tr_locked', true ) ) ) { continue; }
			// Bản dịch đúng bản gốc này đang chờ kiểm tra / chờ người duyệt: không dịch lại
			if ( DB_ML_Review::is_open( 'post', $p->ID, $l, $h ) ) { continue; }
			self::enqueue( 'post', $p->ID, $l, $h );
			$n++;
		}
		return $n;
	}

	public static function term_payload( WP_Term $t ) {
		$out = array( 'name' => $t->name, 'description' => $t->description );
		// Chỉ thêm khi có (giữ nguyên hash của term không có SEO riêng)
		foreach ( array( 'seo_title' => 'rank_math_title', 'seo_desc' => 'rank_math_description' ) as $k => $mk ) {
			$v = (string) get_term_meta( $t->term_id, $mk, true );
			if ( $v !== '' ) { $out[ $k ] = $v; }
		}
		return $out;
	}

	public static function queue_term( $term_id ) {
		$t = get_term( (int) $term_id );
		if ( ! $t || is_wp_error( $t ) || ! in_array( $t->taxonomy, DB_ML::taxonomies(), true ) || ! DB_ML::is_source_term( $t->term_id ) ) { return 0; }
		$h = self::hash( self::term_payload( $t ) );
		$tr = DB_ML::term_translations( $t->term_id );
		$n = 0;
		foreach ( self::targets_for( DB_ML::term_lang( $t->term_id ) ) as $l ) {
			if ( isset( $tr[ $l ] ) && get_term_meta( $tr[ $l ], '_db_tr_hash', true ) === $h ) { continue; }
			self::enqueue( 'term', $t->term_id, $l, $h );
			$n++;
		}
		return $n;
	}

	/* ---------- Chuỗi ngắn ---------- */

	/** Dòng chuỗi đã đọc trong request: [lang][md5] => dòng | false (chưa có) */
	private static $str_cache = array();

	/** Bản dịch chuỗi; chưa có thì xếp hàng và trả lại bản gốc */
	public static function string( $src, $lang, $context = '' ) {
		$src = (string) $src;
		if ( $lang === DB_ML::SOURCE || trim( $src ) === '' ) { return $src; }
		global $wpdb;
		$h = md5( $src );
		if ( isset( self::$str_cache[ $lang ][ $h ] ) ) {
			$row = self::$str_cache[ $lang ][ $h ] ?: null;
		} else {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, text FROM " . self::strings_table() . " WHERE src_hash=%s AND lang=%s", $h, $lang ) );
		}
		if ( $row && $row->text !== null && $row->text !== '' ) { self::$str_cache[ $lang ][ $h ] = $row; return $row->text; }
		if ( ! $row ) {
			$wpdb->insert( self::strings_table(), array( 'src_hash' => $h, 'lang' => $lang, 'context' => substr( $context, 0, 40 ), 'src' => $src, 'updated_at' => current_time( 'mysql', true ) ) );
			self::enqueue( 'string', (int) $wpdb->insert_id, $lang, $h );
			$row = (object) array( 'id' => (int) $wpdb->insert_id, 'text' => null );
		}
		self::$str_cache[ $lang ][ $h ] = $row;
		return $src;
	}

	/** Nạp sẵn nhiều chuỗi bằng một truy vấn (VD: mọi mục menu), string() sau đó không hỏi DB nữa */
	public static function prime_strings( array $srcs, $lang ) {
		if ( $lang === DB_ML::SOURCE ) { return; }
		$hs = array();
		foreach ( $srcs as $s ) {
			$s = (string) $s;
			if ( trim( $s ) === '' ) { continue; }
			$h = md5( $s );
			if ( ! isset( self::$str_cache[ $lang ][ $h ] ) ) { $hs[ $h ] = true; }
		}
		if ( ! $hs ) { return; }
		global $wpdb;
		// md5 dạng hex: ghép thẳng vào IN an toàn
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, src_hash, text FROM " . self::strings_table() . " WHERE lang=%s AND src_hash IN ('" . implode( "','", array_keys( $hs ) ) . "')", $lang ) );
		foreach ( array_keys( $hs ) as $h ) { self::$str_cache[ $lang ][ $h ] = false; }
		foreach ( (array) $rows as $r ) { self::$str_cache[ $lang ][ $r->src_hash ] = $r; }
	}

	/* ---------- Worker lấy việc / trả kết quả ---------- */

	/** Máy đang hỏi việc dịch được bản gốc không phải tiếng Việt (api.php đặt theo caps của worker) */
	public static $src_ok = false;

	public static function claim( $limit = 1, $types = null ) {
		global $wpdb;
		$t = self::table();
		// Trả lại việc bị giữ quá lâu; đã hết lượt thử thì đánh lỗi (không thì kẹt mãi ở pending)
		$wpdb->query( $wpdb->prepare(
			"UPDATE $t SET error=IF(attempts>=%d, 'Quá hạn', error), status=IF(attempts>=%d, 'failed', 'pending'), claimed_at=NULL, updated_at=%s WHERE status='claimed' AND claimed_at < %s",
			self::MAX_TRY, self::MAX_TRY, current_time( 'mysql', true ), gmdate( 'Y-m-d H:i:s', time() - self::CLAIM_TTL ) ) );
		// Bài chờ bản en bị hạ xuống 60 (sau data). Bản en đã dịch xong nhưng còn chờ duyệt (không qua bước kéo lên của
		// complete()) hoặc thất bại: các ngôn ngữ khác không còn phải chờ -> lên lại mức bài thường (như apply() kéo lên),
		// không thì kẹt sau hàng nghìn việc data. Không gán cứng 35: bài mới (31 theo thứ tự nhóm) sẽ chen trước bài cũ mãi
		if ( ! get_transient( 'db_ml_unstall_posts' ) ) {
			set_transient( 'db_ml_unstall_posts', 1, MINUTE_IN_SECONDS );
			$cap = (int) apply_filters( 'db_ml_job_priority', 35, 'post', 0, 'zh' );
			$wpdb->query( $wpdb->prepare( "UPDATE $t j JOIN $t e ON e.obj_type='post' AND e.obj_id=j.obj_id AND e.lang='en' AND e.status IN ('done','failed')
				SET j.priority=%d WHERE j.obj_type='post' AND j.status='pending' AND j.priority=60 AND j.lang<>'en'", $cap ) );
		}
		// Bản dịch chờ kiểm tra mà việc kiểm tra lỗi hết lượt / không còn máy kiểm tra: sang người duyệt (tối đa 1 lần/phút)
		if ( class_exists( 'DB_ML_Review' ) && ! get_transient( 'db_ml_review_release' ) ) {
			set_transient( 'db_ml_review_release', 1, MINUTE_IN_SECONDS );
			DB_ML_Review::release_stuck();
		}
		$tf = '';
		if ( $types ) {
			$types = array_intersect( (array) $types, self::types() );
			$tf = $types ? " AND obj_type IN ('" . implode( "','", $types ) . "')" : '';
		}
		// Máy đang hỏi không nhận việc kiểm tra bản do chính nó dịch (plugin Máy dịch AI trả 0 khi không còn máy khác kiểm tra được)
		$me = (int) apply_filters( 'db_ml_claim_avoid', 0 );
		$tf .= $me ? ' AND avoid<>' . $me : '';
		// Việc đã hỏng ở lần trước (còn lưu lỗi) thuộc các loại này: để máy mạnh hơn làm lại (plugin Máy dịch AI quyết định)
		$again = array_intersect( (array) apply_filters( 'db_ml_claim_no_retry', array() ), self::types() );
		$tf .= $again ? " AND (error IS NULL OR obj_type NOT IN ('" . implode( "','", $again ) . "'))" : '';
		// Điều kiện thêm của plugin Máy dịch AI (vd. việc máy dịch API làm hỏng thì máy local không nhận lại)
		$tf .= (string) apply_filters( 'db_ml_claim_where', '' );
		// Bài / chuyên mục gốc không phải tiếng Việt: chỉ giao cho worker biết đọc trường "from" (khai caps "src", api.php).
		// Worker cũ coi mọi bản gốc là tiếng Việt, sẽ dịch sai
		if ( ! self::$src_ok ) {
			$tf .= " AND NOT (obj_type='post' AND obj_id IN (SELECT object_id FROM {$wpdb->term_relationships} WHERE term_taxonomy_id=" . (int) DB_ML::lang_tt_id( 'en' ) . "))"
				. " AND NOT (obj_type='term' AND obj_id IN (SELECT term_id FROM {$wpdb->termmeta} WHERE meta_key='" . DB_ML::M_LANG . "' AND meta_value='en'))";
		}
		// Ngôn ngữ tạm dừng dịch: việc còn sót trong hàng đợi không giao cho máy (bật lại ngôn ngữ thì làm tiếp)
		$pz = self::paused();
		$tf .= $pz ? " AND lang NOT IN ('" . implode( "','", array_map( 'esc_sql', $pz ) ) . "')" : '';
		$want = max( 1, min( 50, (int) $limit ) );
		$out = array();
		$skipped = array();
		// Việc phải chờ (bản zh/ko/ja chờ bản en) không trả cho worker: lấy tiếp dòng sau, tối đa vài vòng
		for ( $round = 0; $round < 5 && count( $out ) < $want; $round++ ) {
			$ex = $skipped ? ' AND id NOT IN (' . implode( ',', array_map( 'intval', $skipped ) ) . ')' : '';
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t WHERE status='pending' AND attempts < %d $tf $ex ORDER BY priority, id LIMIT %d", self::MAX_TRY, $want - count( $out ) + 10 ) );
			// Bài viết cùng mức ưu tiên: bài đăng gần nhất dịch trước (theo giờ đăng), trong một bài vẫn theo thứ tự id (en trước).
			// Chỉ đổi khi dòng đầu là bài viết: số bài chờ nhỏ (vài trăm dòng), còn data hàng chục nghìn dòng giữ thứ tự id theo chỉ mục.
			if ( $rows && $rows[0]->obj_type === 'post' ) {
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t WHERE status='pending' AND attempts < %d AND priority=%d AND obj_type='post' $tf $ex ORDER BY (SELECT p.post_date FROM {$wpdb->posts} p WHERE p.ID = obj_id) DESC, obj_id DESC, id LIMIT %d", self::MAX_TRY, (int) $rows[0]->priority, $want - count( $out ) + 10 ) ) ?: $rows;
			}
			if ( ! $rows ) { break; }
			$more = false;
			foreach ( $rows as $r ) {
				if ( count( $out ) >= $want ) { break; }
				$ok = $wpdb->query( $wpdb->prepare( "UPDATE $t SET status='claimed', claimed_at=%s, attempts=attempts+1 WHERE id=%d AND status='pending'", current_time( 'mysql', true ), $r->id ) );
				if ( ! $ok ) { continue; }
				$job = self::job_payload( $r );
				if ( ! $job ) { $wpdb->delete( $t, array( 'id' => $r->id ) ); continue; }
				if ( $job['type'] === 'skip' ) { $skipped[] = (int) $r->id; $more = true; continue; }
				$out[] = $job;
			}
			if ( ! $more ) { break; }
		}
		return $out;
	}

	/** Worker còn đang dịch việc dài: gia hạn để claim() không trả việc về hàng đợi */
	public static function extend( $job_id ) {
		global $wpdb;
		return (bool) $wpdb->query( $wpdb->prepare( "UPDATE " . self::table() . " SET claimed_at=%s WHERE id=%d AND status='claimed'", current_time( 'mysql', true ), $job_id ) );
	}

	private static function job_payload( $r ) {
		if ( $r->obj_type === 'verify' ) { // AI thẩm định lời chê của máy kiểm tra (review.php)
			$d = DB_ML_Review::verify_payload( (int) $r->obj_id );
			return $d ? array( 'id' => (int) $r->id, 'type' => 'verify', 'lang' => $r->lang, 'hash' => $r->src_hash, 'data' => $d ) : null;
		}
		if ( $r->obj_type === 'review' ) { // việc kiểm tra bản dịch (review.php)
			$d = DB_ML_Review::job_payload( (int) $r->obj_id );
			return $d ? array( 'id' => (int) $r->id, 'type' => 'review', 'lang' => $r->lang, 'hash' => $r->src_hash, 'data' => $d ) : null;
		}
		$job = self::job_payload_raw( $r );
		// Dịch lại sau khi kiểm tra thấy lỗi: gửi kèm góp ý để worker đưa vào lời dặn model
		if ( $job && $job['type'] !== 'skip' && is_array( $job['data'] ?? null ) ) {
			$fb = DB_ML_Review::feedback( $r->obj_type, (int) $r->obj_id, $r->lang, $r->src_hash );
			if ( $fb ) { $job['data']['feedback'] = $fb; }
		}
		return $job;
	}

	private static function job_payload_raw( $r ) {
		$base = array( 'id' => (int) $r->id, 'type' => $r->obj_type, 'lang' => $r->lang, 'hash' => $r->src_hash );
		if ( $r->obj_type === 'post' ) {
			$p = get_post( $r->obj_id );
			if ( ! $p || $p->post_status === 'trash' || DB_ML_Data::is_shared_page( $p ) ) { return null; } // trang dùng chung: không dịch thành bài riêng
			$d = self::post_payload( $p );
			$d['post_type'] = $p->post_type;
			$d['from'] = DB_ML::post_lang( $p );
			// Từ khoá chính Rank Math: gửi kèm để worker dịch đúng cụm xuất hiện trong tiêu đề bản dịch. Không nằm trong
			// post_payload (dấu vân tay nguồn): thêm vào đó thì mọi bản dịch cũ bị coi là lỗi thời và dịch lại hàng loạt.
			$kw = trim( (string) get_post_meta( $p->ID, 'rank_math_focus_keyword', true ) );
			if ( $kw !== '' ) { $d['focus_kw'] = $kw; }
			if ( $r->lang !== 'en' && $d['from'] !== 'en' ) {
				$en = DB_ML::post_translation( $p, 'en' );
				global $wpdb;
				$en_failed = 'failed' === $wpdb->get_var( $wpdb->prepare( "SELECT status FROM " . self::table() . " WHERE obj_type='post' AND obj_id=%d AND lang='en'", $p->ID ) )
					|| 'human' === DB_ML_Review::status_of( 'post', $p->ID, 'en' ); // bản en chờ người duyệt: không chặn các ngôn ngữ khác
				if ( ! $en && ! $en_failed ) { // chờ bản en để dùng slug tiếng Anh
					// Trả về pending, giữ số lần thử cũ ($r là dòng trước khi claim tăng attempts); xếp sau data (50) để không chặn
					// việc khác, bản en xong thì complete() kéo lên 35
					$wpdb->update( self::table(), array( 'status' => 'pending', 'attempts' => max( 0, (int) $r->attempts ), 'priority' => 60, 'claimed_at' => null ), array( 'id' => $r->id ) );
					return array( 'id' => (int) $r->id, 'type' => 'skip' );
				}
			}
			return $base + array( 'data' => $d );
		}
		if ( $r->obj_type === 'term' ) {
			$t = get_term( (int) $r->obj_id );
			if ( ! $t || is_wp_error( $t ) ) { return null; }
			return $base + array( 'data' => self::term_payload( $t ) + array( 'taxonomy' => $t->taxonomy, 'from' => DB_ML::term_lang( $t->term_id ) ) );
		}
		if ( $r->obj_type === 'string' ) {
			global $wpdb;
			$s = $wpdb->get_row( $wpdb->prepare( "SELECT src, context FROM " . self::strings_table() . " WHERE id=%d", $r->obj_id ) );
			return $s ? $base + array( 'data' => array( 'text' => $s->src, 'context' => $s->context ) ) : null;
		}
		if ( $r->obj_type === 'data' ) {
			$d = DB_ML_Data::job_payload( (int) $r->obj_id );
			return $d ? $base + array( 'data' => $d ) : null;
		}
		// Loại việc của plugin khác: plugin đó trả dữ liệu cần dịch (mảng), null = không còn việc (dòng bị xoá)
		$d = apply_filters( 'db_ml_job_payload', null, $r );
		return is_array( $d ) ? $base + array( 'data' => $d ) : null;
	}

	/**
	 * @param string|null $hash src_hash của việc lúc worker nhận (worker cũ không gửi -> null)
	 * @return true|string|WP_Error true = đã lưu; self::STALE = kết quả cũ, bỏ qua; WP_Error = lỗi
	 */
	public static function complete( $job_id, array $data, $hash = null ) {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . self::table() . " WHERE id=%d", $job_id ) );
		if ( ! $r ) { return new WP_Error( 'nojob', 'Không có việc này' ); }
		// Kết quả cũ: bản gốc đổi trong lúc dịch (enqueue() đã ghi hash mới vào dòng) hoặc việc đã xong/lỗi/trả lại -> bỏ, không đánh done
		if ( $r->status !== 'claimed' ) { return self::STALE; }
		if ( $hash !== null && $hash !== '' && (string) $hash !== $r->src_hash ) { return self::STALE; }
		if ( $r->obj_type === 'verify' ) {
			$res = DB_ML_Review::complete_verify( (int) $r->obj_id, $r->src_hash, $data );
			if ( is_wp_error( $res ) ) { return $res; }
		} elseif ( $r->obj_type === 'review' ) {
			$res = DB_ML_Review::complete_review( (int) $r->obj_id, $r->src_hash, $data );
			if ( is_wp_error( $res ) ) { return $res; }
		} elseif ( in_array( $r->obj_type, array( 'post', 'term', 'string', 'data' ), true ) ) {
			if ( $r->obj_type === 'post' ) {
				$src = get_post( $r->obj_id );
				if ( ! $src ) { return new WP_Error( 'nosrc', 'Bài gốc đã bị xoá' ); }
				// Bài gốc đổi trong lúc đang dịch -> bỏ kết quả. Thường việc mới đã được xếp; nhưng bài bị sửa thẳng trong
				// database (không qua hook) thì dòng việc vẫn mang hash cũ: xếp lại theo bản mới, đừng để việc treo tới "Quá hạn"
				if ( self::hash( self::post_payload( $src ) ) !== $r->src_hash ) {
					self::queue_post( (int) $r->obj_id );
					// queue_post() bỏ qua ngôn ngữ này khi bản dịch đã đúng bản gốc mới (hoặc bị khoá / đang chờ duyệt):
					// không còn gì phải dịch -> "done", và dòng kiểm tra mang hash cũ -> "stale"; không để việc "failed" mãi
					$cur = DB_ML::post_translation( (int) $r->obj_id, $r->lang );
					$moot = $cur && get_post_meta( $cur, '_db_tr_hash', true ) === self::hash( self::post_payload( $src ) );
					$wpdb->query( $wpdb->prepare( "UPDATE " . self::table() . " SET status=%s, error=%s, claimed_at=NULL, updated_at=%s WHERE id=%d AND status='claimed' AND src_hash=%s",
						$moot ? 'done' : 'failed', $moot ? null : 'Bài gốc đã đổi, chưa xếp dịch lại được', current_time( 'mysql', true ), $job_id, $r->src_hash ) );
					if ( $moot ) { DB_ML_Review::stale_if_old( 'post', (int) $r->obj_id, $r->lang, self::hash( self::post_payload( $src ) ) ); }
					return self::STALE;
				}
			}
			// Số sai cỡ / sai dấu phân cách: sửa bằng code theo quy ước của ngôn ngữ đích trước khi kiểm tra (numfix.php, 21/12)
			if ( class_exists( "DB_ML_Numfix" ) ) { $data = DB_ML_Numfix::apply( $r->obj_type, (int) $r->obj_id, $r->lang, $data ); }
			// Lớp 1 kiểm tra bản dịch (review.php): lỗi nặng -> trả việc về dịch lại; bài viết -> giữ lại chờ máy kiểm tra
			$qa = DB_ML_Review::gate( $r, $data );
			if ( is_wp_error( $qa ) ) { return $qa; }
			if ( $qa && $qa['hold'] ) {
				DB_ML_Review::save( $r, $data, $qa['status'], $qa['issues'], false );
			} else {
				$res = self::apply( $r->obj_type, (int) $r->obj_id, $r->lang, $r->src_hash, $data );
				if ( is_wp_error( $res ) ) { return $res; }
				if ( $qa ) { DB_ML_Review::save( $r, $data, $qa['status'], $qa['issues'], true ); } else { DB_ML_Review::passed( $r ); }
			}
		} else {
			// Loại việc của plugin khác: plugin đó lưu bản dịch, trả true hoặc WP_Error
			$res = apply_filters( 'db_ml_job_complete', new WP_Error( 'type', 'Chưa có plugin xử lý loại việc ' . $r->obj_type ), $r, $data );
			if ( is_wp_error( $res ) ) { return $res; }
		}
		// Chỉ đánh done khi dòng vẫn là việc đã nhận với đúng hash (bản gốc có thể vừa đổi trong lúc lưu)
		// Nhiều máy nộp cùng lúc có thể kẹt khoá (deadlock): thử lại vài lần
		for ( $try = 0; $try < 3; $try++ ) {
			$ok = $wpdb->query( $wpdb->prepare( "UPDATE " . self::table() . " SET status='done', error=NULL, updated_at=%s WHERE id=%d AND status='claimed' AND src_hash=%s",
				current_time( 'mysql', true ), $job_id, $r->src_hash ) );
			if ( $ok !== false || stripos( (string) $wpdb->last_error, 'deadlock' ) === false ) { break; }
			usleep( 100000 * ( $try + 1 ) );
		}
		return true;
	}

	/**
	 * Lưu một bản dịch vào nơi hiển thị (bài dịch, term, bảng chuỗi, bảng dữ liệu).
	 * Gọi khi nhận kết quả, hoặc sau khi bản dịch đang giữ được kiểm tra đạt / người duyệt đồng ý.
	 * @return true|WP_Error
	 */
	public static function apply( $type, $obj_id, $lang, $hash, array $data ) {
		global $wpdb;
		if ( $type === 'post' ) {
			$src = get_post( $obj_id );
			if ( ! $src ) { return new WP_Error( 'nosrc', 'Bài gốc đã bị xoá' ); }
			if ( self::hash( self::post_payload( $src ) ) !== $hash ) { return new WP_Error( 'stale', 'Bài gốc đã đổi sau khi dịch' ); }
			// Tiếng Trung: dấu chấm giữa tên nước ngoài dùng ·, không dùng ・ của tiếng Nhật
			if ( $lang === 'zh' || $lang === 'zh-tw' ) {
				array_walk_recursive( $data, function ( &$v ) { if ( is_string( $v ) ) { $v = str_replace( '・', '·', $v ); } } );
			}
			$id = DB_ML_Sync::save_translation( $src, $lang, $data );
			if ( is_wp_error( $id ) ) { return $id; }
			update_post_meta( $id, '_db_tr_hash', $hash );
			// en xong -> các ngôn ngữ khác của bài này lên trước
			if ( $lang === 'en' ) {
				$cap = get_transient( 'db_ml_rush_post_' . (int) $obj_id ) ? 2 : (int) apply_filters( 'db_ml_job_priority', 35, 'post', (int) $obj_id, 'zh' ); // bài vừa sửa (rush): lên đầu hàng đợi
				$wpdb->query( $wpdb->prepare( "UPDATE " . self::table() . " SET priority=LEAST(priority,%d) WHERE obj_type='post' AND obj_id=%d AND lang<>'en' AND status='pending'", $cap, $obj_id ) );
			}
			return true;
		}
		if ( $type === 'term' ) {
			$id = DB_ML_Terms::save_translation( (int) $obj_id, $lang, $data );
			if ( is_wp_error( $id ) ) { return $id; }
			update_term_meta( $id, '_db_tr_hash', $hash );
			return true;
		}
		if ( $type === 'string' ) {
			$src = (string) $wpdb->get_var( $wpdb->prepare( "SELECT src FROM " . self::strings_table() . " WHERE id=%d", $obj_id ) );
			$text = (string) ( $data['text'] ?? '' );
			// Chữ thuần: chỉ bỏ thẻ HTML (giữ &, %s, {ten}, khoảng trắng đầu/cuối); bản gốc có thẻ (tiêu đề menu) thì lọc như nội dung bài
			$text = strpos( $src, '<' ) === false ? strip_tags( (string) preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $text ) ) : wp_kses_post( $text );
			if ( DB_ML_UI::vars_of( $src ) !== DB_ML_UI::vars_of( $text ) ) {
				return new WP_Error( 'vars', 'Bản dịch thiếu/thừa biến (%s, {ten})' );
			}
			// Mã điều khiển của mô hình lọt vào bản dịch ("/no_think", "/x7/"): trả về dịch lại
			if ( preg_match( '#(^|\s)/(no_)?think\b|/x\d+/#i', $text ) ) {
				return new WP_Error( 'qa', 'Bản dịch dính mã điều khiển của mô hình (/no_think…)' );
			}
			$wpdb->update( self::strings_table(), array( 'text' => $text, 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => $obj_id ) );
			do_action( 'db_ml_string_translated', (int) $obj_id );
			return true;
		}
		if ( $type === 'data' ) {
			return DB_ML_Data::complete( (int) $obj_id, $hash, $data );
		}
		return new WP_Error( 'type', 'Loại việc lạ: ' . $type );
	}

	public static function fail( $job_id, $error, $release = false ) {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( "SELECT attempts, status FROM " . self::table() . " WHERE id=%d", $job_id ) );
		if ( ! $r || $r->status !== 'claimed' ) { return; } // việc đã xong / đã trả lại: không đổi
		if ( $release ) { // lỗi của máy: hoàn lượt thử, việc chờ máy khác (hoặc máy này khi đã sửa)
			$wpdb->update( self::table(), array( 'status' => 'pending', 'attempts' => max( 0, (int) $r->attempts - 1 ), 'claimed_at' => null,
				'updated_at' => current_time( 'mysql', true ) ), array( 'id' => $job_id, 'status' => 'claimed' ) );
			return;
		}
		// Lỗi lặp y hệt mỗi lần (tên riêng bắt buộc, biến %s/{ten}): mỗi lượt worker đã tự thử 3 lần, thử thêm lượt nữa
		// chỉ tốn máy -> dừng sau MAX_TRY_STUCK lượt, chờ người sửa / máy mạnh hơn
		$max = self::MAX_TRY;
		foreach ( self::STUCK_ERRORS as $needle ) {
			if ( stripos( (string) $error, $needle ) !== false ) { $max = self::MAX_TRY_STUCK; break; }
		}
		$wpdb->update( self::table(), array(
			'status' => (int) $r->attempts >= $max ? 'failed' : 'pending',
			'error' => substr( (string) $error, 0, 2000 ), 'claimed_at' => null, 'updated_at' => current_time( 'mysql', true ),
		), array( 'id' => $job_id, 'status' => 'claimed' ) );
	}

	public static function stats() {
		global $wpdb;
		return $wpdb->get_results( "SELECT obj_type, lang, status, COUNT(*) n FROM " . self::table() . " GROUP BY 1,2,3 ORDER BY 1,2,3" );
	}
}
