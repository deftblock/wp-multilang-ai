<?php
/**
 * Bài / term gốc thay đổi -> bản dịch làm theo.
 *  - Chữ đổi (tiêu đề, nội dung, tóm tắt, SEO): xếp việc dịch lại.
 *  - Phần không cần dịch (ảnh đại diện, chuyên mục, thẻ, ngày, tác giả, trạng thái, trường tùy biến): chép ngay.
 *  - Gỡ xuất bản / thùng rác / khôi phục / xoá hẳn: bản dịch làm y hệt.
 *  - Meta / chuyên mục đổi ngoài lần lưu bài (Rank Math lưu qua REST, sửa nhanh, plugin tự gắn thẻ…), meta bị xoá,
 *    bài ghim, meta của chuyên mục/thẻ: chép sang bản dịch ở cuối request.
 */
defined( 'ABSPATH' ) || exit;

final class DB_ML_Hooks {
	private static $busy = false;
	/** Bài / term gốc cần chép lại phần không dịch ở cuối request */
	private static $later_posts = array();
	private static $later_terms = array();
	/** Meta chỉ bản dịch có, không xoá khi bài gốc không có */
	const KEEP_PREFIX = array( '_db_tr', '_oembed', '_wp_old', '_db_auto_thumb' );
	/** Meta riêng của từng bài (lượt xem tagDiv, mã Analytics theo URL, thùng rác…): không đồng bộ, không xoá */
	const OWN_PREFIX = array( 'post_view', 'rank_math_analytic_object_id', '_encloseme', '_wp_trash_meta', '_wp_desired_post_slug', '_edit_',
		'_db_social' ); // mạng xã hội: đã gửi / lỗi / chờ gửi là của từng bản dịch (chép hay xoá theo bài gốc làm mất bài cần gửi)
	const TERM_SKIP = array( '_db_lang', '_db_tr_group', '_db_tr_hash', 'rank_math_title', 'rank_math_description', '_db_old_slug' );

	public static function init() {
		add_action( 'wp_after_insert_post', array( __CLASS__, 'after_save' ), 20, 4 );
		add_action( 'transition_post_status', array( __CLASS__, 'status' ), 20, 3 );
		add_action( 'before_delete_post', array( __CLASS__, 'delete' ), 5 );
		add_action( 'updated_post_meta', array( __CLASS__, 'meta_changed' ), 20, 4 );
		add_action( 'added_post_meta', array( __CLASS__, 'meta_changed' ), 20, 4 );
		add_action( 'deleted_post_meta', array( __CLASS__, 'meta_changed' ), 20, 4 );
		add_action( 'set_object_terms', array( __CLASS__, 'term_lang_guard' ), 5, 4 ); // chuyên mục/thẻ phải cùng ngôn ngữ với bài
		add_action( 'added_post_meta', array( __CLASS__, 'primary_cat_guard' ), 5, 4 );  // chuyên mục chính (Rank Math) cũng vậy
		add_action( 'updated_post_meta', array( __CLASS__, 'primary_cat_guard' ), 5, 4 );
		add_action( 'set_object_terms', array( __CLASS__, 'object_terms' ), 20, 4 );
		add_action( 'update_option_sticky_posts', array( __CLASS__, 'sticky' ), 20, 2 );
		foreach ( array( 'added', 'updated', 'deleted' ) as $a ) { add_action( "{$a}_term_meta", array( __CLASS__, 'term_meta_changed' ), 20, 3 ); }
		// Chữ dịch ở tầng hiển thị (template tagDiv, trang dùng chung, bảng dịch theme): sửa bản Việt -> quét lại ở nền
		add_action( 'wp_after_insert_post', array( __CLASS__, 'ui_source_saved' ), 30, 2 );
		add_action( 'update_option_td_011', array( __CLASS__, 'schedule_ui_rescan' ) );
		add_action( 'db_ml_ui_rescan', array( __CLASS__, 'ui_rescan' ) );
		// Tiểu sử tác giả (hồ sơ thành viên, không phải bài): dịch như chuỗi giao diện
		add_filter( 'get_the_author_description', array( __CLASS__, 'author_bio' ), 20, 2 );
		add_action( 'created_term', array( __CLASS__, 'term_saved' ), 20, 3 );
		add_action( 'edited_term', array( __CLASS__, 'term_saved' ), 20, 3 );
		add_action( 'pre_delete_term', array( __CLASS__, 'term_deleted' ), 5, 2 );
	}

