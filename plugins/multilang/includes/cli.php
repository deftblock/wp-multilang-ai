<?php
/**
 * wp multilang init     — tạo ngôn ngữ, gán tiếng Việt cho toàn bộ nội dung chưa có ngôn ngữ
 * wp multilang status   — thống kê bài theo ngôn ngữ
 * wp multilang add-translation <source_id> <lang> --file=<json> [--status=publish]
 *                       — tạo/cập nhật bản dịch từ file JSON {title, content, excerpt, slug, seo_title, seo_desc}
 */
defined( 'ABSPATH' ) || exit;

class DB_ML_CLI {
	public function init() {
		foreach ( DB_ML::languages() as $code => $i ) {
			if ( ! term_exists( $code, DB_ML::TAX ) ) {
				wp_insert_term( $i['native'], DB_ML::TAX, array( 'slug' => $code ) );
			}
		}
		global $wpdb;
		$tt = DB_ML::lang_tt_id( DB_ML::SOURCE );
		$types = "'" . implode( "','", array_map( 'esc_sql', DB_ML::post_types() ) ) . "'";
		$all = DB_ML::lang_tt_ids_sql();
		$ids = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ($types) AND post_status NOT IN ('auto-draft','inherit')
			AND ID NOT IN (SELECT object_id FROM {$wpdb->term_relationships} WHERE term_taxonomy_id IN ($all))" );
		foreach ( $ids as $id ) {
			$wpdb->insert( $wpdb->term_relationships, array( 'object_id' => $id, 'term_taxonomy_id' => $tt ) );
		}
		wp_update_term_count_now( array( $tt ), DB_ML::TAX );
		$terms = get_terms( array( 'taxonomy' => DB_ML::taxonomies(), 'hide_empty' => false, 'fields' => 'ids', 'db_lang' => 'all' ) );
		$n = 0;
		foreach ( $terms as $tid ) {
			if ( ! get_term_meta( $tid, DB_ML::M_LANG, true ) ) { add_term_meta( $tid, DB_ML::M_LANG, DB_ML::SOURCE, true ); $n++; }
		}
		WP_CLI::success( sprintf( 'Gán tiếng Việt cho %d bài, %d chuyên mục/thẻ.', count( $ids ), $n ) );
	}

	public function status() {
		global $wpdb;
		foreach ( DB_ML::codes() as $l ) {
			$tt = DB_ML::lang_tt_id( $l );
			$rows = $tt ? $wpdb->get_results( $wpdb->prepare( "SELECT p.post_type, p.post_status, COUNT(*) n FROM {$wpdb->posts} p JOIN {$wpdb->term_relationships} r ON r.object_id = p.ID AND r.term_taxonomy_id = %d GROUP BY 1,2", $tt ) ) : array();
			$s = array();
			foreach ( $rows as $r ) { $s[] = "$r->post_type/$r->post_status: $r->n"; }
			WP_CLI::log( strtoupper( $l ) . ': ' . ( $s ? implode( ', ', $s ) : '(trống)' ) );
		}
		WP_CLI::log( 'Ngôn ngữ mặc định (không tiền tố): ' . DB_ML::default_lang() );
	}

	/**
	 * @subcommand add-translation
	 */
	public function add_translation( $args, $assoc ) {
		list( $src_id, $lang ) = $args;
		$src = get_post( (int) $src_id );
		if ( ! $src || ! DB_ML::is_source_post( $src ) ) { WP_CLI::error( 'ID phải là bài gốc, không phải bản dịch.' ); }
		if ( ! DB_ML::is_valid( $lang ) || $lang === DB_ML::post_lang( $src ) ) { WP_CLI::error( 'Ngôn ngữ không hợp lệ.' ); }
		$d = json_decode( file_get_contents( $assoc['file'] ), true );
		if ( ! is_array( $d ) || empty( $d['title'] ) ) { WP_CLI::error( 'File JSON thiếu title.' ); }
		$id = DB_ML_Sync::save_translation( $src, $lang, $d, $assoc['status'] ?? $src->post_status );
		is_wp_error( $id ) ? WP_CLI::error( $id ) : WP_CLI::success( "Bản $lang: #$id " . get_permalink( $id ) );
	}

