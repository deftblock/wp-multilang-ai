<?php
/**
 * Tạo / cập nhật bản dịch của một bài gốc.
 * Giai đoạn 2 thêm hàng đợi dịch và đồng bộ tự động; ở đây là phần lưu dùng chung.
 */
defined( 'ABSPATH' ) || exit;

final class DB_ML_Sync {
	/** Ngôn ngữ của bài đang được chèn (wp_unique_post_slug cần biết trước khi gán taxonomy) */
	public static $pending_lang = null;

	/** Loại bài dùng chung một slug tiếng Anh cho mọi ngôn ngữ (kể cả bản tiếng Việt gốc): /vi/people/vitalik-buterin, /zh/people/vitalik-buterin */
	const SHARED_SLUG_TYPES = array( 'person', 'org', 'fund', 'knowledge' );

	/** Meta không bao giờ chép sang bản dịch */
	const SKIP_META = array( '_edit_lock', '_edit_last', '_wp_old_slug', '_db_tr_group', '_db_tr_hash', '_db_tr_locked',
		'rank_math_title', 'rank_math_description', 'rank_math_focus_keyword', 'rank_math_seo_score', 'rank_math_internal_links_processed', '_db_rm_hash',
		'_db_social_done', '_db_social_err', '_db_social_targets', '_db_social_touched', '_db_social_shown', '_db_autotags', '_db_autotags_ignore', '_db_al', 'tdc_content' );

