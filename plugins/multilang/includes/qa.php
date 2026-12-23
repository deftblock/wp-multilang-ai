<?php
/**
 * Lớp 1 kiểm tra bản dịch: luật tự động, chạy trên máy chủ mỗi khi nhận bản dịch.
 *
 * pairs()  ghép từng đoạn gốc với đoạn dịch (bài: tiêu đề, tóm tắt, SEO, từng khối nội dung).
 * check()  trả danh sách lỗi:
 *   hard  chắc chắn sai: rỗng, lời thừa của model, lẫn chữ viết của ngôn ngữ khác, chưa dịch / còn nhiều tiếng Việt,
 *         số khối nội dung lệch bản gốc. Máy chủ trả việc về cho worker dịch lại kèm lý do.
 *   soft  đáng ngờ: số tiền / phần trăm / năm không khớp sau khi quy đổi đơn vị (triệu, tỷ, million, 万, 亿, 억…),
 *         còn vài chữ tiếng Việt (có thể là tên riêng). Gửi kèm cho máy kiểm tra (lớp 2) để xem kỹ.
 */
defined( 'ABSPATH' ) || exit;

final class DB_ML_QA {
	const VI = 'ăâđêôơưạảấầẩẫậắằẳẵặẹẻẽếềểễệỉịọỏốồổỗộớờởỡợụủứừửữựỳỵỷỹ';
	const HAN = '\x{3400}-\x{4dbf}\x{4e00}-\x{9fff}';
	const KANA = '\x{3040}-\x{30ff}';
	const KANA_ZH = '\x{3040}-\x{30fa}\x{30fc}-\x{30ff}'; // trừ ・ (U+30FB): bản tiếng Trung hay dùng làm dấu chấm giữa tên, lúc lưu đổi thành ·
	const HANGUL = '\x{1100}-\x{11ff}\x{ac00}-\x{d7af}';

	/* ---------- Ghép đoạn gốc / đoạn dịch ---------- */

	/** Chữ thuần một dòng */
	public static function plain( $s ) {
		$s = preg_replace( '/\[\/?[a-zA-Z_][^\]]*\]/', ' ', (string) $s ); // shortcode
		$s = html_entity_decode( wp_strip_all_tags( $s ), ENT_QUOTES, 'UTF-8' );
		return trim( preg_replace( '/[\s\x{00a0}]+/u', ' ', $s ) );
	}

	/** Các khối chữ của nội dung HTML (đoạn, tiêu đề, mục danh sách, ô bảng…), theo thứ tự */
	public static function blocks( $html ) {
		$s = preg_replace( '/\[\/?[a-zA-Z_][^\]]*\]/', "\n", (string) $html );
		$s = preg_replace( '/<!--.*?-->/s', "\n", $s );
		$s = preg_replace( '@<(script|style)[^>]*>.*?</\1>@si', "\n", $s );
		$s = preg_replace( '@</?(p|div|h[1-6]|li|ul|ol|table|thead|tbody|tr|td|th|blockquote|figure|figcaption|section|article|pre|dl|dt|dd)\b[^>]*>|<br\s*/?>@i', "\n", $s );
		$out = array();
		foreach ( explode( "\n", $s ) as $line ) {
			$t = self::plain( $line );
			if ( $t !== '' ) { $out[] = $t; }
		}
		return $out;
	}

	/**
	 * Cặp [nhãn, gốc, dịch] của một bản dịch.
	 * @param string $type post|term|string|data
	 * @param array  $src  trường bản gốc (post_payload, term_payload, {text}, data job_payload)
	 * @param array  $out  dữ liệu worker trả về
	 * @return array{pairs: array, aligned: bool, note: string}
	 */
	public static function pairs( $type, array $src, array $out ) {
		$pairs = array();
		$aligned = true;
		$note = '';
		$one = function ( $label, $s, $o ) use ( &$pairs ) {
			$s = self::plain( $s );
			if ( $s !== '' ) { $pairs[] = array( $label, $s, self::plain( $o ) ); }
		};
		$many = function ( $label, $s, $o ) use ( &$pairs, &$aligned, &$note ) {
			$a = self::blocks( $s );
			$b = self::blocks( $o );
			if ( count( $a ) !== count( $b ) ) {
				$aligned = false;
				$note = sprintf( '%s: bản gốc %d khối chữ, bản dịch %d khối', $label, count( $a ), count( $b ) );
				return;
			}
			foreach ( $a as $i => $s1 ) { $pairs[] = array( $label . ' ' . ( $i + 1 ), $s1, $b[ $i ] ); }
		};
		if ( $type === 'post' ) {
			$one( 'Tiêu đề', $src['title'] ?? '', $out['title'] ?? '' );
			$one( 'Tóm tắt', $src['excerpt'] ?? '', $out['excerpt'] ?? '' );
			$one( 'Tiêu đề SEO', $src['seo_title'] ?? '', $out['seo_title'] ?? '' );
			$one( 'Mô tả SEO', $src['seo_desc'] ?? '', $out['seo_desc'] ?? '' );
			$many( 'Đoạn', $src['content'] ?? '', $out['content'] ?? '' );
		} elseif ( $type === 'term' ) {
			$one( 'Tên', $src['name'] ?? '', $out['name'] ?? '' );
			$many( 'Mô tả', $src['description'] ?? '', $out['description'] ?? '' );
			$one( 'Tiêu đề SEO', $src['seo_title'] ?? '', $out['seo_title'] ?? '' );
			$one( 'Mô tả SEO', $src['seo_desc'] ?? '', $out['seo_desc'] ?? '' );
		} elseif ( $type === 'string' ) {
			$one( 'Chữ', $src['text'] ?? '', $out['text'] ?? '' );
		} elseif ( $type === 'data' ) {
			if ( ( $src['format'] ?? '' ) === 'items' ) {
				$o = array_values( (array) ( $out['items'] ?? array() ) );
				foreach ( array_values( (array) ( $src['items'] ?? array() ) ) as $i => $s1 ) { $one( 'Mục ' . ( $i + 1 ), $s1, $o[ $i ] ?? '' ); }
			} else {
				$many( 'Đoạn', $src['text'] ?? '', $out['text'] ?? '' );
			}
		}
		return array( 'pairs' => $pairs, 'aligned' => $aligned, 'note' => $note );
	}

