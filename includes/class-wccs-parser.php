<?php
/**
 * CSV decoding: encoding, delimiter, numbers.
 *
 * @package WC_CSV_Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Turns spreadsheet exports into rows.
 */
final class WCCS_Parser {

	/**
	 * Delimiters we try, in order of preference on a tie.
	 *
	 * @var string[]
	 */
	const DELIMITERS = array( ';', ',', "\t", '|' );

	/**
	 * Windows-1252 code points for bytes 0x80-0x9F (the rest match ISO-8859-1).
	 *
	 * @var array<int, int>
	 */
	private static $cp1252 = array(
		0x80 => 0x20AC,
		0x82 => 0x201A,
		0x83 => 0x0192,
		0x84 => 0x201E,
		0x85 => 0x2026,
		0x86 => 0x2020,
		0x87 => 0x2021,
		0x88 => 0x02C6,
		0x89 => 0x2030,
		0x8A => 0x0160,
		0x8B => 0x2039,
		0x8C => 0x0152,
		0x8E => 0x017D,
		0x91 => 0x2018,
		0x92 => 0x2019,
		0x93 => 0x201C,
		0x94 => 0x201D,
		0x95 => 0x2022,
		0x96 => 0x2013,
		0x97 => 0x2014,
		0x98 => 0x02DC,
		0x99 => 0x2122,
		0x9A => 0x0161,
		0x9B => 0x203A,
		0x9C => 0x0153,
		0x9E => 0x017E,
		0x9F => 0x0178,
	);

	/**
	 * Convert raw bytes to UTF-8 without BOM.
	 *
	 * @param string $bytes Raw file contents.
	 * @return array{text: string, encoding: string}
	 */
	public static function decode( $bytes ) {
		$bytes = (string) $bytes;

		if ( 0 === strncmp( $bytes, "\xEF\xBB\xBF", 3 ) ) {
			return array(
				'text'     => self::normalize_newlines( substr( $bytes, 3 ) ),
				'encoding' => 'UTF-8 BOM',
			);
		}
		if ( 0 === strncmp( $bytes, "\xFF\xFE", 2 ) || 0 === strncmp( $bytes, "\xFE\xFF", 2 ) ) {
			$from = "\xFF" === $bytes[0] ? 'UTF-16LE' : 'UTF-16BE';
			$text = function_exists( 'mb_convert_encoding' ) ? mb_convert_encoding( substr( $bytes, 2 ), 'UTF-8', $from ) : false;
			if ( false === $text && function_exists( 'iconv' ) ) {
				$text = iconv( $from, 'UTF-8//IGNORE', substr( $bytes, 2 ) );
			}
			if ( false !== $text ) {
				return array(
					'text'     => self::normalize_newlines( $text ),
					'encoding' => $from,
				);
			}
		}
		if ( 1 === preg_match( '//u', $bytes ) ) {
			return array(
				'text'     => self::normalize_newlines( $bytes ),
				'encoding' => 'UTF-8',
			);
		}
		return array(
			'text'     => self::normalize_newlines( self::from_cp1252( $bytes ) ),
			'encoding' => 'Windows-1252',
		);
	}

	/**
	 * Windows-1252 to UTF-8, independent of mbstring/iconv availability.
	 *
	 * @param string $bytes Input.
	 * @return string
	 */
	public static function from_cp1252( $bytes ) {
		$out = '';
		$len = strlen( $bytes );
		for ( $i = 0; $i < $len; $i++ ) {
			$byte = ord( $bytes[ $i ] );
			if ( $byte < 0x80 ) {
				$out .= $bytes[ $i ];
				continue;
			}
			$cp   = isset( self::$cp1252[ $byte ] ) ? self::$cp1252[ $byte ] : ( $byte >= 0xA0 ? $byte : 0xFFFD );
			$out .= self::utf8_chr( $cp );
		}
		return $out;
	}

