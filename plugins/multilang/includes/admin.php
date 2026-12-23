<?php
/**
 * Admin: cột Ngôn ngữ / bản dịch, bộ lọc ngôn ngữ trên danh sách bài, hộp "Bản dịch" khi sửa bài.
 * Mặc định danh sách bài chỉ hiện bản gốc (bài viết: tiếng Anh; trang, nhân vật, tổ chức, quỹ: tiếng Việt).
 */
defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/admin-lang.php';

final class DB_ML_Admin {
	public static function init() {
		DB_ML_Admin_Lang::init(); // ngôn ngữ làm việc trong admin, trang "Ngôn ngữ" (cả REST của block editor)
		// Bài mới tạo ở bất kỳ đâu (CMS, `wp post create`, REST) đều nhận ngôn ngữ nếu chưa có (bài viết: tiếng Anh)
		add_action( 'save_post', array( __CLASS__, 'default_lang' ), 5, 2 );
		add_action( 'created_term', array( __CLASS__, 'term_default_lang' ), 5, 3 ); // cả REST: thẻ tạo trong block editor
		if ( ! is_admin() ) { return; }
		foreach ( DB_ML::post_types() as $pt ) {
			add_filter( "manage_{$pt}_posts_columns", array( __CLASS__, 'columns' ) );
			add_action( "manage_{$pt}_posts_custom_column", array( __CLASS__, 'column' ), 10, 2 );
		}
		add_action( 'restrict_manage_posts', array( __CLASS__, 'filter' ) );
		// Số bài ở dòng All / Mine / Published / Drafts / Trash / Pillar Content: đếm theo ngôn ngữ đang lọc
		add_filter( 'wp_count_posts', array( __CLASS__, 'count_posts' ), 10, 3 );
		foreach ( DB_ML::post_types() as $pt ) {
			add_filter( "views_edit-{$pt}", array( __CLASS__, 'views' ), 99 );
		}
		// Thư viện Media: chỉ ảnh của ngôn ngữ đang chọn (ảnh gốc = tiếng Việt; bản ảnh theo ngôn ngữ có meta _db_img_lang)
		add_action( 'pre_get_posts', array( __CLASS__, 'media_list' ) );
		add_filter( 'ajax_query_attachments_args', array( __CLASS__, 'media_ajax' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'metabox' ) );
		add_action( 'save_post', array( __CLASS__, 'save_lock' ), 10, 2 );
	}

	public static function columns( $c ) {
		$c['db_lang'] = 'Bản dịch';
		return $c;
	}

	public static function column( $col, $id ) {
		if ( $col !== 'db_lang' ) { return; }
		$tr = DB_ML::post_translations( $id );
		$out = array();
		// Ngôn ngữ đang tạm dừng dịch (trang Ngôn ngữ) không hiện ở cột này
		static $paused = null;
		if ( $paused === null ) { $paused = class_exists( 'DB_ML_Queue' ) ? DB_ML_Queue::paused() : array(); }
		foreach ( DB_ML::codes() as $l ) {
			if ( in_array( $l, $paused, true ) ) { continue; }
			if ( isset( $tr[ $l ] ) ) {
				$st = get_post_status( $tr[ $l ] );
				$out[] = sprintf( '<a href="%s" title="%s" style="font-weight:%s;%s">%s</a>', esc_url( get_edit_post_link( $tr[ $l ] ) ),
					esc_attr( $st ), $tr[ $l ] === (int) $id ? '700' : '400', $st === 'publish' ? '' : 'opacity:.5', strtoupper( $l ) );
			} else {
				$out[] = '<span style="opacity:.25">' . strtoupper( $l ) . '</span>';
			}
		}
		echo implode( ' ', $out ); // phpcs:ignore
	}

