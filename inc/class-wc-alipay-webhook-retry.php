<?php
/**
 * Alipay Webhook Retry Class
 * 
 * Handles recording and retrying failed Alipay notifications
 * 
 * @package Wei_Alipay
 * @since 3.3.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

class WC_Alipay_Webhook_Retry {

	/**
	 * Table name for webhook logs
	 */
	const TABLE_NAME = 'woo_alipay_webhook_logs';

	/**
	 * Maximum retry attempts (default)
	 */
	const MAX_RETRIES = 5;
	
	/**
	 * Gateway instance
	 */
	private $gateway;

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->init_hooks();
	}

	/**
	 * Initialize hooks
	 */
	private function init_hooks() {
		// The class is loaded on init, which can be too late to register activation hooks.
		// Keep the hook for direct loads and add a versioned admin repair path.
		register_activation_hook( WEI_ALIPAY_PLUGIN_FILE, array( $this, 'create_table' ) );
		add_action( 'admin_init', array( $this, 'maybe_create_table' ) );
		
		// Schedule retry & daily retention cleanup cron (logging happens only after signature verification).
		add_action( 'wp', array( $this, 'schedule_retry_cron' ) );
		add_action( 'woo_alipay_retry_failed_webhooks', array( $this, 'retry_failed_webhooks' ) );
		add_action( 'woo_alipay_cleanup_webhook_logs', array( $this, 'cleanup_old_webhook_logs' ) );
		add_action( 'woo_alipay_webhook_processed', array( $this, 'record_processing_result' ), 10, 3 );
		
		// Add admin menu for webhook logs
		add_action( 'admin_menu', array( $this, 'add_admin_menu' ), 60 );
		
		// AJAX handler for manual retry
		add_action( 'wp_ajax_woo_alipay_retry_webhook', array( $this, 'ajax_retry_webhook' ) );
	}

	/**
	 * Create or upgrade the webhook table only when its schema version changes.
	 */
	public function maybe_create_table() {
		if ( '1' !== get_option( 'woo_alipay_webhook_schema_version' ) ) {
			$this->create_table();
		}
	}

	/**
	 * Create webhook logs table
	 */
	public function create_table() {
		global $wpdb;
		
		$table_name = $wpdb->prefix . self::TABLE_NAME;
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE IF NOT EXISTS $table_name (
			id bigint(20) NOT NULL AUTO_INCREMENT,
			order_id bigint(20) NOT NULL,
			out_trade_no varchar(64) NOT NULL,
			trade_no varchar(64) DEFAULT NULL,
			request_data longtext NOT NULL,
			response_data text DEFAULT NULL,
			status varchar(20) NOT NULL DEFAULT 'pending',
			retry_count int(11) NOT NULL DEFAULT 0,
			last_error text DEFAULT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY (id),
			KEY order_id (order_id),
			KEY out_trade_no (out_trade_no),
			KEY status (status),
			KEY created_at (created_at)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
		update_option( 'woo_alipay_webhook_schema_version', '1', false );
	}

	/**
	 * Log webhook attempt
	 */
	public function log_webhook_attempt() {
		global $wpdb;
		
		// Check if feature is enabled
		$gateway = $this->get_gateway();
		if ( ! $gateway || 'yes' !== $gateway->get_option( 'enable_webhook_retry', 'yes' ) ) {
			return;
		}
		
		// Only log POST requests with data
		$request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput -- signed callback; scalar allowlist is sanitized below.
		$raw_request = wp_unslash( $_POST );
		if ( 'POST' !== $request_method || empty( $raw_request ) ) {
			return;
		}
		$request_data = array();
		foreach ( array( 'notify_id', 'notify_type', 'out_trade_no', 'trade_no', 'trade_status', 'total_amount', 'app_id', 'sign_type' ) as $field ) {
			if ( isset( $raw_request[ $field ] ) && is_scalar( $raw_request[ $field ] ) ) {
				$request_data[ $field ] = sanitize_text_field( (string) $raw_request[ $field ] );
			}
		}
		$out_trade_no = isset( $request_data['out_trade_no'] ) ? $request_data['out_trade_no'] : '';
		$trade_no = isset( $request_data['trade_no'] ) ? sanitize_text_field( $request_data['trade_no'] ) : '';
		
		if ( empty( $out_trade_no ) ) {
			return;
		}

		// On multisite the first numeric segment is the blog ID, not the order ID.
		$order_id = self::order_id_from_out_trade_no( $out_trade_no );

		// Check if this webhook was already logged recently
		$table_name = $wpdb->prefix . self::TABLE_NAME;
		$existing = $wpdb->get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin-owned retry table requires current operational state.
			"SELECT id FROM %i
			WHERE out_trade_no = %s 
			AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)
			ORDER BY id DESC LIMIT 1",
			$table_name,
			$out_trade_no
		) );

		$now = current_time( 'mysql' );

		if ( $existing ) {
			// Update existing log
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin-owned retry table requires current operational state.
				$table_name,
				array(
					'request_data' => wp_json_encode( $request_data ),
					'trade_no'     => $trade_no,
					'updated_at'   => $now,
				),
				array( 'id' => $existing ),
				array( '%s', '%s', '%s' ),
				array( '%d' )
			);
		} else {
			// Insert new log
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin-owned retry table requires current operational state.
				$table_name,
				array(
					'order_id'      => $order_id,
					'out_trade_no'  => $out_trade_no,
					'trade_no'      => $trade_no,
					'request_data'  => wp_json_encode( $request_data ),
					'status'        => 'pending',
					'retry_count'   => 0,
					'created_at'    => $now,
					'updated_at'    => $now,
				),
				array( '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s' )
			);
		}
	}

	/**
	 * Update webhook log status
	 *
	 * @param string $out_trade_no
	 * @param string $status
	 * @param string $error
	 */
	public function update_webhook_status( $out_trade_no, $status, $error = '' ) {
		global $wpdb;
		
		$table_name = $wpdb->prefix . self::TABLE_NAME;
		$now = current_time( 'mysql' );

		$data = array(
			'status'     => $status,
			'updated_at' => $now,
		);
		$format = array( '%s', '%s' );

		if ( ! empty( $error ) ) {
			$data['last_error'] = $error;
			$format[] = '%s';
		}

		if ( 'failed' === $status ) {
			$wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin-owned retry table requires current operational state.
				"UPDATE %i SET retry_count = retry_count + 1 WHERE out_trade_no = %s",
				$table_name,
				$out_trade_no
			) );
		}

		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin-owned retry table requires current operational state.
			$table_name,
			$data,
			array( 'out_trade_no' => $out_trade_no ),
			$format,
			array( '%s' )
		);
	}


	/**
	 * Persist the outcome emitted by the main callback processor.
	 * Unauthenticated / invalid-signature requests are never written to the database.
	 */
	public function record_processing_result( $out_trade_no, $success, $error = '' ) {
		if ( ! $out_trade_no ) {
			return;
		}
		if ( ! $success && in_array( (string) $error, array( 'invalid_request', 'invalid_response_signature' ), true ) ) {
			return;
		}
		$this->log_webhook_attempt();
		$this->update_webhook_status( $out_trade_no, $success ? 'success' : 'failed', $error );
	}

	/**
	 * Delete webhook log rows older than the configured retention period.
	 */
	public function cleanup_old_webhook_logs() {
		global $wpdb;
		$gateway        = $this->get_gateway();
		$retention_days = $gateway ? absint( $gateway->get_option( 'webhook_log_retention', '30' ) ) : 30;
		if ( $retention_days < 1 ) {
			$retention_days = 30;
		}
		$table_name = $wpdb->prefix . self::TABLE_NAME;
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin-owned operational log retention cleanup.
			$wpdb->prepare(
				"DELETE FROM %i WHERE created_at < DATE_SUB(NOW(), INTERVAL %d DAY)",
				$table_name,
				$retention_days
			)
		);
	}

	/**
	 * Schedule retry cron
	 */
	public function schedule_retry_cron() {
		$gateway = $this->get_gateway();
		
		// Check if feature is enabled
		if ( ! $gateway || 'yes' !== $gateway->get_option( 'enable_webhook_retry', 'yes' ) ) {
			// Unschedule if disabled
			$timestamp = wp_next_scheduled( 'woo_alipay_retry_failed_webhooks' );
			if ( $timestamp ) {
				wp_unschedule_event( $timestamp, 'woo_alipay_retry_failed_webhooks' );
			}
			return;
		}
		
		if ( ! wp_next_scheduled( 'woo_alipay_retry_failed_webhooks' ) ) {
			// Retry every hour
			wp_schedule_event( time(), 'hourly', 'woo_alipay_retry_failed_webhooks' );
		}
		if ( ! wp_next_scheduled( 'woo_alipay_cleanup_webhook_logs' ) ) {
			wp_schedule_event( time(), 'daily', 'woo_alipay_cleanup_webhook_logs' );
		}
	}

	/**
	 * Retry failed webhooks
	 */
	public function retry_failed_webhooks() {
		global $wpdb;
		
		// Check if feature is enabled
		$gateway = $this->get_gateway();
		if ( ! $gateway || 'yes' !== $gateway->get_option( 'enable_webhook_retry', 'yes' ) ) {
			return;
		}
		
		$table_name = $wpdb->prefix . self::TABLE_NAME;
		
		// Get max retries from settings
		$max_retries = absint( $gateway->get_option( 'webhook_max_retries', self::MAX_RETRIES ) );
		$retry_interval = absint( $gateway->get_option( 'webhook_retry_interval', '10' ) );
		
		// Get failed webhooks that haven't exceeded max retries
		$failed_webhooks = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin-owned retry table requires current operational state.
			"SELECT * FROM %i
			WHERE status = 'failed' 
			AND last_error IN (%s, %s)
			AND retry_count < %d 
			AND updated_at < DATE_SUB(NOW(), INTERVAL %d MINUTE)
			ORDER BY created_at ASC
			LIMIT 10",
			$table_name,
			'concurrent_notify',
			'temporary_processing_failure',
			$max_retries,
			$retry_interval
		) );

		foreach ( $failed_webhooks as $webhook ) {
			$this->process_webhook_retry( $webhook );
			
			// Sleep to avoid rate limiting
			sleep( 2 );
		}
	}

	/**
	 * Process webhook retry
	 *
	 * @param object $webhook
	 * @return bool
	 */
	private function process_webhook_retry( $webhook ) {
		// Re-bind using the exact stored merchant number before any provider query.
		$lookup = Alipay_SDK_Helper::find_order_by_out_trade_no( (string) $webhook->out_trade_no, array( 'alipay' ) );
		$order = $lookup instanceof WC_Order ? $lookup : false;
		
		if ( ! $order ) {
			$this->update_webhook_status( $webhook->out_trade_no, 'failed', 'Order not found' );
			return false;
		}

		// If order is already paid, mark as success
		if ( $order->is_paid() ) {
			$this->update_webhook_status( $webhook->out_trade_no, 'success', '' );
			return true;
		}

		// Query order status from Alipay
		if ( class_exists( 'WC_Alipay_Order_Query' ) ) {
			$query = new WC_Alipay_Order_Query();
			$result = $query->query_single_order_status( $order );
			
			if ( true === $result ) {
				$this->update_webhook_status( $webhook->out_trade_no, 'success', '' );
				$this->log( 'Webhook retry successful for order #' . $webhook->order_id );
				return true;
			} elseif ( is_wp_error( $result ) ) {
				$this->update_webhook_status( $webhook->out_trade_no, 'failed', __( '订单状态查询失败，请查看插件日志。', 'wei-alipay' ) );
				$this->log( 'Webhook retry failed for order #' . $webhook->order_id . ': ' . $result->get_error_message(), 'error' );
				return false;
			}
		}

		$this->update_webhook_status( $webhook->out_trade_no, 'failed', 'Unable to confirm payment status' );
		return false;
	}

	/**
	 * Parse an order ID only from merchant numbers generated by this plugin.
	 *
	 * @param string $out_trade_no Merchant order number.
	 * @return int
	 */
	private static function order_id_from_out_trade_no( $out_trade_no ) {
		$out_trade_no = is_string( $out_trade_no ) ? trim( $out_trade_no ) : '';
		$blog_id = preg_quote( (string) get_current_blog_id(), '/' );
		$patterns = array(
			'/^(?:WooA|F2F|HBFQ|WooB)' . $blog_id . '-(\d+)-\d+$/',
			'/^(?:WooA|F2F|HBFQ|WooB)(\d+)-\d+$/',
			'/^SubR(\d+)-\d+$/',
		);
		foreach ( $patterns as $pattern ) {
			if ( preg_match( $pattern, $out_trade_no, $matches ) ) {
				return absint( $matches[1] );
			}
		}
		return 0;
	}

	/**
	 * Add admin menu
	 */
	public function add_admin_menu() {
		// Check if feature is enabled
		$gateway = $this->get_gateway();
		if ( ! $gateway || 'yes' !== $gateway->get_option( 'enable_webhook_retry', 'yes' ) ) {
			return;
		}
		
		add_submenu_page(
			'wei-alipay',
			__( 'Wei Alipay Webhook Logs', 'wei-alipay' ),
			__( 'Webhook Logs', 'wei-alipay' ),
			'manage_woocommerce',
			'wei-alipay-webhooks',
			array( $this, 'render_admin_page' )
		);
	}

	/**
	 * Render admin page
	 */
	public function render_admin_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to view webhook logs.', 'wei-alipay' ) );
		}

		global $wpdb;
		
		$table_name = $wpdb->prefix . self::TABLE_NAME;
		$retry_notice = false;
		
		// Handle bulk actions
		if ( isset( $_POST['action'], $_POST['webhook_ids'] ) && 'retry_selected' === sanitize_key( wp_unslash( $_POST['action'] ) ) ) {
			check_admin_referer( 'bulk-webhooks' );
			$webhook_ids = array_map( 'absint', wp_unslash( (array) $_POST['webhook_ids'] ) );

			foreach ( $webhook_ids as $webhook_id ) {
				$webhook = $wpdb->get_row( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin-owned retry table requires current operational state.
					"SELECT * FROM %i WHERE id = %d",
					$table_name,
					absint( $webhook_id )
				) );
				
				if ( $webhook ) {
					$this->process_webhook_retry( $webhook );
				}
			}
			
			$retry_notice = true;
		}

		// Get statistics
		$total = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin-owned retry table requires current operational state.
		$pending = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = 'pending'", $table_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin-owned retry table requires current operational state.
		$success = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = 'success'", $table_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin-owned retry table requires current operational state.
		$failed = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = 'failed'", $table_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin-owned retry table requires current operational state.

		// Get recent webhooks
		$current_status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'all'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filter.
		$current_status = in_array( $current_status, array( 'all', 'pending', 'success', 'failed' ), true ) ? $current_status : 'all';
		$per_page = 20;
		$paged = isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only pagination.
		$offset = ( $paged - 1 ) * $per_page;

		if ( 'all' === $current_status ) {
			$webhooks = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin-owned retry table requires current operational state.
				$wpdb->prepare( 'SELECT * FROM %i ORDER BY created_at DESC LIMIT %d OFFSET %d', $table_name, $per_page, $offset )
			);
			$total_items = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table_name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin-owned retry table requires current operational state.
		} else {
			$webhooks = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin-owned retry table requires current operational state.
				$wpdb->prepare( 'SELECT * FROM %i WHERE status = %s ORDER BY created_at DESC LIMIT %d OFFSET %d', $table_name, $current_status, $per_page, $offset )
			);
			$total_items = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s', $table_name, $current_status ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin-owned retry table requires current operational state.
		}
		$total_pages = ceil( $total_items / $per_page );

		$use_shell      = class_exists( 'Wei_Alipay_Shell' ) && Wei_Alipay_Shell::is_kit_ready();
		$gateway        = $this->get_gateway();
		$retention_days = $gateway ? absint( $gateway->get_option( 'webhook_log_retention', '30' ) ) : 30;
		if ( $retention_days < 1 ) {
			$retention_days = 30;
		}

		if ( $use_shell ) {
			Wei_Alipay_Shell::open( 'webhooks' );
			echo '<div class="wenpai-page-head"><div><h1 class="wenpai-h1">' . esc_html__( '回调日志', 'wei-alipay' ) . '</h1><p class="wenpai-lede">' . esc_html__( '仅记录通过安全校验的异步通知，支持对临时失败条目重新查单确认。', 'wei-alipay' ) . '</p></div></div><div class="wp-header-end" aria-hidden="true"></div>';
			if ( $retry_notice ) {
				Wenpai_Admin_UI::notice( array( 'level' => 'ok', 'text' => __( '已对选中的回调记录发起重新核验。', 'wei-alipay' ) ) );
			}
			Wenpai_Admin_UI::card_open( array( 'tile' => false, 'title' => __( '最近异步通知', 'wei-alipay' ) ) );
		} else {
			echo '<div class="wrap wei-alipay-admin">';
			Wei_Alipay_Admin_UI::page_header(
				__( 'Wei Alipay Webhook Logs', 'wei-alipay' ),
				__( 'Inspect callback processing and retry failed records. Stored request data is limited to an allow-list and never includes signatures or private keys.', 'wei-alipay' )
			);
		}
		?>
		<form method="post">
			<?php wp_nonce_field( 'bulk-webhooks' ); ?>
			<input type="hidden" name="action" value="retry_selected" />
			<div class="wei-alipay-filter-bar">
				<div class="seg" role="navigation" aria-label="<?php echo esc_attr__( '回调状态筛选', 'wei-alipay' ); ?>">
					<a href="<?php echo esc_url( Wei_Alipay_Shell::page_url( 'wei-alipay-webhooks' ) ); ?>" class="<?php echo 'all' === $current_status ? 'on' : ''; ?>"><?php printf( esc_html__( '全部 (%s)', 'wei-alipay' ), esc_html( number_format_i18n( $total ) ) ); ?></a>
					// wenpai-lint-disable-next-line -- WooCommerce/submenu admin.php route
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=wei-alipay-webhooks&status=pending' ) ); ?>" class="<?php echo 'pending' === $current_status ? 'on' : ''; ?>"><?php printf( esc_html__( '待处理 (%s)', 'wei-alipay' ), esc_html( number_format_i18n( $pending ) ) ); ?></a>
					// wenpai-lint-disable-next-line -- WooCommerce/submenu admin.php route
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=wei-alipay-webhooks&status=success' ) ); ?>" class="<?php echo 'success' === $current_status ? 'on' : ''; ?>"><?php printf( esc_html__( '已确认 (%s)', 'wei-alipay' ), esc_html( number_format_i18n( $success ) ) ); ?></a>
					// wenpai-lint-disable-next-line -- WooCommerce/submenu admin.php route
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=wei-alipay-webhooks&status=failed' ) ); ?>" class="<?php echo 'failed' === $current_status ? 'on' : ''; ?>"><?php printf( esc_html__( '失败 (%s)', 'wei-alipay' ), esc_html( number_format_i18n( $failed ) ) ); ?></a>
				</div>
				<button type="submit" class="btn btn-secondary" data-wei-confirm="<?php echo esc_attr__( 'Retry the selected webhook records now?', 'wei-alipay' ); ?>"><?php esc_html_e( '重试所选', 'wei-alipay' ); ?></button>
			</div>

			<div class="wei-alipay-table-wrap"><table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<td class="check-column"><input type="checkbox" id="wei-alipay-select-all" aria-label="<?php echo esc_attr__( 'Select all webhook records', 'wei-alipay' ); ?>" /></td>
						<th><?php esc_html_e( '订单', 'wei-alipay' ); ?></th>
						<th><?php esc_html_e( '商户单号', 'wei-alipay' ); ?></th>
						<th><?php esc_html_e( '支付宝交易号', 'wei-alipay' ); ?></th>
						<th><?php esc_html_e( '结果', 'wei-alipay' ); ?></th>
						<th><?php esc_html_e( '重试次数', 'wei-alipay' ); ?></th>
						<th><?php esc_html_e( '时间', 'wei-alipay' ); ?></th>
						<th><?php esc_html_e( '操作', 'wei-alipay' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $webhooks ) ) : ?>
						<tr class="no-items"><td class="colspanchange wei-alipay-table-empty" colspan="8"><?php esc_html_e( '当前筛选条件下没有已验签的回调记录。', 'wei-alipay' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $webhooks as $webhook ) : ?>
							<tr>
								<th class="check-column">
									<input type="checkbox" name="webhook_ids[]" value="<?php echo esc_attr( $webhook->id ); ?>" />
								</th>
								<td>
									<?php
									$linked_order = $webhook->order_id ? wc_get_order( absint( $webhook->order_id ) ) : false;
									$edit_url     = $linked_order instanceof WC_Order ? $linked_order->get_edit_order_url() : '';
									if ( $edit_url ) :
										?>
										<a href="<?php echo esc_url( $edit_url ); ?>">#<?php echo esc_html( $webhook->order_id ); ?></a>
									<?php else : ?>
										#<?php echo esc_html( $webhook->order_id ); ?>
									<?php endif; ?>
								</td>
								<td><code><?php echo esc_html( $webhook->out_trade_no ); ?></code></td>
								<td><?php echo esc_html( $webhook->trade_no ? $webhook->trade_no : '—' ); ?></td>
								<td>
									<?php
									$pill_cls   = 'success' === $webhook->status ? 'pill ok' : ( 'failed' === $webhook->status ? 'pill bad' : 'pill warn' );
									$status_txt = 'success' === $webhook->status ? __( '已确认', 'wei-alipay' ) : ( 'failed' === $webhook->status ? __( '失败', 'wei-alipay' ) : __( '待处理', 'wei-alipay' ) );
									?>
									<span class="<?php echo esc_attr( $pill_cls ); ?>"><?php echo esc_html( $status_txt ); ?></span>
								</td>
								<td><?php echo esc_html( $webhook->retry_count ); ?> / <?php echo esc_html( self::MAX_RETRIES ); ?></td>
								<td><?php echo esc_html( $webhook->created_at ); ?></td>
								<td>
									<?php if ( 'failed' === $webhook->status && $webhook->retry_count < self::MAX_RETRIES ) : ?>
										<button type="button" class="btn btn-secondary wei-alipay-retry-webhook" data-webhook-id="<?php echo esc_attr( $webhook->id ); ?>">
											<?php esc_html_e( '重试投递', 'wei-alipay' ); ?>
										</button>
									<?php else : ?>
										<span class="card-sub"><?php echo esc_html( $webhook->last_error ? ( function_exists( 'mb_strimwidth' ) ? mb_strimwidth( (string) $webhook->last_error, 0, 40, '…', 'UTF-8' ) : wp_html_excerpt( (string) $webhook->last_error, 40, '…' ) ) : '—' ); ?></span>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table></div>

			<?php if ( $total_pages > 1 ) : ?>
				<div class="tablenav bottom">
					<div class="tablenav-pages">
						<?php
						echo wp_kses_post( paginate_links( array(
							'base'    => add_query_arg( 'paged', '%#%' ),
							'format'  => '',
							'current' => $paged,
							'total'   => $total_pages,
						) ) );
						?>
					</div>
				</div>
			<?php endif; ?>
		</form>
		<?php
		if ( $use_shell ) {
			Wenpai_Admin_UI::card_close();
			Wenpai_Admin_UI::card_open( array( 'tile' => false, 'title' => __( '重试与保留策略', 'wei-alipay' ) ) );
			echo '<div class="simple-row"><span class="tile">' . Wenpai_Admin_Icons::svg( 'shield-check' ) . '</span><div><div class="t">' . esc_html__( '自动重试范围与日志清理规则', 'wei-alipay' ) . '</div><div class="d">' . esc_html( sprintf( __( '仅对并发通知锁与临时处理异常自动查单重试，日志默认保留 %d 天并每日自动清理，绝不保存签名与私钥。', 'wei-alipay' ), $retention_days ) ) . '</div></div><div class="r"><span class="pill ok">' . esc_html__( '已开启', 'wei-alipay' ) . '</span></div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG.
			Wenpai_Admin_UI::card_close();
		} else {
			echo '</div>';
		}
		?>
		<script>
		jQuery(document).ready(function($) {
			$('#wei-alipay-select-all').on('change', function() {
				$('input[name="webhook_ids[]"]').prop('checked', this.checked);
			});
			$('.wei-alipay-retry-webhook').on('click', function() {
				var $btn = $(this);
				var webhookId = $btn.data('webhook-id');
				
				$btn.prop('disabled', true).text(<?php echo wp_json_encode( __( 'Retrying...', 'wei-alipay' ) ); ?>);
				
				$.ajax({
					url: ajaxurl,
					type: 'POST',
					data: {
						action: 'woo_alipay_retry_webhook',
						webhook_id: webhookId,
						nonce: <?php echo wp_json_encode( wp_create_nonce( 'woo_alipay_retry_webhook' ) ); ?>
					},
					success: function(response) {
						if (response.success) {
							location.reload();
						} else {
							alert(response.data.message);
							$btn.prop('disabled', false).text('<?php esc_html_e( 'Retry', 'wei-alipay' ); ?>');
						}
					},
					error: function() {
						alert(<?php echo wp_json_encode( __( 'The retry request could not be completed. Check the connection and try again.', 'wei-alipay' ) ); ?>);
						$btn.prop('disabled', false).text(<?php echo wp_json_encode( __( 'Retry', 'wei-alipay' ) ); ?>);
					}
				});
			});
		});
		</script>

		<?php
		if ( $use_shell ) {
			Wei_Alipay_Shell::close();
		}
	}

	/**
	 * AJAX handler for manual retry
	 */
	public function ajax_retry_webhook() {
		check_ajax_referer( 'woo_alipay_retry_webhook', 'nonce' );
		
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied', 'wei-alipay' ) ) );
		}

		$webhook_id = isset( $_POST['webhook_id'] ) ? absint( wp_unslash( $_POST['webhook_id'] ) ) : 0;
		
		if ( ! $webhook_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid webhook ID', 'wei-alipay' ) ) );
		}

		global $wpdb;
		$table_name = $wpdb->prefix . self::TABLE_NAME;
		
		$webhook = $wpdb->get_row( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin-owned retry table requires current operational state.
			"SELECT * FROM %i WHERE id = %d",
			$table_name,
			$webhook_id
		) );

		if ( ! $webhook ) {
			wp_send_json_error( array( 'message' => __( 'Webhook not found', 'wei-alipay' ) ) );
		}

		$result = $this->process_webhook_retry( $webhook );

		if ( $result ) {
			wp_send_json_success( array( 'message' => __( 'Webhook retried successfully', 'wei-alipay' ) ) );
		} else {
			wp_send_json_error( array( 'message' => __( 'Webhook retry failed', 'wei-alipay' ) ) );
		}
	}

	/**
	 * Get gateway instance
	 *
	 * @return WC_Alipay|null
	 */
	private function get_gateway() {
		if ( ! $this->gateway ) {
			$gateways = WC()->payment_gateways->payment_gateways();
			$this->gateway = isset( $gateways['alipay'] ) ? $gateways['alipay'] : null;
		}
		
		return $this->gateway;
	}
	
	/**
	 * Log message
	 *
	 * @param string $message
	 * @param string $level
	 */
	private function log( $message, $level = 'info' ) {
		$logger = wc_get_logger();
		$logger->log( $level, $message, array( 'source' => 'alipay-webhook' ) );
	}
}

// Initialize the class
new WC_Alipay_Webhook_Retry();
