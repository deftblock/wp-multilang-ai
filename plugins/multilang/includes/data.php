<?php
/**
 * Giai đoạn 4: trang dữ liệu (coin, sàn, RWA, cổ phiếu) và trang chức năng.
 *
 * 1. Đường dẫn gốc theo ngôn ngữ: tiếng Việt giữ /tien-dien-tu/…, các ngôn ngữ khác dùng /crypto/…
 *    (bên trong WordPress luôn là đường dẫn tiếng Việt: routing đổi khi vào, links đổi khi in ra).
 * 2. Trang dùng chung: một trang cho mọi ngôn ngữ (danh sách coin, sàn, tài khoản…), không dịch thành bài riêng;
 *    chữ giao diện được dịch ở tầng hiển thị (ui.php).
 * 3. Dữ liệu dài theo ngôn ngữ, bảng {prefix}db_tr_data:
 *      f:{post_id}:{key}   trường tự viết _db_f_{key} (tiếng Việt) -> en/zh/ko/ja
 *      d:{coin|exchange}:{id}  mô tả CoinGecko (gốc tiếng Anh) -> zh/ko/ja; en dùng thẳng bản gốc
 */
defined( 'ABSPATH' ) || exit;

final class DB_ML_Data {
	/** đường dẫn gốc tiếng Việt => đường dẫn gốc các ngôn ngữ khác */
	/** Đường dẫn gốc dùng phân trang "trang/N" (giữ khớp với luật rewrite trong coins/coins.php register_cpt) */
	const TRANG_BASES = array( 'tien-dien-tu', 'san-giao-dich', 'tai-san-token-hoa' );

	const BASES = array(
		'tien-dien-tu'      => 'crypto',
		'san-giao-dich'     => 'exchanges',
		'tai-san-token-hoa' => 'tokenized-assets',
		'co-phieu'          => 'stocks',
		'danh-muc'          => 'categories',
		'lich-su-kien'      => 'events',
		'tai-khoan'         => 'account',
		'nhan-vat'          => 'people',
		'to-chuc'           => 'organizations',
		'quy-dau-tu'        => 'funds',
		'kien-thuc'         => 'knowledge',
	);

	/** Trang dùng chung cho mọi ngôn ngữ (slug trang cấp 1) */
	/** Trang danh sách dữ liệu có bản dịch riêng theo ngôn ngữ (nội dung riêng từng thị trường); bảng dữ liệu vẫn do shortcode sinh.
	 *  Bản dịch giữ slug nội bộ (tien-dien-tu…) để đường dẫn gốc bản địa (/es/criptomonedas) trỏ đúng; chưa dịch xong thì tạm hiện bản Việt. */
	const SPLIT_PAGES = array( 'tien-dien-tu', 'san-giao-dich', 'tai-san-token-hoa', 'co-phieu' );
	const SHARED_PAGES = array( 'danh-muc', 'lich-su-kien', 'tai-khoan', 'tds-checkout' );

	/** Loại bài dữ liệu: một bài cho mọi ngôn ngữ */
	const DATA_TYPES = array( 'coin', 'exchange', 'rwa', 'stock' );

	/** Trường tự viết cần dịch (theo khoá) và phần tử con cần dịch khi là mảng */
	const ITEM_KEYS = array( 'label', 'value', 'role', 'bio' );
	/** Meta SEO viết tay theo từng mục (tiếng Việt) cũng dịch như trường */
	const SEO_KEYS = array( 'rank_math_title', 'rank_math_description' );
	const SKIP_FIELD_TYPES = array( 'links' );

	const DB_VER = '1';
	private static $raw = false; // đang đọc meta gốc (bỏ qua filter)

	public static function table() { global $wpdb; return $wpdb->prefix . 'db_tr_data'; }

	public static function install() {
		if ( get_option( 'db_ml_data_db' ) === self::DB_VER ) { return; }
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( 'CREATE TABLE ' . self::table() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			okey varchar(80) NOT NULL,
			lang varchar(5) NOT NULL,
			src_hash char(32) NOT NULL DEFAULT '',
			text longtext NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY ol (okey,lang)
		) {$wpdb->get_charset_collate()};" );
		update_option( 'db_ml_data_db', self::DB_VER, false );
	}

