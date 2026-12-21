<?php
/**
 * Builds the preview: which product, which field, current value, new value.
 *
 * @package WC_CSV_Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Preview builder. Read-only: nothing is written to products here.
 */
final class WCCS_Planner {

	/**
	 * Default options for a run.
	 *
	 * @return array
	 */
	public static function default_settings() {
		return array(
			'match'            => 'sku',
			'id_column'        => -1,
			'columns'          => array_fill_keys( array_keys( WCCS_Fields::all() ), -1 ),
			'fields'           => array(),
			'only_lower_stock' => false,
			'ignore_empty'     => true,
			'exclude_cats'     => array(),
			'clear_sale_cats'  => array(),
			'decimal'          => 'auto',
			'gtin_meta'        => (string) get_option( 'wccs_gtin_meta', '_barcode' ),
			'delimiter'        => 'auto',
		);
	}

	/**
	 * Pre-select columns from header names.
	 *
	 * @param string[] $header Header.
	 * @return array Partial settings: match, id_column, columns.
	 */
	public static function guess_mapping( $header ) {
		$normalized = array();
		foreach ( $header as $i => $name ) {
			$normalized[ $i ] = function_exists( 'mb_strtolower' ) ? mb_strtolower( trim( $name ) ) : strtolower( trim( $name ) );
		}
		$found = array();
		foreach ( WCCS_Fields::header_hints() as $key => $hints ) {
			foreach ( $hints as $hint ) {
				$index = array_search( $hint, $normalized, true );
				if ( false !== $index && ! in_array( $index, $found, true ) ) {
					$found[ $key ] = $index;
					break;
				}
			}
		}

		$result = array(
			'columns' => array_fill_keys( array_keys( WCCS_Fields::all() ), -1 ),
		);
		if ( isset( $found['sku'] ) ) {
			$result['match']     = 'sku';
			$result['id_column'] = (int) $found['sku'];
		} elseif ( isset( $found['gtin'] ) ) {
			$result['match']     = 'gtin';
			$result['id_column'] = (int) $found['gtin'];
		}
		foreach ( array_keys( WCCS_Fields::all() ) as $field ) {
			if ( isset( $found[ $field ] ) ) {
				$result['columns'][ $field ] = (int) $found[ $field ];
			}
		}
		$result['fields'] = array_keys(
			array_filter(
				$result['columns'],
				static function ( $col ) {
					return $col >= 0;
				}
			)
		);
		return $result;
	}

	/**
	 * Build (or rebuild) the preview of a run and store it.
	 *
	 * @param int $run_id Run id.
	 * @return array|WP_Error Stats.
	 */
	public static function build( $run_id ) {
		$run = WCCS_Store::get_run( $run_id, true );
		if ( ! $run ) {
			return new WP_Error( 'wccs_no_run', __( 'Run not found.', 'wc-csv-sync' ) );
		}
		if ( ! in_array( $run['status'], array( 'draft', 'preview' ), true ) ) {
			return new WP_Error( 'wccs_locked', __( 'This run has already been applied.', 'wc-csv-sync' ) );
		}

		$settings = wp_parse_args( $run['settings'], self::default_settings() );
		$parsed   = WCCS_Parser::parse( (string) $run['source'], $settings['delimiter'] );
		$plan     = self::plan( $parsed, $settings );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}

