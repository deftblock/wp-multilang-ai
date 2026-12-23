<?php
/**
 * Tự sửa số bằng code (21/12): không gọi AI, không dịch lại.
 *
 * Máy dịch local hay viết sai cỡ số khi đổi đơn vị ("100 tỷ USD" -> 100億ドル thay vì 1000億, "4 nghìn tỷ" -> "4.000 millones")
 * hoặc chép dấu kiểu Việt ("0,0061" trong bản tiếng Nhật). Lớp kiểm tra 1 (DB_ML_QA::scale_issues) bắt được đúng số gốc và số sai,
 * nên ở đây viết lại số sai theo quy ước chuẩn của ngôn ngữ đích ngay khi bản dịch được nộp, trước khi kiểm tra.
 * Chỉ thay khi chắc chắn: số sai đúng bằng số gốc nhân / chia 10^k, và sau khi thay lỗi cỡ số của đoạn đó phải hết.
 * Quy ước và số lần đã tự sửa hiện trong bảng "Lỗi đã học" (trang Máy dịch AI).
 */
defined( 'ABSPATH' ) || exit;

final class DB_ML_Numfix {
	const OPT = 'db_ml_numfix_log';

	/** Đơn vị lớn chuẩn của ngôn ngữ đích, từ lớn tới nhỏ: [giá trị, chữ số nhiều, chữ số ít] */
	const UNITS = array(
		'vi'    => array( array( 1e12, 'nghìn tỷ' ), array( 1e9, 'tỷ' ), array( 1e6, 'triệu' ) ),
		'en'    => array( array( 1e12, 'trillion' ), array( 1e9, 'billion' ), array( 1e6, 'million' ) ),
		'es'    => array( array( 1e12, 'billones', 'billón' ), array( 1e9, 'mil millones' ), array( 1e6, 'millones', 'millón' ) ),
		'pt'    => array( array( 1e12, 'trilhões', 'trilhão' ), array( 1e9, 'bilhões', 'bilhão' ), array( 1e6, 'milhões', 'milhão' ) ),
		'fr'    => array( array( 1e12, 'billions', 'billion' ), array( 1e9, 'milliards', 'milliard' ), array( 1e6, 'millions', 'million' ) ),
		'de'    => array( array( 1e12, 'Billionen', 'Billion' ), array( 1e9, 'Milliarden', 'Milliarde' ), array( 1e6, 'Millionen', 'Million' ) ),
		'tr'    => array( array( 1e12, 'trilyon' ), array( 1e9, 'milyar' ), array( 1e6, 'milyon' ) ),
		'ru'    => array( array( 1e12, 'трлн' ), array( 1e9, 'млрд' ), array( 1e6, 'млн' ) ),
		'ja'    => array( array( 1e12, '兆' ), array( 1e8, '億' ), array( 1e4, '万' ) ),
		'zh'    => array( array( 1e12, '万亿' ), array( 1e8, '亿' ), array( 1e4, '万' ) ),
		'zh-tw' => array( array( 1e12, '兆' ), array( 1e8, '億' ), array( 1e4, '萬' ) ),
		'ko'    => array( array( 1e12, '조' ), array( 1e8, '억' ), array( 1e4, '만' ) ),
	);
	const CJK = array( 'ja', 'zh', 'zh-tw', 'ko' );

	/** Dấu ngăn hàng nghìn, dấu thập phân của ngôn ngữ */
	public static function seps( $lang ) {
		if ( $lang === 'fr' ) { return array( "\u{202f}", ',' ); }
		return in_array( $lang, DB_ML_QA::COMMA_DEC, true ) ? array( '.', ',' ) : array( ',', '.' );
	}