	/* ---------- Luật ---------- */

	/** Chữ riêng của tiếng Việt (bỏ â ê ô: tiếng Pháp/Bồ/Thổ cũng có) */
	const VI_STRICT = 'ăđơưạảấầẩẫậắằẳẵặẹẻẽếềểễệỉịọỏốồổỗộớờởỡợụủứừửữựỳỵỷỹ';
	const LATIN_DIACRITIC = array( 'es', 'pt', 'fr', 'de', 'tr' );
	const CYRILLIC = '\x{0400}-\x{04ff}';

	private static function vi_words( $s, $lang = null ) {
		$set = in_array( $lang, self::LATIN_DIACRITIC, true ) ? self::VI_STRICT : self::VI;
		preg_match_all( '/\S*[' . $set . ']\S*/iu', $s, $m );
		return $m[0];
	}

	/** Ký tự thuộc chữ viết $re có trong $o mà bản gốc $s không có (tên riêng viết sẵn bằng chữ đó thì bỏ qua) */
	private static function foreign( $s, $o, $re ) {
		preg_match_all( '/[' . $re . ']/u', $o, $m );
		return array_values( array_diff( array_unique( $m[0] ), preg_split( '//u', $s, -1, PREG_SPLIT_NO_EMPTY ) ) );
	}

	/**
	 * @param array  $pp   kết quả pairs()
	 * @param string $lang ngôn ngữ đích
	 * @param string $from ngôn ngữ gốc (vi, en)
	 * @return array danh sách {level, where, problem, src, out}
	 */
	public static function check( array $pp, $lang, $from = 'vi' ) {
		$iss = array();
		$add = function ( $level, $where, $problem, $s = '', $o = '' ) use ( &$iss ) {
			$iss[] = array( 'level' => $level, 'where' => $where, 'problem' => $problem, 'src' => mb_substr( $s, 0, 400 ), 'out' => mb_substr( $o, 0, 400 ) );
		};
		if ( ! $pp['aligned'] ) { $add( 'hard', 'Cấu trúc', 'Số khối chữ của bản dịch lệch bản gốc (' . $pp['note'] . '): có đoạn bị gộp, tách hoặc mất.' ); }
		$names = array( 'en' => 'tiếng Anh', 'zh' => 'tiếng Trung', 'ja' => 'tiếng Nhật', 'ko' => 'tiếng Hàn', 'vi' => 'tiếng Việt',
			'zh-tw' => 'tiếng Trung phồn thể', 'es' => 'tiếng Tây Ban Nha', 'pt' => 'tiếng Bồ Đào Nha', 'ru' => 'tiếng Nga', 'tr' => 'tiếng Thổ Nhĩ Kỳ', 'de' => 'tiếng Đức', 'fr' => 'tiếng Pháp' );
		$latin_bad = array( 'chữ Hán' => self::HAN, 'chữ kana' => self::KANA, 'chữ Hàn' => self::HANGUL, 'chữ Kirin' => self::CYRILLIC );
		// Chữ viết không được xuất hiện trong bản dịch (trừ khi bản gốc có sẵn)
		$bad = array(
			'en' => array( 'chữ Hán' => self::HAN, 'chữ kana' => self::KANA, 'chữ Hàn' => self::HANGUL ),
			'zh' => array( 'chữ kana (Nhật)' => self::KANA_ZH, 'chữ Hàn' => self::HANGUL ),
			'ja' => array( 'chữ Hàn' => self::HANGUL ),
			'ko' => array( 'chữ kana (Nhật)' => self::KANA ),
			'vi' => array(),
			'zh-tw' => array( 'chữ kana (Nhật)' => self::KANA_ZH, 'chữ Hàn' => self::HANGUL ),
			'ru' => array( 'chữ Hán' => self::HAN, 'chữ kana' => self::KANA, 'chữ Hàn' => self::HANGUL ),
			'es' => $latin_bad, 'pt' => $latin_bad, 'tr' => $latin_bad, 'de' => $latin_bad, 'fr' => $latin_bad,
		);
		$need = array( 'zh' => self::HAN, 'zh-tw' => self::HAN, 'ja' => self::HAN . self::KANA, 'ko' => self::HANGUL, 'ru' => self::CYRILLIC );
		foreach ( $pp['pairs'] as $p ) {
			list( $where, $s, $o ) = $p;
			if ( ! preg_match( '/\p{L}/u', $s ) ) { continue; }
			if ( $o === '' ) { $add( 'hard', $where, 'Bản dịch rỗng.', $s, $o ); continue; }
			$noted = preg_match( '/lưu ý|chú ý|ghi chú|note/iu', $s );
			if ( preg_match( '/^\s*(here is|here\'s|sure[,!]|translation\s*:|translated text|以下是|翻译[:：]|翻訳[:：]|번역[:：])|<\/?think>|\(translator/iu', $o )
				|| ( ! $noted && preg_match( '/^\s*note\s*:|\(note\b/iu', $o ) ) ) {
				$add( 'hard', $where, 'Có lời thừa của model (giải thích, ghi chú) trong bản dịch.', $s, $o );
			}
			foreach ( $bad[ $lang ] ?? array() as $label => $re ) {
				$f = self::foreign( $s, $o, $re );
				if ( $f ) { $add( 'hard', $where, 'Bản ' . $names[ $lang ] . ' lẫn ' . $label . ': ' . implode( '', array_slice( $f, 0, 12 ) ), $s, $o ); }
			}
			$en_low = $from === 'en' ? preg_match_all( "/(?<![\\p{L}\\p{N}'-])\\p{Ll}{2,}/u", $s ) : 0; // số từ viết thường của bản gốc tiếng Anh
			if ( $lang === 'vi' && $en_low >= 5 && ! self::vi_words( $o ) ) {
				$add( 'hard', $where, 'Chưa dịch: không có chữ tiếng Việt.', $s, $o );
			}
			if ( $lang !== 'vi' ) {
				// Chữ tiếng Việt viết hoa có sẵn trong bản gốc: tên riêng (Nguyễn Văn A, Hà Nội), chỉ ghi nghi ngờ
				$src_words = array_flip( preg_split( '/\s+/u', $s ) );
				$proper = array();
				$vw = array();
				foreach ( self::vi_words( $o, $lang ) as $w ) {
					if ( isset( $src_words[ $w ] ) && preg_match( '/^\p{Lu}/u', $w ) ) { $proper[] = $w; } else { $vw[] = $w; }
				}
				$words = max( 1, count( preg_split( '/\s+/u', $o ) ) );
				// Giống hệt bản gốc chỉ là lỗi khi bản gốc còn từ tiếng Việt viết thường (tên người "Trần Minh Khôi", "Quỹ Labs Co." giữ nguyên là đúng)
				$vi_low = array_filter( self::vi_words( $s, $lang ), function ( $w ) { return ! preg_match( '/^[^\p{L}]*\p{Lu}/u', $w ); } );
				if ( ( $from === 'vi' && $o === $s && $vi_low ) || ( $from === 'en' && $o === $s && $en_low >= 5 ) ) {
					$add( 'hard', $where, 'Chưa dịch: bản dịch giống hệt bản gốc.', $s, $o );
				} elseif ( count( $vw ) >= 3 || ( count( $vw ) >= 2 && count( $vw ) / $words > 0.2 ) ) {
					$add( 'hard', $where, 'Còn tiếng Việt chưa dịch: ' . implode( ' ', array_slice( $vw, 0, 8 ) ), $s, $o );
				} elseif ( $vw || $proper ) {
					$add( 'soft', $where, 'Còn chữ tiếng Việt (có thể là tên riêng): ' . implode( ' ', array_merge( $vw, $proper ) ), $s, $o );
				}
				if ( count( self::vi_words( $s ) ) >= 2 && ! preg_match( '/\p{L}/u', $o ) ) {
					$add( 'hard', $where, 'Bản dịch mất hết chữ, chỉ còn dấu câu.', $s, $o );
				} elseif ( isset( $need[ $lang ] ) && ( count( self::vi_words( $s ) ) >= 2 || $en_low >= 5 ) && ! preg_match( '/[' . $need[ $lang ] . ']/u', $o ) ) {
					// Bản ngắn toàn chữ Latin (SNS, DeFi…) có thể đúng: chỉ ghi nghi ngờ
					$add( mb_strlen( $o ) <= 12 ? 'soft' : 'hard', $where, 'Không có chữ ' . $names[ $lang ] . ': có thể chưa dịch hoặc dịch nhầm ngôn ngữ.', $s, $o );
				}
			}
			// Bản dịch chỉ được dịch, không thêm chữ (lỗi thật đã gặp: tự thêm năm, trả lời câu hỏi thay vì dịch, lặp vòng, dịch nhầm sang tiếng Trung)
			foreach ( self::added_text( $s, $o, $lang, $from ) as $msg ) { $add( 'hard', $where, $msg, $s, $o ); }
			foreach ( self::scale_issues( $s, $o, $from, $lang ) as $msg ) { $add( 'hard', $where, $msg, $s, $o ); }
			foreach ( self::number_issues( $s, $o, $from, $lang ) as $msg ) { $add( 'soft', $where, $msg, $s, $o ); }
		}
		return $iss;
	}

