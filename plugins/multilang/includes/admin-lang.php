<?php
/**
 * Ngôn ngữ làm việc trong trang quản trị (giống Polylang/WPML):
 *   - Thanh admin: nút chọn ngôn ngữ (vi/en/zh/ko/ja hoặc tất cả), lưu theo từng tài khoản (user meta db_admin_lang).
 *   - Danh sách bài (bài viết, trang, nhân vật, tổ chức, quỹ) và danh sách chuyên mục/thẻ chỉ hiện ngôn ngữ đã chọn.
 *     Hộp chọn chuyên mục khi sửa bài (block editor gọi REST) theo ngôn ngữ của chính bài đó; bài viết mới là tiếng Anh, loại khác tiếng Việt.
 *   - Trang "Ngôn ngữ": độ phủ bản dịch từng loại nội dung, trạng thái từng bài gốc, xếp dịch lại.
 * Coin/sàn/RWA/cổ phiếu là bài dùng chung cho mọi ngôn ngữ (bản dịch nằm ở bảng db_tr_data), không lọc ở đây.
 */
defined( 'ABSPATH' ) || exit;

final class DB_ML_Admin_Lang {
	const META = 'db_admin_lang';
	const SLUG = 'db-languages';
	/** Menu trái khi làm việc ở ngôn ngữ khác tiếng Anh, tiếng Việt: chỉ các mục có nội dung theo ngôn ngữ + Media + Liên kết nội bộ */
	const MENU_OTHER = array(
		'edit.php',                     // Tin tức
		'edit.php?post_type=person',    // Nhân vật
		'edit.php?post_type=org',       // Tổ chức
		'edit.php?post_type=fund',      // Quỹ đầu tư
		'edit.php?post_type=knowledge', // Kiến thức
		'edit.php?post_type=coin',      // Tiền điện tử
		'edit.php?post_type=exchange',  // Sàn giao dịch
		'edit.php?post_type=rwa',       // Token hóa
		'upload.php',                   // Media
		'db-auto-links',                // Liên kết nội bộ
	);

