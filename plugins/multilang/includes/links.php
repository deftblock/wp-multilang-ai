<?php
/**
 * Link theo ngôn ngữ: home_url mang tiền tố của ngôn ngữ đang xem; link bài/term mang tiền tố
 * của chính bài/term đó.
 */
defined( 'ABSPATH' ) || exit;

final class DB_ML_Links {
	private static $busy = false;

	public static function init() {
		if ( is_admin() && ! wp_doing_ajax() ) {
			// Trong admin chỉ đổi link bài/term (để nút "Xem bài" đúng ngôn ngữ), không đổi home_url
		} else {
			add_filter( 'home_url', array( __CLASS__, 'home_url' ), 10, 2 );
			// Link phân trang (get_pagenum_link) ghép REQUEST_URI nội bộ (/nhan-vat/page/2) vào sau home_url: đổi sang đường dẫn
			// của ngôn ngữ (/vi/people/page/2), khỏi một lần 301
			add_filter( 'get_pagenum_link', function ( $url ) { return self::add_prefix( $url, DB_ML::current() ); }, 20 );
		}
		foreach ( array( 'post_link', 'page_link', 'post_type_link' ) as $f ) {
			add_filter( $f, array( __CLASS__, 'post_link' ), 20, 2 );
		}
		add_filter( 'term_link', array( __CLASS__, 'term_link' ), 20, 3 );
	}

	/** Đường dẫn không mang tiền tố: file tĩnh, admin, REST, đăng nhập */
	private static function skip_path( $path ) {
		$path = ltrim( (string) $path, '/' );
		return $path !== '' && ( preg_match( '#^(wp-admin|wp-json|wp-login|wp-content|wp-includes|xmlrpc|wp-cron)#', $path ) // feed có tiền tố: /zh/feed/ chỉ có bài tiếng Trung
			|| ( preg_match( '#\.[a-z0-9]{2,5}($|\?)#i', $path ) && ! preg_match( '#^[a-z0-9_-]*sitemap[a-z0-9_-]*\.xml$#i', $path ) ) ); // sitemap theo ngôn ngữ
	}

	public static function home_url( $url, $path ) {
		if ( DB_ML_Routing::$parsing && (string) $path === '' ) { return $url; } // xem DB_ML_Routing::boot()
		if ( self::$busy || self::skip_path( $path ) ) { return $url; }
		if ( DB_ML::current() === DB_ML::default_lang() && DB_ML::current() === DB_ML::SOURCE ) { return $url; }
		return self::add_prefix( $url, DB_ML::current() );
	}

	/** Bỏ mọi tiền tố ngôn ngữ ở đầu path rồi gắn tiền tố của $lang */
	public static function add_prefix( $url, $lang ) {
		$home = self::raw_home();
		if ( strpos( $url, $home ) !== 0 ) { return $url; }
		$rest = substr( $url, strlen( $home ) );
		// Ngôn ngữ của URL vào (theo tiền tố; không tiền tố = đường dẫn nội bộ / ngôn ngữ mặc định)
		$from = preg_match( '#^/(' . implode( '|', DB_ML::codes() ) . ')(?=/|\?|$)#', $rest, $fm ) ? $fm[1] : DB_ML::default_lang();
		$rest = preg_replace( '#^/(' . implode( '|', DB_ML::codes() ) . ')(?=/|\?|$)#', '', $rest );
		// Đường dẫn gốc của trang dữ liệu theo ngôn ngữ (/tien-dien-tu/… <-> /crypto/…)
		if ( $rest !== '' && $rest[0] === '/' ) {
			$cut = strcspn( $rest, '?#' );
			$rest = DB_ML_Data::to_lang( DB_ML_Data::to_internal( substr( $rest, 0, $cut ), $from ), $lang ) . substr( $rest, $cut );
		}
		$p = DB_ML::prefix( $lang );
		if ( $p === '' ) { return $home . ( $rest === '' ? '/' : $rest ); }
		if ( $rest === '' || $rest[0] === '?' ) { $rest = '/' . $rest; }
		return $home . '/' . $p . $rest;
	}

	private static function raw_home() {
		self::$busy = true;
		$h = untrailingslashit( home_url() );
		self::$busy = false;
		return $h;
	}

	public static function post_link( $link, $post ) {
		$post = get_post( $post );
		if ( ! $post || ! in_array( $post->post_type, DB_ML::post_types(), true ) ) { return $link; }
		// Trang dùng chung (danh sách coin, sàn…): link theo ngôn ngữ đang xem
		if ( DB_ML_Data::is_shared_page( $post ) ) { return ( is_admin() && ! wp_doing_ajax() ) ? $link : self::add_prefix( $link, DB_ML::current() ); }
		// Trang danh sách dữ liệu bản Việt (plugin coins lấy bằng get_page_by_path('tien-dien-tu')): ngoài site trỏ bản cùng ngôn ngữ đang xem
		if ( DB_ML_Data::is_split_page( $post ) && DB_ML::post_lang( $post ) === DB_ML::SOURCE && DB_ML::current() !== DB_ML::SOURCE && ! ( is_admin() && ! wp_doing_ajax() ) ) {
			$t = DB_ML::post_translation( $post, DB_ML::current() );
			if ( $t && get_post_status( $t ) === 'publish' ) { return get_permalink( $t ); }
			return self::add_prefix( $link, DB_ML::current() ); // chưa dịch xong: URL ngôn ngữ này vẫn mở được (tạm hiện bản Việt)
		}
		return self::add_prefix( $link, DB_ML::post_lang( $post ) );
	}

	public static function term_link( $link, $term, $taxonomy ) {
		if ( ! in_array( $taxonomy, DB_ML::taxonomies(), true ) ) { return $link; }
		return self::add_prefix( $link, DB_ML::term_lang( $term->term_id ) );
	}

	/** Địa chỉ gốc của site (không mã ngôn ngữ), không qua bộ lọc home_url */
	public static function raw_home_url() { return self::raw_home(); }

	/** URL đầy đủ của một đường dẫn (nội bộ hoặc đã theo ngôn ngữ) cho $lang */
	public static function url_for( $path, $lang ) {
		return self::add_prefix( self::raw_home() . '/' . ltrim( (string) $path, '/' ), $lang );
	}

	/** URL trang chủ của một ngôn ngữ */
	public static function home_of( $lang ) {
		return self::add_prefix( self::raw_home() . '/', $lang );
	}
}