	/** Dấu hiệu bản dịch có chữ không có trong bản gốc: danh sách lý do (rỗng = không thấy) */
	public static function added_text( $s, $o, $lang, $from = 'vi' ) {
		$out = array();
		// Link / nguồn model tự thêm (vd. https://www.coindesk.com/... cuối đoạn)
		$url = '#https?://[^\s<>"\')]+|www\.[a-z0-9-]+\.[a-z]{2,}[^\s<>"\')]*#i';
		preg_match_all( $url, $s, $us );
		preg_match_all( $url, $o, $uo );
		if ( array_diff( $uo[0], $us[0] ) ) { $out[] = 'Bản dịch có đường link không có trong bản gốc: không được thêm link/nguồn.'; }
		// Chữ của lời nhắc nội bộ (thẻ giữ chỗ, yêu cầu sửa bản dịch) lọt vào bản dịch
		if ( preg_match( '/标签|標籤|(?<![\x{30a1}-\x{30fa}\x{30fc}])タグ(?![\x{30a1}-\x{30fa}\x{30fc}])|(?<![\x{ac00}-\x{d7af}])태그|placeholder|<\s*\/?\s*[gx]\d|翻译|翻譯|翻訳|번역|traducci|tradução|traduction|Übersetzung|\bçeviri(?:si|ler\w*|nin|ye|de)?\b|\btranslation\b/iu', $o )
			&& ! preg_match( '/(?<!giao )\bdịch\b(?! vụ)|\bthẻ\b|\btags?\b|\btab\b|\bnhãn\b|placeholder|translat/iu', $s ) ) { // bản gốc tự nói về dịch / thẻ / nhãn
			$out[] = 'Bản dịch lẫn chữ của lời nhắc / nói về việc dịch: chỉ được trả bản dịch của bản gốc.';
		}
		// Năm 19xx/20xx đứng riêng không có trong bản gốc (bỏ qua số lớn như 2000万, 1.900)
		$sd = preg_replace( '/(?<=\d)[.,\s](?=\d{3}\b)/u', '', $s );
		preg_match_all( '/(?:19|20)\d\d/', $sd, $ys );
		preg_match_all( '/(?<![\d.,])(?:19|20)\d\d(?![\d.,]*\d)(?!\s*(?:万|萬|亿|億|만|억|천|千|百|%|ドル|美元|달러))/u', $o, $yo );
		$extra = array_values( array_diff( array_unique( $yo[0] ), $ys[0] ) );
		if ( $extra ) { $out[] = 'Bản dịch có năm không có trong bản gốc (' . implode( ', ', $extra ) . '): không được thêm năm/ngày.'; }
		// Câu hỏi ngắn (tiêu đề mục) bị trả lời thay vì dịch
		$t = trim( $o );
		if ( mb_strlen( trim( $s ) ) <= 120 && preg_match( '/[?？]\s*$/u', $s ) && ! preg_match( '/[?？]/u', $o )
			&& ! preg_match( '/(?:か|かな|の|だろう|でしょう|까|까요|나요|는가|은가|가|니|吗|呢|么|嗎)\s*[。.．]?\s*$/u', $t )
			&& ! preg_match( '/(?:理由|原因|影響|影响|方法|とは|이유|영향|방법|란|이란|\bwhy\b.*|\bhow\b.*)\s*[。.]?\s*$/iu', $t ) ) {
			$out[] = 'Bản gốc là câu hỏi nhưng bản dịch không phải câu hỏi: chỉ dịch câu hỏi, không trả lời.';
		}
		if ( preg_match( '/(.{12,}?)(?:\s*\1){2,}/us', $o, $m ) && ! preg_match( '/' . preg_quote( $m[1], '/' ) . '\s*' . preg_quote( $m[1], '/' ) . '/u', $s ) ) {
			$out[] = 'Bản dịch lặp lại cùng một cụm nhiều lần.';
		}
		// Mã / tên có cả chữ và số (H200, GPT-6.2, BN254…) phải còn trong bản dịch (phần tên có thể phiên âm: Bitcoin2X -> 비트코인2X)
		$flat = mb_strtolower( preg_replace( '/[\s-]/u', '', $o ) );
		preg_match_all( '/(?<![\w-])(?=[A-Za-z0-9.-]*[A-Za-z])(?=[A-Za-z0-9.-]*\d)[A-Za-z0-9][A-Za-z0-9.-]*[A-Za-z0-9](?![\w-])/', preg_replace( '/%\d*\$?[sdf]|\{[a-z_]+\}/', ' ', $s ), $cm ); // bỏ biến %s, {ten}
		$lost = array();
		foreach ( array_unique( $cm[0] ) as $c ) {
			// Bản gốc tiếng Anh: cụm có số được dịch ("Q3", "10-year", "near-900-page", "600,000-parameter"), chữ số vẫn được kiểm tra riêng; giống _EN_SOFT_CODE_RE của worker
			if ( $from === 'en' && preg_match( '/^(?:Q[1-4]|[1-4]Q|[1-4]Q\d{2,4}|Q[1-4]-Q[1-4]|H[12]|[12]H|FY\d{2,4}|(?:mid|early|late|pre|post|sub|non|near|nearly|end|over|under|about|top)-\d.*|\d[\d.,]*(?:-[a-z]+)+|\d[\d.,]*(?:bn|mn|tn|bps|bp|pc|h|hr|hrs|min|yr|mo)|\d+-\d+[a-z]*)$/i', $c ) ) { continue; }
			// 14h, 10x, 51GB, 6.000MW, 160-bit…: đơn vị được viết theo ngôn ngữ đích (6.000MW -> 6,000MW / 6 000 МВт); giống UNIT_RE của worker
			if ( preg_match( '/^\d{1,3}(?:[.,]\d{3})*(?:[.,]\d+)?-?(?:h\d*|x|k|m|b|t|gb|mb|tb|kb|kg|km|cm|mm|nm|ms|s|pm|am|p|th|st|nd|rd|bit|bits|byte|bytes|mw|gw|kw|tw|mwh|gwh|kwh|twh|w|v|ghz|mhz|khz|hz|gbps|mbps|tbps|ha|l|ml|tons?)$/i', $c )
				|| preg_match( '/^\d+(?:[.,]\d+)?(?:h\d*|x|k|m|b|t|gb|mb|tb|kb|kg|km|cm|mm|ms|s|pm|am|p|th|st|nd|rd)$/i', $c ) ) { continue; }
			if ( strpos( $flat, strtolower( str_replace( '-', '', $c ) ) ) !== false ) { continue; }
			// Thập niên / thế kỷ / số thứ tự (1990s, 14th-century, 2nd) được dịch theo ngôn ngữ: chỉ cần còn con số
			if ( preg_match( '/^(\d{1,4})(?:s|st|nd|rd|th)(?:-[a-z]+)?$/i', $c, $dm ) ) { if ( strpos( $flat, $dm[1] ) !== false ) { continue; } }
			// Số nhiều tiếng Anh của mã (A100s, LLMs…): mã gốc còn là được
			if ( preg_match( '/^(.*\d)s$/i', $c, $pm ) && strpos( $flat, strtolower( str_replace( '-', '', $pm[1] ) ) ) !== false ) { continue; }
			preg_match_all( '/\d+(?:[.,]\d+)*[A-Za-z]*/', $c, $parts );
			$ok = true;
			foreach ( $parts[0] as $pt ) { if ( strpos( $flat, strtolower( $pt ) ) === false ) { $ok = false; break; } }
			if ( ! $ok ) { $lost[] = $c; }
		}
		if ( $lost ) { $out[] = 'Bản dịch làm mất / đổi mã hoặc tên có số: ' . implode( ', ', array_slice( $lost, 0, 5 ) ) . ' (phải giữ nguyên).'; }
		// Độ dài lệch nhiều so với bản gốc (đo bằng số ký tự CJK + số từ chữ cái): bỏ sót hoặc thêm nội dung
		$cjk = '\x{3040}-\x{30ff}\x{3400}-\x{9fff}\x{ac00}-\x{d7af}';
		$size = function ( $x ) use ( $cjk ) { return preg_match_all( '/[' . $cjk . ']|[^\W\d_' . $cjk . ']+/u', $x ); };
		$r = array( 'en' => 0.84, 'zh' => 1.34, 'zh-tw' => 1.34, 'ja' => 2.06, 'ko' => 1.84 )[ $lang ] ?? 1.0;
		if ( $from === 'en' && $lang !== 'en' ) { $r /= 0.84; } // tỷ lệ đo trên bản gốc tiếng Việt; tiếng Anh ít chữ hơn
		$a = $size( $s ); $b = $size( $o );
		if ( $a >= 15 && $b < 0.35 * $r * $a ) { $out[] = 'Bản dịch ngắn hơn nhiều so với bản gốc: có thể bỏ sót nội dung.'; }
		elseif ( $a >= 6 && $b > 2.8 * $r * $a + 8 ) { $out[] = 'Bản dịch dài hơn nhiều so với bản gốc: có thể thêm nội dung.'; }
		if ( $lang === 'ja' && preg_match_all( '/[' . self::HAN . ']/u', $o ) >= 40 && ! preg_match( '/[' . self::KANA . ']/u', $o ) ) {
			$out[] = 'Bản tiếng Nhật không có kana: có thể đã dịch sang tiếng Trung.';
		}
		return $out;
	}

