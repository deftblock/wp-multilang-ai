<?php
/**
 * Ngoài site: locale, <html lang>, hreflang, bộ chọn ngôn ngữ.
 */
defined( 'ABSPATH' ) || exit;

final class DB_ML_Front {
	public static function init() {
		add_action( 'set_logged_in_cookie', array( __CLASS__, 'login_cookie' ), 10, 4 );
		if ( is_admin() ) { return; }
		// Ngôn ngữ chưa mở: vẫn xem được (kiểm tra bản dịch) nhưng không cho Google lập chỉ mục
		if ( ! DB_ML::is_open( DB_ML::current() ) && ! headers_sent() ) { header( 'X-Robots-Tag: noindex, nofollow', true ); }
		self::root_redirect();
		self::sync_profile();
		add_filter( 'locale', array( __CLASS__, 'locale' ) );
		add_filter( 'language_attributes', array( __CLASS__, 'language_attributes' ) );
		add_action( 'wp_head', array( __CLASS__, 'hreflang' ), 2 );
		add_shortcode( 'lang_switcher', array( __CLASS__, 'switcher' ) );
		add_filter( 'wp_nav_menu_items', array( __CLASS__, 'menu_item' ), 20, 2 );
		add_action( 'wp_head', array( __CLASS__, 'css' ), 50 );
		add_action( 'wp_footer', array( __CLASS__, 'desktop_switcher' ), 50 );
		add_filter( 'rank_math/frontend/canonical', array( __CLASS__, 'canonical' ) );
	}

	/* ------------------------------------------------------------------ chọn ngôn ngữ cho người đọc
	 * Ưu tiên: lựa chọn đã lưu (cookie db_lang / hồ sơ thành viên) > ngôn ngữ trình duyệt.
	 * Chỉ trang chủ "/" tự chuyển (302); trang khác giữ ngôn ngữ của URL, không hiện thanh gợi ý đổi ngôn ngữ.
	 * nginx tính $db_pref (cookie, rồi Accept-Language; bot thì rỗng), truyền vào PHP qua fastcgi_param DB_PREF
	 * và đưa vào khoá cache của "/" (xem ops/nginx). */

	/**
	 * Trang gốc "/" (kể cả "/?s=…"): mọi URL đều có mã ngôn ngữ, nên luôn chuyển 302 sang ngôn ngữ người đọc
	 * (cookie / trình duyệt, nginx tính $db_pref); bot, ngôn ngữ chưa mở hoặc không xác định -> ngôn ngữ mặc định (/en/).
	 */
	private static function root_redirect() {
		$m = $_SERVER['REQUEST_METHOD'] ?? '';
		$uri = (string) ( DB_ML_Routing::$original_uri ?: ( $_SERVER['REQUEST_URI'] ?? '' ) );
		if ( ( $m !== 'GET' && $m !== 'HEAD' ) || (string) strtok( $uri, '?' ) !== '/' ) { return; }
		$p = (string) ( $_SERVER['DB_PREF'] ?? '' );
		$to = ( DB_ML::is_valid( $p ) && DB_ML::is_open( $p ) ) ? $p : DB_ML::default_lang();
		$q = (string) wp_parse_url( $uri, PHP_URL_QUERY );
		header( 'X-Accel-Expires: 3600' );            // nginx giữ bản 302 riêng cho từng ngôn ngữ (khoá cache có $db_pref)
		header( 'Cache-Control: private, no-cache' ); // trình duyệt và Cloudflare không giữ
		wp_redirect( DB_ML_Links::home_of( $to ) . ( $q !== '' ? '?' . $q : '' ), 302, 'DeftBlock' );
		exit;
	}

	/** Thành viên đổi ngôn ngữ (cookie) thì lưu vào hồ sơ */
	private static function sync_profile() {
		$c = $_COOKIE['db_lang'] ?? '';
		if ( ! DB_ML::is_valid( $c ) || ! is_user_logged_in() ) { return; }
		$u = get_current_user_id();
		if ( get_user_meta( $u, 'db_lang', true ) !== $c ) { update_user_meta( $u, 'db_lang', $c ); }
	}

	/** Đăng nhập trên máy mới (chưa có cookie): lấy ngôn ngữ trong hồ sơ */
	public static function login_cookie( $cookie, $expire, $expiration, $user_id ) {
		$l = get_user_meta( (int) $user_id, 'db_lang', true );
		if ( ! DB_ML::is_valid( $l ) || DB_ML::is_valid( $_COOKIE['db_lang'] ?? '' ) || headers_sent() ) { return; }
		setcookie( 'db_lang', $l, array( 'expires' => time() + YEAR_IN_SECONDS, 'path' => '/', 'secure' => is_ssl(), 'samesite' => 'Lax' ) );
	}

