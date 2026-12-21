<?php
/**
 * Drops the run tables and removes the plugin options.
 *
 * @package WC_CSV_Sync
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'wccs_process_batch', array(), 'wc-csv-sync' );
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin-owned tables.
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}wccs_items" );
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}wccs_runs" );
// phpcs:enable

delete_option( 'wccs_db_version' );
delete_option( 'wccs_gtin_meta' );
