<?php
/**
 * Giai đoạn 5: SEO và ra mắt.
 *
 *  - Sitemap theo ngôn ngữ: /sitemap_index.xml (ngôn ngữ mặc định), /vi/sitemap_index.xml, /zh/…  Mỗi sitemap chỉ có bài của
 *    ngôn ngữ đó; bài dữ liệu (coin, sàn…) và trang dùng chung có mặt ở mọi ngôn ngữ với URL của ngôn ngữ đó.
 *  - robots.txt liệt kê sitemap của mọi ngôn ngữ.
 *  - Link nội bộ trong nội dung bài trỏ sang bản cùng ngôn ngữ (bản dịch giữ nguyên link của bài tiếng Việt).
 *  - Sau khi ra mắt (mặc định = en): URL tiếng Việt cũ ở gốc -> 301 sang /vi/….
 */
defined( 'ABSPATH' ) || exit;

final class DB_ML_SEO {
	public static function init() {
		add_filter( 'rank_math/sitemap/post_count/where', array( __CLASS__, 'sitemap_where' ), 10, 2 );
		add_filter( 'rank_math/sitemap/get_posts/where', array( __CLASS__, 'sitemap_where' ), 10, 2 );
		add_filter( 'robots_txt', array( __CLASS__, 'robots_txt' ), 99999 );
		// Slug cũ (trùng giữa các ngôn ngữ): chuyển về bản cùng ngôn ngữ với URL đang mở
		add_filter( 'old_slug_redirect_post_id', array( __CLASS__, 'old_slug_post' ) );
		// WordPress không lưu slug cũ cho trang (loại bài phân cấp) -> tự lưu để chuyển hướng 301
		add_action( 'post_updated', function ( $id, $after, $before ) {
			if ( ! is_post_type_hierarchical( $after->post_type ) || $before->post_status !== 'publish' || $before->post_name === '' || $before->post_name === $after->post_name ) { return; }
			if ( ! in_array( $before->post_name, get_post_meta( $id, '_wp_old_slug' ), true ) ) { add_post_meta( $id, '_wp_old_slug', $before->post_name ); }
		}, 10, 3 );
		// Slug chuyên mục/thẻ đổi: lưu slug cũ (termmeta _db_old_slug) để old_url_redirect chuyển 301 về URL mới
		add_filter( 'wp_update_term_data', array( __CLASS__, 'remember_term_slug' ), 10, 3 );
		// News sitemap (Rank Math Pro) lấy bài bằng truy vấn riêng: bỏ bài khác ngôn ngữ, khai báo đúng ngôn ngữ
		add_filter( 'rank_math/sitemap/entry', array( __CLASS__, 'sitemap_entry' ), 10, 3 );
		// Sitemap gốc (/sitemap_index.xml) liệt kê luôn sitemap con của mọi ngôn ngữ: khai báo một địa chỉ là đủ
		add_filter( 'rank_math/sitemap/index', array( __CLASS__, 'index_all_langs' ), 20 );
		add_filter( 'rank_math/sitemap/news/language', array( __CLASS__, 'news_language' ), 10, 2 );
		if ( ! is_admin() ) {
			add_filter( 'the_content', array( __CLASS__, 'content_links' ), 100 ); // sau auto-links (99)
			add_action( 'template_redirect', array( __CLASS__, 'old_url_redirect' ), 1 );
			add_action( 'template_redirect', array( __CLASS__, 'start_page_links' ), 2 );
		}
	}

	/* ---------- Sitemap ---------- */

	public static function sitemap_where( $where, $post_types ) {
		$types = array_values( array_intersect( (array) $post_types, DB_ML::post_types() ) );
		if ( ! $types ) { return $where; }
		$tt = DB_ML::lang_tt_id( DB_ML::current() );
		if ( ! $tt ) { return $where; }
		global $wpdb;
		$in = "'" . implode( "','", array_map( 'esc_sql', $types ) ) . "'";
		$shared = self::shared_page_ids();
		$or_shared = $shared ? ' OR p.ID IN (' . implode( ',', $shared ) . ')' : '';
		return $where . " AND ( p.post_type NOT IN ($in) OR p.ID IN (SELECT object_id FROM {$wpdb->term_relationships} WHERE term_taxonomy_id = $tt)$or_shared )";
	}