	public static function locale( $l ) {
		return DB_ML::languages()[ DB_ML::current() ]['locale'] ?? $l;
	}

	public static function language_attributes( $out ) {
		$h = DB_ML::languages()[ DB_ML::current() ]['hreflang'];
		return preg_match( '/lang="[^"]*"/', $out ) ? preg_replace( '/lang="[^"]*"/', 'lang="' . esc_attr( $h ) . '"', $out ) : $out . ' lang="' . esc_attr( $h ) . '"';
	}

	/** [lang => url] các phiên bản của trang đang xem (chỉ ngôn ngữ đã có bản) */
	public static function alternates() {
		// Chỉ ngôn ngữ đang mở (bộ chọn, hreflang, thanh gợi ý không trỏ tới ngôn ngữ chưa mở)
		return array_intersect_key( self::alternates_all(), array_flip( DB_ML::open_codes() ) );
	}

	/** [lang => url] mọi ngôn ngữ đã có bản (kể cả chưa mở) */
	public static function alternates_all() {
		$out = array();
		// Đường dẫn trong (đã tách tiền tố ngôn ngữ, đường dẫn gốc tiếng Việt): url_for() đổi đường dẫn gốc + phân trang theo ngôn ngữ
		$path = (string) strtok( (string) ( $_SERVER['REQUEST_URI'] ?? '/' ), '?' );
		$by_path = function () use ( $path ) {
			$o = array();
			foreach ( DB_ML::codes() as $l ) { $o[ $l ] = DB_ML_Links::url_for( $path, $l ); }
			return $o;
		};
		if ( is_front_page() || is_home() ) {
			if ( is_paged() ) { return $by_path(); }
			foreach ( DB_ML::codes() as $l ) {
				$out[ $l ] = DB_ML_Links::home_of( $l );
			}
			return $out;
		}
		// Trang dùng chung / bài dữ liệu: cùng nội dung, mỗi ngôn ngữ một URL
		if ( DB_ML_Data::is_shared_view() ) {
			return $by_path();
		}
		if ( is_singular( DB_ML::post_types() ) ) {
			foreach ( DB_ML::post_translations( get_queried_object_id() ) as $l => $id ) {
				if ( get_post_status( $id ) === 'publish' ) { $out[ $l ] = get_permalink( $id ); }
			}
			return $out;
		}
		$o = get_queried_object();
		if ( $o instanceof WP_Term && in_array( $o->taxonomy, DB_ML::taxonomies(), true ) ) {
			$pg = is_paged() ? (int) get_query_var( 'paged' ) : 0;
			foreach ( DB_ML::term_translations( $o->term_id ) as $l => $id ) {
				$t = get_term( $id, $o->taxonomy );
				if ( ! $t || is_wp_error( $t ) ) { continue; }
				$u = get_term_link( $t );
				if ( is_wp_error( $u ) ) { continue; }
				// Trang 2, 3… của chuyên mục: thêm phân trang (add_prefix đổi /page/N <-> /trang/N theo ngôn ngữ)
				$out[ $l ] = $pg > 1 ? DB_ML_Links::add_prefix( untrailingslashit( $u ) . '/page/' . $pg, $l ) : $u;
			}
			return $out;
		}
		// Danh sách theo loại bài (nhân vật, tổ chức…), trang tác giả, lưu trữ theo ngày, trang chi tiết danh mục coin:
		// cùng cấu trúc URL ở mọi ngôn ngữ, chỉ khác tiền tố + đường dẫn gốc
		if ( is_post_type_archive() || is_author() || is_date() || get_query_var( 'db_dm' ) ) {
			return $by_path();
		}
		return $out;
	}

	public static function hreflang() {
		$alt = self::alternates();
		if ( count( $alt ) < 2 ) { return; }
		$langs = DB_ML::languages();
		foreach ( $alt as $l => $url ) {
			printf( '<link rel="alternate" hreflang="%s" href="%s" />' . "\n", esc_attr( $langs[ $l ]['hreflang'] ), esc_url( $url ) );
		}
		$x = $alt['en'] ?? ( $alt[ DB_ML::default_lang() ] ?? reset( $alt ) );
		printf( '<link rel="alternate" hreflang="x-default" href="%s" />' . "\n", esc_url( $x ) );
	}

