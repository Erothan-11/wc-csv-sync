<?php
/**
 * Run report as CSV.
 *
 * @package WC_CSV_Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * CSV report writer.
 */
final class WCCS_Report {

	/**
	 * Human labels for item states.
	 *
	 * @return array<string, string>
	 */
	public static function states() {
		return array(
			'change'        => __( 'Will change', 'wc-csv-sync' ),
			'unchanged'     => __( 'Unchanged', 'wc-csv-sync' ),
			'skipped'       => __( 'Skipped', 'wc-csv-sync' ),
			'invalid'       => __( 'Invalid value', 'wc-csv-sync' ),
			'not_found'     => __( 'Not found', 'wc-csv-sync' ),
			'duplicate'     => __( 'Duplicate', 'wc-csv-sync' ),
			'ambiguous'     => __( 'Ambiguous', 'wc-csv-sync' ),
			'excluded'      => __( 'Excluded category', 'wc-csv-sync' ),
			'applied'       => __( 'Applied', 'wc-csv-sync' ),
			'failed'        => __( 'Failed', 'wc-csv-sync' ),
			'reverted'      => __( 'Reverted', 'wc-csv-sync' ),
			'conflict'      => __( 'Not reverted (changed since)', 'wc-csv-sync' ),
			'revert_failed' => __( 'Revert failed', 'wc-csv-sync' ),
		);
	}

	/**
	 * Report rows (header first).
	 *
	 * @param int $run_id Run id.
	 * @return array[]
	 */
	public static function rows( $run_id ) {
		$labels = self::states();
		$fields = WCCS_Fields::all();
		$names  = array();
		$rows   = array(
			array(
				__( 'Line', 'wc-csv-sync' ),
				__( 'Identifier', 'wc-csv-sync' ),
				__( 'Product ID', 'wc-csv-sync' ),
				__( 'SKU', 'wc-csv-sync' ),
				__( 'Product', 'wc-csv-sync' ),
				__( 'Field', 'wc-csv-sync' ),
				__( 'Before', 'wc-csv-sync' ),
				__( 'After', 'wc-csv-sync' ),
				__( 'Result', 'wc-csv-sync' ),
				__( 'Note', 'wc-csv-sync' ),
			),
		);

		foreach ( WCCS_Store::get_items( $run_id ) as $item ) {
			$pid = (int) $item['product_id'];
			if ( $pid && ! isset( $names[ $pid ] ) ) {
				$product       = wc_get_product( $pid );
				$names[ $pid ] = $product ? array( $product->get_sku(), $product->get_name() ) : array( '', '' );
			}
			$rows[] = array(
				(int) $item['line'],
				$item['identifier'],
				$pid ? $pid : '',
				$pid ? $names[ $pid ][0] : '',
				$pid ? $names[ $pid ][1] : '',
				isset( $fields[ $item['field'] ] ) ? $fields[ $item['field'] ] : '',
				$item['old_value'],
				$item['new_value'],
				isset( $labels[ $item['state'] ] ) ? $labels[ $item['state'] ] : $item['state'],
				$item['message'],
			);
		}
		return $rows;
	}

	/**
	 * Write the report to a stream (UTF-8 with BOM so spreadsheets detect the encoding).
	 *
	 * @param int      $run_id Run id.
	 * @param resource $handle Output stream.
	 */
	public static function write( $run_id, $handle ) {
		fwrite( $handle, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		foreach ( self::rows( $run_id ) as $row ) {
			fputcsv( $handle, array_map( array( __CLASS__, 'cell' ), $row ), ',', '"', '' );
		}
	}

	/**
	 * Neutralize spreadsheet formulas in text cells (CSV injection).
	 *
	 * @param mixed $value Cell.
	 * @return string
	 */
	public static function cell( $value ) {
		$value = (string) $value;
		if ( '' !== $value && in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) && ! is_numeric( $value ) ) {
			return "'" . $value;
		}
		return $value;
	}
}