	public static function remember_term_slug( $data, $term_id, $taxonomy ) {
		if ( ! in_array( $taxonomy, DB_ML::taxonomies(), true ) || empty( $data['slug'] ) ) { return $data; }
		$old = get_term_field( 'slug', (int) $term_id, $taxonomy, 'raw' );
		if ( is_wp_error( $old ) || (string) $old === '' || (string) $old === $data['slug'] ) { return $data; }
		delete_term_meta( (int) $term_id, '_db_old_slug', $data['slug'] ); // đổi lại về slug cũ: bỏ chuyển hướng ngược
		if ( ! in_array( (string) $old, get_term_meta( (int) $term_id, '_db_old_slug' ), true ) ) { add_term_meta( (int) $term_id, '_db_old_slug', (string) $old ); }
		return $data;
	}

	/**
	 * Khi dựng sitemap gốc (ngôn ngữ mặc định): dựng danh mục sitemap của từng ngôn ngữ khác bằng chính bộ dựng của Rank Math
	 * (chỉ loại nội dung đã có bài ở ngôn ngữ đó) rồi nối các <sitemap> vào. Chuẩn sitemap không cho danh mục trỏ tới danh mục khác.
	 */
	public static function index_all_langs( $xml ) {
		static $busy = false;
		if ( $busy || ! class_exists( '\RankMath\Sitemap\Generator' ) || DB_ML::current() !== DB_ML::default_lang() ) { return $xml; }
		$busy = true;
		$cur = DB_ML::$current;
		$add = '';
		foreach ( DB_ML::open_codes() as $l ) { // ngôn ngữ chưa mở không vào sitemap
			if ( $l === $cur ) { continue; }
			DB_ML::$current = $l;
			$idx = ( new \RankMath\Sitemap\Generator() )->build_sitemap( '1', 1 ); // build_sitemap đặt max_entries trước (gọi thẳng build_root_map: chia cho 0)
			if ( preg_match_all( '#<sitemap>.*?</sitemap>#s', (string) $idx, $m ) ) { $add .= implode( "\n", $m[0] ) . "\n"; }
		}
		DB_ML::$current = $cur;
		$busy = false;
		return $xml . $add;
	}

	public static function sitemap_entry( $url, $type, $obj ) {
		if ( $type !== 'post' || ! is_object( $obj ) || empty( $obj->ID ) ) { return $url; }
		$obj = get_post( (int) $obj->ID ); // news sitemap truyền đối tượng thô từ SQL
		if ( ! $obj || ! in_array( $obj->post_type, DB_ML::post_types(), true ) ) { return $url; }
		if ( DB_ML_Data::is_shared_page( $obj ) ) { return $url; }
		return DB_ML::post_lang( $obj ) === DB_ML::current() ? $url : false;
	}

	public static function news_language( $lang, $post = null ) {
		$l = ( is_object( $post ) && ! empty( $post->ID ) ) ? DB_ML::post_lang( (int) $post->ID ) : DB_ML::current();
		return array( 'zh' => 'zh-cn', 'zh-tw' => 'zh-tw', 'ko' => 'ko', 'ja' => 'ja', 'en' => 'en', 'vi' => 'vi', 'es' => 'es', 'pt' => 'pt', 'ru' => 'ru', 'tr' => 'tr', 'de' => 'de', 'fr' => 'fr' )[ $l ?: DB_ML::current() ] ?? $lang;
	}

	public static function old_slug_post( $id ) {
		if ( ! $id || ! in_array( get_post_type( $id ), DB_ML::post_types(), true ) ) { return $id; }
		$t = DB_ML::post_translation( (int) $id, DB_ML::current() );
		return ( $t && get_post_status( $t ) === 'publish' ) ? (int) $t : $id;
	}

