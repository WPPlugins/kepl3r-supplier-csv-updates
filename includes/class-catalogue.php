<?php
/**
 * Native WooCommerce product reads and verified catalogue writes.
 *
 * @package Kepl3rSupplierCSV
 */
namespace Kepl3rSupplierCSV;
defined( 'ABSPATH' ) || exit;

class Held extends \RuntimeException {}

final class Catalogue {
	public static function locate( $sku ) {
		global $wpdb;
		$ids = Store::records( 'SELECT p.ID,l.sku AS sku FROM %i l JOIN %i p ON p.ID=l.product_id WHERE l.sku=%s AND p.post_type IN (%s,%s) AND p.post_status<>%s LIMIT 2', array( $wpdb->prefix . 'wc_product_meta_lookup', $wpdb->posts, $sku, 'product', 'product_variation', 'trash' ) );
		if ( ! $ids ) {
			$ids = Store::records( 'SELECT p.ID,m.meta_value AS sku FROM %i m JOIN %i p ON p.ID=m.post_id WHERE m.meta_key=%s AND m.meta_value=%s AND p.post_type IN (%s,%s) LIMIT 2', array( $wpdb->postmeta, $wpdb->posts, '_sku', $sku, 'product', 'product_variation' ) );
		}
		if ( count( $ids ) > 1 || ( $ids && $ids[0]['sku'] !== $sku ) ) {
			throw new Held( esc_html__( 'SKU is ambiguous or uses a different letter case in the shop.', 'kepl3r-supplier-csv-updates' ) );
		}
		return $ids ? (int) $ids[0]['ID'] : 0;
	}
	public static function clear( $id ) {
		if ( ! $id ) {
			return;
		}
		clean_post_cache( $id );
		wp_cache_delete( $id, 'post_meta' );
		wp_cache_delete( 'lookup_table', 'object_' . $id );
		\WC_Cache_Helper::invalidate_cache_group( 'product_' . $id );
		$cache = '\Automattic\WooCommerce\Internal\Caches\ProductCache';
		if ( class_exists( $cache ) ) {
			wc_get_container()->get( $cache )->remove( $id );
		}
	}
	public static function lock( $id ) {
		global $wpdb;
		Store::records( 'SELECT ID FROM %i WHERE ID=%d FOR UPDATE', array( $wpdb->posts, $id ) );
		Store::records( 'SELECT meta_id FROM %i WHERE post_id=%d FOR UPDATE', array( $wpdb->postmeta, $id ) );
		Store::records( 'SELECT term_taxonomy_id FROM %i WHERE object_id=%d FOR UPDATE', array( $wpdb->term_relationships, $id ) );
		Store::records( 'SELECT product_id FROM %i WHERE product_id=%d FOR UPDATE', array( $wpdb->prefix . 'wc_product_meta_lookup', $id ) );
		self::clear( $id );
	}
	public static function product( $id, $sku ) {
		$post = get_post( $id );
		$types = wp_get_object_terms( $id, 'product_type', array( 'fields' => 'slugs' ) );
		if ( ! $post || 'product' !== $post->post_type || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) || is_wp_error( $types ) || array_diff( $types, array( 'simple' ) ) ) {
			throw new Held( esc_html__( 'This SKU must belong to an available simple product.', 'kepl3r-supplier-csv-updates' ) );
		}
		$p = wc_get_product( $id );
		if ( ! $p || 'simple' !== $p->get_type() || $p->get_sku( 'edit' ) !== $sku || ! current_user_can( 'edit_post', $id ) ) {
			throw new Held( esc_html__( 'The product identity, type or editing permission changed.', 'kepl3r-supplier-csv-updates' ) );
		}
		return $p;
	}
	public static function values( $p, $fields ) {
		$out = array();
		if ( isset( $fields['price'] ) ) {
			$v = $p->get_regular_price( 'edit' );
			$out['price'] = '' === $v ? '' : wc_format_decimal( $v, wc_get_price_decimals() );
		}
		if ( isset( $fields['stock'] ) ) {
			if ( 'yes' !== get_option( 'woocommerce_manage_stock' ) || true !== $p->get_manage_stock( 'edit' ) || null === $p->get_stock_quantity( 'edit' ) ) {
				throw new Held( esc_html__( 'Enable quantity tracking for this shop and product before importing stock.', 'kepl3r-supplier-csv-updates' ) );
			}
			$out['stock'] = (int) $p->get_stock_quantity( 'edit' );
			$out['stock_status'] = $p->get_stock_status( 'edit' );
			$out['backorders'] = $p->get_backorders( 'edit' );
		}
		return $out;
	}
	public static function snapshot( $p, $fields ) {
		$marks = Observer::mark( $p->get_id() );
		$selected = array( 'identity_rev' => $marks['identity_rev'] );
		foreach ( array( 'price', 'stock' ) as $field ) {
			if ( isset( $fields[ $field ] ) ) {
				$selected[ $field . '_rev' ] = $marks[ $field . '_rev' ];
			}
		}
		if ( ! empty( $fields['created'] ) ) {
			$selected['edit_rev'] = $marks['edit_rev'];
		}
		return array( 'values' => self::values( $p, $fields ), 'marks' => $selected );
	}
	public static function check_sale( $p, $values ) {
		if ( isset( $values['price'] ) ) {
			$sale = $p->get_sale_price( 'edit' );
			// WooCommerce clears a sale at or above the new regular price during its native save.
			if ( '' !== $sale && ( '' === $values['price'] || $sale >= $values['price'] ) ) {
				throw new Held( esc_html__( 'The proposed regular price would clear an existing sale. Review the sale in WooCommerce first.', 'kepl3r-supplier-csv-updates' ) );
			}
		}
	}
	public static function assign( $p, $values ) {
		self::check_sale( $p, $values );
		if ( isset( $values['price'] ) ) {
			$p->set_regular_price( $values['price'] );
		}
		if ( isset( $values['stock'] ) ) {
			$p->set_stock_quantity( $values['stock'] );
			if ( isset( $values['stock_status'] ) ) {
				$p->set_stock_status( $values['stock_status'] );
			}
		}
	}
	public static function verify( $p, $expected ) {
		global $wpdb;
		$observed = self::values( $p, $expected );
		foreach ( $expected as $k => $v ) {
			if ( isset( $observed[ $k ] ) && $observed[ $k ] !== $v ) {
				throw new Held( esc_html__( 'WooCommerce returned a different value. The row was protected.', 'kepl3r-supplier-csv-updates' ) );
			}
		}
		$l = Store::first( 'SELECT sku, stock_quantity, stock_status, min_price FROM %i WHERE product_id=%d', array( $wpdb->prefix . 'wc_product_meta_lookup', $p->get_id() ) );
		if ( ! $l || $l['sku'] !== $p->get_sku( 'edit' ) || ( isset( $expected['stock'] ) && ( null === $l['stock_quantity'] || (int) $l['stock_quantity'] !== $expected['stock'] || $l['stock_status'] !== $p->get_stock_status( 'edit' ) ) ) ) {
			throw new Held( esc_html__( 'The WooCommerce catalogue lookup disagrees with the product. Check its lookup table and preview again.', 'kepl3r-supplier-csv-updates' ) );
		}
		if ( isset( $expected['price'] ) && '' !== $p->get_price( 'edit' ) && ( null === $l['min_price'] || wc_format_decimal( $l['min_price'], wc_get_price_decimals() ) !== wc_format_decimal( $p->get_price( 'edit' ), wc_get_price_decimals() ) ) ) {
			throw new Held( esc_html__( 'The indexed price differs from the native price. The row was protected.', 'kepl3r-supplier-csv-updates' ) );
		}
	}
	public static function archive_draft( $p ) {
		global $wpdb;
		$id = $p->get_id();
		if ( 'draft' !== $p->get_status( 'edit' ) || ! current_user_can( 'delete_post', $id ) || ! EMPTY_TRASH_DAYS ) {
			throw new Held( esc_html__( 'This draft cannot safely move to Trash. It remains available for review.', 'kepl3r-supplier-csv-updates' ) );
		}
		$order_ref = Store::first( 'SELECT order_id FROM %i WHERE product_id=%d LIMIT 1', array( $wpdb->prefix . 'wc_order_product_lookup', $id ) );
		$item_ref = Store::first( 'SELECT order_item_id FROM %i WHERE meta_key IN (%s,%s) AND meta_value=%s LIMIT 1', array( $wpdb->prefix . 'woocommerce_order_itemmeta', '_product_id', '_variation_id', (string) $id ) );
		if ( $order_ref || $item_ref ) {
			throw new Held( esc_html__( 'An order references this product. The draft was kept.', 'kepl3r-supplier-csv-updates' ) );
		}
		$reserved = Store::first( 'SELECT product_id FROM %i WHERE product_id=%d AND expires>UTC_TIMESTAMP() LIMIT 1', array( $wpdb->prefix . 'wc_reserved_stock', $id ) );
		if ( $reserved || ! wp_trash_post( $id ) || 'trash' !== get_post_status( $id ) ) {
			throw new Held( esc_html__( 'WooCommerce could not safely archive this draft.', 'kepl3r-supplier-csv-updates' ) );
		}
	}
}