	/**
	 * Xếp hàng dịch toàn bộ nội dung gốc đã xuất bản + chuyên mục/thẻ + tiêu đề menu.
	 * @subcommand enqueue-all
	 */
	public function enqueue_all() {
		DB_ML_Queue::install();
		$terms = get_terms( array( 'taxonomy' => DB_ML::taxonomies(), 'hide_empty' => false, 'fields' => 'ids', 'db_lang' => 'all' ) );
		$t = 0;
		foreach ( $terms as $id ) { $t += DB_ML_Queue::queue_term( $id ); }
		$p = 0;
		$ids = get_posts( array( 'post_type' => DB_ML::post_types(), 'post_status' => array( 'publish', 'future', 'private' ), 'numberposts' => -1, 'fields' => 'ids', 'db_lang' => 'all', 'suppress_filters' => false ) ); // queue_post tự bỏ bản dịch
		foreach ( $ids as $id ) { $p += DB_ML_Queue::queue_post( $id ); }
		$s = 0;
		foreach ( wp_get_nav_menus() as $m ) {
			foreach ( (array) wp_get_nav_menu_items( $m->term_id ) as $it ) {
				if ( $it->type === 'custom' || $it->post_title !== '' ) {
					foreach ( DB_ML_Queue::targets() as $l ) { DB_ML_Queue::string( $it->title, $l, 'menu' ); $s++; }
				}
			}
		}
		WP_CLI::success( "Đã xếp: $t việc chuyên mục/thẻ, $p việc bài, $s chuỗi menu." );
	}

	/**
	 * Xếp hàng dịch dữ liệu coin/sàn: trường tự viết (giới thiệu, phí, thông tin…) và mô tả đã có bản tiếng Việt.
	 *
	 * [--kind=<kind>]
	 * : field | desc (mặc định: cả hai)
	 *
	 * [--limit=<n>]
	 * : Chỉ xếp n khoá đầu tiên (thử nghiệm)
	 *
	 * @subcommand enqueue-data
	 */
	public function enqueue_data( $args, $assoc ) {
		DB_ML_Queue::install();
		DB_ML_Data::install();
		$keys = DB_ML_Data::all_keys( $assoc['kind'] ?? '' );
		if ( ! empty( $assoc['limit'] ) ) { $keys = array_slice( $keys, 0, (int) $assoc['limit'] ); }
		$n = 0;
		foreach ( $keys as $k ) { $n += DB_ML_Data::queue_key( $k ); }
		WP_CLI::success( sprintf( 'Đã xếp %d việc từ %d khoá dữ liệu.', $n, count( $keys ) ) );
	}

	/**
	 * Tính lại thứ tự các việc dịch dữ liệu đang chờ: coin/sàn hạng cao và trang dùng chung trước.
	 *
	 * @subcommand data-priority
	 */
	public function data_priority() {
		WP_CLI::success( sprintf( 'Đã đổi ưu tiên %d việc dữ liệu.', DB_ML_Data::reprioritize() ) );
	}

	/**
	 * Lọc lại các bản dịch "cần người duyệt": bỏ lời báo sai của máy kiểm tra (số tiền, ngày tháng đã khớp).
	 * Bản không còn lỗi nào -> đạt và được đăng.
	 *
	 * [--dry-run]
	 * : Chỉ đếm, không đổi
	 *
	 * @subcommand review-refilter
	 */
	public function review_refilter( $args, $assoc ) {
		$r = DB_ML_Review::refilter( ! empty( $assoc['dry-run'] ) );
		WP_CLI::success( sprintf( 'Đã xem %d bản: %d bản hết lỗi (đạt), %d bản bớt lỗi, %d bản giữ nguyên.', $r['seen'], $r['pass'], $r['less'], $r['same'] ) );
	}

