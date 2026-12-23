<?php
/**
 * Tên bản địa chuẩn của tên riêng (người, công ty, tổ chức, coin, sàn) cho máy dịch.
 *
 * Nguồn gốc duy nhất để đối chiếu cách viết tên trong bản dịch:
 *   - option db_ml_names_ok: [tên gốc => [lang => tên bản địa]] đã duyệt; mục rỗng = giữ nguyên tên gốc ở mọi ngôn ngữ.
 *   - keyword liên kết nội bộ đặt tay của từng ngôn ngữ (plugin Liên kết nội bộ): ô của trang có cả tên gốc (chữ Latin)
 *     và tên bản địa (chữ Hán/kana/Hangul/Kirin) -> tên gốc => tên bản địa.
 * Worker tải GET /local-names mỗi ngày, dặn model viết đúng tên này và chỉ nhận tên này hoặc tên gốc.
 *
 * Mục mới: mỗi giờ máy chủ quét coin (hạng 1-500), sàn, trang nhân vật / tổ chức / quỹ chưa có trong danh sách và tra
 * Wikipedia như tên mới; mô tả ngắn của trang phải đúng loại (coin, người, công ty…) để tránh nhầm thực thể. Coin / sàn
 * không có tên bản địa trên Wikipedia: tự ghi "giữ tên gốc" (báo bản địa cũng viết chữ Latin), không cần duyệt.
 *
 * Tên mới: worker gửi POST /names-seen các tên riêng chữ Latin chưa có trong danh sách (đếm số lần gặp). Mỗi giờ máy chủ
 * tra Wikipedia (liên kết ngôn ngữ của cùng một trang -> cùng thực thể) cho tên gặp từ 2 lần, đưa lên trang
 * "Máy dịch AI → Tên bản địa" chờ người duyệt. Duyệt -> vào db_ml_names_ok và thêm tên bản địa vào keyword liên kết nội bộ
 * của trang tương ứng (giữ nguyên keyword cũ).
 */
defined( 'ABSPATH' ) || exit;

