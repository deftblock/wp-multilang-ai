<?php
/**
 * Bản dịch chuyên mục / thẻ.
 * Slug giữa các ngôn ngữ được trùng nhau (vd. "bitcoin" ở vi và en): WordPress không cho tạo trùng slug
 * qua API, nên chèn với slug tạm rồi ghi slug/tên thật thẳng vào bảng wp_terms.
 */
defined( 'ABSPATH' ) || exit;

final class DB_ML_Terms {
	public static $busy = false;

	/**
	 * @param array $d {name, description?, slug?}
	 * @return int|WP_Error term_id bản dịch
	 */
	public static function save_translation( $src_id, $lang, array $d ) {
		$src = get_term( (int) $src_id );
		if ( ! $src || is_wp_error( $src ) ) { return new WP_Error( 'nosrc', 'Term gốc không còn' ); }
		$name = trim( wp_strip_all_tags( (string) ( $d['name'] ?? '' ) ) );
		if ( $name === '' ) { return new WP_Error( 'empty', 'Thiếu tên' ); }
		// Chuyên mục / thẻ mang tên coin, sàn, tài sản (Bitcoin, Ethereum, Altcoin…): giữ nguyên tên ở mọi ngôn ngữ
		if ( class_exists( 'DB_ML_UI' ) && isset( DB_ML_UI::keep_names()[ DB_ML_UI::norm( $src->name ) ] ) ) { $name = $src->name; }
		$slug = sanitize_title( $d['slug'] ?? '' );
		if ( $slug === '' ) {
			// Mọi ngôn ngữ: slug từ tên đã dịch (zh/ko/ja bằng chữ bản địa)
			$slug = sanitize_title( $name );
		}
		$parent = $src->parent ? (int) ( DB_ML::term_translations( $src->parent )[ $lang ] ?? 0 ) : 0;
		$existing = DB_ML::term_translations( $src->term_id )[ $lang ] ?? 0;

		global $wpdb;
		self::$busy = true;
		if ( ! $existing ) {
			$tmp = wp_insert_term( 'db-tmp-' . wp_generate_password( 10, false ), $src->taxonomy, array(
				'slug' => 'db-tmp-' . strtolower( wp_generate_password( 10, false, false ) ), 'parent' => $parent,
			) );
			if ( is_wp_error( $tmp ) ) { self::$busy = false; return $tmp; }
			$existing = (int) $tmp['term_id'];
			update_term_meta( $existing, DB_ML::M_LANG, $lang );
			update_term_meta( $existing, DB_ML::M_GROUP, $src->term_id );
			update_term_meta( $src->term_id, DB_ML::M_GROUP, $src->term_id );
		}
		// Slug phải duy nhất trong cùng ngôn ngữ + taxonomy
		// Bản dịch đã có giữ slug (dịch lại không đổi URL)
		// get_term_field() trả WP_Error khi term lỗi: kiểm tra trước khi ép chuỗi (ép WP_Error sang chuỗi là lỗi nghiêm trọng)
		$cur = get_term_field( 'slug', $existing );
		$cur = is_wp_error( $cur ) ? '' : (string) $cur;
		if ( $cur !== '' && strpos( $cur, 'db-tmp-' ) !== 0 ) { $slug = $cur; }
		$slug = self::unique_slug( $slug, $src->taxonomy, $lang, $existing );
		// Bản dịch phải đổi slug (vd. trùng đường dẫn gốc trang dữ liệu): giữ slug cũ để chuyển hướng 301
		if ( $cur !== '' && strpos( $cur, 'db-tmp-' ) !== 0 && $cur !== $slug && ! in_array( $cur, get_term_meta( $existing, '_db_old_slug' ), true ) ) {
			add_term_meta( $existing, '_db_old_slug', $cur );
		}
		$wpdb->update( $wpdb->terms, array( 'name' => $name, 'slug' => $slug ), array( 'term_id' => $existing ) );
		$wpdb->update( $wpdb->term_taxonomy, array( 'description' => wp_kses_post( (string) ( $d['description'] ?? '' ) ), 'parent' => $parent ),
			array( 'term_id' => $existing, 'taxonomy' => $src->taxonomy ) );
		self::copy_term_meta( $src->term_id, $existing );
		// SEO: bản dịch của worker; chưa có thì bỏ trống (Rank Math dùng mẫu chung) thay vì để tiếng Việt
		foreach ( array( 'seo_title' => 'rank_math_title', 'seo_desc' => 'rank_math_description' ) as $dk => $mk ) {
			$v = trim( wp_strip_all_tags( (string) ( $d[ $dk ] ?? '' ) ) );
			if ( $v !== '' ) { update_term_meta( $existing, $mk, $v ); } else { delete_term_meta( $existing, $mk ); }
		}
		clean_term_cache( $existing, $src->taxonomy );
		self::$busy = false;
		delete_option( $src->taxonomy . '_children' );
		self::schedule_flush();
		// Term con (tiếng Việt) đã có bản dịch nhưng lúc đó chưa có cha -> gắn cha là bản dịch vừa tạo
		foreach ( get_terms( array( 'taxonomy' => $src->taxonomy, 'parent' => $src->term_id, 'hide_empty' => false, 'fields' => 'ids', 'db_lang' => 'all' ) ) as $child ) {
			if ( DB_ML::is_source_term( $child ) ) { self::sync_parent( $child ); }
		}
		// Bài đã dịch thuộc term gốc -> gắn term bản dịch
		self::retag_posts( $src, $lang, $existing );
		return $existing;
	}

