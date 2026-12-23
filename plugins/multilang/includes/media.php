<?php
/**
 * Ảnh theo ngôn ngữ: mỗi bản dịch có bản ảnh riêng, tên file theo ngôn ngữ đó.
 *
 * Khi bản dịch được lưu (hook db_ml_translation_saved), mỗi ảnh của bài (ảnh đại diện + ảnh trong nội dung) được chép trên
 * Wasabi thành file mới (tên = slug của bản dịch, hoặc alt đã dịch), kèm mọi kích thước; một attachment mới trỏ vào file đó
 * (meta _db_img_src = ảnh gốc, _db_img_lang = ngôn ngữ, alt đã dịch). Bản dịch dùng attachment mới cho ảnh đại diện và nội dung.
 * Dịch lại bài: dùng lại attachment đã có. Logo coin/sàn và ảnh không nằm trên Wasabi: giữ nguyên.
 *
 * Lệnh: wp multilang localize-media [--lang=en] [--id=123]  (áp dụng cho bản dịch đã có)
 */
defined( 'ABSPATH' ) || exit;

final class DB_ML_Media {
	const M_SRC  = '_db_img_src';
	const M_LANG = '_db_img_lang';

	public static function init() {
		// Chép ảnh (tải về + đẩy lên Wasabi từng kích thước) chậm: chạy ở nền bằng WP-Cron, không trong request nhận kết quả dịch
		add_action( 'db_ml_translation_saved', array( __CLASS__, 'schedule' ), 10, 3 );
		add_action( 'db_ml_localize_media', array( __CLASS__, 'localize' ), 10, 3 );
		// Đổi / gỡ ảnh đại diện của bài tiếng Việt: các bản dịch đổi theo (trước đây chỉ chép khi dịch xong, đổi ảnh không làm bài phải dịch lại)
		add_action( 'added_post_meta', array( __CLASS__, 'thumb_changed' ), 10, 4 );
		add_action( 'updated_post_meta', array( __CLASS__, 'thumb_changed' ), 10, 4 );
		add_action( 'deleted_post_meta', array( __CLASS__, 'thumb_deleted' ), 10, 4 );
		// Đổi ảnh trong nội dung bài tiếng Việt: thay ảnh tương ứng trong bản dịch ngay (không chờ dịch lại cả bài)
		add_action( 'post_updated', array( __CLASS__, 'content_changed' ), 10, 3 );
		// URL ảnh có tên chữ zh/ko/ja: mã hoá % (trình duyệt tự làm, nhưng og:image, sitemap, máy đọc khác cần URL chuẩn)
		add_filter( 'wp_get_attachment_url', array( __CLASS__, 'encode_url' ), 99 );
		add_filter( 'wp_get_attachment_image_src', function ( $img ) { if ( is_array( $img ) && ! empty( $img[0] ) ) { $img[0] = DB_ML_Media::encode_url( $img[0] ); } return $img; }, 99 );
		add_filter( 'wp_calculate_image_srcset', function ( $src ) { foreach ( (array) $src as $k => $v ) { if ( ! empty( $v['url'] ) ) { $src[ $k ]['url'] = DB_ML_Media::encode_url( $v['url'] ); } } return $src; }, 99 );
	}

	/** Ảnh gốc của một ảnh theo ngôn ngữ (ảnh gốc: chính nó). So ảnh giữa hai bản của một bài luôn so bằng ảnh gốc này. */
	public static function root( $att ) {
		$att = (int) $att;
		return $att ? ( (int) get_post_meta( $att, self::M_SRC, true ) ?: $att ) : 0;
	}

	private static function wm() {
		return class_exists( 'DB_Wasabi_Media' ) ? DB_Wasabi_Media::get_instance() : null;
	}