	/** ID các trang dùng chung (bản tiếng Việt, hiển thị ở mọi ngôn ngữ) */
	public static function shared_page_ids() {
		static $ids = null;
		if ( $ids === null ) {
			global $wpdb;
			$ids = array();
			foreach ( $wpdb->get_results( "SELECT ID FROM {$wpdb->posts} WHERE post_type='page' AND post_status='publish'" ) as $r ) {
				if ( DB_ML_Data::is_shared_page( (int) $r->ID ) ) { $ids[] = (int) $r->ID; }
			}
		}
		return $ids;
	}

	/** Sitemap index của từng ngôn ngữ */
	public static function sitemap_urls() {
		$out = array();
		foreach ( DB_ML::open_codes() as $l ) { $out[ $l ] = DB_ML_Links::url_for( '/sitemap_index.xml', $l ); }
		return $out;
	}

	public static function robots_txt( $txt ) {
		$lines = '';
		foreach ( self::sitemap_urls() as $u ) {
			if ( strpos( $txt, 'Sitemap: ' . $u ) === false ) { $lines .= 'Sitemap: ' . $u . "\n"; }
		}
		return rtrim( $txt ) . "\n" . $lines;
	}

	/* ---------- Link trong nội dung ---------- */

	public static function content_links( $html ) {
		if ( ! is_string( $html ) || strpos( $html, 'href=' ) === false ) { return $html; }
		$home = preg_quote( untrailingslashit( set_url_scheme( get_option( 'home' ), 'https' ) ), '#' );
		$home = str_replace( 'https', 'https?', $home );
		$lang = DB_ML::current();
		// Link tuyệt đối (https://example.com/…) hoặc tương đối từ gốc (/…, không phải //…)
		return preg_replace_callback( '#href=(["\'])(' . $home . '|(?=/(?!/)))(/[^"\'\#?]*)([^"\']*)\1#i', function ( $m ) use ( $lang ) {
			$to = DB_ML_SEO::localize_url( $m[3], $lang );
			return $to ? 'href=' . $m[1] . $to . $m[4] . $m[1] : $m[0];
		}, $html );
	}

	/* ---------- Link toàn trang (menu, footer, khối template, widget…) ---------- */

	public static function start_page_links() {
		if ( is_feed() || is_robots() || is_trackback() || wp_doing_ajax() ) { return; }
		ob_start( array( __CLASS__, 'page_links' ) );
	}

	/** Ngôn ngữ của một đường dẫn theo tiền tố (không tiền tố = ngôn ngữ mặc định) */
	public static function lang_of_path( $path ) {
		return preg_match( '#^/(' . implode( '|', DB_ML::codes() ) . ')(?=/|$)#', $path, $m ) ? $m[1] : DB_ML::default_lang();
	}

	/**
	 * Mọi <a> nội bộ trong <body> trỏ sang ngôn ngữ khác -> bản cùng ngôn ngữ với trang đang xem (nếu có).
	 * Giữ nguyên link có hreflang (bộ chọn ngôn ngữ) và link chưa có bản dịch.
	 */
	public static function page_links( $html ) {
		if ( ! is_string( $html ) || ( $b = stripos( $html, '<body' ) ) === false ) { return $html; }
		$lang = DB_ML::current();
		$home = str_replace( 'https', 'https?', preg_quote( untrailingslashit( set_url_scheme( get_option( 'home' ), 'https' ) ), '#' ) );
		$body = preg_replace_callback( '#<a\b[^>]*>#i', function ( $m ) use ( $lang, $home ) {
			$tag = $m[0];
			if ( stripos( $tag, 'hreflang=' ) !== false || ! preg_match( '#\shref=(["\'])(' . $home . '|(?=/(?!/)))(/[^"\'\#?]*)([^"\']*)\1#i', $tag, $h ) ) { return $tag; }
			$path = $h[3];
			if ( preg_match( '#^/(wp-|xmlrpc|feed|comments/feed|author/)#', $path ) ) { return $tag; }
			// Không dựa vào tiền tố: link không tiền tố có thể là đường dẫn tiếng Việt cũ (/tin-tuc/…) -> tra nội dung thật
			$to = DB_ML_SEO::localize_url( $path, $lang );
			if ( ! $to ) { return $tag; }
			if ( untrailingslashit( (string) wp_parse_url( $to, PHP_URL_PATH ) ) === untrailingslashit( $path ) && $h[2] !== '' ) { return $tag; }
			return str_replace( $h[0], ' href=' . $h[1] . $to . $h[4] . $h[1], $tag );
		}, substr( $html, $b ) );
		if ( $body === null ) { return $html; }
		// Phân trang của trang dữ liệu (danh sách tự nối "trang/N" vào đường dẫn): /加密货币/trang/2 -> /加密货币/page/2
		$bases = array_map( function ( $x ) { return preg_quote( preg_match( '/[^\x00-\x7F]/', $x ) ? rawurlencode( $x ) : $x, '#' ); }, DB_ML_Data::bases_for( $lang ) );
		if ( $lang !== DB_ML::SOURCE ) { $body = preg_replace( '#(/(?:' . implode( '|', $bases ) . '))/trang/(\d+)#i', '$1/page/$2', $body ); }
		return substr( $html, 0, $b ) . $body;
	}

