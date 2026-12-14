<?php
/**
 * Notice edits, even when a value is changed back to the same number.
 *
 * @package Kepl3rSupplierCSV
 */
namespace Kepl3rSupplierCSV;
defined( 'ABSPATH' ) || exit;

final class Observer {
	private static $own = 0;
	public static function owned( $fn ) {
		++self::$own;
		try {
			return $fn();
		} finally {
			--self::$own;
		}
	}
	public static function register() {
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'meta' ), 10, 3 );
		}
		add_action( 'post_updated', array( __CLASS__, 'post' ), 10, 3 );
		add_action( 'set_object_terms', array( __CLASS__, 'terms' ), 10, 6 );
		add_action( 'before_delete_post', static function ( $id ) { self::notice( $id, 'identity' ); } );
		add_action( 'woocommerce_updated_product_stock', static function ( $id ) { self::notice( $id, 'stock' ); } );
		add_action( 'woocommerce_new_order_item', static function ( $id, $item ) {
			if ( $item instanceof \WC_Order_Item_Product ) {
				self::notice( $item->get_product_id(), 'stock' );
			}
		}, 10, 2 );
	}
	public static function meta( $meta_id, $id, $key ) {
		if ( in_array( $key, array( '_edit_lock', '_edit_last', '_wp_old_slug' ), true ) ) {
			return;
		}
		$field = 'other';
		if ( '_sku' === $key ) {
			$field = 'identity';
		} elseif ( in_array( $key, array( '_regular_price', '_sale_price', '_sale_price_dates_from', '_sale_price_dates_to' ), true ) ) {
			$field = 'price';
		} elseif ( in_array( $key, array( '_stock', '_stock_status', '_manage_stock', '_backorders' ), true ) ) {
			$field = 'stock';
		}
		self::notice( $id, $field );
	}
	public static function post( $id, $after, $before ) {
		if ( ! in_array( $after->post_type, array( 'product', 'product_variation' ), true ) ) {
			return;
		}
		if ( $after->post_status !== $before->post_status || $after->post_parent !== $before->post_parent || $after->post_type !== $before->post_type ) {
			self::notice( $id, 'identity' );
		} elseif ( $after != $before ) {
			self::notice( $id, 'other' );
		}
	}
	public static function terms( $id, $terms, $tt_ids, $tax, $append, $old ) {
		$current = array_map( 'intval', (array) $tt_ids );
		$old_ids = array_map( 'intval', (array) $old );
		sort( $current );
		sort( $old_ids );
		if ( $append || $current !== $old_ids ) {
			self::notice( $id, 'product_type' === $tax ? 'identity' : 'other' );
		}
	}
	private static function notice( $id, $field ) {
		if ( self::$own || ! $id || ! get_option( 'slfree_has_watches' ) ) {
			return;
		}
		try {
			self::bump( $id, array( $field ) );
		} catch ( \Throwable $e ) {
			// A shop's checkout must continue. Changing the epoch protects old approvals.
			update_option( 'slfree_epoch', wp_generate_uuid4(), false );
		}
	}
	public static function bump( $id, $fields ) {
		Store::write(
			'UPDATE %i SET identity_rev=identity_rev+%d, price_rev=price_rev+%d, stock_rev=stock_rev+%d, edit_rev=edit_rev+1 WHERE product_id=%d',
			array( Store::table( 'watch' ), (int) in_array( 'identity', $fields, true ), (int) in_array( 'price', $fields, true ), (int) in_array( 'stock', $fields, true ), $id )
		);
	}
	public static function mark( $id ) {
		if ( ! get_option( 'slfree_has_watches' ) ) {
			update_option( 'slfree_has_watches', 1, false );
		}
		Store::write( 'INSERT INTO %i (product_id) VALUES (%d) ON DUPLICATE KEY UPDATE product_id=VALUES(product_id)', array( Store::table( 'watch' ), $id ) );
		$row = Store::first( 'SELECT identity_rev,price_rev,stock_rev,edit_rev FROM %i WHERE product_id=%d', array( Store::table( 'watch' ), $id ) );
		return array_map( 'intval', $row );
	}
}
