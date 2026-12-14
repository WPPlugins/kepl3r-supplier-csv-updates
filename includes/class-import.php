<?php
/**
 * Resumable manual CSV previews, row commits and whole-import rollback.
 *
 * @package Kepl3rSupplierCSV
 */
namespace Kepl3rSupplierCSV;
defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/class-catalogue.php';

final class Import {
	const BATCH = 30;
	const WINDOW = 262144;
	public static function can_run() {
		return current_user_can( 'manage_woocommerce' ) && current_user_can( 'edit_products' );
	}
	public static function upload( $path, $label ) {
		if ( ! self::can_run() ) {
			throw new Held( esc_html__( 'Shop catalogue permission is required.', 'kepl3r-supplier-csv-updates' ) );
		}
		$size = filesize( $path );
		if ( ! $size || $size > Store::MAX_FILE ) {
			throw new Held( esc_html__( 'Choose a non-empty CSV up to 16 MiB, or the smaller upload limit shown by your host.', 'kepl3r-supplier-csv-updates' ) );
		}
		$stream = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Reading PHP’s verified upload temporary file.
		if ( ! $stream ) {
			throw new Held( esc_html__( 'The uploaded file could not be read.', 'kepl3r-supplier-csv-updates' ) );
		}
		try {
			$probe = fread( $stream, self::WINDOW ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Bounded temporary input.
			if ( false === $probe || false !== strpos( $probe, "\0" ) ) {
				throw new Held( esc_html__( 'Save this file as a UTF-8 CSV and try again.', 'kepl3r-supplier-csv-updates' ) );
			}
			$chosen = self::header( $probe, $size );
			rewind( $stream );
			return Store::atomic( static function () use ( $chosen, $size, $label, $stream ) {
				$id = Store::add( 'jobs', array( 'owner' => get_current_user_id(), 'label' => substr( sanitize_file_name( $label ), 0, 150 ), 'state' => 'mapping', 'size_bytes' => $size, 'byte_offset' => $chosen['end'], 'headings' => wp_json_encode( $chosen['names'] ), 'settings' => wp_json_encode( array( 'sep' => $chosen['sep'] ) ), 'epoch' => get_option( 'slfree_epoch' ), 'shop_hash' => Store::shop_hash(), 'currency' => get_woocommerce_currency(), 'note' => '', 'created' => Store::time(), 'updated' => Store::time() ) );
				$part = 0;
				$bytes = 0;
				while ( ! feof( $stream ) ) {
					$chunk = fread( $stream, Store::CHUNK ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Bounded private database staging.
					if ( false === $chunk ) {
						throw new Held( esc_html__( 'The file stopped before the upload was complete.', 'kepl3r-supplier-csv-updates' ) );
					}
					if ( '' !== $chunk ) {
						Store::add( 'parts', array( 'job_id' => $id, 'part_no' => $part++, 'content' => $chunk ) );
						$bytes += strlen( $chunk );
					}
				}
				if ( $bytes !== $size ) {
					throw new Held( esc_html__( 'The file changed while it was being stored. Upload it again.', 'kepl3r-supplier-csv-updates' ) );
				}
				return $id;
			} );
		} finally {
			fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the local upload handle.
		}
	}
	private static function memory_stream( $data ) {
		$f = fopen( 'php://memory', 'w+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Small, bounded in-memory CSV input.
		fwrite( $f, $data ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Writes only to a memory stream.
		rewind( $f );
		return $f;
	}
	private static function header( $data, $size ) {
		$winner = null;
		foreach ( array( ',', ';', "\t", '|' ) as $sep ) {
			$f = self::memory_stream( $data );
			$row = fgetcsv( $f, 0, $sep, '"', '' );
			$end = ftell( $f );
			fclose( $f ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Memory stream.
			if ( ! $row || count( $row ) < 2 || count( $row ) > 80 || ( $end === strlen( $data ) && $size > $end ) ) {
				continue;
			}
			$row[0] = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $row[0] );
			$names = array_map( 'trim', $row );
			foreach ( $names as $name ) {
				if ( '' === $name || strlen( $name ) > 150 || 1 !== preg_match( '//u', $name ) ) {
					continue 2;
				}
			}
			if ( ! $winner || count( $names ) > count( $winner['names'] ) ) {
				$winner = array( 'names' => $names, 'sep' => $sep, 'end' => $end );
			}
		}
		if ( ! $winner ) {
			throw new Held( esc_html__( 'Use a UTF-8 heading row with 2 to 80 named columns separated by commas, tabs, semicolons or pipes.', 'kepl3r-supplier-csv-updates' ) );
		}
		return $winner;
	}
	public static function command( $id, $action, $input = array() ) {
		if ( ! self::can_run() ) {
			throw new Held( esc_html__( 'Shop catalogue permission is required.', 'kepl3r-supplier-csv-updates' ) );
		}
		return Store::serial( 'worker', static function () use ( $id, $action, $input ) {
			$job = Store::job( $id );
			$state = $job['state'];
			if ( in_array( $action, array( 'apply', 'undo', 'continue', 'map' ), true ) && ( ! hash_equals( $job['shop_hash'], Store::shop_hash() ) || $job['epoch'] !== get_option( 'slfree_epoch' ) || $job['currency'] !== get_woocommerce_currency() ) ) {
				throw new Held( esc_html__( 'The shop address, currency or change history differs from this preview. Start a fresh import. The old journal remains readable.', 'kepl3r-supplier-csv-updates' ) );
			}
			if ( 'map' === $action && 'mapping' === $state ) {
				$settings = json_decode( $job['settings'], true );
				$names = json_decode( $job['headings'], true );
				$map = array();
				foreach ( array( 'sku', 'name', 'price', 'stock' ) as $field ) {
					$v = (string) ( $input[ $field ] ?? '' );
					if ( '' === $v ) {
						continue;
					}
					if ( ! ctype_digit( $v ) || ! array_key_exists( (int) $v, $names ) || in_array( (int) $v, $map, true ) ) {
						throw new Held( esc_html__( 'Choose a different source column for each mapped field.', 'kepl3r-supplier-csv-updates' ) );
					}
					$map[ $field ] = (int) $v;
				}
				if ( ! isset( $map['sku'] ) || ( ! isset( $map['price'] ) && ! isset( $map['stock'] ) ) ) {
					throw new Held( esc_html__( 'Map the SKU and at least one of regular price or stock quantity.', 'kepl3r-supplier-csv-updates' ) );
				}
				$settings['create'] = ! empty( $input['create'] );
				if ( $settings['create'] && ( ! isset( $map['name'] ) || ! current_user_can( 'publish_products' ) ) ) {
					throw new Held( esc_html__( 'To create drafts, map a product name and use an account that can publish products.', 'kepl3r-supplier-csv-updates' ) );
				}
				$settings['fields'] = $map;
				Store::change( 'jobs', $id, array( 'settings' => wp_json_encode( $settings ), 'state' => 'reading', 'updated' => Store::time() ) );
			} elseif ( 'apply' === $action && 'ready' === $state ) {
				if ( strtotime( $job['updated'] . ' UTC' ) + DAY_IN_SECONDS < time() ) {
					throw new Held( esc_html__( 'This preview is over 24 hours old. Upload the file again for a fresh comparison.', 'kepl3r-supplier-csv-updates' ) );
				}
				Store::transactions_available();
				Store::change( 'jobs', $id, array( 'state' => 'applying', 'applied_at' => Store::time(), 'updated' => Store::time() ) );
			} elseif ( 'undo' === $action && 'complete' === $state ) {
				if ( strtotime( $job['applied_at'] . ' UTC' ) + Store::DAYS * DAY_IN_SECONDS < time() ) {
					throw new Held( esc_html__( 'This import is outside its 30-day rollback window.', 'kepl3r-supplier-csv-updates' ) );
				}
				Store::transactions_available();
				Store::change( 'jobs', $id, array( 'state' => 'undoing', 'updated' => Store::time() ) );
			} elseif ( 'cancel' === $action && in_array( $state, array( 'reading', 'ready', 'mapping' ), true ) ) {
				Store::change( 'jobs', $id, array( 'state' => 'cancelled', 'updated' => Store::time() ) );
			} elseif ( 'continue' === $action ) {
				if ( 'reading' === $state ) {
					self::preview( $job );
				} elseif ( in_array( $state, array( 'applying', 'undoing' ), true ) ) {
					self::process( $job );
				}
			}
			return Store::job( $id )['state'];
		} );
	}
	private static function preview( $job ) {
		$id = (int) $job['id'];
		$offset = (int) $job['byte_offset'];
		$size = (int) $job['size_bytes'];
		$settings = json_decode( $job['settings'], true );
		$start = intdiv( $offset, Store::CHUNK );
		$parts = Store::records( 'SELECT content FROM %i WHERE job_id=%d AND part_no>=%d ORDER BY part_no LIMIT 5', array( Store::table( 'parts' ), $id, $start ) );
		$data = substr( implode( '', array_column( $parts, 'content' ) ), $offset % Store::CHUNK, self::WINDOW );
		if ( $offset < $size && '' === $data ) {
			throw new Held( esc_html__( 'The staged file is incomplete. Cancel this preview and upload the original again.', 'kepl3r-supplier-csv-updates' ) );
		}
		$f = self::memory_stream( $data );
		try {
			Store::atomic( static function () use ( $f, $data, $offset, $size, $job, $settings, $id ) {
				$next = $offset;
				$record = (int) $job['record_no'];
				$headings = json_decode( $job['headings'], true );
				$until = microtime( true ) + 2;
				for ( $i = 0; $i < self::BATCH && ( 0 === $i || microtime( true ) < $until ); ++$i ) {
					$cells = fgetcsv( $f, 0, $settings['sep'], '"', '' );
					if ( false === $cells ) {
						break;
					}
					$end = ftell( $f );
					if ( $end === strlen( $data ) && $offset + $end < $size ) {
						if ( $next === $offset ) {
							throw new Held( esc_html__( 'A CSV record exceeds 256 KiB or contains an unclosed quote. Correct the file and preview it again.', 'kepl3r-supplier-csv-updates' ) );
						}
						break;
					}
					$next = $offset + $end;
					++$record;
					if ( array( null ) === $cells ) {
						continue;
					}
					self::plan( $id, $record, $cells, $settings, count( $headings ) );
				}
				Store::change( 'jobs', $id, array( 'byte_offset' => $next, 'record_no' => $record, 'state' => $next >= $size ? 'ready' : 'reading', 'updated' => Store::time() ) );
			} );
		} finally {
			fclose( $f ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Memory stream.
		}
	}
	private static function plan( $id, $line, $cells, $settings, $count ) {
		$map = $settings['fields'];
		$sku = (string) ( $cells[ $map['sku'] ] ?? '' );
		$key = hash( 'sha256', function_exists( 'mb_strtolower' ) ? mb_strtolower( $sku, 'UTF-8' ) : strtolower( $sku ) );
		$row = array( 'job_id' => $id, 'line_no' => $line, 'sku' => '', 'sku_hash' => $key, 'state' => 'held', 'before_json' => '{}', 'intent_json' => '{}', 'after_json' => '{}', 'reason' => '' );
		try {
			if ( '' === $sku || trim( $sku ) !== $sku || strlen( $sku ) > 160 || 1 !== preg_match( '//u', $sku ) || preg_match( '/[\x00-\x1F\x7F]/', $sku ) ) {
				throw new Held( esc_html__( 'Use an exact, non-empty SKU without surrounding spaces.', 'kepl3r-supplier-csv-updates' ) );
			}
			$row['sku'] = $sku;
			$duplicate = Store::first( 'SELECT id FROM %i WHERE job_id=%d AND sku_hash=%s LIMIT 1', array( Store::table( 'rows' ), $id, $key ) );
			if ( $duplicate ) {
				$reason = __( 'Duplicate SKU in this delivery. Every occurrence is held.', 'kepl3r-supplier-csv-updates' );
				Store::write( 'UPDATE %i SET state=%s,reason=%s WHERE job_id=%d AND sku_hash=%s AND state<>%s', array( Store::table( 'rows' ), 'held', $reason, $id, $key, 'held' ) );
				throw new Held( $reason );
			}
			if ( count( $cells ) !== $count ) {
				throw new Held( esc_html__( 'The number of cells differs from the heading row.', 'kepl3r-supplier-csv-updates' ) );
			}
			$values = array();
			foreach ( array( 'price', 'stock' ) as $field ) {
				$v = isset( $map[ $field ] ) ? trim( (string) $cells[ $map[ $field ] ] ) : '';
				if ( '' === $v ) {
					continue;
				}
				if ( 'stock' === $field ) {
					if ( ! preg_match( '/^\d{1,9}$/D', $v ) ) {
						throw new Held( esc_html__( 'Stock must be a non-negative whole quantity.', 'kepl3r-supplier-csv-updates' ) );
					}
					$values['stock'] = (int) $v;
				} else {
					$dp = min( 4, (int) wc_get_price_decimals() );
					if ( ! preg_match( '/^\d{1,12}(?:\.(\d+))?$/D', $v, $m ) || strlen( $m[1] ?? '' ) > $dp ) {
						throw new Held( esc_html__( 'Use a non-negative price in the shop currency with the configured precision and a decimal point.', 'kepl3r-supplier-csv-updates' ) );
					}
					$values['price'] = wc_format_decimal( $v, $dp );
				}
			}
			if ( ! $values ) {
				$row['state'] = 'same';
			} else {
				$product_id = Catalogue::locate( $sku );
				$row['product_id'] = $product_id;
				if ( ! $product_id ) {
					$name = isset( $map['name'] ) ? sanitize_text_field( $cells[ $map['name'] ] ) : '';
					if ( ! $settings['create'] || '' === $name || strlen( $name ) > 240 || ( isset( $values['stock'] ) && 'yes' !== get_option( 'woocommerce_manage_stock' ) ) ) {
						throw new Held( esc_html__( 'New SKU. Enable draft creation, map a valid name and check shop stock tracking to create it.', 'kepl3r-supplier-csv-updates' ) );
					}
					$values['created'] = true;
					$values['name'] = $name;
				} else {
					$p = Catalogue::product( $product_id, $sku );
					Catalogue::check_sale( $p, $values );
					$before = Catalogue::values( $p, $values );
					foreach ( $values as $field => $value ) {
						if ( $before[ $field ] === $value ) {
							unset( $values[ $field ] );
						}
					}
					if ( $values ) {
						$row['before_json'] = wp_json_encode( Catalogue::snapshot( $p, $values ) );
					}
				}
				$row['intent_json'] = wp_json_encode( $values );
				$row['state'] = $values ? 'change' : 'same';
			}
		} catch ( Held $e ) {
			$row['reason'] = $e->getMessage();
		}
		Store::add( 'rows', $row );
	}
	private static function process( $job ) {
		$id = (int) $job['id'];
		$undo = 'undoing' === $job['state'];
		$from = $undo ? 'applied' : 'change';
		$rows = Store::records( 'SELECT * FROM %i WHERE job_id=%d AND state=%s ORDER BY id LIMIT %d', array( Store::table( 'rows' ), $id, $from, self::BATCH ) );
		$until = microtime( true ) + 2;
		$processed = 0;
		foreach ( $rows as $r ) {
			$product_id = (int) $r['product_id'];
			try {
				Store::atomic( static function () use ( $r, $undo, &$product_id ) {
					Observer::owned( static function () use ( $r, $undo, &$product_id ) {
						self::change_product( $r, $undo, $product_id );
					} );
				} );
			} catch ( Held | \WC_Data_Exception $e ) {
				Store::change( 'rows', $r['id'], array( 'state' => $undo ? 'undo_held' : 'protected', 'reason' => substr( sanitize_text_field( $e->getMessage() ), 0, 225 ) ) );
			} finally {
				Catalogue::clear( $product_id );
			}
			++$processed;
			if ( microtime( true ) >= $until ) {
				break;
			}
		}
		$done = $processed === count( $rows ) && count( $rows ) < self::BATCH;
		Store::change( 'jobs', $id, array( 'state' => $done ? ( $undo ? 'undone' : 'complete' ) : $job['state'], 'updated' => Store::time() ) );
	}
	private static function change_product( $r, $undo, &$product_id ) {
		$intent = json_decode( $r['intent_json'], true );
		$before = json_decode( $r['before_json'], true );
		$sku = $r['sku'];
		$created = ! empty( $intent['created'] );
		if ( $created && ! $undo ) {
			if ( Catalogue::locate( $sku ) || ! current_user_can( 'publish_products' ) ) {
				throw new Held( esc_html__( 'The new SKU was claimed or your creation permission changed.', 'kepl3r-supplier-csv-updates' ) );
			}
			$p = new \WC_Product_Simple();
			$p->set_name( $intent['name'] );
			$p->set_sku( $sku );
			$p->set_status( 'draft' );
			$p->set_manage_stock( isset( $intent['stock'] ) );
		} else {
			Catalogue::lock( $product_id );
			$p = Catalogue::product( $product_id, $sku );
			$proof = $undo ? json_decode( $r['after_json'], true ) : $before;
			if ( Catalogue::snapshot( $p, $intent ) !== $proof || Catalogue::locate( $sku ) !== $product_id ) {
				throw new Held( esc_html__( 'The product or a mapped field changed after review. Its current values were kept.', 'kepl3r-supplier-csv-updates' ) );
			}
		}
		if ( $undo && $created ) {
			Catalogue::archive_draft( $p );
		} else {
			$values = $undo ? $before['values'] : $intent;
			Catalogue::assign( $p, $values );
			$product_id = (int) $p->save();
			if ( ! $product_id ) {
				throw new Held( esc_html__( 'WooCommerce could not save this product.', 'kepl3r-supplier-csv-updates' ) );
			}
			Catalogue::clear( $product_id );
			$p = Catalogue::product( $product_id, $sku );
			Catalogue::verify( $p, $values );
		}
		Observer::mark( $product_id );
		Observer::bump( $product_id, array_keys( $intent ) );
		$patch = array( 'product_id' => $product_id, 'state' => $undo ? 'restored' : 'applied' );
		if ( ! $undo ) {
			$patch['after_json'] = wp_json_encode( Catalogue::snapshot( $p, $intent ) );
		}
		Store::change( 'rows', $r['id'], $patch );
	}
}