	private static function is_source( $post ) {
		$post = get_post( $post );
		return $post && ! self::$busy && DB_ML_Sync::$pending_lang === null && ! wp_is_post_revision( $post ) && ! wp_is_post_autosave( $post )
			&& DB_ML::is_source_post( $post );
	}

	public static function after_save( $post_id, $post, $update, $before ) {
		if ( ! self::is_source( $post ) ) { return; }
		self::sync_meta_and_terms( $post );
		DB_ML_Queue::queue_post( $post_id );
		self::rush( 'post', $post_id );
	}

	/**
	 * Biên tập viên vừa lưu bài/trang/chuyên mục gốc: đưa việc dịch lại lên đầu hàng đợi (en trước),
	 * không phải chờ sau khối việc tồn đọng (vd. chữ giao diện của ngôn ngữ mới thêm). Xếp hàng loạt (enqueue-all) không qua đây.
	 */
	public static function rush( $type, $id ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . DB_ML_Queue::table() . " SET priority=IF(lang IN ('en','vi'),1,2) WHERE obj_type=%s AND obj_id=%d AND status='pending' AND priority>2", $type, (int) $id ) );
		// Nhớ 1 ngày: việc kiểm tra bản en (review.php) và các ngôn ngữ chờ bản en (queue.php apply) cũng giữ ưu tiên cao
		set_transient( 'db_ml_rush_' . $type . '_' . (int) $id, 1, DAY_IN_SECONDS );
	}

	/** Chép phần không dịch sang mọi bản dịch đã có */
	public static function sync_meta_and_terms( WP_Post $src ) {
		self::$busy = true;
		foreach ( DB_ML::post_translations( $src ) as $lang => $id ) {
			if ( $id === $src->ID ) { continue; }
			$t = get_post( $id );
			$upd = array();
			foreach ( array( 'post_author', 'post_date', 'post_date_gmt', 'menu_order', 'comment_status', 'ping_status', 'post_password' ) as $f ) {
				if ( $t->$f != $src->$f ) { $upd[ $f ] = $src->$f; }
			}
			$parent = $src->post_parent ? (int) DB_ML::post_translation( $src->post_parent, $lang ) : 0;
			if ( (int) $t->post_parent !== $parent ) { $upd['post_parent'] = $parent; }
			if ( $upd ) { $upd['ID'] = $id; wp_update_post( $upd ); }
			DB_ML_Sync::copy_meta( $src->ID, $id );
			self::drop_stale_meta( $src->ID, $id );
			DB_ML_Sync::copy_terms( $src->ID, $id, $lang );
			clean_post_cache( $id );
		}
		self::$busy = false;
	}

	/** Trạng thái: publish / draft / private / future / trash của bản gốc -> bản dịch */
	public static function status( $new, $old, $post ) {
		if ( $new === $old || ! self::is_source( $post ) ) { return; }
		self::$busy = true;
		foreach ( DB_ML::post_translations( $post ) as $lang => $id ) {
			if ( $id === $post->ID ) { continue; }
			if ( $new === 'trash' ) {
				wp_trash_post( $id );
			} elseif ( $old === 'trash' ) {
				wp_untrash_post( $id );
				wp_update_post( array( 'ID' => $id, 'post_status' => $new ) );
			} else {
				wp_update_post( array( 'ID' => $id, 'post_status' => $new ) );
			}
		}
		self::$busy = false;
		if ( in_array( $new, array( 'trash', 'draft', 'pending' ), true ) ) {
			DB_ML_Queue::dequeue( 'post', $post->ID );
		}
		DB_ML::flush_group( $post->ID );
	}

	public static function delete( $post_id ) {
		if ( ! self::is_source( $post_id ) ) { return; }
		self::$busy = true;
		foreach ( DB_ML::post_translations( $post_id ) as $lang => $id ) {
			if ( $id !== (int) $post_id ) { wp_delete_post( $id, true ); }
		}
		self::$busy = false;
		DB_ML_Queue::dequeue( 'post', $post_id );
	}

	/** Meta bài gốc bị xoá (vd. gỡ ảnh đại diện): xoá ở bản dịch. Giữ meta riêng của bản dịch (SKIP_META, KEEP_PREFIX). */
	public static function is_own_meta( $k ) {
		foreach ( self::OWN_PREFIX as $p ) { if ( strpos( $k, $p ) === 0 ) { return true; } }
		return false;
	}

	private static function drop_stale_meta( $from, $to ) {
		$have = get_post_meta( $from );
		foreach ( array_keys( get_post_meta( $to ) ) as $k ) {
			if ( isset( $have[ $k ] ) || in_array( $k, DB_ML_Sync::SKIP_META, true ) || self::is_own_meta( $k ) ) { continue; }
			foreach ( self::KEEP_PREFIX as $p ) { if ( strpos( $k, $p ) === 0 ) { continue 2; } }
			delete_post_meta( $to, $k );
		}
	}

	/**
	 * Meta bài gốc đổi / thêm / xoá. SEO title/description (Rank Math lưu sau khi lưu bài) -> dịch lại;
	 * meta khác (ảnh đại diện, robots, schema, tuỳ chọn tagDiv…) -> chép sang bản dịch ở cuối request.
	 */
	public static function meta_changed( $meta_id, $post_id, $key, $value ) {
		if ( self::$busy || self::is_own_meta( $key ) || ! self::is_source( $post_id ) ) { return; }
		if ( in_array( $key, array( 'rank_math_title', 'rank_math_description' ), true ) ) {
			DB_ML_Queue::queue_post( $post_id );
			self::rush( 'post', $post_id );
			return;
		}
		if ( in_array( $key, DB_ML_Sync::SKIP_META, true ) ) { return; }
		self::later_post( $post_id );
	}

	/**
	 * Bài chỉ mang chuyên mục/thẻ cùng ngôn ngữ (trình soạn thảo, plugin gắn chuyên mục mục, sửa nhanh…):
	 * term khác ngôn ngữ -> đổi sang bản dịch của nó ở ngôn ngữ của bài; chưa có bản dịch -> bỏ.
	 */
	public static function term_lang_guard( $object_id, $terms, $tt_ids, $taxonomy ) {
		self::fix_post_terms( (int) $object_id, $taxonomy );
	}

	/** Meta trỏ ID chuyên mục: phải là chuyên mục cùng ngôn ngữ với bài (bản dịch nhận meta chép từ bài gốc) */
	const TERM_ID_META = array( 'rank_math_primary_category' => 'category' );

	public static function primary_cat_guard( $meta_id, $post_id, $key, $value ) {
		if ( isset( self::TERM_ID_META[ $key ] ) ) { self::fix_term_id_meta( (int) $post_id, $key ); }
	}

	/** Trả về true nếu đã đổi */
	public static function fix_term_id_meta( $post_id, $key ) {
		static $busy = false;
		if ( $busy || ! in_array( get_post_type( $post_id ), DB_ML::post_types(), true ) ) { return false; }
		$tid = (int) get_post_meta( $post_id, $key, true );
		if ( ! $tid ) { return false; }
		$lang = DB_ML_Sync::$pending_lang ?: DB_ML::post_lang( $post_id );
		if ( DB_ML::term_lang( $tid ) === $lang ) { return false; }
		$t = (int) ( DB_ML::term_translations( $tid )[ $lang ] ?? 0 );
		$busy = true;
		$t ? update_post_meta( $post_id, $key, $t ) : delete_post_meta( $post_id, $key );
		$busy = false;
		return true;
	}

	/**
	 * Thẻ/chuyên mục vừa tạo, chưa có bản dịch và chưa bài nào khác dùng, gắn vào bài gốc tiếng $lang: lấy luôn tiếng của bài
	 * (nếu bỏ đi thì thẻ mới tạo trong lúc viết bài tiếng Anh bị rơi mất).
	 */
	private static function adopt_term( $tid, $lang ) {
		if ( ! in_array( $lang, array( 'en', DB_ML::SOURCE ), true ) || DB_ML_Sync::$pending_lang !== null || self::$busy ) { return false; }
		$t = get_term( (int) $tid );
		if ( ! $t || is_wp_error( $t ) || get_term_meta( $tid, DB_ML::M_GROUP, true ) || count( (array) get_objects_in_term( (int) $tid, $t->taxonomy ) ) > 1 ) { return false; }
		if ( $lang === 'en' && preg_match( DB_ML_UI::VI_RE, $t->name . ' ' . $t->description ) ) { return false; }
		DB_ML_Queue::dequeue( 'term', (int) $tid ); // việc xếp theo tiếng cũ
		update_term_meta( $tid, DB_ML::M_LANG, $lang );
		DB_ML_Queue::queue_term( (int) $tid );
		self::rush( 'term', (int) $tid );
		return true;
	}

	/** Trả về số term đã đổi/bỏ */
	public static function fix_post_terms( $post_id, $taxonomy ) {
		static $busy = false;
		if ( $busy || ! in_array( $taxonomy, DB_ML::taxonomies(), true ) ) { return 0; }
		$pt = get_post_type( $post_id );
		if ( ! $pt || ! in_array( $pt, DB_ML::post_types(), true ) ) { return 0; }
		$lang = DB_ML_Sync::$pending_lang ?: DB_ML::post_lang( $post_id ); // bản dịch đang được tạo: chưa gán ngôn ngữ
		$cur = wp_get_object_terms( $post_id, $taxonomy, array( 'fields' => 'ids' ) );
		if ( is_wp_error( $cur ) ) { return 0; }
		$keep = array();
		$n = 0;
		foreach ( array_map( 'intval', $cur ) as $tid ) {
			if ( DB_ML::term_lang( $tid ) === $lang ) { $keep[] = $tid; continue; }
			$n++;
			$t = (int) ( DB_ML::term_translations( $tid )[ $lang ] ?? 0 );
			if ( $t ) { $keep[] = $t; } elseif ( self::adopt_term( $tid, $lang ) ) { $keep[] = $tid; }
		}
		if ( ! $n || array_map( 'intval', $cur ) === $keep ) { return 0; }
		$busy = true;
		wp_set_object_terms( $post_id, array_values( array_unique( $keep ) ), $taxonomy, false );
		$busy = false;
		return $n;
	}

	/** Chuyên mục/thẻ của bài gốc đổi ngoài lần lưu (sửa nhanh, REST, plugin tự gắn thẻ) */
	public static function object_terms( $object_id, $terms, $tt_ids, $taxonomy ) {
		if ( self::$busy || $taxonomy === DB_ML::TAX || ! self::is_source( $object_id ) ) { return; }
		self::later_post( $object_id );
	}

	private static function later_post( $post_id ) {
		if ( ! self::$later_posts && ! self::$later_terms ) { add_action( 'shutdown', array( __CLASS__, 'run_later' ), 1 ); }
		self::$later_posts[ (int) $post_id ] = true;
	}

	private static function later_term( $term_id ) {
		if ( ! self::$later_posts && ! self::$later_terms ) { add_action( 'shutdown', array( __CLASS__, 'run_later' ), 1 ); }
		self::$later_terms[ (int) $term_id ] = true;
	}

	public static function run_later() {
		$posts = array_keys( self::$later_posts );
		$terms = array_keys( self::$later_terms );
		self::$later_posts = self::$later_terms = array();
		foreach ( $posts as $id ) {
			$p = get_post( $id );
			if ( $p && self::is_source( $p ) ) { self::sync_meta_and_terms( $p ); }
		}
		foreach ( $terms as $id ) { self::sync_term_meta( $id ); }
	}

	/** Bài ghim: ghim / bỏ ghim bài gốc -> bản dịch làm theo */
	public static function sticky( $old, $new ) {
		if ( self::$busy ) { return; }
		$old = array_map( 'intval', (array) $old );
		$new = array_map( 'intval', (array) $new );
		$out = $new;
		foreach ( array_unique( array_merge( $old, $new ) ) as $id ) {
			if ( get_post_type( $id ) !== 'post' || ! DB_ML::is_source_post( $id ) ) { continue; }
			$on = in_array( $id, $new, true );
			foreach ( DB_ML::post_translations( $id ) as $l => $t ) {
				if ( $t === $id ) { continue; }
				$out = $on ? array_merge( $out, array( (int) $t ) ) : array_diff( $out, array( (int) $t ) );
			}
		}
		$out = array_values( array_unique( $out ) );
		sort( $out );
		$cmp = $new;
		sort( $cmp );
		if ( $out === $cmp ) { return; }
		self::$busy = true;
		update_option( 'sticky_posts', $out );
		self::$busy = false;
	}

	/** Lưu template tagDiv / trang dùng chung tiếng Việt: chữ của chúng dịch ở tầng hiển thị, phải quét lại để xếp dịch câu mới */
	public static function ui_source_saved( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || $post->post_status !== 'publish' ) { return; }
		$shared = $post->post_type === 'page' && DB_ML::post_lang( $post ) === DB_ML::SOURCE && DB_ML_Data::is_shared_page( $post );
		if ( $post->post_type === 'tdb_templates' || $shared ) { self::schedule_ui_rescan(); }
	}

	public static function schedule_ui_rescan() {
		if ( ! wp_next_scheduled( 'db_ml_ui_rescan' ) ) { wp_schedule_single_event( time() + 15, 'db_ml_ui_rescan' ); }
	}

	/** Như "wp multilang ui-scan": chuỗi chưa có bản dịch được xếp hàng (chuỗi đã dịch giữ nguyên) */
	public static function ui_rescan() {
		$msgs = array_keys( DB_ML_UI::extract() );
		foreach ( DB_ML_Queue::targets() as $l ) {
			DB_ML_Queue::prime_strings( $msgs, $l );
			foreach ( $msgs as $m ) { DB_ML_Queue::string( $m, $l, DB_ML_UI::CTX ); }
		}
		update_option( 'db_ml_ui_ver', time(), false );
	}

	public static function author_bio( $bio, $user_id = 0 ) {
		if ( $user_id && get_user_meta( (int) $user_id, 'db_author_lang', true ) ) { return $bio; } // tác giả bút danh: tiểu sử viết sẵn bằng ngôn ngữ của họ
		if ( is_admin() || $bio === '' || DB_ML::current() === DB_ML::SOURCE || ! preg_match( DB_ML_UI::VI_RE, $bio ) ) { return $bio; }
		return DB_ML_Queue::string( $bio, DB_ML::current(), DB_ML_UI::CTX );
	}

	/** Meta chuyên mục/thẻ gốc đổi (robots, tuỳ chọn tagDiv…): chép sang bản dịch */
	public static function term_meta_changed( $meta_id, $term_id, $key ) {
		if ( self::$busy || DB_ML_Terms::$busy || in_array( $key, self::TERM_SKIP, true ) ) { return; }
		$t = get_term( (int) $term_id );
		if ( ! $t || is_wp_error( $t ) || ! in_array( $t->taxonomy, DB_ML::taxonomies(), true ) || ! DB_ML::is_source_term( $term_id ) ) { return; }
		self::later_term( $term_id );
	}

	public static function sync_term_meta( $term_id ) {
		if ( ! DB_ML::is_source_term( $term_id ) ) { return; }
		$src = get_term_meta( $term_id );
		self::$busy = true;
		foreach ( DB_ML::term_translations( $term_id ) as $l => $id ) {
			if ( $id === (int) $term_id ) { continue; }
			foreach ( $src as $k => $vals ) {
				if ( in_array( $k, self::TERM_SKIP, true ) ) { continue; }
				$cur = get_term_meta( $id, $k );
				$want = array_map( 'maybe_unserialize', $vals );
				if ( $cur == $want ) { continue; }
				delete_term_meta( $id, $k );
				foreach ( $want as $v ) { add_term_meta( $id, $k, $v ); }
			}
			foreach ( array_keys( get_term_meta( $id ) ) as $k ) {
				if ( ! isset( $src[ $k ] ) && ! in_array( $k, self::TERM_SKIP, true ) && strpos( $k, '_db_tr' ) !== 0 ) { delete_term_meta( $id, $k ); }
			}
		}
		self::$busy = false;
	}

	public static function term_saved( $term_id, $tt_id, $taxonomy ) {
		if ( self::$busy || DB_ML_Terms::$busy || ! in_array( $taxonomy, DB_ML::taxonomies(), true ) ) { return; }
		if ( ! DB_ML::is_source_term( $term_id ) ) { return; }
		DB_ML_Terms::sync_parent( $term_id );
		self::later_term( $term_id ); // meta không dịch (robots, tuỳ chọn tagDiv…): chép ngay, không chờ dịch
		DB_ML_Queue::queue_term( $term_id );
		self::rush( 'term', $term_id );
	}

	public static function term_deleted( $term_id, $taxonomy ) {
		if ( DB_ML_Terms::$busy || ! in_array( $taxonomy, DB_ML::taxonomies(), true ) || ! DB_ML::is_source_term( $term_id ) ) { return; }
		DB_ML_Terms::$busy = true;
		foreach ( DB_ML::term_translations( $term_id ) as $l => $id ) {
			if ( $id !== (int) $term_id ) { wp_delete_term( $id, $taxonomy ); }
		}
		DB_ML_Terms::$busy = false;
		DB_ML_Queue::dequeue( 'term', $term_id );
	}
}
