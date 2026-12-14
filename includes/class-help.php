<?php
/**
 * Local, searchable task help and opt-in support information.
 *
 * @package Kepl3rSupplierCSV
 */
namespace Kepl3rSupplierCSV;
defined( 'ABSPATH' ) || exit;

final class Help {
    public static function show() {
        $file = dirname( KEPL3R_CSV_FILE ) . '/docs/tutorials.json';
        $topics = json_decode( file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Bundled static data, no remote call.
        $links = require dirname( KEPL3R_CSV_FILE ) . '/distribution.php';
        $q = sanitize_text_field( wp_unslash( $_GET['topic_search'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only help search.
        echo '<h1>' . esc_html__( 'Help and practice', 'kepl3r-supplier-csv-updates' ) . '</h1><section class="slf-panel"><h2>' . esc_html__( 'Practice files', 'kepl3r-supplier-csv-updates' ) . '</h2><p>' . esc_html__( 'Use the two files in order on a staging shop. The first creates a draft. The second changes its price and stock for a rollback exercise.', 'kepl3r-supplier-csv-updates' ) . '</p><div class="slf-actions">';
        foreach ( array( '01-create-draft.csv', '02-update-stock-price.csv' ) as $name ) {
            echo '<a download class="slf-button" href="' . esc_url( plugins_url( 'examples/' . $name, KEPL3R_CSV_FILE ) ) . '">' . esc_html( $name ) . '</a>';
        }
        echo '<a class="slf-button" href="' . esc_url( plugins_url( 'docs/manual.html', KEPL3R_CSV_FILE ) ) . '">' . esc_html__( 'Printable customer manual', 'kepl3r-supplier-csv-updates' ) . '</a></div></section><section class="slf-panel"><h2>' . esc_html__( 'Tutorials', 'kepl3r-supplier-csv-updates' ) . '</h2>';
        echo '<form class="slf-actions" method="get"><input type="hidden" name="page" value="' . esc_attr( Screen::PAGE ) . '"><input type="hidden" name="tab" value="help"><label>' . esc_html__( 'Search help', 'kepl3r-supplier-csv-updates' ) . '<input name="topic_search" type="search" value="' . esc_attr( $q ) . '"></label><button class="slf-button">' . esc_html__( 'Search', 'kepl3r-supplier-csv-updates' ) . '</button></form>';
        $found = 0;
        foreach ( $topics as $topic ) {
            if ( '' !== $q && false === stripos( $topic['title'] . ' ' . implode( ' ', $topic['steps'] ), $q ) ) continue;
            ++$found;
            echo '<details><summary>' . esc_html( $topic['title'] ) . '</summary><p>' . esc_html( $topic['intro'] ) . '</p><ol>';
            foreach ( $topic['steps'] as $step ) echo '<li>' . esc_html( $step ) . '</li>';
            echo '</ol><p><strong>' . esc_html__( 'Expected result', 'kepl3r-supplier-csv-updates' ) . '</strong> ' . esc_html( $topic['check'] ) . '</p></details>';
        }
        if ( ! $found ) echo '<p>' . esc_html__( 'No matching tutorial. Try a shorter search.', 'kepl3r-supplier-csv-updates' ) . '</p>';
        echo '</section><section class="slf-panel"><h2>' . esc_html__( 'Support details', 'kepl3r-supplier-csv-updates' ) . '</h2><p>' . esc_html__( 'Copy the following into a private ticket or a sanitised forum post.', 'kepl3r-supplier-csv-updates' ) . '</p><pre>' . esc_html( 'Kepl3r Supplier CSV Updates ' . KEPL3R_CSV_VERSION . "\nWordPress " . get_bloginfo( 'version' ) . "\nWooCommerce " . WC_VERSION . "\nPHP " . PHP_VERSION . "\nPHP memory limit " . ini_get( 'memory_limit' ) ) . '</pre><div class="slf-actions">';
        if ( ! empty( $links['forum'] ) ) echo '<a href="' . esc_url( $links['forum'] ) . '">' . esc_html__( 'Open free support forum', 'kepl3r-supplier-csv-updates' ) . '</a>';
        if ( ! empty( $links['checkout'] ) ) echo '<a href="' . esc_url( $links['checkout'] ) . '">' . esc_html__( 'View annual Pro upgrade', 'kepl3r-supplier-csv-updates' ) . '</a>';
        echo '</div></section>';
    }
}
