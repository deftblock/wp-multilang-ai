<?php
/**
 * Ngôn ngữ, ngôn ngữ hiện tại, quan hệ bản dịch.
 */
defined( 'ABSPATH' ) || exit;

final class DB_ML {
	const TAX       = 'db_lang';
	const OPT       = 'db_ml_settings';
	/** Ngôn ngữ gốc của dữ liệu coin/sàn, chữ giao diện, menu, trang. Bài viết và chuyên mục/thẻ: mỗi nhóm có tiếng gốc riêng (source_lang) */
	const SOURCE    = 'vi';
	/** Loại bài mà bài mới viết bằng tiếng Anh (22/12). Loại khác (trang, nhân vật, tổ chức, quỹ, kiến thức) vẫn viết tiếng Việt. */
	const EN_TYPES  = array( 'post' );
	const M_GROUP   = '_db_tr_group'; // ID bài/term gốc của nhóm bản dịch (bài gốc cũng mang, bằng chính ID của nó)
	const M_LANG    = '_db_lang';     // term meta

	/** @var string|null ngôn ngữ của request hiện tại */
	public static $current = null;

	/** code => [tên hiển thị, locale, hreflang] */
	public static function languages() {
		return array(
			'en' => array( 'name' => 'English',    'native' => 'English',    'locale' => 'en_US', 'hreflang' => 'en' ),
			'vi' => array( 'name' => 'Vietnamese', 'native' => 'Tiếng Việt', 'locale' => 'vi',    'hreflang' => 'vi' ),
			'zh' => array( 'name' => 'Chinese',    'native' => '中文',        'locale' => 'zh_CN', 'hreflang' => 'zh-Hans' ),
			'ko' => array( 'name' => 'Korean',     'native' => '한국어',       'locale' => 'ko_KR', 'hreflang' => 'ko' ),
			'ja' => array( 'name' => 'Japanese',   'native' => '日本語',       'locale' => 'ja',    'hreflang' => 'ja' ),
			'zh-tw' => array( 'name' => 'Traditional Chinese', 'native' => '繁體中文', 'locale' => 'zh_TW', 'hreflang' => 'zh-Hant' ),
			'es' => array( 'name' => 'Spanish',    'native' => 'Español',    'locale' => 'es_ES', 'hreflang' => 'es' ),
			'pt' => array( 'name' => 'Portuguese', 'native' => 'Português',  'locale' => 'pt_BR', 'hreflang' => 'pt' ),
			'ru' => array( 'name' => 'Russian',    'native' => 'Русский',    'locale' => 'ru_RU', 'hreflang' => 'ru' ),
			'tr' => array( 'name' => 'Turkish',    'native' => 'Türkçe',     'locale' => 'tr_TR', 'hreflang' => 'tr' ),
			'de' => array( 'name' => 'German',     'native' => 'Deutsch',    'locale' => 'de_DE', 'hreflang' => 'de' ),
			'fr' => array( 'name' => 'French',     'native' => 'Français',   'locale' => 'fr_FR', 'hreflang' => 'fr' ),
		);
	}

	public static function codes() { return array_keys( self::languages() ); }

	public static function settings() {
		return wp_parse_args( get_option( self::OPT, array() ), array(
			// Trước khi ra mắt: tiếng Việt ở gốc (site hiện tại không đổi), tiếng Anh ở /en/.
			// Khi ra mắt: đổi thành 'en' -> tiếng Anh ở gốc, tiếng Việt ở /vi/.
			'default' => 'vi',
		) );
	}

	/** Ngôn ngữ không có tiền tố URL */
	public static function default_lang() {
		$d = self::settings()['default'];
		return in_array( $d, self::codes(), true ) ? $d : 'vi';
	}

	public static function is_valid( $l ) { return is_string( $l ) && in_array( $l, self::codes(), true ); }

	/** Ngôn ngữ mở mặc định khi chưa chọn (các ngôn ngữ có từ đầu); ngôn ngữ thêm sau chỉ mở khi đủ bản dịch */
	const OPEN_DEFAULT = array( 'vi', 'en', 'zh', 'ko', 'ja' );

	/**
	 * Ngôn ngữ mở cho người đọc: có trong bộ chọn ngôn ngữ, hreflang, sitemap, chuyển hướng trang chủ theo trình duyệt.
	 * Ngôn ngữ chưa mở vẫn được dịch và xem được qua URL (để kiểm tra), nhưng gửi noindex và không được liên kết tới.
	 * Luôn gồm tiếng Việt (bản gốc) và ngôn ngữ mặc định.
	 */
	public static function open_codes() {
		static $memo = null;
		if ( $memo !== null ) { return $memo; }
		$s = self::settings()['open'] ?? null;
		$want = is_array( $s ) ? $s : self::OPEN_DEFAULT;
		$want[] = self::SOURCE;
		$want[] = self::default_lang();
		return $memo = array_values( array_intersect( self::codes(), $want ) );
	}