	public static function init() {
		self::install();
		add_filter( 'db_desc_text', array( __CLASS__, 'desc_text' ), 10, 4 );
		add_action( 'added_post_meta', array( __CLASS__, 'meta_changed' ), 10, 4 );
		add_action( 'updated_post_meta', array( __CLASS__, 'meta_changed' ), 10, 4 );
		add_action( 'deleted_post_meta', array( __CLASS__, 'meta_deleted' ), 10, 4 );
		add_action( 'before_delete_post', array( __CLASS__, 'post_deleted' ) );
		if ( ! is_admin() || wp_doing_ajax() ) {
			add_filter( 'get_post_metadata', array( __CLASS__, 'field_meta' ), 10, 4 );
		}
	}

	/* ---------- Đường dẫn ---------- */

	/** Ngôn ngữ dùng đường dẫn tiếng Việt */
	/** Mọi ngôn ngữ (kể cả tiếng Việt) dùng chung đường dẫn gốc tiếng Anh (/vi/crypto/…, /zh/crypto/…); đường dẫn nội bộ vẫn là tiếng Việt */
	private static function vi_paths( $lang ) { return false; }

	/** [đường dẫn gốc tiếng Việt (nội bộ) => đường dẫn gốc trong URL]: tiếng Anh, giống nhau ở mọi ngôn ngữ */
	public static function bases_for( $lang ) { return self::BASES; }

	/** Mọi đường dẫn gốc của các ngôn ngữ (đã giải mã) => đường dẫn gốc tiếng Việt */
	private static function all_bases() {
		static $all = null;
		if ( $all === null ) {
			$all = array_flip( self::BASES );
		}
		return $all;
	}

	/**
	 * Đường dẫn gốc nhận ra được trong URL của $lang (đã giải mã) => đường dẫn gốc tiếng Việt:
	 * của chính $lang và của tiếng Anh (URL cũ /zh/crypto/… để 301). Không nhận đường dẫn gốc của ngôn ngữ khác,
	 * vì chúng có thể trùng slug chuyên mục/trang thật (vd. "eventos", "aktien", "イベント" ở ngôn ngữ khác).
	 */
	private static function bases_in( $lang ) {
		static $memo = array();
		if ( $lang === null ) { return self::all_bases(); }
		// Chỉ đường dẫn gốc tiếng Anh (site chưa public: không giữ đường dẫn bản địa / tiếng Việt cũ)
		if ( ! isset( $memo[ $lang ] ) ) { $memo[ $lang ] = array_flip( self::BASES ); }
		return $memo[ $lang ];
	}

	/** Slug (cấp 1) trùng đường dẫn gốc trang dữ liệu mà URL của $lang nhận ra (kể cả đường dẫn tiếng Việt) */
	public static function is_base( $slug, $lang ) {
		$s = rawurldecode( (string) $slug );
		return isset( self::BASES[ $s ] ) || isset( self::bases_in( $lang )[ $s ] );
	}

	/** Đường dẫn (không tiền tố ngôn ngữ) của $lang (null = mọi ngôn ngữ) -> dạng nội bộ tiếng Việt */
	public static function to_internal( $path, $lang = null ) {
		if ( ! preg_match( '#^/([^/?]+)(.*)$#s', (string) $path, $m ) ) { return $path; }
		$first = rawurldecode( $m[1] );
		$all = self::bases_in( $lang );
		if ( ! isset( $all[ $first ] ) ) { return $path; }
		$base = $all[ $first ];
		// Phân trang "trang/N" chỉ có ở các trang danh sách của plugin coins (luật rewrite riêng, coins.php register_cpt).
		// Danh sách bài Nhân vật, Tổ chức, Quỹ, Kiến thức là kho lưu trữ của WordPress: giữ "page/N" (18/12: /vi/people/page/2 bị 404)
		$rest = in_array( $base, self::TRANG_BASES, true ) ? preg_replace( '#^/page/(\d+)(?=/|\?|$)#', '/trang/$1', $m[2], 1 ) : $m[2];
		return '/' . $base . $rest;
	}