	/**
	 * Ngôn ngữ mở cho người đọc (bộ chọn ngôn ngữ, sitemap, hreflang). Không tham số: xem danh sách và % bài đã dịch.
	 *
	 * [--open=<langs>]
	 * : Mở thêm, vd. es,fr
	 *
	 * [--close=<langs>]
	 * : Đóng lại, vd. ru
	 *
	 * @subcommand open-langs
	 */
	public function open_langs( $args, $assoc ) {
		$open = DB_ML::open_codes();
		$split = function ( $k ) use ( $assoc ) { return array_filter( array_map( 'trim', explode( ',', (string) ( $assoc[ $k ] ?? '' ) ) ) ); };
		if ( isset( $assoc['open'] ) || isset( $assoc['close'] ) ) {
			$bad = array_diff( array_merge( $split( 'open' ), $split( 'close' ) ), DB_ML::codes() );
			if ( $bad ) { WP_CLI::error( 'Mã ngôn ngữ không có: ' . implode( ', ', $bad ) ); }
			DB_ML::set_open( array_diff( array_merge( $open, $split( 'open' ) ), $split( 'close' ) ) );
			DB_ML_SEO::clear_caches();
			$s = DB_ML::settings();
			$open = array_values( array_unique( array_merge( (array) $s['open'], array( DB_ML::SOURCE, DB_ML::default_lang() ) ) ) );
		}
		foreach ( DB_ML::codes() as $l ) {
			$pct = DB_ML_Admin_Lang::coverage( $l );
			WP_CLI::line( sprintf( '%-6s %-4s %3d%% bài đã dịch', $l, in_array( $l, $open, true ) ? 'MỞ' : '-', $pct ) );
		}
	}

	/**
	 * Ra mắt: tiếng Anh ở gốc, tiếng Việt ở /vi/. Mặc định chỉ đổi ngôn ngữ; --index để bỏ chặn Google.
	 *
	 * [--index]
	 * : Bật cho phép công cụ tìm kiếm lập chỉ mục (blog_public=1)
	 *
	 * [--dry-run]
	 * : Chỉ kiểm tra mức sẵn sàng
	 */
	public function launch( $args, $assoc ) {
		self::readiness();
		if ( ! empty( $assoc['dry-run'] ) ) { return; }
		DB_ML_SEO::set_default( 'en' );
		if ( ! empty( $assoc['index'] ) ) { update_option( 'blog_public', 1 ); }
		WP_CLI::success( 'Đã ra mắt: tiếng Anh ở gốc, tiếng Việt ở /vi/.' . ( ! empty( $assoc['index'] ) ? ' Đã bỏ chặn lập chỉ mục.' : ' Vẫn đang chặn lập chỉ mục (thêm --index để bỏ).' ) );
	}

	/**
	 * Quay lại như trước ra mắt: tiếng Việt ở gốc, tiếng Anh ở /en/.
	 */
	public function unlaunch() {
		DB_ML_SEO::set_default( 'vi' );
		WP_CLI::success( 'Đã đưa tiếng Việt về gốc, tiếng Anh ở /en/.' );
	}