		WCCS_Store::clear_items( $run_id );
		WCCS_Store::insert_items( $run_id, $plan['items'] );
		WCCS_Store::update_run(
			$run_id,
			array(
				'status' => 'preview',
				'stats'  => $plan['stats'],
			)
		);
		return $plan['stats'];
	}

	/**
	 * Compute the plan.
	 *
	 * @param array $parsed   Output of WCCS_Parser::parse().
	 * @param array $settings Run settings.
	 * @return array{items: array[], stats: array}|WP_Error
	 */
	public static function plan( $parsed, $settings ) {
		$settings  = wp_parse_args( $settings, self::default_settings() );
		$id_column = (int) $settings['id_column'];
		$fields    = array_values( array_intersect( array_keys( WCCS_Fields::all() ), (array) $settings['fields'] ) );

		if ( $id_column < 0 || ! isset( $parsed['header'][ $id_column ] ) ) {
			return new WP_Error( 'wccs_no_id', __( 'Choose the column that identifies the products (SKU or EAN/GTIN).', 'wc-csv-sync' ) );
		}
		$fields     = array_values(
			array_filter(
				$fields,
				static function ( $field ) use ( $settings, $parsed ) {
					$col = isset( $settings['columns'][ $field ] ) ? (int) $settings['columns'][ $field ] : -1;
					return $col >= 0 && isset( $parsed['header'][ $col ] );
				}
			)
		);
		$clear_cats = self::expand_cats( $settings['clear_sale_cats'] );
		if ( ! $fields && ! $clear_cats ) {
			return new WP_Error( 'wccs_no_fields', __( 'Map at least one column to a field that may change.', 'wc-csv-sync' ) );
		}
		$exclude_cats = self::expand_cats( $settings['exclude_cats'] );

		$items = array();
		$stats = array(
			'rows'      => count( $parsed['rows'] ),
			'matched'   => 0,
			'products'  => 0,
			'change'    => 0,
			'unchanged' => 0,
			'skipped'   => 0,
			'invalid'   => 0,
			'not_found' => 0,
			'duplicate' => 0,
			'ambiguous' => 0,
			'excluded'  => 0,
		);

		// Identifiers and duplicates within the file.
		$identifiers = array();
		$seen        = array();
		foreach ( $parsed['rows'] as $index => $row ) {
			$value                 = isset( $row['cells'][ $id_column ] ) ? self::normalize_identifier( $row['cells'][ $id_column ], $settings['match'] ) : '';
			$identifiers[ $index ] = $value;
			if ( '' !== $value ) {
				$key          = strtolower( $value );
				$seen[ $key ] = isset( $seen[ $key ] ) ? $seen[ $key ] + 1 : 1;
			}
		}

		$lookup = 'gtin' === $settings['match']
			? self::lookup_gtin( array_filter( $identifiers ), (string) $settings['gtin_meta'] )
			: self::lookup_sku( array_filter( $identifiers ) );

		$touched = array();

		foreach ( $parsed['rows'] as $index => $row ) {
			$line       = (int) $row['line'];
			$identifier = $identifiers[ $index ];
			$raw_id     = isset( $row['cells'][ $id_column ] ) ? $row['cells'][ $id_column ] : '';
			$issue      = static function ( $state, $message, $product_id = 0, $field = '', $new_value = '' ) use ( &$items, &$stats, $line, $identifier, $raw_id ) {
				$items[] = array(
					'line'       => $line,
					'identifier' => '' !== $identifier ? $identifier : $raw_id,
					'product_id' => $product_id,
					'field'      => $field,
					'old_value'  => '',
					'new_value'  => $new_value,
					'state'      => $state,
					'message'    => $message,
				);
				++$stats[ $state ];
			};

			if ( '' === $identifier ) {
				if ( WCCS_Parser::is_scientific( $raw_id ) ) {
					$issue( 'invalid', __( 'Identifier in scientific notation (format the column as text in the spreadsheet)', 'wc-csv-sync' ) );
				} else {
					$issue( 'invalid', __( 'Empty identifier', 'wc-csv-sync' ) );
				}
				continue;
			}
			if ( $seen[ strtolower( $identifier ) ] > 1 ) {
				/* translators: %d: number of rows. */
				$issue( 'duplicate', sprintf( __( 'Identifier appears in %d rows; none of them is applied', 'wc-csv-sync' ), $seen[ strtolower( $identifier ) ] ) );
				continue;
			}

			$ids = isset( $lookup[ strtolower( $identifier ) ] ) ? $lookup[ strtolower( $identifier ) ] : array();
			if ( ! $ids ) {
				$issue( 'not_found', __( 'No product with this identifier', 'wc-csv-sync' ) );
				continue;
			}
			if ( count( $ids ) > 1 ) {
				/* translators: %s: list of product ids. */
				$issue( 'ambiguous', sprintf( __( 'Several products share this identifier: %s', 'wc-csv-sync' ), implode( ', ', $ids ) ) );
				continue;
			}

			$product_id = (int) $ids[0];
			$product    = wc_get_product( $product_id );
			if ( ! $product ) {
				$issue( 'not_found', __( 'No product with this identifier', 'wc-csv-sync' ) );
				continue;
			}
			if ( isset( $touched[ $product_id ] ) ) {
				/* translators: %d: CSV line number. */
				$issue( 'duplicate', sprintf( __( 'Same product as line %d', 'wc-csv-sync' ), $touched[ $product_id ] ), $product_id );
				continue;
			}
			$touched[ $product_id ] = $line;
			++$stats['matched'];

			$cats = self::product_cats( $product );
			if ( $exclude_cats && array_intersect( $cats, $exclude_cats ) ) {
				$issue( 'excluded', __( 'Product is in an excluded category', 'wc-csv-sync' ), $product_id );
				continue;
			}

			$row_items  = self::plan_row( $product, $row['cells'], $fields, $settings, (bool) array_intersect( $cats, $clear_cats ) );
			$has_change = false;
			foreach ( $row_items as $item ) {
				$item['line']       = $line;
				$item['identifier'] = $identifier;
				$item['product_id'] = $product_id;
				$items[]            = $item;
				++$stats[ $item['state'] ];
				$has_change = $has_change || 'change' === $item['state'];
			}
			if ( $has_change ) {
				++$stats['products'];
			}
		}

		return array(
			'items' => $items,
			'stats' => $stats,
		);
	}

	/**
	 * Plan the fields of one matched row.
	 *
	 * @param WC_Product $product    Product.
	 * @param string[]   $cells      Row cells.
	 * @param string[]   $fields     Allowed and mapped fields.
	 * @param array      $settings   Settings.
	 * @param bool       $clear_sale Product is in a "no sale price" category.
	 * @return array[]
	 */
	private static function plan_row( $product, $cells, $fields, $settings, $clear_sale ) {
		$out       = array();
		$new_price = null;
		$is_parent = $product->is_type( array( 'variable', 'grouped' ) );
		$add       = static function ( $field, $old_value, $new_value, $state, $message = '' ) use ( &$out ) {
			$out[] = array(
				'field'     => $field,
				'old_value' => $old_value,
				'new_value' => $new_value,
				'state'     => $state,
				'message'   => $message,
			);
		};

		foreach ( $fields as $field ) {
			if ( 'sale_price' === $field && $clear_sale ) {
				continue; // Handled below.
			}
			$col     = (int) $settings['columns'][ $field ];
			$raw     = isset( $cells[ $col ] ) ? $cells[ $col ] : '';
			$current = WCCS_Fields::get( $product, $field );

			if ( '' === $raw ) {
				if ( $settings['ignore_empty'] ) {
					continue;
				}
				if ( 'sale_price' !== $field ) {
					$add( $field, $current, '', 'invalid', __( 'Empty cell', 'wc-csv-sync' ) );
					continue;
				}
				$new = '';
			} else {
				list( $new, $error ) = WCCS_Fields::parse( $field, $raw, $settings['decimal'] );
				if ( null === $new ) {
					$add( $field, $current, $raw, 'invalid', $error );
					continue;
				}
			}

			if ( $is_parent && in_array( $field, array( 'regular_price', 'sale_price' ), true ) ) {
				$add( $field, $current, $new, 'skipped', __( 'Variable and grouped products have no price of their own; use the variation SKUs', 'wc-csv-sync' ) );
				continue;
			}
			if ( 'stock_quantity' === $field ) {
				if ( true !== $product->get_manage_stock( 'edit' ) ) {
					$add( $field, $current, $new, 'skipped', __( 'Stock management is off for this product', 'wc-csv-sync' ) );
					continue;
				}
				if ( $settings['only_lower_stock'] && '' !== $current && (int) $new >= (int) $current ) {
					$add( $field, $current, $new, WCCS_Fields::equals( $field, $current, $new ) ? 'unchanged' : 'skipped', WCCS_Fields::equals( $field, $current, $new ) ? '' : __( 'Only lower stock is allowed', 'wc-csv-sync' ) );
					continue;
				}
			}
			if ( 'stock_status' === $field && true === $product->get_manage_stock( 'edit' ) ) {
				$add( $field, $current, $new, 'skipped', __( 'Stock status follows the quantity for this product', 'wc-csv-sync' ) );
				continue;
			}
			if ( 'regular_price' === $field ) {
				$new_price = $new;
			}
			if ( 'sale_price' === $field && '' !== $new ) {
				$regular = null !== $new_price ? $new_price : WCCS_Fields::get( $product, 'regular_price' );
				if ( '' === $regular || (float) $new >= (float) $regular ) {
					$add( $field, $current, $new, 'invalid', __( 'Sale price is not lower than the regular price', 'wc-csv-sync' ) );
					continue;
				}
			}

			$add( $field, $current, $new, WCCS_Fields::equals( $field, $current, $new ) ? 'unchanged' : 'change' );
		}

		if ( $clear_sale && ! $is_parent ) {
			$current = WCCS_Fields::get( $product, 'sale_price' );
			if ( '' !== $current ) {
				$add( 'sale_price', $current, '', 'change', __( 'Category rule: no sale price', 'wc-csv-sync' ) );
			}
		}

		// Regular price must go before sale price.
		$order = array_flip( array_keys( WCCS_Fields::all() ) );
		usort(
			$out,
			static function ( $a, $b ) use ( $order ) {
				return $order[ $a['field'] ] - $order[ $b['field'] ];
			}
		);
		return $out;
	}

	/**
	 * Clean an identifier cell.
	 *
	 * @param string $value Cell.
	 * @param string $match_by sku or gtin.
	 * @return string
	 */
	public static function normalize_identifier( $value, $match_by ) {
		$value = trim( (string) $value );
		$value = ltrim( $value, "'" ); // Leading apostrophe used to force text in spreadsheets.
		if ( 'gtin' === $match_by ) {
			if ( WCCS_Parser::is_scientific( $value ) ) {
				return '';
			}
			$value = preg_replace( '/[\s\-]/', '', $value );
		}
		return (string) $value;
	}

	/**
	 * Find products by SKU (simple products and variations, not trashed).
	 *
	 * @param string[] $identifiers Identifiers.
	 * @return array<string, int[]> lowercased identifier => product ids
	 */
	private static function lookup_sku( $identifiers ) {
		global $wpdb;
		$map = array();
		foreach ( array_chunk( array_values( array_unique( $identifiers ) ), 500 ) as $chunk ) {
			$in = implode( ', ', array_fill( 0, count( $chunk ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT l.product_id AS id, l.sku AS value FROM {$wpdb->wc_product_meta_lookup} l INNER JOIN {$wpdb->posts} p ON p.ID = l.product_id WHERE p.post_type IN ('product', 'product_variation') AND p.post_status <> 'trash' AND l.sku IN ({$in})", $chunk ), ARRAY_A );
			foreach ( $rows as $row ) {
				$map[ strtolower( $row['value'] ) ][] = (int) $row['id'];
			}
		}
		foreach ( $map as $key => $ids ) {
			$map[ $key ] = array_values( array_unique( $ids ) );
		}
		return $map;
	}

	/**
	 * Find products by EAN/GTIN: WooCommerce's own field (9.2+) first, then a meta key.
	 * Numeric codes shorter than 13 digits are also tried with leading zeros (UPC-A in EAN-13 form).
	 *
	 * @param string[] $identifiers Identifiers.
	 * @param string   $meta_key    Fallback meta key, may be empty.
	 * @return array<string, int[]>
	 */
	private static function lookup_gtin( $identifiers, $meta_key ) {
		global $wpdb;

		$candidates = array();
		foreach ( array_unique( $identifiers ) as $identifier ) {
			$candidates[ $identifier ] = array( $identifier );
			if ( ctype_digit( $identifier ) && strlen( $identifier ) < 13 ) {
				$candidates[ $identifier ][] = str_pad( $identifier, 13, '0', STR_PAD_LEFT );
				$candidates[ $identifier ][] = str_pad( $identifier, 14, '0', STR_PAD_LEFT );
			}
		}
		$values = array();
		foreach ( $candidates as $list ) {
			foreach ( $list as $value ) {
				$values[] = $value;
			}
		}
		$values = array_values( array_unique( $values ) );

		$found   = array();
		$sources = array();
		if ( self::has_global_unique_id() ) {
			$sources[] = 'lookup';
		}
		if ( '' !== $meta_key ) {
			$sources[] = 'meta';
		}

		foreach ( $sources as $source ) {
			foreach ( array_chunk( $values, 500 ) as $chunk ) {
				$in = implode( ', ', array_fill( 0, count( $chunk ), '%s' ) );
				if ( 'lookup' === $source ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
					$rows = $wpdb->get_results( $wpdb->prepare( "SELECT l.product_id AS id, l.global_unique_id AS value FROM {$wpdb->wc_product_meta_lookup} l INNER JOIN {$wpdb->posts} p ON p.ID = l.product_id WHERE p.post_type IN ('product', 'product_variation') AND p.post_status <> 'trash' AND l.global_unique_id IN ({$in})", $chunk ), ARRAY_A );
				} else {
					$args = array_merge( array( $meta_key ), $chunk );
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					$rows = $wpdb->get_results( $wpdb->prepare( "SELECT m.post_id AS id, m.meta_value AS value FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.post_type IN ('product', 'product_variation') AND p.post_status <> 'trash' AND m.meta_key = %s AND m.meta_value IN ({$in})", $args ), ARRAY_A );
				}
				foreach ( $rows as $row ) {
					$found[ (string) $row['value'] ][] = (int) $row['id'];
				}
			}
		}

		$map = array();
		foreach ( $candidates as $identifier => $list ) {
			$ids = array();
			foreach ( $list as $value ) {
				if ( isset( $found[ $value ] ) ) {
					$ids = array_merge( $ids, $found[ $value ] );
				}
			}
			if ( $ids ) {
				$map[ strtolower( $identifier ) ] = array_values( array_unique( $ids ) );
			}
		}
		return $map;
	}

	/**
	 * WooCommerce 9.2+ stores GTIN/UPC/EAN/ISBN in global_unique_id.
	 *
	 * @return bool
	 */
	public static function has_global_unique_id() {
		return defined( 'WC_VERSION' ) && version_compare( WC_VERSION, '9.2', '>=' );
	}

	/**
	 * Category ids plus all their descendants.
	 *
	 * @param int[] $ids Term ids.
	 * @return int[]
	 */
	private static function expand_cats( $ids ) {
		$out = array();
		foreach ( array_filter( array_map( 'absint', (array) $ids ) ) as $id ) {
			$out[]    = $id;
			$children = get_term_children( $id, 'product_cat' );
			if ( is_array( $children ) ) {
				$out = array_merge( $out, array_map( 'intval', $children ) );
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Categories of a product (the parent's for variations).
	 *
	 * @param WC_Product $product Product.
	 * @return int[]
	 */
	private static function product_cats( $product ) {
		$id = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
		return array_map( 'intval', wc_get_product_term_ids( $id, 'product_cat' ) );
	}
}
