<?php
/**
 * Chữ giao diện (plugin, template tagDiv, theme) cho các ngôn ngữ khác tiếng Việt.
 *
 * Không sửa code các plugin: chuỗi tiếng Việt được rút thành từ điển (wp multilang ui-scan), Qwen dịch
 * một lần (bảng db_tr_strings, context "ui"), và khi phục vụ trang en/zh/ko/ja, HTML đầu ra được thay chữ:
 *   1. khớp nguyên văn một đoạn chữ (text node / thuộc tính title, alt, placeholder, aria-label)
 *   2. khớp mẫu có biến: "Sàn %s là gì?" -> "What is %s exchange?"
 *   3. còn chữ Việt: thay từng cụm có trong từ điển (dài trước, ngắn sau)
 * Chuỗi trong <script> cũng được xử lý (cả dạng \uXXXX của JSON).
 * Bảng dịch riêng của theme Newspaper (td_translation_map_user) được đổi theo ngôn ngữ.
 */
defined( 'ABSPATH' ) || exit;

final class DB_ML_UI {
	const CTX      = 'ui';
	const CACHE    = 'db_ml_ui_dict_';
	/** Chữ RIÊNG của tiếng Việt (bỏ â ê ô mà tiếng Pháp/Bồ/Thổ cũng dùng): nhận biết chữ Việt trên trang es/pt/fr/de/tr */
	const VI_STRICT_RE = '/[ăđơưạảấầẩẫậắằẳẵặẹẻẽếềểễệỉịọỏốồổỗộớờởỡợụủứừửữựỳỵỷỹĂĐƠƯẠẢẤẦẨẪẬẮẰẲẴẶẸẺẼẾỀỂỄỆỈỊỌỎỐỒỔỖỘỚỜỞỠỢỤỦỨỪỬỮỰỲỴỶỸ]/u';
	const LATIN_DIACRITIC = array( 'es', 'pt', 'fr', 'de', 'tr' );

	/** Còn chữ Việt? Trên trang es/pt/fr/de/tr chỉ tính chữ riêng của tiếng Việt (être, você, hâlâ không phải tiếng Việt) */
	public static function has_vi( $s ) {
		return (bool) preg_match( in_array( DB_ML::current(), self::LATIN_DIACRITIC, true ) ? self::VI_STRICT_RE : self::VI_RE, (string) $s );
	}

	const VI_RE    = '/[ăâđêôơưạảấầẩẫậắằẳẵặẹẻẽếềểễệỉịọỏốồổỗộớờởỡợụủứừửữựỳỵỷỹĂÂĐÊÔƠƯẠẢẤẦẨẪẬẮẰẲẴẶẸẺẼẾỀỂỄỆỈỊỌỎỐỒỔỖỘỚỜỞỠỢỤỦỨỪỬỮỰỲỴỶỸ]/u';
	/** Dấu tiếng Việt mà tiếng Pháp/Tây Ban Nha… cũng có ("Giá", "7 ngày qua"): chỉ dùng khi rút chữ từ code */
	const VI_WEAK_RE = '/[àáãèéìíòóõùúýÀÁÃÈÉÌÍÒÓÕÙÚÝ]/u';
	/** Từ tiếng Việt không dấu hay gặp trong nhãn giao diện ("KL 24h", "VD: BTC", "Xong") */
	const VI_ASCII_RE = '/(?<![A-Za-z])(KL|VD|Sau|Xong|Cao|Thap|Khac)(?![A-Za-z])/u';

	/** Chuỗi trong code plugin/template là chữ tiếng Việt (rút vào từ điển) */
	public static function is_vi_src( $s ) {
		$s = (string) $s;
		return (bool) ( preg_match( self::VI_RE, $s ) || preg_match( self::VI_WEAK_RE, $s ) || preg_match( self::VI_ASCII_RE, $s ) );
	}

