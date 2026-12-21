<?php
/**
 * WP-CLI commands.
 *
 * @package WC_CSV_Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Preview, apply and revert CSV syncs from the command line.
 *
 * ## EXAMPLES
 *
 *     wp csv-sync preview prices.csv --map=sku:SKU,price:PVP
 *     wp csv-sync apply prices.csv --map=sku:SKU,price:PVP,stock:Stock --only-lower-stock --yes
 *     wp csv-sync revert --yes
 */
class WCCS_CLI {

	/**
	 * Build a preview from a CSV file. Nothing is changed.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : CSV file (UTF-8, UTF-8 with BOM or Windows-1252; ; , tab or | separated).
	 *
	 * --map=<map>
	 * : Comma-separated field:Column pairs. Fields: sku, gtin, price, sale_price, stock, stock_status, status. Column is the header text or its 1-based position.
	 *
	 * [--match=<match>]
	 * : Identify products by sku or gtin. Default: sku when mapped, else gtin.
	 *
	 * [--fields=<fields>]
	 * : Only these mapped fields may change (same names as in --map). Default: all mapped.
	 *
	 * [--only-lower-stock]
	 * : Stock is only changed when the file value is lower than the current stock.
	 *
	 * [--[no-]ignore-empty]
	 * : Empty cells leave the field as is (default). With --no-ignore-empty an empty sale price clears it.
	 *
	 * [--exclude-cat=<cats>]
	 * : Comma-separated product category slugs or ids that are never touched (subcategories included).
	 *
	 * [--no-sale-cat=<cats>]
	 * : Comma-separated category slugs or ids whose products get an empty sale price.
	 *
	 * [--decimal=<mode>]
	 * : auto, comma or dot.
	 * ---
	 * default: auto
	 * ---
	 *
	 * [--delimiter=<delimiter>]
	 * : auto, ";", ",", tab or "|".
	 * ---
	 * default: auto
	 * ---
	 *
	 * [--gtin-meta=<key>]
	 * : Meta key used for EAN/GTIN when WooCommerce's own field has no match. Empty to disable.
	 *
	 * [--all]
	 * : Also list unchanged fields.
	 *
	 * [--limit=<n>]
	 * : Rows to print, 0 for all.
	 * ---
	 * default: 50
	 * ---
	 *
	 * [--format=<format>]
	 * : table, csv or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Named.
	 */
	public function preview( $args, $assoc_args ) {
		$run_id = $this->create_and_plan( $args[0], $assoc_args );
		$this->print_run( $run_id, $assoc_args );
		WP_CLI::success( sprintf( 'Preview saved as run #%1$d. Apply it with: wp csv-sync apply --run=%1$d', $run_id ) );
	}