	public static function filter( $post_type ) {
		if ( ! in_array( $post_type, DB_ML::post_types(), true ) && $post_type !== 'attachment' ) { return; }
		$cur = isset( $_GET['db_lang'] ) ? sanitize_key( $_GET['db_lang'] ) : DB_ML_Admin_Lang::get( $post_type ); // phpcs:ignore
		echo '<select name="db_lang"><option value="all"' . selected( $cur, 'all', false ) . '>Mọi ngôn ngữ</option>';
		foreach ( DB_ML::languages() as $l => $i ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $l ), selected( $cur, $l, false ), esc_html( $i['native'] ) );
		}
		echo '</select>';
	}

	/** Ngôn ngữ đang chọn cho thư viện Media (ô lọc, rồi thanh admin); null = mọi ngôn ngữ. */
	private static function media_lang() {
		$l = isset( $_REQUEST['db_lang'] ) ? sanitize_key( $_REQUEST['db_lang'] ) : DB_ML_Admin_Lang::get(); // phpcs:ignore
		if ( $l === 'all' ) { return null; }
		return DB_ML::is_valid( $l ) ? $l : DB_ML::SOURCE;
	}

	/** Điều kiện meta: ảnh gốc không có _db_img_lang (tiếng Việt dùng, ảnh mới tải lên cho bài tiếng Anh cũng vậy), bản theo ngôn ngữ có _db_img_lang = mã. */
	private static function media_meta( $l ) {
		if ( $l === 'en' ) {
			return array( 'relation' => 'OR', array( 'key' => DB_ML_Media::M_LANG, 'compare' => 'NOT EXISTS' ), array( 'key' => DB_ML_Media::M_LANG, 'value' => $l ) );
		}
		return $l === DB_ML::SOURCE
			? array( 'key' => DB_ML_Media::M_LANG, 'compare' => 'NOT EXISTS' )
			: array( 'key' => DB_ML_Media::M_LANG, 'value' => $l );
	}

	public static function media_list( $q ) {
		if ( ! $q->is_main_query() || ( $GLOBALS['pagenow'] ?? '' ) !== 'upload.php' || ! ( $l = self::media_lang() ) ) { return; }
		$mq   = (array) $q->get( 'meta_query' );
		$mq[] = self::media_meta( $l );
		$q->set( 'meta_query', $mq );
	}

	public static function media_ajax( $args ) {
		if ( ! ( $l = self::media_lang() ) ) { return $args; }
		$args['meta_query']   = (array) ( $args['meta_query'] ?? array() );
		$args['meta_query'][] = self::media_meta( $l );
		return $args;
	}

	/** Ngôn ngữ danh sách bài đang lọc (giống DB_ML_Query::lang_for), null = mọi ngôn ngữ / không phải trang danh sách. */
	private static function list_lang( $post_type ) {
		if ( ( $GLOBALS['pagenow'] ?? '' ) !== 'edit.php' || ! in_array( $post_type, DB_ML::post_types(), true ) ) { return null; }
		$l = isset( $_GET['db_lang'] ) ? sanitize_key( $_GET['db_lang'] ) : DB_ML_Admin_Lang::get( $post_type ); // phpcs:ignore
		if ( $l === 'all' ) { return null; }
		return DB_ML::is_valid( $l ) ? $l : DB_ML::SOURCE;
	}

	/** Điều kiện SQL "bài thuộc ngôn ngữ $l" trên cột ID của bảng posts. */
	private static function lang_sql( $l ) {
		global $wpdb;
		$tt = (int) DB_ML::lang_tt_id( $l );
		return $tt ? " AND ID IN (SELECT object_id FROM {$wpdb->term_relationships} WHERE term_taxonomy_id = $tt)" : '';
	}

	public static function count_posts( $counts, $type, $perm ) {
		$l = self::list_lang( $type );
		if ( ! $l || ! ( $in = self::lang_sql( $l ) ) ) { return $counts; }
		global $wpdb;
		$sql = "SELECT post_status, COUNT(*) AS n FROM {$wpdb->posts} WHERE post_type = %s" . $in;
		if ( $perm === 'readable' && is_user_logged_in() ) { // như wp_count_posts(): bài riêng tư của người khác chỉ đếm khi có quyền xem
			$o = get_post_type_object( $type );
			if ( $o && ! current_user_can( $o->cap->read_private_posts ) ) {
				$sql .= $wpdb->prepare( " AND (post_status != 'private' OR post_author = %d)", get_current_user_id() );
			}
		}
		$rows = $wpdb->get_results( $wpdb->prepare( $sql . ' GROUP BY post_status', $type ), ARRAY_A ); // phpcs:ignore
		$out = array_fill_keys( get_post_stati(), 0 );
		foreach ( $rows as $r ) { $out[ $r['post_status'] ] = (int) $r['n']; }
		return (object) $out;
	}

	/** "Mine" và "Pillar Content" tự đếm bằng truy vấn riêng (không qua wp_count_posts): đếm lại theo ngôn ngữ; link giữ bộ lọc ngôn ngữ. */
	public static function views( $views ) {
		global $wpdb, $typenow;
		$l = self::list_lang( $typenow );
		if ( ! $l || ! ( $in = self::lang_sql( $l ) ) ) { return $views; }
		$set = function ( $key, $n ) use ( &$views ) {
			if ( isset( $views[ $key ] ) ) {
				$views[ $key ] = preg_replace( '~<span class="count">\([^)]*\)</span>~', '<span class="count">(' . number_format_i18n( $n ) . ')</span>', $views[ $key ], 1 );
			}
		};
		if ( isset( $views['mine'] ) ) {
			$skip = "'" . implode( "','", array_map( 'esc_sql', array_merge( get_post_stati( array( 'show_in_admin_all_list' => false ) ), array( 'trash' ) ) ) ) . "'";
			$mine = (int) $wpdb->get_var( $wpdb->prepare( // phpcs:ignore
				"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_author = %d AND post_status NOT IN ($skip)" . $in,
				$typenow, get_current_user_id() ) );
			if ( $mine ) { $set( 'mine', $mine ); } else { unset( $views['mine'] ); } // như WordPress: không có bài của mình thì ẩn "Mine"
		}
		if ( isset( $views['pillar_content'] ) ) {
			$set( 'pillar_content', (int) $wpdb->get_var( $wpdb->prepare( // phpcs:ignore
				"SELECT COUNT(DISTINCT ID) FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = 'rank_math_pillar_content' AND m.meta_value = 'on'
				 WHERE p.post_type = %s AND p.post_status NOT IN ('trash','auto-draft')" . str_replace( ' ID IN', ' p.ID IN', $in ), $typenow ) ) );
		}
		if ( isset( $_GET['db_lang'] ) ) { // phpcs:ignore -- chọn ngôn ngữ bằng ô lọc: các link trạng thái giữ ngôn ngữ đó
			foreach ( $views as $k => $v ) {
				$views[ $k ] = preg_replace_callback( '~href="([^"]+)"~', function ( $m ) use ( $l ) {
					return 'href="' . esc_url( add_query_arg( 'db_lang', $l, html_entity_decode( $m[1] ) ) ) . '"';
				}, $v, 1 );
			}
		}
		return $views;
	}

	public static function metabox() {
		foreach ( DB_ML::post_types() as $pt ) {
			add_meta_box( 'db-ml', 'Bản dịch', array( __CLASS__, 'render_box' ), $pt, 'side', 'high' );
		}
	}

	public static function render_box( $post ) {
		$lang = DB_ML::post_lang( $post );
		$tr = DB_ML::post_translations( $post );
		echo '<p>Ngôn ngữ bài này: <strong>' . esc_html( DB_ML::languages()[ $lang ]['native'] ?? $lang ) . '</strong></p>';
		if ( ! DB_ML::is_source_post( $post ) ) {
			$src = DB_ML::source_id( $post );
			$from = DB_ML::languages()[ DB_ML::source_lang( $post ) ]['native'] ?? '';
			echo '<p>Đây là bản dịch tự động. Hãy sửa bài gốc (' . esc_html( $from ) . ')' . ( $src ? ': <a href="' . esc_url( get_edit_post_link( $src ) ) . '">mở bài gốc</a>' : '' ) . '.</p>';
			wp_nonce_field( 'db_ml_lock', 'db_ml_lock_nonce' );
			printf( '<p><label><input type="checkbox" name="db_ml_locked" value="1"%s> Khoá bản dịch (giữ bản đã sửa tay, không dịch lại khi bài gốc đổi)</label></p>',
				checked( (bool) get_post_meta( $post->ID, '_db_tr_locked', true ), true, false ) );
		} else {
			global $wpdb;
			$jobs = $wpdb->get_results( $wpdb->prepare( "SELECT lang, status, error FROM " . DB_ML_Queue::table() . " WHERE obj_type='post' AND obj_id=%d AND status <> 'done'", $post->ID ), OBJECT_K );
			if ( $jobs ) {
				$names = array( 'pending' => 'chờ dịch', 'claimed' => 'đang dịch', 'failed' => 'lỗi' );
				echo '<p style="color:#996800">Đang xếp hàng dịch: ';
				$p = array();
				foreach ( $jobs as $l => $j ) { $p[] = strtoupper( $l ) . ' ' . ( $names[ $j->status ] ?? $j->status ) . ( $j->status === 'failed' ? ' (' . esc_html( wp_trim_words( $j->error, 12 ) ) . ')' : '' ); }
				echo esc_html( implode( ', ', $p ) ) . '</p>';
			}
		}
		echo '<ul style="margin:0">';
		foreach ( DB_ML::languages() as $l => $i ) {
			if ( $l === $lang ) { continue; }
			if ( isset( $tr[ $l ] ) ) {
				printf( '<li>%s: <a href="%s">sửa</a> · <a href="%s" target="_blank">xem</a> <em>(%s)</em></li>', esc_html( $i['native'] ),
					esc_url( get_edit_post_link( $tr[ $l ] ) ), esc_url( get_permalink( $tr[ $l ] ) ), esc_html( get_post_status( $tr[ $l ] ) ) );
			} else {
				printf( '<li>%s: <span style="opacity:.6">chưa có</span></li>', esc_html( $i['native'] ) );
			}
		}
		echo '</ul>';
	}

	public static function save_lock( $post_id, $post ) {
		if ( ! isset( $_POST['db_ml_lock_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['db_ml_lock_nonce'] ), 'db_ml_lock' ) || ! current_user_can( 'edit_post', $post_id ) ) { return; } // phpcs:ignore
		empty( $_POST['db_ml_locked'] ) ? delete_post_meta( $post_id, '_db_tr_locked' ) : update_post_meta( $post_id, '_db_tr_locked', 1 );
	}

	/**
	 * Bài mới tạo: bài viết mặc định tiếng Anh, loại khác tiếng Việt; là gốc của nhóm bản dịch.
	 * Bài chưa từng có bản dịch mà chữ viết rõ ràng là tiếng kia (viết bài tiếng Việt vào ô bài mới): sửa lại ngôn ngữ.
	 */
	public static function default_lang( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) || ! in_array( $post->post_type, DB_ML::post_types(), true ) ) { return; }
		if ( DB_ML_Sync::$pending_lang !== null ) { return; } // bản dịch đang tạo tự gắn ngôn ngữ riêng
		if ( ! wp_get_object_terms( $post_id, DB_ML::TAX, array( 'fields' => 'ids' ) ) ) {
			DB_ML::set_post_lang( $post_id, DB_ML::new_lang( $post->post_type ) );
		}
		if ( ! in_array( $post->post_type, DB_ML::EN_TYPES, true ) || in_array( $post->post_status, array( 'auto-draft', 'trash' ), true ) || get_post_meta( $post_id, DB_ML::M_GROUP, true ) ) { return; }
		// Bản nháp của Theo dõi tin có khối tham khảo tiếng Anh lẫn tiếng Việt: không đoán
		if ( strpos( $post->post_content, 'db-ref-en' ) !== false ) { return; }
		$is = DB_ML::guess_lang( $post->post_title . "\n" . $post->post_content );
		if ( $is !== '' && $is !== DB_ML::post_lang( $post_id ) && in_array( DB_ML::post_lang( $post_id ), array( 'en', DB_ML::SOURCE ), true ) ) {
			DB_ML_Queue::dequeue( 'post', (int) $post_id );
			DB_ML::set_post_lang( $post_id, $is );
		}
	}

	/** Tiếng của chuyên mục/thẻ mới: theo bài đang soạn hoặc trang chuyên mục đang mở; tên có dấu tiếng Việt là tiếng Việt */
	private static function new_term_lang( $term_id, $taxonomy ) {
		if ( ! in_array( $taxonomy, array( 'category', 'post_tag' ), true ) || DB_ML_Terms::$busy ) { return DB_ML::SOURCE; }
		$t = get_term( (int) $term_id );
		if ( ! $t || is_wp_error( $t ) || preg_match( DB_ML_UI::VI_RE, $t->name . ' ' . $t->description ) ) { return DB_ML::SOURCE; }
		return DB_ML_Admin_Lang::editing_lang() === 'en' ? 'en' : DB_ML::SOURCE;
	}

	public static function term_default_lang( $term_id, $tt_id, $taxonomy ) {
		if ( in_array( $taxonomy, DB_ML::taxonomies(), true ) && ! get_term_meta( $term_id, DB_ML::M_LANG, true ) ) {
			add_term_meta( $term_id, DB_ML::M_LANG, self::new_term_lang( $term_id, $taxonomy ), true );
		}
	}
}