	/** Xếp việc tạo ảnh theo ngôn ngữ cho bản dịch vừa lưu */
	public static function schedule( $tr_id, $src, $lang ) {
		$src_id = is_object( $src ) ? (int) $src->ID : (int) $src;
		if ( ! $src_id || $lang === DB_ML::post_lang( $src_id ) ) { return; }
		$args = array( (int) $tr_id, $src_id, (string) $lang );
		if ( ! wp_next_scheduled( 'db_ml_localize_media', $args ) ) { wp_schedule_single_event( time(), 'db_ml_localize_media', $args ); }
	}

	/** Bản dịch (trừ chính bài gốc) của một bài gốc: [lang => id] */
	private static function source_translations( $post_id ) {
		$p = get_post( $post_id );
		if ( ! $p || $p->post_type === 'attachment' || wp_is_post_revision( $p ) || ! DB_ML::is_source_post( $p ) ) { return array(); }
		return array_filter( DB_ML::post_translations( $p ), function ( $id ) use ( $p ) { return (int) $id !== (int) $p->ID; } );
	}

	/** Ảnh đại diện bài tiếng Việt vừa đặt/đổi: bản dịch dùng ngay ảnh mới, rồi xếp việc tạo bản ảnh theo ngôn ngữ */
	public static function thumb_changed( $meta_id, $post_id, $key, $value ) {
		if ( $key !== '_thumbnail_id' ) { return; }
		$att = (int) $value;
		foreach ( self::source_translations( $post_id ) as $lang => $tr ) {
			if ( ! $att ) { delete_post_meta( (int) $tr, '_thumbnail_id' ); continue; }
			$cur = (int) get_post_meta( (int) $tr, '_thumbnail_id', true );
			if ( $cur && self::root( $cur ) === self::root( $att ) ) { continue; } // đã là ảnh này (hoặc bản theo ngôn ngữ của nó)
			update_post_meta( (int) $tr, '_thumbnail_id', $att );
			// Chờ 2 phút cho ảnh mới đẩy lên Wasabi rồi mới chép bản theo ngôn ngữ
			$args = array( (int) $tr, (int) $post_id, (string) $lang );
			if ( ! wp_next_scheduled( 'db_ml_localize_media', $args ) ) { wp_schedule_single_event( time() + 120, 'db_ml_localize_media', $args ); }
		}
	}

	/** id ảnh trong nội dung theo thứ tự xuất hiện */
	private static function image_ids( $html ) {
		$out = array();
		if ( ! preg_match_all( '#<img\b[^>]*>#i', (string) $html, $m ) ) { return $out; }
		foreach ( $m[0] as $tag ) {
			$id = preg_match( '#wp-image-(\d+)#', $tag, $c ) ? (int) $c[1] : 0;
			if ( ! $id && preg_match( '#\ssrc="([^"]+)"#', $tag, $u ) ) { $id = self::id_by_url( $u[1] ); }
			$out[] = $id;
		}
		return $out;
	}

	/** Bài tiếng Việt vừa lưu mà nội dung đổi: đưa ảnh của mọi bản dịch về đúng ảnh của bản gốc ngay (không chờ dịch lại cả bài). */
	public static function content_changed( $post_id, $after, $before ) {
		if ( ! $after instanceof WP_Post || ! $before instanceof WP_Post || $after->post_content === $before->post_content ) { return; }
		if ( ! DB_ML::is_source_post( $post_id ) ) { return; }
		self::resync( $post_id );
	}