	/** Đường dẫn nội bộ -> đường dẫn của $lang (chữ không phải ASCII được mã hoá %) */
	public static function to_lang( $path, $lang ) {
		if ( self::vi_paths( $lang ) ) { return $path; }
		if ( ! preg_match( '#^/([^/?]+)(.*)$#s', (string) $path, $m ) ) { return $path; }
		$map = self::bases_for( $lang );
		if ( ! isset( $map[ $m[1] ] ) ) { return $path; }
		$rest = preg_replace( '#^/trang/(\d+)(?=/|\?|$)#', '/page/$1', $m[2], 1 );
		$b = $map[ $m[1] ];
		return '/' . ( preg_match( '/[^\x00-\x7F]/', $b ) ? rawurlencode( $b ) : $b ) . $rest;
	}

	/** URL dùng đường dẫn gốc của ngôn ngữ khác (vd. /zh/crypto/…, /en/tien-dien-tu/…) -> đường dẫn đúng (để 301), hoặc null */
	public static function wrong_base( $path, $lang ) {
		if ( self::vi_paths( $lang ) ) { return null; }
		$fixed = self::to_lang( self::to_internal( $path, $lang ), $lang );
		$norm = function ( $p ) { return rawurldecode( $p ); };
		return $norm( $fixed ) !== $norm( $path ) ? $fixed : null;
	}

	/* ---------- Trang dùng chung ---------- */

	public static function is_shared_page( $post ) {
		$post = get_post( $post );
		if ( ! $post || $post->post_type !== 'page' ) { return false; }
		$top = $post;
		while ( $top->post_parent ) { $top = get_post( $top->post_parent ); if ( ! $top ) { return false; } }
		return in_array( $top->post_name, self::SHARED_PAGES, true );
	}

	/** Trang danh sách dữ liệu có bản dịch riêng (SPLIT_PAGES), xét theo trang cấp 1 */
	public static function is_split_page( $post ) {
		$post = get_post( $post );
		if ( ! $post || $post->post_type !== 'page' ) { return false; }
		$top = $post;
		while ( $top->post_parent ) { $top = get_post( $top->post_parent ); if ( ! $top ) { return false; } }
		return in_array( $top->post_name, self::SPLIT_PAGES, true );
	}

	public static function is_split_path( $pagename ) {
		return in_array( strtok( trim( (string) $pagename, '/' ), '/' ), self::SPLIT_PAGES, true );
	}

	public static function is_shared_path( $pagename ) {
		$first = strtok( trim( (string) $pagename, '/' ), '/' );
		return in_array( $first, self::SHARED_PAGES, true );
	}

	/** Trang đang xem là trang dùng chung hoặc bài dữ liệu (một URL cho mỗi ngôn ngữ) */
	public static function is_shared_view() {
		if ( is_singular( self::DATA_TYPES ) ) { return true; }
		return is_page() && self::is_shared_page( get_queried_object_id() );
	}

	/* ---------- Dữ liệu dịch ---------- */

	public static function row( $okey, $lang ) {
		static $cache = array();
		$k = $okey . '|' . $lang;
		if ( ! array_key_exists( $k, $cache ) ) {
			global $wpdb;
			$cache[ $k ] = $wpdb->get_row( $wpdb->prepare( 'SELECT id, src_hash, text FROM ' . self::table() . ' WHERE okey=%s AND lang=%s', $okey, $lang ) ) ?: null;
		}
		return $cache[ $k ];
	}