	public static function is_open( $l ) { return in_array( $l, self::open_codes(), true ); }

	/** Lưu danh sách ngôn ngữ đang dịch (DB_ML_Queue::targets) */
	public static function set_translate( array $codes ) {
		$s = self::settings();
		$s['translate'] = array_values( array_intersect( DB_ML_Queue::TARGETS, array_map( 'strval', $codes ) ) );
		update_option( self::OPT, $s );
	}

	/** Lưu danh sách ngôn ngữ mở (mã không hợp lệ bị bỏ) */
	public static function set_open( array $codes ) {
		$s = self::settings();
		$s['open'] = array_values( array_intersect( self::codes(), array_map( 'strval', $codes ) ) );
		update_option( self::OPT, $s );
	}

	public static function current() { return self::$current ?: self::default_lang(); }

	/** Tiền tố URL của ngôn ngữ: mọi URL đều có mã ngôn ngữ (/en/…, /vi/…), kể cả ngôn ngữ mặc định */
	public static function prefix( $lang ) { return (string) $lang; }

	/** Loại bài có bản dịch riêng (dữ liệu coin/sàn… dùng chung một bài, xử lý ở giai đoạn 4) */
	public static function post_types() {
		return apply_filters( 'db_ml_post_types', array( 'post', 'page', 'person', 'org', 'fund', 'knowledge' ) );
	}

	public static function taxonomies() {
		return apply_filters( 'db_ml_taxonomies', array( 'category', 'post_tag', 'person_tag', 'org_tag', 'fund_tag', 'knowledge_tag' ) );
	}

	public static function register() {
		register_taxonomy( self::TAX, self::post_types(), array(
			'public'             => false,
			'show_ui'            => false,
			'show_in_rest'       => false,
			'show_admin_column'  => false,
			'hierarchical'       => false,
			'rewrite'            => false,
			'query_var'          => false,
		) );
	}

	/* ---------- Bài viết ---------- */

	public static function post_lang( $post ) {
		$post = get_post( $post );
		if ( ! $post || ! in_array( $post->post_type, self::post_types(), true ) ) { return null; }
		$terms = wp_get_object_terms( $post->ID, self::TAX, array( 'fields' => 'slugs' ) );
		return ( ! is_wp_error( $terms ) && $terms ) ? $terms[0] : self::SOURCE;
	}

	public static function set_post_lang( $post_id, $lang ) {
		if ( self::is_valid( $lang ) ) { wp_set_object_terms( $post_id, $lang, self::TAX, false ); }
	}

