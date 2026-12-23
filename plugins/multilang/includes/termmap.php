<?php
/**
 * Chuyên mục/thẻ theo ngôn ngữ trong truy vấn phụ (khối tagDiv, template, widget…).
 *
 * Trang, template tagDiv lưu ID chuyên mục của bản tiếng Việt (category_id="112"). Trên trang en/zh/…, bài nằm ở chuyên mục
 * bản dịch (vd. 187), nên truy vấn theo 112 ra rỗng. Ở đây mọi truy vấn phụ theo chuyên mục/thẻ được đổi sang term cùng
 * ngôn ngữ với trang đang xem — áp dụng cho mọi trang và template mà không cần sửa nội dung.
 *
 * Ajax của tagDiv (tải thêm, phân trang khối, lọc) chạy qua admin-ajax.php không có tiền tố ngôn ngữ: lấy ngôn ngữ từ
 * trang gọi (Referer) để lọc bài và đổi chuyên mục đúng ngôn ngữ.
 */
defined( 'ABSPATH' ) || exit;

final class DB_ML_TermMap {
	/** Ngôn ngữ của request ajax từ trang ngoài (null nếu không phải) */
	private static $ajax_lang = null;

	public static function init() {
		$tdc = self::tdc_lang();
		if ( $tdc ) {
			self::$ajax_lang = $tdc;
			DB_ML::$current = $tdc;
		} elseif ( wp_doing_ajax() ) {
			self::$ajax_lang = self::lang_from_referer();
			if ( ! self::$ajax_lang ) { return; }
			DB_ML::$current = self::$ajax_lang; // link (home_url), bộ lọc ngôn ngữ… trong kết quả ajax theo trang gọi
		} elseif ( is_admin() ) {
			return;
		}
		add_action( 'pre_get_posts', array( __CLASS__, 'map_query' ), 0 ); // trước bộ lọc ngôn ngữ của query.php (ưu tiên 1)
	}

