<?php
/**
 * Định tuyến: /xx/… -> ngôn ngữ xx, tách tiền tố khỏi REQUEST_URI để WordPress phân tích như URL thường.
 */
defined( 'ABSPATH' ) || exit;

final class DB_ML_Routing {
	/** REQUEST_URI gốc (có tiền tố) */
	public static $original_uri = '';
	/** WordPress đang phân tích URL (WP::parse_request): DB_ML_Links::home_url() trả địa chỉ không có mã ngôn ngữ */
	public static $parsing = false;

	public static function boot() {
		if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || empty( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}
		$uri = (string) $_SERVER['REQUEST_URI'];
		self::$original_uri = $uri;
		// Mọi URL đều có mã ngôn ngữ (/en/…, /vi/…, /zh-tw/…). Mã dài trước để /zh-tw không bị nhận là /zh
		$codes = DB_ML::codes();
		usort( $codes, function ( $a, $b ) { return strlen( $b ) - strlen( $a ); } );
		if ( preg_match( '#^/(' . implode( '|', array_map( 'preg_quote', $codes ) ) . ')(/|\?|$)#', $uri, $m ) ) {
			DB_ML::$current = $m[1];
			$rest = substr( $uri, strlen( $m[1] ) + 1 );
			if ( $rest === '' || $rest[0] === '?' ) { $rest = '/' . $rest; }
			$_SERVER['REQUEST_URI'] = $rest;
			$to = self::canonical_path( (string) strtok( $rest, '?' ) );
			if ( $to !== null ) {
				$lang = $m[1]; $q = (string) substr( $rest, strlen( (string) strtok( $rest, '?' ) ) );
				add_action( 'init', function () use ( $lang, $to, $q ) { wp_safe_redirect( DB_ML_Links::raw_home_url() . '/' . $lang . $to . $q, 301 ); exit; }, 0 );
				return;
			}
		} else {
			DB_ML::$current = DB_ML::default_lang();
			$path = (string) strtok( $uri, '?' );
			// "/" (trang gốc): front.php chuyển 302 theo ngôn ngữ người đọc. Tệp, REST, đăng nhập, robots.txt… không có tiền tố.
			if ( $path !== '/' && ! self::unprefixed_ok( $path ) ) {
				$fix = self::canonical_path( $path );
				$to = '/' . DB_ML::default_lang() . ( $fix ?? $path ) . substr( $uri, strlen( $path ) ); // thiếu mã ngôn ngữ -> ngôn ngữ mặc định (/en/…)
				add_action( 'init', function () use ( $to ) { wp_safe_redirect( DB_ML_Links::raw_home_url() . $to, 301 ); exit; }, 0 );
				return;
			}
		}
		// Trang dữ liệu: đường dẫn gốc theo ngôn ngữ (/crypto/… <-> /tien-dien-tu/…)
		if ( true ) { // mọi ngôn ngữ, kể cả tiếng Việt: /vi/tien-dien-tu/… -> /vi/crypto/…
			$cur_uri = (string) $_SERVER['REQUEST_URI'];
			$path = (string) strtok( $cur_uri, '?' );
			$query = (string) substr( $cur_uri, strlen( $path ) );
			$fix = DB_ML_Data::wrong_base( $path, DB_ML::$current );
			if ( $fix !== null ) {
				$lang = DB_ML::$current;
				// Đường dẫn nội bộ tiếng Việt (/vi/tien-dien-tu/…) -> đường dẫn chuẩn tiếng Anh, tránh hai URL cho một trang
				add_action( 'init', function () use ( $fix, $query, $lang ) { wp_safe_redirect( DB_ML_Links::url_for( ( $fix === '/' ? '/' : user_trailingslashit( untrailingslashit( $fix ) ) ) . $query, $lang ), 301 ); exit; }, 0 );
			} else {
				$_SERVER['REQUEST_URI'] = DB_ML_Data::to_internal( $path, DB_ML::$current ) . $query;
			}
		}
		// /xx (không có / cuối) -> /xx/
		if ( preg_match( '#^/[a-z]{2}(?:-[a-z]{2})?$#', (string) strtok( $uri, '?' ) ) ) {
			add_action( 'init', function () use ( $uri ) { wp_safe_redirect( strtok( $uri, '?' ) . '/', 301 ); exit; }, 0 );
		}
		// WP::parse_request() cắt phần đường dẫn của home_url() ("vi") ở đầu REQUEST_URI, không cần dấu / theo sau. Mã ngôn ngữ đã
		// tách ở trên nên bị cắt lần hai: /vi/vitalik-… -> "talik-…" -> 404 (19/12: 18 bài). Trong lúc đó home_url() không mang mã.
		add_filter( 'do_parse_request', array( __CLASS__, 'parse_start' ), PHP_INT_MAX );
		add_filter( 'query_vars', array( __CLASS__, 'parse_end' ), PHP_INT_MIN ); // WordPress gọi ngay sau khi tách xong đường dẫn
		// Không để WordPress tự "sửa" URL đã tách tiền tố thành URL không tiền tố
		add_filter( 'redirect_canonical', array( __CLASS__, 'redirect_canonical' ), 10, 2 );
	}