	/**
	 * Ảnh của bản dịch theo ảnh hiện tại của bản gốc (so theo thứ tự xuất hiện; bản theo ngôn ngữ tính là ảnh gốc của nó):
	 * - ảnh bản gốc đã xoá -> xoá khỏi bản dịch (cả khối ảnh / figure);
	 * - cùng số ảnh, ảnh thứ i khác -> đổi sang ảnh mới, giữ chữ mô tả đã dịch; 2 phút sau tạo bản theo ngôn ngữ;
	 * - ảnh mới thêm: vị trí nằm trong phần chữ phải dịch, có khi bài được dịch lại (đã xếp ưu tiên khi lưu);
	 * - ảnh đại diện khác -> đổi theo.
	 * @return int số bản dịch đã sửa
	 */
	public static function resync( $post_id, $only_tr = 0 ) {
		$src = get_post( $post_id );
		if ( ! $src ) { return 0; }
		$want = self::image_ids( $src->post_content );
		$want_root = array_map( array( __CLASS__, 'root' ), $want ); // bài gốc có thể đang dùng bản ảnh theo ngôn ngữ (bài tiếng Anh)
		$thumb = (int) get_post_meta( $src->ID, '_thumbnail_id', true );
		$n = 0;
		foreach ( self::source_translations( $src->ID ) as $lang => $tr ) {
			$tr = (int) $tr;
			if ( $only_tr && $tr !== (int) $only_tr ) { continue; }
			$changed = false;
			$cur = (int) get_post_meta( $tr, '_thumbnail_id', true );
			if ( self::root( $cur ) !== self::root( $thumb ) ) {
				if ( $thumb ) { update_post_meta( $tr, '_thumbnail_id', $thumb ); } else { delete_post_meta( $tr, '_thumbnail_id' ); }
				$changed = true;
			}
			$content = (string) get_post_field( 'post_content', $tr );
			$tdc = get_post_meta( $tr, 'tdc_content', true );
			$fix = function ( $html ) use ( $want, $want_root ) {
				// 1) bản dịch nhiều ảnh hơn bản gốc (bản gốc vừa xoá ảnh): bỏ các ảnh không còn trong bản gốc.
				//    Cùng số ảnh là ảnh bị thay, không phải bị xoá: sang bước 2 (đổi ảnh, không xoá).
				$have = self::image_ids( $html );
				if ( count( $have ) > count( $want ) ) {
					$drop = array();
					foreach ( $have as $id ) {
						if ( ! $id || count( $have ) - count( $drop ) <= count( $want ) ) { continue; }
						if ( ! in_array( self::root( $id ), $want_root, true ) ) { $drop[] = $id; }
					}
					if ( $drop ) { $html = self::remove_images( $html, $drop ); }
				}
				// 2) cùng số ảnh: ảnh thứ i phải là ảnh thứ i của bản gốc
				$have = self::image_ids( $html );
				if ( count( $have ) === count( $want ) ) {
					$map = array();
					foreach ( $have as $k => $id ) {
						if ( $id && $want[ $k ] && self::root( $id ) !== $want_root[ $k ] ) { $map[ $id ] = $want[ $k ]; }
					}
					if ( $map ) {
						$html = self::swap( $html, $map );
						foreach ( $map as $old => $new ) { $html = preg_replace( '#(<!--\s*wp:image\s*\{[^}]*"id":)' . (int) $old . '\b#', '${1}' . (int) $new, $html ); }
					}
				}
				return $html;
			};
			$new_content = $fix( $content );
			if ( $new_content !== $content ) {
				global $wpdb;
				$wpdb->update( $wpdb->posts, array( 'post_content' => $new_content ), array( 'ID' => $tr ) );
				if ( is_string( $tdc ) && $tdc !== '' ) { update_post_meta( $tr, 'tdc_content', wp_slash( $fix( $tdc ) ) ); }
				$changed = true;
			}
			if ( ! $changed ) { continue; }
			$n++;
			clean_post_cache( $tr );
			if ( function_exists( 'db_purge_urls' ) ) { db_purge_urls( array( get_permalink( $tr ) ) ); }
			// Chờ 2 phút cho ảnh mới đẩy lên Wasabi rồi mới chép bản theo ngôn ngữ
			$args = array( $tr, (int) $src->ID, (string) $lang );
			if ( ! wp_next_scheduled( 'db_ml_localize_media', $args ) ) { wp_schedule_single_event( time() + 120, 'db_ml_localize_media', $args ); }
		}
		return $n;
	}