	/** Xếp việc dịch cho một khoá (nếu chưa có bản đúng hash) */
	public static function enqueue( $okey, $lang, $hash ) {
		global $wpdb;
		$r = self::row( $okey, $lang );
		if ( $r && $r->src_hash === $hash && $r->text !== null ) { return false; }
		if ( ! $r ) {
			$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . self::table() . ' (okey,lang,src_hash,updated_at) VALUES (%s,%s,%s,%s)', $okey, $lang, $hash, current_time( 'mysql', true ) ) );
			$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table() . ' WHERE okey=%s AND lang=%s', $okey, $lang ) );
		} else {
			$id = (int) $r->id;
		}
		if ( ! $id ) { return false; }
		// Đã có việc đang chờ cùng hash thì thôi
		$job = $wpdb->get_row( $wpdb->prepare( 'SELECT status, src_hash FROM ' . DB_ML_Queue::table() . " WHERE obj_type='data' AND obj_id=%d AND lang=%s", $id, $lang ) );
		if ( $job && $job->src_hash === $hash && in_array( $job->status, array( 'pending', 'claimed', 'failed' ), true ) ) { return false; }
		DB_ML_Queue::enqueue( 'data', $id, $lang, $hash, self::priority( $okey, $lang ) );
		return true;
	}

	/* ---------- Thứ tự dịch: coin/sàn hạng cao trước ---------- */

	/** Hạng theo vốn hoá / khối lượng: [post_id => rank], [coin_id => rank], [exchange_id => rank] (nạp một lần) */
	private static $ranks = null;

	private static function ranks() {
		if ( self::$ranks !== null ) { return self::$ranks; }
		global $wpdb;
		$r = array( 'post' => array(), 'coin' => array(), 'exchange' => array() );
		foreach ( $wpdb->get_results( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key='_db_rank' AND meta_value > 0" ) as $x ) { $r['post'][ (int) $x->post_id ] = (int) $x->meta_value; }
		if ( class_exists( 'DB_Coin_Registry' ) ) {
			foreach ( $wpdb->get_results( 'SELECT id, rnk FROM ' . DB_Coin_Registry::table() . ' WHERE rnk > 0' ) as $x ) { $r['coin'][ (int) $x->id ] = (int) $x->rnk; }
		}
		if ( class_exists( 'DB_Exchanges' ) ) {
			foreach ( $wpdb->get_results( 'SELECT id, rnk FROM ' . DB_Exchanges::table() . ' WHERE rnk > 0' ) as $x ) { $r['exchange'][ (int) $x->id ] = (int) $x->rnk; }
		}
		return self::$ranks = $r;
	}

	/**
	 * Độ ưu tiên của việc dịch một khoá (số nhỏ làm trước). Sau bài viết (30/35), trước việc phải chờ (60):
	 *   40  trang dùng chung (SEO danh sách coin, sàn…) và hạng 1–100
	 *   42  hạng 101–300,  44  hạng 301–1000,  48  còn lại / không có hạng
	 * Bản en trước các ngôn ngữ khác một bậc.
	 */
	public static function priority( $okey, $lang ) {
		$p = explode( ':', (string) $okey );
		$rank = 0;
		$tier = 8;
		if ( $p[0] === 'f' && isset( $p[1] ) ) {
			if ( get_post_type( (int) $p[1] ) === 'page' ) { $tier = 0; }
			$rank = self::ranks()['post'][ (int) $p[1] ] ?? 0;
		} elseif ( $p[0] === 'd' && isset( $p[2] ) ) {
			$rank = self::ranks()[ $p[1] ][ (int) $p[2] ] ?? 0;
		}
		if ( $rank > 0 ) { $tier = min( $tier, $rank <= 100 ? 0 : ( $rank <= 300 ? 2 : ( $rank <= 1000 ? 4 : 8 ) ) ); }
		return 40 + $tier + ( $lang === 'en' ? 0 : 1 );
	}

	/** Tính lại ưu tiên các việc dữ liệu đang chờ (wp multilang data-priority). @return int số việc đổi */
	public static function reprioritize() {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT j.id, j.lang, j.priority, d.okey FROM ' . DB_ML_Queue::table() . ' j JOIN ' . self::table() . " d ON d.id = j.obj_id
			WHERE j.obj_type = 'data' AND j.status = 'pending' AND j.priority < 60" );
		$by = array();
		foreach ( $rows as $r ) {
			$pri = self::priority( $r->okey, $r->lang );
			if ( $pri !== (int) $r->priority ) { $by[ $pri ][] = (int) $r->id; }
		}
		$n = 0;
		foreach ( $by as $pri => $ids ) {
			foreach ( array_chunk( $ids, 500 ) as $chunk ) {
				$n += (int) $wpdb->query( 'UPDATE ' . DB_ML_Queue::table() . ' SET priority = ' . (int) $pri . " WHERE status = 'pending' AND id IN (" . implode( ',', $chunk ) . ')' );
			}
		}
		return $n;
	}

	/** Nguồn của một khoá: [format, from, value] hoặc null */
	public static function source( $okey ) {
		$p = explode( ':', $okey );
		if ( $p[0] === 'f' && count( $p ) === 3 ) {
			$v = self::raw_meta( (int) $p[1], self::meta_key( $p[2] ) );
			if ( $v === '' || $v === array() || $v === null ) { return null; }
			return array( 'format' => is_array( $v ) ? 'items' : 'html', 'from' => 'vi', 'value' => $v );
		}
		if ( $p[0] === 'd' && count( $p ) === 3 && class_exists( 'DB_Desc_Vi' ) ) {
			$en = DB_Desc_Vi::source_en( $p[1], (int) $p[2] );
			return $en === '' ? null : array( 'format' => 'html', 'from' => 'en', 'value' => $en );
		}
		return null;
	}

	/** Bài có trường dịch theo bảng dữ liệu: bài coin/sàn…; trang dùng chung chỉ có SEO */
	private static function has_data_fields( $p, $field ) {
		if ( in_array( $p->post_type, self::DATA_TYPES, true ) ) { return true; }
		return in_array( $field, self::SEO_KEYS, true ) && self::is_shared_page( $p );
	}

	/** Khoá trường (trong okey) -> meta key, và ngược lại */
	public static function meta_key( $field ) { return in_array( $field, self::SEO_KEYS, true ) ? $field : '_db_f_' . $field; }
	public static function field_of( $meta_key ) {
		if ( in_array( $meta_key, self::SEO_KEYS, true ) ) { return $meta_key; }
		return strpos( (string) $meta_key, '_db_f_' ) === 0 ? substr( $meta_key, 6 ) : null;
	}

	public static function hash_of( $value ) { return md5( is_array( $value ) ? wp_json_encode( $value ) : trim( (string) $value ) ); }

	/** Ngôn ngữ đích của khoá */
	public static function targets( $okey ) {
		return strpos( $okey, 'd:' ) === 0 ? array_values( array_diff( DB_ML_Queue::targets(), array( 'en' ) ) ) : DB_ML_Queue::targets();
	}

	public static function queue_key( $okey ) {
		$src = self::source( $okey );
		if ( ! $src ) { return 0; }
		$h = self::hash_of( $src['value'] );
		$n = 0;
		foreach ( self::targets( $okey ) as $l ) { $n += self::enqueue( $okey, $l, $h ) ? 1 : 0; }
		return $n;
	}

	/** Payload cho worker */
	public static function job_payload( $data_id ) {
		global $wpdb;
		$okey = $wpdb->get_var( $wpdb->prepare( 'SELECT okey FROM ' . self::table() . ' WHERE id=%d', $data_id ) );
		$src = $okey ? self::source( $okey ) : null;
		if ( ! $src ) { return null; }
		$d = array( 'okey' => $okey, 'format' => $src['format'], 'from' => $src['from'] );
		if ( $src['format'] === 'items' ) {
			$items = array();
			array_walk_recursive( $src['value'], function ( $v, $k ) use ( &$items ) {
				if ( in_array( $k, self::ITEM_KEYS, true ) && is_string( $v ) && trim( $v ) !== '' && preg_match( '/\p{L}/u', $v ) ) { $items[] = $v; }
			} );
			$d['items'] = array_values( array_unique( $items ) );
		} else {
			$d['text'] = (string) $src['value'];
		}
		return $d;
	}

	/** Lưu kết quả worker */
	public static function complete( $data_id, $hash, array $data ) {
		global $wpdb;
		$okey = $wpdb->get_var( $wpdb->prepare( 'SELECT okey FROM ' . self::table() . ' WHERE id=%d', $data_id ) );
		$src = $okey ? self::source( $okey ) : null;
		if ( ! $src ) { return true; } // nguồn đã bị xoá
		if ( self::hash_of( $src['value'] ) !== $hash ) {
			// Nguồn đổi trong lúc dịch: bỏ kết quả cũ và xếp dịch lại theo bản mới. Trước đây chỉ trả true -> việc bị đánh "xong"
			// mà chưa có bản dịch (trang hiện tạm tiếng Việt mãi) khi nguồn đổi không qua hook. Dòng việc nhận hash mới nên
			// bước đánh done (so hash cũ) không ghi đè.
			$lang = $wpdb->get_var( $wpdb->prepare( 'SELECT lang FROM ' . self::table() . ' WHERE id=%d', $data_id ) );
			if ( $lang ) { self::enqueue( $okey, $lang, self::hash_of( $src['value'] ) ); }
			return true;
		}
		if ( $src['format'] === 'items' ) {
			$job = self::job_payload( $data_id );
			$tr = array_values( (array) ( $data['items'] ?? array() ) );
			if ( count( $tr ) !== count( $job['items'] ) ) { return new WP_Error( 'items', 'Số mục dịch không khớp' ); }
			// Mục là chữ ngắn hiển thị: bỏ mọi thẻ HTML worker trả về
			$map = array_combine( $job['items'], array_map( function ( $x ) { return wp_strip_all_tags( (string) $x ); }, $tr ) );
			$v = $src['value'];
			array_walk_recursive( $v, function ( &$x, $k ) use ( $map ) {
				if ( in_array( $k, self::ITEM_KEYS, true ) && is_string( $x ) && isset( $map[ $x ] ) && trim( $map[ $x ] ) !== '' ) { $x = $map[ $x ]; }
			} );
			$text = wp_json_encode( $v, JSON_UNESCAPED_UNICODE );
		} else {
			$text = wp_kses_post( (string) ( $data['text'] ?? '' ) );
			if ( trim( $text ) === '' ) { return new WP_Error( 'empty', 'Bản dịch rỗng' ); }
		}
		$lang = $wpdb->get_var( $wpdb->prepare( 'SELECT lang FROM ' . self::table() . ' WHERE id=%d', $data_id ) );
		$wpdb->update( self::table(), array( 'text' => $text, 'src_hash' => $hash, 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => $data_id ) );
		do_action( 'db_ml_data_translated', $okey, $lang );
		return true;
	}

	/** Bản dịch đã có (kể cả bản cũ khi nguồn vừa đổi) hoặc null */
	public static function text( $okey, $lang ) {
		$r = self::row( $okey, $lang );
		return ( $r && $r->text !== null && $r->text !== '' ) ? $r->text : null;
	}

	/* ---------- Hiển thị ---------- */

	private static function raw_meta( $post_id, $key ) {
		self::$raw = true;
		$v = get_post_meta( $post_id, $key, true );
		self::$raw = false;
		return $v;
	}

	/** Trường _db_f_* trên trang en/zh/ko/ja: bản dịch; chưa có thì bản en; chưa có nữa thì ẩn */
	public static function field_meta( $value, $post_id, $key, $single ) {
		if ( self::$raw || ! $key || DB_ML::current() === DB_ML::SOURCE ) { return $value; }
		$field = self::field_of( $key );
		if ( $field === null ) { return $value; }
		$p = get_post( $post_id );
		if ( ! $p || ! self::has_data_fields( $p, $field ) ) { return $value; }
		if ( class_exists( 'DB_Coin_Fields' ) && method_exists( 'DB_Coin_Fields', 'section' ) ) {
			$s = DB_Coin_Fields::section( $field, $p->post_type );
			if ( $s && in_array( $s['type'], self::SKIP_FIELD_TYPES, true ) ) { return $value; }
		}
		$okey = 'f:' . (int) $post_id . ':' . $field;
		$lang = DB_ML::current();
		$t = self::text( $okey, $lang );
		if ( $t === null && $lang !== 'en' ) { $t = self::text( $okey, 'en' ); }
		if ( $t === null ) {
			$raw = self::raw_meta( $post_id, $key );
			if ( $raw !== '' && $raw !== array() ) { self::lazy_queue( $okey ); }
			$out = is_array( $raw ) ? array() : '';
		} else {
			$dec = json_decode( $t, true );
			$out = ( is_array( $dec ) && ( $t[0] ?? '' ) === '[' ) ? $dec : $t;
		}
		return $single ? array( $out ) : array( $out );
	}

	/** Mô tả coin/sàn: en = bản gốc tiếng Anh, zh/ko/ja = bản dịch, chưa có thì tiếng Anh */
	public static function desc_text( $alt, $kind, $id, $en ) {
		$lang = DB_ML::current();
		if ( $lang === DB_ML::SOURCE || is_admin() ) { return $alt; }
		if ( $lang === 'en' ) { return $en; }
		$okey = 'd:' . $kind . ':' . $id;
		$t = self::text( $okey, $lang );
		if ( $t === null && class_exists( 'DB_Desc_Vi' ) && DB_Desc_Vi::row( $kind, $id ) ) { self::lazy_queue( $okey ); }
		return $t ?? $en;
	}

	/** Xếp việc khi trang được xem mà chưa có bản dịch (tối đa vài khoá mỗi lượt xem) */
	private static function lazy_queue( $okey ) {
		static $n = 0, $seen = array();
		if ( isset( $seen[ $okey ] ) || ++$n > 5 ) { return; }
		$seen[ $okey ] = true;
		$r = self::row( $okey, 'en' ) ?: self::row( $okey, 'zh' );
		if ( $r ) { return; } // đã có trong hàng đợi
		self::queue_key( $okey );
	}

	/* ---------- Đồng bộ khi sửa ---------- */

	public static function meta_changed( $meta_id, $post_id, $key, $value ) {
		$field = self::field_of( $key );
		if ( self::$raw || $field === null ) { return; }
		$p = get_post( $post_id );
		if ( ! $p || ! self::has_data_fields( $p, $field ) ) { return; }
		self::queue_key( 'f:' . (int) $post_id . ':' . $field );
	}

	public static function meta_deleted( $meta_ids, $post_id, $key, $value ) {
		$field = self::field_of( $key );
		if ( $field === null ) { return; }
		self::delete_key( 'f:' . (int) $post_id . ':' . $field );
	}

	public static function post_deleted( $post_id ) {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . self::table() . ' WHERE okey LIKE %s', 'f:' . (int) $post_id . ':%' ) );
		foreach ( $ids as $id ) { DB_ML_Queue::dequeue( 'data', (int) $id ); }
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE okey LIKE %s', 'f:' . (int) $post_id . ':%' ) );
	}

	private static function delete_key( $okey ) {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . self::table() . ' WHERE okey=%s', $okey ) );
		foreach ( $ids as $id ) { DB_ML_Queue::dequeue( 'data', (int) $id ); }
		$wpdb->delete( self::table(), array( 'okey' => $okey ) );
	}

	/** Mọi khoá hiện có: trường tự viết + mô tả đã có bản tiếng Việt */
	public static function all_keys( $kind = '' ) {
		global $wpdb;
		$keys = array();
		if ( $kind === '' || $kind === 'field' ) {
			$in = "'" . implode( "','", self::DATA_TYPES ) . "'";
			$rows = $wpdb->get_results( "SELECT m.post_id, m.meta_key FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id
				WHERE ( m.meta_key LIKE '\\_db\\_f\\_%' OR m.meta_key IN ('rank_math_title','rank_math_description') ) AND m.meta_value <> '' AND p.post_status = 'publish' AND p.post_type IN ($in) ORDER BY p.menu_order, p.ID" );
			foreach ( $rows as $r ) { $keys[] = 'f:' . $r->post_id . ':' . self::field_of( $r->meta_key ); }
			foreach ( get_posts( array( 'post_type' => 'page', 'post_status' => 'publish', 'numberposts' => -1, 'db_lang' => 'all' ) ) as $pg ) {
				if ( ! self::is_shared_page( $pg ) ) { continue; }
				foreach ( self::SEO_KEYS as $mk ) { if ( (string) get_post_meta( $pg->ID, $mk, true ) !== '' ) { $keys[] = 'f:' . $pg->ID . ':' . $mk; } }
			}
		}
		if ( ( $kind === '' || $kind === 'desc' ) && class_exists( 'DB_Desc_Vi' ) ) {
			foreach ( $wpdb->get_results( 'SELECT kind, ref_id FROM ' . DB_Desc_Vi::table() ) as $r ) { $keys[] = 'd:' . $r->kind . ':' . $r->ref_id; }
		}
		return $keys;
	}
}