	/** Viết số theo quy ước ngôn ngữ (giữ tối đa 4 chữ số lẻ, số nhỏ hơn 1 giữ 8) */
	public static function number( $n, $lang ) {
		list( $th, $dec ) = self::seps( $lang );
		$s = rtrim( rtrim( number_format( $n, abs( $n ) < 1 ? 8 : 4, '.', '' ), '0' ), '.' );
		list( $i, $f ) = array_pad( explode( '.', $s, 2 ), 2, '' );
		$i = strlen( $i ) > 4 || ( strlen( $i ) === 4 && ! in_array( $lang, self::CJK, true ) ) ? implode( $th, array_reverse( array_map( "strrev", str_split( strrev( $i ), 3 ) ) ) ) : $i;
		return $f === '' ? $i : $i . $dec . $f;
	}

	/** Viết số tiền / số lượng $v; $unit = bản dịch đang dùng chữ đơn vị (tỷ, 億, millones…) */
	public static function render( $v, $lang, $unit ) {
		if ( $unit && isset( self::UNITS[ $lang ] ) ) {
			foreach ( self::UNITS[ $lang ] as $u ) {
				if ( $v < $u[0] * 0.9999 ) { continue; }
				$n = $v / $u[0];
				if ( $lang === 'es' && $u[0] === 1e9 && abs( $n - 1 ) < 1e-9 ) { return 'mil millones'; }
				$word = ( abs( $n - 1 ) < 1e-9 && isset( $u[2] ) ) ? $u[2] : $u[1];
				return self::number( $n, $lang ) . ( in_array( $lang, self::CJK, true ) ? '' : ' ' ) . $word;
			}
		}
		return self::number( $v, $lang );
	}

	private static function unit_re() {
		static $re = null;
		if ( $re === null ) {
			$keys = array_keys( DB_ML_QA::UNITS );
			usort( $keys, function ( $a, $b ) { return mb_strlen( $b ) - mb_strlen( $a ); } );
			$re = implode( '|', array_map( function ( $u ) { return preg_quote( $u, '/' ); }, $keys ) );
		}
		return $re;
	}

	/** Số (kèm chữ đơn vị) trong chuỗi: [[chuỗi gốc, giá trị, có đơn vị]] */
	private static function tokens( $o, $lang ) {
		$re = '/(?<![\p{Latin}\d.,_])(\d+(?:(?:[.,]|[ \x{00a0}\x{202f}](?=\d{3}(?!\d)))\d+)*)(?:(\s*)(' . self::unit_re() . ')(?:(?<=\p{Latin})(?![\p{Latin}])|(?<!\p{Latin})))?/iu';
		preg_match_all( $re, $o, $m, PREG_SET_ORDER );
		$out = array();
		foreach ( $m as $x ) {
			$v = DB_ML_QA::num( preg_replace( '/[ \x{00a0}\x{202f}]/u', '', $x[1] ), $lang );
			$u = 1;
			if ( isset( $x[3] ) && $x[3] !== '' ) {
				$k = mb_strtolower( $x[3] );
				$u = DB_ML_QA::UNITS_LANG[ $lang ][ $k ] ?? DB_ML_QA::UNITS[ $k ] ?? DB_ML_QA::UNITS[ $x[3] ] ?? 1;
				if ( strlen( $x[3] ) === 1 && $u > 1 ) { $u = 1; $x[0] = $x[1]; } // k / m / b / t một chữ: không đụng tới
			}
			$out[] = array( $x[0], $v * $u, $u > 1 );
		}
		return $out;
	}

	private static function same( $x, $y ) { return abs( $x - $y ) <= max( 1e-9, 0.006 * abs( $x ) ); }

	private static function scale_count( $s, $o, $from, $lang ) {
		return count( DB_ML_QA::scale_issues( $s, $o, $from, $lang ) );
	}