	/** Bỏ các ảnh (id attachment) khỏi HTML: cả khối wp:image, thẻ figure chứa ảnh, hoặc thẻ img (kèm link bọc ngoài) */
	private static function remove_images( $html, array $ids ) {
		foreach ( $ids as $id ) {
			$id = (int) $id;
			$html = preg_replace( '#<!--\s*wp:image\s*\{[^}]*"id":' . $id . '\b[^}]*\}\s*-->.*?<!--\s*/wp:image\s*-->\s*#s', '', $html );
			$html = preg_replace( '#<figure\b[^>]*>(?:(?!</figure>).)*?wp-image-' . $id . '\b(?:(?!</figure>).)*</figure>\s*#s', '', $html );
			$html = preg_replace( '#(?:<a\b[^>]*>\s*)?<img\b[^>]*wp-image-' . $id . '\b[^>]*>(?:\s*</a>)?#', '', $html );
		}
		return $html;
	}

	public static function thumb_deleted( $meta_ids, $post_id, $key, $value ) {
		if ( $key !== '_thumbnail_id' ) { return; }
		foreach ( self::source_translations( $post_id ) as $tr ) { delete_post_meta( (int) $tr, '_thumbnail_id' ); }
	}

	/** Tên file $dir/$name.$ext đã có attachment dùng */
	private static function name_taken( $dir, $name, $ext ) {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key='_wp_attached_file' AND meta_value=%s LIMIT 1", $dir . '/' . $name . '.' . $ext ) );
	}

	/** @return int số ảnh đã đổi sang bản theo ngôn ngữ */
	public static function localize( $tr_id, $src, $lang ) {
		$tr = get_post( $tr_id );
		$src = get_post( $src );
		$wm = self::wm();
		if ( ! $tr || ! $src || $lang === DB_ML::post_lang( $src ) || ! $wm || ! $wm->is_configured() ) { return 0; }
		$slug = rawurldecode( $tr->post_name ) ?: sanitize_title( $tr->post_title );
		$map = array(); // id ảnh gốc => id ảnh theo ngôn ngữ

		$thumb = (int) get_post_meta( $src->ID, '_thumbnail_id', true );
		if ( $thumb ) {
			$new = self::lang_copy( $thumb, $lang, $slug, html_entity_decode( $tr->post_title, ENT_QUOTES, "UTF-8" ), $tr->ID );
			if ( $new ) { update_post_meta( $tr->ID, '_thumbnail_id', $new ); $map[ $thumb ] = $new; }
		}

		$content = (string) $tr->post_content;
		$k = 1;
		foreach ( self::content_images( $content, $lang ) as $att => $alt ) {
			if ( isset( $map[ $att ] ) ) { continue; }
			$name = ( $alt !== '' && $lang === 'en' ) ? sanitize_title( $alt ) : $slug . '-' . ( ++$k );
			$new = self::lang_copy( $att, $lang, $name, $alt !== "" ? $alt : html_entity_decode( $tr->post_title, ENT_QUOTES, "UTF-8" ), $tr->ID );
			if ( $new ) { $map[ $att ] = $new; }
		}
		if ( ! $map ) { return 0; }

		$new_content = self::swap( $content, $map );
		if ( $new_content !== $content ) {
			global $wpdb;
			$wpdb->update( $wpdb->posts, array( 'post_content' => $new_content ), array( 'ID' => $tr->ID ) );
			$tdc = get_post_meta( $tr->ID, 'tdc_content', true );
			if ( is_string( $tdc ) && $tdc !== '' ) { update_post_meta( $tr->ID, 'tdc_content', wp_slash( self::swap( $tdc, $map ) ) ); }
			clean_post_cache( $tr->ID );
		}
		return count( $map );
	}