	public static function canonical( $c ) {
		$l = DB_ML::current();
		return ( $c && ! ( $l === DB_ML::default_lang() && $l === DB_ML::SOURCE ) ) ? DB_ML_Links::add_prefix( $c, $l ) : $c;
	}

	/** Danh sách link sang các ngôn ngữ; ngôn ngữ chưa có bản dịch -> trang chủ của ngôn ngữ đó */
	public static function switcher( $atts = array() ) {
		$alt = self::alternates();
		$cur = DB_ML::current();
		$langs = DB_ML::languages();
		$items = '';
		foreach ( $langs as $l => $info ) {
			if ( ! DB_ML::is_open( $l ) && $l !== $cur ) { continue; } // ngôn ngữ chưa mở: ẩn (trừ khi đang xem nó)
			$url = $alt[ $l ] ?? DB_ML_Links::home_of( $l );
			$items .= sprintf( '<li class="db-lang-item%s"><a href="%s" hreflang="%s" lang="%s" data-db-l="%s">%s</a></li>',
				$l === $cur ? ' db-lang-current' : '', esc_url( $url ), esc_attr( $info['hreflang'] ), esc_attr( $info['hreflang'] ), esc_attr( $l ), esc_html( $info['native'] ) );
		}
		return '<div class="db-lang"><button type="button" class="db-lang-btn" aria-haspopup="true" aria-expanded="false" aria-label="Language">'
			. '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3c2.5 2.7 3.8 5.7 3.8 9s-1.3 6.3-3.8 9c-2.5-2.7-3.8-5.7-3.8-9s1.3-6.3 3.8-9z"/></svg>'
			. '<span>' . esc_html( strtoupper( $cur ) ) . '</span></button><ul class="db-lang-list">' . $items . '</ul></div>';
	}

	/** Gắn bộ chọn ngôn ngữ vào cuối menu header */
	public static function menu_item( $items, $args ) {
		$menu = ! empty( $args->menu ) ? wp_get_nav_menu_object( $args->menu ) : null;
		$is_main = ( $args->theme_location ?? '' ) === 'header-menu' || ( $menu && strtolower( $menu->name ) === 'main' );
		if ( ! $is_main || strpos( $items, 'db-lang-menu' ) !== false ) { return $items; }
		return $items . '<li class="menu-item db-lang-menu">' . self::switcher() . '</li>';
	}