final class DB_ML_Names {
	const OK    = 'db_ml_names_ok';    // [name => [lang => local]]
	const CAND  = 'db_ml_names_cand';  // [name => [n, t, last, wiki_t, page, loc => [lang => local]]]
	const NO    = 'db_ml_names_no';    // [name => time] không phải tên riêng: không gom lại
	const LANGS = array( 'zh', 'zh-tw', 'ja', 'ko', 'ru' );
	const SLUG  = 'db-ml-names';
	const CRON  = 'db_ml_names_wiki';
	const MIN_SEEN = 2;   // gặp từ chừng này lần mới tra Wikipedia
	const MAX_CAND = 3000;

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 30 );
		add_action( 'admin_post_db_ml_names', array( __CLASS__, 'action' ) );
		add_action( self::CRON, function () { self::discover(); self::wiki_batch( 40 ); } );
		add_action( 'init', function () { if ( ! wp_next_scheduled( self::CRON ) ) { wp_schedule_event( time() + 300, 'hourly', self::CRON ); } } );
	}

	/* ---------- Dữ liệu ---------- */

	/** Đọc option từ cơ sở dữ liệu, không lấy bản trong bộ nhớ của tiến trình: tiến trình tra tên chạy lâu (cron, wp-cli)
	 *  ghi lại bản cũ sẽ đè mất tên vừa duyệt ở trang quản trị (đã gặp 15/12). */
	private static function fresh( $k ) { wp_cache_delete( $k, 'options' ); $o = get_option( $k, array() ); return is_array( $o ) ? $o : array(); }
	public static function ok() { return self::fresh( self::OK ); }
	private static function cand() { return self::fresh( self::CAND ); }
	private static function no() { return self::fresh( self::NO ); }

	/** Có chữ viết bản địa (Hán, kana, Hangul, Kirin) */
	private static function is_local( $s ) { return (bool) preg_match( '/[\x{3040}-\x{30ff}\x{3400}-\x{9fff}\x{ac00}-\x{d7af}\x{0400}-\x{04ff}]/u', (string) $s ); }

	/**
	 * Tên bản địa từ keyword liên kết nội bộ đặt tay: trong ô của một trang ở một ngôn ngữ, mỗi keyword chữ Latin (trừ mã
	 * viết hoa toàn bộ như BTC) ứng với keyword bản địa đầu tiên của ô.
	 */
	private static function from_keywords() {
		$out = array();
		if ( ! class_exists( 'DB_Auto_Links' ) || ! method_exists( 'DB_Auto_Links', 'kw' ) ) { return $out; }
		foreach ( self::LANGS as $l ) {
			foreach ( (array) DB_Auto_Links::kw( $l ) as $words ) {
				$words = array_values( (array) $words );
				$loc = current( array_filter( $words, array( __CLASS__, 'is_local' ) ) );
				if ( ! $loc ) { continue; }
				foreach ( $words as $w ) {
					$w = (string) $w;
					if ( self::is_local( $w ) || preg_match( '/^[A-Z0-9]{2,6}$/', $w ) ) { continue; }
					$out[ $w ][ $l ] = (string) $loc;
				}
			}
		}
		return $out;
	}

	/** Danh sách cho worker: đã duyệt (ưu tiên) + keyword liên kết nội bộ */
	public static function all() {
		$all = self::from_keywords();
		foreach ( self::ok() as $n => $loc ) { $all[ $n ] = array_merge( $all[ $n ] ?? array(), array_filter( (array) $loc, 'is_string' ) ); }
		ksort( $all );
		return $all;
	}

	/* ---------- API worker ---------- */

	public static function routes() {
		$auth = array( 'DB_ML_API', 'auth' );
		register_rest_route( DB_ML_API::NS, '/local-names', array( 'methods' => 'GET', 'callback' => function () { return array( 'names' => (object) self::all(), 'updated' => (int) get_option( 'db_ml_names_ver', 0 ) ); }, 'permission_callback' => $auth ) );
		register_rest_route( DB_ML_API::NS, '/names-seen', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'seen' ), 'permission_callback' => $auth ) );
	}

	/** POST {names: {tên: số lần}}: gom tên mới chưa có trong danh sách */
	public static function seen( WP_REST_Request $r ) {
		$in = (array) ( $r->get_param( 'names' ) ?: array() );
		$known = self::all(); $no = self::no(); $c = self::cand(); $now = time(); $added = 0;
		foreach ( array_slice( $in, 0, 300, true ) as $n => $k ) {
			$n = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $n ) ) );
			if ( $n === '' || mb_strlen( $n ) > 60 || isset( $known[ $n ] ) || isset( $no[ $n ] ) ) { continue; }
			if ( ! preg_match( '/^[A-Z][\p{Latin}\'’.&\-]*(?: [\p{Latin}\'’.&\-]+){1,3}$/u', $n ) ) { continue; }
			if ( ! isset( $c[ $n ] ) ) { $c[ $n ] = array( 'n' => 0, 't' => $now ); $added++; }
			$c[ $n ]['n'] += max( 1, min( 50, (int) $k ) );
			$c[ $n ]['last'] = $now;
		}
		if ( count( $c ) > self::MAX_CAND ) { // giữ tên gặp nhiều / mới gặp
			uasort( $c, function ( $a, $b ) { return ( ! empty( $b['key'] ) <=> ! empty( $a['key'] ) ) ?: ( $b['n'] <=> $a['n'] ) ?: ( ( $b['last'] ?? 0 ) <=> ( $a['last'] ?? 0 ) ); } );
			$c = array_slice( $c, 0, self::MAX_CAND, true );
		}
		update_option( self::CAND, $c, false );
		return array( 'ok' => true, 'added' => $added );
	}

	/* ---------- Tra Wikipedia ---------- */

	private static function wiki( $host, $args ) {
		$args = array_merge( $args, array( 'format' => 'json', 'formatversion' => '2', 'maxlag' => '5' ) );
		$r = wp_remote_get( 'https://' . $host . '/w/api.php?' . http_build_query( $args ), array( 'timeout' => 20, 'user-agent' => 'wp-multilang-ai/1.0 (' . home_url( '/' ) . '; name lookup)' ) );
		if ( is_wp_error( $r ) || (int) wp_remote_retrieve_response_code( $r ) !== 200 ) { return null; }
		$j = json_decode( wp_remote_retrieve_body( $r ), true );
		return is_array( $j ) ? $j : null;
	}

	/** Bỏ phần định hướng "(công ty)", đảo "Họ, Tên" của Wikipedia tiếng Nga, bỏ đuôi pháp nhân */
	private static function clean( $lang, $t ) {
		$t = trim( preg_replace( '/\s*[（(][^)）]*[)）]\s*$/u', '', (string) $t ) );
		if ( $lang === 'ru' && substr_count( $t, ', ' ) === 1 ) { list( $a, $b ) = explode( ', ', $t ); $t = "$b $a"; }
		if ( $lang === 'zh' || $lang === 'zh-tw' ) { $t = preg_replace( '/(股份有限公司|有限公司|集团公司|集團公司|集团|集團|公司)$/u', '', $t ); }
		if ( $lang === 'ja' ) { $t = trim( preg_replace( '/^株式会社|株式会社$/u', '', $t ) ); }
		return $t;
	}

	/** Mô tả ngắn (Wikidata) phải khớp loại mục, tránh nhầm thực thể: coin "Stellar" không phải ngôi sao */
	const KIND_RE = array(
		'coin'     => '/crypto|blockchain|token|coin|decentrali|stablecoin|ledger|smart contract|digital currency|defi|web3|protocol/i',
		'exchange' => '/exchange|crypto|trading|brokerage|bitcoin|blockchain/i',
		'person'   => '/born|\(\d{4}|business|entrepreneur|executive|investor|politician|engineer|economist|programmer|founder|developer|banker|journalist|scientist|official|official|lawyer|judge|chairman|ceo|billionaire|trader|financier|computer/i',
		'org'      => '/company|corporation|bank|firm|agency|organi[sz]ation|fund|investment|venture|conglomerate|manufacturer|developer|exchange|government|regulator|startup|laborator|business|publisher|newspaper|media|platform|operator|holding|group|institute|association|foundation|commission|authority|ministry/i',
	);

	/** Tiêu đề thử theo loại mục ("Name (cryptocurrency)" trước "Name" để không trúng nghĩa thông thường) */
	private static function titles( $name, $kind ) {
		if ( $kind === 'coin' ) { return array( "$name (cryptocurrency)", "$name (blockchain)", $name ); }
		if ( $kind === 'exchange' ) { return array( "$name (cryptocurrency exchange)", "$name (company)", $name ); }
		if ( $kind === 'org' || $kind === 'fund' ) { return array( $name, "$name (company)" ); }
		return array( $name );
	}

	/**
	 * Tra một tên: [page, loc, desc] hoặc [page '', loc [], desc] khi không có trang / trang định hướng / sai loại.
	 * $kind: coin | exchange | person | org | fund | '' (tên gom từ bài viết, không biết loại: nhận mọi trang).
	 */
	public static function lookup( $name, $kind = '' ) {
		$pg = null; $desc = '';
		foreach ( self::titles( $name, $kind ) as $title ) {
			$q = self::wiki( 'en.wikipedia.org', array( 'action' => 'query', 'titles' => $title, 'redirects' => 1, 'prop' => 'langlinks|pageprops', 'lllimit' => 500, 'ppprop' => 'disambiguation|wikibase-shortdesc' ) );
			if ( ! $q ) { return null; } // lỗi mạng: thử lại lần sau
			$p = $q['query']['pages'][0] ?? array();
			if ( ! empty( $p['missing'] ) || isset( $p['pageprops']['disambiguation'] ) ) { continue; }
			$d = (string) ( $p['pageprops']['wikibase-shortdesc'] ?? '' );
			// Trang chuyển hướng sang thực thể khác (Optimism -> Ethereum, FLOKI -> Meme coin): tiêu đề phải chứa tên cần tra
			$pt = mb_strtolower( (string) ( $p['title'] ?? '' ) );
			$words = array_filter( preg_split( '/[^\p{L}\p{N}]+/u', mb_strtolower( $name ) ), function ( $w ) { return mb_strlen( $w ) >= 3; } );
			if ( $words && ! array_filter( $words, function ( $w ) use ( $pt ) { return mb_strpos( $pt, $w ) !== false; } ) ) {
				$desc = $desc ?: 'trang “' . ( $p['title'] ?? $title ) . '” là thực thể khác'; continue;
			}
			$re = self::KIND_RE[ $kind === 'fund' ? 'org' : $kind ] ?? '';
			if ( $re && ! preg_match( $re, $d ) ) { $desc = $desc ?: 'trang “' . ( $p['title'] ?? $title ) . '” sai loại: ' . $d; continue; }
			$pg = $p; $desc = $d; break;
		}
		if ( ! $pg ) { return array( '', array(), $desc ); }
		$ll = array(); foreach ( (array) ( $pg['langlinks'] ?? array() ) as $x ) { $ll[ $x['lang'] ] = $x['title']; }
		$loc = array();
		foreach ( array( 'ja', 'ko', 'ru' ) as $l ) { if ( isset( $ll[ $l ] ) ) { $loc[ $l ] = self::clean( $l, $ll[ $l ] ); } }
		if ( isset( $ll['zh'] ) ) {
			$z = self::wiki( 'zh.wikipedia.org', array( 'action' => 'query', 'titles' => $ll['zh'], 'prop' => 'info', 'inprop' => 'varianttitles', 'redirects' => 1 ) );
			$vt = (array) ( $z['query']['pages'][0]['varianttitles'] ?? array() );
			$loc['zh'] = self::clean( 'zh', $vt['zh-cn'] ?? $ll['zh'] );
			$loc['zh-tw'] = self::clean( 'zh-tw', $vt['zh-tw'] ?? $ll['zh'] );
		}
		// Tên bản địa vẫn là chữ Latin (Apple trong tiếng Nga): giữ nguyên, không cần ghi
		$loc = array_filter( $loc, function ( $v ) use ( $name ) { return $v !== '' && $v !== $name && self::is_local( $v ); } );
		return array( (string) ( $pg['title'] ?? '' ), $loc, $desc );
	}

	/**
	 * Mỗi giờ: tra tối đa $max mục chưa tra — tên gặp trong bài (gặp từ MIN_SEEN lần, nhiều trước) rồi mục mới quét được.
	 * Coin / sàn quét được mà Wikipedia không có tên bản địa: ghi thẳng "giữ tên gốc".
	 */
	public static function wiki_batch( $max = 25 ) {
		$c = self::cand(); $todo = array();
		foreach ( $c as $n => $x ) {
			if ( ! empty( $x['wiki_t'] ) ) { continue; }
			if ( ! empty( $x['key'] ) ) { $todo[ $n ] = 1000000 - (int) ( $x['rank'] ?? 999999 ); } // mục quét được: hạng cao trước
			elseif ( $x['n'] >= self::MIN_SEEN ) { $todo[ $n ] = 2000000 + $x['n']; }                // tên gặp trong bài: trước hết
		}
		arsort( $todo );
		$done = 0;
		foreach ( array_slice( array_keys( $todo ), 0, $max ) as $n ) {
			$kind = (string) ( $c[ $n ]['kind'] ?? '' );
			$r = self::lookup( $n, $kind );
			if ( $r === null ) { break; }
			$c = self::cand(); // đọc lại: worker có thể vừa ghi thêm
			if ( ! isset( $c[ $n ] ) ) { continue; }
			if ( ! $r[1] && in_array( $kind, array( 'coin', 'exchange' ), true ) ) {
				$ok = self::ok(); $ok[ $n ] = array(); update_option( self::OK, $ok, false ); unset( $c[ $n ] );
			} else {
				$c[ $n ]['wiki_t'] = time(); $c[ $n ]['page'] = $r[0]; $c[ $n ]['loc'] = $r[1]; $c[ $n ]['desc'] = $r[2] ?? '';
			}
			update_option( self::CAND, $c, false );
			$done++;
			usleep( 500000 );
		}
		if ( $done ) { update_option( 'db_ml_names_ver', time(), false ); }
		return $done;
	}

	/**
	 * Quét mục có trang trên site mà chưa có trong danh sách: coin hạng 1-500, sàn đang hoạt động, trang nhân vật /
	 * tổ chức / quỹ. Thêm vào hàng chờ tra (kèm khoá trang đích để duyệt xong thêm vào keyword liên kết nội bộ).
	 */
	public static function discover( $max = 300 ) {
		global $wpdb;
		$known = self::all(); $no = self::no(); $c = self::cand(); $now = time(); $added = 0;
		$items = array(); // [name, kind, key, rank]
		if ( class_exists( 'DB_Coin_Registry' ) ) {
			foreach ( $wpdb->get_results( 'SELECT id, name, rnk FROM ' . DB_Coin_Registry::table() . " WHERE status='active' AND rnk BETWEEN 1 AND 500 ORDER BY rnk" ) as $r ) {
				$items[] = array( (string) $r->name, 'coin', 'coin:' . $r->id, (int) $r->rnk );
			}
		}
		if ( class_exists( 'DB_Exchanges' ) ) {
			foreach ( $wpdb->get_results( 'SELECT id, name, rnk FROM ' . DB_Exchanges::table() . " WHERE status='active' ORDER BY kind='dex', rnk=0, rnk" ) as $r ) {
				$items[] = array( (string) $r->name, 'exchange', 'exchange:' . $r->id, (int) $r->rnk ?: 600 );
			}
		}
		if ( class_exists( 'DB_Auto_Links' ) ) {
			foreach ( DB_Auto_Links::people_map() as $id => $pp ) {
				$items[] = array( DB_Auto_Links::name_of_title( $pp['title'] ), $pp['t'] === 'person' ? 'person' : 'org', $pp['t'] . ':' . $id, 0 );
			}
		}
		foreach ( $items as $it ) {
			list( $n, $kind, $key, $rank ) = $it;
			$n = trim( $n );
			if ( $n === '' || mb_strlen( $n ) > 60 || isset( $known[ $n ] ) || isset( $no[ $n ] ) || preg_match( '/[^\x{0000}-\x{024F}\s]/u', $n ) ) { continue; }
			if ( isset( $c[ $n ] ) ) { if ( empty( $c[ $n ]['key'] ) ) { $c[ $n ] += array( 'key' => $key, 'kind' => $kind, 'rank' => $rank ); } continue; }
			$c[ $n ] = array( 'n' => 0, 't' => $now, 'last' => $now, 'key' => $key, 'kind' => $kind, 'rank' => $rank );
			if ( ++$added >= $max ) { break; }
		}
		if ( $added ) { update_option( self::CAND, $c, false ); }
		return $added;
	}

	/* ---------- Đồng bộ sang keyword liên kết nội bộ ---------- */

	/** Trang đích (nhân vật, tổ chức, quỹ, sàn) có tên trùng: ["person:123", …] */
	private static function targets( $name ) {
		$out = array();
		if ( ! class_exists( 'DB_Auto_Links' ) ) { return $out; }
		foreach ( DB_Auto_Links::people_map() as $id => $pp ) {
			if ( mb_strtolower( DB_Auto_Links::name_of_title( $pp['title'] ) ) === mb_strtolower( $name ) ) { $out[] = $pp['t'] . ':' . $id; }
		}
		if ( class_exists( 'DB_Exchanges' ) ) {
			global $wpdb;
			foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . DB_Exchanges::table() . " WHERE status='active' AND name=%s", $name ) ) as $id ) { $out[] = 'exchange:' . $id; }
		}
		return $out;
	}

	/** Thêm tên bản địa vào ô keyword của từng ngôn ngữ (giữ keyword đang có). Trả số ô đã đổi. */
	public static function sync_keywords( $name, $loc, $key = '' ) {
		if ( ! class_exists( 'DB_Auto_Links' ) || ! $loc ) { return 0; }
		$keys = array_values( array_unique( array_merge( $key ? array( $key ) : array(), self::targets( $name ) ) ) );
		if ( ! $keys ) { return 0; }
		try {
			$rc = new ReflectionClass( 'DB_Auto_Links' );
			$kwof = $rc->getMethod( 'keywords_of' ); $kwof->setAccessible( true );
			$save = $rc->getMethod( 'save_kw' ); $save->setAccessible( true );
			$purge = $rc->hasMethod( 'purge_affected' ) ? $rc->getMethod( 'purge_affected' ) : null;
			if ( $purge ) { $purge->setAccessible( true ); }
		} catch ( ReflectionException $e ) {
			return 0;
		}
		$n = 0;
		foreach ( $loc as $l => $local ) {
			if ( ! in_array( $l, self::LANGS, true ) || $local === '' ) { continue; }
			$all = DB_Auto_Links::kw( $l ); $changed = array();
			foreach ( $keys as $k ) {
				if ( isset( $all[ $k ] ) && $all[ $k ] === array() ) { continue; } // trang đã tắt liên kết ở ngôn ngữ này
				list( $ty, $id ) = explode( ':', $k, 2 );
				$cur = (array) ( $kwof->invoke( null, $ty, array( $id ), $l )[ $k ][0] ?? array() );
				if ( in_array( mb_strtolower( $local ), array_map( 'mb_strtolower', $cur ), true ) ) { continue; }
				$all[ $k ] = array_values( array_slice( array_merge( $cur, array( $local ) ), 0, 30 ) );
				$changed[ $k ] = $all[ $k ];
			}
			if ( ! $changed ) { continue; }
			$save->invoke( null, $l, $all );
			delete_transient( 'db_al_dict' );
			if ( $purge ) { foreach ( $changed as $k => $words ) { $purge->invoke( null, $k, $words, $l ); } }
			$n += count( $changed );
		}
		return $n;
	}

	/* ---------- Trang quản trị ---------- */

	public static function menu() {
		$c = self::cand(); $wait = 0;
		foreach ( $c as $x ) { if ( ! empty( $x['wiki_t'] ) ) { $wait++; } }
		$badge = $wait ? ' <span class="awaiting-mod">' . $wait . '</span>' : '';
		$parent = class_exists( 'DB_TW' ) ? DB_TW::SLUG : 'tools.php';
		add_submenu_page( $parent, 'Tên bản địa', 'Tên bản địa' . $badge, 'manage_options', self::SLUG, array( __CLASS__, 'page' ) );
	}

	private static function url( $args = array() ) { return add_query_arg( $args, admin_url( 'admin.php?page=' . self::SLUG ) ); }

	public static function action() {
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Không có quyền.' ); }
		check_admin_referer( 'db_ml_names' );
		$do = sanitize_key( $_POST['do'] ?? '' );
		$name = trim( wp_unslash( (string) ( $_POST['name'] ?? '' ) ) );
		$msg = '';
		if ( $do === 'wiki' ) {
			$found = self::discover();
			$msg = ( $found ? 'Quét được ' . $found . ' mục mới. ' : '' ) . 'Đã tra ' . self::wiki_batch( 25 ) . ' tên.';
		} elseif ( $name !== '' ) {
			$loc = array();
			foreach ( self::LANGS as $l ) {
				$v = trim( wp_strip_all_tags( wp_unslash( (string) ( $_POST['loc'][ $l ] ?? '' ) ) ) );
				if ( $v !== '' && $v !== $name ) { $loc[ $l ] = $v; }
			}
			$ok = self::ok(); $c = self::cand();
			if ( $do === 'approve' || $do === 'save' ) {
				$key = (string) ( $c[ $name ]['key'] ?? '' );
				$ok[ $name ] = $loc; unset( $c[ $name ] );
				$kw = self::sync_keywords( $name, $loc, $key );
				$msg = 'Đã lưu “' . $name . '”' . ( $kw ? ', thêm vào ' . $kw . ' ô keyword liên kết nội bộ' : '' ) . '.';
			} elseif ( $do === 'keep' ) {
				$ok[ $name ] = array(); unset( $c[ $name ] );
				$msg = '“' . $name . '”: giữ nguyên tên gốc.';
			} elseif ( $do === 'notname' ) {
				$no = self::no(); $no[ $name ] = time(); update_option( self::NO, $no, false );
				unset( $c[ $name ], $ok[ $name ] );
				$msg = '“' . $name . '”: không phải tên riêng, đã bỏ.';
			} elseif ( $do === 'delete' ) {
				unset( $ok[ $name ] );
				$msg = 'Đã xoá “' . $name . '” khỏi danh sách.';
			}
			update_option( self::OK, $ok, false ); update_option( self::CAND, $c, false );
			update_option( 'db_ml_names_ver', time(), false );
		}
		wp_safe_redirect( self::url( array( 'tab' => sanitize_key( $_POST['tab'] ?? 'wait' ), 'msg' => rawurlencode( $msg ) ) ) );
		exit;
	}

	private static function row_form( $name, $loc, $tab, $buttons, $extra = '' ) {
		echo '<tr><td><b>' . esc_html( $name ) . '</b>' . $extra . '</td><td><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">';
		wp_nonce_field( 'db_ml_names' );
		echo '<input type="hidden" name="action" value="db_ml_names"><input type="hidden" name="tab" value="' . esc_attr( $tab ) . '"><input type="hidden" name="name" value="' . esc_attr( $name ) . '">';
		foreach ( self::LANGS as $l ) {
			echo '<label style="font-size:11px;color:#646970">' . esc_html( $l ) . '<br><input type="text" name="loc[' . esc_attr( $l ) . ']" value="' . esc_attr( $loc[ $l ] ?? '' ) . '" style="width:150px"></label>';
		}
		foreach ( $buttons as $do => $b ) { echo '<button class="button' . ( $b[1] ? ' button-primary' : '' ) . '" name="do" value="' . esc_attr( $do ) . '">' . esc_html( $b[0] ) . '</button>'; }
		echo '</form></td></tr>';
	}

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) { return; }
		$tab = sanitize_key( $_GET['tab'] ?? 'wait' );
		$c = self::cand(); $ok = self::ok();
		$wait = array_filter( $c, function ( $x ) { return ! empty( $x['wiki_t'] ); } );
		uasort( $wait, function ( $a, $b ) { return ( ! empty( $b['loc'] ) <=> ! empty( $a['loc'] ) ) ?: ( $b['n'] <=> $a['n'] ); } );
		$todo = count( array_filter( $c, function ( $x ) { return empty( $x['wiki_t'] ) && ( $x['n'] >= self::MIN_SEEN || ! empty( $x['key'] ) ); } ) );
		echo '<div class="wrap"><h1>Tên bản địa</h1>';
		if ( ! empty( $_GET['msg'] ) ) { echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( wp_unslash( $_GET['msg'] ) ) . '</p></div>'; }
		echo '<p>Cách viết chuẩn của tên người, công ty, tổ chức, coin, sàn ở từng ngôn ngữ. Máy dịch chỉ chấp nhận tên bản địa ở đây hoặc tên gốc; tên chưa có ở đây giữ nguyên chữ gốc. '
			. 'Tên bản địa trong ô keyword <a href="' . esc_url( admin_url( 'admin.php?page=db-auto-links' ) ) . '">Liên kết nội bộ</a> của từng ngôn ngữ cũng được tính. '
			. 'Duyệt một tên có trang Nhân vật / Tổ chức / Quỹ / Sàn thì tên bản địa được thêm vào ô keyword của trang đó (giữ keyword cũ).</p>';
		$tabs = array( 'wait' => 'Chờ duyệt (' . count( $wait ) . ')', 'ok' => 'Đã duyệt (' . count( $ok ) . ')', 'seen' => 'Đang gom (' . ( count( $c ) - count( $wait ) ) . ')' );
		echo '<h2 class="nav-tab-wrapper">';
		foreach ( $tabs as $k => $l ) { echo '<a class="nav-tab' . ( $tab === $k ? ' nav-tab-active' : '' ) . '" href="' . esc_url( self::url( array( 'tab' => $k ) ) ) . '">' . esc_html( $l ) . '</a>'; }
		echo '</h2>';
		if ( $tab === 'ok' ) {
			echo '<table class="widefat striped"><thead><tr><th style="width:220px">Tên gốc</th><th>Tên bản địa (để trống = giữ tên gốc ở ngôn ngữ đó)</th></tr></thead><tbody>';
			ksort( $ok );
			foreach ( $ok as $n => $loc ) { self::row_form( $n, (array) $loc, 'ok', array( 'save' => array( 'Lưu', true ), 'delete' => array( 'Xoá', false ) ) ); }
			echo '</tbody></table>';
		} elseif ( $tab === 'seen' ) {
			echo '<p>Tên máy dịch gặp trong bài gốc (gặp từ ' . self::MIN_SEEN . ' lần) và coin, sàn, nhân vật, tổ chức mới trên site chưa có trong danh sách. Mỗi giờ máy chủ tự quét và tra Wikipedia 40 mục (còn ' . (int) $todo . ' mục chờ tra).</p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'; wp_nonce_field( 'db_ml_names' );
			echo '<input type="hidden" name="action" value="db_ml_names"><input type="hidden" name="tab" value="seen"><button class="button" name="do" value="wiki">Tra Wikipedia ngay (25 tên)</button></form><br>';
			$rest = array_diff_key( $c, $wait ); uasort( $rest, function ( $a, $b ) { return $b['n'] <=> $a['n']; } );
			echo '<table class="widefat striped"><thead><tr><th>Tên</th><th>Nguồn</th></tr></thead><tbody>';
			foreach ( array_slice( $rest, 0, 300, true ) as $n => $x ) { echo '<tr><td>' . esc_html( $n ) . '</td><td>' . ( ! empty( $x['key'] ) ? esc_html( $x['key'] ) : 'gặp ' . (int) $x['n'] . ' lần' ) . '</td></tr>'; }
			echo '</tbody></table>';
		} else {
			echo '<p>Tên bản địa đề xuất lấy từ Wikipedia (liên kết ngôn ngữ của cùng một trang). Kiểm tra, sửa nếu báo bản địa viết khác, rồi bấm <b>Duyệt</b>. '
				. '<b>Giữ tên gốc</b>: tên riêng nhưng không dịch. <b>Không phải tên</b>: bỏ, không gom lại.</p>';
			echo '<table class="widefat striped"><thead><tr><th style="width:260px">Tên</th><th>Tên bản địa đề xuất</th></tr></thead><tbody>';
			foreach ( $wait as $n => $x ) {
				$page = (string) ( $x['page'] ?? '' );
				$kinds = array( 'coin' => 'coin', 'exchange' => 'sàn', 'person' => 'nhân vật', 'org' => 'tổ chức' );
				$src = ! empty( $x['key'] ) ? 'trang ' . ( $kinds[ $x['kind'] ?? '' ] ?? '' ) . ' trên site' : 'gặp ' . (int) $x['n'] . ' lần trong bài';
				$extra = '<br><span style="font-size:11px;color:#646970">' . esc_html( $src ) . '</span><br><span style="font-size:11px">'
					. ( $page !== '' ? '<a href="https://en.wikipedia.org/wiki/' . esc_attr( rawurlencode( str_replace( ' ', '_', $page ) ) ) . '" target="_blank" rel="noopener">' . esc_html( $page ) . '</a>' : 'không có trang Wikipedia' )
					. ( ! empty( $x['desc'] ) ? ' — ' . esc_html( $x['desc'] ) : '' ) . '</span>';
				self::row_form( $n, (array) ( $x['loc'] ?? array() ), 'wait', array( 'approve' => array( 'Duyệt', true ), 'keep' => array( 'Giữ tên gốc', false ), 'notname' => array( 'Không phải tên', false ) ), $extra );
			}
			if ( ! $wait ) { echo '<tr><td colspan="2">Chưa có tên chờ duyệt.</td></tr>'; }
			echo '</tbody></table>';
		}
		echo '</div>';
	}
}
