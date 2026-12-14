<?php
/**
 * Private, per-shop storage for a single-file import and its journal.
 *
 * @package Kepl3rSupplierCSV
 */
namespace Kepl3rSupplierCSV;
defined( 'ABSPATH' ) || exit;

final class Store {
	const CHUNK = 65536;
	const MAX_FILE = 16777216;
	const DAYS = 30;

	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'slfree_' . $name;
	}
	public static function time() {
		return gmdate( 'Y-m-d H:i:s' );
	}
	public static function activate( $network ) {
		if ( $network && is_multisite() ) {
			wp_die( esc_html__( 'Activate Kepl3r Supplier CSV Updates in each shop where you will use it.', 'kepl3r-supplier-csv-updates' ) );
		}
		if ( ! class_exists( 'WooCommerce' ) ) {
			wp_die( esc_html__( 'Activate WooCommerce before activating Kepl3r Supplier CSV Updates.', 'kepl3r-supplier-csv-updates' ) );
		}
		if ( 1 !== (int) get_option( 'slfree_schema' ) ) {
			self::install();
		}
		if ( ! get_option( 'slfree_epoch' ) ) {
			update_option( 'slfree_epoch', wp_generate_uuid4(), false );
		}
		self::ensure_cleanup_scheduled();
	}
	public static function ensure_cleanup_scheduled() {
		if ( ! wp_next_scheduled( 'slfree_cleanup' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'slfree_cleanup' );
		}
	}
	public static function deactivate() {
		wp_clear_scheduled_hook( 'slfree_cleanup' );
		update_option( 'slfree_epoch', wp_generate_uuid4(), false );
	}
	private static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$schema = array(
			'jobs' => "id bigint unsigned NOT NULL AUTO_INCREMENT,
				owner bigint unsigned NOT NULL,
				label varchar(160) NOT NULL,
				state varchar(18) NOT NULL,
				size_bytes bigint unsigned NOT NULL,
				byte_offset bigint unsigned NOT NULL DEFAULT 0,
				record_no bigint unsigned NOT NULL DEFAULT 1,
				headings text NOT NULL,
				settings text NOT NULL,
				epoch varchar(64) NOT NULL,
				shop_hash char(64) NOT NULL,
				currency varchar(16) NOT NULL,
				note text NOT NULL,
				created datetime NOT NULL,
				updated datetime NOT NULL,
				applied_at datetime DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY expiry (state,updated)",
			'parts' => "job_id bigint unsigned NOT NULL,
				part_no int unsigned NOT NULL,
				content mediumblob NOT NULL,
				PRIMARY KEY  (job_id,part_no)",
			'rows' => "id bigint unsigned NOT NULL AUTO_INCREMENT,
				job_id bigint unsigned NOT NULL,
				line_no bigint unsigned NOT NULL,
				sku varchar(191) NOT NULL,
				sku_hash char(64) NOT NULL,
				product_id bigint unsigned NOT NULL DEFAULT 0,
				state varchar(20) NOT NULL,
				before_json text NOT NULL,
				intent_json text NOT NULL,
				after_json text NOT NULL,
				reason varchar(240) NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY record (job_id,line_no),
				KEY scan (job_id,state,id),
				KEY skus (job_id,sku_hash),
				KEY watched (product_id,id)",
			'watch' => "product_id bigint unsigned NOT NULL,
				identity_rev bigint unsigned NOT NULL DEFAULT 0,
				price_rev bigint unsigned NOT NULL DEFAULT 0,
				stock_rev bigint unsigned NOT NULL DEFAULT 0,
				edit_rev bigint unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (product_id)",
		);
		foreach ( $schema as $name => $body ) {
			dbDelta( 'CREATE TABLE ' . self::table( $name ) . " (\n" . $body . "\n) ENGINE=InnoDB " . $charset . ';' );
		}
		self::transactions_available( false );
		update_option( 'slfree_schema', 1, false );
	}
	public static function transactions_available( $catalogue = true ) {
		global $wpdb;
		$tables = array( self::table( 'jobs' ), self::table( 'rows' ), self::table( 'parts' ), self::table( 'watch' ) );
		if ( $catalogue ) {
			$tables = array_merge( $tables, array( $wpdb->posts, $wpdb->postmeta, $wpdb->term_relationships, $wpdb->terms, $wpdb->term_taxonomy, $wpdb->prefix . 'wc_product_meta_lookup' ) );
		}
		$engines = self::records( 'SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (' . implode( ',', array_fill( 0, count( $tables ), '%s' ) ) . ')', $tables );
		$engines = array_column( $engines, 'ENGINE', 'TABLE_NAME' );
		foreach ( $tables as $table ) {
			if ( strcasecmp( $engines[ $table ] ?? '', 'InnoDB' ) ) {
				throw new \RuntimeException( esc_html__( 'This shop needs InnoDB catalogue and ledger tables for protected imports. Ask your host to check the database engines.', 'kepl3r-supplier-csv-updates' ) );
			}
		}
	}
	private static function statement( $sql, $args ) {
		global $wpdb;
		// Callers use literal SQL templates, %i for table identifiers and bound values.
		return $args ? $wpdb->prepare( $sql, $args ) : $sql; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Templates are validated at their call sites.
	}
	public static function write( $sql, $args = array() ) {
		global $wpdb;
		$result = $wpdb->query( self::statement( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- All variable values are bound in statement().
		if ( false === $result ) {
			throw new \RuntimeException( esc_html__( 'The database could not finish this step. Check the database connection and free disk space, then resume.', 'kepl3r-supplier-csv-updates' ) );
		}
		return $result;
	}
	public static function records( $sql, $args = array() ) {
		global $wpdb;
		$rows = $wpdb->get_results( self::statement( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- All variable values are bound in statement().
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( esc_html__( 'The database could not read the import history.', 'kepl3r-supplier-csv-updates' ) );
		}
		return $rows;
	}
	public static function first( $sql, $args = array() ) {
		$rows = self::records( $sql, $args );
		return $rows[0] ?? null;
	}
	public static function add( $name, $record ) {
		global $wpdb;
		if ( false === $wpdb->insert( self::table( $name ), $record ) ) {
			throw new \RuntimeException( esc_html__( 'The import could not save its journal. Check available database space.', 'kepl3r-supplier-csv-updates' ) );
		}
		return (int) $wpdb->insert_id;
	}
	public static function change( $name, $id, $record ) {
		global $wpdb;
		if ( false === $wpdb->update( self::table( $name ), $record, array( 'id' => $id ) ) ) {
			throw new \RuntimeException( esc_html__( 'The import could not update its journal. Resume when the database is available.', 'kepl3r-supplier-csv-updates' ) );
		}
	}
	public static function job( $id ) {
		$row = self::first( 'SELECT * FROM %i WHERE id=%d', array( self::table( 'jobs' ), $id ) );
		if ( ! $row ) {
			throw new \RuntimeException( esc_html__( 'This import is no longer in the history.', 'kepl3r-supplier-csv-updates' ) );
		}
		return $row;
	}
	public static function serial( $id, $callback ) {
		global $wpdb;
		$key = 'slfree_' . substr( hash( 'sha256', DB_NAME . '/' . $wpdb->prefix . '/' . $id ), 0, 50 );
		$r = self::first( 'SELECT GET_LOCK(%s,0) AS locked', array( $key ) );
		if ( '1' !== (string) $r['locked'] ) {
			throw new \RuntimeException( esc_html__( 'Another request is already processing this shop. Continue again in a moment.', 'kepl3r-supplier-csv-updates' ) );
		}
		try {
			return $callback();
		} finally {
			self::first( 'SELECT RELEASE_LOCK(%s)', array( $key ) );
		}
	}
	public static function atomic( $callback ) {
		self::write( 'START TRANSACTION' );
		try {
			$result = $callback();
			self::write( 'COMMIT' );
			return $result;
		} catch ( \Throwable $e ) {
			self::write( 'ROLLBACK' );
			throw $e;
		}
	}
	public static function shop_hash() {
		return hash( 'sha256', home_url( '/' ) );
	}
	public static function cleanup() {
		$jobs = self::table( 'jobs' );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::DAYS * DAY_IN_SECONDS );
		$stale = self::records( 'SELECT id FROM %i WHERE updated < %s OR state=%s ORDER BY id LIMIT 4', array( $jobs, $cutoff, 'expiring' ) );
		foreach ( $stale as $row ) {
			try {
				self::serial( 'worker', static function () use ( $row, $cutoff ) {
					$id = (int) $row['id'];
					$job = self::job( $id );
					if ( $job['updated'] >= $cutoff && 'expiring' !== $job['state'] ) {
						return;
					}
					self::change( 'jobs', $id, array( 'state' => 'expiring' ) );
					if ( 24 === self::write( 'DELETE FROM %i WHERE job_id=%d LIMIT 24', array( self::table( 'parts' ), $id ) ) ) {
						return;
					}
					if ( 500 === self::write( 'DELETE FROM %i WHERE job_id=%d LIMIT 500', array( self::table( 'rows' ), $id ) ) ) {
						return;
					}
					self::write( 'DELETE FROM %i WHERE id=%d', array( self::table( 'jobs' ), $id ) );
				} );
			} catch ( \RuntimeException $e ) {
				return;
			}
		}
		// Remove observation markers only after every journal for that product has expired.
		$cursor = (int) get_option( 'slfree_cleanup_watch_cursor', 0 );
		$markers = self::records( 'SELECT product_id FROM %i WHERE product_id>%d ORDER BY product_id LIMIT 100', array( self::table( 'watch' ), $cursor ) );
		foreach ( $markers as $item ) {
			$cursor = (int) $item['product_id'];
			self::write( 'DELETE FROM %i WHERE product_id=%d AND NOT EXISTS (SELECT 1 FROM %i WHERE product_id=%d)', array( self::table( 'watch' ), $cursor, self::table( 'rows' ), $cursor ) );
		}
		update_option( 'slfree_cleanup_watch_cursor', count( $markers ) < 100 ? 0 : $cursor, false );
	}
}