	/** Ảnh trong nội dung: id attachment => alt (đã dịch) */
	private static function content_images( $html, $lang ) {
		$out = array();
		if ( ! preg_match_all( '#<img\b[^>]*>#i', $html, $m ) ) { return $out; }
		foreach ( $m[0] as $tag ) {
			$id = preg_match( '#wp-image-(\d+)#', $tag, $c ) ? (int) $c[1] : 0;
			if ( ! $id && preg_match( '#\ssrc="([^"]+)"#', $tag, $s ) ) { $id = self::id_by_url( $s[1] ); }
			if ( ! $id || get_post_type( $id ) !== 'attachment' || get_post_meta( $id, self::M_LANG, true ) === $lang ) { continue; } // đã là bản của ngôn ngữ này
			if ( $lang === DB_ML::SOURCE && self::root( $id ) === $id ) { continue; } // tiếng Việt dùng thẳng ảnh gốc
			$alt = preg_match( '#\salt="([^"]*)"#', $tag, $a ) ? html_entity_decode( $a[1], ENT_QUOTES, 'UTF-8' ) : '';
			$out[ $id ] = $out[ $id ] ?? trim( $alt );
		}
		return $out;
	}

	/** id attachment theo URL ảnh (kể cả bản thu nhỏ -300x200) */
	private static function id_by_url( $url ) {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( ! preg_match( '#(\d{4}/\d{2}/[^/]+)$#', rawurldecode( $path ), $p ) ) { return 0; }
		$file = preg_replace( '#-\d+x\d+(\.[a-z0-9]+)$#i', '$1', $p[1] );
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key='_wp_attached_file' AND meta_value=%s LIMIT 1", $file ) );
	}

	/** Đổi URL (mọi kích thước) và class wp-image-ID của ảnh gốc sang ảnh theo ngôn ngữ */
	private static function swap( $html, array $map ) {
		foreach ( $map as $old => $new ) {
			$pairs = self::file_pairs( $old, $new );
			foreach ( $pairs as $o => $n ) {
				// URL dạng thường và dạng mã hoá (tên file có chữ không phải ASCII)
				$html = str_replace( $o, self::enc( $n ), $html );
				if ( self::enc( $o ) !== $o ) { $html = str_replace( self::enc( $o ), self::enc( $n ), $html ); }
			}
			$html = preg_replace( '#wp-image-' . (int) $old . '\b#', 'wp-image-' . (int) $new, $html );
		}
		return $html;
	}

	/** Mã hoá phần đường dẫn có ký tự ngoài ASCII (giữ nguyên phần đã mã hoá) */
	public static function encode_url( $url ) {
		if ( ! is_string( $url ) || ! preg_match( '/[^\x00-\x7F]/', $url ) ) { return $url; }
		return preg_replace_callback( '/[^\x00-\x7F]+/', function ( $m ) { return rawurlencode( $m[0] ); }, $url );
	}

	private static function enc( $rel ) { return implode( '/', array_map( 'rawurlencode', explode( '/', $rel ) ) ); }

	/** [đường dẫn tương đối gốc => mới] cho file chính và mọi kích thước */
	private static function file_pairs( $old, $new ) {
		$mo = wp_get_attachment_metadata( $old );
		$mn = wp_get_attachment_metadata( $new );
		$fo = (string) get_post_meta( $old, '_wp_attached_file', true );
		$fn = (string) get_post_meta( $new, '_wp_attached_file', true );
		$out = array();
		if ( $fo && $fn ) { $out[ $fo ] = $fn; }
		$dir_o = dirname( $fo ); $dir_n = dirname( $fn );
		foreach ( (array) ( $mo['sizes'] ?? array() ) as $size => $s ) {
			if ( ! empty( $s['file'] ) && ! empty( $mn['sizes'][ $size ]['file'] ) ) { $out[ $dir_o . '/' . $s['file'] ] = $dir_n . '/' . $mn['sizes'][ $size ]['file']; }
		}
		return $out;
	}

	/** Tên file an toàn: chữ/số của mọi ngôn ngữ, nối bằng gạch ngang */
	private static function file_base( $name ) {
		$s = mb_strtolower( preg_replace( '/[^\p{L}\p{N}]+/u', '-', rawurldecode( (string) $name ) ) );
		$s = trim( preg_replace( '/-{2,}/', '-', $s ), '-' );
		$s = mb_substr( $s, 0, preg_match( '/[^\x00-\x7F]/', $s ) ? 40 : 70 );
		return trim( $s, '-' ) ?: 'image';
	}