	private static function unique_slug( $slug, $tax, $lang, $self_id ) {
		global $wpdb;
		$base = $slug;
		for ( $i = 2; $i < 50; $i++ ) {
			// Không trùng đường dẫn gốc trang dữ liệu của ngôn ngữ này (vd. chuyên mục "イベント" vs lịch sự kiện /ja/イベント/)
			if ( DB_ML_Data::is_base( $slug, $lang ) ) { $slug = $base . '-' . $i; continue; }
			$clash = $wpdb->get_var( $wpdb->prepare(
				"SELECT t.term_id FROM {$wpdb->terms} t JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id AND tt.taxonomy = %s
				 LEFT JOIN {$wpdb->termmeta} m ON m.term_id = t.term_id AND m.meta_key = %s
				 WHERE t.slug = %s AND t.term_id <> %d AND COALESCE(m.meta_value, %s) = %s LIMIT 1",
				$tax, DB_ML::M_LANG, $slug, $self_id, DB_ML::SOURCE, $lang ) );
			if ( ! $clash ) { return $slug; }
			$slug = $base . '-' . $i;
		}
		return $base . '-' . $self_id;
	}

	private static function copy_term_meta( $from, $to ) {
		foreach ( get_term_meta( $from ) as $k => $vals ) {
			if ( in_array( $k, array( DB_ML::M_LANG, DB_ML::M_GROUP, '_db_tr_hash', 'rank_math_title', 'rank_math_description', '_db_old_slug' ), true ) ) { continue; } // slug cũ là của từng term
			delete_term_meta( $to, $k );
			foreach ( $vals as $v ) { add_term_meta( $to, $k, maybe_unserialize( $v ) ); }
		}
	}

	/** Term cha đổi ở bản gốc -> đổi cha ở các bản dịch */
	public static function sync_parent( $term_id ) {
		$src = get_term( (int) $term_id );
		if ( ! $src || is_wp_error( $src ) ) { return; }
		global $wpdb;
		foreach ( DB_ML::term_translations( $term_id ) as $l => $id ) {
			if ( $id === (int) $term_id ) { continue; }
			$p = $src->parent ? (int) ( DB_ML::term_translations( $src->parent )[ $l ] ?? 0 ) : 0;
			$wpdb->update( $wpdb->term_taxonomy, array( 'parent' => $p ), array( 'term_id' => $id, 'taxonomy' => $src->taxonomy ) );
			clean_term_cache( $id, $src->taxonomy );
		}
	}

	/** Gắn term bản dịch cho các bài bản dịch có term gốc */
	private static function retag_posts( WP_Term $src, $lang, $tr_id ) {
		$posts = get_objects_in_term( $src->term_id, $src->taxonomy );
		foreach ( (array) $posts as $pid ) {
			$t = DB_ML::post_translation( (int) $pid, $lang );
			if ( $t ) { wp_add_object_terms( $t, $tr_id, $src->taxonomy ); }
		}
		wp_update_term_count_now( array( (int) get_term( $tr_id )->term_taxonomy_id ), $src->taxonomy );
	}

	/** Gom việc flush rewrite (Rank Math sinh rule theo từng chuyên mục) vào cuối request */
	private static function schedule_flush() {
		static $done = false;
		if ( $done ) { return; }
		$done = true;
		add_action( 'shutdown', function () { flush_rewrite_rules( false ); } );
	}
}
