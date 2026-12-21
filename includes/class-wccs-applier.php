<?php
/**
 * Applies and reverts runs in batches through Action Scheduler.
 *
 * @package WC_CSV_Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Batch processor.
 */
final class WCCS_Applier {

	const HOOK  = 'wccs_process_batch';
	const GROUP = 'wc-csv-sync';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'process_batch' ), 10, 2 );
	}

	/**
	 * Products per batch.
	 *
	 * @return int
	 */
	public static function batch_size() {
		/**
		 * Filters how many products are saved per Action Scheduler action.
		 *
		 * @param int $size Default 25.
		 */
		return max( 1, (int) apply_filters( 'wccs_batch_size', 25 ) );
	}

	/**
	 * Queue a run for apply.
	 *
	 * @param int  $run_id Run id.
	 * @param bool $async  Use Action Scheduler (false runs everything now, for WP-CLI).
	 * @return true|WP_Error
	 */
	public static function start_apply( $run_id, $async = true ) {
		$run = WCCS_Store::get_run( $run_id );
		if ( ! $run || 'preview' !== $run['status'] ) {
			return new WP_Error( 'wccs_state', __( 'Only a previewed run can be applied.', 'wc-csv-sync' ) );
		}
		$busy = WCCS_Store::busy_run();
		if ( $busy ) {
			/* translators: %d: run id. */
			return new WP_Error( 'wccs_busy', sprintf( __( 'Run #%d is still being processed. Wait until it finishes.', 'wc-csv-sync' ), $busy ) );
		}
		WCCS_Store::update_run( $run_id, array( 'status' => 'queued' ) );
		return self::dispatch( $run_id, 'apply', $async );
	}

	/**
	 * Queue a run for revert.
	 *
	 * @param int  $run_id Run id.
	 * @param bool $async  Use Action Scheduler.
	 * @return true|WP_Error
	 */
	public static function start_revert( $run_id, $async = true ) {
		if ( WCCS_Store::revertable_run() !== (int) $run_id ) {
			return new WP_Error( 'wccs_not_revertable', __( 'Only the most recent applied run can be reverted. Revert newer runs first.', 'wc-csv-sync' ) );
		}
		WCCS_Store::update_run( $run_id, array( 'status' => 'reverting' ) );
		return self::dispatch( $run_id, 'revert', $async );
	}

	/**
	 * Schedule the first batch or run all batches inline.
	 *
	 * @param int    $run_id Run id.
	 * @param string $mode   apply or revert.
	 * @param bool   $async  Async.
	 * @return true
	 */
	private static function dispatch( $run_id, $mode, $async ) {
		if ( $async && function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK, array( (int) $run_id, $mode ), self::GROUP );
			return true;
		}
		$guard = 0;
		while ( self::process_batch( $run_id, $mode, false ) && $guard < 100000 ) {
			++$guard;
		}
		return true;
	}

	/**
	 * Process one batch.
	 *
	 * @param int    $run_id   Run id.
	 * @param string $mode     apply or revert.
	 * @param bool   $schedule Queue the next batch when more is left.
	 * @return bool True when more work remains.
	 */
	public static function process_batch( $run_id, $mode, $schedule = true ) {
		$run_id = (int) $run_id;
		$run    = WCCS_Store::get_run( $run_id );
		if ( ! $run ) {
			return false;
		}

		$revert = 'revert' === $mode;
		if ( ! $revert && 'queued' === $run['status'] ) {
			WCCS_Store::update_run( $run_id, array( 'status' => 'running' ) );
		}
		if ( ( $revert && 'reverting' !== $run['status'] ) || ( ! $revert && ! in_array( $run['status'], array( 'queued', 'running' ), true ) ) ) {
			return false;
		}

		$state = $revert ? 'applied' : 'change';
		$ids   = WCCS_Store::next_products( $run_id, $state, self::batch_size() );

		foreach ( $ids as $product_id ) {
			$items = WCCS_Store::product_items( $run_id, $product_id, $state );
			if ( $revert ) {
				self::revert_product( $product_id, $items );
			} else {
				self::apply_product( $product_id, $items, $run['settings'] );
			}
		}

		$more = (bool) WCCS_Store::next_products( $run_id, $state, 1 );
		if ( $more ) {
			if ( $schedule && function_exists( 'as_enqueue_async_action' ) ) {
				as_enqueue_async_action( self::HOOK, array( $run_id, $mode ), self::GROUP );
			}
			return true;
		}

		$stats           = $run['stats'];
		$stats['result'] = WCCS_Store::state_counts( $run_id );
		WCCS_Store::update_run(
			$run_id,
			array(
				'status'      => $revert ? 'reverted' : 'done',
				'finished_at' => current_time( 'mysql', true ),
				'stats'       => $stats,
			)
		);

		/**
		 * Fires when a run has been applied or reverted.
		 *
		 * @param int    $run_id Run id.
		 * @param string $mode   apply or revert.
		 */
		do_action( 'wccs_run_finished', $run_id, $mode );
		return false;
	}

	/**
	 * Apply the pending changes of one product. Current values are read again
	 * here and stored as old_value, so revert restores what was there at apply time.
	 *
	 * @param int   $product_id Product id.
	 * @param array $items      Items in state "change".
	 * @param array $settings   Run settings.
	 */
	private static function apply_product( $product_id, $items, $settings ) {
		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			foreach ( $items as $item ) {
				WCCS_Store::update_item(
					$item['id'],
					array(
						'state'   => 'failed',
						'message' => __( 'Product no longer exists', 'wc-csv-sync' ),
					)
				);
			}
			return;
		}

		$done = array();
		$skip = array();
		foreach ( $items as $item ) {
			$field   = $item['field'];
			$current = WCCS_Fields::get( $product, $field );
			$new     = (string) $item['new_value'];

			if ( WCCS_Fields::equals( $field, $current, $new ) ) {
				$skip[ $item['id'] ] = array(
					'state'     => 'unchanged',
					'old_value' => $current,
					'message'   => __( 'Already had this value at apply time', 'wc-csv-sync' ),
				);
				continue;
			}
			if ( 'stock_quantity' === $field && ! empty( $settings['only_lower_stock'] ) && '' !== $current && (int) $new >= (int) $current ) {
				$skip[ $item['id'] ] = array(
					'state'     => 'skipped',
					'old_value' => $current,
					'message'   => __( 'Stock dropped below the file value before apply', 'wc-csv-sync' ),
				);
				continue;
			}
			if ( 'sale_price' === $field && '' !== $new ) {
				$regular = WCCS_Fields::get( $product, 'regular_price' );
				if ( '' === $regular || (float) $new >= (float) $regular ) {
					$skip[ $item['id'] ] = array(
						'state'     => 'skipped',
						'old_value' => $current,
						'message'   => __( 'Sale price is not lower than the regular price', 'wc-csv-sync' ),
					);
					continue;
				}
			}

			WCCS_Fields::set( $product, $field, $new );
			$done[ $item['id'] ] = $current;
		}

		$error = '';
		if ( $done ) {
			try {
				$product->save();
			} catch ( Exception $e ) {
				$error = $e->getMessage();
			}
		}

		foreach ( $done as $item_id => $old ) {
			WCCS_Store::update_item(
				$item_id,
				'' === $error
					? array(
						'state'     => 'applied',
						'old_value' => $old,
					)
					: array(
						'state'     => 'failed',
						'old_value' => $old,
						'message'   => $error,
					)
			);
		}
		foreach ( $skip as $item_id => $fields ) {
			WCCS_Store::update_item( $item_id, $fields );
		}
	}

	/**
	 * Put back the previous values of one product, unless something else changed them since.
	 *
	 * @param int   $product_id Product id.
	 * @param array $items      Items in state "applied".
	 */
	private static function revert_product( $product_id, $items ) {
		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			foreach ( $items as $item ) {
				WCCS_Store::update_item(
					$item['id'],
					array(
						'state'   => 'revert_failed',
						'message' => __( 'Product no longer exists', 'wc-csv-sync' ),
					)
				);
			}
			return;
		}

		$done      = array();
		$conflicts = array();
		foreach ( $items as $item ) {
			$current = WCCS_Fields::get( $product, $item['field'] );
			if ( ! WCCS_Fields::equals( $item['field'], $current, (string) $item['new_value'] ) ) {
				/* translators: %s: current value. */
				$conflicts[ $item['id'] ] = sprintf( __( 'Changed after the run (now "%s"); left as is', 'wc-csv-sync' ), $current );
				continue;
			}
			WCCS_Fields::set( $product, $item['field'], (string) $item['old_value'] );
			$done[] = $item['id'];
		}

		$error = '';
		if ( $done ) {
			try {
				$product->save();
			} catch ( Exception $e ) {
				$error = $e->getMessage();
			}
		}
		foreach ( $done as $item_id ) {
			WCCS_Store::update_item(
				$item_id,
				'' === $error ? array( 'state' => 'reverted' ) : array(
					'state'   => 'revert_failed',
					'message' => $error,
				)
			);
		}
		foreach ( $conflicts as $item_id => $message ) {
			WCCS_Store::update_item(
				$item_id,
				array(
					'state'   => 'conflict',
					'message' => $message,
				)
			);
		}
	}
}