	/** Header desktop của tagDiv dựng menu riêng (không qua wp_nav_menu_items): chèn bằng JS */
	public static function desktop_switcher() {
		echo '<template id="db-lang-tpl"><li class="menu-item db-lang-menu">' . self::switcher() . '</li></template>'; // phpcs:ignore
		?>
<script>(function(){
/* Bấm chọn ngôn ngữ: lưu lựa chọn (cookie db_lang, 1 năm) để trang gốc "/" chuyển đúng ngôn ngữ và hồ sơ thành viên cập nhật theo.
   Trước đây do assets/lang-hint.js làm; bỏ file đó thì lựa chọn cũ bị kẹt mãi (17/12: logo dẫn về /tr/) */
document.addEventListener('click',function(e){var a=e.target&&e.target.closest&&e.target.closest('[data-db-l]');if(!a)return;var l=a.getAttribute('data-db-l');
if(/^(vi|en|zh|zh-tw|ko|ja|es|pt|ru|tr|de|fr)$/.test(l))document.cookie='db_lang='+l+'; path=/; max-age=31536000; SameSite=Lax'+(location.protocol==='https:'?'; Secure':'');},true);
function run(){var t=document.getElementById('db-lang-tpl');if(!t)return;
/* Desktop: đặt bên trái nút tài khoản (plugin members); không có nút tài khoản thì gắn cuối menu */
var accs=document.querySelectorAll('.td-header-desktop-wrap .db-acc-wrap:not(.db-acc-mob)');
if(accs.length){document.querySelectorAll('.td-header-desktop-wrap .db-lang-menu').forEach(function(m){m.remove();});accs.forEach(function(a){if(a.previousElementSibling&&a.previousElementSibling.classList.contains('db-lang-hd'))return;var d=t.content.querySelector('.db-lang').cloneNode(true);d.classList.add('db-lang-hd');a.insertAdjacentElement('beforebegin',d);});}
else{document.querySelectorAll('ul.tdb-block-menu.tdb-menu').forEach(function(u){if(u.querySelector('.db-lang-menu'))return;u.appendChild(t.content.cloneNode(true));});}
/* Mobile: đặt trong cụm nút tài khoản ở hàng logo, bỏ bản ở cuối menu ngang (bị khuất, danh sách bị cắt) */
document.querySelectorAll('.td-header-mobile-wrap .db-acc-mob').forEach(function(a){if(a.querySelector('.db-lang'))return;var d=t.content.querySelector('.db-lang').cloneNode(true);d.classList.add('db-lang-mob');a.insertAdjacentElement('afterbegin',d);document.querySelectorAll('.td-header-mobile-wrap .tdb_mobile_horiz_menu .db-lang-menu').forEach(function(m){m.remove();});});
document.querySelectorAll('.db-lang-btn').forEach(function(b){if(b.dataset.on)return;b.dataset.on=1;b.addEventListener('click',function(e){e.stopPropagation();var w=b.parentNode,o=w.classList.contains('open');document.querySelectorAll('.db-lang.open').forEach(function(x){x.classList.remove('open');});if(!o)w.classList.add('open');b.setAttribute('aria-expanded',!o);});});
var hv=window.matchMedia&&matchMedia('(hover:hover) and (pointer:fine)').matches;if(hv)document.querySelectorAll('.db-lang').forEach(function(w){if(w.dataset.hv)return;w.dataset.hv=1;w.addEventListener('mouseleave',function(){w.classList.remove('open');var b=w.querySelector('.db-lang-btn');if(b)b.setAttribute('aria-expanded','false');});});
document.addEventListener('click',function(){document.querySelectorAll('.db-lang.open').forEach(function(x){x.classList.remove('open');});});}
/* Chạy sau khi plugin members đã chèn nút tài khoản (cũng chờ DOMContentLoaded) */
if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',function(){setTimeout(run,0);});else setTimeout(run,0);
})();</script>
		<?php
	}

	public static function css() {
		?>
<style id="db-lang-css">
.db-lang{position:relative;display:inline-block;flex:0 0 auto}
.tdb-menu .db-lang-menu{display:flex;align-items:center;margin-left:12px}
.db-lang-btn{display:inline-flex;align-items:center;gap:6px;height:36px;padding:0 12px;border:0;border-radius:8px;background:#eff2f5;color:#0d1421!important;font:400 14px/1 "Helvetica Neue",Helvetica,Arial,sans-serif;cursor:pointer;white-space:nowrap;vertical-align:middle}
.db-lang-btn:hover{background:#e3e7ec}
.db-lang-btn svg{width:18px;height:18px;flex:0 0 auto}
.db-lang-list{display:none;position:absolute;right:0;top:42px;z-index:10050;margin:0;padding:6px;list-style:none;background:#fff;border:1px solid #e5e8ed;border-radius:10px;box-shadow:0 8px 24px rgba(13,20,33,.12);min-width:160px}
.db-lang.open .db-lang-list{display:block}
/* Máy có chuột: rê vào nút là hiện danh sách; ::before phủ khoảng hở giữa nút và danh sách để rê xuống không bị tắt */
@media (hover:hover) and (pointer:fine){.db-lang:hover .db-lang-list{display:block}.db-lang-list::before{content:"";position:absolute;left:0;right:0;top:-8px;height:8px}}
.db-lang-list li{margin:0;padding:0;list-style:none}
.db-lang-list a{display:block;padding:9px 12px;border-radius:6px;color:#0d1421!important;font:400 14px/1.4 "Helvetica Neue",Helvetica,Arial,sans-serif;white-space:nowrap;text-decoration:none!important}
.db-lang-list a:hover{background:#eff2f5}
.db-lang-current a{font-weight:700}
.db-acc-mob{display:flex!important;align-items:center;gap:6px}
.db-lang-mob .db-lang-btn{height:32px;padding:0 10px}
.db-lang-mob .db-lang-btn svg{display:none}
.db-lang-mob .db-lang-list{top:38px}
@media (max-width:389px){.db-acc-mob{gap:4px}.db-lang-mob .db-lang-btn{padding:0 6px;font-size:13px}.td-header-mobile-wrap .db-acc-mob .db-acc-btn{padding:0 8px;font-size:13px}.td-header-mobile-wrap .db-acc-mob .db-acc-btn.is-user{padding:0 2px}}
</style>
		<?php
	}
}