	public static function hard( array $issues ) {
		return array_values( array_filter( $issues, function ( $i ) { return $i['level'] === 'hard'; } ) );
	}

	/** Một dòng tóm tắt lỗi (gửi cho worker khi trả việc về) */
	public static function summary( array $issues, $max = 4 ) {
		$out = array();
		foreach ( array_slice( $issues, 0, $max ) as $i ) { $out[] = $i['where'] . ': ' . $i['problem']; }
		return implode( ' | ', $out ) . ( count( $issues ) > $max ? ' | …' : '' );
	}

	/* ---------- Số tiền, phần trăm, năm ---------- */

	const UNITS = array(
		'nghìn tỷ' => 1e12, 'ngàn tỷ' => 1e12, 'triệu tỷ' => 1e15, 'nghìn' => 1e3, 'ngàn' => 1e3, 'triệu' => 1e6, 'tỷ' => 1e9, 'tỉ' => 1e9,
		'thousand' => 1e3, 'million' => 1e6, 'billion' => 1e9, 'trillion' => 1e12, 'quadrillion' => 1e15, 'bn' => 1e9, 'mn' => 1e6,
		'k' => 1e3, 'm' => 1e6, 'b' => 1e9, 't' => 1e12,
		'万亿' => 1e12, '千亿' => 1e11, '千万' => 1e7, '百万' => 1e6, '十万' => 1e5, '亿' => 1e8, '億' => 1e8, '万' => 1e4, '萬' => 1e4, '千' => 1e3, '兆' => 1e12,
		'萬億' => 1e12, '千億' => 1e11, '百億' => 1e10, '百亿' => 1e10, '十億' => 1e9, '十亿' => 1e9, '千萬' => 1e7, '百萬' => 1e6, '十萬' => 1e5,
		'천억' => 1e11, '백억' => 1e10, '십억' => 1e9,
		'천만' => 1e7, '백만' => 1e6, '십만' => 1e5, '만' => 1e4, '억' => 1e8, '조' => 1e12, '천' => 1e3,
		// Châu Âu, Thổ, Nga (17/12: thiếu các chữ này nên "1,2 milyar", "74,3 bilhões", "2.500 millones" bị báo sai số)
		'mil millones' => 1e9, 'millones' => 1e6, 'millón' => 1e6, 'billones' => 1e12, 'billón' => 1e12,
		'bilhões' => 1e9, 'bilhão' => 1e9, 'milhões' => 1e6, 'milhão' => 1e6, 'trilhões' => 1e12, 'trilhão' => 1e12, 'mil' => 1e3,
		'milliards' => 1e9, 'milliard' => 1e9, 'millions' => 1e6, 'billions' => 1e9, 'trillions' => 1e12,
		'milliarden' => 1e9, 'milliarde' => 1e9, 'mrd' => 1e9, 'millionen' => 1e6, 'mio' => 1e6, 'billionen' => 1e12, 'tausend' => 1e3,
		'milyar' => 1e9, 'milyon' => 1e6, 'trilyon' => 1e12, 'bin' => 1e3,
		'млрд' => 1e9, 'миллиардов' => 1e9, 'миллиарда' => 1e9, 'миллиард' => 1e9, 'млн' => 1e6, 'миллионов' => 1e6, 'миллиона' => 1e6, 'миллион' => 1e6,
		'трлн' => 1e12, 'тыс' => 1e3,
	);
	/** Đơn vị mang nghĩa khác theo ngôn ngữ: Billion tiếng Đức / Pháp = nghìn tỷ; "mil" tiếng Thổ = dặm */
	const UNITS_LANG = array(
		'de' => array( 'billion' => 1e12, 'billions' => 1e12, 'trillion' => 1e18 ),
		'fr' => array( 'billion' => 1e12, 'billions' => 1e12, 'trillion' => 1e18, 'trillions' => 1e18 ),
		'tr' => array( 'mil' => 1 ),
	);
	/** Ngôn ngữ viết dấu phẩy thập phân, dấu chấm / khoảng trắng hàng nghìn (45.000 = bốn mươi lăm nghìn, 1,2 = một phẩy hai) */
	const COMMA_DEC = array( 'vi', 'es', 'pt', 'fr', 'de', 'tr', 'ru', 'it', 'id' );

