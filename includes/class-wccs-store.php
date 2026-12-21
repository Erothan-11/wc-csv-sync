<?php
/**
 * Storage for runs and per-field changes.
 *
 * @package WC_CSV_Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Two tables: one row per run, one row per planned change or issue.
 */
final class WCCS_Store {

	const DB_VERSION = '1';
	const KEEP_RUNS  = 30;

	/**
	 * Runs table name.
	 *
	 * @return string
	 */
	public static function runs_table() {
		global $wpdb;
		return $wpdb->prefix . 'wccs_runs';
	}

	/**
	 * Items table name.
	 *
	 * @return string
	 */
	public static function items_table() {
		global $wpdb;
		return $wpdb->prefix . 'wccs_items';
	}

	/**
	 * Create or update the tables.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$runs    = self::runs_table();
		$items   = self::items_table();

		dbDelta(
			"CREATE TABLE {$runs} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			finished_at datetime NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			source_name varchar(255) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'draft',
			settings longtext NULL,
			stats longtext NULL,
			source longtext NULL,
			PRIMARY KEY  (id),
			KEY status (status)
			) {$charset};"
		);
		dbDelta(
			"CREATE TABLE {$items} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			run_id bigint(20) unsigned NOT NULL,
			line int(10) unsigned NOT NULL DEFAULT 0,
			identifier varchar(191) NOT NULL DEFAULT '',
			product_id bigint(20) unsigned NOT NULL DEFAULT 0,
			field varchar(32) NOT NULL DEFAULT '',
			old_value text NULL,
			new_value text NULL,
			state varchar(20) NOT NULL DEFAULT '',
			message text NULL,
			PRIMARY KEY  (id),
			KEY run_state (run_id,state),
			KEY run_product (run_id,product_id)
			) {$charset};"
		);
		update_option( 'wccs_db_version', self::DB_VERSION );
	}

	/**
	 * Install on first use after an update.
	 */
	public static function maybe_install() {
		if ( self::DB_VERSION !== get_option( 'wccs_db_version' ) ) {
			self::install();
		}
	}