	/**
	 * Sửa một đoạn: [chuỗi đã sửa, [[cũ, mới]]]. Chỉ giữ lần thay làm giảm lỗi cỡ số của đoạn.
	 */
	public static function fix_text( $s, $o, $from, $lang ) {
		$done = array();
		$before = self::scale_count( $s, $o, $from, $lang );
		if ( ! $before ) { return array( $o, $done ); }
		// 1. Dấu phẩy thập phân kiểu Việt trong ngôn ngữ dùng dấu chấm: "0,0061" -> "0.0061"
		if ( ! in_array( $lang, DB_ML_QA::COMMA_DEC, true ) && preg_match_all( '/(?<![\d.,])\d{1,3},\d{4,}(?![\d,])/u', $o, $m ) ) {
			foreach ( array_unique( $m[0] ) as $raw ) {
				$new = str_replace( ',', '.', $raw );
				$o2 = preg_replace( '/(?<![\d.,])' . preg_quote( $raw, '/' ) . '(?![\d,])/u', $new, $o );
				if ( self::scale_count( $s, $o2, $from, $lang ) < $before ) { $o = $o2; $done[] = array( $raw, $new ); $before = self::scale_count( $s, $o, $from, $lang ); }
			}
		}
		// 2. Sai cỡ số: số gốc v không có trong bản dịch, thay vào đó là w = v × 10^k
		$a = DB_ML_QA::amounts( $s, $from );
		for ( $round = 0; $round < 8 && $before; $round++ ) {
			$b = DB_ML_QA::amounts( $o, $lang );
			$changed = false;
			foreach ( $a as $v ) {
				if ( ! is_float( $v ) && ! is_int( $v ) ) { continue; }
				if ( $v <= 0 ) { continue; }
				foreach ( $b as $x ) { if ( self::same( $v, $x ) ) { continue 2; } }
				foreach ( self::tokens( $o, $lang ) as $t ) {
					list( $raw, $w, $unit ) = $t;
					if ( $w <= 0 ) { continue; }
					$k = (int) round( log10( $w / $v ) );
					if ( $k === 0 || abs( $k ) > 6 || ! self::same( $v, $w / pow( 10, $k ) ) ) { continue; }
					foreach ( $a as $y ) { if ( self::same( $w, $y ) ) { continue 2; } } // w cũng là một số của bản gốc
					$new = self::render( $v, $lang, $unit );
					$pos = strpos( $o, $raw );
					if ( $pos === false || $new === $raw ) { continue; }
					$o2 = substr_replace( $o, $new, $pos, strlen( $raw ) );
					$after = self::scale_count( $s, $o2, $from, $lang );
					if ( $after < $before ) {
						$o = $o2;
						$done[] = array( $raw, $new );
						$before = $after;
						$changed = true;
						break 2;
					}
				}
			}
			if ( ! $changed ) { break; }
		}
		return array( $o, $done );
	}

	/** Trường dữ liệu ứng với nhãn đoạn của DB_ML_QA::pairs: [khoá, chỉ số trong mảng items hoặc null] */
	private static function field( $type, $label, array $src ) {
		$map = array( 'Tiêu đề' => 'title', 'Tóm tắt' => 'excerpt', 'Tiêu đề SEO' => 'seo_title', 'Mô tả SEO' => 'seo_desc', 'Tên' => 'name', 'Chữ' => 'text' );
		if ( isset( $map[ $label ] ) ) { return array( $map[ $label ], null ); }
		if ( preg_match( '/^Mục (\d+)$/u', $label, $m ) ) { return array( 'items', (int) $m[1] - 1 ); }
		if ( strpos( $label, 'Đoạn' ) === 0 ) { return array( $type === 'post' ? 'content' : 'text', null ); }
		if ( strpos( $label, 'Mô tả' ) === 0 ) { return array( 'description', null ); }
		return array( null, null );
	}

	/**
	 * Sửa số của cả bản dịch (gọi khi nhận bản dịch, trước lớp kiểm tra 1). Trả bản dịch đã sửa (không sửa được gì: giữ nguyên).
	 * $log: ghi vào bảng Lỗi đã học (false khi chạy thử).
	 */
	public static function apply( $type, $obj_id, $lang, array $data, $log = true ) {
		try {
			return self::apply_inner( $type, $obj_id, $lang, $data, $log );
		} catch ( \Throwable $e ) {
			return $data; // lỗi trong bước tự sửa không được làm hỏng việc nộp bản dịch
		}
	}