	/** Bỏ ngày tháng, quý, số thứ tự trước khi so số */
	private static function strip_dates( $s ) {
		$p = array(
			'/\b\d{1,2}\s*[–-]\s*\d{1,2}\/\d{1,2}(?:\/\d{2,4})?/u', '/\b\d{1,2}\/\d{1,2}(?:\/\d{2,4})?\b/u', '/\b\d{1,2}\/\d{4}\b/u',
			'/(tháng|ngày|quý|thứ|lần|phiên|tuần|khối)\s+\d+(?:[.,]\d{3})*/iu', '/\bblock\s+#?\d+(?:[.,]\d{3})*/iu', '/\bQ[1-4]\b/u', '/\bH[12]\b/u',
			'/(?<![\d.,])\d+\s*(月|日|号|號|월|일|분기|四半期|季度|期|번째|天|週|周|주|개월|か月|ヶ月|个月|年|년)/u', '/第\s*\d{1,3}(?![\d,.])/u',
			'/(?<![\d.,])\d+\s*(ngày|tháng|năm|tuần|giờ|phút|days?|weeks?|months?|years?|hours?|minutes?)\b/iu',
		);
		return preg_replace( $p, ' ', $s );
	}

	private static function years( $s ) {
		preg_match_all( '/(?<!\d)(?<!\d[.,])(19[5-9]\d|20\d\d)(?!\d|[.,]\d|\s*(?:%(?![a-z])|nghìn|ngàn|triệu|tỷ|万|亿|億|억|만))/u', $s, $m );
		return array_values( array_unique( $m[1] ) );
	}

