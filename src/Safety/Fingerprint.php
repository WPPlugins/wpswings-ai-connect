<?php
/**
 * Fingerprints of the items an approval acts on.
 *
 * @package WPSwings\AIConnect
 */

namespace WPSwings\AIConnect\Safety;

defined( 'ABSPATH' ) || exit;

/**
 * A hash of an item as it is now. It is stored with an approval request and compared when the
 * request is approved: an item that changed while the request waited is not acted on, because the
 * administrator approved what they saw (docs/ARCHITECTURE.md, section 16).
 *
 * @since 0.1.0
 */
final class Fingerprint {

	/**
	 * Post fields that make up a post's fingerprint.
	 */
	const POST_FIELDS = array( 'post_author', 'post_date_gmt', 'post_content', 'post_title', 'post_excerpt', 'post_status', 'post_password', 'post_name', 'post_parent', 'menu_order', 'post_type' );

	/**
	 * Meta keys left out: they change without anyone editing the item (locks, sales counts, stock,
	 * coupon usage, ratings).
	 */
	const VOLATILE_META = array( '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date', 'total_sales', '_stock', '_stock_status', '_wc_average_rating', '_wc_rating_count', '_wc_review_count', 'usage_count', '_used_by' );

	/**
	 * A post of any type (products and coupons included): its fields and meta. "missing" when it
	 * does not exist.
	 *
	 * @since 0.1.0
	 * @param int $id Post id.
	 */
	public static function post( int $id ): string {
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post instanceof \WP_Post ) {
			return 'missing';
		}
		$fields = array();
		foreach ( self::POST_FIELDS as $field ) {
			$fields[ $field ] = (string) $post->$field;
		}
		$meta = array_diff_key( (array) get_post_meta( $id ), array_flip( self::volatile_meta() ) );
		ksort( $meta );
		return self::hash( array( $fields, $meta ) );
	}

	/**
	 * Meta keys left out of a post's fingerprint: VOLATILE_META and the keys the site adds with the
	 * wps_ai_fingerprint_volatile_meta filter. The built-in keys always stay out.
	 *
	 * @since NEXT
	 * @return string[]
	 */
	public static function volatile_meta(): array {
		/**
		 * Filters the meta keys left out of the fingerprint of an item waiting for approval. Changes
		 * to these keys never stop an approved call, e.g. a view counter or an SEO score that another
		 * plugin updates on its own. Only string keys are used; the built-in keys cannot be removed.
		 *
		 * @since NEXT
		 * @param string[] $keys Meta keys. Default Fingerprint::VOLATILE_META.
		 */
		$keys = apply_filters( 'wps_ai_fingerprint_volatile_meta', self::VOLATILE_META ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingSinceVersionComment -- NEXT becomes the version at release, as for all new code.
		$keys = is_array( $keys ) ? array_filter( $keys, 'is_string' ) : array();
		return array_values( array_unique( array_merge( self::VOLATILE_META, $keys ) ) );
	}

	/**
	 * A hash of any data.
	 *
	 * @since 0.1.0
	 * @param mixed $data Data.
	 */
	public static function hash( $data ): string {
		return hash( 'sha256', (string) wp_json_encode( $data ) );
	}
}