	/** Bản ảnh theo ngôn ngữ của attachment $att (tạo nếu chưa có). Trả id hoặc 0. */
	public static function lang_copy( $att, $lang, $name, $alt, $parent = 0 ) {
		$att = self::root( $att );
		if ( $lang === DB_ML::SOURCE ) { return $att; } // tiếng Việt dùng thẳng ảnh gốc
		global $wpdb;
		$found = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT a.post_id FROM {$wpdb->postmeta} a JOIN {$wpdb->postmeta} b ON b.post_id=a.post_id AND b.meta_key=%s AND b.meta_value=%s
			 WHERE a.meta_key=%s AND a.meta_value=%d LIMIT 1", self::M_LANG, $lang, self::M_SRC, (int) $att ) );
		if ( $found && get_post( $found ) ) { return $found; }

		$wm = self::wm();
		$file = (string) get_post_meta( $att, '_wp_attached_file', true );
		if ( ! $wm || $file === '' || ! get_post_meta( $att, '_dbwm_offloaded', true ) ) { return 0; }
		$meta = wp_get_attachment_metadata( $att );
		$dir = dirname( $file );
		$ext = strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );
		$old_base = pathinfo( $file, PATHINFO_FILENAME );

		// Tên chưa dùng trong cùng thư mục
		$base = self::file_base( $name );
		$try = $base;
		for ( $i = 2; $i <= 50 && self::name_taken( $dir, $try, $ext ); $i++ ) { $try = $base . '-' . $i; }
		// Hết lượt mà tên vẫn trùng: thêm id ảnh gốc + chuỗi ngẫu nhiên (không bao giờ ghi đè file của ảnh khác trên Wasabi)
		while ( self::name_taken( $dir, $try, $ext ) ) { $try = $base . '-' . (int) $att . '-' . strtolower( wp_generate_password( 6, false, false ) ); }
		$base = $try;
		$new_file = $dir . '/' . $base . '.' . $ext;

		// Chép file chính + mọi kích thước (tải từ CDN, đẩy lên Wasabi với tên mới)
		if ( ! self::copy_object( $wm, $file, $new_file ) ) { return 0; } // file chính bắt buộc
		$new_meta = is_array( $meta ) ? $meta : array();
		$new_meta['file'] = $new_file;
		foreach ( (array) ( $meta['sizes'] ?? array() ) as $size => $s ) {
			if ( empty( $s['file'] ) ) { continue; }
			$nf = str_replace( $old_base, $base, $s['file'] );
			if ( $nf === $s['file'] ) { $nf = $base . '-' . $size . '.' . $ext; }
			if ( self::copy_object( $wm, $dir . '/' . $s['file'], $dir . '/' . $nf ) ) {
				$new_meta['sizes'][ $size ]['file'] = $nf;
			} else {
				unset( $new_meta['sizes'][ $size ] ); // kích thước không có trên Wasabi
			}
		}