	/** Đổi chuỗi số theo cách viết của ngôn ngữ ra float */
	public static function num( $raw, $lang ) {
		$cd = in_array( $lang, self::COMMA_DEC, true );
		$dec = $cd ? ',' : '.';
		$th = $cd ? '.' : ',';
		if ( preg_match( '/^\d{1,3}(?:' . preg_quote( $th, '/' ) . '\d{3})+(?:' . preg_quote( $dec, '/' ) . '\d+)?$/', $raw ) ) {
			$raw = str_replace( $th, '', $raw );
		} elseif ( preg_match( '/^\d{1,3}(?:([.,])\d{3})(?:\1\d{3})+$/', $raw ) ) {
			$raw = str_replace( array( '.', ',' ), '', $raw ); // 1.000.000.000 / 1,000,000,000: nhiều nhóm 3 số luôn là hàng nghìn
		}
		// Còn dấu phân cách hàng nghìn sai chỗ (VD 1,7700) hoặc dấu kiểu ngôn ngữ khác: coi là dấu thập phân
		$raw = str_replace( array( $th, $dec ), '.', $raw );
		if ( substr_count( $raw, '.' ) > 1 ) { $raw = preg_replace( '/\.(?=.*\.)/', '', $raw ); }
		return (float) $raw;
	}