	/** [lang => post_id] của cả nhóm bản dịch (gồm bài đưa vào) */
	public static function post_translations( $post ) {
		$post = get_post( $post );
		if ( ! $post ) { return array(); }
		$group = (int) get_post_meta( $post->ID, self::M_GROUP, true ) ?: $post->ID;
		$key = 'db_ml_g_' . $group;
		$out = wp_cache_get( $key, 'db_ml' );
		if ( ! is_array( $out ) ) {
			global $wpdb;
			$ids = $wpdb->get_col( $wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				 WHERE (m.meta_value = %d OR p.ID = %d) AND p.post_status NOT IN ('auto-draft','inherit')", self::M_GROUP, $group, $group ) );
			$out = array();
			foreach ( $ids as $id ) { $out[ self::post_lang( $id ) ] = (int) $id; }
			wp_cache_set( $key, $out, 'db_ml', HOUR_IN_SECONDS );
		}
		return $out;
	}

	public static function post_translation( $post, $lang ) {
		$t = self::post_translations( $post );
		return $t[ $lang ] ?? null;
	}

	/** ID bài gốc của nhóm (bài chưa có bản dịch: chính nó) */
	public static function source_id( $post ) {
		$post = get_post( $post );
		return $post ? ( (int) get_post_meta( $post->ID, self::M_GROUP, true ) ?: (int) $post->ID ) : 0;
	}

	/** Bài này là bài gốc (không phải bản dịch), dù viết bằng tiếng nào */
	public static function is_source_post( $post ) {
		$post = get_post( $post );
		return $post && in_array( $post->post_type, self::post_types(), true ) && self::source_id( $post ) === (int) $post->ID;
	}

	/** Tiếng của bài gốc trong nhóm của $post */
	public static function source_lang( $post ) {
		$id = self::source_id( $post );
		return ( $id ? self::post_lang( $id ) : null ) ?: self::SOURCE;
	}

	/** Điều kiện SQL "bài gốc" trên bảng bài có bí danh $a */
	public static function source_sql( $a = 'p' ) {
		global $wpdb;
		return "NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} gm WHERE gm.post_id = $a.ID AND gm.meta_key = '" . self::M_GROUP . "' AND gm.meta_value NOT IN ('', '0') AND gm.meta_value <> $a.ID)";
	}

	/** Tiếng của bài mới thuộc loại $type */
	public static function new_lang( $type ) { return in_array( $type, self::EN_TYPES, true ) ? 'en' : self::SOURCE; }

	/** Đoán bài viết bằng tiếng Việt hay tiếng Anh: 'vi', 'en', '' (không chắc) */
	public static function guess_lang( $text ) {
		$text = html_entity_decode( wp_strip_all_tags( preg_replace( '/\[[^\]]*\]|<!--.*?-->/s', ' ', (string) $text ) ), ENT_QUOTES, 'UTF-8' );
		$n = preg_match_all( '/\p{L}+/u', $text, $m );
		if ( $n < 5 ) { return ''; }
		$vi = preg_match_all( '/\p{L}*[ăđơưạảấầẩẫậắằẳẵặẹẻẽếềểễệỉịọỏốồổỗộớờởỡợụủứừửữựỳỵỷỹ]\p{L}*/iu', $text );
		if ( $vi / $n >= 0.15 ) { return 'vi'; }
		if ( $n < 20 || $vi / $n > 0.02 ) { return ''; }
		return preg_match_all( '/\b(?:the|of|and|to|in|is|for|on|that|with)\b/i', $text ) / $n >= 0.08 ? 'en' : '';
	}

	public static function flush_group( $post_id ) {
		$group = (int) get_post_meta( $post_id, self::M_GROUP, true ) ?: $post_id;
		wp_cache_delete( 'db_ml_g_' . $group, 'db_ml' );
	}

	/* ---------- Chuyên mục / thẻ ---------- */

	public static function term_lang( $term_id ) {
		$l = get_term_meta( (int) $term_id, self::M_LANG, true );
		return self::is_valid( $l ) ? $l : self::SOURCE;
	}

	/** Chuyên mục/thẻ gốc (không phải bản dịch), dù tên bằng tiếng nào */
	public static function is_source_term( $term_id ) {
		return ( (int) get_term_meta( (int) $term_id, self::M_GROUP, true ) ?: (int) $term_id ) === (int) $term_id;
	}

	/** Cache trong request của term_translations(): term_id => [lang => term_id] */
	private static $term_tr = array();

	public static function term_translations( $term_id ) {
		$term_id = (int) $term_id;
		if ( isset( self::$term_tr[ $term_id ] ) ) { return self::$term_tr[ $term_id ]; }
		$group = (int) get_term_meta( $term_id, self::M_GROUP, true ) ?: $term_id;
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT t.term_id FROM {$wpdb->terms} t LEFT JOIN {$wpdb->termmeta} m ON m.term_id = t.term_id AND m.meta_key = %s
			 WHERE m.meta_value = %d OR t.term_id = %d", self::M_GROUP, $group, $group ) );
		$out = array();
		foreach ( $ids as $id ) { $out[ self::term_lang( $id ) ] = (int) $id; }
		if ( count( self::$term_tr ) > 2000 ) { self::$term_tr = array(); }
		self::$term_tr[ $term_id ] = $out;
		return $out;
	}

	/** Xoá cache term_translations() (term bị xoá, đổi nhóm / ngôn ngữ) */
	public static function flush_term_translations() { self::$term_tr = array(); }

	/** Hook added/updated/deleted_term_meta */
	public static function term_meta_changed( $mid, $term_id, $key ) {
		if ( $key === self::M_GROUP || $key === self::M_LANG ) { self::$term_tr = array(); }
	}

	/** Danh sách term_taxonomy_id của mọi ngôn ngữ, dạng "1,2,3" cho SQL */
	public static function lang_tt_ids_sql() {
		$ids = array_filter( array_map( array( __CLASS__, 'lang_tt_id' ), self::codes() ) );
		return $ids ? implode( ',', array_map( 'intval', $ids ) ) : '0';
	}

	/** ID term_taxonomy của ngôn ngữ (cho truy vấn nhanh) */
	public static function lang_tt_id( $lang ) {
		static $cache = array();
		if ( ! isset( $cache[ $lang ] ) ) {
			$t = get_term_by( 'slug', $lang, self::TAX );
			$cache[ $lang ] = $t ? (int) $t->term_taxonomy_id : 0;
		}
		return $cache[ $lang ];
	}
}