	/**
	 * Create a run.
	 *
	 * @param string $source_name File name or "pasted".
	 * @param string $source      UTF-8 CSV text.
	 * @param array  $settings    Detection results and options.
	 * @return int Run id.
	 */
	public static function create_run( $source_name, $source, $settings ) {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			self::runs_table(),
			array(
				'created_at'  => current_time( 'mysql', true ),
				'user_id'     => get_current_user_id(),
				'source_name' => substr( (string) $source_name, 0, 255 ),
				'status'      => 'draft',
				'settings'    => wp_json_encode( $settings ),
				'stats'       => wp_json_encode( array() ),
				'source'      => $source,
			),
			array( '%s', '%d', '%s', '%s', '%s', '%s', '%s' )
		);
		$id = (int) $wpdb->insert_id;
		self::prune();
		return $id;
	}

	/**
	 * Load a run.
	 *
	 * @param int  $id          Run id.
	 * @param bool $with_source Include the CSV text.
	 * @return array|null
	 */
	public static function get_run( $id, $with_source = false ) {
		global $wpdb;
		$table   = self::runs_table();
		$columns = $with_source ? '*' : 'id, created_at, finished_at, user_id, source_name, status, settings, stats';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and column list are internal constants.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT {$columns} FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		if ( ! $row ) {
			return null;
		}
		$row['id']       = (int) $row['id'];
		$row['settings'] = json_decode( (string) $row['settings'], true );
		$row['stats']    = json_decode( (string) $row['stats'], true );
		$row['settings'] = is_array( $row['settings'] ) ? $row['settings'] : array();
		$row['stats']    = is_array( $row['stats'] ) ? $row['stats'] : array();
		return $row;
	}

	/**
	 * Update run columns.
	 *
	 * @param int   $id     Run id.
	 * @param array $fields Columns; settings and stats are JSON-encoded.
	 */
	public static function update_run( $id, $fields ) {
		global $wpdb;
		foreach ( array( 'settings', 'stats' ) as $json ) {
			if ( isset( $fields[ $json ] ) && is_array( $fields[ $json ] ) ) {
				$fields[ $json ] = wp_json_encode( $fields[ $json ] );
			}
		}
		$wpdb->update( self::runs_table(), $fields, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Latest runs.
	 *
	 * @param int $limit Max rows.
	 * @return array[]
	 */
	public static function list_runs( $limit = 20 ) {
		global $wpdb;
		$table = self::runs_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, created_at, finished_at, user_id, source_name, status, stats FROM {$table} ORDER BY id DESC LIMIT %d", $limit ), ARRAY_A );
		foreach ( $rows as &$row ) {
			$row['id']    = (int) $row['id'];
			$row['stats'] = json_decode( (string) $row['stats'], true );
			$row['stats'] = is_array( $row['stats'] ) ? $row['stats'] : array();
		}
		return $rows;
	}

	/**
	 * Delete the items of a run (before re-planning).
	 *
	 * @param int $run_id Run id.
	 */
	public static function clear_items( $run_id ) {
		global $wpdb;
		$wpdb->delete( self::items_table(), array( 'run_id' => (int) $run_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Insert items in chunks.
	 *
	 * @param int   $run_id Run id.
	 * @param array $items  Items with line, identifier, product_id, field, old_value, new_value, state, message.
	 */
	public static function insert_items( $run_id, $items ) {
		global $wpdb;
		$table = self::items_table();
		foreach ( array_chunk( $items, 200 ) as $chunk ) {
			$placeholders = array();
			$values       = array();
			foreach ( $chunk as $item ) {
				$placeholders[] = '(%d, %d, %s, %d, %s, %s, %s, %s, %s)';
				array_push(
					$values,
					(int) $run_id,
					(int) $item['line'],
					substr( (string) $item['identifier'], 0, 191 ),
					(int) $item['product_id'],
					(string) $item['field'],
					null === $item['old_value'] ? '' : (string) $item['old_value'],
					null === $item['new_value'] ? '' : (string) $item['new_value'],
					(string) $item['state'],
					(string) $item['message']
				);
			}
			$sql = "INSERT INTO {$table} (run_id, line, identifier, product_id, field, old_value, new_value, state, message) VALUES " . implode( ', ', $placeholders );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- $sql only holds the table name and %d/%s placeholders built above.
			$wpdb->query( $wpdb->prepare( $sql, $values ) );
		}
	}

	/**
	 * Read items.
	 *
	 * @param int      $run_id Run id.
	 * @param string[] $states States to include, empty for all.
	 * @param int      $limit  Max rows, 0 for all.
	 * @param int      $offset Offset.
	 * @return array[]
	 */
	public static function get_items( $run_id, $states = array(), $limit = 0, $offset = 0 ) {
		global $wpdb;
		$table = self::items_table();
		$sql   = $wpdb->prepare( "SELECT * FROM {$table} WHERE run_id = %d", $run_id ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $states ) {
			$sql .= $wpdb->prepare( ' AND state IN (' . implode( ', ', array_fill( 0, count( $states ), '%s' ) ) . ')', $states ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		}
		$sql .= ' ORDER BY line ASC, id ASC';
		if ( $limit > 0 ) {
			$sql .= $wpdb->prepare( ' LIMIT %d OFFSET %d', $limit, $offset );
		}
		return $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- assembled from prepared parts.
	}

	/**
	 * Count items of a run.
	 *
	 * @param int      $run_id Run id.
	 * @param string[] $states States, empty for all.
	 * @return int
	 */
	public static function count_items( $run_id, $states = array() ) {
		global $wpdb;
		$table = self::items_table();
		$sql   = $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE run_id = %d", $run_id ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $states ) {
			$sql .= $wpdb->prepare( ' AND state IN (' . implode( ', ', array_fill( 0, count( $states ), '%s' ) ) . ')', $states ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		}
		return (int) $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Item counts per state.
	 *
	 * @param int $run_id Run id.
	 * @return array<string, int>
	 */
	public static function state_counts( $run_id ) {
		global $wpdb;
		$table = self::items_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT state, COUNT(*) AS n FROM {$table} WHERE run_id = %d GROUP BY state", $run_id ), ARRAY_A );
		$counts = array();
		foreach ( $rows as $row ) {
			$counts[ $row['state'] ] = (int) $row['n'];
		}
		return $counts;
	}

	/**
	 * Next product ids with items in a state.
	 *
	 * @param int    $run_id Run id.
	 * @param string $state  State.
	 * @param int    $limit  Max ids.
	 * @return int[]
	 */
	public static function next_products( $run_id, $state, $limit ) {
		global $wpdb;
		$table = self::items_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT product_id FROM {$table} WHERE run_id = %d AND state = %s ORDER BY product_id ASC LIMIT %d", $run_id, $state, $limit ) );
		return array_map( 'intval', $ids );
	}

	/**
	 * Items of one product in a run and state.
	 *
	 * @param int    $run_id     Run id.
	 * @param int    $product_id Product id.
	 * @param string $state      State.
	 * @return array[]
	 */
	public static function product_items( $run_id, $product_id, $state ) {
		global $wpdb;
		$table = self::items_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE run_id = %d AND product_id = %d AND state = %s ORDER BY id ASC", $run_id, $product_id, $state ), ARRAY_A );
	}

	/**
	 * Update one item.
	 *
	 * @param int   $id     Item id.
	 * @param array $fields Columns.
	 */
	public static function update_item( $id, $fields ) {
		global $wpdb;
		$wpdb->update( self::items_table(), $fields, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Is any run being applied or reverted right now?
	 *
	 * @return int Busy run id or 0.
	 */
	public static function busy_run() {
		global $wpdb;
		$table = self::runs_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( "SELECT id FROM {$table} WHERE status IN ('queued', 'running', 'reverting') ORDER BY id DESC LIMIT 1" );
	}

	/**
	 * The run that "Revert" applies to: the newest applied run with no applied run after it.
	 *
	 * @return int Run id or 0.
	 */
	public static function revertable_run() {
		global $wpdb;
		$table = self::runs_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( "SELECT id, status FROM {$table} WHERE status IN ('done', 'queued', 'running', 'reverting') ORDER BY id DESC LIMIT 1", ARRAY_A );
		return ( $row && 'done' === $row['status'] ) ? (int) $row['id'] : 0;
	}

	/**
	 * Keep the newest runs only. Applied runs that can still be reverted are kept.
	 */
	public static function prune() {
		global $wpdb;
		$runs  = self::runs_table();
		$items = self::items_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$old  = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$runs} ORDER BY id DESC LIMIT 1000 OFFSET %d", self::KEEP_RUNS ) );
		$keep = self::revertable_run();
		foreach ( $old as $id ) {
			if ( (int) $id === $keep ) {
				continue;
			}
			$wpdb->delete( $items, array( 'run_id' => (int) $id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->delete( $runs, array( 'id' => (int) $id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}
	}
}