	public static function parse_start( $do ) { self::$parsing = (bool) $do; return $do; }

	public static function parse_end( $vars ) { self::$parsing = false; return $vars; }

	/**
	 * Đường dẫn chuẩn (đã tách mã ngôn ngữ) nếu khác $path, không thì null: một trang chỉ một URL.
	 * - /sitemap.xml -> /sitemap_index.xml (Rank Math chỉ phục vụ sitemap_index.xml; nhiều công cụ tự thử /sitemap.xml)
	 * - dấu / cuối thừa (/crypto/bitcoin/ -> /crypto/bitcoin): permalink không có dấu / cuối, còn redirect_canonical()
	 *   bên dưới bỏ qua khác biệt dấu / để tránh vòng lặp ở trang chủ ngôn ngữ (/en/), nên phải chuyển ở đây.
	 */
	public static function canonical_path( $path ) {
		if ( $path === '/sitemap.xml' ) { return '/sitemap_index.xml'; }
		if ( strlen( $path ) < 2 || substr( $path, -1 ) !== '/' || preg_match( '#(^|/)wp-#', $path ) ) { return null; }
		if ( ! in_array( $_SERVER['REQUEST_METHOD'] ?? 'GET', array( 'GET', 'HEAD' ), true ) ) { return null; }
		if ( substr( (string) get_option( 'permalink_structure' ), -1 ) === '/' ) { return null; }
		$to = rtrim( $path, '/' );
		return $to === '' ? null : $to;
	}

	/** Đường dẫn không cần mã ngôn ngữ: tệp tĩnh, admin, REST, đăng nhập, cron, robots.txt, sitemap XSL */
	private static function unprefixed_ok( $path ) {
		$p = ltrim( $path, '/' );
		return (bool) preg_match( '#^(wp-admin|wp-json|wp-login|wp-content|wp-includes|wp-cron|xmlrpc|wp-signup|wp-activate|wp-trackback|robots\.txt|favicon\.ico|[a-z0-9_-]*\.xsl$)#i', $p )
			|| ( preg_match( '#\.[a-z0-9]{2,5}$#i', $p ) && ! preg_match( '#sitemap[a-z0-9_-]*\.xml$#i', $p ) );
	}

	public static function redirect_canonical( $redirect, $requested ) {
		// Ngôn ngữ mặc định cũng phải đổi đường dẫn gốc (sau ra mắt: en ở gốc, /crypto/ -> /crypto chứ không -> /tien-dien-tu)
		if ( ! $redirect || ( DB_ML::current() === DB_ML::default_lang() && DB_ML::current() === DB_ML::SOURCE ) ) { return $redirect; }
		$redirect = DB_ML_Links::add_prefix( $redirect, DB_ML::current() );
		// So với URL gốc (còn tiền tố): giống nhau thì không chuyển hướng (tránh vòng lặp /en/ -> /en/)
		$norm = function ( $u ) { $p = wp_parse_url( $u ); return untrailingslashit( ( $p['path'] ?? '/' ) ) . ( isset( $p['query'] ) ? '?' . $p['query'] : '' ); };
		return $norm( $redirect ) === $norm( self::$original_uri ) ? false : $redirect;
	}
}

// robots.txt, favicon.ico: WordPress chỉ tạo luật rewrite cho hai tệp này khi home_url() không có đường dẫn con, mà bộ lọc
// home_url của links.php luôn thêm mã ngôn ngữ (/en/) -> thiếu luật -> robots.txt trả 404. Thêm lại (chạy cả lúc flush qua WP-CLI).
add_filter( 'rewrite_rules_array', function ( $rules ) {
	return array( 'robots\.txt$' => 'index.php?robots=1', 'favicon\.ico$' => 'index.php?favicon=1' ) + (array) $rules;
} );