	public static function init() {
		// REST (block editor) không phải is_admin(): móc riêng
		foreach ( DB_ML::taxonomies() as $tax ) {
			add_filter( "rest_{$tax}_query", array( __CLASS__, 'rest_terms' ), 10, 2 );
		}
		if ( ! is_admin() ) { add_action( 'wp_before_admin_bar_render', array( __CLASS__, 'tdc_bar' ), 999 ); return; } // tagDiv thêm nút ở wp_before_admin_bar_render (ưu tiên 10)
		add_action( 'admin_bar_menu', array( __CLASS__, 'bar' ), 85 );
		add_action( 'admin_init', array( __CLASS__, 'tdc_prev_url' ), 0 );
		add_action( 'admin_init', array( __CLASS__, 'switch_lang' ) );
		add_action( 'admin_init', array( __CLASS__, 'actions' ) );
		add_action( 'admin_post_db_ml_open', array( __CLASS__, 'save_open' ) );
		add_action( 'admin_post_db_ml_translate', array( __CLASS__, 'save_translate' ) );
		add_filter( 'get_terms_args', array( __CLASS__, 'terms_args' ), 10, 2 );
		add_action( 'pre_get_posts', array( __CLASS__, 'menu_posts' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_menu', array( __CLASS__, 'trim_menu' ), PHP_INT_MAX );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'admin_head', array( __CLASS__, 'css' ) );
	}

	/** Ngôn ngữ làm việc của người dùng hiện tại: mã ngôn ngữ hoặc 'all'. Chưa chọn: tiếng gốc của loại bài $type (bài viết: tiếng Anh) */
	public static function get( $type = 'post' ) {
		$def = DB_ML::new_lang( $type );
		if ( ! function_exists( 'get_current_user_id' ) || ! get_current_user_id() ) { return $def; }
		$l = (string) get_user_meta( get_current_user_id(), self::META, true );
		return ( $l === 'all' || DB_ML::is_valid( $l ) ) ? $l : $def;
	}

	private static function name( $l ) {
		return $l === 'all' ? 'Tất cả ngôn ngữ' : ( DB_ML::languages()[ $l ]['native'] ?? strtoupper( $l ) );
	}

	private static function current_url() {
		$u = set_url_scheme( 'http://' . ( $_SERVER['HTTP_HOST'] ?? '' ) . ( $_SERVER['REQUEST_URI'] ?? '/' ) ); // phpcs:ignore
		return remove_query_arg( array( 'db_admin_lang', '_wpnonce', 'db_lang', 'paged', 'db_done' ), $u );
	}

	/* ------------------------------------------------------------------ thanh admin */

	public static function bar( $bar ) {
		if ( ! is_admin() || ! current_user_can( 'edit_posts' ) ) { return; }
		$cur = self::get();
		$bar->add_node( array(
			'id'    => 'db-admin-lang',
			'title' => '<span class="ab-icon"></span><span class="ab-label">' . esc_html( self::name( $cur ) ) . '</span>',
			'href'  => admin_url( 'admin.php?page=' . self::SLUG ),
			'meta'  => array( 'title' => 'Ngôn ngữ nội dung đang xem trong trang quản trị' ),
		) );
		$base = self::current_url();
		foreach ( array_merge( DB_ML::codes(), array( 'all' ) ) as $l ) {
			$bar->add_node( array(
				'parent' => 'db-admin-lang',
				'id'     => 'db-admin-lang-' . $l,
				'title'  => ( $l === $cur ? '✓ ' : '<span class="db-al-sp"></span>' ) . esc_html( self::name( $l ) ) . ( $l === 'en' ? ' <span class="db-al-src">bản gốc</span>' : '' ),
				'href'   => wp_nonce_url( add_query_arg( 'db_admin_lang', $l, $base ), 'db_admin_lang' ),
			) );
		}
		$bar->add_node( array( 'parent' => 'db-admin-lang', 'id' => 'db-admin-lang-manage', 'title' => 'Quản lý bản dịch →', 'href' => admin_url( 'admin.php?page=' . self::SLUG ) ) );
	}

	public static function switch_lang() {
		if ( ! isset( $_GET['db_admin_lang'] ) ) { return; } // phpcs:ignore
		check_admin_referer( 'db_admin_lang' );
		$l = sanitize_key( wp_unslash( $_GET['db_admin_lang'] ) ); // phpcs:ignore
		if ( $l === 'all' || DB_ML::is_valid( $l ) ) { update_user_meta( get_current_user_id(), self::META, $l ); }
		$to = self::current_url();
		// Đang sửa một bài: chuyển sang bản cùng nội dung ở ngôn ngữ vừa chọn (nếu có)
		if ( DB_ML::is_valid( $l ) && ( $GLOBALS['pagenow'] ?? '' ) === 'post.php' && ! empty( $_GET['post'] ) ) { // phpcs:ignore
			$t = DB_ML::post_translation( (int) $_GET['post'], $l ); // phpcs:ignore
			if ( $t ) { $to = get_edit_post_link( $t, 'url' ); }
		}
		wp_safe_redirect( $to );
		exit;
	}

	/* ------------------------------------------------------------------ tagDiv Composer: quay về đúng ngôn ngữ
	 * tagDiv ghi trang để quay về khi đóng Composer (prev_url) từ $_SERVER['REQUEST_URI'], mà định tuyến đã bỏ mã ngôn ngữ
	 * (/fr/contact -> /contact): đóng Composer thì mở /contact và bị chuyển sang ngôn ngữ mặc định. */

	/** Ngoài site: nút "Edit with TagDiv Composer" (và các nút có prev_url) trên thanh admin dùng URL gốc có mã ngôn ngữ */
	public static function tdc_bar() {
		global $wp_admin_bar; $bar = $wp_admin_bar;
		if ( ! is_object( $bar ) ) { return; }
		$uri = (string) DB_ML_Routing::$original_uri;
		if ( $uri === '' ) { return; }
		$prev = rawurlencode( '//' . ( $_SERVER['HTTP_HOST'] ?? '' ) . $uri ); // phpcs:ignore
		foreach ( (array) $bar->get_nodes() as $n ) {
			if ( empty( $n->href ) || strpos( $n->href, 'td_action=tdc' ) === false || strpos( $n->href, 'prev_url=' ) === false ) { continue; }
			$bar->add_node( array( 'id' => $n->id, 'href' => preg_replace( '/([?&]prev_url=)[^&#]*/', '${1}' . $prev, $n->href ) ) );
		}
	}

	/** Trang soạn Composer mở từ chỗ khác (khối popup…): prev_url ngoài site thiếu mã ngôn ngữ -> thêm mã ngôn ngữ của trang đang soạn */
	public static function tdc_prev_url() {
		if ( ( $GLOBALS['pagenow'] ?? '' ) !== 'post.php' || ( $_GET['td_action'] ?? '' ) !== 'tdc' || empty( $_GET['prev_url'] ) ) { return; } // phpcs:ignore
		$u = (string) wp_unslash( $_GET['prev_url'] ); // phpcs:ignore
		$p = wp_parse_url( $u );
		if ( ! $p || ( $p['host'] ?? '' ) !== wp_parse_url( home_url(), PHP_URL_HOST ) ) { return; }
		$path = (string) ( $p['path'] ?? '/' );
		if ( preg_match( '#^/(wp-admin|wp-login\.php)#', $path ) ) { return; }
		// Mẫu chung (coin, sàn, token hoá…: tdb_templates không thuộc ngôn ngữ nào): khung xem trước của Composer dựng link
		// theo ngôn ngữ hiện tại, mặc định là en -> trang đang xem tiếng Việt lại mở bản tiếng Anh. Dùng ngôn ngữ của trang đang xem.
		if ( preg_match( '#^/(' . implode( '|', array_map( 'preg_quote', DB_ML::codes() ) ) . ')(/|$)#', $path, $m ) ) { self::tdc_link_lang( $m[1] ); return; }
		$l = DB_ML::post_lang( (int) ( $_GET['post_id'] ?? 0 ) ); // phpcs:ignore
		if ( ! DB_ML::is_valid( (string) $l ) ) { $l = DB_ML::is_valid( $_COOKIE['db_lang'] ?? '' ) ? $_COOKIE['db_lang'] : DB_ML::default_lang(); }
		self::tdc_link_lang( $l );
		$fixed = DB_ML_Links::url_for( $path . ( isset( $p['query'] ) ? '?' . $p['query'] : '' ), $l );
		$_GET['prev_url'] = $_REQUEST['prev_url'] = wp_slash( preg_replace( '#^https?:#', '', $fixed ) );
	}

	/** Link khung xem trước của mẫu tagDiv (tdb_templates) mang mã ngôn ngữ $l. Trong admin link không có mã ngôn ngữ,
	 * trình duyệt mở /tdb_templates/… rồi bị chuyển sang ngôn ngữ mặc định (en). */
	private static function tdc_link_lang( $l ) {
		DB_ML::$current = $l;
		add_filter( 'post_type_link', static function ( $link, $post ) use ( $l ) {
			return ( $post instanceof WP_Post && $post->post_type === 'tdb_templates' ) ? DB_ML_Links::add_prefix( $link, $l ) : $link;
		}, 30, 2 );
	}

	/* ------------------------------------------------------------------ lọc theo ngôn ngữ */

	/** Ngôn ngữ cần lọc cho màn hình đang mở: bài đang sửa theo ngôn ngữ của nó, bài mới theo loại bài, còn lại theo lựa chọn */
	private static function context_lang( $post_id = 0 ) {
		if ( $post_id && in_array( get_post_type( $post_id ), DB_ML::post_types(), true ) ) {
			// tagDiv dựng danh sách chuyên mục lúc nạp theme, trước init: taxonomy ngôn ngữ chưa đăng ký -> đọc thẳng bằng SQL
			if ( ! taxonomy_exists( DB_ML::TAX ) ) {
				global $wpdb;
				$slug = $wpdb->get_var( $wpdb->prepare(
					"SELECT t.slug FROM {$wpdb->term_relationships} r JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = r.term_taxonomy_id AND tt.taxonomy = %s
					 JOIN {$wpdb->terms} t ON t.term_id = tt.term_id WHERE r.object_id = %d LIMIT 1", DB_ML::TAX, (int) $post_id ) );
				return DB_ML::is_valid( (string) $slug ) ? (string) $slug : DB_ML::SOURCE;
			}
			return DB_ML::post_lang( $post_id );
		}
		return self::get();
	}

	/** Chuyên mục/thẻ trong admin (trang danh sách, ô lọc, hộp chuyên mục kiểu cũ) */
	public static function terms_args( $args, $taxonomies ) {
		if ( isset( $args['db_lang'] ) || ! array_intersect( (array) $taxonomies, DB_ML::taxonomies() ) ) { return $args; }
		foreach ( array( 'include', 'object_ids', 'slug', 'name', 'term_taxonomy_id' ) as $k ) {
			if ( ! empty( $args[ $k ] ) ) { return $args; } // tra cứu cụ thể (get_term_by, chuyên mục của một bài…): không lọc
		}
		$page = $GLOBALS['pagenow'] ?? '';
		if ( self::on_menus() ) {
			$l = self::get(); // Giao diện > Menus: chỉ chuyên mục/thẻ của ngôn ngữ đang làm việc
		} elseif ( wp_doing_ajax() ) {
			// tagDiv Composer nạp dữ liệu khối qua AJAX từ trang soạn (Referer: post.php?post_id=…&td_action=tdc)
			parse_str( (string) wp_parse_url( (string) wp_get_raw_referer(), PHP_URL_QUERY ), $q );
			if ( ( $q['td_action'] ?? '' ) !== 'tdc' ) { return $args; }
			$l = self::context_lang( (int) ( $q['post_id'] ?? $q['post'] ?? 0 ) );
		} else {
			if ( ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) !== 'GET' || ! in_array( $page, array( 'edit-tags.php', 'edit.php', 'post.php', 'post-new.php' ), true ) ) { return $args; }
			// post.php?post=… (trình soạn WordPress) hoặc post.php?post_id=…&td_action=tdc (tagDiv Composer: danh sách chuyên mục của khối)
			$pid = $page === 'post.php' ? (int) ( $_GET['post'] ?? $_GET['post_id'] ?? 0 ) : 0; // phpcs:ignore
			$pt = sanitize_key( $_GET['post_type'] ?? 'post' ) ?: 'post'; // phpcs:ignore
			$l = $page === 'post-new.php' ? DB_ML::new_lang( $pt ) : ( $pid ? self::context_lang( $pid ) : self::get( $pt ) );
		}
		if ( $l !== 'all' ) { $args['db_lang'] = $l; }
		return $args;
	}

	/**
	 * Trang Giao diện > Menus: lúc mở trang (GET nav-menus.php) và AJAX của các hộp bên trái (phân trang "Xem tất cả",
	 * tìm kiếm, mở thêm hộp) — các AJAX này gửi từ nav-menus.php (Referer). Lưu menu (POST) không lọc.
	 */
	private static function on_menus() {
		if ( wp_doing_ajax() ) {
			$a = (string) ( $_REQUEST['action'] ?? '' ); // phpcs:ignore
			return in_array( $a, array( 'menu-quick-search', 'menu-get-metabox' ), true ) && strpos( (string) wp_get_raw_referer(), 'nav-menus.php' ) !== false;
		}
		return ( $GLOBALS['pagenow'] ?? '' ) === 'nav-menus.php' && ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) === 'GET';
	}
	/** Hộp "Tin tức", "Nhân vật"… trong Menus: chỉ bài của ngôn ngữ đang làm việc (bài chưa gắn ngôn ngữ = tiếng Việt). */
	public static function menu_posts( $q ) {
		if ( ! self::on_menus() || $q->get( 'db_lang' ) ) { return; }
		$l = self::get();
		$pt = (array) ( $q->get( 'post_type' ) ?: 'post' );
		if ( $l === 'all' || ! DB_ML::is_valid( $l ) || ! array_intersect( $pt, DB_ML::post_types() ) ) { return; }
		$tq = (array) $q->get( 'tax_query' );
		$tq[] = $l === DB_ML::SOURCE
			? array( 'taxonomy' => DB_ML::TAX, 'field' => 'slug', 'terms' => array_values( array_diff( DB_ML::codes(), array( DB_ML::SOURCE ) ) ), 'operator' => 'NOT IN' )
			: array( 'taxonomy' => DB_ML::TAX, 'field' => 'slug', 'terms' => array( $l ) );
		$q->set( 'tax_query', $tq );
	}

	/** Ngôn ngữ của màn hình đang gửi yêu cầu này (đọc từ Referer): bài đang soạn, hoặc trang chuyên mục/thẻ. '' = không rõ (cron, CLI) */
	public static function editing_lang() {
		$ref = (string) wp_get_raw_referer();
		if ( strpos( $ref, '/wp-admin/' ) === false ) { return ''; }
		$path = (string) wp_parse_url( $ref, PHP_URL_PATH );
		parse_str( (string) wp_parse_url( $ref, PHP_URL_QUERY ), $q );
		$pt = sanitize_key( $q['post_type'] ?? 'post' ) ?: 'post';
		if ( substr( $path, -12 ) === 'post-new.php' ) { return DB_ML::new_lang( $pt ); }
		if ( substr( $path, -8 ) === 'post.php' ) { return (string) self::context_lang( (int) ( $q['post'] ?? $q['post_id'] ?? 0 ) ); }
		return self::get( $pt );
	}

	/** Block editor lấy chuyên mục/thẻ qua REST: lọc theo bài đang sửa (đọc từ Referer) */
	public static function rest_terms( $args, $request ) {
		if ( ! empty( $args['include'] ) || ! empty( $args['slug'] ) || ! current_user_can( 'edit_posts' ) ) { return $args; }
		$ref = (string) wp_get_raw_referer();
		if ( strpos( $ref, '/wp-admin/' ) === false ) { return $args; }
		$path = (string) wp_parse_url( $ref, PHP_URL_PATH );
		parse_str( (string) wp_parse_url( $ref, PHP_URL_QUERY ), $q );
		if ( substr( $path, -12 ) === 'post-new.php' ) {
			$l = DB_ML::new_lang( sanitize_key( $q['post_type'] ?? 'post' ) ?: 'post' );
		} else {
			$l = self::context_lang( substr( $path, -8 ) === 'post.php' ? (int) ( $q['post'] ?? 0 ) : 0 );
		}
		if ( $l !== 'all' ) { $args['db_lang'] = $l; }
		return $args;
	}

	public static function notice() {
		$s = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $s ) { return; }
		$ml = ( $s->base === 'edit' && in_array( $s->post_type, DB_ML::post_types(), true ) ) || ( $s->base === 'edit-tags' && in_array( $s->taxonomy, DB_ML::taxonomies(), true ) );
		if ( ! $ml ) { return; }
		$l = isset( $_GET['db_lang'] ) ? sanitize_key( $_GET['db_lang'] ) : self::get( $s->post_type ?: 'post' ); // phpcs:ignore
		// Chuyên mục/thẻ gốc vẫn là tiếng Việt; bài viết gốc là tiếng Anh
		$main = $s->base === 'edit-tags' ? DB_ML::SOURCE : DB_ML::new_lang( $s->post_type );
		if ( $l === $main ) { return; }
		$back = wp_nonce_url( add_query_arg( 'db_admin_lang', $main, self::current_url() ), 'db_admin_lang' );
		if ( $l === 'all' ) {
			echo '<div class="notice notice-info"><p>Đang xem <strong>tất cả ngôn ngữ</strong>. <a href="' . esc_url( $back ) . '">Chỉ xem ' . esc_html( self::name( $main ) ) . '</a></p></div>';
			return;
		}
		echo '<div class="notice notice-info"><p>Đang xem nội dung <strong>' . esc_html( self::name( $l ) ) . '</strong>: phần lớn là bản dịch tự động từ ' . esc_html( self::name( $main ) ) . '. Muốn sửa nội dung, hãy sửa bản gốc (bản dịch sẽ được dịch lại). <a href="' . esc_url( $back ) . '">Về ' . esc_html( self::name( $main ) ) . '</a></p></div>';
	}

	/* ------------------------------------------------------------------ ngôn ngữ mở cho người đọc */

	/** % nội dung đã xuất bản có ở ngôn ngữ $l, tính theo số bài gốc (bài viết + trang + hồ sơ) */
	public static function coverage( $l ) {
		static $src = null;
		global $wpdb;
		$in = "'" . implode( "','", array_map( 'esc_sql', DB_ML::post_types() ) ) . "'";
		// Trang dùng chung (danh mục, lịch sự kiện, tài khoản…) không bao giờ có bản dịch: không tính
		$shared = DB_ML_SEO::shared_page_ids();
		$not = $shared ? ' AND p.ID NOT IN (' . implode( ',', array_map( 'intval', $shared ) ) . ')' : '';
		$count = function ( $lang ) use ( $wpdb, $in, $not ) {
			$tt = (int) DB_ML::lang_tt_id( $lang );
			return $tt ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} p JOIN {$wpdb->term_relationships} r ON r.object_id=p.ID AND r.term_taxonomy_id=%d WHERE p.post_status='publish' AND p.post_type IN ($in)$not", $tt ) ) : 0;
		};
		if ( $src === null ) { $src = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} p WHERE p.post_status='publish' AND p.post_type IN ($in)$not AND " . DB_ML::source_sql( 'p' ) ); }
		return $src ? min( 100, (int) floor( $count( $l ) * 100 / $src ) ) : 0;
	}