	/**
	 * Encode one code point.
	 *
	 * @param int $cp Code point.
	 * @return string
	 */
	private static function utf8_chr( $cp ) {
		if ( $cp < 0x800 ) {
			return chr( 0xC0 | ( $cp >> 6 ) ) . chr( 0x80 | ( $cp & 0x3F ) );
		}
		return chr( 0xE0 | ( $cp >> 12 ) ) . chr( 0x80 | ( ( $cp >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $cp & 0x3F ) );
	}

	/**
	 * CRLF and CR to LF.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function normalize_newlines( $text ) {
		return str_replace( array( "\r\n", "\r" ), "\n", $text );
	}

	/**
	 * Guess the delimiter from the first records: the candidate that appears the same
	 * number of times (and at least once) on every sampled record wins.
	 *
	 * @param string $text UTF-8 text.
	 * @return string
	 */
	public static function detect_delimiter( $text ) {
		$lines  = array();
		$record = '';
		$quoted = false;
		foreach ( explode( "\n", $text ) as $line ) {
			$record .= $line;
			// Doubled quotes cancel in pairs. A newline inside a field is not a record boundary.
			if ( 1 === substr_count( $line, '"' ) % 2 ) {
				$quoted = ! $quoted;
			}
			if ( $quoted ) {
				$record .= "\n";
				continue;
			}
			if ( '' !== trim( $record ) ) {
				$lines[] = $record;
			}
			$record = '';
			if ( count( $lines ) >= 10 ) {
				break;
			}
		}
		if ( ! $lines ) {
			return ';';
		}

		$best       = ';';
		$best_score = -1;
		foreach ( self::DELIMITERS as $delimiter ) {
			$counts = array();
			foreach ( $lines as $line ) {
				$counts[] = self::count_outside_quotes( $line, $delimiter );
			}
			$min = min( $counts );
			if ( 0 === $min ) {
				continue;
			}
			$consistent = count( array_unique( $counts ) ) === 1;
			$score      = ( $consistent ? 1000 : 0 ) + $min;
			if ( $score > $best_score ) {
				$best       = $delimiter;
				$best_score = $score;
			}
		}
		return $best;
	}

	/**
	 * Count a character outside double-quoted sections.
	 *
	 * @param string $line      Line.
	 * @param string $character Single character.
	 * @return int
	 */
	private static function count_outside_quotes( $line, $character ) {
		$count  = 0;
		$quoted = false;
		$len    = strlen( $line );
		for ( $i = 0; $i < $len; $i++ ) {
			if ( '"' === $line[ $i ] ) {
				$quoted = ! $quoted;
			} elseif ( ! $quoted && $line[ $i ] === $character ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Parse CSV text.
	 *
	 * @param string $text      UTF-8 text.
	 * @param string $delimiter Delimiter, or "auto".
	 * @return array{header: string[], rows: array<int, array{line: int, cells: string[]}>, delimiter: string}
	 */
	public static function parse( $text, $delimiter = 'auto' ) {
		if ( 'auto' === $delimiter || '' === $delimiter ) {
			$delimiter = self::detect_delimiter( $text );
		} elseif ( 'tab' === $delimiter ) {
			$delimiter = "\t";
		}

		$handle = fopen( 'php://temp', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- in-memory stream.
		fwrite( $handle, $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		rewind( $handle );

		$header = null;
		$rows   = array();
		$line   = 0;
		while ( true ) {
			$cells = fgetcsv( $handle, 0, $delimiter, '"', '' );
			if ( false === $cells ) {
				break;
			}
			++$line;
			if ( array( null ) === $cells ) {
				continue; // Blank line.
			}
			$cells = array_map(
				static function ( $cell ) {
					return trim( (string) $cell );
				},
				$cells
			);
			if ( null === $header ) {
				$header = self::clean_header( $cells );
				continue;
			}
			if ( '' === implode( '', $cells ) ) {
				continue;
			}
			$rows[] = array(
				'line'  => $line,
				'cells' => $cells,
			);
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return array(
			'header'    => null === $header ? array() : $header,
			'rows'      => $rows,
			'delimiter' => $delimiter,
		);
	}

	/**
	 * Give empty or repeated headers a usable name.
	 *
	 * @param string[] $cells Header cells.
	 * @return string[]
	 */
	private static function clean_header( $cells ) {
		$seen = array();
		foreach ( $cells as $i => $name ) {
			/* translators: %d: column number. */
			$name = '' === $name ? sprintf( __( 'Column %d', 'wc-csv-sync' ), $i + 1 ) : $name;
			$key  = strtolower( $name );
			if ( isset( $seen[ $key ] ) ) {
				++$seen[ $key ];
				$name .= ' (' . $seen[ $key ] . ')';
			} else {
				$seen[ $key ] = 1;
			}
			$cells[ $i ] = $name;
		}
		return $cells;
	}

	/**
	 * Parse a price-like number.
	 *
	 * "auto" treats a single comma as the decimal separator (1234,5 / 1.234,50) and
	 * a single dot as decimal too (1234.5 / 1,234.50). Repeated separators are thousands.
	 *
	 * @param string $raw  Cell value.
	 * @param string $mode auto, comma or dot.
	 * @return string|null Normalized decimal with a dot, or null if it is not a number.
	 */
	public static function parse_decimal( $raw, $mode = 'auto' ) {
		$value = str_replace( array( "\xC2\xA0", "\xE2\x80\xAF", ' ', "'", '€', '$', '£', 'EUR', 'USD', 'GBP' ), '', (string) $raw );
		$value = trim( $value );
		if ( '' === $value ) {
			return null;
		}

		if ( 'comma' === $mode ) {
			$value = str_replace( array( '.', ',' ), array( '', '.' ), $value );
		} elseif ( 'dot' === $mode ) {
			$value = str_replace( ',', '', $value );
		} else {
			$comma = strrpos( $value, ',' );
			$dot   = strrpos( $value, '.' );
			if ( false !== $comma && false !== $dot ) {
				if ( $comma > $dot ) {
					$value = str_replace( array( '.', ',' ), array( '', '.' ), $value );
				} else {
					$value = str_replace( ',', '', $value );
				}
			} elseif ( false !== $comma ) {
				$value = substr_count( $value, ',' ) > 1 ? str_replace( ',', '', $value ) : str_replace( ',', '.', $value );
			} elseif ( false !== $dot && substr_count( $value, '.' ) > 1 ) {
				$value = str_replace( '.', '', $value );
			}
		}

		if ( 1 !== preg_match( '/^-?\d+(\.\d+)?$/', $value ) && 1 !== preg_match( '/^-?\.\d+$/', $value ) ) {
			return null;
		}
		if ( '.' === $value[0] ) {
			$value = '0' . $value;
		} elseif ( 0 === strpos( $value, '-.' ) ) {
			$value = '-0' . substr( $value, 1 );
		}
		return $value;
	}

	/**
	 * True when a cell looks like a number Excel turned into scientific notation (8.41E+12).
	 *
	 * @param string $raw Cell value.
	 * @return bool
	 */
	public static function is_scientific( $raw ) {
		return 1 === preg_match( '/^\d+([.,]\d+)?E\+?\d+$/i', trim( (string) $raw ) );
	}
}