	/**
	 * tagDiv Composer vẽ lại khối mỗi khi chỉnh (REST /wp-json/td-composer/do_job, không có mã ngôn ngữ): dùng ngôn ngữ của
	 * trang đang soạn (postId), không thì ngôn ngữ người đọc đang chọn (cookie). Không có bước này khối hiện bài tiếng Anh.
	 */
	private static function tdc_lang() {
		$uri = rawurldecode( (string) ( $_SERVER['REQUEST_URI'] ?? '' ) );
		if ( strpos( $uri, 'td-composer/do_job' ) === false || ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' ) { return null; }
		$pid = absint( $_POST['postId'] ?? 0 ); // phpcs:ignore
		if ( $pid ) {
			global $wpdb;
			$slug = (string) $wpdb->get_var( $wpdb->prepare(
				"SELECT t.slug FROM {$wpdb->term_relationships} r JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = r.term_taxonomy_id AND tt.taxonomy = %s
				 JOIN {$wpdb->terms} t ON t.term_id = tt.term_id WHERE r.object_id = %d LIMIT 1", DB_ML::TAX, $pid ) );
			if ( DB_ML::is_valid( $slug ) ) { return $slug; }
			if ( in_array( get_post_type( $pid ), DB_ML::post_types(), true ) ) { return DB_ML::SOURCE; } // bài chưa gắn ngôn ngữ = tiếng Việt
		}
		// Mẫu chung (coin, sàn…): ngôn ngữ của trang đang xem, lấy từ prev_url của trang soạn (Referer)
		parse_str( (string) wp_parse_url( (string) wp_get_raw_referer(), PHP_URL_QUERY ), $q );
		$prev = (string) wp_parse_url( (string) ( $q['prev_url'] ?? '' ), PHP_URL_PATH );
		if ( preg_match( '#^/([a-z]{2}(?:-[a-z]{2})?)(/|$)#', $prev, $m ) && DB_ML::is_valid( $m[1] ) ) { return $m[1]; }
		$c = (string) ( $_COOKIE['db_lang'] ?? '' );
		return DB_ML::is_valid( $c ) ? $c : null;
	}

	private static function lang_from_referer() {
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore
		if ( strpos( $action, 'td_ajax' ) !== 0 ) { return null; } // chỉ ajax hiển thị của tagDiv
		$ref = wp_get_referer();
		if ( ! $ref ) { return null; }
		$path = (string) wp_parse_url( $ref, PHP_URL_PATH );
		foreach ( DB_ML::codes() as $l ) {
			if ( $l !== DB_ML::default_lang() && preg_match( '#^/' . preg_quote( $l, '#' ) . '(/|$)#', $path ) ) { return $l; }
		}
		return DB_ML::default_lang();
	}

	private static function lang() { return self::$ajax_lang ?: DB_ML::current(); }

	public static function map_query( $q ) {
		$lang = self::lang();
		if ( self::$ajax_lang ) {
			// admin-ajax không được lọc ngôn ngữ ở query.php: chỉ định rõ
			if ( ! $q->get( 'db_lang' ) ) { $q->set( 'db_lang', $lang ); }
		} elseif ( $q->is_main_query() ) {
			return; // trang chuyên mục chính đã đúng ngôn ngữ theo URL
		}
		if ( $lang === DB_ML::SOURCE && ! self::$ajax_lang ) { return; }

		// cat: "112,113" hoặc "-5"
		$cat = $q->get( 'cat' );
		if ( $cat !== '' && $cat !== null && $cat !== 0 ) {
			$parts = array_map( 'trim', explode( ',', (string) $cat ) );
			$q->set( 'cat', implode( ',', array_map( function ( $c ) use ( $lang ) {
				$neg = strpos( $c, '-' ) === 0; $id = absint( $c );
				return $id ? ( $neg ? '-' : '' ) . self::map_id( $id, $lang ) : $c;
			}, $parts ) ) );
		}
		foreach ( array( 'category__in', 'category__not_in', 'category__and', 'tag__in', 'tag__not_in', 'tag__and' ) as $k ) {
			$v = $q->get( $k );
			if ( is_array( $v ) && $v ) { $q->set( $k, array_map( function ( $id ) use ( $lang ) { return self::map_id( (int) $id, $lang ); }, $v ) ); }
		}
		if ( $q->get( 'tag_id' ) ) { $q->set( 'tag_id', self::map_id( (int) $q->get( 'tag_id' ), $lang ) ); }
		foreach ( array( 'category_name' => 'category', 'tag' => 'post_tag' ) as $k => $tax ) {
			$v = (string) $q->get( $k );
			if ( $v === '' ) { continue; }
			$sep = strpos( $v, '+' ) !== false ? '+' : ',';
			$q->set( $k, implode( $sep, array_map( function ( $s ) use ( $tax, $lang ) { return self::map_slug( trim( $s ), $tax, $lang ); }, explode( $sep, $v ) ) ) );
		}
		$tq = $q->get( 'tax_query' );
		if ( is_array( $tq ) && $tq ) { $q->set( 'tax_query', self::map_tax_query( $tq, $lang ) ); }
	}

	private static function map_tax_query( array $tq, $lang ) {
		foreach ( $tq as $i => $c ) {
			if ( ! is_array( $c ) ) { continue; }
			if ( ! isset( $c['taxonomy'] ) ) { $tq[ $i ] = self::map_tax_query( $c, $lang ); continue; } // nhóm lồng
			if ( ! in_array( $c['taxonomy'], DB_ML::taxonomies(), true ) || empty( $c['terms'] ) ) { continue; }
			$field = $c['field'] ?? 'term_id';
			$terms = (array) $c['terms'];
			if ( $field === 'term_id' || $field === 'term_taxonomy_id' ) {
				$tq[ $i ]['terms'] = array_map( function ( $id ) use ( $lang, $field, $c ) {
					if ( $field === 'term_taxonomy_id' ) {
						$t = get_term_by( 'term_taxonomy_id', (int) $id, $c['taxonomy'] );
						if ( ! $t ) { return $id; }
						$m = get_term( self::map_id( $t->term_id, $lang ), $c['taxonomy'] );
						return ( $m && ! is_wp_error( $m ) ) ? $m->term_taxonomy_id : $id;
					}
					return self::map_id( (int) $id, $lang );
				}, $terms );
			} elseif ( $field === 'slug' ) {
				$tq[ $i ]['terms'] = array_map( function ( $s ) use ( $c, $lang ) { return self::map_slug( (string) $s, $c['taxonomy'], $lang ); }, $terms );
			}
		}
		return $tq;
	}

	/** ID term -> ID bản cùng ngôn ngữ (giữ nguyên nếu đã đúng hoặc chưa có bản dịch) */
	public static function map_id( $id, $lang ) {
		if ( ! $id ) { return $id; }
		static $cache = array();
		$k = $id . '|' . $lang;
		if ( ! isset( $cache[ $k ] ) ) {
			$cache[ $k ] = DB_ML::term_lang( $id ) === $lang ? $id : (int) ( DB_ML::term_translations( $id )[ $lang ] ?? $id );
		}
		return $cache[ $k ];
	}

	/** slug term (của bất kỳ ngôn ngữ nào) -> slug bản cùng ngôn ngữ */
	private static function map_slug( $slug, $tax, $lang ) {
		// "cha/con": WP_Query chỉ dùng slug cuối (chuyên mục con) -> đổi slug cuối
		if ( strpos( $slug, '/' ) !== false ) { $slug = (string) basename( trim( $slug, '/' ) ); }
		if ( $slug === '' ) { return $slug; }
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT t.term_id FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} tt ON tt.term_id=t.term_id AND tt.taxonomy=%s WHERE t.slug=%s", $tax, sanitize_title( $slug ) ) );
		foreach ( $ids as $id ) { if ( DB_ML::term_lang( (int) $id ) === $lang ) { return $slug; } }
		if ( ! $ids ) { return $slug; }
		$to = self::map_id( (int) $ids[0], $lang );
		$t = get_term( $to, $tax );
		return ( $t && ! is_wp_error( $t ) ) ? $t->slug : $slug;
	}
}

add_action( 'init', array( 'DB_ML_TermMap', 'init' ), 1 );
