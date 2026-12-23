<?php
/**
 * Khai báo trong schema (Rank Math JSON-LD) rằng bài dịch là bản dịch của bài gốc: translationOfWork, inLanguage.
 * Không hiện chữ nào trên trang (không có dòng ghi chú bản dịch). Tắt: add_filter( 'db_ml_translation_schema', '__return_false' ).
 */
defined( 'ABSPATH' ) || exit;

final class DB_ML_Disclosure {
	public static function init() {
		if ( is_admin() ) { return; }
		add_filter( 'rank_math/json_ld', array( __CLASS__, 'schema' ), 99, 2 );
	}

	/** Bài gốc (đã xuất bản) của bài dịch đang xem, hoặc null */
	private static function source() {
		if ( ! is_singular() || ! apply_filters( 'db_ml_translation_schema', true ) ) { return null; }
		$p = get_queried_object();
		if ( ! $p instanceof WP_Post || $p->post_type === 'page' || ! in_array( $p->post_type, DB_ML::post_types(), true ) ) { return null; }
		$lang = DB_ML::post_lang( $p );
		$src = (int) get_post_meta( $p->ID, DB_ML::M_GROUP, true );
		if ( ! $src || $src === $p->ID || get_post_status( $src ) !== 'publish' ) { return null; }
		return array( 'id' => $src, 'lang' => $lang, 'from' => DB_ML::post_lang( $src ) );
	}

	/** Thêm translationOfWork / inLanguage vào thực thể bài viết của Rank Math */
	public static function schema( $data, $jsonld = null ) {
		$s = self::source();
		if ( ! $s || ! is_array( $data ) ) { return $data; }
		$hl = DB_ML::languages()[ $s['lang'] ]['hreflang'] ?? $s['lang'];
		foreach ( $data as $k => $e ) {
			if ( ! is_array( $e ) ) { continue; }
			$types = (array) ( $e['@type'] ?? array() );
			if ( ! array_intersect( $types, array( 'Article', 'NewsArticle', 'BlogPosting', 'TechArticle' ) ) ) { continue; }
			$data[ $k ]['inLanguage'] = $hl;
			$data[ $k ]['translationOfWork'] = array( '@type' => $types[0], '@id' => get_permalink( $s['id'] ), 'url' => get_permalink( $s['id'] ), 'inLanguage' => DB_ML::languages()[ $s['from'] ]['hreflang'] ?? $s['from'] );
		}
		return $data;
	}
}

add_action( 'init', array( 'DB_ML_Disclosure', 'init' ) );