	/** Khung chọn ngôn ngữ mở (chỉ quản trị viên đổi được) */
	private static function open_box() {
		$can = current_user_can( 'manage_options' );
		if ( isset( $_GET['db_open'] ) ) { echo '<div class="notice notice-success is-dismissible"><p>Đã lưu danh sách ngôn ngữ mở và xoá cache.</p></div>'; } // phpcs:ignore
		echo '<h2>Ngôn ngữ mở cho người đọc</h2><p class="description">Ngôn ngữ chưa mở vẫn được máy dịch dần và xem được qua đường dẫn (để kiểm tra), nhưng không hiện trong bộ chọn ngôn ngữ, sitemap, hreflang, không được tự chuyển tới theo trình duyệt và gửi <code>noindex</code>. Nên mở khi bản dịch đạt khoảng 80% trở lên.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="db_ml_open">' . wp_nonce_field( 'db_ml_open', '_wpnonce', true, false );
		echo '<table class="widefat striped" style="max-width:640px"><thead><tr><th>Ngôn ngữ</th><th>Bài đã dịch</th><th>Mở</th></tr></thead><tbody>';
		foreach ( DB_ML::languages() as $l => $i ) {
			$fixed = $l === DB_ML::SOURCE || $l === DB_ML::default_lang();
			$pct = self::coverage( $l );
			printf( '<tr><td>%s <span class="db-dim">%s</span></td><td><span class="%s">%d%%</span></td><td><input type="checkbox" name="open[]" value="%s"%s%s>%s</td></tr>',
				esc_html( $i['native'] ), esc_html( $l ), $pct >= 80 ? 'db-full' : '', $pct, esc_attr( $l ), checked( DB_ML::is_open( $l ), true, false ),
				( $fixed || ! $can ) ? ' disabled' : '', $fixed ? ' <span class="db-dim">(luôn mở)</span>' : '' );
		}
		echo '</tbody></table>';
		if ( $can ) { submit_button( 'Lưu ngôn ngữ mở', 'secondary', 'submit', false ); }
		echo '</form>';
	}