	private static function apply_inner( $type, $obj_id, $lang, array $data, $log ) {
		if ( ! in_array( $type, array( 'post', 'term', 'string', 'data' ), true ) || ! class_exists( 'DB_ML_Review' ) ) { return $data; }
		$st = DB_ML_Review::source_state( $type, (int) $obj_id );
		if ( ! $st ) { return $data; }
		$from = $st['from'];
		$pp = DB_ML_QA::pairs( $type, $st['src'], $data );
		$src_all = array();
		foreach ( $pp['pairs'] as $p ) { foreach ( DB_ML_QA::amounts( (string) $p[1], $from ) as $x ) { $src_all[] = $x; } }
		$new = $data;
		$fixes = array();
		foreach ( $pp['pairs'] as $p ) {
			list( $label, $s, $o ) = $p;
			list( , $done ) = self::fix_text( (string) $s, (string) $o, $from, $lang );
			if ( ! $done ) { continue; }
			list( $key, $idx ) = self::field( $type, $label, $st['src'] );
			if ( ! $key ) { continue; }
			foreach ( $done as $d ) {
				list( $old, $rep ) = $d;
				$re = '/(?<![\p{Latin}\d.,_])' . preg_quote( $old, '/' ) . '(?![\d]|[.,]\d)' . ( preg_match( '/\p{Latin}$/u', $old ) ? '(?![\p{Latin}])' : '' ) . '/u';
				if ( $idx !== null ) {
					if ( ! isset( $new['items'][ $idx ] ) || ! is_string( $new['items'][ $idx ] ) ) { continue; }
					$field = &$new['items'][ $idx ];
				} else {
					if ( ! isset( $new[ $key ] ) || ! is_string( $new[ $key ] ) ) { continue; }
					$field = &$new[ $key ];
				}
				$cnt = preg_match_all( $re, $field );
				// Số sai xuất hiện nhiều chỗ: chỉ thay hết khi bản gốc không có số nào bằng nó (chỗ nào cũng sai)
				$wrong_everywhere = true;
				foreach ( self::tokens( $old, $lang ) as $t ) { foreach ( $src_all as $y ) { if ( self::same( $t[1], $y ) ) { $wrong_everywhere = false; } } }
				if ( $cnt === 1 || ( $cnt > 1 && $wrong_everywhere ) ) {
					$field = preg_replace( $re, str_replace( array( '\\', '$' ), array( '\\\\', '\$' ), $rep ), $field );
					$fixes[] = array( $label, $old, $rep );
				}
				unset( $field );
			}
		}
		if ( ! $fixes ) { return $data; }
		// Chỉ nhận khi lỗi nặng của cả bản dịch giảm và không có lỗi nặng mới
		$hard = function ( $d ) use ( $type, $st, $lang, $from ) {
			return array_map( function ( $i ) { return $i['where'] . '|' . $i['problem']; }, DB_ML_QA::hard( DB_ML_QA::check( DB_ML_QA::pairs( $type, $st['src'], $d ), $lang, $from ) ) );
		};
		$h0 = $hard( $data );
		$h1 = $hard( $new );
		if ( count( $h1 ) >= count( $h0 ) || array_diff( $h1, $h0 ) ) { return $data; }
		if ( $log ) { self::log( $type, (int) $obj_id, $lang, $fixes ); }
		return $new;
	}

	private static function log( $type, $id, $lang, array $fixes ) {
		$l = get_option( self::OPT, array() );
		$l = is_array( $l ) ? $l : array();
		$l += array( "hits" => array(), "last" => array() );
		$l['hits'][ $lang ] = ( $l['hits'][ $lang ] ?? 0 ) + count( $fixes );
		foreach ( $fixes as $f ) {
			array_unshift( $l['last'], array( 't' => time(), 'type' => $type, 'id' => $id, 'lang' => $lang, 'where' => $f[0], 'old' => $f[1], 'new' => $f[2] ) );
		}
		$l['last'] = array_slice( $l['last'] ?? array(), 0, 40 );
		update_option( self::OPT, $l, false );
	}