	/** Mức sẵn sàng: bản dịch còn thiếu theo ngôn ngữ */
	private static function readiness() {
		global $wpdb;
		$src = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} p JOIN {$wpdb->term_relationships} r ON r.object_id=p.ID AND r.term_taxonomy_id=%d WHERE p.post_status='publish'", DB_ML::lang_tt_id( DB_ML::SOURCE ) ) );
		$rows = array();
		foreach ( DB_ML_Queue::targets() as $l ) {
			$n = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} p JOIN {$wpdb->term_relationships} r ON r.object_id=p.ID AND r.term_taxonomy_id=%d WHERE p.post_status='publish'", DB_ML::lang_tt_id( $l ) ) );
			$data = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . DB_ML_Data::table() . ' WHERE lang=%s AND text IS NOT NULL', $l ) );
			$data_all = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . DB_ML_Data::table() . ' WHERE lang=%s', $l ) );
			$rows[] = array( 'lang' => $l, 'bai_viet' => "$n/$src", 'du_lieu' => "$data/$data_all" );
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( 'lang', 'bai_viet', 'du_lieu' ) );
		$front = (int) get_option( 'page_on_front' );
		WP_CLI::log( 'Trang chủ bản en: ' . ( DB_ML::post_translation( $front, 'en' ) ? 'có' : 'CHƯA DỊCH' ) . '. Ngôn ngữ mặc định hiện tại: ' . DB_ML::default_lang() . '. Lập chỉ mục: ' . ( get_option( 'blog_public' ) ? 'bật' : 'chặn' ) . '.' );
	}

	public function queue() {
		DB_ML_Queue::install();
		$rows = DB_ML_Queue::stats();
		WP_CLI\Utils\format_items( 'table', array_map( 'get_object_vars', $rows ), array( 'obj_type', 'lang', 'status', 'n' ) );
		$seen = (int) get_option( 'db_ml_worker_seen', 0 );
		WP_CLI::log( 'Worker liên lạc lần cuối: ' . ( $seen ? human_time_diff( $seen ) . ' trước' : 'chưa bao giờ' ) );
	}

	/**
	 * Tạo token cho worker và in ra (chỉ dùng khi ghi thẳng vào file cấu hình).
	 * @subcommand worker-token
	 */
	public function worker_token( $args, $assoc ) {
		// Plugin "Máy dịch AI" đang bật: token quản lý theo từng máy ở đó (token tạo ở đây không có trong danh sách máy)
		if ( class_exists( 'DB_TW' ) ) {
			WP_CLI::error( 'Plugin "Máy dịch AI" đang bật: thêm máy hoặc tạo token mới ở trang quản trị "Máy dịch AI".' );
		}
		$t = get_option( 'db_ml_worker_token' );
		if ( ! $t || isset( $assoc['regenerate'] ) ) { $t = wp_generate_password( 48, false, false ); update_option( 'db_ml_worker_token', $t, false ); }
		WP_CLI::line( $t );
	}

	/**
	 * Rút chữ giao diện (plugin, template, theme) thành từ điển và xếp hàng dịch.
	 * @subcommand ui-scan
	 */
	public function ui_scan( $args, $assoc ) {
		DB_ML_Queue::install();
		$msgs = DB_ML_UI::extract();
		if ( isset( $assoc['dry-run'] ) ) {
			foreach ( $msgs as $m => $from ) { WP_CLI::line( "[$from] $m" ); }
			WP_CLI::success( count( $msgs ) . ' chuỗi.' );
			return;
		}
		foreach ( array_keys( $msgs ) as $m ) {
			foreach ( DB_ML_Queue::targets() as $l ) { DB_ML_Queue::string( $m, $l, DB_ML_UI::CTX ); }
		}
		update_option( 'db_ml_ui_ver', time(), false );
		WP_CLI::success( count( $msgs ) . ' chuỗi giao diện đã xếp hàng dịch (x' . count( DB_ML_Queue::targets() ) . ' ngôn ngữ).' );
	}

	/**
	 * Đưa bản dịch đang có vào quy trình kiểm tra (lớp 1 ngay, lớp 2 xếp việc cho máy kiểm tra).
	 * Bản đang hiện trên trang giữ nguyên; lỗi thì tự dịch lại và hiện ở trang "Kiểm duyệt bản dịch".
	 *
	 * [--types=<types>]  post,term,data,string (mặc định post,term,data)
	 * [--rules-only]     chỉ chạy kiểm tra tự động (lớp 1), không xếp việc cho máy kiểm tra
	 * [--dry-run]        chỉ đếm lỗi lớp 1, không ghi gì
	 *
	 * @subcommand review-backfill
	 */
	public function review_backfill( $args, $assoc ) {
		global $wpdb;
		DB_ML_Queue::install();
		DB_ML_Review::install();
		$types = array_intersect( explode( ',', $assoc['types'] ?? 'post,term,data' ), DB_ML_Review::TYPES );
		$ai = ! isset( $assoc['rules-only'] );
		$dry = isset( $assoc['dry-run'] );
		$count = array();
		$one = function ( $type, $obj_id, $lang, array $data ) use ( $ai, $dry, &$count ) {
			if ( $dry ) {
				$st = DB_ML_Review::source_state( $type, $obj_id );
				if ( ! $st ) { return; }
				$iss = DB_ML_QA::check( DB_ML_QA::pairs( $type, $st['src'], $data ), $lang, $st['from'] );
				$r = DB_ML_QA::hard( $iss ) ? 'lỗi nặng' : ( $iss ? 'nghi ngờ' : 'ok' );
				if ( $r !== 'ok' ) { WP_CLI::line( "$type #$obj_id $lang [$r] " . DB_ML_QA::summary( $iss, 2 ) ); }
			} else {
				$r = DB_ML_Review::backfill_one( $type, $obj_id, $lang, $data, $ai );
			}
			$count[ $type ][ $r ] = ( $count[ $type ][ $r ] ?? 0 ) + 1;
		};
		if ( in_array( 'post', $types, true ) ) {
			foreach ( $wpdb->get_results( "SELECT post_id, meta_value FROM $wpdb->postmeta WHERE meta_key='_db_tr_hash'" ) as $m ) {
				$t = get_post( (int) $m->post_id );
				if ( ! $t || $t->post_status === 'trash' ) { continue; }
				$src = (int) get_post_meta( $t->ID, DB_ML::M_GROUP, true );
				$sp = $src ? get_post( $src ) : null;
				if ( ! $sp || $sp->ID === $t->ID || DB_ML_Queue::hash( DB_ML_Queue::post_payload( $sp ) ) !== $m->meta_value ) { continue; } // bản dịch cũ: đã có việc dịch lại
				$one( 'post', $sp->ID, DB_ML::post_lang( $t ), array(
					'title' => $t->post_title, 'content' => $t->post_content, 'excerpt' => $t->post_excerpt,
					'seo_title' => (string) get_post_meta( $t->ID, 'rank_math_title', true ), 'seo_desc' => (string) get_post_meta( $t->ID, 'rank_math_description', true ),
				) );
			}
		}
		if ( in_array( 'term', $types, true ) ) {
			foreach ( $wpdb->get_results( "SELECT term_id, meta_value FROM $wpdb->termmeta WHERE meta_key='_db_tr_hash'" ) as $m ) {
				$t = get_term( (int) $m->term_id );
				$src = (int) get_term_meta( $m->term_id, DB_ML::M_GROUP, true );
				$st = $src ? get_term( $src ) : null;
				if ( ! $t || is_wp_error( $t ) || ! $st || is_wp_error( $st ) || $src === (int) $m->term_id ) { continue; }
				if ( DB_ML_Queue::hash( DB_ML_Queue::term_payload( $st ) ) !== $m->meta_value ) { continue; }
				$one( 'term', $src, DB_ML::term_lang( $t->term_id ), array(
					'name' => $t->name, 'description' => $t->description,
					'seo_title' => (string) get_term_meta( $t->term_id, 'rank_math_title', true ), 'seo_desc' => (string) get_term_meta( $t->term_id, 'rank_math_description', true ),
				) );
			}
		}
		if ( in_array( 'string', $types, true ) ) {
			foreach ( $wpdb->get_results( 'SELECT id, lang, text FROM ' . DB_ML_Queue::strings_table() . " WHERE text IS NOT NULL AND text<>''" ) as $r ) {
				$one( 'string', (int) $r->id, $r->lang, array( 'text' => $r->text ) );
			}
		}
		if ( in_array( 'data', $types, true ) ) {
			foreach ( $wpdb->get_results( 'SELECT id, okey, lang, src_hash, text FROM ' . DB_ML_Data::table() . " WHERE text IS NOT NULL AND text<>''" ) as $r ) {
				$s = DB_ML_Data::source( $r->okey );
				if ( ! $s || DB_ML_Data::hash_of( $s['value'] ) !== $r->src_hash ) { continue; }
				if ( $s['format'] === 'items' ) {
					// Ghép mục gốc -> mục dịch bằng cách duyệt song song mảng gốc và mảng đã dịch
					$tr = json_decode( (string) $r->text, true );
					$map = array();
					$walk = function ( $a, $b ) use ( &$walk, &$map ) {
						foreach ( (array) $a as $k => $v ) {
							if ( is_array( $v ) ) { $walk( $v, $b[ $k ] ?? array() ); }
							elseif ( in_array( $k, DB_ML_Data::ITEM_KEYS, true ) && is_string( $v ) && isset( $b[ $k ] ) && is_string( $b[ $k ] ) ) { $map[ $v ] = $b[ $k ]; }
						}
					};
					$walk( $s['value'], is_array( $tr ) ? $tr : array() );
					$items = DB_ML_Data::job_payload( (int) $r->id )['items'] ?? array();
					$one( 'data', (int) $r->id, $r->lang, array( 'items' => array_map( function ( $x ) use ( $map ) { return $map[ $x ] ?? ''; }, $items ) ) );
				} else {
					$one( 'data', (int) $r->id, $r->lang, array( 'text' => $r->text ) );
				}
			}
		}
		foreach ( $count as $type => $c ) {
			$parts = array();
			foreach ( $c as $k => $n ) { $parts[] = "$k: $n"; }
			WP_CLI::log( "$type — " . implode( ', ', $parts ) );
		}
		WP_CLI::success( $dry ? 'Chỉ đếm, chưa ghi gì.' : 'Xong. Xem trang "Kiểm duyệt bản dịch".' );
	}

	/**
	 * Đổi bản gốc của các bài đã có: bản tiếng Anh thành bài gốc, bản tiếng Việt thành bản dịch. Không đổi URL, không đổi chữ,
	 * không dịch lại. Chỉ làm nhóm có bản Anh cùng trạng thái và đúng với bản Việt hiện tại.
	 *
	 * [--ids=<ids>]
	 * : Chỉ các bài gốc này (ID bản tiếng Việt, cách nhau bằng dấu phẩy)
	 *
	 * [--backup=<file>]
	 * : File ghi lại trạng thái cũ để hoàn tác (bắt buộc khi chạy thật)
	 *
	 * [--any-status]
	 * : Nhận cả bài có bản Anh khác trạng thái (vd. bản Anh đã đăng, bản Việt còn nháp)
	 *
	 * [--dry-run]
	 * : Chỉ liệt kê, không ghi gì
	 *
	 * [--rollback=<file>]
	 * : Hoàn tác theo file đã ghi
	 *
	 * @subcommand english-source
	 */
	public function english_source( $args, $assoc ) {
		global $wpdb;
		$jt = DB_ML_Queue::table(); $rt = DB_ML_Review::table(); $pm = $wpdb->postmeta;
		$rows = function ( $sql ) use ( $wpdb ) { return $wpdb->get_results( $sql, ARRAY_A ); };
		if ( ! empty( $assoc['rollback'] ) ) {
			$n = 0;
			foreach ( file( $assoc['rollback'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $line ) {
				$b = json_decode( $line, true );
				if ( ! is_array( $b ) || empty( $b['ids'] ) ) { continue; }
				$in = implode( ',', array_map( 'intval', $b['ids'] ) );
				$g = (int) $b['vi'] . ',' . (int) $b['en'];
				$wpdb->query( 'START TRANSACTION' );
				$wpdb->query( "DELETE FROM $pm WHERE post_id IN ($in) AND meta_key IN ('_db_tr_group','_db_tr_hash')" );
				foreach ( $b['moved'] as $k ) { $wpdb->delete( $pm, array( 'post_id' => (int) $b['en'], 'meta_key' => $k ) ); }
				foreach ( $b['meta'] as $m ) { $wpdb->insert( $pm, array( 'post_id' => $m['post_id'], 'meta_key' => $m['meta_key'], 'meta_value' => $m['meta_value'] ) ); }
				$wpdb->query( "DELETE FROM $jt WHERE obj_type='post' AND obj_id IN ($g)" );
				foreach ( $b['jobs'] as $r ) { $wpdb->insert( $jt, $r ); }
				$wpdb->query( "DELETE FROM $rt WHERE obj_type='post' AND obj_id IN ($g)" );
				foreach ( $b['review'] as $r ) { $wpdb->insert( $rt, $r ); }
				$wpdb->query( 'COMMIT' );
				self::flush_ids( $b['ids'], $b['vi'], $b['en'] );
				$n++;
			}
			WP_CLI::success( "Đã hoàn tác $n nhóm." );
			return;
		}
		$dry = ! empty( $assoc['dry-run'] );
		if ( ! $dry && empty( $assoc['backup'] ) ) { WP_CLI::error( 'Cần --backup=<file> (hoặc --dry-run).' ); }
		$only = array_filter( array_map( 'intval', explode( ',', (string) ( $assoc['ids'] ?? '' ) ) ) );
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->term_relationships} r ON r.object_id=p.ID AND r.term_taxonomy_id=%d
			WHERE p.post_type='post' AND p.post_status NOT IN ('trash','auto-draft','inherit') AND " . DB_ML::source_sql( 'p' ) . ' ORDER BY p.ID', DB_ML::lang_tt_id( DB_ML::SOURCE ) ) );
		$fh = $dry ? null : fopen( $assoc['backup'], 'a' );
		if ( ! $dry && ! $fh ) { WP_CLI::error( 'Không ghi được file sao lưu.' ); }
		$ok = 0; $skip = array();
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( $only && ! in_array( $id, $only, true ) ) { continue; }
			$vi = get_post( $id );
			$tr = DB_ML::post_translations( $vi );
			$en = ! empty( $tr['en'] ) ? get_post( $tr['en'] ) : null;
			$why = '';
			if ( ! $en || $en->post_status === 'trash' ) { $why = 'chưa có bản Anh'; }
			elseif ( $en->post_status !== $vi->post_status && empty( $assoc['any-status'] ) ) { $why = 'bản Anh khác trạng thái'; }
			elseif ( get_post_meta( $en->ID, '_db_tr_hash', true ) !== DB_ML_Queue::hash( DB_ML_Queue::post_payload( $vi ) ) ) { $why = 'bản Anh cũ hơn bản Việt'; }
			elseif ( $wpdb->get_var( "SELECT 1 FROM $jt WHERE obj_type='post' AND obj_id=$id AND status='claimed' LIMIT 1" ) ) { $why = 'máy đang dịch'; }
			if ( $why ) { $skip[ $why ][] = $id; continue; }
			$ok++;
			if ( $dry ) { continue; }
			$e = (int) $en->ID;
			$all = array_values( array_map( 'intval', $tr ) );
			$in = implode( ',', $all );
			$old = DB_ML_Queue::hash( DB_ML_Queue::post_payload( $vi ) );
			$new = DB_ML_Queue::hash( DB_ML_Queue::post_payload( $en ) );
			// Lựa chọn của biên tập viên gắn với bài gốc (mạng xã hội, thẻ đã gỡ, giờ đăng): bài gốc mới cần có
			$move = array();
			foreach ( array( '_db_social_targets', '_db_social_touched', '_db_social_shown', '_db_autotags', '_db_autotags_ignore', '_db_pq_slot' ) as $k ) {
				if ( metadata_exists( 'post', $id, $k ) && ! metadata_exists( 'post', $e, $k ) ) { $move[] = $k; }
			}
			$b = array( 'vi' => $id, 'en' => $e, 'ids' => $all, 'moved' => $move,
				'meta'   => $rows( "SELECT post_id, meta_key, meta_value FROM $pm WHERE post_id IN ($in) AND meta_key IN ('_db_tr_group','_db_tr_hash')" ),
				'jobs'   => $rows( "SELECT * FROM $jt WHERE obj_type='post' AND obj_id=$id" ),
				'review' => $rows( "SELECT * FROM $rt WHERE obj_type='post' AND obj_id=$id" ) );
			if ( fwrite( $fh, wp_json_encode( $b, JSON_UNESCAPED_UNICODE ) . "\n" ) === false || ! fflush( $fh ) ) { WP_CLI::error( 'Ghi file sao lưu lỗi, dừng.' ); }
			// Ghi thẳng bằng SQL: không chạy hook lưu bài (không dịch lại, không đăng mạng, không đổi ngày sửa)
			$wpdb->query( 'START TRANSACTION' );
			$good = $wpdb->query( "UPDATE $pm SET meta_value='$e' WHERE post_id IN ($in) AND meta_key='_db_tr_group'" ) !== false;
			$good = $good && $wpdb->query( $wpdb->prepare( "UPDATE $pm SET meta_value=%s WHERE post_id IN ($in) AND meta_key='_db_tr_hash' AND meta_value=%s", $new, $old ) ) !== false;
			$good = $good && $wpdb->query( "DELETE FROM $pm WHERE post_id=$e AND meta_key='_db_tr_hash'" ) !== false;
			$good = $good && $wpdb->insert( $pm, array( 'post_id' => $id, 'meta_key' => '_db_tr_hash', 'meta_value' => $new ) );
			foreach ( $move as $k ) {
				$good = $good && $wpdb->query( $wpdb->prepare( "INSERT INTO $pm (post_id, meta_key, meta_value) SELECT %d, meta_key, meta_value FROM (SELECT meta_key, meta_value FROM $pm WHERE post_id=%d AND meta_key=%s) x", $e, $id, $k ) ) !== false;
			}
			// Việc dịch và lịch sử kiểm duyệt theo bài gốc mới; bản Anh không còn là bản dịch, bản Việt coi như đã dịch xong
			$good = $good && $wpdb->query( $wpdb->prepare( "UPDATE $jt SET obj_id=%d, lang=IF(lang='en','vi',lang), status=IF(lang='vi','done',status), error=IF(lang='vi',NULL,error), src_hash=IF(src_hash=%s,%s,src_hash) WHERE obj_type='post' AND obj_id=%d", $e, $old, $new, $id ) ) !== false;
			$good = $good && $wpdb->query( "DELETE FROM $rt WHERE obj_type='post' AND obj_id=$id AND lang='en'" ) !== false;
			$good = $good && $wpdb->query( $wpdb->prepare( "UPDATE $rt SET obj_id=%d, src_hash=IF(src_hash=%s,%s,src_hash) WHERE obj_type='post' AND obj_id=%d", $e, $old, $new, $id ) ) !== false;
			// Việc kiểm tra đang chờ mang dấu vân tay cũ
			$good = $good && $wpdb->query( $wpdb->prepare( "UPDATE $jt j JOIN $rt r ON r.id=j.obj_id AND r.obj_type='post' AND r.obj_id=%d SET j.src_hash=%s WHERE j.obj_type IN ('review','verify') AND j.src_hash=%s", $e, $new, $old ) ) !== false;
			$wpdb->query( $good ? 'COMMIT' : 'ROLLBACK' );
			self::flush_ids( $all, $id, $e );
			if ( ! $good ) { WP_CLI::error( "Bài #$id lỗi SQL: " . $wpdb->last_error . ' — đã bỏ thay đổi của bài này, dừng.' ); }
		}
		if ( $fh ) { fclose( $fh ); }
		foreach ( $skip as $why => $list ) { WP_CLI::log( "Bỏ qua ($why): " . count( $list ) . ' — ' . implode( ', ', array_slice( $list, 0, 100 ) ) ); }
		WP_CLI::success( ( $dry ? 'Sẽ đổi ' : 'Đã đổi ' ) . "$ok bài sang bản gốc tiếng Anh." );
	}

	private static function flush_ids( array $ids, $a, $b ) {
		foreach ( $ids as $i ) { wp_cache_delete( (int) $i, 'post_meta' ); clean_post_cache( (int) $i ); }
		foreach ( array( $a, $b ) as $g ) { wp_cache_delete( 'db_ml_g_' . (int) $g, 'db_ml' ); }
	}

	/** Đưa các việc lỗi về hàng đợi */
	public function retry() {
		global $wpdb;
		$n = $wpdb->query( "UPDATE " . DB_ML_Queue::table() . " SET status='pending', attempts=0, error=NULL WHERE status='failed'" );
		WP_CLI::success( "Đưa lại $n việc vào hàng đợi." );
	}
}
WP_CLI::add_command( 'multilang', 'DB_ML_CLI' );
