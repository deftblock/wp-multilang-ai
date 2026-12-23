<?php
/**
 * Truy vấn ngoài site chỉ lấy nội dung của ngôn ngữ hiện tại.
 * Loại bài không thuộc DB_ML::post_types() (coin, sàn…) không bị lọc.
 */
defined( 'ABSPATH' ) || exit;

final class DB_ML_Query {
	public static function init() {
		add_action( 'pre_get_posts', array( __CLASS__, 'pre_get_posts' ), 1 );
		add_filter( 'posts_where', array( __CLASS__, 'posts_where' ), 10, 2 );
		add_filter( 'terms_clauses', array( __CLASS__, 'terms_clauses' ), 10, 3 );
		add_filter( 'option_page_on_front', array( __CLASS__, 'front_page' ) );
		add_filter( 'option_page_for_posts', array( __CLASS__, 'front_page' ) );
		add_filter( 'wp_unique_post_slug', array( __CLASS__, 'unique_slug' ), 10, 6 );
	}

	/** Ngôn ngữ cần lọc cho truy vấn này, hoặc null nếu không lọc */
	private static function lang_for( $q ) {
		$explicit = $q->get( 'db_lang' );
		if ( $explicit === 'all' ) { return null; }
		if ( DB_ML::is_valid( $explicit ) ) { return $explicit; }
		if ( is_admin() ) {
			// Trang danh sách bài trong admin: theo ngôn ngữ làm việc chọn trên thanh admin (mặc định: tiếng gốc của loại bài)
			if ( $q->is_main_query() && isset( $GLOBALS['pagenow'] ) && $GLOBALS['pagenow'] === 'edit.php' ) {
				$l = isset( $_GET['db_lang'] ) ? sanitize_key( $_GET['db_lang'] ) : DB_ML_Admin_Lang::get( (string) ( is_array( $q->get( 'post_type' ) ) ? 'post' : ( $q->get( 'post_type' ) ?: 'post' ) ) ); // phpcs:ignore
				return $l === 'all' ? null : ( DB_ML::is_valid( $l ) ? $l : DB_ML::SOURCE );
			}
			return null;
		}
		if ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return null;
		}
		// Lấy theo ID cụ thể: không lọc
		if ( $q->get( 'p' ) || $q->get( 'page_id' ) || $q->get( 'post__in' ) || $q->get( 'attachment_id' ) ) { return null; }
		return DB_ML::current();
	}

	public static function pre_get_posts( $q ) {
		$lang = self::lang_for( $q );
		$q->set( 'db_ml_filter', $lang ?: '' );
		// Trang theo đường dẫn: get_page_by_path() không biết ngôn ngữ -> tự tìm trong đúng ngôn ngữ
		if ( $lang && $q->get( 'pagename' ) && ! $q->get( 'page_id' ) ) {
			$id = self::page_by_path( $q->get( 'pagename' ), $lang );
			// Trang dùng chung: chỉ có bản tiếng Việt, hiển thị cho mọi ngôn ngữ.
			// Trang danh sách dữ liệu có bản dịch riêng nhưng ngôn ngữ này chưa dịch xong: tạm hiện bản Việt (lớp dịch giao diện lo chữ)
			if ( ! $id && $lang !== DB_ML::SOURCE && ( DB_ML_Data::is_shared_path( $q->get( 'pagename' ) ) || DB_ML_Data::is_split_path( $q->get( 'pagename' ) ) ) ) {
				$id = self::page_by_path( $q->get( 'pagename' ), DB_ML::SOURCE );
			}
			if ( $id ) {
				$q->set( 'page_id', $id );
				$q->set( 'pagename', '' );
				$q->set( 'db_ml_filter', '' );
				// parse_query() đã nhớ trang theo slug (có thể là bản ngôn ngữ khác trùng slug, vd. /fr/contact -> Contact tiếng Anh):
				// đổi sang đúng trang, để get_queried_object() (nút "Edit Page", lớp body page-id-…, hreflang) khớp trang đang xem
				if ( $q->is_main_query() ) { $q->queried_object = get_post( $id ); $q->queried_object_id = (int) $id; }
			}
		}
	}

	public static function posts_where( $where, $q ) {
		$lang = $q->get( 'db_ml_filter' );
		if ( ! $lang ) { return $where; }
		$types = (array) ( $q->get( 'post_type' ) ?: ( $q->is_page ? 'page' : 'post' ) );
		if ( in_array( 'any', $types, true ) ) { $types = DB_ML::post_types(); }
		$ml = array_values( array_intersect( $types, DB_ML::post_types() ) );
		if ( ! $ml ) { return $where; }
		global $wpdb;
		$tt = DB_ML::lang_tt_id( $lang );
		if ( ! $tt ) { return $where; }
		$in = "'" . implode( "','", array_map( 'esc_sql', $ml ) ) . "'";
		return $where . " AND ( {$wpdb->posts}.post_type NOT IN ($in) OR {$wpdb->posts}.ID IN (SELECT object_id FROM {$wpdb->term_relationships} WHERE term_taxonomy_id = $tt) )";
	}

	private static function page_by_path( $path, $lang ) {
		global $wpdb;
		$parts = array_filter( explode( '/', trim( $path, '/' ) ) );
		$slug = sanitize_title( end( $parts ) );
		$tt = DB_ML::lang_tt_id( $lang );
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->term_relationships} r ON r.object_id = p.ID AND r.term_taxonomy_id = %d
			 WHERE p.post_type = 'page' AND p.post_name = %s AND p.post_status IN ('publish','private')", $tt, $slug ) );
		foreach ( $ids as $id ) {
			if ( trim( get_page_uri( $id ), '/' ) === trim( $path, '/' ) ) { return (int) $id; }
		}
		return $ids ? (int) $ids[0] : 0;
	}

	public static function terms_clauses( $clauses, $taxonomies, $args ) {
		$explicit = $args['db_lang'] ?? '';
		if ( $explicit === 'all' || ! array_intersect( (array) $taxonomies, DB_ML::taxonomies() ) ) { return $clauses; }
		if ( DB_ML::is_valid( $explicit ) ) {
			$lang = $explicit; // chỉ định rõ (admin chọn ngôn ngữ, REST của block editor…): lọc ở mọi nơi
		} else {
			if ( is_admin() || ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ! empty( $args['include'] ) || ! empty( $args['object_ids'] ) ) { return $clauses; }
			$lang = DB_ML::current();
		}
		global $wpdb;
		$tax_in = "'" . implode( "','", array_map( 'esc_sql', DB_ML::taxonomies() ) ) . "'";
		$src = DB_ML::SOURCE;
		// term chưa gán ngôn ngữ được coi là tiếng Việt
		$clauses['where'] .= $wpdb->prepare(
			" AND ( tt.taxonomy NOT IN ($tax_in) OR COALESCE((SELECT meta_value FROM {$wpdb->termmeta} WHERE term_id = t.term_id AND meta_key = %s LIMIT 1), %s) = %s )",
			DB_ML::M_LANG, $src, $lang );
		return $clauses;
	}

	/** Trang chủ / trang tin theo ngôn ngữ hiện tại */
	public static function front_page( $id ) {
		if ( ! $id || is_admin() ) { return $id; }
		$t = DB_ML::post_translation( (int) $id, DB_ML::current() );
		return $t ?: $id;
	}

	/** Cho phép trùng slug giữa các ngôn ngữ (chỉ cần duy nhất trong cùng ngôn ngữ) */
	public static function unique_slug( $slug, $post_id, $status, $type, $parent, $original ) {
		if ( $slug === $original || ! in_array( $type, DB_ML::post_types(), true ) ) { return $slug; }
		$lang = DB_ML_Sync::$pending_lang ?: ( DB_ML::post_lang( $post_id ) ?: DB_ML::SOURCE );
		global $wpdb;
		$tt = DB_ML::lang_tt_id( $lang );
		$clash = $wpdb->get_var( $wpdb->prepare(
			"SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->term_relationships} r ON r.object_id = p.ID AND r.term_taxonomy_id = %d
			 WHERE p.post_name = %s AND p.post_type = %s AND p.ID != %d AND p.post_status NOT IN ('trash','auto-draft','inherit') LIMIT 1",
			$tt, $original, $type, $post_id ) );
		return $clash ? $slug : $original;
	}
}