	/** Đường dẫn nội bộ (có hoặc không tiền tố) -> URL đầy đủ của trang tương ứng trong $lang, hoặc null nếu giữ nguyên */
	public static function localize_url( $path, $lang ) {
		$key = 'lu2_' . md5( $path . '|' . $lang . '|' . DB_ML::default_lang() );
		$hit = wp_cache_get( $key, 'db_ml' );
		if ( $hit !== false ) { return $hit === '' ? null : $hit; }
		$out = self::resolve( $path, $lang );
		wp_cache_set( $key, (string) $out, 'db_ml', HOUR_IN_SECONDS );
		return $out;
	}

	/** term_id chuyên mục (mọi ngôn ngữ) có chuỗi slug cha → con đúng bằng $segs, hoặc 0 */
	private static function category_by_path( array $segs ) {
		global $wpdb;
		$last = sanitize_title( end( $segs ) );
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT t.term_id FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} tt ON tt.term_id=t.term_id AND tt.taxonomy='category' WHERE t.slug=%s", $last ) );
		foreach ( $ids as $id ) {
			$chain = array(); $cur = get_term( (int) $id, 'category' );
			while ( $cur && ! is_wp_error( $cur ) && count( $chain ) < 10 ) { array_unshift( $chain, rawurldecode( $cur->slug ) ); $cur = $cur->parent ? get_term( (int) $cur->parent, 'category' ) : null; }
			if ( array_map( 'sanitize_title', $chain ) === array_map( 'sanitize_title', $segs ) ) { return (int) $id; }
		}
		return 0;
	}

	private static function resolve( $path, $lang ) {
		if ( preg_match( '#^/(wp-content|wp-includes|wp-admin|wp-json)/#', $path ) || preg_match( '#\.[a-z0-9]{2,5}$#i', $path ) ) { return null; }
		$from = preg_match( '#^/(' . implode( '|', DB_ML::codes() ) . ')(?=/|$)#', $path, $fm ) ? $fm[1] : DB_ML::default_lang();
		$p = preg_replace( '#^/(' . implode( '|', DB_ML::codes() ) . ')(?=/|$)#', '', $path );
		if ( $p === '' || $p === '/' ) { return DB_ML_Links::home_of( $lang ); }
		$internal = DB_ML_Data::to_internal( $p, $from );
		$first = strtok( trim( $internal, '/' ), '/' );
		// Hồ sơ nhân vật/tổ chức/quỹ có bản dịch riêng: chỉ trang lưu trữ (/nhan-vat/) dùng chung, hồ sơ thì tra slug bên dưới
		$profile = in_array( $first, array( 'nhan-vat', 'to-chuc', 'quy-dau-tu', 'kien-thuc' ), true ) && substr_count( trim( $internal, '/' ), '/' ) >= 1;
		// Trang dữ liệu / trang dùng chung: cùng trang, đường dẫn theo ngôn ngữ
		if ( ! $profile && ( isset( DB_ML_Data::BASES[ $first ] ) || in_array( $first, DB_ML_Data::SHARED_PAGES, true ) ) ) {
			return DB_ML_Links::url_for( untrailingslashit( $internal ), $lang ); // permalink không có dấu / cuối
		}
		$slug = sanitize_title( basename( untrailingslashit( $internal ) ) );
		if ( $slug === '' ) { return null; }
		global $wpdb;
		// Đường dẫn nhiều cấp khớp đủ cây chuyên mục (/tin-tuc/san-giao-dich, /category/tin-tuc/…): là chuyên mục, không phải
		// trang/bài trùng slug cuối (vd. trang danh sách sàn "san-giao-dich")
		$segs = array_values( array_filter( explode( '/', trim( rawurldecode( $internal ), '/' ) ), 'strlen' ) );
		$had_base = $segs && $segs[0] === 'category';
		if ( $had_base ) { array_shift( $segs ); }
		if ( count( $segs ) >= 2 || ( $had_base && $segs ) ) {
			$tid = self::category_by_path( $segs );
			if ( $tid ) {
				$tr = DB_ML::term_translations( $tid );
				$t = get_term( $tr[ $lang ] ?? ( $lang !== DB_ML::SOURCE && isset( $tr['en'] ) ? $tr['en'] : $tid ) );
				if ( $t && ! is_wp_error( $t ) ) { $l = get_term_link( $t ); return is_wp_error( $l ) ? null : $l; }
			}
		}
		// Bài/trang/hồ sơ theo slug (mọi ngôn ngữ) -> bản dịch trong $lang
		$in = "'" . implode( "','", array_map( 'esc_sql', DB_ML::post_types() ) ) . "'";
		$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_name=%s AND post_type IN ($in) AND post_status='publish' ORDER BY (post_type='post') DESC, ID LIMIT 1", $slug ) );
		if ( $id ) {
			$t = DB_ML::post_translation( $id, $lang );
			// Chưa có bản của ngôn ngữ này: trang zh/ko/ja dùng bản tiếng Anh (nếu có) thay vì tiếng Việt
			if ( ( ! $t || get_post_status( $t ) !== 'publish' ) && $lang !== DB_ML::SOURCE ) { $t = DB_ML::post_translation( $id, 'en' ); }
			$target = ( $t && get_post_status( $t ) === 'publish' ) ? $t : $id;
			return get_permalink( $target );
		}
		// Chuyên mục/thẻ theo slug
		$tid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT t.term_id FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} tt ON tt.term_id=t.term_id WHERE t.slug=%s AND tt.taxonomy IN ('category','post_tag') ORDER BY tt.taxonomy='category' DESC, t.term_id LIMIT 1", $slug ) );
		if ( $tid ) {
			$tr = DB_ML::term_translations( $tid );
			$t = get_term( $tr[ $lang ] ?? ( $lang !== DB_ML::SOURCE && isset( $tr['en'] ) ? $tr['en'] : $tid ) );
			if ( $t && ! is_wp_error( $t ) ) { $l = get_term_link( $t ); return is_wp_error( $l ) ? null : $l; }
		}
		return null;
	}

	/* ---------- URL tiếng Việt cũ sau khi ra mắt ---------- */

	/** Mặc định không còn là tiếng Việt: URL không tiền tố mà 404 nhưng có nội dung tiếng Việt -> 301 sang /vi/… */
	public static function old_url_redirect() {
		// Chuyên mục/thẻ của ngôn ngữ khác mở bằng URL ngôn ngữ này (vd. /tin-tuc/bitcoin khi en ở gốc) -> URL đúng của term
		if ( is_category() || is_tag() || is_tax( DB_ML::taxonomies() ) ) {
			$t = get_queried_object();
			if ( $t instanceof WP_Term && in_array( $t->taxonomy, DB_ML::taxonomies(), true ) ) {
				$l = get_term_link( $t );
				$req = (string) strtok( DB_ML_Routing::$original_uri ?: (string) $_SERVER['REQUEST_URI'], '?' );
				$page = preg_match( '#(/page/\d+)/?$#', $req, $pm ) ? $pm[1] : '';
				$req = preg_replace( '#/page/\d+/?$#', '', $req );
				$want = (string) wp_parse_url( is_wp_error( $l ) ? '' : $l, PHP_URL_PATH );
				// Slug cuối trùng giữa các ngôn ngữ/chuyên mục cha khác -> WordPress vẫn mở; đưa về URL chuẩn
				if ( $want !== '' && untrailingslashit( rawurldecode( $req ) ) !== untrailingslashit( rawurldecode( $want ) ) ) {
					// URL đúng là đường dẫn của một bản dịch khác (vd. đường dẫn tiếng Việt cũ ở gốc) -> sang bản đó
					foreach ( DB_ML::term_translations( $t->term_id ) as $tl => $tid ) {
						$tl_link = get_term_link( (int) $tid, $t->taxonomy );
						if ( is_wp_error( $tl_link ) ) { continue; }
						$tl_path = preg_replace( '#^/(' . implode( '|', DB_ML::codes() ) . ')(?=/|$)#', '', (string) wp_parse_url( $tl_link, PHP_URL_PATH ) );
						if ( untrailingslashit( rawurldecode( preg_replace( '#^/(' . implode( '|', DB_ML::codes() ) . ')(?=/|$)#', '', $req ) ) ) === untrailingslashit( rawurldecode( $tl_path ) ) ) { $l = $tl_link; break; }
					}
					$q = (string) wp_parse_url( (string) $_SERVER['REQUEST_URI'], PHP_URL_QUERY );
					$dest = untrailingslashit( $l ) . $page;
					// Đích trùng URL đang mở (vd. /news/page/2 vượt quá số trang) -> không chuyển hướng (tránh vòng lặp)
					$orig_path = (string) strtok( DB_ML_Routing::$original_uri ?: (string) $_SERVER['REQUEST_URI'], '?' );
					if ( untrailingslashit( rawurldecode( (string) wp_parse_url( $dest, PHP_URL_PATH ) ) ) === untrailingslashit( rawurldecode( $orig_path ) ) ) { return; }
					wp_safe_redirect( $dest . ( $q !== '' ? '?' . $q : '' ), 301 );
					exit;
				}
			}
		}
		// Slug cũ của trang/hồ sơ (WordPress chỉ tự chuyển hướng slug cũ cho bài viết) -> bản cùng ngôn ngữ
		if ( is_404() ) {
			$here = untrailingslashit( rawurldecode( (string) strtok( DB_ML_Routing::$original_uri ?: (string) $_SERVER['REQUEST_URI'], '?' ) ) );
			$same = function ( $u ) use ( $here ) { return untrailingslashit( rawurldecode( (string) wp_parse_url( $u, PHP_URL_PATH ) ) ) === $here; }; // tránh chuyển về chính URL đang mở
			global $wpdb;
			$old = sanitize_title( rawurldecode( basename( preg_replace( '#/page/\d+/?$#', '', untrailingslashit( (string) strtok( (string) $_SERVER['REQUEST_URI'], '?' ) ) ) ) ) );
			$ids = $old === '' ? array() : $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key='_wp_old_slug' AND meta_value=%s", $old ) );
			foreach ( $ids as $pid ) {
				$t = DB_ML::post_translation( (int) $pid, DB_ML::current() );
				if ( $t && get_post_status( $t ) === 'publish' && ! $same( get_permalink( $t ) ) ) { wp_safe_redirect( get_permalink( $t ), 301 ); exit; }
			}
			// Slug cũ của chuyên mục/thẻ (termmeta _db_old_slug)
			$tids = $old === '' ? array() : $wpdb->get_col( $wpdb->prepare( "SELECT term_id FROM {$wpdb->termmeta} WHERE meta_key='_db_old_slug' AND meta_value=%s", $old ) );
			foreach ( $tids as $tid ) {
				$tr = DB_ML::term_translations( (int) $tid )[ DB_ML::current() ] ?? 0;
				$term = $tr ? get_term( (int) $tr ) : null;
				if ( $term && ! is_wp_error( $term ) ) {
					$l = get_term_link( $term );
					$page = preg_match( '#/page/(\d+)/?$#', (string) $_SERVER['REQUEST_URI'], $pm ) ? '/page/' . $pm[1] : '';
					if ( ! is_wp_error( $l ) && ! $same( untrailingslashit( $l ) . $page ) ) { wp_safe_redirect( untrailingslashit( $l ) . $page, 301 ); exit; }
				}
			}
		}
		if ( ! is_404() || DB_ML::default_lang() === DB_ML::SOURCE || DB_ML::current() !== DB_ML::default_lang() ) { return; }
		// URL người đọc gõ (trước khi đổi sang đường dẫn nội bộ tiếng Việt): /people/page/2 không phải URL tiếng Việt cũ /nhan-vat/…
		$orig = (string) strtok( (string) ( DB_ML_Routing::$original_uri ?: $_SERVER['REQUEST_URI'] ), '?' );
		$path = $orig;
		$page = preg_match( '#/(?:page|trang)/(\d+)/?$#', $path, $pm ) ? (int) $pm[1] : 0;
		$path = preg_replace( '#/(?:page|trang)/\d+/?$#', '', $path );
		// Đường dẫn hợp lệ của chính ngôn ngữ đang xem (vd. /people/page/2 vượt số trang): 404 thật, không phải URL tiếng Việt cũ
		$own = self::resolve( $path, DB_ML::current() );
		if ( $own && untrailingslashit( rawurldecode( (string) wp_parse_url( $own, PHP_URL_PATH ) ) ) === untrailingslashit( rawurldecode( $path ) ) ) { return; }
		$to = self::resolve( $path, DB_ML::SOURCE );
		if ( ! $to ) { return; }
		// Chỉ chuyển sang bản tiếng Việt (bước này dành cho URL tiếng Việt cũ ở gốc), không chuyển về chính URL đang mở
		$to_path = (string) wp_parse_url( $to, PHP_URL_PATH );
		if ( ! preg_match( '#^/' . DB_ML::SOURCE . '(/|$)#', $to_path ) || untrailingslashit( rawurldecode( $to_path ) ) === untrailingslashit( rawurldecode( $orig ) ) ) { return; }
		if ( $page > 1 ) { $to = untrailingslashit( $to ) . ( strpos( $to, '/tien-dien-tu' ) || strpos( $to, '/san-giao-dich' ) || strpos( $to, '/tai-san-token-hoa' ) ? '/trang/' : '/page/' ) . $page; }
		$q = (string) wp_parse_url( (string) $_SERVER['REQUEST_URI'], PHP_URL_QUERY );
		wp_safe_redirect( $to . ( $q !== '' ? '?' . $q : '' ), 301 );
		exit;
	}

	/* ---------- Ra mắt ---------- */

	/** Đổi ngôn ngữ mặc định (en = ra mắt, vi = như trước), xoá cache sitemap / rewrite / trang */
	public static function set_default( $lang ) {
		$s = DB_ML::settings();
		$s['default'] = $lang;
		update_option( DB_ML::OPT, $s );
		self::clear_caches();
	}

	public static function clear_caches() {
		flush_rewrite_rules( false );
		if ( class_exists( '\RankMath\Sitemap\Cache' ) ) { \RankMath\Sitemap\Cache::invalidate_storage(); }
		wp_cache_flush();
		do_action( 'rt_nginx_helper_purge_all' );
	}
}

// Ảnh theo ngôn ngữ (nạp ở đây để không phải sửa multilang.php)
require_once __DIR__ . '/media.php';
// Schema: bài dịch là bản dịch của bài gốc tiếng Việt (không hiện chữ nào trên trang)
require_once __DIR__ . '/disclosure.php';