	/** Khung chọn ngôn ngữ đang dịch: tạm dừng dịch để tiết kiệm máy / tiền API mà không ẩn bản dịch đã có */
	private static function translate_box() {
		$can = current_user_can( 'manage_options' );
		if ( isset( $_GET['db_tr'] ) ) { echo '<div class="notice notice-success is-dismissible"><p>Đã lưu ngôn ngữ đang dịch.</p></div>'; } // phpcs:ignore
		echo '<h2>Ngôn ngữ đang dịch</h2><p class="description">Bỏ chọn để tạm dừng dịch một ngôn ngữ: bài mới, bài sửa, chuyên mục, chữ giao diện và dữ liệu coin/sàn không được dịch sang ngôn ngữ đó nữa, việc đang chờ cũng không giao cho máy. Bản dịch đã có vẫn hiện trên site và vẫn được Google lập chỉ mục (nhưng không cập nhật khi sửa bài gốc). Chọn lại thì máy dịch tiếp; bài cũ cần dịch bù chạy bằng <code>wp multilang enqueue-all</code>. Tiếng Anh luôn được dịch.</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="db_ml_translate">' . wp_nonce_field( 'db_ml_translate', '_wpnonce', true, false );
		echo '<table class="widefat striped" style="max-width:640px"><thead><tr><th>Ngôn ngữ</th><th>Đang dịch</th></tr></thead><tbody>';
		$on = DB_ML_Queue::targets();
		$langs = DB_ML::languages();
		foreach ( DB_ML_Queue::TARGETS as $l ) {
			$fixed = $l === 'en';
			printf( '<tr><td>%s <span class="db-dim">%s</span></td><td><input type="checkbox" name="translate[]" value="%s"%s%s>%s</td></tr>',
				esc_html( $langs[ $l ]['native'] ?? $l ), esc_html( $l ), esc_attr( $l ), checked( in_array( $l, $on, true ), true, false ),
				( $fixed || ! $can ) ? ' disabled' : '', $fixed ? ' <span class="db-dim">(luôn dịch)</span>' : '' );
		}
		echo '</tbody></table>';
		if ( $can ) { submit_button( 'Lưu ngôn ngữ đang dịch', 'secondary', 'submit', false ); }
		echo '</form>';
	}

