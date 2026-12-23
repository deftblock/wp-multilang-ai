<?php
/**
 * Menu theo ngôn ngữ, dựng động từ menu tiếng Việt (không phải quản lý menu riêng cho từng tiếng):
 *  - mục là bài/trang/chuyên mục -> trỏ sang bản dịch (tiêu đề + link) nếu đã có
 *  - mục tự tạo (custom) -> tiêu đề dịch qua bảng chuỗi, link nội bộ thêm tiền tố ngôn ngữ
 */
defined( 'ABSPATH' ) || exit;

final class DB_ML_Menus {
	public static function init() {
		if ( is_admin() ) { return; }
		add_filter( 'wp_get_nav_menu_items', array( __CLASS__, 'items' ), 20, 3 );
	}

	public static function items( $items, $menu, $args ) {
		$lang = DB_ML::current();
		if ( ! $items ) { return $items; }
		if ( $lang === DB_ML::SOURCE ) {
			// Tiếng Việt sau khi ra mắt nằm ở /vi/: tiêu đề giữ nguyên, link tự nhập (vd. /tien-dien-tu) phải có tiền tố
			if ( DB_ML::prefix( $lang ) !== '' ) {
				foreach ( $items as $it ) { if ( $it->type === 'custom' ) { $it->url = self::url( $it, $lang ); } }
			}
			return $items;
		}
		// Tiêu đề mục: nạp bản dịch một lần cho cả menu thay vì một SELECT mỗi mục
		DB_ML_Queue::prime_strings( wp_list_pluck( $items, 'title' ), $lang );
		foreach ( $items as $it ) {
			$it->title = self::title( $it, $lang );
			$it->url = self::url( $it, $lang );
		}
		return $items;
	}

	private static function title( $it, $lang ) {
		if ( $it->type === 'post_type' && in_array( $it->object, DB_ML::post_types(), true ) ) {
			$t = DB_ML::post_translation( (int) $it->object_id, $lang );
			$orig = get_the_title( (int) $it->object_id );
			// Mục giữ tên gốc của bài -> dùng tên bản dịch; mục đặt tên riêng -> dịch chuỗi
			if ( $t && ( $it->post_title === '' || $it->title === $orig ) ) { return get_the_title( $t ); }
		}
		if ( $it->type === 'taxonomy' && in_array( $it->object, DB_ML::taxonomies(), true ) ) {
			$t = DB_ML::term_translations( (int) $it->object_id )[ $lang ] ?? 0;
			$src = get_term( (int) $it->object_id );
			if ( $t && $src && ( $it->post_title === '' || $it->title === $src->name ) ) { return get_term_field( 'name', $t ); }
		}
		// Mục menu là tên coin / sàn / tài sản ("Bitcoin", "Ethereum"): giữ nguyên tên ở mọi ngôn ngữ
		if ( isset( DB_ML_UI::keep_names()[ DB_ML_UI::norm( $it->title ) ] ) ) { return $it->title; }
		return DB_ML_Queue::string( $it->title, $lang, 'menu' );
	}

	private static function url( $it, $lang ) {
		if ( $it->type === 'post_type' && in_array( $it->object, DB_ML::post_types(), true ) ) {
			$t = DB_ML::post_translation( (int) $it->object_id, $lang );
			return $t ? get_permalink( $t ) : $it->url;
		}
		if ( $it->type === 'taxonomy' && in_array( $it->object, DB_ML::taxonomies(), true ) ) {
			$t = DB_ML::term_translations( (int) $it->object_id )[ $lang ] ?? 0;
			$l = $t ? get_term_link( $t ) : '';
			return ( $l && ! is_wp_error( $l ) ) ? $l : $it->url;
		}
		// Link nội bộ tự nhập (vd. /tien-dien-tu) -> thêm tiền tố ngôn ngữ
		if ( $it->url && $it->url !== '#' && strpos( $it->url, untrailingslashit( get_option( 'home' ) ) ) === 0 ) {
			return DB_ML_Links::add_prefix( $it->url, $lang );
		}
		return $it->url;
	}
}
