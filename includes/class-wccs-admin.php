<?php
/**
 * Admin screen: WooCommerce > CSV Sync.
 *
 * @package WC_CSV_Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Upload, mapping, preview, apply, report and revert.
 */
final class WCCS_Admin {

	const PAGE     = 'wc-csv-sync';
	const PER_PAGE = 100;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_post_wccs_upload', array( __CLASS__, 'handle_upload' ) );
		add_action( 'admin_post_wccs_preview', array( __CLASS__, 'handle_preview' ) );
		add_action( 'admin_post_wccs_apply', array( __CLASS__, 'handle_apply' ) );
		add_action( 'admin_post_wccs_revert', array( __CLASS__, 'handle_revert' ) );
		add_action( 'admin_post_wccs_report', array( __CLASS__, 'handle_report' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( WCCS_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Menu entry.
	 */
	public static function menu() {
		add_submenu_page( 'woocommerce', __( 'CSV Sync', 'wc-csv-sync' ), __( 'CSV Sync', 'wc-csv-sync' ), 'manage_woocommerce', self::PAGE, array( __CLASS__, 'render' ) );
	}

	/**
	 * Plugins screen link.
	 *
	 * @param string[] $links Links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Open', 'wc-csv-sync' ) . '</a>' );
		return $links;
	}

	/**
	 * Page URL.
	 *
	 * @param array $args Query args.
	 * @return string
	 */
	public static function url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Stop unless the user may manage the store.
	 */
	private static function require_cap() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'wc-csv-sync' ), 403 );
		}
	}

	/**
	 * Store a notice for the next page load.
	 *
	 * @param string $type    success, error, warning or info.
	 * @param string $message Text.
	 */
	private static function notice( $type, $message ) {
		set_transient( 'wccs_notice_' . get_current_user_id(), array( $type, $message ), 120 );
	}

	/**
	 * Redirect and exit.
	 *
	 * @param array $args Query args.
	 */
	private static function back( $args = array() ) {
		wp_safe_redirect( self::url( $args ) );
		exit;
	}

	/**
	 * Run id from the request.
	 *
	 * @return int
	 */
	private static function request_run_id() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- read-only id; each handler verifies its own nonce.
		return isset( $_REQUEST['run'] ) ? absint( wp_unslash( $_REQUEST['run'] ) ) : 0;
	}

	/**
	 * Upload or paste a CSV.
	 */
	public static function handle_upload() {
		self::require_cap();
		check_admin_referer( 'wccs_upload' );

		$bytes = '';
		$name  = '';
		if ( isset( $_FILES['wccs_file']['error'], $_FILES['wccs_file']['tmp_name'] ) && UPLOAD_ERR_OK === (int) $_FILES['wccs_file']['error'] ) {
			// $_FILES is not slashed by WordPress; unslashing would break Windows temp paths. The path is only checked with is_uploaded_file() and read.
			$tmp  = (string) $_FILES['wccs_file']['tmp_name']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
			$name = isset( $_FILES['wccs_file']['name'] ) ? sanitize_file_name( (string) $_FILES['wccs_file']['name'] ) : 'upload.csv'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash
			$size = isset( $_FILES['wccs_file']['size'] ) ? (int) $_FILES['wccs_file']['size'] : 0;
			$ext  = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
			if ( ! in_array( $ext, array( 'csv', 'txt', 'tsv' ), true ) ) {
				self::notice( 'error', __( 'Upload a .csv, .tsv or .txt file. Save spreadsheets as CSV first.', 'wc-csv-sync' ) );
				self::back();
			}
			if ( $size > wp_max_upload_size() || ! is_uploaded_file( $tmp ) ) {
				self::notice( 'error', __( 'The file could not be read or is too large.', 'wc-csv-sync' ) );
				self::back();
			}
			$bytes = (string) file_get_contents( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local upload.
		} elseif ( isset( $_POST['wccs_paste'] ) ) {
			// Raw CSV text: it is parsed as data and every value is escaped on output.
			$bytes = (string) wp_unslash( $_POST['wccs_paste'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$name  = __( 'pasted text', 'wc-csv-sync' );
		}

		if ( '' === trim( $bytes ) ) {
			self::notice( 'error', __( 'Choose a file or paste the CSV contents.', 'wc-csv-sync' ) );
			self::back();
		}

		$decoded = WCCS_Parser::decode( $bytes );
		$parsed  = WCCS_Parser::parse( $decoded['text'] );
		if ( count( $parsed['header'] ) < 2 || ! $parsed['rows'] ) {
			self::notice( 'error', __( 'The CSV needs a header row, at least two columns and one data row.', 'wc-csv-sync' ) );
			self::back();
		}

		$settings              = array_merge( WCCS_Planner::default_settings(), WCCS_Planner::guess_mapping( $parsed['header'] ) );
		$settings['encoding']  = $decoded['encoding'];
		$settings['delimiter'] = $parsed['delimiter'];
		$settings['header']    = $parsed['header'];

		$run_id = WCCS_Store::create_run( $name, $decoded['text'], $settings );
		self::back(
			array(
				'run'  => $run_id,
				'step' => 'map',
			)
		);
	}

	/**
	 * Save the mapping and build the preview.
	 */
	public static function handle_preview() {
		self::require_cap();
		$run_id = self::request_run_id();
		check_admin_referer( 'wccs_preview_' . $run_id );

		$run = WCCS_Store::get_run( $run_id, true );
		if ( ! $run || ! in_array( $run['status'], array( 'draft', 'preview' ), true ) ) {
			self::notice( 'error', __( 'This run can no longer be changed.', 'wc-csv-sync' ) );
			self::back( array( 'run' => $run_id ) );
		}
		$settings = wp_parse_args( $run['settings'], WCCS_Planner::default_settings() );

		$delimiter = isset( $_POST['delimiter'] ) ? sanitize_text_field( wp_unslash( $_POST['delimiter'] ) ) : 'auto';
		$delimiter = 'tab' === $delimiter ? "\t" : $delimiter;
		if ( in_array( $delimiter, WCCS_Parser::DELIMITERS, true ) && $delimiter !== $settings['delimiter'] ) {
			$parsed                = WCCS_Parser::parse( (string) $run['source'], $delimiter );
			$settings              = array_merge( $settings, WCCS_Planner::guess_mapping( $parsed['header'] ) );
			$settings['delimiter'] = $delimiter;
			$settings['header']    = $parsed['header'];
			WCCS_Store::update_run( $run_id, array( 'settings' => $settings ) );
			self::notice( 'info', __( 'Separator changed. Check the column mapping again.', 'wc-csv-sync' ) );
			self::back(
				array(
					'run'  => $run_id,
					'step' => 'map',
				)
			);
		}

		$columns = count( (array) $settings['header'] );
		$col     = static function ( $value ) use ( $columns ) {
			$value = (int) $value;
			return ( $value >= 0 && $value < $columns ) ? $value : -1;
		};

		$settings['match']     = ( isset( $_POST['match'] ) && 'gtin' === $_POST['match'] ) ? 'gtin' : 'sku';
		$settings['id_column'] = isset( $_POST['id_column'] ) ? $col( intval( wp_unslash( $_POST['id_column'] ) ) ) : -1;

		$posted_columns = isset( $_POST['columns'] ) && is_array( $_POST['columns'] ) ? wp_unslash( $_POST['columns'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cast to int below.
		$posted_fields  = isset( $_POST['fields'] ) && is_array( $_POST['fields'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['fields'] ) ) : array();
		$fields         = array();
		foreach ( array_keys( WCCS_Fields::all() ) as $field ) {
			$settings['columns'][ $field ] = isset( $posted_columns[ $field ] ) ? $col( $posted_columns[ $field ] ) : -1;
			if ( in_array( $field, $posted_fields, true ) && $settings['columns'][ $field ] >= 0 ) {
				$fields[] = $field;
			}
		}
		$settings['fields']           = $fields;
		$settings['only_lower_stock'] = ! empty( $_POST['only_lower_stock'] );
		$settings['ignore_empty']     = ! empty( $_POST['ignore_empty'] );
		$settings['exclude_cats']     = isset( $_POST['exclude_cats'] ) && is_array( $_POST['exclude_cats'] ) ? array_values( array_filter( array_map( 'absint', wp_unslash( $_POST['exclude_cats'] ) ) ) ) : array();
		$settings['clear_sale_cats']  = isset( $_POST['clear_sale_cats'] ) && is_array( $_POST['clear_sale_cats'] ) ? array_values( array_filter( array_map( 'absint', wp_unslash( $_POST['clear_sale_cats'] ) ) ) ) : array();
		$decimal                      = isset( $_POST['decimal'] ) ? sanitize_key( wp_unslash( $_POST['decimal'] ) ) : 'auto';
		$settings['decimal']          = in_array( $decimal, array( 'auto', 'comma', 'dot' ), true ) ? $decimal : 'auto';
		$settings['gtin_meta']        = isset( $_POST['gtin_meta'] ) ? sanitize_text_field( wp_unslash( $_POST['gtin_meta'] ) ) : '';
		update_option( 'wccs_gtin_meta', $settings['gtin_meta'], false );

		WCCS_Store::update_run( $run_id, array( 'settings' => $settings ) );
		$stats = WCCS_Planner::build( $run_id );
		if ( is_wp_error( $stats ) ) {
			self::notice( 'error', $stats->get_error_message() );
			self::back(
				array(
					'run'  => $run_id,
					'step' => 'map',
				)
			);
		}
		self::back( array( 'run' => $run_id ) );
	}

	/**
	 * Apply a previewed run.
	 */
	public static function handle_apply() {
		self::require_cap();
		$run_id = self::request_run_id();
		check_admin_referer( 'wccs_apply_' . $run_id );
		$result = WCCS_Applier::start_apply( $run_id );
		if ( is_wp_error( $result ) ) {
			self::notice( 'error', $result->get_error_message() );
		} else {
			self::notice( 'success', __( 'Changes queued. They are applied in the background in small batches.', 'wc-csv-sync' ) );
		}
		self::back( array( 'run' => $run_id ) );
	}

	/**
	 * Revert the last applied run.
	 */
	public static function handle_revert() {
		self::require_cap();
		$run_id = self::request_run_id();
		check_admin_referer( 'wccs_revert_' . $run_id );
		$result = WCCS_Applier::start_revert( $run_id );
		if ( is_wp_error( $result ) ) {
			self::notice( 'error', $result->get_error_message() );
		} else {
			self::notice( 'success', __( 'Revert queued.', 'wc-csv-sync' ) );
		}
		self::back( array( 'run' => $run_id ) );
	}

	/**
	 * Download the CSV report.
	 */
	public static function handle_report() {
		self::require_cap();
		$run_id = self::request_run_id();
		check_admin_referer( 'wccs_report_' . $run_id );
		if ( ! WCCS_Store::get_run( $run_id ) ) {
			wp_die( esc_html__( 'Run not found.', 'wc-csv-sync' ), 404 );
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="csv-sync-run-' . $run_id . '.csv"' );
		header( 'X-Content-Type-Options: nosniff' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		WCCS_Report::write( $run_id, $out );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	/**
	 * Page router.
	 */
	public static function render() {
		self::require_cap();
		echo '<div class="wrap wccs">';
		echo '<h1>' . esc_html__( 'CSV Sync', 'wc-csv-sync' ) . '</h1>';
		self::print_styles();

		$notice = get_transient( 'wccs_notice_' . get_current_user_id() );
		if ( is_array( $notice ) ) {
			delete_transient( 'wccs_notice_' . get_current_user_id() );
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $notice[0] ), esc_html( $notice[1] ) );
		}

		$run_id = self::request_run_id();
		$run    = $run_id ? WCCS_Store::get_run( $run_id ) : null;
		if ( $run ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- view switch only.
			$step = isset( $_GET['step'] ) ? sanitize_key( wp_unslash( $_GET['step'] ) ) : '';
			echo '<p><a href="' . esc_url( self::url() ) . '">&larr; ' . esc_html__( 'All runs', 'wc-csv-sync' ) . '</a></p>';
			if ( 'draft' === $run['status'] || ( 'preview' === $run['status'] && 'map' === $step ) ) {
				self::render_mapping( $run );
			} else {
				self::render_run( $run );
			}
		} else {
			self::render_start();
		}
		echo '</div>';
	}

	/**
	 * Small inline stylesheet for the tables.
	 */
	private static function print_styles() {
		echo '<style>.wccs .wccs-cards{display:flex;flex-wrap:wrap;gap:8px;margin:12px 0}.wccs .wccs-card{background:#fff;border:1px solid #c3c4c7;border-radius:4px;padding:8px 12px;min-width:110px}.wccs .wccs-card strong{display:block;font-size:20px;line-height:1.3}.wccs .wccs-state{display:inline-block;padding:1px 6px;border-radius:3px;background:#f0f0f1}.wccs .wccs-state-change,.wccs .wccs-state-applied,.wccs .wccs-state-reverted{background:#d7f0db}.wccs .wccs-state-invalid,.wccs .wccs-state-failed,.wccs .wccs-state-revert_failed,.wccs .wccs-state-ambiguous{background:#fbe0e0}.wccs .wccs-state-not_found,.wccs .wccs-state-duplicate,.wccs .wccs-state-conflict,.wccs .wccs-state-skipped,.wccs .wccs-state-excluded{background:#fcf0d0}.wccs .wccs-sample{max-width:100%;overflow:auto}.wccs td.wccs-num{font-variant-numeric:tabular-nums}.wccs .wccs-old{color:#646970;text-decoration:line-through}</style>';
	}

	/**
	 * Start screen: upload form and recent runs.
	 */
	private static function render_start() {
		?>
		<p><?php esc_html_e( 'Update prices, stock and status of existing products from a CSV. Nothing changes until you review the preview and press Apply. Products are never created.', 'wc-csv-sync' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
			<input type="hidden" name="action" value="wccs_upload">
			<?php wp_nonce_field( 'wccs_upload' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="wccs_file"><?php esc_html_e( 'CSV file', 'wc-csv-sync' ); ?></label></th>
					<td>
						<input type="file" name="wccs_file" id="wccs_file" accept=".csv,.tsv,.txt,text/csv">
						<p class="description">
							<?php
							/* translators: %s: maximum upload size. */
							echo esc_html( sprintf( __( 'UTF-8, UTF-8 with BOM or Windows-1252 (Excel "CSV"). Separator ; , or tab is detected. Maximum %s.', 'wc-csv-sync' ), size_format( wp_max_upload_size() ) ) );
							?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="wccs_paste"><?php esc_html_e( 'Or paste', 'wc-csv-sync' ); ?></label></th>
					<td><textarea name="wccs_paste" id="wccs_paste" rows="6" class="large-text code" placeholder="SKU;PVP;Stock"></textarea></td>
				</tr>
			</table>
			<?php submit_button( __( 'Continue to column mapping', 'wc-csv-sync' ) ); ?>
		</form>
		<?php
		$runs = WCCS_Store::list_runs( 20 );
		if ( ! $runs ) {
			return;
		}
		$revertable = WCCS_Store::revertable_run();
		echo '<h2>' . esc_html__( 'Recent runs', 'wc-csv-sync' ) . '</h2>';
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( '#', __( 'Date', 'wc-csv-sync' ), __( 'Source', 'wc-csv-sync' ), __( 'Status', 'wc-csv-sync' ), __( 'Rows', 'wc-csv-sync' ), __( 'Changes', 'wc-csv-sync' ), __( 'Not found', 'wc-csv-sync' ), '' ) as $title ) {
			echo '<th>' . esc_html( $title ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $runs as $run ) {
			$stats = $run['stats'];
			echo '<tr>';
			echo '<td>' . (int) $run['id'] . '</td>';
			echo '<td>' . esc_html( get_date_from_gmt( $run['created_at'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ) . '</td>';
			echo '<td>' . esc_html( $run['source_name'] ) . '</td>';
			echo '<td>' . esc_html( self::run_status_label( $run['status'] ) ) . ( $revertable === $run['id'] ? ' <em>(' . esc_html__( 'can be reverted', 'wc-csv-sync' ) . ')</em>' : '' ) . '</td>';
			echo '<td class="wccs-num">' . esc_html( isset( $stats['rows'] ) ? (string) $stats['rows'] : '' ) . '</td>';
			echo '<td class="wccs-num">' . esc_html( isset( $stats['change'] ) ? (string) $stats['change'] : '' ) . '</td>';
			echo '<td class="wccs-num">' . esc_html( isset( $stats['not_found'] ) ? (string) $stats['not_found'] : '' ) . '</td>';
			echo '<td><a href="' . esc_url( self::url( array( 'run' => $run['id'] ) ) ) . '">' . esc_html__( 'Open', 'wc-csv-sync' ) . '</a></td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Run status labels.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	private static function run_status_label( $status ) {
		$labels = array(
			'draft'     => __( 'Mapping', 'wc-csv-sync' ),
			'preview'   => __( 'Preview', 'wc-csv-sync' ),
			'queued'    => __( 'Queued', 'wc-csv-sync' ),
			'running'   => __( 'Applying', 'wc-csv-sync' ),
			'done'      => __( 'Applied', 'wc-csv-sync' ),
			'reverting' => __( 'Reverting', 'wc-csv-sync' ),
			'reverted'  => __( 'Reverted', 'wc-csv-sync' ),
		);
		return isset( $labels[ $status ] ) ? $labels[ $status ] : $status;
	}

	/**
	 * Column select.
	 *
	 * @param string   $name     Field name.
	 * @param string[] $header   Header.
	 * @param int      $selected Selected index.
	 * @param string   $id       Element id.
	 */
	private static function column_select( $name, $header, $selected, $id ) {
		echo '<select name="' . esc_attr( $name ) . '" id="' . esc_attr( $id ) . '">';
		echo '<option value="-1">' . esc_html__( '(not in file)', 'wc-csv-sync' ) . '</option>';
		foreach ( $header as $i => $title ) {
			echo '<option value="' . (int) $i . '"' . selected( (int) $selected, (int) $i, false ) . '>' . esc_html( $title ) . '</option>';
		}
		echo '</select>';
	}

	/**
	 * Product category multi-select.
	 *
	 * @param string $name     Field name.
	 * @param int[]  $selected Selected ids.
	 * @param string $id       Element id.
	 */
	private static function category_select( $name, $selected, $id ) {
		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'orderby'    => 'name',
			)
		);
		if ( is_wp_error( $terms ) ) {
			$terms = array();
		}
		$by_parent = array();
		foreach ( $terms as $term ) {
			$by_parent[ (int) $term->parent ][] = $term;
		}
		echo '<select name="' . esc_attr( $name ) . '[]" id="' . esc_attr( $id ) . '" multiple size="6" style="min-width:280px">';
		$walk = static function ( $parent_id, $depth ) use ( &$walk, $by_parent, $selected ) {
			if ( empty( $by_parent[ $parent_id ] ) ) {
				return;
			}
			foreach ( $by_parent[ $parent_id ] as $term ) {
				$is = in_array( (int) $term->term_id, array_map( 'intval', (array) $selected ), true );
				echo '<option value="' . (int) $term->term_id . '"' . ( $is ? ' selected' : '' ) . '>' . esc_html( str_repeat( '— ', $depth ) . $term->name ) . '</option>';
				$walk( (int) $term->term_id, $depth + 1 );
			}
		};
		$walk( 0, 0 );
		echo '</select>';
	}

	/**
	 * Mapping form.
	 *
	 * @param array $run Run.
	 */
	private static function render_mapping( $run ) {
		$settings = wp_parse_args( $run['settings'], WCCS_Planner::default_settings() );
		$header   = (array) $settings['header'];
		$full     = WCCS_Store::get_run( $run['id'], true );
		$parsed   = WCCS_Parser::parse( (string) $full['source'], $settings['delimiter'] );
		$sample   = array_slice( $parsed['rows'], 0, 5 );
		$names    = array(
			';'  => __( 'semicolon', 'wc-csv-sync' ),
			','  => __( 'comma', 'wc-csv-sync' ),
			"\t" => __( 'tab', 'wc-csv-sync' ),
			'|'  => __( 'pipe', 'wc-csv-sync' ),
		);
		?>
		<h2>
			<?php
			/* translators: 1: run id, 2: file name. */
			echo esc_html( sprintf( __( 'Run #%1$d: %2$s', 'wc-csv-sync' ), $run['id'], $run['source_name'] ) );
			?>
		</h2>
		<p>
			<?php
			/* translators: 1: encoding, 2: separator name, 3: number of data rows, 4: number of columns. */
			echo esc_html( sprintf( __( 'Encoding: %1$s. Separator: %2$s. %3$d data rows, %4$d columns.', 'wc-csv-sync' ), isset( $settings['encoding'] ) ? $settings['encoding'] : '', isset( $names[ $settings['delimiter'] ] ) ? $names[ $settings['delimiter'] ] : $settings['delimiter'], count( $parsed['rows'] ), count( $header ) ) );
			?>
		</p>
		<div class="wccs-sample">
			<table class="widefat striped">
				<thead><tr>
					<?php foreach ( $header as $title ) : ?>
						<th><?php echo esc_html( $title ); ?></th>
					<?php endforeach; ?>
				</tr></thead>
				<tbody>
					<?php foreach ( $sample as $row ) : ?>
						<tr>
							<?php foreach ( array_keys( $header ) as $i ) : ?>
								<td><?php echo esc_html( isset( $row['cells'][ $i ] ) ? $row['cells'][ $i ] : '' ); ?></td>
							<?php endforeach; ?>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="wccs_preview">
			<input type="hidden" name="run" value="<?php echo (int) $run['id']; ?>">
			<?php wp_nonce_field( 'wccs_preview_' . $run['id'] ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Separator', 'wc-csv-sync' ); ?></th>
					<td>
						<select name="delimiter">
							<?php foreach ( $names as $char => $label ) : ?>
								<option value="<?php echo esc_attr( "\t" === $char ? 'tab' : $char ); ?>" <?php selected( $settings['delimiter'], $char ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="wccs_id_column"><?php esc_html_e( 'Find products by', 'wc-csv-sync' ); ?></label></th>
					<td>
						<select name="match">
							<option value="sku" <?php selected( $settings['match'], 'sku' ); ?>><?php esc_html_e( 'SKU', 'wc-csv-sync' ); ?></option>
							<option value="gtin" <?php selected( $settings['match'], 'gtin' ); ?>><?php esc_html_e( 'EAN / GTIN / UPC / ISBN', 'wc-csv-sync' ); ?></option>
						</select>
						<?php esc_html_e( 'in column', 'wc-csv-sync' ); ?>
						<?php self::column_select( 'id_column', $header, (int) $settings['id_column'], 'wccs_id_column' ); ?>
						<p class="description">
							<?php
							if ( WCCS_Planner::has_global_unique_id() ) {
								esc_html_e( 'EAN/GTIN is looked up in the WooCommerce "GTIN, UPC, EAN or ISBN" field first, then in the meta key below.', 'wc-csv-sync' );
							} else {
								esc_html_e( 'EAN/GTIN is looked up in the meta key below.', 'wc-csv-sync' );
							}
							?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="wccs_gtin_meta"><?php esc_html_e( 'Barcode meta key', 'wc-csv-sync' ); ?></label></th>
					<td><input type="text" name="gtin_meta" id="wccs_gtin_meta" value="<?php echo esc_attr( $settings['gtin_meta'] ); ?>" class="regular-text code" placeholder="_barcode"></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Fields', 'wc-csv-sync' ); ?></th>
					<td>
						<table>
							<thead><tr><th><?php esc_html_e( 'May change', 'wc-csv-sync' ); ?></th><th><?php esc_html_e( 'Column', 'wc-csv-sync' ); ?></th></tr></thead>
							<tbody>
							<?php foreach ( WCCS_Fields::all() as $field => $label ) : ?>
								<tr>
									<td><label><input type="checkbox" name="fields[]" value="<?php echo esc_attr( $field ); ?>" <?php checked( in_array( $field, (array) $settings['fields'], true ) ); ?>> <?php echo esc_html( $label ); ?></label></td>
									<td><?php self::column_select( 'columns[' . $field . ']', $header, isset( $settings['columns'][ $field ] ) ? (int) $settings['columns'][ $field ] : -1, 'wccs_col_' . $field ); ?></td>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Options', 'wc-csv-sync' ); ?></th>
					<td>
						<label><input type="checkbox" name="only_lower_stock" value="1" <?php checked( ! empty( $settings['only_lower_stock'] ) ); ?>> <?php esc_html_e( 'Only lower stock (never raise the quantity)', 'wc-csv-sync' ); ?></label><br>
						<label><input type="checkbox" name="ignore_empty" value="1" <?php checked( ! empty( $settings['ignore_empty'] ) ); ?>> <?php esc_html_e( 'Ignore empty cells (when off, an empty sale price removes the sale)', 'wc-csv-sync' ); ?></label><br>
						<label for="wccs_decimal"><?php esc_html_e( 'Decimal separator', 'wc-csv-sync' ); ?></label>
						<select name="decimal" id="wccs_decimal">
							<option value="auto" <?php selected( $settings['decimal'], 'auto' ); ?>><?php esc_html_e( 'Detect (12,50 and 12.50 both mean twelve and a half)', 'wc-csv-sync' ); ?></option>
							<option value="comma" <?php selected( $settings['decimal'], 'comma' ); ?>><?php esc_html_e( 'Comma (1.234,50)', 'wc-csv-sync' ); ?></option>
							<option value="dot" <?php selected( $settings['decimal'], 'dot' ); ?>><?php esc_html_e( 'Dot (1,234.50)', 'wc-csv-sync' ); ?></option>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="wccs_exclude_cats"><?php esc_html_e( 'Do not touch products in', 'wc-csv-sync' ); ?></label></th>
					<td><?php self::category_select( 'exclude_cats', (array) $settings['exclude_cats'], 'wccs_exclude_cats' ); ?><p class="description"><?php esc_html_e( 'Subcategories are included. Ctrl/Cmd+click to select several.', 'wc-csv-sync' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><label for="wccs_clear_sale_cats"><?php esc_html_e( 'Remove the sale price in', 'wc-csv-sync' ); ?></label></th>
					<td><?php self::category_select( 'clear_sale_cats', (array) $settings['clear_sale_cats'], 'wccs_clear_sale_cats' ); ?><p class="description"><?php esc_html_e( 'For products sold at a fixed price, such as books in some countries. Only products listed in the file are changed.', 'wc-csv-sync' ); ?></p></td>
				</tr>
			</table>
			<?php submit_button( __( 'Build preview', 'wc-csv-sync' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Preview or result of a run.
	 *
	 * @param array $run Run.
	 */
	private static function render_run( $run ) {
		$run_id = (int) $run['id'];
		$counts = WCCS_Store::state_counts( $run_id );
		$stats  = $run['stats'];
		$labels = WCCS_Report::states();

		/* translators: 1: run id, 2: file name, 3: status. */
		echo '<h2>' . esc_html( sprintf( __( 'Run #%1$d: %2$s (%3$s)', 'wc-csv-sync' ), $run_id, $run['source_name'], self::run_status_label( $run['status'] ) ) ) . '</h2>';

		$cards = array(
			__( 'Rows', 'wc-csv-sync' )               => isset( $stats['rows'] ) ? (int) $stats['rows'] : 0,
			__( 'Products found', 'wc-csv-sync' )     => isset( $stats['matched'] ) ? (int) $stats['matched'] : 0,
			__( 'Products to change', 'wc-csv-sync' ) => isset( $stats['products'] ) ? (int) $stats['products'] : 0,
		);
		foreach ( $labels as $state => $label ) {
			if ( ! empty( $counts[ $state ] ) ) {
				$cards[ $label ] = (int) $counts[ $state ];
			}
		}
		echo '<div class="wccs-cards">';
		foreach ( $cards as $label => $value ) {
			echo '<div class="wccs-card"><strong>' . esc_html( number_format_i18n( $value ) ) . '</strong>' . esc_html( $label ) . '</div>';
		}
		echo '</div>';

		$report_url = wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'wccs_report',
					'run'    => $run_id,
				),
				admin_url( 'admin-post.php' )
			),
			'wccs_report_' . $run_id
		);
		echo '<p>';
		if ( 'preview' === $run['status'] ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline">';
			echo '<input type="hidden" name="action" value="wccs_apply"><input type="hidden" name="run" value="' . (int) $run_id . '">';
			wp_nonce_field( 'wccs_apply_' . $run_id );
			$pending = isset( $counts['change'] ) ? (int) $counts['change'] : 0;
			/* translators: %d: number of field changes. */
			echo '<button type="submit" class="button button-primary"' . disabled( 0 === $pending, true, false ) . '>' . esc_html( sprintf( _n( 'Apply %d change', 'Apply %d changes', $pending, 'wc-csv-sync' ), $pending ) ) . '</button> ';
			echo '</form>';
			echo '<a class="button" href="' . esc_url(
				self::url(
					array(
						'run'  => $run_id,
						'step' => 'map',
					)
				)
			) . '">' . esc_html__( 'Change mapping', 'wc-csv-sync' ) . '</a> ';
		}
		echo '<a class="button" href="' . esc_url( $report_url ) . '">' . esc_html__( 'Download report (CSV)', 'wc-csv-sync' ) . '</a> ';
		if ( 'done' === $run['status'] && WCCS_Store::revertable_run() === $run_id ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline" onsubmit="return confirm(this.dataset.confirm)" data-confirm="' . esc_attr__( 'Put back the previous values of every product changed by this run?', 'wc-csv-sync' ) . '">';
			echo '<input type="hidden" name="action" value="wccs_revert"><input type="hidden" name="run" value="' . (int) $run_id . '">';
			wp_nonce_field( 'wccs_revert_' . $run_id );
			echo '<button type="submit" class="button">' . esc_html__( 'Revert this run', 'wc-csv-sync' ) . '</button>';
			echo '</form>';
		}
		echo '</p>';

		if ( in_array( $run['status'], array( 'queued', 'running', 'reverting' ), true ) ) {
			$left = WCCS_Store::count_items( $run_id, array( 'reverting' === $run['status'] ? 'applied' : 'change' ) );
			/* translators: %d: number of field changes still pending. */
			echo '<div class="notice notice-info inline"><p>' . esc_html( sprintf( __( 'Processing in the background: %d changes left. This page reloads every 10 seconds.', 'wc-csv-sync' ), $left ) ) . '</p></div>';
			echo '<script>setTimeout(function(){window.location.reload();},10000);</script>';
		}
		if ( 'done' === $run['status'] && WCCS_Store::revertable_run() !== $run_id ) {
			echo '<p class="description">' . esc_html__( 'A newer run has been applied after this one. Revert that one first to revert this run.', 'wc-csv-sync' ) . '</p>';
		}

		self::render_items( $run_id, $counts, $labels );
	}

	/**
	 * Item table with state filter and pagination.
	 *
	 * @param int   $run_id Run id.
	 * @param array $counts State counts.
	 * @param array $labels State labels.
	 */
	private static function render_items( $run_id, $counts, $labels ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- view filters only.
		$filter = isset( $_GET['state'] ) ? sanitize_key( wp_unslash( $_GET['state'] ) ) : '';
		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		// phpcs:enable
		if ( '' === $filter ) {
			$filter = ! empty( $counts['change'] ) ? 'change' : 'all';
		}
		$states = 'all' === $filter ? array() : array( $filter );
		$total  = WCCS_Store::count_items( $run_id, $states );
		$items  = WCCS_Store::get_items( $run_id, $states, self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE );
		$fields = WCCS_Fields::all();

		echo '<ul class="subsubsub">';
		$links = array( 'all' => __( 'All', 'wc-csv-sync' ) . ' (' . array_sum( $counts ) . ')' );
		foreach ( $labels as $state => $label ) {
			if ( ! empty( $counts[ $state ] ) ) {
				$links[ $state ] = $label . ' (' . (int) $counts[ $state ] . ')';
			}
		}
		$parts = array();
		foreach ( $links as $state => $text ) {
			$parts[] = '<li><a href="' . esc_url(
				self::url(
					array(
						'run'   => $run_id,
						'state' => $state,
					)
				)
			) . '"' . ( $state === $filter ? ' class="current"' : '' ) . '>' . esc_html( $text ) . '</a></li>';
		}
		echo implode( ' | ', $parts ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		echo '</ul><br class="clear">';

		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Line', 'wc-csv-sync' ), __( 'Identifier', 'wc-csv-sync' ), __( 'Product', 'wc-csv-sync' ), __( 'Field', 'wc-csv-sync' ), __( 'Current', 'wc-csv-sync' ), __( 'New', 'wc-csv-sync' ), __( 'Result', 'wc-csv-sync' ), __( 'Note', 'wc-csv-sync' ) ) as $title ) {
			echo '<th>' . esc_html( $title ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $items ) {
			echo '<tr><td colspan="8">' . esc_html__( 'Nothing here.', 'wc-csv-sync' ) . '</td></tr>';
		}
		foreach ( $items as $item ) {
			$pid     = (int) $item['product_id'];
			$product = $pid ? wc_get_product( $pid ) : null;
			$name    = '';
			if ( $product ) {
				$edit_id = $product->is_type( 'variation' ) ? $product->get_parent_id() : $pid;
				$name    = '<a href="' . esc_url( (string) get_edit_post_link( $edit_id ) ) . '">' . esc_html( wp_strip_all_tags( $product->get_name() ) ) . '</a>';
			}
			echo '<tr>';
			echo '<td class="wccs-num">' . (int) $item['line'] . '</td>';
			echo '<td><code>' . esc_html( $item['identifier'] ) . '</code></td>';
			echo '<td>' . $name . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			echo '<td>' . esc_html( isset( $fields[ $item['field'] ] ) ? $fields[ $item['field'] ] : '' ) . '</td>';
			echo '<td class="wccs-num' . ( in_array( $item['state'], array( 'change', 'applied' ), true ) ? ' wccs-old' : '' ) . '">' . esc_html( $item['old_value'] ) . '</td>';
			echo '<td class="wccs-num">' . esc_html( $item['new_value'] ) . '</td>';
			echo '<td><span class="wccs-state wccs-state-' . esc_attr( $item['state'] ) . '">' . esc_html( isset( $labels[ $item['state'] ] ) ? $labels[ $item['state'] ] : $item['state'] ) . '</span></td>';
			echo '<td>' . esc_html( $item['message'] ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';

		$pages = (int) ceil( $total / self::PER_PAGE );
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">';
			echo paginate_links( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core function output.
				array(
					'base'    => add_query_arg(
						'paged',
						'%#%',
						self::url(
							array(
								'run'   => $run_id,
								'state' => $filter,
							)
						)
					),
					'format'  => '',
					'current' => $paged,
					'total'   => $pages,
				)
			);
			echo '</div></div>';
		}
	}
}