	/**
	 * @param WP_Post $src  bài gốc
	 * @param string  $lang ngôn ngữ đích
	 * @param array   $d    {title, content, excerpt?, slug?, seo_title?, seo_desc?}
	 * @return int|WP_Error ID bản dịch
	 */
	/**
	 * Từ khoá chính Rank Math cho bản dịch: cụm worker dịch (focus_kw) nếu có trong tiêu đề bản dịch; không có thì từ khoá
	 * gốc khi nó xuất hiện nguyên văn trong tiêu đề bản dịch (tên riêng: Coinbase, Nvidia…). Không chắc thì để trống
	 * (từ khoá không có trong tiêu đề làm điểm Rank Math thấp hơn không đặt).
	 */
	public static function focus_keyword( WP_Post $src, $lang, array $d ) {
		$title = wp_strip_all_tags( (string) ( $d['seo_title'] ?? '' ) . ' ' . (string) ( $d['title'] ?? '' ) );
		foreach ( array( (string) ( $d['focus_kw'] ?? '' ), (string) get_post_meta( $src->ID, 'rank_math_focus_keyword', true ) ) as $kw ) {
			$kw = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( explode( ',', $kw )[0] ) ) );
			if ( $kw !== '' && mb_strlen( $kw ) <= 80 && mb_stripos( $title, $kw ) !== false ) { return $kw; }
		}
		return '';
	}

	public static function save_translation( WP_Post $src, $lang, array $d, $status = null ) {
		$existing = DB_ML::post_translation( $src, $lang );
		$slug = $d['slug'] ?? '';
		if ( $slug === '' && $lang !== 'en' ) {
			$en = DB_ML::post_translation( $src, 'en' );
			$slug = $en ? get_post_field( 'post_name', $en ) : '';
		}
		$parent = 0;
		if ( $src->post_parent ) {
			$parent = (int) DB_ML::post_translation( $src->post_parent, $lang );
		}
		$arr = array(
			'post_type'     => $src->post_type,
			'post_title'    => wp_strip_all_tags( $d['title'] ),
			'post_content'  => $d['content'] ?? '',
			'post_excerpt'  => $d['excerpt'] ?? '',
			'post_status'   => $status ?: $src->post_status,
			'post_author'   => $src->post_author,
			'post_date'     => $src->post_date,
			'post_date_gmt' => $src->post_date_gmt,
			'post_parent'   => $parent,
			'menu_order'    => $src->menu_order,
			'comment_status'=> $src->comment_status,
			'ping_status'   => $src->ping_status,
			'page_template' => get_page_template_slug( $src ),
		);
		// Bản dịch đã có giữ nguyên slug (dịch lại khi sửa bài không làm đổi URL); chỉ bản mới nhận slug của worker
		$keep = $existing ? (string) get_post_field( 'post_name', $existing ) : '';
		if ( $keep !== '' ) { $arr['post_name'] = $keep; } elseif ( $slug !== '' ) { $arr['post_name'] = sanitize_title( $slug ); }
		// Trang danh sách dữ liệu: bản dịch giữ slug nội bộ (tien-dien-tu…), đường dẫn bản địa do bảng đường dẫn gốc lo
		if ( DB_ML_Data::is_split_page( $src ) ) { $arr['post_name'] = $src->post_name; }
		// Hồ sơ, kiến thức: slug chung = slug của bản tiếng Anh
		$shared = in_array( $src->post_type, self::SHARED_SLUG_TYPES, true );
		if ( $shared && $lang !== 'en' ) {
			$en_id = DB_ML::post_translation( $src, 'en' );
			if ( $en_id && $en_id !== (int) $src->ID ) { $arr['post_name'] = (string) get_post_field( 'post_name', $en_id ); }
		}
		// Trang cấp 1 không được trùng đường dẫn gốc trang dữ liệu của ngôn ngữ đó (vd. trang "イベント" vs lịch sự kiện)
		if ( ! $keep && ! $parent && ! empty( $arr['post_name'] ) && is_post_type_hierarchical( $src->post_type ) && DB_ML_Data::is_base( $arr['post_name'], $lang ) ) {
			$arr['post_name'] .= '-2';
		}
		if ( $existing ) {
			$arr['ID'] = $existing;
			if ( get_post_meta( $existing, '_db_tr_locked', true ) ) { return (int) $existing; } // sửa tay, khoá
		}
		// Bài mới mang nhóm ngay lúc chèn: các hook lưu bài (gắn thẻ, đăng mạng…) biết đây là bản dịch, không phải bài gốc
		if ( ! $existing ) { $arr['meta_input'] = array( DB_ML::M_GROUP => (int) $src->ID ); }
		self::$pending_lang = $lang;
		$id = $existing ? wp_update_post( wp_slash( $arr ), true ) : wp_insert_post( wp_slash( $arr ), true );
		self::$pending_lang = null;
		if ( is_wp_error( $id ) ) { return $id; }

		// Gắn nhóm trước, ngôn ngữ sau: bài có ngôn ngữ mà chưa có nhóm bị coi là bài gốc
		update_post_meta( $src->ID, DB_ML::M_GROUP, $src->ID );
		update_post_meta( $id, DB_ML::M_GROUP, $src->ID );
		DB_ML::set_post_lang( $id, $lang );
		self::copy_meta( $src->ID, $id );
		// tdc_content = chuỗi shortcode tagDiv giống post_content (thuộc tính dạng base64/urlencode, không có thẻ thật):
		// lọc wp_kses_post như post_content khi lưu qua REST (người dùng 0 không có unfiltered_html) -> hai bản khớp nhau
		if ( get_post_meta( $src->ID, 'tdc_content', true ) !== '' ) { update_post_meta( $id, 'tdc_content', wp_slash( wp_kses_post( (string) ( $d['content'] ?? '' ) ) ) ); }
		if ( ! empty( $d['seo_title'] ) ) { update_post_meta( $id, 'rank_math_title', wp_strip_all_tags( (string) $d['seo_title'] ) ); }
		if ( ! empty( $d['seo_desc'] ) ) { update_post_meta( $id, 'rank_math_description', wp_strip_all_tags( (string) $d['seo_desc'] ) ); }
		$kw = self::focus_keyword( $src, $lang, $d );
		if ( $kw !== '' ) { update_post_meta( $id, 'rank_math_focus_keyword', $kw ); }
		self::copy_terms( $src->ID, $id, $lang );
		DB_ML::flush_group( $src->ID );
		clean_post_cache( $id );
		if ( $shared && $lang === 'en' ) { self::share_slug( $src, (string) get_post_field( 'post_name', $id ) ); }
		do_action( 'db_ml_translation_saved', (int) $id, $src, $lang, $d ); // ảnh theo ngôn ngữ (media.php)…
		return (int) $id;
	}

	/**
	 * Đặt cùng một slug (của bản tiếng Anh) cho bài gốc tiếng Việt và mọi bản dịch của nó. Slug cũ được WordPress
	 * lưu (_wp_old_slug) nên URL cũ chuyển 301 về URL mới. Trả số bài đổi slug.
	 */
	public static function share_slug( WP_Post $src, $slug ) {
		$slug = sanitize_title( $slug );
		if ( $slug === '' ) { return 0; }
		$n = 0;
		foreach ( DB_ML::post_translations( $src ) as $l => $pid ) {
			if ( (string) get_post_field( 'post_name', $pid ) === $slug ) { continue; }
			self::$pending_lang = $l;
			$r = wp_update_post( array( 'ID' => (int) $pid, 'post_name' => $slug ), true );
			self::$pending_lang = null;
			if ( ! is_wp_error( $r ) ) { $n++; }
		}
		DB_ML::flush_group( $src->ID );
		return $n;
	}

	/** Ảnh đại diện, template, trường tùy biến… (không dịch) */
	public static function copy_meta( $from, $to ) {
		foreach ( get_post_meta( $from ) as $k => $vals ) {
			if ( in_array( $k, self::SKIP_META, true ) || strpos( $k, '_oembed' ) === 0 || DB_ML_Hooks::is_own_meta( $k ) ) { continue; } // lượt xem, mã Analytics… là của từng bài
			// Ảnh đại diện: bản dịch đang dùng ảnh theo ngôn ngữ của chính ảnh gốc này (media.php) -> giữ, không đổi về ảnh tiếng Việt
			if ( $k === '_thumbnail_id' && self::has_lang_thumb( $to, (int) maybe_unserialize( $vals[0] ?? 0 ) ) ) { continue; }
			delete_post_meta( $to, $k );
			foreach ( $vals as $v ) { add_post_meta( $to, $k, maybe_unserialize( $v ) ); }
		}
	}

	/** Ảnh đại diện của $to cùng ảnh gốc với $src_thumb (bản theo ngôn ngữ khác nhau của một ảnh) */
	private static function has_lang_thumb( $to, $src_thumb ) {
		$cur = (int) get_post_meta( $to, '_thumbnail_id', true );
		return $src_thumb && $cur && $cur !== $src_thumb && DB_ML_Media::root( $cur ) === DB_ML_Media::root( $src_thumb );
	}

	/** Chuyên mục/thẻ: dùng bản dịch của term nếu có; chưa có thì để trống (giai đoạn 2 dịch term) */
	public static function copy_terms( $from, $to, $lang ) {
		foreach ( get_object_taxonomies( get_post_type( $from ) ) as $tax ) {
			if ( $tax === DB_ML::TAX ) { continue; }
			$ids = wp_get_object_terms( $from, $tax, array( 'fields' => 'ids' ) );
			if ( is_wp_error( $ids ) ) { continue; }
			if ( in_array( $tax, DB_ML::taxonomies(), true ) ) {
				$mapped = array();
				foreach ( $ids as $tid ) {
					$t = DB_ML::term_translations( $tid )[ $lang ] ?? 0;
					if ( $t ) { $mapped[] = (int) $t; }
				}
				wp_set_object_terms( $to, $mapped, $tax, false );
			} else {
				wp_set_object_terms( $to, array_map( 'intval', $ids ), $tax, false );
			}
		}
	}
}