	/**
	 * Tên riêng không dịch: chuỗi trong từ điển giao diện (không có chữ Việt) trùng tên coin / sàn / tài sản token hoá / cổ phiếu.
	 * "Bitcoin", "Ethereum" vào từ điển vì là tên mục menu; bộ tra nguyên văn bên dưới từng đổi mọi chữ "Bitcoin" trên trang
	 * (bảng giá, ô nổi bật…) thành ビットコイン, 比特币… Danh sách nhỏ, tính lại mỗi 12 giờ.
	 */
	public static function keep_names() {
		static $keep = null;
		if ( $keep === null ) { $keep = (array) get_option( 'db_ml_keep_names', array() ); } // chỉ đọc; tính lại trong cron (rebuild_keep_names)
		return $keep;
	}
	/** Tính lại danh sách tên giữ nguyên (cron mỗi ngày, hoặc wp eval 'DB_ML_UI::rebuild_keep_names();'). Không chạy trong request của khách. */
	public static function rebuild_keep_names() {
		global $wpdb;
		$cand = array();
		foreach ( $wpdb->get_col( 'SELECT DISTINCT src FROM ' . DB_ML_Queue::strings_table() . ' WHERE CHAR_LENGTH(src) <= 80' ) as $x ) {
			$x = self::norm( $x );
			if ( $x !== '' && ! self::is_vi_src( $x ) && preg_match( '/\p{L}/u', $x ) ) { $cand[ $x ] = true; }
		}
		$keep = array();
		foreach ( array_chunk( array_keys( $cand ), 500 ) as $chunk ) {
			$in = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			$hit = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_title FROM {$wpdb->posts} WHERE post_type IN ('coin','exchange','rwa','stock') AND post_status='publish' AND post_title IN ($in)", $chunk ) );
			if ( class_exists( 'DB_Coin_Registry' ) ) {
				$hit = array_merge( $hit, $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT name FROM ' . DB_Coin_Registry::table() . " WHERE name IN ($in)", $chunk ) ) );
			}
			foreach ( $hit as $h ) { $h = self::norm( $h ); if ( isset( $cand[ $h ] ) ) { $keep[ $h ] = true; } }
		}
		update_option( 'db_ml_keep_names', $keep, true );
		return $keep;
	}

	/** Chữ không có dấu riêng tiếng Việt ("Giá", "KL 24h", "Xong"): chỉ dịch khi khớp NGUYÊN VĂN một mục trong từ điển */
	public static function exact( $text ) {
		if ( mb_strlen( $text ) > 80 || ! preg_match( '/[A-Za-zÀ-ỹ]{2}/u', $text ) ) { return null; }
		self::load();
		$k = self::norm( $text );
		if ( $k === '' || isset( self::keep_names()[ $k ] ) ) { return null; }
		static $memo = array();
		if ( ! array_key_exists( $k, $memo ) ) {
			if ( ! self::is_vi_src( $k ) ) {
				// chữ ASCII/Anh/CJK (tên coin, số liệu…): chỉ tra nguyên văn, bỏ vòng mẫu cho nhanh
				$t = self::$dict[ $k ] ?? null;
			} else {
				// nguyên văn, khác hoa/thường, hoặc mẫu có biến ("Theo dõi %s"); không thay cụm trong câu
				self::$exact_only = true;
				$t = self::translate_uncached( $k );
				self::$exact_only = false;
				// nhãn biểu đồ "Vàng 28.7%": dịch phần nhãn, giữ số
				if ( ! is_string( $t ) && preg_match( '/^(.+?)\s+(-?[\d.,]+\s?%)$/u', $k, $pm ) ) {
					$l = self::exact( $pm[1] );
					$t = $l === null ? null : $l . ' ' . $pm[2];
				}
			}
			if ( ! is_string( $t ) || $t === '' || $t === $k ) { $t = null; }
			if ( count( $memo ) < 5000 ) { $memo[ $k ] = $t; }
		} else {
			$t = $memo[ $k ];
		}
		if ( $t === null ) { return null; }
		$lead = preg_match( '/^\s+/u', $text, $a ) ? $a[0] : '';
		$trail = preg_match( '/\s+$/u', $text, $b ) ? $b[0] : '';
		return $lead . $t . $trail;
	}

	/** Plugin chỉ có trang quản trị: không cần dịch */
	const SKIP_FILES = '#(news-watch|social|stats|tg-alert|wasabi-|auto-links|key-log|key-mask|admin-labels|admin-columns|multilang|hardening|editor-font|rankmath-fields|cpt-tpl-scope)#';

	private static $dict = null;      // nguyên văn => bản dịch
	private static $exact_only = false; // exact(): bỏ bước thay cụm
	private static $patterns = null;  // [regex, bản dịch có %s]
	private static $sub_re = array(); // các regex thay cụm (chia nhỏ: PCRE giới hạn kích thước một regex)
	private static $dict_lc = null;   // khoá viết thường
	/** Tên, mã của coin/sàn đang xem (để gom chữ thành mẫu) */
	public static $item_names = array();
	private static $misses = array(); // chữ Việt chưa có trong từ điển (tự xếp hàng dịch)
	private static $in_script = false;
	private static $js_miss = false;
	/** "5 ngày trước" theo trật tự từng ngôn ngữ (%s = số + đơn vị đã dịch: "5 days", "5 дн.", "5 Tagen", "5天") */
	const AGO_FMT = array( 'en' => '%s ago', 'zh' => '%s前', 'ko' => '%s 전', 'ja' => '%s前', 'zh-tw' => '%s前', 'es' => 'hace %s', 'pt' => 'há %s', 'ru' => '%s назад', 'tr' => '%s önce', 'de' => 'vor %s', 'fr' => 'il y a %s' );
	/** Hậu tố "trước" của tagDiv (time_ago_add_txt) khi chỉ được nối sau: dùng cho cấu hình khối (tải thêm qua ajax không qua bộ lọc) */
	const AGO_SUFFIX = array( 'en' => 'ago', 'zh' => '前', 'ko' => '전', 'ja' => '前', 'zh-tw' => '前', 'es' => 'atrás', 'pt' => 'atrás', 'ru' => 'назад', 'tr' => 'önce', 'de' => 'zuvor', 'fr' => 'plus tôt' );

	/**
	 * Ngày dạng "x trước" của tagDiv: số + đơn vị (đã dịch) + hậu tố time_ago_add_txt. Hậu tố trong nội dung đã dịch thường sai nghĩa
	 * ("5 days Before", "5 дн. до", "5 Tagen vor", "5 jours avant") và nhiều ngôn ngữ đặt chữ trước số -> viết lại theo AGO_FMT.
	 */
	public static function fix_ago( $text ) {
		$lang = DB_ML::current();
		if ( ! isset( self::AGO_FMT[ $lang ] ) ) { return null; }
		$k = trim( $text );
		if ( ! preg_match( '/^(\d+\s?[^\s\d][^\s]*)\s*(trước|ago|before|previous|до|раньше|назад|vor|zuvor|avant|antes|atrás|önce|之前|以前|前|전|이전)$/iu', $k, $m ) ) { return null; }
		$out = sprintf( self::AGO_FMT[ $lang ], $m[1] );
		return $out === $k ? null : $out;
	}  // js_tr(): cho phép gom chữ Việt chưa dịch trong JS
	private static $no_miss = false;  // đang dịch thuộc tính value=: không gom chữ chưa dịch

	public static function init() {
		add_action( 'init', function () { if ( ! wp_next_scheduled( 'db_ml_keep_names' ) ) { wp_schedule_event( time() + 300, 'daily', 'db_ml_keep_names' ); } } );
		add_action( 'db_ml_keep_names', array( __CLASS__, 'rebuild_keep_names' ) );
		if ( is_admin() || DB_ML::current() === DB_ML::SOURCE || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) { return; }
		add_action( 'template_redirect', array( __CLASS__, 'start' ), 0 );
	}

	public static function start() {
		if ( is_feed() || is_robots() || is_trackback() ) { return; }
		if ( is_singular( DB_ML_Data::DATA_TYPES ) ) {
			$id = get_queried_object_id();
			$n = array_filter( array_unique( array( get_the_title( $id ), (string) get_post_meta( $id, '_db_name', true ), (string) get_post_meta( $id, '_db_symbol', true ) ) ), function ( $x ) { return mb_strlen( $x ) >= 2; } );
			usort( $n, function ( $a, $b ) { return mb_strlen( $b ) - mb_strlen( $a ); } );
			self::$item_names = $n;
		}
		ob_start( array( __CLASS__, 'filter_html' ) );
	}

	/* ---------- Từ điển ---------- */

	private static function load() {
		if ( self::$dict !== null ) { return; }
		$lang = DB_ML::current();
		$ver = (int) get_option( 'db_ml_ui_ver', 1 );
		$key = self::CACHE . $lang . '_' . $ver;
		$c = wp_cache_get( $key, 'db_ml' );
		$use_tr = ! wp_using_ext_object_cache();
		if ( ! is_array( $c ) && $use_tr ) {
			// Không có object cache bền: transient theo ngôn ngữ (một khoá, ghi đè khi db_ml_ui_ver đổi)
			$tr = get_transient( self::CACHE . $lang );
			if ( is_array( $tr ) && ( $tr['ver'] ?? 0 ) === $ver && is_array( $tr['c'] ?? null ) ) { $c = $tr['c']; }
		}
		if ( ! is_array( $c ) ) {
			global $wpdb;
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT id, src, text FROM " . DB_ML_Queue::strings_table() . " WHERE lang=%s AND context IN ('ui','ui-auto','menu','tpl') AND text IS NOT NULL AND text <> ''", $lang ) );
			$c = array( 'dict' => array(), 'pat' => array() );
			foreach ( $rows as $r ) {
				$src = self::norm( $r->src );
				if ( $src === '' ) { continue; }
				if ( preg_match( '/%(\d+\$)?[sd]|\{[a-z_]+\}/', $src ) ) {
					// Bản dịch phải giữ đủ biến; lệch -> không dùng (máy chủ đã từ chối bản lệch khi nhận, xem queue.php)
					if ( self::vars_of( $src ) !== self::vars_of( $r->text ) ) { continue; }
					$c['pat'][] = array( $src, $r->text );
				} else {
					$c['dict'][ $src ] = $r->text;
				}
			}
			wp_cache_set( $key, $c, 'db_ml', DAY_IN_SECONDS );
			if ( $use_tr ) { set_transient( self::CACHE . $lang, array( 'ver' => $ver, 'c' => $c ), DAY_IN_SECONDS ); }
		}
		self::$dict = $c['dict'];
		self::$dict_lc = array();
		foreach ( self::$dict as $k => $v ) { self::$dict_lc[ mb_strtolower( $k ) ] = $v; }
		self::$patterns = array();
		// Mẫu dài trước (cụ thể hơn)
		usort( $c['pat'], function ( $a, $b ) { return mb_strlen( $b[0] ) - mb_strlen( $a[0] ); } );
		foreach ( $c['pat'] as $p ) {
			$re = preg_quote( $p[0], '/' );
			$re = preg_replace( '/%(\d+\\\\\$)?[sd]/', '(.+?)', $re );
			$re = str_replace( '%%', '%', $re ); // "%%" trong mẫu sprintf = dấu % thật
			// {ten}, {sym}… (chữ mẫu của plugin dữ liệu): biến có tên, bản dịch giữ đúng tên biến
			$names = array();
			$re = preg_replace_callback( '/\\\{([a-z_]+)\\\}/', function ( $m ) use ( &$names ) { $names[] = $m[1]; return '(.+?)'; }, $re );
			if ( $names && preg_match( '/%(\d+\$)?[sd]/', $p[0] ) ) { continue; } // trộn hai kiểu: bỏ
			// Mẫu phải có chữ tiếng Việt ngoài biến (mẫu "{name}" hay "%s: %s" khớp mọi thứ)
			$lit = preg_replace( '/%(\d+\$)?[sd]|\{[a-z_]+\}/', '', $p[0] );
			if ( ! preg_match( self::VI_RE, $lit ) && ! ( self::is_vi_src( $lit ) && preg_match( '/[A-Za-zÀ-ỹ]{2}/u', $lit ) ) ) { continue; }
			self::$patterns[] = array( '/^' . $re . '$/us', $p[1], $names );
		}
		$keys = array_filter( array_keys( self::$dict ), function ( $k ) { return preg_match( self::VI_RE, $k ) && mb_strlen( $k ) >= 2; } );
		usort( $keys, function ( $a, $b ) { return mb_strlen( $b ) - mb_strlen( $a ); } );
		self::$sub_re = self::sub_regexes( $keys );
	}

	/**
	 * Gom các cụm thành nhiều regex, giữ nguyên thứ tự (dài trước). Chia theo số byte chứ không chỉ theo số cụm: PCRE giới hạn một
	 * regex ~64 KB sau khi biên dịch, 300 cụm dài sẽ vượt ("regular expression is too large") và cả nhóm bị bỏ qua.
	 */
	public static function sub_regexes( $keys, $max_bytes = 16000, $max_keys = 300 ) {
		$out = array();
		$alt = array();
		$len = 0;
		$flush = function () use ( &$out, &$alt, &$len ) {
			if ( $alt ) { $out[] = '/(?<![\p{L}\p{N}])(' . implode( '|', $alt ) . ')(?![\p{L}\p{N}])/u'; }
			$alt = array();
			$len = 0;
		};
		foreach ( $keys as $k ) {
			$q = preg_quote( (string) $k, '/' );
			$n = strlen( $q ) + 1;
			if ( $n > $max_bytes ) { continue; } // một cụm quá dài (cả đoạn văn): chỉ khớp nguyên câu qua từ điển
			if ( $len + $n > $max_bytes || count( $alt ) >= $max_keys ) { $flush(); }
			$alt[] = $q;
			$len += $n;
		}
		$flush();
		return $out;
	}

	/** Danh sách biến (%s, %1$s, {ten}) đã sắp xếp, để so nguồn với bản dịch */
	public static function vars_of( $s ) {
		preg_match_all( '/%(?:\d+\$)?[sd]|\{[a-z_]+\}/', (string) $s, $m );
		$v = $m[0];
		sort( $v );
		return $v;
	}

	public static function norm( $s ) {
		$s = html_entity_decode( (string) $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( preg_replace( '/\s+/u', ' ', $s ) );
	}

	/** Dịch một đoạn chữ thuần (đã giải mã entity). Trả null nếu không đổi. */
	public static function translate( $text ) {
		if ( ! preg_match( self::VI_RE, $text ) ) { return null; }
		static $memo = array();
		if ( array_key_exists( $text, $memo ) ) { return $memo[ $text ]; }
		$r = self::translate_uncached( $text );
		if ( count( $memo ) < 5000 && ! ( self::$no_miss && $r === null ) ) { $memo[ $text ] = $r; } // value= chưa dịch: để chỗ khác còn gom được
		return $r;
	}

	private static function translate_uncached( $text ) {
		self::load();
		$k = self::norm( $text );
		if ( isset( self::keep_names()[ $k ] ) ) { return null; } // tên coin / sàn / tài sản: không dịch (cả trong script)
		// Tên ngôn ngữ trong bộ chọn ngôn ngữ giữ nguyên chữ gốc
		if ( in_array( $k, wp_list_pluck( DB_ML::languages(), 'native' ), true ) ) { return null; }
		// "1 day trước" (theme ghép thời gian + chữ "trước" trong template) -> trật tự từ đúng từng ngôn ngữ
		if ( preg_match( '/^(\d+\s?\S+)\s+trước$/u', $k, $m ) ) {
			$fmt = self::AGO_FMT;
			return sprintf( $fmt[ DB_ML::current() ] ?? '%s', $m[1] );
		}
		if ( isset( self::$dict[ $k ] ) ) { return self::$dict[ $k ]; }
		$lc = mb_strtolower( $k );
		if ( isset( self::$dict_lc[ $lc ] ) ) {
			$t = self::$dict_lc[ $lc ];
			if ( $k === mb_strtoupper( $k ) ) { return mb_strtoupper( $t ); }                     // TIN TỨC -> NEWS
			if ( $k === $lc ) { return mb_strtolower( mb_substr( $t, 0, 1 ) ) . mb_substr( $t, 1 ); } // tiền điện tử -> cryptocurrency
			return $t;
		}
		foreach ( self::$patterns as $p ) {
			if ( preg_match( $p[0], $k, $m ) ) {
				$args = array_slice( $m, 1 );
				// biến trong mẫu cũng có thể là chữ cần dịch
				static $depth = 0;
				if ( $depth < 3 ) {
					$depth++;
					$args = array_map( function ( $a ) use ( $k ) { $t = $a !== $k ? DB_ML_UI::translate( $a ) : null; return $t ?? $a; }, $args );
					$depth--;
				}
				$out = $p[1];
				if ( ! empty( $p[2] ) ) {
					$map = array();
					foreach ( $p[2] as $j => $name ) { $map[ '{' . $name . '}' ] = $args[ $j ] ?? ''; }
					return strtr( $out, $map );
				}
				$i = 0;
				$out = preg_replace_callback( '/%(?:(\d+)\$)?[sd]/', function ( $mm ) use ( $args, &$i ) {
					$idx = isset( $mm[1] ) && $mm[1] !== '' ? (int) $mm[1] - 1 : $i++;
					return $args[ $idx ] ?? '';
				}, $out );
				$out = str_replace( '%%', '%', $out );
				return $out;
			}
		}
		if ( self::$exact_only ) { return null; }
		if ( self::$sub_re ) {
			$dict = self::$dict;
			$r = $k;
			foreach ( self::$sub_re as $re ) {
				$r2 = preg_replace_callback( $re, function ( $m ) use ( $dict ) { return $dict[ $m[1] ] ?? $m[0]; }, $r );
				if ( $r2 !== null ) { $r = $r2; }
			}
			// Thay cụm chỉ khi kết quả không còn chữ Việt, hoặc đoạn ngắn; tránh câu dài nửa Việt nửa ngoại ngữ
			if ( $r !== null && $r !== $k && ( ! self::has_vi( $r ) || mb_strlen( $k ) <= 40 ) ) {
				if ( self::has_vi( $r ) ) { self::miss( $k ); }
				return $r;
			}
		}
		self::miss( $k );
		return null;
	}

	private static function miss( $k ) {
		if ( ( self::$in_script && ! self::$js_miss ) || self::$no_miss || ! self::looks_like_text( $k ) ) { return; }
		if ( ! self::has_vi( $k ) ) { return; } // chữ của chính trang (vd. tiếng Pháp có ê) chứ không phải tiếng Việt chưa dịch
		// Số thay đổi theo trang ("145 kết quả") -> ghi thành mẫu "%s kết quả"
		$k = preg_replace( '/(?<![\p{L}])[\d$€£¥#+\-]*\d[\d.,%KMBTkmbt]*(?![\p{L}])/u', '%s', $k );
		// Trang dữ liệu: tên/mã của mục đang xem -> %s (một mẫu dùng cho mọi coin/sàn)
		foreach ( self::$item_names as $nm ) {
			$k = preg_replace( '/(?<![\p{L}\p{N}])' . preg_quote( $nm, '/' ) . '(?![\p{L}\p{N}])/u', '%s', $k );
		}
		if ( self::$item_names ) { $k = preg_replace( '/\((?:[A-Z0-9][A-Z0-9.\-]{1,14})\)/u', '(%s)', $k ); } // mã token trong ngoặc
		if ( ! preg_match( '/\p{L}/u', str_replace( '%s', '', $k ) ) ) { return; }
		self::$misses[ $k ] = true;
	}

	/* ---------- Thay chữ trong HTML ---------- */

	/** Kết quả preg_* (null khi regex lỗi) -> giữ chuỗi cũ, không bao giờ làm mất nội dung trang */
	private static function safe( $old, $new ) { return is_string( $new ) ? $new : $old; }

	public static function filter_html( $html ) {
		if ( ! is_string( $html ) || stripos( $html, '<html' ) === false ) { return $html; }
		// Tách <script>/<style>/<textarea> ra để xử lý riêng
		$parts = preg_split( '#(<script\b[^>]*>.*?</script>|<style\b[^>]*>.*?</style>|<textarea\b[^>]*>.*?</textarea>|<!--.*?-->)#is', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		foreach ( $parts as $i => $p ) {
			if ( $p === '' ) { continue; }
			if ( $i % 2 === 1 ) {
				if ( stripos( $p, '<script' ) === 0 ) { $parts[ $i ] = stripos( $p, 'application/ld+json' ) === false ? self::filter_script( $p ) : self::filter_ldjson( $p ); }
				continue;
			}
			// text node
			$p = self::safe( $p, preg_replace_callback( '/>([^<]+)</u', function ( $m ) {
				$raw = $m[1];
				$plain = html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$t = preg_match( '/^\s*\d/u', $plain ) ? DB_ML_UI::fix_ago( $plain ) : null;
				if ( $t === null ) { $t = preg_match( DB_ML_UI::VI_RE, $raw ) ? DB_ML_UI::translate( $plain ) : DB_ML_UI::exact( $plain ); }
				if ( $t === null ) { return $m[0]; }
				$lead = preg_match( '/^\s+/u', $raw, $a ) ? $a[0] : '';
				$trail = preg_match( '/\s+$/u', $raw, $b ) ? $b[0] : '';
				return '>' . $lead . esc_html( $t ) . $trail . '<';
			}, $p ) );
			// thuộc tính hiển thị
			$p = self::safe( $p, preg_replace_callback( '/\s(title|alt|placeholder|aria-label|data-title|data-label|data-placeholder|value)="([^"]*)"/u', function ( $m ) {
				if ( ! preg_match( DB_ML_UI::VI_RE, $m[2] ) ) {
					if ( $m[1] === 'value' ) { return $m[0]; }
					$x = DB_ML_UI::exact( html_entity_decode( $m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
					return $x === null ? $m[0] : ' ' . $m[1] . '="' . esc_attr( $x ) . '"';
				}
				// value= (giá trị form, có thể là dữ liệu): dịch nếu từ điển có, không xếp hàng chữ chưa dịch
				self::$no_miss = $m[1] === 'value';
				$t = DB_ML_UI::translate( html_entity_decode( $m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
				self::$no_miss = false;
				return $t === null ? $m[0] : ' ' . $m[1] . '="' . esc_attr( $t ) . '"';
			}, $p ) );
			// thẻ meta chia sẻ / SEO
			$p = self::safe( $p, preg_replace_callback( '/(<meta\s+(?:name|property|itemprop)="(description|og:title|og:description|og:image:alt|twitter:title|twitter:description|twitter:image:alt|headline|name)"\s+content=")([^"]*)(")/u', function ( $m ) {
				if ( ! preg_match( DB_ML_UI::VI_RE, $m[3] ) ) { return $m[0]; }
				$t = DB_ML_UI::translate( html_entity_decode( $m[3], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
				// Ảnh đại diện dùng chung với bài tiếng Việt: chú thích ảnh = tiêu đề bản dịch
				if ( $t === null && substr( $m[2], -9 ) === 'image:alt' && is_singular() ) { $t = wp_strip_all_tags( html_entity_decode( get_the_title( get_queried_object_id() ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ); }
				return ( $t === null || $t === '' ) ? $m[0] : $m[1] . esc_attr( $t ) . $m[4];
			}, $p ) );
			$parts[ $i ] = $p;
		}
		$out = implode( '', $parts );
		// Link phân trang của trang dữ liệu: /crypto/trang/2 -> /crypto/page/2
		$out = preg_replace( '#(/(?:' . implode( '|', array_map( 'preg_quote', DB_ML_Data::BASES ) ) . '))/trang/(\d+)#', '$1/page/$2', $out );
		self::queue_misses();
		return $out;
	}

	/** Chữ Việt chưa có bản dịch: xếp hàng (tối đa 40 mỗi lượt xem) để worker dịch bổ sung */
	private static function queue_misses() {
		// Bài dữ liệu: chỉ gom khi biết tên mục (để thay bằng %s); loại bài khác không thuộc đa ngôn ngữ thì bỏ
		if ( is_singular() && ! is_singular( DB_ML::post_types() ) && ! ( is_singular( DB_ML_Data::DATA_TYPES ) && self::$item_names ) ) { return; }
		// Trang tìm kiếm / 404: chữ do người xem gõ, không gom
		if ( is_search() || is_404() ) { return; }
		$lang = DB_ML::current();
		$n = 0;
		foreach ( array_keys( self::$misses ) as $m ) {
			if ( mb_strlen( $m ) > 80 || ( self::$item_names && mb_strlen( $m ) > 60 ) ) { continue; }
			if ( ++$n > 40 ) { break; }
			if ( isset( self::$dict[ $m ] ) ) { continue; }
			DB_ML_Queue::string( $m, $lang, 'ui-auto' );
		}
	}

	/** JSON-LD (FAQ, breadcrumb…): dịch từng giá trị chuỗi có chữ Việt, giữ nguyên cấu trúc */
	private static function filter_ldjson( $tag ) {
		if ( ! preg_match( '#^(<script\b[^>]*>)(.*)(</script>)$#is', $tag, $m ) ) { return $tag; }
		$data = json_decode( $m[2], true ); // Rank Math viết chữ Việt dạng \uXXXX: phải giải mã rồi mới biết có chữ Việt
		if ( ! is_array( $data ) ) { return $tag; }
		$lang = DB_ML::languages()[ DB_ML::current() ] ?? array();
		$in_lang = (string) ( $lang['hreflang'] ?? DB_ML::current() );
		$walk = function ( $v, $k = null ) use ( &$walk, $in_lang ) {
			if ( $k === 'inLanguage' && is_string( $v ) ) { return $in_lang; } // schema của bản dịch không còn là "vi"
			if ( is_array( $v ) ) { $o = array(); foreach ( $v as $kk => $vv ) { $o[ $kk ] = $walk( $vv, $kk ); } return $o; }
			if ( ! is_string( $v ) || ! preg_match( DB_ML_UI::VI_RE, $v ) || preg_match( '#^https?://#', $v ) ) { return $v; }
			$t = DB_ML_UI::translate( $v );
			// Chú thích ảnh đại diện (dùng chung với bài tiếng Việt) chưa có bản dịch: dùng tiêu đề bản dịch
			if ( $t === null && in_array( $k, array( 'caption', 'description' ), true ) && is_singular() ) { $t = wp_strip_all_tags( html_entity_decode( get_the_title( get_queried_object_id() ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ); }
			return ( $t === null || $t === '' ) ? $v : $t;
		};
		$new = $walk( $data );
		if ( $new === $data ) { return $tag; }
		$json = wp_json_encode( $new, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP );
		return $json ? $m[1] . $json . $m[3] : $tag;
	}

	/** Chuỗi JS: '…', "…" (kể cả \uXXXX) có chữ Việt */
	private static function filter_script( $js ) {
		self::$in_script = true;
		// Lượng từ possessive (*+), không quay lui: chuỗi dài (JSON cấu hình khối tagDiv) không làm cạn JIT stack của PCRE
		$out = preg_replace_callback( '/(["\'])((?:(?!\1)[^\\\\\n]|\\\\.)*+)\1/u', function ( $m ) {
			$q = $m[1];
			$s = $m[2];
			$decoded = json_decode( '"' . str_replace( array( '\\\'', '"' ), array( "'", '\\"' ), $q === '"' ? str_replace( '\\"', '"', $s ) : $s ) . '"' );
			if ( ! is_string( $decoded ) || $decoded === '' ) { return $m[0]; }
			// Cấu hình khối tagDiv là JSON trong chuỗi JS ('{"custom_title":"Tin tức Bitcoin","more_txt":"Xem thêm","time_ago_add_txt":"trước",…}'):
			// tagDiv dùng lại khi tải thêm/ajax, nên dịch các khoá hiển thị; giữ nguyên mọi khoá khác
			if ( $decoded[0] === '{' && preg_match( '/"(custom_title|more_txt|time_ago_add_txt)"/', $decoded ) && ( preg_match( DB_ML_UI::VI_RE, $decoded ) || strpos( $decoded, '"time_ago_add_txt"' ) !== false ) ) {
				$o = json_decode( $decoded );
				if ( ! is_object( $o ) ) { return $m[0]; }
				$ch = false;
				$suf = DB_ML_UI::AGO_SUFFIX[ DB_ML::current() ] ?? null;
				if ( $suf !== null && isset( $o->time_ago_add_txt ) && is_string( $o->time_ago_add_txt ) && $o->time_ago_add_txt !== $suf ) { $o->time_ago_add_txt = $suf; $ch = true; }
				foreach ( array( 'custom_title', 'more_txt' ) as $key ) {
					if ( isset( $o->$key ) && is_string( $o->$key ) && preg_match( DB_ML_UI::VI_RE, $o->$key ) ) {
						$r = DB_ML_UI::js_tr( $o->$key );
						if ( $r !== null ) { $o->$key = $r; $ch = true; }
					}
				}
				$x = $ch ? wp_json_encode( $o ) : false;
				if ( ! $x ) { return $m[0]; }
				$enc = substr( wp_json_encode( $x ), 1, -1 );
				if ( $q === "'" ) { $enc = str_replace( array( '\\"', "'" ), array( '"', "\\'" ), $enc ); }
				return $q . $enc . $q;
			}
			if ( ! preg_match( DB_ML_UI::VI_RE, $decoded ) ) {
				if ( strpos( $decoded, '<' ) !== false ) {
					// chuỗi JS chứa HTML ('<span>7 ngày qua</span>'): thay đoạn chữ khớp nguyên văn từ điển
					$x = preg_replace_callback( '/>([^<]+)</u', function ( $y ) {
						$r = DB_ML_UI::exact( html_entity_decode( $y[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
						return $r === null ? $y[0] : '>' . esc_html( $r ) . '<';
					}, $decoded );
					if ( ! is_string( $x ) || $x === $decoded ) { return $m[0]; }
				} else {
					$x = DB_ML_UI::exact( $decoded );
				}
				if ( $x === null ) { return $m[0]; }
				$enc = substr( wp_json_encode( $x ), 1, -1 );
				if ( $q === "'" ) { $enc = str_replace( array( '\\"', "'" ), array( '"', "\\'" ), $enc ); }
				return $q . $enc . $q;
			}
			if ( strpos( $decoded, '<' ) !== false && ! preg_match( '/[{};]|function\s*\(/', $decoded ) ) {
				// chuỗi JS chứa HTML ('<button>Đăng nhập</button>'): dịch các đoạn chữ bên trong
				$t = preg_replace_callback( '/>([^<]+)</u', function ( $x ) {
					$r = DB_ML_UI::js_tr( html_entity_decode( $x[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
					return $r === null ? $x[0] : '>' . esc_html( $r ) . '<';
				}, $decoded );
				if ( $t === $decoded ) { return $m[0]; }
			} else {
				if ( ! DB_ML_UI::looks_like_text( $decoded ) ) { return $m[0]; }
				$t = DB_ML_UI::js_tr( $decoded );
			}
			if ( $t === null ) { return $m[0]; }
			$enc = substr( wp_json_encode( $t ), 1, -1 ); // dạng \uXXXX, đã thoát "
			if ( $q === "'" ) { $enc = str_replace( array( '\\"', "'" ), array( '"', "\\'" ), $enc ); }
			return $q . $enc . $q;
		}, $js );
		self::$in_script = false;
		// Regex lỗi (khối script quá lớn vượt giới hạn PCRE, hoặc UTF-8 hỏng) trả null: giữ nguyên script gốc,
		// không được để rỗng (mất cả khối JS của theme, vd. khởi tạo menu tagDiv -> menu không bấm được)
		if ( ! is_string( $out ) ) {
			if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) { error_log( 'DB_ML_UI::filter_script: preg lỗi ' . preg_last_error() . ', giữ nguyên script ' . strlen( $js ) . ' byte' ); }
			return $js;
		}
		return $out;
	}

	/** Chuỗi là câu chữ hiển thị, không phải mảnh mã JS/CSS */
	/**
	 * Chữ trong JS (thông báo lỗi, nút, menu tài khoản…): chỉ dịch khi khớp nguyên văn hoặc mẫu có biến, KHÔNG thay từng cụm
	 * (thay cụm sinh câu lai "Нет tìm thấy coin nào."). Chưa có bản dịch thì xếp hàng cho máy dịch, tạm để nguyên tiếng Việt.
	 */
	private static function js_tr( $text ) {
		static $memo = array();
		$k = self::norm( $text );
		if ( $k === '' ) { return null; }
		if ( ! array_key_exists( $k, $memo ) ) {
			self::$exact_only = true;
			$r = self::translate_uncached( $k );
			self::$exact_only = false;
			if ( ! is_string( $r ) || $r === '' || $r === $k ) {
				$r = null;
				if ( preg_match( self::VI_STRICT_RE, $k ) && mb_strlen( $k ) <= 80 ) { self::$js_miss = true; self::miss( $k ); self::$js_miss = false; }
			}
			if ( count( $memo ) < 3000 ) { $memo[ $k ] = $r; }
		} else {
			$r = $memo[ $k ];
		}
		if ( $r === null ) { return null; }
		$lead = preg_match( '/^\s+/u', $text, $a ) ? $a[0] : '';
		$trail = preg_match( '/\s+$/u', $text, $b ) ? $b[0] : '';
		return $lead . $r . $trail;
	}

	public static function looks_like_text( $s ) {
		return mb_strlen( $s ) <= 300 && ! preg_match( '/[{};=<>]|function\s*\(|=>|&&|\|\||\$\(|\bvar\b|\bconst\b|\bthis\./u', $s );
	}

	/* ---------- Theme Newspaper ---------- */

	/** Bảng dịch của theme (khoá tiếng Anh => chữ hiển thị) theo ngôn ngữ đang xem */
	public static function theme_map( $o ) {
		if ( is_admin() || ! is_array( $o ) || empty( $o['td_translation_map_user'] ) || DB_ML::current() === DB_ML::SOURCE ) { return $o; }
		$lang = DB_ML::current();
		foreach ( $o['td_translation_map_user'] as $en => $vi ) {
			if ( $lang === 'en' ) {
				$o['td_translation_map_user'][ $en ] = $en === strtoupper( $en ) ? ucfirst( strtolower( $en ) ) : $en;
			} elseif ( $vi !== '' ) {
				self::load();
				$o['td_translation_map_user'][ $en ] = self::$dict[ self::norm( $vi ) ] ?? $vi;
			}
		}
		return $o;
	}

	/* ---------- Rút chuỗi từ code / template / theme ---------- */

	/** @return array [chuỗi => nguồn] */
	public static function extract() {
		$msgs = array();
		$add = function ( $s, $from ) use ( &$msgs ) {
			// bỏ mảnh thẻ HTML dở dang ở đầu/cuối: 'Bộ lọc <span class="x"' , '> Giữ trang'
			$s = preg_replace( '/<[^>]*$/s', '', (string) $s );
			$s = preg_replace( '/^[^<]*?>/s', '', $s );
			if ( strpos( $s, '<' ) !== false || strpos( $s, '="' ) !== false ) { return; }
			if ( preg_match( '/\|\||\/\*|\*\/|function\s*\(|=>|\);|\bvar\s|document\.|\.length/', $s ) ) { return; }
			$s = DB_ML_UI::norm( $s );
			if ( $s === '' || mb_strlen( $s ) > 3000 || ! DB_ML_UI::is_vi_src( $s ) ) { return; }
			// Chỉ có dấu chung với tiếng Pháp/Tây Ban Nha/Bồ: bỏ tên/tiểu sử bút danh viết sẵn bằng ngôn ngữ đó, regex, chuỗi dài
			if ( ! preg_match( DB_ML_UI::VI_RE, $s ) && ( strpos( (string) $from, 'pen-authors' ) !== false || mb_strlen( $s ) > 60 || preg_match( '/[|~\\\\]|[çñœ]/u', $s ) ) ) { return; }
			$msgs[ $s ] = $from;
		};
		$add_html = function ( $html, $from ) use ( $add ) {
			// Khối mã JS/CSS: chỉ lấy các chuỗi trong nháy có chữ Việt ('Biến động: ', "Xem thêm")
			if ( preg_match( '/function\s*\(|=>|;\s*\}|\bvar\s|\.innerHTML|document\./', $html ) ) {
				if ( preg_match_all( '/\'((?:\\\\.|[^\'\\\\\n])*)\'|"((?:\\\\.|[^"\\\\\n])*)"/u', $html, $mm, PREG_SET_ORDER ) ) {
					foreach ( $mm as $q ) {
						$v = stripcslashes( $q[1] !== '' ? $q[1] : ( $q[2] ?? '' ) );
						if ( DB_ML_UI::looks_like_text( $v ) ) { $add( $v, $from ); }
					}
				}
				return;
			}
			if ( strpos( $html, '<' ) === false ) { $add( $html, $from ); return; }
			foreach ( preg_split( '/<[^>]*>/', $html ) as $t ) { $add( $t, $from ); }
			if ( preg_match_all( '/\s(?:title|alt|placeholder|aria-label|data-title|data-label|value)="([^"]*)"/u', $html, $m ) ) {
				foreach ( $m[1] as $a ) { $add( $a, $from ); }
			}
		};

		// 1) Code PHP
		$dirs = array( WP_CONTENT_DIR . '/plugins', WP_CONTENT_DIR . '/mu-plugins', get_stylesheet_directory() );
		$own = array_map( function ( $f ) { return dirname( $f ); }, glob( WP_CONTENT_DIR . '/plugins/*/*.php' ) );
		foreach ( $dirs as $dir ) {
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $f ) {
				$path = (string) $f;
				if ( substr( $path, -4 ) !== '.php' || preg_match( self::SKIP_FILES, $path ) ) { continue; }
				// chỉ plugin tùy biến (có Update URI: false) và mu-plugin, child theme
				if ( strpos( $path, '/plugins/' ) !== false && strpos( $path, '/mu-plugins/' ) === false ) {
					$main = WP_CONTENT_DIR . '/plugins/' . explode( '/', substr( $path, strlen( WP_CONTENT_DIR . '/plugins/' ) ) )[0];
					$mf = $main . '/' . basename( $main ) . '.php';
					$head = is_file( $mf ) ? file_get_contents( $mf, false, null, 0, 1500 ) : '';
					if ( strpos( $head, 'Update URI: false' ) === false ) { continue; }
				}
				self::scan_php( file_get_contents( $path ), basename( $path ), $add, $add_html );
			}
		}

		// 2) Template tagDiv (nguyên khối base64, thuộc tính base64(urlencode), chữ thường)
		global $wpdb;
		foreach ( $wpdb->get_results( "SELECT ID, post_title, post_content FROM {$wpdb->posts} WHERE post_type='tdb_templates' AND post_status='publish'" ) as $p ) {
			$c = $p->post_content;
			if ( preg_match( '#^[A-Za-z0-9+/=\s]{40,}$#', $c ) ) { $c = (string) base64_decode( $c ); }
			self::scan_tdc( $c, 'tpl:' . $p->post_title, $add_html );
		}
		// 2b) Trang dùng chung (một trang tiếng Việt hiển thị cho mọi ngôn ngữ): chữ trong nội dung dịch ở tầng hiển thị
		foreach ( $wpdb->get_results( "SELECT ID, post_title, post_content FROM {$wpdb->posts} WHERE post_type='page' AND post_status='publish'" ) as $p ) {
			if ( ! DB_ML_Data::is_shared_page( get_post( (int) $p->ID ) ) ) { continue; }
			self::scan_tdc( (string) $p->post_content, 'page:' . $p->post_title, $add_html );
		}
		// 3) Theme Newspaper
		$o = get_option( 'td_011' );
		foreach ( (array) ( $o['td_translation_map_user'] ?? array() ) as $en => $vi ) {
			if ( $vi !== '' ) { $add( $vi, 'theme' ); }
		}
		return $msgs;
	}

	private static function scan_tdc( $c, $from, $add_html ) {
		// thuộc tính shortcode
		if ( preg_match_all( '/\[[a-zA-Z_][^\[\]]*\]/', $c, $tags ) ) {
			foreach ( $tags[0] as $tag ) {
				preg_match_all( '/(\w+)=\\\\?"([^"\\\\]*)\\\\?"/', $tag, $attrs, PREG_SET_ORDER );
				foreach ( $attrs as $a ) {
					$v = $a[2];
					if ( preg_match( '#^[A-Za-z0-9+/]{8,}={0,2}$#', $v ) && ( $d = base64_decode( $v, true ) ) !== false ) {
						$d = rawurldecode( $d );
						if ( strpos( ltrim( $d ), '{' ) !== 0 ) { $add_html( $d, $from ); self::scan_tdc( $d, $from, $add_html ); }
					} else {
						$add_html( $v, $from );
					}
				}
			}
		}
		// chữ giữa các shortcode
		$add_html( preg_replace( '/\[[^\[\]]*\]/', '<x>', $c ), $from );
	}

	private static function scan_php( $code, $from, $add, $add_html ) {
		$toks = token_get_all( $code );
		$n = count( $toks );
		$S = function ( $i ) use ( $toks ) { return is_array( $toks[ $i ] ) ? $toks[ $i ][1] : $toks[ $i ]; };
		$skip_ws = function ( $i, $d ) use ( $toks, $n ) {
			for ( $j = $i + $d; $j >= 0 && $j < $n; $j += $d ) {
				if ( is_array( $toks[ $j ] ) && in_array( $toks[ $j ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) { continue; }
				return $j;
			}
			return -1;
		};
		$unq = function ( $lit ) {
			$q = $lit[0];
			$s = substr( $lit, 1, -1 );
			return $q === "'" ? str_replace( array( "\\'", '\\\\' ), array( "'", '\\' ), $s ) : stripcslashes( $s );
		};
		$bad_call = array( 'preg_match', 'preg_replace', 'preg_split', 'preg_match_all', 'str_replace', 'strpos', 'stripos', 'strtr', 'define', 'in_array', 'array_key_exists', 'update_option', 'get_option', 'add_option' );
		$seen_chain = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$t = $toks[ $i ];
			if ( is_array( $t ) && $t[0] === T_INLINE_HTML ) { $add_html( $t[1], $from ); continue; }
			if ( is_array( $t ) && $t[0] === T_START_HEREDOC ) {
				$txt = ''; $k = $i + 1;
				while ( $k < $n && ! ( is_array( $toks[ $k ] ) && $toks[ $k ][0] === T_END_HEREDOC ) ) { $txt .= is_array( $toks[ $k ] ) && $toks[ $k ][0] === T_ENCAPSED_AND_WHITESPACE ? $toks[ $k ][1] : '%s'; $k++; }
				$add_html( $txt, $from ); $i = $k; continue;
			}
			if ( $t === '"' ) { // chuỗi có biến "Sàn $n là gì?" -> "Sàn %s là gì?"
				$txt = ''; $k = $i + 1;
				while ( $k < $n && $toks[ $k ] !== '"' ) {
					$tk = $toks[ $k ];
					if ( is_array( $tk ) && $tk[0] === T_ENCAPSED_AND_WHITESPACE ) { $txt .= stripcslashes( $tk[1] ); }
					elseif ( is_array( $tk ) && $tk[0] === T_VARIABLE || $tk === '}' ) { $txt .= ( substr( $txt, -2 ) === '%s' ? '' : '%s' ); }
					$k++;
				}
				$add_html( preg_replace( '/(%s)+/', '%s', $txt ), $from ); $i = $k; continue;
			}
			if ( ! is_array( $t ) || $t[0] !== T_CONSTANT_ENCAPSED_STRING || ! self::is_vi_src( $t[1] ) ) { continue; }
			$prev = $skip_ws( $i, -1 ); $next = $skip_ws( $i, 1 );
			$pv = $prev >= 0 ? $S( $prev ) : ''; $nx = $next >= 0 ? $S( $next ) : '';
			if ( $nx === '=>' || in_array( $pv, array( '===', '==', '!==', '!=' ), true ) || in_array( $nx, array( '===', '==', '!==', '!=' ), true ) ) { continue; }
			// hàm bao quanh
			$depth = 0; $call = '';
			for ( $j = $i - 1; $j >= 0; $j-- ) {
				$s = $S( $j );
				if ( $s === ')' ) { $depth++; } elseif ( $s === '(' ) { if ( $depth === 0 ) { $k = $skip_ws( $j, -1 ); $call = $k >= 0 ? strtolower( $S( $k ) ) : ''; break; } $depth--; } elseif ( in_array( $s, array( ';', '{', '}' ), true ) ) { break; }
			}
			if ( in_array( $call, $bad_call, true ) ) { continue; }
			$lit = $unq( $t[1] );
			$add_html( $lit, $from );
			// chuỗi nối: 'Giá ' . $x . ' USD' -> "Giá %s USD"
			if ( $pv === '.' || $nx === '.' ) {
				$a = $i;
				while ( true ) { // lùi về đầu chuỗi nối
					$p = $skip_ws( $a, -1 );
					if ( $p < 0 || $S( $p ) !== '.' ) { break; }
					$b = $skip_ws( $p, -1 ); $depth = 0;
					while ( $b > 0 ) { $s = $S( $b ); if ( $s === ')' || $s === ']' ) { $depth++; } elseif ( $s === '(' || $s === '[' ) { if ( $depth === 0 ) { break; } $depth--; } elseif ( $depth === 0 && in_array( $s, array( ',', ';', '=', '=>', '(', 'echo', 'return', '?', ':', '.=', '??' ), true ) ) { break; } $b--; }
					$a = $b + ( in_array( $S( $b ), array( ',', ';', '=', '=>', '(', 'echo', 'return', '?', ':', '.=', '??', '[' ), true ) ? 1 : 0 );
					$a = $skip_ws( $a - 1, 1 );
					if ( $a <= $p ) { break; }
				}
				if ( isset( $seen_chain[ $a ] ) ) { continue; }
				$seen_chain[ $a ] = true;
				$txt = ''; $depth = 0; $j = $a; $operand_lit = true; $buf_expr = false;
				for ( ; $j < $n; $j++ ) {
					$s = $S( $j );
					if ( is_array( $toks[ $j ] ) && in_array( $toks[ $j ][0], array( T_WHITESPACE, T_COMMENT ), true ) ) { continue; }
					if ( $s === '(' || $s === '[' ) { $depth++; }
					if ( $s === ')' || $s === ']' ) { if ( $depth === 0 ) { break; } $depth--; }
					if ( $depth === 0 && in_array( $s, array( ',', ';', '=>', '?', ':', '??' ), true ) ) { break; }
					if ( $depth === 0 && $s === '.' ) { if ( $buf_expr ) { $txt .= '%s'; $buf_expr = false; } continue; }
					if ( $depth === 0 && is_array( $toks[ $j ] ) && $toks[ $j ][0] === T_CONSTANT_ENCAPSED_STRING && ! $buf_expr ) { $txt .= $unq( $s ); continue; }
					$buf_expr = true;
				}
				if ( $buf_expr ) { $txt .= '%s'; }
				$txt = preg_replace( '/(%s)+/', '%s', $txt );
				if ( strpos( $txt, '<' ) === false ) { $add( $txt, $from ); }
				else { foreach ( preg_split( '/<[^>]*>/', $txt ) as $x ) { $add( $x, $from ); } }
			}
		}
	}
}