	/** Bảng quy ước số trong mục "Lỗi đã học" (trang Máy dịch AI) */
	public static function admin_box() {
		$l = get_option( self::OPT, array() );
		$hits = (array) ( $l['hits'] ?? array() );
		$langs = class_exists( 'DB_ML_Queue' ) ? array_merge( array( 'vi' ), DB_ML_Queue::targets() ) : array_keys( self::UNITS );
		echo '<h3 id="db-tw-numfix">Quy ước số (tự sửa bằng code)</h3>';
		echo '<p class="description">Bản dịch nộp lên được sửa số trước khi kiểm tra: số sai cỡ (gấp / nhỏ hơn 10, 100, 1.000… lần so với bản gốc) hoặc sai dấu phân cách được viết lại theo quy ước dưới đây. Không gọi AI, không dịch lại. Chỉ thay khi số sai đúng bằng số gốc nhân / chia lũy thừa của 10 và sau khi thay đoạn đó hết lỗi. ';
		echo 'Đã tự sửa <b>' . number_format_i18n( array_sum( $hits ) ) . '</b> số.</p>';
		echo '<table class="widefat striped" style="max-width:1200px"><thead><tr><th style="width:60px">Ngôn ngữ</th><th>Hàng nghìn / thập phân</th><th>Đơn vị lớn</th><th>Ví dụ: 100 tỷ · 4 nghìn tỷ · 3,875 tỷ · 1.137 · 0,0061</th><th style="width:90px">Đã tự sửa</th></tr></thead><tbody>';
		foreach ( $langs as $lang ) {
			if ( ! isset( self::UNITS[ $lang ] ) ) { continue; }
			list( $th, $dec ) = self::seps( $lang );
			$units = implode( ' · ', array_map( function ( $u ) { return DB_ML_QA::fmt_pub( $u[0] ) . ' = ' . $u[1]; }, self::UNITS[ $lang ] ) );
			$ex = implode( ' · ', array( self::render( 1e11, $lang, true ), self::render( 4e12, $lang, true ), self::render( 3.875e9, $lang, true ), self::number( 1137, $lang ), self::number( 0.0061, $lang ) ) );
			printf( '<tr><td>%s</td><td><code>%s</code> / <code>%s</code></td><td>%s</td><td><code>%s</code></td><td>%s</td></tr>',
				esc_html( strtoupper( $lang ) ), esc_html( $th === "\u{202f}" ? 'khoảng trắng hẹp' : $th ), esc_html( $dec ), esc_html( $units ), esc_html( $ex ), number_format_i18n( (int) ( $hits[ $lang ] ?? 0 ) ) );
		}
		echo '</tbody></table>';
		if ( ! empty( $l['last'] ) ) {
			echo '<p><b>Lần sửa gần đây</b></p><table class="widefat striped" style="max-width:1200px"><thead><tr><th style="width:110px">Lúc</th><th style="width:60px">Ngôn ngữ</th><th>Bài / mục</th><th>Bản dịch viết</th><th>Sửa thành</th></tr></thead><tbody>';
			foreach ( array_slice( $l['last'], 0, 15 ) as $f ) {
				$what = $f['type'] === 'post' ? '<a href="' . esc_url( get_edit_post_link( $f['id'] ) ) . '">#' . (int) $f['id'] . '</a>' : esc_html( $f['type'] . ' #' . $f['id'] );
				printf( '<tr><td>%s</td><td>%s</td><td>%s · %s</td><td><code>%s</code></td><td><code>%s</code></td></tr>', esc_html( wp_date( 'd/m H:i', (int) $f['t'] ) ),
					esc_html( strtoupper( $f['lang'] ) ), $what, esc_html( $f['where'] ), esc_html( $f['old'] ), esc_html( $f['new'] ) );
			}
			echo '</tbody></table>';
		}
	}
}