	/** Số tiền / số lượng (đã nhân đơn vị) và phần trăm */
	public static function amounts( $s, $lang ) {
		$s = self::strip_dates( $s );
		// "18 400" (tiếng Pháp, Nga: khoảng trắng / khoảng trắng hẹp ngăn hàng nghìn) -> "18400"; "%14" (tiếng Thổ) -> "14%"
		$s = preg_replace( '/(?<=\d)[ \x{00a0}\x{202f}](?=\d{3}(?!\d))/u', '', $s );
		$s = preg_replace( '/%\s*(\d+(?:[.,]\d+)?)/u', '$1%', $s );
		// 千瓦 (kW), 千米 (km), 兆瓦 (MW)…: 千 / 兆 là một phần của đơn vị đo, không phải nghìn / nghìn tỷ
		$s = preg_replace( '/千(?=瓦|米|克|卡|赫|伏|字|比特|兆)|兆(?=瓦|赫|字|比特)/u', ' ', $s );
		// "5.000 m²", "cao 19,5 m": m là mét, không phải triệu ("$5m", "$5 m" thì vẫn là triệu)
		$s = preg_replace( '/(?<=\d)\s*m[²³]/u', ' ', $s );
		$s = preg_replace( $lang === 'vi' ? '/(?<=\d)\s*m(?![\p{L}\d])/u' : '/(?<![\d.,$€£])(?<![$€£]\s)(\d+(?:[.,]\d+)*)\s+m(?![\p{L}\d])/u', $lang === 'vi' ? ' ' : '$1 ', $s );
		$keys = array_keys( self::UNITS );
		usort( $keys, function ( $a, $b ) { return mb_strlen( $b ) - mb_strlen( $a ); } ); // chữ dài trước: "mil millones" trước "mil"
		$units = implode( '|', array_map( function ( $u ) { return preg_quote( $u, '/' ); }, $keys ) );
		// Khoảng "289 đến 293 triệu": số đầu dùng chung đơn vị với số sau
		$s = preg_replace_callback( '/(?<![\p{Latin}\d.,_])(\d+(?:[.,]\d+)*)(\s*(?:đến|tới|[-–—~〜～]|to|and|a|à|y|e|et|bis|und|до|ile|ila|至|到|から|에서)\s*(?:US)?\$?\s*(\d+(?:[.,]\d+)*)\s*(' . $units . ')(?:(?<=\p{Latin})(?![\p{Latin}])|(?<!\p{Latin})))/iu', function ( $m ) use ( $lang ) {
			// "$100,000 to $3 million": số đầu đã đủ hàng nghìn và lớn hơn hẳn số sau -> không dùng chung đơn vị
			$x = self::num( $m[1], $lang );
			return $x >= 1000 && $x > 10 * self::num( $m[3], $lang ) ? $m[0] : $m[1] . ' ' . $m[4] . $m[2];
		}, $s );
		// Sau chữ đơn vị Latin không được là chữ Latin (million ≠ millionaire); đơn vị Hán/Hàn/Nga thì được ("350万USDC")
		$re = '/(?<![\p{Latin}\d.,_])(\d+(?:[.,]\d+)*)(?:\s*-\s*|\s*)(?:(' . $units . ')(?:(?<=\p{Latin})(?![\p{Latin}])|(?<!\p{Latin}))|(%(?![a-z])|％|phần trăm|percent))?/iu';
		preg_match_all( $re, $s, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		$out = array();
		$prev = null; // ghép kiểu Đông Á: 1억 5천만, 1亿5000万
		foreach ( $m as $x ) {
			$raw = $x[1][0];
			$v = self::num( $raw, $lang );
			$unit = isset( $x[2] ) && $x[2][0] !== '' ? self::UNITS_LANG[ $lang ][ mb_strtolower( $x[2][0] ) ] ?? self::UNITS[ mb_strtolower( $x[2][0] ) ] ?? self::UNITS[ $x[2][0] ] ?? 1 : 1;
			if ( ! empty( $x[3][0] ) ) { $out[] = (float) $v; $prev = null; continue; } // phần trăm so như số thường
			if ( $unit === 1 && ( preg_match( '/^(19[5-9]\d|20\d\d)$/', $raw ) || ( $v <= 31 && floor( $v ) == $v ) ) ) { $prev = null; continue; }
			$val = $v * $unit;
			$end = $x[0][1] + strlen( $x[0][0] );
			if ( $prev && $unit < $prev['unit'] && $prev['unit'] >= 1e4 && $x[0][1] - $prev['end'] <= 2 ) {
				$out[ count( $out ) - 1 ] += $val; // phần lẻ của số trước
			} else {
				$out[] = $val;
			}
			$prev = array( 'unit' => $unit, 'end' => $end );
		}
		return $out;
	}

	public static function fmt_pub( $v ) { return self::fmt( $v ); }

	private static function fmt( $v ) {
		if ( is_string( $v ) ) { return substr( $v, 1 ) . '%'; }
		foreach ( array( 1e12 => ' nghìn tỷ', 1e9 => ' tỷ', 1e6 => ' triệu' ) as $d => $u ) { if ( $v >= $d ) { return rtrim( rtrim( number_format( $v / $d, 3, ',', '.' ), '0' ), ',' ) . $u; } }
		return rtrim( rtrim( number_format( $v, 3, ',', '.' ), '0' ), ',' );
	}

	/** Đoạn có số tiền / phần trăm và mọi số của bản gốc đều có trong bản dịch (sau quy đổi đơn vị) */
	public static function amounts_match( $s, $o, $from, $lang ) {
		if ( ! self::amounts( $s, $from ) ) { return false; }
		foreach ( self::number_issues( $s, $o, $from, $lang ) as $m ) { if ( strpos( $m, 'Số có thể' ) === 0 ) { return false; } }
		return true;
	}

	const MONTHS_EN = array( 'jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12 );

	/**
	 * Ngày tháng trong một đoạn, chuẩn hoá: "2025-09-12" (đủ ngày), "2025-09" (tháng/năm), "--09-12" (ngày/tháng).
	 * Đọc: 12/9/2025, 9/2025, 12/9 (ngày/tháng kiểu Việt), 2025-09-12, "ngày 12 tháng 9 năm 2025", "tháng 9 năm 2025",
	 * "September 12, 2025", "12 September 2025", "Sept 2025", 2025年9月12日, 2025년 9월 12일, 9月12日…
	 */
	public static function dates( $s ) {
		$out = array();
		$s = ' ' . (string) $s . ' ';
		$add = function ( $y, $m, $d ) use ( &$out ) {
			$m = (int) $m; $d = (int) $d; $y = (int) $y;
			if ( $m < 1 || $m > 12 || $d > 31 ) { return; }
			$out[] = $y ? ( $d ? sprintf( '%04d-%02d-%02d', $y, $m, $d ) : sprintf( '%04d-%02d', $y, $m ) ) : sprintf( '--%02d-%02d', $m, $d );
		};
		$mon = 'Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|June?|July?|Aug(?:ust)?|Sep(?:t(?:ember)?)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?';
		$mn = function ( $x ) { return self::MONTHS_EN[ strtolower( substr( $x, 0, 3 ) ) ]; };
		$y = '((?:19|20)\d\d)';
		// Thứ tự quan trọng: dạng đầy đủ trước, mỗi chỗ đã đọc được thay bằng khoảng trắng
		$rules = array(
			array( '/' . $y . '\s*[年년]\s*(\d{1,2})\s*[月월]\s*(\d{1,2})\s*[日일号號]/u', function ( $m ) use ( $add ) { $add( $m[1], $m[2], $m[3] ); } ),
			array( '/' . $y . '\s*[年년]\s*(\d{1,2})\s*[月월]/u', function ( $m ) use ( $add ) { $add( $m[1], $m[2], 0 ); } ),
			array( '/(?<!\d)(\d{1,2})\s*[月월]\s*(\d{1,2})\s*[日일号號]/u', function ( $m ) use ( $add ) { $add( 0, $m[1], $m[2] ); } ),
			array( '/ngày\s+(\d{1,2})\s+tháng\s+(\d{1,2})(?:\s+năm\s+|\s*\/\s*)' . $y . '/iu', function ( $m ) use ( $add ) { $add( $m[3], $m[2], $m[1] ); } ),
			array( '/tháng\s+(\d{1,2})(?:\s+năm\s+|\s*\/\s*)' . $y . '/iu', function ( $m ) use ( $add ) { $add( $m[2], $m[1], 0 ); } ),
			array( '/ngày\s+(\d{1,2})\s+tháng\s+(\d{1,2})/iu', function ( $m ) use ( $add ) { $add( 0, $m[2], $m[1] ); } ),
			array( '/(?<![\d\/.-])' . $y . '-(\d{1,2})-(\d{1,2})(?![\d-])/u', function ( $m ) use ( $add ) { $add( $m[1], $m[2], $m[3] ); } ),
			array( '/(?<![\d\/.,])(\d{1,2})\/(\d{1,2})\/' . $y . '(?![\d\/])/u', function ( $m ) use ( $add ) { $add( $m[3], $m[2], $m[1] ); } ),
			array( '/\b(' . $mon . ')\.?\s+(\d{1,2})(?:st|nd|rd|th)?,?\s+' . $y . '\b/u', function ( $m ) use ( $add, $mn ) { $add( $m[3], $mn( $m[1] ), $m[2] ); } ),
			array( '/(?<!\d)(\d{1,2})(?:st|nd|rd|th)?\s+(?:of\s+)?(' . $mon . ')\.?,?\s+' . $y . '\b/u', function ( $m ) use ( $add, $mn ) { $add( $m[3], $mn( $m[2] ), $m[1] ); } ),
			array( '/\b(' . $mon . ')\.?,?\s+(?:of\s+)?' . $y . '\b/u', function ( $m ) use ( $add, $mn ) { $add( $m[2], $mn( $m[1] ), 0 ); } ),
			array( '/\b(' . $mon . ')\.?\s+(\d{1,2})(?:st|nd|rd|th)?\b/u', function ( $m ) use ( $add, $mn ) { $add( 0, $mn( $m[1] ), $m[2] ); } ),
			array( '/(?<!\d)(\d{1,2})(?:st|nd|rd|th)?\s+(?:of\s+)?(' . $mon . ')\b/u', function ( $m ) use ( $add, $mn ) { $add( 0, $mn( $m[2] ), $m[1] ); } ),
			array( '/(?<![\d\/.,])(\d{1,2})\/' . $y . '(?![\d\/])/u', function ( $m ) use ( $add ) { $add( $m[2], $m[1], 0 ); } ),
			array( '/(?<![\d\/.,])(\d{1,2})\/(\d{1,2})(?![\d\/.,])/u', function ( $m ) use ( $add ) { $add( 0, $m[2], $m[1] ); } ),
		);
		foreach ( $rules as $r ) {
			$cb = $r[1];
			$s = (string) preg_replace_callback( $r[0], function ( $m ) use ( $cb ) { $cb( $m ); return ' '; }, $s );
		}
		$out = array_values( array_unique( $out ) );
		sort( $out );
		return $out;
	}

	/** Đoạn có ngày tháng, bản dịch có đúng các ngày tháng đó (không thiếu, không thừa) và cùng các năm */
	public static function dates_match( $s, $o, $from, $lang ) {
		$a = self::dates( $s );
		if ( ! $a || $a !== self::dates( $o ) ) { return false; }
		$ya = self::years( $s );
		$yb = self::years( $o );
		sort( $ya );
		sort( $yb );
		return $ya === $yb;
	}

	/**
	 * Số chắc chắn sai cỡ (lỗi nặng, 19/12): số của bản gốc không có trong bản dịch, thay vào đó là đúng số ấy nhân / chia
	 * 10, 100, 1000… Lỗi thật đã đăng: "3.000 tỷ USD" -> "3000亿" (thiếu 10 lần), "9,5 tỷ" -> "950 億", "45.931 BTC" -> "45.931枚"
	 * (chép nguyên dấu chấm kiểu Việt), "6,34 triệu" -> "6,3400萬" (dấu phẩy đặt sai chỗ).
	 */
	public static function scale_issues( $s, $o, $from, $lang ) {
		// "Fortune 500" / "财富500强" là tên danh sách, không phải số liệu
		$list = '/Fortune\s*(?:Global\s*)?\d+|[财財]富(?:世界|全球)?\s*\d+\s*[强強大]/iu';
		$s = preg_replace( $list, ' ', $s );
		$o = preg_replace( $list, ' ', $o );
		// Số hiệu văn bản luật, hồ sơ ("PL 4.932/2023", "Luật 14.478", "hồ sơ 36.748") chép nguyên sang bản dịch: là tên, không phải số lượng
		if ( preg_match_all( '/(?:luật|nghị định|nghị quyết|thông tư|hồ sơ|\bPLP?|\bLei|\bLaw|\bBill)\s+(?:số\s+)?(\d{1,3}(?:\.\d{3})+)(?![\d.,]*\d)/iu', $s, $m ) ) {
			foreach ( array_unique( $m[1] ) as $no ) {
				$re = '/(?<![\d.,])' . str_replace( '\.', '[.,]?', preg_quote( $no, '/' ) ) . '(?![\d.,]*\d)/u';
				$s = preg_replace( $re, ' ', $s );
				$o = preg_replace( $re, ' ', $o );
			}
		}
		// Tây Ban Nha, Bồ, Pháp: "90 a 94.000 millones" = từ 90.000 đến 94.000 triệu
		if ( in_array( $lang, array( 'es', 'pt', 'fr' ), true ) ) {
			$o = preg_replace( '/(?<![\d.,])(\d{1,3})(\s*(?:a|y|e|à|et|-|–)\s*\d{1,3}\.000\s*mill)/iu', '$1.000$2', $o );
		}
		$a = self::amounts( $s, $from );
		$b = self::amounts( $o, $lang );
		$same = function ( $x, $y ) { return abs( $x - $y ) <= max( 1e-9, 0.006 * abs( $x ) ); };
		$without = function ( $list, $other ) use ( $same ) {
			return array_filter( $list, function ( $x ) use ( $other, $same ) {
				foreach ( $other as $y ) { if ( $same( $x, $y ) ) { return false; } }
				return $x > 0;
			} );
		};
		$extra = $without( $b, $a );
		// Phần trăm ("1,8 lần" = "180%") và số kiểu Anh có sẵn trong bản gốc tiếng Việt ("98,999 ETH", chép nguyên): không chắc là sai
		$pct = array();
		foreach ( array( array( $s, $from ), array( $o, $lang ) ) as $x ) {
			preg_match_all( '/(\d+(?:[.,]\d+)*)\s*[%％]|%\s*(\d+(?:[.,]\d+)*)/u', $x[0], $m );
			foreach ( $m[0] as $i => $_ ) { $pct[] = self::num( $m[1][ $i ] !== '' ? $m[1][ $i ] : $m[2][ $i ], $x[1] ); }
		}
		$amb = array();
		if ( in_array( $from, self::COMMA_DEC, true ) && preg_match_all( '/(?<![\d.,])[1-9]\d{0,2},\d{3}(?![\d.,]*\d)/', $s, $m ) ) {
			foreach ( $m[0] as $x ) { $amb[] = self::num( $x, $from ); }
		}
		$out = array();
		foreach ( $without( $a, $b ) as $v ) {
			foreach ( $extra as $w ) {
				$k = (int) round( log10( $w / $v ) );
				if ( $k === 0 || abs( $k ) > 6 || ! $same( $v, $w / pow( 10, $k ) ) ) { continue; }
				if ( abs( $k ) === 2 && ( in_array( $v, $pct, false ) || in_array( $w, $pct, false ) ) ) { continue; }
				if ( $k === 3 && in_array( $v, $amb, false ) ) { continue; }
				$out[] = 'Sai cỡ số: bản gốc là ' . self::fmt( $v ) . ', bản dịch thành ' . self::fmt( $w ) . ' (' . ( $k > 0 ? 'gấp ' : 'nhỏ hơn ' ) . number_format( pow( 10, abs( $k ) ), 0, ',', '.' ) . ' lần). Đổi đúng đơn vị và dấu phân cách hàng nghìn / thập phân của ngôn ngữ đích.';
				break;
			}
		}
		if ( ! in_array( $lang, self::COMMA_DEC, true ) && preg_match( '/(?<![\d.,])\d{1,3}(?:,\d{3})*,\d{4,}(?![\d,])/u', $o, $m ) ) {
			$out[] = 'Số viết sai dấu phẩy: ' . $m[0] . ' (dấu phẩy chỉ ngăn từng nhóm 3 chữ số).';
		}
		return array_values( array_unique( $out ) );
	}

	public static function number_issues( $s, $o, $from, $lang ) {
		$msg = array();
		$a = self::amounts( $s, $from );
		$b = self::amounts( $o, $lang );
		$miss = array();
		foreach ( $a as $v ) {
			$ok = false;
			foreach ( $b as $w ) {
				if ( is_string( $v ) || is_string( $w ) ) { if ( $v === $w ) { $ok = true; break; } continue; }
				if ( abs( $v - $w ) <= max( 1e-9, 0.006 * abs( $v ) ) ) { $ok = true; break; }
			}
			if ( ! $ok ) { $miss[] = self::fmt( $v ); }
		}
		if ( $miss ) { $msg[] = 'Số có thể bị sai hoặc thiếu: ' . implode( ', ', array_slice( array_unique( $miss ), 0, 4 ) ) . ' (không thấy giá trị tương ứng trong bản dịch).'; }
		$ya = self::years( $s );
		$yb = self::years( $o );
		if ( $d = array_diff( $ya, $yb ) ) { $msg[] = 'Thiếu năm ' . implode( ', ', $d ) . '.'; }
		if ( $d = array_diff( $yb, $ya ) ) { $msg[] = 'Bản dịch có năm ' . implode( ', ', $d ) . ' mà bản gốc không có.'; }
		return $msg;
	}
}