	public static function save_translate() {
		check_admin_referer( 'db_ml_translate' );
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Không đủ quyền.' ); }
		DB_ML::set_translate( array_map( 'sanitize_key', (array) wp_unslash( $_POST['translate'] ?? array() ) ) ); // phpcs:ignore
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&db_tr=1' ) );
		exit;
	}

	public static function save_open() {
		check_admin_referer( 'db_ml_open' );
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Không đủ quyền.' ); }
		DB_ML::set_open( array_map( 'sanitize_key', (array) wp_unslash( $_POST['open'] ?? array() ) ) ); // phpcs:ignore
		DB_ML_SEO::clear_caches(); // bộ chọn ngôn ngữ, sitemap nằm trong trang đã cache
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&db_open=1' ) );
		exit;
	}

	/* ------------------------------------------------------------------ trang quản lý */

	public static function menu() {
		add_menu_page( 'Ngôn ngữ', 'Ngôn ngữ', 'edit_posts', self::SLUG, array( __CLASS__, 'page' ), 'dashicons-translation', 26 );
	}

	/** Chọn tiếng Anh, tiếng Việt (hoặc tất cả): menu đầy đủ. Ngôn ngữ khác: chỉ giữ MENU_OTHER (chỉ ẩn khỏi menu, không khoá trang) */
	public static function trim_menu() {
		$l = self::get();
		if ( in_array( $l, array( 'en', DB_ML::SOURCE, 'all' ), true ) ) { return; }
		global $menu;
		foreach ( (array) $menu as $pos => $m ) {
			if ( ! in_array( $m[2] ?? '', self::MENU_OTHER, true ) ) { unset( $menu[ $pos ] ); }
		}
	}

	/** Loại nội dung có bản dịch riêng: ['pt:post' => 'Bài viết', 'tax:category' => 'Chuyên mục', …] */
	private static function kinds() {
		$out = array();
		foreach ( DB_ML::post_types() as $pt ) {
			$o = get_post_type_object( $pt );
			if ( $o ) { $out[ 'pt:' . $pt ] = $o->labels->name; }
		}
		foreach ( DB_ML::taxonomies() as $tx ) {
			$o = get_taxonomy( $tx );
			if ( $o ) { $out[ 'tax:' . $tx ] = $o->labels->name . ( count( $o->object_type ) ? ' (' . implode( ', ', array_map( function ( $pt ) { $p = get_post_type_object( $pt ); return $p ? $p->labels->singular_name : $pt; }, $o->object_type ) ) . ')' : '' ); }
		}
		return $out;
	}