		$up = wp_upload_dir();
		$id = wp_insert_attachment( array(
			'post_mime_type' => get_post_mime_type( $att ),
			'post_title'     => wp_strip_all_tags( $alt ),
			'post_status'    => 'inherit',
			'post_parent'    => (int) $parent,
		), $up['basedir'] . '/' . $new_file, (int) $parent, true );
		if ( is_wp_error( $id ) || ! $id ) { return 0; }
		update_post_meta( $id, '_wp_attached_file', $new_file );
		update_post_meta( $id, '_wp_attachment_metadata', $new_meta );
		update_post_meta( $id, '_wp_attachment_image_alt', wp_strip_all_tags( $alt ) );
		update_post_meta( $id, '_dbwm_offloaded', 1 );
		update_post_meta( $id, '_dbwm_s3_key', $new_file );
		update_post_meta( $id, self::M_SRC, (int) $att );
		update_post_meta( $id, self::M_LANG, $lang );
		return (int) $id;
	}

	/** Chép một file trên Wasabi: tải qua CDN công khai rồi đẩy với key mới */
	private static function copy_object( $wm, $from, $to ) {
		// ?v=: Cloudflare giữ bản cũ (chưa watermark) của link trần tới 1 năm; link có ?v= là bản hiện tại (mu-plugins/watermark.php)
		$r = wp_remote_get( $wm->public_url( self::enc( $from ) ) . ( class_exists( 'DB_Watermark' ) ? '?v=' . DB_Watermark::VER : '' ), array( 'timeout' => 30 ) );
		if ( is_wp_error( $r ) || wp_remote_retrieve_response_code( $r ) !== 200 ) { return false; }
		$tmp = wp_tempnam( basename( $to ) );
		file_put_contents( $tmp, wp_remote_retrieve_body( $r ) );
		$ok = $wm->put_file( $tmp, $to );
		@unlink( $tmp );
		return (bool) $ok && ! is_wp_error( $ok );
	}
}

add_action( 'init', array( 'DB_ML_Media', 'init' ) );

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	/**
	 * Tạo bản ảnh theo ngôn ngữ cho các bản dịch đã có.
	 *
	 * [--lang=<lang>]
	 * : Chỉ ngôn ngữ này (en|zh|ko|ja)
	 *
	 * [--id=<id>]
	 * : Chỉ bản dịch này
	 */
	/**
	 * Đưa ảnh (nội dung + ảnh đại diện) của bản dịch về đúng ảnh hiện tại của bài gốc.
	 *
	 * [--id=<id>]
	 * : Chỉ bài gốc này (mặc định: mọi bài đã xuất bản)
	 */
	WP_CLI::add_command( 'multilang resync-images', function ( $args, $assoc ) {
		global $wpdb;
		$ids = ! empty( $assoc['id'] ) ? array( (int) $assoc['id'] ) : $wpdb->get_col( $wpdb->prepare(
			"SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_status IN ('publish','future','private') AND p.ID > %d AND p.post_type IN ('" . implode( "','", array_map( 'esc_sql', DB_ML::post_types() ) ) . "') AND " . DB_ML::source_sql( 'p' ), 0 ) );
		$tot = 0;
		foreach ( $ids as $id ) {
			$n = DB_ML_Media::resync( (int) $id );
			if ( $n ) { $tot += $n; WP_CLI::log( "#$id " . get_the_title( $id ) . ": $n bản dịch" ); }
		}
		WP_CLI::success( "Đã sửa ảnh cho $tot bản dịch." );
	} );

	WP_CLI::add_command( 'multilang localize-media', function ( $args, $assoc ) {
		global $wpdb;
		$langs = ! empty( $assoc['lang'] ) ? array( $assoc['lang'] ) : DB_ML_Queue::TARGETS;
		$total = 0; $posts = 0;
		foreach ( $langs as $l ) {
			$tt = DB_ML::lang_tt_id( $l );
			$ids = ! empty( $assoc['id'] ) ? array( (int) $assoc['id'] ) : $wpdb->get_col( $wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->term_relationships} r ON r.object_id=p.ID AND r.term_taxonomy_id=%d WHERE p.post_status IN ('publish','future','private','draft')", $tt ) );
			foreach ( $ids as $id ) {
				$src = (int) get_post_meta( $id, DB_ML::M_GROUP, true );
				if ( ! $src || $src === (int) $id || DB_ML::post_lang( $id ) !== $l ) { continue; }
				$n = DB_ML_Media::localize( (int) $id, $src, $l );
				if ( $n ) { $posts++; $total += $n; WP_CLI::log( "$l #$id: $n ảnh" ); }
			}
		}
		WP_CLI::success( "Đã tạo/gắn $total ảnh theo ngôn ngữ cho $posts bản dịch." );
	} );
}
