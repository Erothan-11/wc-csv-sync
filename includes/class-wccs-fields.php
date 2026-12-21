<?php
/**
 * The product fields a sync may change, read and written through WC CRUD.
 *
 * @package WC_CSV_Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Field definitions.
 */
final class WCCS_Fields {

	/**
	 * Field keys in the order they are applied (regular price before sale price).
	 *
	 * @return array<string, string> key => label
	 */
	public static function all() {
		return array(
			'regular_price'  => __( 'Regular price', 'wc-csv-sync' ),
			'sale_price'     => __( 'Sale price', 'wc-csv-sync' ),
			'stock_quantity' => __( 'Stock quantity', 'wc-csv-sync' ),
			'stock_status'   => __( 'Stock status', 'wc-csv-sync' ),
			'status'         => __( 'Product status', 'wc-csv-sync' ),
		);
	}

	/**
	 * Short aliases accepted by WP-CLI --map and used for header guessing.
	 *
	 * @return array<string, string> alias => field key
	 */
	public static function aliases() {
		return array(
			'price'          => 'regular_price',
			'regular_price'  => 'regular_price',
			'sale'           => 'sale_price',
			'sale_price'     => 'sale_price',
			'stock'          => 'stock_quantity',
			'qty'            => 'stock_quantity',
			'stock_quantity' => 'stock_quantity',
			'stock_status'   => 'stock_status',
			'status'         => 'status',
		);
	}

	/**
	 * Header keywords used to pre-select columns in the mapping form.
	 *
	 * @return array<string, string[]>
	 */
	public static function header_hints() {
		return array(
			'sku'            => array( 'sku', 'ref', 'referencia', 'reference', 'codigo', 'código', 'code', 'artikelnummer' ),
			'gtin'           => array( 'ean', 'gtin', 'upc', 'isbn', 'barcode', 'codigo de barras', 'código de barras' ),
			'regular_price'  => array( 'regular_price', 'price', 'pvp', 'precio', 'pvpr', 'rrp', 'preis' ),
			'sale_price'     => array( 'sale_price', 'sale', 'oferta', 'precio oferta', 'rebajado', 'promo' ),
			'stock_quantity' => array( 'stock', 'qty', 'quantity', 'cantidad', 'existencias', 'unidades', 'bestand' ),
			'stock_status'   => array( 'stock_status', 'disponibilidad', 'availability' ),
			'status'         => array( 'status', 'estado', 'post_status' ),
		);
	}

	/**
	 * Current value of a field, as a string.
	 *
	 * @param WC_Product $product Product.
	 * @param string     $field   Field key.
	 * @return string
	 */
	public static function get( $product, $field ) {
		switch ( $field ) {
			case 'regular_price':
				return (string) $product->get_regular_price( 'edit' );
			case 'sale_price':
				return (string) $product->get_sale_price( 'edit' );
			case 'stock_quantity':
				$qty = $product->get_stock_quantity( 'edit' );
				return null === $qty ? '' : (string) wc_stock_amount( $qty );
			case 'stock_status':
				return (string) $product->get_stock_status( 'edit' );
			case 'status':
				return (string) $product->get_status( 'edit' );
		}
		return '';
	}

	/**
	 * Set a field on the product object (saved by the caller).
	 *
	 * @param WC_Product $product Product.
	 * @param string     $field   Field key.
	 * @param string     $value   Normalized value.
	 */
	public static function set( $product, $field, $value ) {
		switch ( $field ) {
			case 'regular_price':
				$product->set_regular_price( '' === $value ? '' : wc_format_decimal( $value ) );
				break;
			case 'sale_price':
				$product->set_sale_price( '' === $value ? '' : wc_format_decimal( $value ) );
				break;
			case 'stock_quantity':
				$product->set_stock_quantity( '' === $value ? null : wc_stock_amount( $value ) );
				break;
			case 'stock_status':
				$product->set_stock_status( $value );
				break;
			case 'status':
				$product->set_status( $value );
				break;
		}
	}

	/**
	 * Compare two normalized values of a field.
	 *
	 * @param string $field Field key.
	 * @param string $a     Value.
	 * @param string $b     Value.
	 * @return bool
	 */
	public static function equals( $field, $a, $b ) {
		$a = (string) $a;
		$b = (string) $b;
		if ( in_array( $field, array( 'regular_price', 'sale_price', 'stock_quantity' ), true ) ) {
			if ( '' === $a || '' === $b ) {
				return $a === $b;
			}
			return abs( (float) $a - (float) $b ) < 0.000001;
		}
		return $a === $b;
	}

	/**
	 * Parse a CSV cell into a normalized value.
	 *
	 * @param string $field   Field key.
	 * @param string $raw     Cell value (not empty).
	 * @param string $decimal Decimal mode.
	 * @return array{0: string|null, 1: string} Value (null if invalid) and error message.
	 */
	public static function parse( $field, $raw, $decimal ) {
		switch ( $field ) {
			case 'regular_price':
			case 'sale_price':
				$number = WCCS_Parser::parse_decimal( $raw, $decimal );
				if ( null === $number ) {
					return array( null, __( 'Not a number', 'wc-csv-sync' ) );
				}
				if ( (float) $number < 0 ) {
					return array( null, __( 'Negative price', 'wc-csv-sync' ) );
				}
				return array( wc_format_decimal( $number ), '' );

			case 'stock_quantity':
				$number = WCCS_Parser::parse_decimal( $raw, $decimal );
				if ( null === $number || abs( (float) $number - round( (float) $number ) ) > 0.000001 ) {
					return array( null, __( 'Stock must be a whole number', 'wc-csv-sync' ) );
				}
				if ( (float) $number < 0 ) {
					return array( null, __( 'Negative stock', 'wc-csv-sync' ) );
				}
				return array( (string) (int) round( (float) $number ), '' );

			case 'stock_status':
				$map   = array(
					'instock'      => 'instock',
					'in stock'     => 'instock',
					'1'            => 'instock',
					'yes'          => 'instock',
					'si'           => 'instock',
					'sí'           => 'instock',
					'en stock'     => 'instock',
					'disponible'   => 'instock',
					'outofstock'   => 'outofstock',
					'out of stock' => 'outofstock',
					'0'            => 'outofstock',
					'no'           => 'outofstock',
					'agotado'      => 'outofstock',
					'onbackorder'  => 'onbackorder',
					'backorder'    => 'onbackorder',
					'on backorder' => 'onbackorder',
					'bajo pedido'  => 'onbackorder',
				);
				$key   = function_exists( 'mb_strtolower' ) ? mb_strtolower( trim( $raw ) ) : strtolower( trim( $raw ) );
				$valid = array_keys( wc_get_product_stock_status_options() );
				if ( isset( $map[ $key ] ) ) {
					return array( $map[ $key ], '' );
				}
				if ( in_array( $key, $valid, true ) ) {
					return array( $key, '' );
				}
				return array( null, __( 'Unknown stock status', 'wc-csv-sync' ) );

			case 'status':
				$key = strtolower( trim( $raw ) );
				$map = array(
					'published' => 'publish',
					'publicado' => 'publish',
					'borrador'  => 'draft',
					'pendiente' => 'pending',
					'privado'   => 'private',
				);
				$key = isset( $map[ $key ] ) ? $map[ $key ] : $key;
				if ( in_array( $key, array( 'publish', 'draft', 'pending', 'private' ), true ) ) {
					return array( $key, '' );
				}
				return array( null, __( 'Unknown product status (use publish, draft, pending or private)', 'wc-csv-sync' ) );
		}
		return array( null, __( 'Unknown field', 'wc-csv-sync' ) );
	}
}