	/**
	 * Apply a previewed run, or preview and apply a file in one go.
	 *
	 * ## OPTIONS
	 *
	 * [<file>]
	 * : CSV file. Takes the same options as preview.
	 *
	 * [--run=<id>]
	 * : Apply an existing previewed run instead of a file.
	 *
	 * [--map=<map>]
	 * : See preview.
	 *
	 * [--match=<match>]
	 * : See preview.
	 *
	 * [--fields=<fields>]
	 * : See preview.
	 *
	 * [--only-lower-stock]
	 * : See preview.
	 *
	 * [--[no-]ignore-empty]
	 * : See preview.
	 *
	 * [--exclude-cat=<cats>]
	 * : See preview.
	 *
	 * [--no-sale-cat=<cats>]
	 * : See preview.
	 *
	 * [--decimal=<mode>]
	 * : See preview.
	 *
	 * [--delimiter=<delimiter>]
	 * : See preview.
	 *
	 * [--gtin-meta=<key>]
	 * : See preview.
	 *
	 * [--async]
	 * : Queue the batches in Action Scheduler instead of processing them now.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Named.
	 */
	public function apply( $args, $assoc_args ) {
		if ( isset( $assoc_args['run'] ) ) {
			$run_id = absint( $assoc_args['run'] );
		} elseif ( isset( $args[0] ) ) {
			$run_id = $this->create_and_plan( $args[0], $assoc_args );
			$this->print_run( $run_id, array( 'limit' => 20 ) );
		} else {
			WP_CLI::error( 'Give a file or --run=<id>.' );
			return;
		}

		$run = WCCS_Store::get_run( $run_id );
		if ( ! $run ) {
			WP_CLI::error( "Run #{$run_id} not found." );
		}
		$changes = WCCS_Store::count_items( $run_id, array( 'change' ) );
		if ( 0 === $changes ) {
			WP_CLI::warning( 'Nothing to change.' );
		}
		WP_CLI::confirm( sprintf( 'Apply %d changes from run #%d?', $changes, $run_id ), $assoc_args );

		$async  = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'async', false );
		$result = WCCS_Applier::start_apply( $run_id, $async );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		if ( $async ) {
			WP_CLI::success( "Run #{$run_id} queued in Action Scheduler (group wc-csv-sync)." );
			return;
		}
		$this->print_result( $run_id );
	}

	/**
	 * Revert the most recent applied run.
	 *
	 * ## OPTIONS
	 *
	 * [--run=<id>]
	 * : Run to revert. Must be the most recent applied run.
	 *
	 * [--async]
	 * : Queue in Action Scheduler.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Named.
	 */
	public function revert( $args, $assoc_args ) {
		$run_id = isset( $assoc_args['run'] ) ? absint( $assoc_args['run'] ) : WCCS_Store::revertable_run();
		if ( ! $run_id ) {
			WP_CLI::error( 'There is no applied run to revert.' );
		}
		$count = WCCS_Store::count_items( $run_id, array( 'applied' ) );
		WP_CLI::confirm( sprintf( 'Revert %d changes of run #%d?', $count, $run_id ), $assoc_args );

		$async  = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'async', false );
		$result = WCCS_Applier::start_revert( $run_id, $async );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		if ( $async ) {
			WP_CLI::success( "Revert of run #{$run_id} queued." );
			return;
		}
		$this->print_result( $run_id );
	}

	/**
	 * List recent runs.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, csv or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * @subcommand runs
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Named.
	 */
	public function runs( $args, $assoc_args ) {
		$rows = array();
		foreach ( WCCS_Store::list_runs( 50 ) as $run ) {
			$stats  = $run['stats'];
			$rows[] = array(
				'id'        => $run['id'],
				'created'   => $run['created_at'],
				'file'      => $run['source_name'],
				'status'    => $run['status'],
				'rows'      => isset( $stats['rows'] ) ? $stats['rows'] : '',
				'changes'   => isset( $stats['change'] ) ? $stats['change'] : '',
				'not_found' => isset( $stats['not_found'] ) ? $stats['not_found'] : '',
			);
		}
		\WP_CLI\Utils\format_items( $assoc_args['format'], $rows, array( 'id', 'created', 'file', 'status', 'rows', 'changes', 'not_found' ) );
	}

	/**
	 * Write the report of a run as CSV.
	 *
	 * ## OPTIONS
	 *
	 * <run>
	 * : Run id.
	 *
	 * [--output=<file>]
	 * : Write to this file instead of standard output.
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Named.
	 */
	public function report( $args, $assoc_args ) {
		$run_id = absint( $args[0] );
		if ( ! WCCS_Store::get_run( $run_id ) ) {
			WP_CLI::error( "Run #{$run_id} not found." );
		}
		$target = isset( $assoc_args['output'] ) ? $assoc_args['output'] : 'php://output';
		$handle = fopen( $target, 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $handle ) {
			WP_CLI::error( "Cannot write {$target}." );
		}
		WCCS_Report::write( $run_id, $handle );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( isset( $assoc_args['output'] ) ) {
			WP_CLI::success( "Report written to {$target}." );
		}
	}

	/**
	 * Read the file, create a run with settings from the arguments and plan it.
	 *
	 * @param string $file       Path.
	 * @param array  $assoc_args Named args.
	 * @return int Run id.
	 */
	private function create_and_plan( $file, $assoc_args ) {
		if ( ! is_readable( $file ) ) {
			WP_CLI::error( "Cannot read {$file}." );
		}
		if ( empty( $assoc_args['map'] ) ) {
			WP_CLI::error( '--map is required, for example --map=sku:SKU,price:PVP' );
		}

		$decoded   = WCCS_Parser::decode( (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$delimiter = isset( $assoc_args['delimiter'] ) ? $assoc_args['delimiter'] : 'auto';
		$parsed    = WCCS_Parser::parse( $decoded['text'], $delimiter );
		if ( ! $parsed['header'] ) {
			WP_CLI::error( 'The file is empty.' );
		}

		$settings              = WCCS_Planner::default_settings();
		$settings['encoding']  = $decoded['encoding'];
		$settings['delimiter'] = $parsed['delimiter'];
		$settings['header']    = $parsed['header'];

		$mapped  = array();
		$aliases = WCCS_Fields::aliases();
		foreach ( explode( ',', $assoc_args['map'] ) as $pair ) {
			$parts = explode( ':', $pair, 2 );
			if ( 2 !== count( $parts ) ) {
				WP_CLI::error( "Bad --map entry '{$pair}', expected field:Column." );
			}
			$key = strtolower( trim( $parts[0] ) );
			$col = $this->column_index( $parsed['header'], trim( $parts[1] ) );
			if ( $col < 0 ) {
				WP_CLI::error( sprintf( "Column '%s' not found. Columns: %s", $parts[1], implode( ', ', $parsed['header'] ) ) );
			}
			if ( 'sku' === $key || 'gtin' === $key || 'ean' === $key ) {
				$mapped[ 'ean' === $key ? 'gtin' : $key ] = $col;
			} elseif ( isset( $aliases[ $key ] ) ) {
				$settings['columns'][ $aliases[ $key ] ] = $col;
				$mapped[ $aliases[ $key ] ]              = $col;
			} else {
				WP_CLI::error( "Unknown field '{$key}' in --map." );
			}
		}

		$match = isset( $assoc_args['match'] ) ? strtolower( $assoc_args['match'] ) : ( isset( $mapped['sku'] ) ? 'sku' : 'gtin' );
		if ( ! in_array( $match, array( 'sku', 'gtin' ), true ) || ! isset( $mapped[ $match ] ) ) {
			WP_CLI::error( 'Map the identifier column: sku:<Column> or gtin:<Column>.' );
		}
		$settings['match']     = $match;
		$settings['id_column'] = $mapped[ $match ];

		$fields = array_keys(
			array_filter(
				$settings['columns'],
				static function ( $col ) {
					return $col >= 0;
				}
			)
		);
		if ( ! empty( $assoc_args['fields'] ) ) {
			$only = array();
			foreach ( explode( ',', $assoc_args['fields'] ) as $name ) {
				$name = strtolower( trim( $name ) );
				if ( ! isset( $aliases[ $name ] ) ) {
					WP_CLI::error( "Unknown field '{$name}' in --fields." );
				}
				$only[] = $aliases[ $name ];
			}
			$fields = array_values( array_intersect( $fields, $only ) );
		}
		$settings['fields']           = $fields;
		$settings['only_lower_stock'] = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'only-lower-stock', false );
		$settings['ignore_empty']     = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'ignore-empty', true );
		$settings['exclude_cats']     = $this->cat_ids( isset( $assoc_args['exclude-cat'] ) ? $assoc_args['exclude-cat'] : '' );
		$settings['clear_sale_cats']  = $this->cat_ids( isset( $assoc_args['no-sale-cat'] ) ? $assoc_args['no-sale-cat'] : '' );
		$settings['decimal']          = isset( $assoc_args['decimal'] ) && in_array( $assoc_args['decimal'], array( 'auto', 'comma', 'dot' ), true ) ? $assoc_args['decimal'] : 'auto';
		if ( isset( $assoc_args['gtin-meta'] ) ) {
			$settings['gtin_meta'] = sanitize_text_field( $assoc_args['gtin-meta'] );
		}

		$run_id = WCCS_Store::create_run( basename( $file ), $decoded['text'], $settings );
		$stats  = WCCS_Planner::build( $run_id );
		if ( is_wp_error( $stats ) ) {
			WP_CLI::error( $stats->get_error_message() );
		}
		WP_CLI::log( sprintf( 'File: %s  encoding: %s  delimiter: %s  columns: %s', basename( $file ), $decoded['encoding'], "\t" === $parsed['delimiter'] ? 'tab' : $parsed['delimiter'], implode( ' | ', $parsed['header'] ) ) );
		return $run_id;
	}

	/**
	 * Header name (case-insensitive) or 1-based position to index.
	 *
	 * @param string[] $header Header.
	 * @param string   $name   Column.
	 * @return int
	 */
	private function column_index( $header, $name ) {
		foreach ( $header as $i => $title ) {
			if ( 0 === strcasecmp( $title, $name ) ) {
				return (int) $i;
			}
		}
		if ( ctype_digit( $name ) && (int) $name >= 1 && (int) $name <= count( $header ) ) {
			return (int) $name - 1;
		}
		return -1;
	}

	/**
	 * Category slugs or ids to ids.
	 *
	 * @param string $csv_list Comma-separated.
	 * @return int[]
	 */
	private function cat_ids( $csv_list ) {
		$ids = array();
		foreach ( array_filter( array_map( 'trim', explode( ',', (string) $csv_list ) ) ) as $value ) {
			$term = ctype_digit( $value ) ? get_term( (int) $value, 'product_cat' ) : get_term_by( 'slug', $value, 'product_cat' );
			if ( ! $term || is_wp_error( $term ) ) {
				WP_CLI::error( "Product category '{$value}' not found." );
			}
			$ids[] = (int) $term->term_id;
		}
		return $ids;
	}

	/**
	 * Print summary and items of a run.
	 *
	 * @param int   $run_id     Run id.
	 * @param array $assoc_args Named args.
	 */
	private function print_run( $run_id, $assoc_args ) {
		$run   = WCCS_Store::get_run( $run_id );
		$stats = $run['stats'];
		$parts = array();
		foreach ( array( 'rows', 'matched', 'products', 'change', 'unchanged', 'skipped', 'invalid', 'not_found', 'duplicate', 'ambiguous', 'excluded' ) as $key ) {
			$parts[] = $key . '=' . ( isset( $stats[ $key ] ) ? (int) $stats[ $key ] : 0 );
		}
		WP_CLI::log( 'Summary: ' . implode( ' ', $parts ) );

		$all    = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'all', false );
		$limit  = isset( $assoc_args['limit'] ) ? absint( $assoc_args['limit'] ) : 50;
		$states = $all ? array() : array( 'change', 'skipped', 'invalid', 'not_found', 'duplicate', 'ambiguous', 'excluded' );
		$items  = WCCS_Store::get_items( $run_id, $states, $limit );
		$rows   = array();
		foreach ( $items as $item ) {
			$rows[] = array(
				'line'       => $item['line'],
				'identifier' => $item['identifier'],
				'product'    => $item['product_id'] ? $item['product_id'] : '',
				'field'      => $item['field'],
				'current'    => $item['old_value'],
				'new'        => $item['new_value'],
				'state'      => $item['state'],
				'note'       => $item['message'],
			);
		}
		if ( $rows ) {
			\WP_CLI\Utils\format_items( isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table', $rows, array( 'line', 'identifier', 'product', 'field', 'current', 'new', 'state', 'note' ) );
		}
		$total = WCCS_Store::count_items( $run_id, $states );
		if ( $limit && $total > $limit ) {
			WP_CLI::log( sprintf( '... %d more. Use --limit=0 or: wp csv-sync report %d', $total - $limit, $run_id ) );
		}
	}

	/**
	 * Print the outcome of an apply or revert.
	 *
	 * @param int $run_id Run id.
	 */
	private function print_result( $run_id ) {
		$run    = WCCS_Store::get_run( $run_id );
		$counts = WCCS_Store::state_counts( $run_id );
		$parts  = array();
		foreach ( $counts as $state => $n ) {
			$parts[] = "{$state}={$n}";
		}
		WP_CLI::success( sprintf( 'Run #%d is %s: %s', $run_id, $run['status'], implode( ' ', $parts ) ) );
	}
}
