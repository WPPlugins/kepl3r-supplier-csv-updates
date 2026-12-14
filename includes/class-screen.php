<?php
/**
 * The shop operator's manual import workspace.
 *
 * @package Kepl3rSupplierCSV
 */
namespace Kepl3rSupplierCSV;
defined( 'ABSPATH' ) || exit;

final class Screen {
	const PAGE = 'supplier-ledger-manual';
	private static $hook = '';
	public static function register() {
		add_action( 'admin_menu', static function () {
			$title = __( 'Kepl3r Supplier CSV Updates', 'kepl3r-supplier-csv-updates' );
			self::$hook = add_submenu_page( 'woocommerce', __( 'Kepl3r Supplier CSV Updates for WooCommerce', 'kepl3r-supplier-csv-updates' ), $title, 'manage_woocommerce', self::PAGE, array( __CLASS__, 'page' ) );
		} );
		add_action( 'admin_enqueue_scripts', static function ( $screen ) {
			if ( $screen === self::$hook ) {
				wp_enqueue_style( 'supplier-ledger-free', plugins_url( 'assets/workspace.css', KEPL3R_CSV_FILE ), array(), KEPL3R_CSV_VERSION );
				wp_enqueue_script( 'supplier-ledger-free', plugins_url( 'assets/workspace.js', KEPL3R_CSV_FILE ), array(), KEPL3R_CSV_VERSION, true );
			}
		} );
		add_action( 'admin_post_slfree_manage', array( __CLASS__, 'handle' ) );
		add_action( 'wp_ajax_slfree_continue', array( __CLASS__, 'advance' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( KEPL3R_CSV_FILE ), static function ( $links ) {
			array_unshift( $links, self::link( __( 'Open importer', 'kepl3r-supplier-csv-updates' ) ) );
			return $links;
		} );
	}
	public static function url( $args = array() ) {
		return add_query_arg( array( 'page' => self::PAGE ) + $args, admin_url( 'admin.php' ) );
	}
	private static function link( $title, $args = array(), $css = '' ) {
		return '<a class="' . esc_attr( $css ) . '" href="' . esc_url( self::url( $args ) ) . '">' . esc_html( $title ) . '</a>';
	}
	private static function allow() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'edit_products' ) ) {
			wp_die( esc_html__( 'Shop catalogue permission is required.', 'kepl3r-supplier-csv-updates' ), '', array( 'response' => 403 ) );
		}
	}
	private static function form( $op, $id = 0, $file = false ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . ( $file ? ' enctype="multipart/form-data"' : '' ) . '>';
		echo '<input type="hidden" name="action" value="slfree_manage"><input type="hidden" name="op" value="' . esc_attr( $op ) . '"><input type="hidden" name="job" value="' . esc_attr( $id ) . '">';
		wp_nonce_field( 'slfree_' . $op . '_' . $id, 'slfree_token', false );
	}
	private static function button( $title, $primary = true ) {
		echo '<button type="submit" class="' . ( $primary ? 'slf-primary' : 'slf-button' ) . '">' . esc_html( $title ) . '</button></form>';
	}
	public static function handle() {
		self::allow();
		$op = sanitize_key( wp_unslash( $_POST['op'] ?? '' ) );
		$id = absint( $_POST['job'] ?? 0 );
		check_admin_referer( 'slfree_' . $op . '_' . $id, 'slfree_token' );
		require_once __DIR__ . '/class-import.php';
		$args = array();
		try {
			if ( 'upload' === $op ) {
				if ( ! isset( $_FILES['csv']['error'], $_FILES['csv']['tmp_name'], $_FILES['csv']['name'] ) || UPLOAD_ERR_OK !== $_FILES['csv']['error'] || ! is_uploaded_file( $_FILES['csv']['tmp_name'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- is_uploaded_file validates the unmodified temporary path minted by PHP.
					throw new Held( esc_html__( 'Choose a CSV file and check your host’s upload limit.', 'kepl3r-supplier-csv-updates' ) );
				}
				$name = sanitize_file_name( wp_unslash( $_FILES['csv']['name'] ) );
				if ( 'csv' !== strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) ) {
					throw new Held( esc_html__( 'Choose a file with the .csv extension.', 'kepl3r-supplier-csv-updates' ) );
				}
				$id = Import::upload( $_FILES['csv']['tmp_name'], $name ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Verified PHP upload handle, never used as a public path.
			} else {
				$map = array();
				foreach ( array( 'sku', 'name', 'stock', 'price' ) as $field ) {
					$map[ $field ] = isset( $_POST['mapping'][ $field ] ) ? sanitize_text_field( wp_unslash( $_POST['mapping'][ $field ] ) ) : '';
				}
				$map['create'] = ! empty( $_POST['create'] );
				$state = Import::command( $id, $op, $map );
				if ( in_array( $op, array( 'map', 'apply', 'undo' ), true ) && in_array( $state, array( 'reading', 'applying', 'undoing' ), true ) ) {
					$args['advance'] = wp_generate_password( 32, false, false );
					set_transient( 'slfree_run_' . get_current_user_id() . '_' . $id, $args['advance'], 120 );
				}
			}
		} catch ( \Throwable $error ) {
			set_transient( 'slfree_notice_' . get_current_user_id(), sanitize_text_field( $error->getMessage() ), 120 );
		}
		if ( $id ) {
			$args['job'] = $id;
		}
		wp_safe_redirect( self::url( $args ) );
		exit;
	}
	public static function advance() {
		self::allow();
		$id = absint( $_POST['job'] ?? 0 );
		check_ajax_referer( 'slfree_continue_' . $id, 'token' );
		require_once __DIR__ . '/class-import.php';
		try {
			$state = Import::command( $id, 'continue' );
			$j = Store::job( $id );
			$counts = self::counts( $id );
			wp_send_json_success( array( 'state' => $state, 'progress' => self::progress( $j, $counts ) ) );
		} catch ( \Throwable $error ) {
			wp_send_json_error( array( 'message' => sanitize_text_field( $error->getMessage() ) ), 409 );
		}
	}
	private static function progress( $j, $counts ) {
		if ( 'reading' === $j['state'] ) {
			/* translators: %d is the number of CSV records read. */
			return sprintf( __( '%d records read', 'kepl3r-supplier-csv-updates' ), max( 0, (int) $j['record_no'] - 1 ) );
		}
		/* translators: 1: changed products, 2: restored products, 3: protected rows. */
		return sprintf( __( '%1$d applied, %2$d restored, %3$d protected', 'kepl3r-supplier-csv-updates' ), $counts['applied'] ?? 0, $counts['restored'] ?? 0, ( $counts['protected'] ?? 0 ) + ( $counts['undo_held'] ?? 0 ) );
	}
	private static function counts( $id ) {
		$counts = Store::records( 'SELECT state,COUNT(*) AS n FROM %i WHERE job_id=%d GROUP BY state', array( Store::table( 'rows' ), $id ) );
		return array_map( 'intval', array_column( $counts, 'n', 'state' ) );
	}
	private static function status( $state ) {
		$names = array(
			'mapping' => __( 'Map columns', 'kepl3r-supplier-csv-updates' ), 'reading' => __( 'Preparing preview', 'kepl3r-supplier-csv-updates' ),
			'ready' => __( 'Ready for review', 'kepl3r-supplier-csv-updates' ), 'applying' => __( 'Applying', 'kepl3r-supplier-csv-updates' ),
			'complete' => __( 'Import finished', 'kepl3r-supplier-csv-updates' ), 'undoing' => __( 'Rolling back', 'kepl3r-supplier-csv-updates' ),
			'undone' => __( 'Rollback finished', 'kepl3r-supplier-csv-updates' ), 'cancelled' => __( 'Cancelled', 'kepl3r-supplier-csv-updates' ),
			'expiring' => __( 'Removing expired history', 'kepl3r-supplier-csv-updates' ), 'change' => __( 'Proposed change', 'kepl3r-supplier-csv-updates' ),
			'same' => __( 'Unchanged', 'kepl3r-supplier-csv-updates' ), 'held' => __( 'Held for review', 'kepl3r-supplier-csv-updates' ),
			'protected' => __( 'Protected on apply', 'kepl3r-supplier-csv-updates' ), 'applied' => __( 'Applied', 'kepl3r-supplier-csv-updates' ),
			'restored' => __( 'Restored', 'kepl3r-supplier-csv-updates' ), 'undo_held' => __( 'Protected on rollback', 'kepl3r-supplier-csv-updates' ),
		);
		return $names[ $state ] ?? $state;
	}
	public static function page() {
		self::allow();
		// These query parameters select read-only screens. Every mutation uses a separate POST and a job-specific nonce.
		$id = absint( $_GET['job'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$view = sanitize_key( wp_unslash( $_GET['tab'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		echo '<div class="wrap slfree"><header class="slf-header"><div><i class="slf-symbol" aria-hidden="true"></i><strong>' . esc_html__( 'Kepl3r Supplier CSV Updates', 'kepl3r-supplier-csv-updates' ) . '</strong></div><span>' . esc_html__( 'Manual imports', 'kepl3r-supplier-csv-updates' ) . '</span></header><nav class="slf-nav" aria-label="' . esc_attr__( 'Kepl3r Supplier CSV Updates', 'kepl3r-supplier-csv-updates' ) . '">';
		echo wp_kses_post( self::link( __( 'Imports', 'kepl3r-supplier-csv-updates' ), array(), 'help' !== $view ? 'slf-current' : '' ) . self::link( __( 'Help', 'kepl3r-supplier-csv-updates' ), array( 'tab' => 'help' ), 'help' === $view ? 'slf-current' : '' ) );
		if ( defined( 'SLI_VERSION' ) ) {
			echo '<a href="' . esc_url( admin_url( 'admin.php?page=supplier-ledger' ) ) . '">' . esc_html__( 'Open Pro workspace', 'kepl3r-supplier-csv-updates' ) . '</a>';
		}
		echo '</nav><main class="slf-body">';
		$msg = get_transient( 'slfree_notice_' . get_current_user_id() );
		if ( $msg ) {
			delete_transient( 'slfree_notice_' . get_current_user_id() );
			echo '<p role="alert" class="slf-alert">' . esc_html( $msg ) . '</p>';
		}
		try {
			if ( 'help' === $view ) {
				self::help();
			} elseif ( $id ) {
				self::job( Store::job( $id ) );
			} else {
				self::home();
			}
		} catch ( \Throwable $e ) {
			echo '<p role="alert" class="slf-alert">' . esc_html( $e->getMessage() ) . '</p>';
		}
		echo '</main></div>';
	}
	private static function home() {
		echo '<h1>' . esc_html__( 'Supplier imports', 'kepl3r-supplier-csv-updates' ) . '</h1><section class="slf-panel"><h2>' . esc_html__( 'Preview a supplier file', 'kepl3r-supplier-csv-updates' ) . '</h2><p>' . esc_html__( 'Match products by SKU. Review every proposed price or stock change before updating your shop.', 'kepl3r-supplier-csv-updates' ) . '</p>';
		self::form( 'upload', 0, true );
		echo '<label class="slf-file">' . esc_html__( 'Supplier CSV', 'kepl3r-supplier-csv-updates' ) . '<input type="file" name="csv" accept=".csv,text/csv" required></label><p class="description">';
		/* translators: %s is the effective file upload size limit. */
		echo esc_html( sprintf( __( 'UTF-8 CSV. Maximum upload on this shop is %s.', 'kepl3r-supplier-csv-updates' ), size_format( min( Store::MAX_FILE, wp_max_upload_size() ) ) ) ) . '</p>';
		self::button( __( 'Choose columns', 'kepl3r-supplier-csv-updates' ) );
		echo '</section><section class="slf-panel"><h2>' . esc_html__( 'Import history', 'kepl3r-supplier-csv-updates' ) . '</h2>';
		$page = self::page_number();
		$rows = Store::records( 'SELECT id,label,state,created FROM %i ORDER BY id DESC LIMIT 11 OFFSET %d', array( Store::table( 'jobs' ), ( $page - 1 ) * 10 ) );
		if ( $rows ) {
			echo '<ul class="slf-history">';
			foreach ( array_slice( $rows, 0, 10 ) as $row ) {
				echo '<li><div>' . wp_kses_post( self::link( '#' . $row['id'] . ' ' . $row['label'], array( 'job' => $row['id'] ) ) ) . '<small>' . esc_html( get_date_from_gmt( $row['created'], 'j M Y, H:i' ) ) . '</small></div><span class="slf-badge">' . esc_html( self::status( $row['state'] ) ) . '</span></li>';
			}
			echo '</ul>';
		} else {
			echo '<p>' . esc_html__( 'No imports on this page.', 'kepl3r-supplier-csv-updates' ) . ' ' . wp_kses_post( self::link( __( 'Try the practice files', 'kepl3r-supplier-csv-updates' ), array( 'tab' => 'help' ) ) ) . '</p>';
		}
		self::pager( $page, count( $rows ) > 10, array() );
		echo '</section>';
	}
	private static function page_number() {
		return max( 1, min( 100000, absint( $_GET['pg'] ?? 1 ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only paging.
	}
	private static function pager( $page, $more, $args ) {
		if ( 1 === $page && ! $more ) {
			return;
		}
		echo '<nav class="slf-actions" aria-label="' . esc_attr__( 'Results pages', 'kepl3r-supplier-csv-updates' ) . '">';
		if ( $page > 1 ) {
			echo wp_kses_post( self::link( __( 'Previous page', 'kepl3r-supplier-csv-updates' ), $args + array( 'pg' => $page - 1 ), 'slf-button' ) );
		}
		if ( $more ) {
			echo wp_kses_post( self::link( __( 'Next page', 'kepl3r-supplier-csv-updates' ), $args + array( 'pg' => $page + 1 ), 'slf-button' ) );
		}
		echo '</nav>';
	}
	private static function job( $job ) {
		$id = (int) $job['id'];
		echo wp_kses_post( self::link( __( 'All imports', 'kepl3r-supplier-csv-updates' ) ) ) . '<h1>' . esc_html( $job['label'] ) . '</h1><p><span class="slf-badge">' . esc_html( self::status( $job['state'] ) ) . '</span> <span class="slf-meta">#' . esc_html( $id ) . '</span></p>';
		if ( 'mapping' === $job['state'] ) {
			self::mapping( $job );
			return;
		}
		$counts = self::counts( $id );
		echo '<section class="slf-panel"><h2>' . esc_html__( 'Review and run', 'kepl3r-supplier-csv-updates' ) . '</h2><ul class="slf-counts">';
		foreach ( $counts as $s => $n ) {
			echo '<li><strong>' . esc_html( number_format_i18n( $n ) ) . '</strong> ' . esc_html( self::status( $s ) ) . '</li>';
		}
		echo '</ul>';
		if ( 'ready' === $job['state'] ) {
			echo '<p>' . esc_html__( 'Only proposed changes will be applied. Held and unchanged rows are skipped. A change to a mapped field since preview protects that row.', 'kepl3r-supplier-csv-updates' ) . '</p><div class="slf-actions">';
			if ( ! empty( $counts['change'] ) ) {
				self::form( 'apply', $id );
				self::button( __( 'Approve and apply changes', 'kepl3r-supplier-csv-updates' ) );
			}
			self::form( 'cancel', $id );
			self::button( __( 'Cancel preview', 'kepl3r-supplier-csv-updates' ), false );
			echo '</div>';
		} elseif ( 'complete' === $job['state'] && ! empty( $counts['applied'] ) ) {
			echo '<p>' . esc_html__( 'Rollback checks each applied row again. Later edits protect existing values. Eligible new drafts move to WooCommerce Trash.', 'kepl3r-supplier-csv-updates' ) . '</p>';
			self::form( 'undo', $id );
			self::button( __( 'Roll back this import', 'kepl3r-supplier-csv-updates' ) );
		} elseif ( in_array( $job['state'], array( 'reading', 'applying', 'undoing' ), true ) ) {
			$key = 'slfree_run_' . get_current_user_id() . '_' . $id;
			$token = (string) get_transient( $key );
			$advance = sanitize_key( wp_unslash( $_GET['advance'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- One-use redirect token refers to an authenticated POST.
			$auto = '' !== $token && hash_equals( strtolower( $token ), $advance );
			if ( $auto ) {
				delete_transient( $key );
			}
			echo '<div class="slf-run" data-job="' . esc_attr( $id ) . '" data-token="' . esc_attr( wp_create_nonce( 'slfree_continue_' . $id ) ) . '" data-ajax="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '" data-back="' . esc_url( self::url( array( 'job' => $id ) ) ) . '" data-auto="' . esc_attr( $auto ? '1' : '0' ) . '" data-failure="' . esc_attr__( 'Processing paused. Reopen this import and continue when your shop is available.', 'kepl3r-supplier-csv-updates' ) . '"><p aria-live="polite">' . esc_html( self::progress( $job, $counts ) ) . '</p><button type="button" class="slf-primary" data-start hidden>' . esc_html__( 'Continue processing', 'kepl3r-supplier-csv-updates' ) . '</button><button type="button" class="slf-button" data-stop hidden>' . esc_html__( 'Pause after this batch', 'kepl3r-supplier-csv-updates' ) . '</button><noscript>';
			self::form( 'continue', $id );
			self::button( __( 'Process next batch', 'kepl3r-supplier-csv-updates' ) );
			echo '</noscript></div>';
		}
		echo '</section>';
		self::journal( $id );
	}
	private static function mapping( $job ) {
		$headings = json_decode( $job['headings'], true );
		$labels = array( 'sku' => __( 'Product SKU', 'kepl3r-supplier-csv-updates' ), 'price' => __( 'Regular price', 'kepl3r-supplier-csv-updates' ), 'stock' => __( 'Stock quantity', 'kepl3r-supplier-csv-updates' ), 'name' => __( 'Name for new drafts', 'kepl3r-supplier-csv-updates' ) );
		$aliases = array( 'sku' => array( 'sku', 'product sku', 'supplier sku' ), 'price' => array( 'price', 'regular price', 'regular_price' ), 'stock' => array( 'stock', 'quantity', 'stock quantity' ), 'name' => array( 'name', 'product name', 'title' ) );
		echo '<section class="slf-panel"><h2>' . esc_html__( 'Map your columns', 'kepl3r-supplier-csv-updates' ) . '</h2><p>' . esc_html__( 'Choose the SKU column and the values to update. Empty prices or quantities preserve the current value. A zero is an actual change.', 'kepl3r-supplier-csv-updates' ) . '</p>';
		self::form( 'map', $job['id'] );
		echo '<div class="slf-fields">';
		foreach ( $labels as $key => $label ) {
			echo '<label>' . esc_html( $label ) . '<select name="mapping[' . esc_attr( $key ) . ']"' . ( 'sku' === $key ? ' required' : '' ) . '><option value="">' . esc_html__( 'Choose a column', 'kepl3r-supplier-csv-updates' ) . '</option>';
			$found = false;
			foreach ( $headings as $index => $heading ) {
				$use = ! $found && in_array( strtolower( $heading ), $aliases[ $key ], true );
				$found = $found || $use;
				echo '<option value="' . esc_attr( $index ) . '" ' . selected( $use, true, false ) . '>' . esc_html( $heading ) . '</option>';
			}
			echo '</select></label>';
		}
		echo '</div><p><label><input type="checkbox" name="create" value="1"> ' . esc_html__( 'Create unknown SKUs as draft simple products', 'kepl3r-supplier-csv-updates' ) . '</label></p>';
		self::button( __( 'Build preview', 'kepl3r-supplier-csv-updates' ) );
		echo '</section>';
	}
	private static function journal( $id ) {
		$page = self::page_number();
		$sku = sanitize_text_field( wp_unslash( $_GET['sku'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only search.
		$filter = sanitize_key( wp_unslash( $_GET['filter'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
		$filter = in_array( $filter, array( 'change', 'held', 'same', 'applied', 'restored', 'protected', 'undo_held' ), true ) ? $filter : '';
		$sql = 'SELECT line_no,sku,state,before_json,intent_json,reason FROM %i WHERE job_id=%d';
		$args = array( Store::table( 'rows' ), $id );
		if ( '' !== $sku ) {
			$sql .= ' AND sku_hash=%s';
			$args[] = hash( 'sha256', function_exists( 'mb_strtolower' ) ? mb_strtolower( $sku, 'UTF-8' ) : strtolower( $sku ) );
		}
		if ( $filter ) {
			$sql .= ' AND state=%s';
			$args[] = $filter;
		}
		$sql .= ' ORDER BY id LIMIT 11 OFFSET %d';
		$args[] = ( $page - 1 ) * 10;
		$rows = Store::records( $sql, $args );
		echo '<section class="slf-panel"><h2>' . esc_html__( 'Product journal', 'kepl3r-supplier-csv-updates' ) . '</h2><form method="get" class="slf-actions"><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '"><input type="hidden" name="job" value="' . esc_attr( $id ) . '"><label>' . esc_html__( 'Exact SKU', 'kepl3r-supplier-csv-updates' ) . '<input type="search" name="sku" value="' . esc_attr( $sku ) . '"></label><label>' . esc_html__( 'Result', 'kepl3r-supplier-csv-updates' ) . '<select name="filter"><option value="">' . esc_html__( 'All results', 'kepl3r-supplier-csv-updates' ) . '</option>';
		foreach ( array( 'change','held','same','applied','protected','restored','undo_held' ) as $s ) {
			echo '<option value="' . esc_attr( $s ) . '" ' . selected( $filter, $s, false ) . '>' . esc_html( self::status( $s ) ) . '</option>';
		}
		echo '</select></label><button class="slf-button">' . esc_html__( 'Filter', 'kepl3r-supplier-csv-updates' ) . '</button></form><ul class="slf-list">';
		foreach ( array_slice( $rows, 0, 10 ) as $r ) {
			$old = json_decode( $r['before_json'], true )['values'] ?? array();
			$intent = json_decode( $r['intent_json'], true );
			echo '<li><div><strong>' . esc_html( $r['sku'] ?: '—' ) . '</strong> <small>' . esc_html__( 'Row', 'kepl3r-supplier-csv-updates' ) . ' ' . esc_html( $r['line_no'] ) . '</small></div><span class="slf-badge">' . esc_html( self::status( $r['state'] ) ) . '</span>';
			$summary = array();
			foreach ( array( 'price' => __( 'Price', 'kepl3r-supplier-csv-updates' ), 'stock' => __( 'Stock', 'kepl3r-supplier-csv-updates' ) ) as $k => $label ) {
				if ( isset( $intent[ $k ] ) ) {
					$summary[] = $label . ' ' . ( '' !== ( $old[ $k ] ?? '' ) ? $old[ $k ] : '—' ) . ' → ' . $intent[ $k ];
				}
			}
			if ( ! empty( $intent['created'] ) ) {
				array_unshift( $summary, __( 'New draft', 'kepl3r-supplier-csv-updates' ) );
			}
			echo '<p>' . esc_html( $r['reason'] ?: implode( ' / ', $summary ) ) . '</p></li>';
		}
		if ( ! $rows ) {
			echo '<li>' . esc_html__( 'No matching rows.', 'kepl3r-supplier-csv-updates' ) . '</li>';
		}
		echo '</ul>';
		self::pager( $page, count( $rows ) > 10, array( 'job' => $id, 'sku' => $sku, 'filter' => $filter ) );
		echo '</section>';
	}
	private static function help() {
		require_once __DIR__ . '/class-help.php';
		Help::show();
	}
}