	/** Trạng thái từng ngôn ngữ của các bản gốc: [src_id][lang] => src|ok|old|locked|queued|working|failed|missing, kèm id bản dịch (src: chính bản gốc) */
	private static function states( $kind, array $src_ids ) {
		global $wpdb;
		list( $k, $name ) = explode( ':', $kind, 2 );
		$type = $k === 'pt' ? 'post' : 'term';
		$jobs = array();
		if ( $src_ids ) {
			$in = implode( ',', array_map( 'intval', $src_ids ) );
			foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT obj_id, lang, status, error FROM ' . DB_ML_Queue::table() . " WHERE obj_type = %s AND obj_id IN ($in) AND status <> 'done'", $type ) ) as $j ) {
				$jobs[ (int) $j->obj_id ][ $j->lang ] = $j;
			}
		}
		$out = array();
		foreach ( $src_ids as $id ) {
			if ( $k === 'pt' ) {
				$p = get_post( $id );
				$h = DB_ML_Queue::hash( DB_ML_Queue::post_payload( $p ) );
				$tr = DB_ML::post_translations( $id );
				$own = DB_ML::post_lang( $id );
			} else {
				$t = get_term( $id );
				$h = DB_ML_Queue::hash( DB_ML_Queue::term_payload( $t ) );
				$tr = DB_ML::term_translations( $id );
				$own = DB_ML::term_lang( $id );
			}
			foreach ( DB_ML::codes() as $l ) {
				if ( $l === $own ) { $out[ $id ][ $l ] = array( 'st' => 'src', 'id' => (int) $id, 'err' => '' ); continue; }
				$tid = $tr[ $l ] ?? 0;
				$j = $jobs[ $id ][ $l ] ?? null;
				if ( $j && $j->status === 'failed' ) { $st = 'failed'; }
				elseif ( $j && $j->status === 'claimed' ) { $st = 'working'; }
				elseif ( $j ) { $st = 'queued'; }
				elseif ( ! $tid ) { $st = 'missing'; }
				elseif ( $k === 'pt' && get_post_meta( $tid, '_db_tr_locked', true ) ) { $st = 'locked'; }
				else {
					$th = $k === 'pt' ? get_post_meta( $tid, '_db_tr_hash', true ) : get_term_meta( $tid, '_db_tr_hash', true );
					$st = $th === $h ? 'ok' : 'old';
				}
				$out[ $id ][ $l ] = array( 'st' => $st, 'id' => $tid, 'err' => $j && $j->status === 'failed' ? (string) $j->error : '' );
			}
		}
		return $out;
	}

	/** Bản gốc của một loại (dù viết bằng tiếng nào): [id, …] (bài: mọi trạng thái trừ thùng rác; trang dùng chung bị bỏ) */
	private static function sources( $kind, $search = '' ) {
		global $wpdb;
		list( $k, $name ) = explode( ':', $kind, 2 );
		if ( $k === 'pt' ) {
			$like = $search !== '' ? $wpdb->prepare( ' AND p.post_title LIKE %s', '%' . $wpdb->esc_like( $search ) . '%' ) : '';
			$ids = $wpdb->get_col( $wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				 WHERE p.post_type = %s AND p.post_status IN ('publish','future','private','draft','pending')
				   AND " . DB_ML::source_sql( 'p' ) . "$like
				 ORDER BY p.post_date DESC", $name ) );
			$ids = array_map( 'intval', $ids );
			if ( $name === 'page' ) { $ids = array_values( array_filter( $ids, function ( $id ) { return ! DB_ML_Data::is_shared_page( get_post( $id ) ); } ) ); }
			return $ids;
		}
		$terms = get_terms( array( 'taxonomy' => $name, 'hide_empty' => false, 'fields' => 'ids', 'db_lang' => 'all', 'search' => $search ) );
		return is_wp_error( $terms ) ? array() : array_values( array_filter( array_map( 'intval', $terms ), array( 'DB_ML', 'is_source_term' ) ) );
	}

	public static function actions() {
		if ( ( $_GET['page'] ?? '' ) !== self::SLUG || empty( $_POST['db_ml_do'] ) ) { return; } // phpcs:ignore
		check_admin_referer( 'db_ml_langs' );
		if ( ! current_user_can( 'edit_posts' ) ) { wp_die( 'Không đủ quyền.' ); }
		$kind = sanitize_text_field( wp_unslash( $_POST['kind'] ?? '' ) );
		if ( ! isset( self::kinds()[ $kind ] ) ) { wp_die( 'Loại nội dung không hợp lệ.' ); }
		list( $k ) = explode( ':', $kind, 2 );
		$ids = $_POST['db_ml_do'] === 'all' ? self::sources( $kind ) : array( (int) ( $_POST['id'] ?? 0 ) ); // phpcs:ignore
		$n = 0;
		foreach ( $ids as $id ) { $n += $k === 'pt' ? DB_ML_Queue::queue_post( $id ) : DB_ML_Queue::queue_term( $id ); }
		wp_safe_redirect( add_query_arg( 'db_done', $n, wp_get_referer() ?: admin_url( 'admin.php?page=' . self::SLUG ) ) );
		exit;
	}

	const LABELS = array(
		'src'     => array( '●', 'Bản gốc' ),
		'ok'      => array( '✓', 'Đã dịch' ),
		'old'     => array( '↻', 'Bản dịch cũ (bài gốc đã sửa)' ),
		'locked'  => array( '🔒', 'Đã khoá (sửa tay, không dịch lại)' ),
		'queued'  => array( '⏳', 'Đang chờ dịch' ),
		'working' => array( '⚙', 'Máy đang dịch' ),
		'failed'  => array( '✕', 'Dịch lỗi' ),
		'missing' => array( '–', 'Chưa có bản dịch' ),
	);

	public static function page() {
		$kinds = self::kinds();
		$kind  = sanitize_text_field( wp_unslash( $_GET['kind'] ?? 'pt:post' ) ); // phpcs:ignore
		if ( ! isset( $kinds[ $kind ] ) ) { $kind = 'pt:post'; }
		$filter = sanitize_key( $_GET['st'] ?? '' ); // phpcs:ignore
		$search = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) ); // phpcs:ignore
		$langs  = DB_ML::codes();
		$self   = admin_url( 'admin.php?page=' . self::SLUG );

		echo '<div class="wrap db-langs"><h1>Ngôn ngữ</h1>';
		if ( isset( $_GET['db_done'] ) ) { echo '<div class="notice notice-success is-dismissible"><p>Đã xếp ' . (int) $_GET['db_done'] . ' việc dịch vào hàng đợi.</p></div>'; } // phpcs:ignore
		echo '<p><strong>Bài viết</strong> viết và sửa ở bản <strong>tiếng Anh</strong>; trang, nhân vật, tổ chức, quỹ, kiến thức và chuyên mục/thẻ viết và sửa ở bản <strong>tiếng Việt</strong>. Khi bản gốc được xuất bản hoặc sửa, các ngôn ngữ còn lại tự được xếp dịch. Ngôn ngữ đang xem trong trang quản trị: <strong>' . esc_html( self::name( self::get() ) ) . '</strong> (đổi ở nút <span class="dashicons dashicons-translation"></span> trên thanh trên cùng).</p>';

		self::open_box();
		self::translate_box();

		// Tổng quan
		echo '<h2>Tổng quan</h2><table class="widefat striped db-langs-sum"><thead><tr><th>Nội dung</th><th>Bản gốc</th>';
		foreach ( $langs as $l ) { echo '<th>' . esc_html( self::name( $l ) ) . '</th>'; }
		echo '</tr></thead><tbody>';
		foreach ( $kinds as $kd => $label ) {
			$src = self::sources( $kd );
			if ( strpos( $kd, 'pt:' ) === 0 ) {
				$pub = array_values( array_filter( $src, function ( $id ) { return in_array( get_post_status( $id ), array( 'publish', 'future', 'private' ), true ); } ) );
			} else {
				$pub = $src;
			}
			if ( ! $src ) { continue; }
			$st = self::states( $kd, $pub );
			echo '<tr><td><a href="' . esc_url( add_query_arg( 'kind', $kd, $self ) ) . '"><strong>' . esc_html( $label ) . '</strong></a></td><td>' . count( $pub ) . ( count( $src ) > count( $pub ) ? ' <span class="db-dim">+' . ( count( $src ) - count( $pub ) ) . ' nháp</span>' : '' ) . '</td>';
			foreach ( $langs as $l ) {
				$c = array_count_values( array_map( function ( $r ) use ( $l ) { return $r[ $l ]['st']; }, $st ) );
				$done = ( $c['ok'] ?? 0 ) + ( $c['locked'] ?? 0 ) + ( $c['src'] ?? 0 );
				$parts = array();
				foreach ( array( 'old', 'queued', 'working', 'failed', 'missing' ) as $s ) {
					if ( ! empty( $c[ $s ] ) ) { $parts[] = '<a class="db-st db-st-' . $s . '" title="' . esc_attr( self::LABELS[ $s ][1] ) . '" href="' . esc_url( add_query_arg( array( 'kind' => $kd, 'st' => $s ), $self ) ) . '">' . self::LABELS[ $s ][0] . ' ' . (int) $c[ $s ] . '</a>'; }
				}
				$full = count( $pub ) && $done === count( $pub );
				echo '<td><span class="' . ( $full ? 'db-full' : '' ) . '">' . $done . '/' . count( $pub ) . '</span> ' . implode( ' ', $parts ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';

		// Danh sách bài gốc của một loại
		echo '<h2 id="list">' . esc_html( $kinds[ $kind ] ) . '</h2>';
		echo '<form method="get" class="db-langs-f"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><select name="kind">';
		foreach ( $kinds as $kd => $label ) { printf( '<option value="%s"%s>%s</option>', esc_attr( $kd ), selected( $kd, $kind, false ), esc_html( $label ) ); }
		echo '</select> <select name="st"><option value="">Mọi trạng thái</option>';
		foreach ( self::LABELS as $s => $lb ) { printf( '<option value="%s"%s>%s %s</option>', esc_attr( $s ), selected( $s, $filter, false ), esc_html( $lb[0] ), esc_html( $lb[1] ) ); }
		echo '</select> <input type="search" name="s" value="' . esc_attr( $search ) . '" placeholder="Tìm theo tên"> <button class="button">Lọc</button></form>';

		$ids = self::sources( $kind, $search );
		$is_pt = strpos( $kind, 'pt:' ) === 0;
		$st = self::states( $kind, $ids );
		if ( $filter && isset( self::LABELS[ $filter ] ) ) {
			$ids = array_values( array_filter( $ids, function ( $id ) use ( $st, $filter ) { return in_array( $filter, array_column( $st[ $id ], 'st' ), true ); } ) );
		}
		$per = 40;
		$pg = max( 1, (int) ( $_GET['pg'] ?? 1 ) ); // phpcs:ignore
		$total = count( $ids );
		$ids = array_slice( $ids, ( $pg - 1 ) * $per, $per );

		echo '<form method="post" style="margin:8px 0">' . wp_nonce_field( 'db_ml_langs', '_wpnonce', true, false ) . '<input type="hidden" name="kind" value="' . esc_attr( $kind ) . '"><button class="button" name="db_ml_do" value="all" onclick="return confirm(\'Xếp dịch mọi bản còn thiếu hoặc đã cũ của loại này?\')">Xếp dịch mọi bản thiếu / cũ</button> <span class="db-dim">' . $total . ' mục</span></form>';
		echo '<table class="widefat striped db-langs-list"><thead><tr><th>Bản gốc</th>' . ( $is_pt ? '<th>Trạng thái</th>' : '' );
		foreach ( $langs as $l ) { echo '<th>' . esc_html( strtoupper( $l ) ) . '</th>'; }
		echo '<th></th></tr></thead><tbody>';
		if ( ! $ids ) { echo '<tr><td colspan="' . ( count( $langs ) + 3 ) . '">Không có mục nào.</td></tr>'; }
		foreach ( $ids as $id ) {
			if ( $is_pt ) {
				$title = get_the_title( $id ) ?: '(không tiêu đề)';
				$edit = get_edit_post_link( $id, 'url' );
				$pst = get_post_status( $id );
				$stl = get_post_status_object( $pst );
			} else {
				$t = get_term( $id );
				$title = $t->name;
				$edit = get_edit_term_link( $t, $t->taxonomy );
				$pst = 'publish';
			}
			echo '<tr><td><a href="' . esc_url( $edit ) . '"><strong>' . esc_html( $title ) . '</strong></a></td>';
			if ( $is_pt ) { echo '<td>' . esc_html( $stl ? $stl->label : $pst ) . '</td>'; }
			foreach ( $langs as $l ) {
				$r = $st[ $id ][ $l ];
				$lb = self::LABELS[ $r['st'] ];
				$tip = $lb[1] . ( $r['err'] ? ': ' . wp_trim_words( $r['err'], 20 ) : '' );
				if ( ! in_array( $pst, array( 'publish', 'future', 'private' ), true ) && $r['st'] === 'missing' ) {
					echo '<td><span class="db-dim" title="Bài chưa xuất bản: chưa dịch">·</span></td>';
					continue;
				}
				$link = '';
				if ( $r['id'] ) { $link = $is_pt ? get_edit_post_link( $r['id'], 'url' ) : get_edit_term_link( $r['id'] ); }
				echo '<td>' . ( $link ? '<a' : '<span' ) . ' class="db-st db-st-' . esc_attr( $r['st'] ) . '" title="' . esc_attr( $tip ) . '"' . ( $link ? ' href="' . esc_url( $link ) . '"' : '' ) . '>' . $lb[0] . ( $link ? '</a>' : '</span>' ) . '</td>';
			}
			echo '<td>';
			if ( in_array( $pst, array( 'publish', 'future', 'private' ), true ) ) {
				echo '<form method="post">' . wp_nonce_field( 'db_ml_langs', '_wpnonce', true, false ) . '<input type="hidden" name="kind" value="' . esc_attr( $kind ) . '"><input type="hidden" name="id" value="' . (int) $id . '"><button class="button button-small" name="db_ml_do" value="one" title="Xếp dịch các bản còn thiếu hoặc đã cũ">Dịch lại</button></form>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		$pages = (int) ceil( $total / $per );
		if ( $pages > 1 ) {
			echo '<p class="db-pg">';
			for ( $i = 1; $i <= $pages; $i++ ) {
				echo $i === $pg ? '<strong>' . $i . '</strong> ' : '<a href="' . esc_url( add_query_arg( array( 'kind' => $kind, 'st' => $filter, 's' => $search, 'pg' => $i ), $self ) ) . '">' . $i . '</a> ';
			}
			echo '</p>';
		}
		echo '<p class="db-dim">';
		foreach ( self::LABELS as $s => $lb ) { echo '<span class="db-st db-st-' . esc_attr( $s ) . '">' . $lb[0] . '</span> ' . esc_html( $lb[1] ) . ' &nbsp; '; }
		echo '<br>Coin, sàn, tài sản token hoá, cổ phiếu dùng chung một bài cho mọi ngôn ngữ; phần chữ tự viết của chúng được dịch riêng (xem trang <a href="' . esc_url( admin_url( 'admin.php?page=db-workers' ) ) . '">Máy dịch AI</a>).</p>';
		echo '</div>';
	}

	public static function css() {
		?>
<style id="db-admin-lang-css">
#wpadminbar #wp-admin-bar-db-admin-lang .ab-icon:before{content:"\f326";top:2px}
#wpadminbar .db-al-sp{display:inline-block;width:1em}
#wpadminbar .db-al-src{opacity:.6;font-size:11px}
.db-langs .db-dim{color:#8a94a6}
.db-langs-sum td,.db-langs-sum th{white-space:nowrap}
.db-langs .db-full{color:#067647;font-weight:600}
.db-langs .db-st{display:inline-block;min-width:22px;padding:1px 6px;border-radius:10px;text-align:center;text-decoration:none;font-size:12px;line-height:18px;background:#f0f2f5;color:#50575e}
.db-langs .db-st-src{background:#0b1f3a;color:#fff}
.db-langs .db-st-ok{background:#e7f6ee;color:#067647}
.db-langs .db-st-old{background:#fff4e0;color:#996800}
.db-langs .db-st-queued,.db-langs .db-st-working{background:#e8eefe;color:#2f54e0}
.db-langs .db-st-failed{background:#fdecee;color:#b42318}
.db-langs .db-st-locked{background:#f3e8ff;color:#6b21a8}
.db-langs-list td,.db-langs-list th{vertical-align:middle}
.db-langs-list td form{margin:0}
.db-langs-f{margin:6px 0}
</style>
		<?php
	}
}

// tagDiv (Composer, khối, menu) dựng danh sách chuyên mục ngay lúc nạp theme, trước init: gắn bộ lọc từ khi nạp plugin.
// (init gắn lại cùng hàm, cùng mức ưu tiên: WordPress không gắn trùng.)
if ( is_admin() ) {
	add_filter( 'get_terms_args', array( 'DB_ML_Admin_Lang', 'terms_args' ), 10, 2 );
	add_filter( 'terms_clauses', array( 'DB_ML_Query', 'terms_clauses' ), 10, 3 );
}
