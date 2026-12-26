<?php
/**
 * Alipay Order Query Class
 * 
 * Handles querying order payment status from Alipay
 * 
 * @package Wei_Alipay
 * @since 3.3.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

class WC_Alipay_Order_Query {

	/**
	 * Gateway instance
	 *
	 * @var WC_Alipay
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
		// Schedule cron job for checking pending orders
		add_action( 'wp', array( $this, 'schedule_order_status_check' ) );
		add_action( 'woo_alipay_check_pending_orders', array( $this, 'check_pending_orders' ) );
		
		// AJAX endpoint for manual order status check
		add_action( 'wp_ajax_woo_alipay_query_order_status', array( $this, 'ajax_query_order_status' ) );
		add_action( 'wp_ajax_nopriv_woo_alipay_query_order_status', array( $this, 'ajax_query_order_status' ) );
	}

	/**
	 * Schedule cron job
	 */
	public function schedule_order_status_check() {
		$gateway = $this->get_gateway();
		
		// Check if feature is enabled
		if ( ! $gateway || 'yes' !== $gateway->get_option( 'enable_order_query', 'yes' ) ) {
			// Unschedule if disabled
			$timestamp = wp_next_scheduled( 'woo_alipay_check_pending_orders' );
			if ( $timestamp ) {
				wp_unschedule_event( $timestamp, 'woo_alipay_check_pending_orders' );
			}
			return;
		}
		
		// Get interval from settings
		$interval = absint( $gateway->get_option( 'order_query_interval', '5' ) );
		$schedule = 'woo_alipay_' . $interval . 'min';
		
		if ( ! wp_next_scheduled( 'woo_alipay_check_pending_orders' ) ) {
			wp_schedule_event( time(), $schedule, 'woo_alipay_check_pending_orders' );
		}
	}

	/**
	 * Check pending orders
	 */
	public function check_pending_orders() {
		$gateway = $this->get_gateway();
		
		// Check if feature is enabled
		if ( ! $gateway || 'yes' !== $gateway->get_option( 'enable_order_query', 'yes' ) ) {
			return;
		}
		
		// Get time range from settings
		$time_range_hours = absint( $gateway->get_option( 'order_query_time_range', '24' ) );
		$time_range_seconds = $time_range_hours * HOUR_IN_SECONDS;
		
		// Get pending/on-hold orders that use Alipay
		$args = array(
			'status'         => array( 'pending', 'on-hold' ),
			'payment_method' => 'alipay',
			'limit'          => 50,
			'orderby'        => 'date',
			'order'          => 'DESC',
			'date_created'   => '>' . ( time() - $time_range_seconds ),
		);

		$orders = wc_get_orders( $args );

		foreach ( $orders as $order ) {
			$this->query_single_order_status( $order );
			
			// Sleep for a bit to avoid rate limiting
			sleep( 1 );
		}
	}

	/**
	 * Query single order status from Alipay
	 *
	 * @param WC_Order $order
	 * @return bool|WP_Error
	 */
	public function query_single_order_status( $order ) {
		if ( ! $order || $order->is_paid() ) {
			return false;
		}

		$gateway = $this->get_gateway();
		if ( ! $gateway ) {
			return new WP_Error( 'gateway_not_found', __( 'Alipay gateway not found', 'wei-alipay' ) );
		}

		// Get the out_trade_no from order meta
		$out_trade_no = $order->get_meta( '_alipay_out_trade_no' );
		if ( empty( $out_trade_no ) ) {
			$out_trade_no = $order->get_meta( 'alipay_initalRequest' );
		}
		
		if ( empty( $out_trade_no ) ) {
			// Order hasn't been sent to Alipay yet
			return false;
		}

		try {
			Wei_Alipay::require_lib( 'dummy_query' );

			$config = $this->get_config( $order->get_id() );
			$aop = new AlipayTradeService( $config );
			
			$biz_content = json_encode( array(
				'out_trade_no' => $out_trade_no,
			) );
			
			$request = new AlipayTradeQueryRequest();
			$request->setBizContent( $biz_content );

			$response = $aop->aopclientRequestExecute( $request );
			$response = $response->alipay_trade_query_response;

			if ( ! is_object( $response ) ) {
				return new WP_Error( 'invalid_response', __( 'Invalid response from Alipay', 'wei-alipay' ) );
			}

			// Log only bounded diagnostic fields; query responses can include buyer data.
			$this->log( 'Order #' . $order->get_id() . ' status query response: ' . wp_json_encode( array(
				'code'          => isset( $response->code ) ? (string) $response->code : '',
				'sub_code'      => isset( $response->sub_code ) ? (string) $response->sub_code : '',
				'out_trade_no'  => isset( $response->out_trade_no ) ? (string) $response->out_trade_no : '',
				'trade_no'      => isset( $response->trade_no ) ? (string) $response->trade_no : '',
				'trade_status'  => isset( $response->trade_status ) ? (string) $response->trade_status : '',
				'total_amount'  => isset( $response->total_amount ) ? (string) $response->total_amount : '',
			) ) );

			// Process the response
			if ( '10000' === $response->code ) {
				$response_out_trade_no = isset( $response->out_trade_no ) ? (string) $response->out_trade_no : '';
				$response_amount = isset( $response->total_amount ) ? (string) $response->total_amount : '';
				$expected_amount = Alipay_SDK_Helper::convert_currency( $order->get_total(), $order->get_currency(), $gateway->get_option( 'exchange_rate', 0 ) );
				if ( ! hash_equals( (string) $out_trade_no, $response_out_trade_no ) || ! is_numeric( $response_amount ) || ! hash_equals( Alipay_SDK_Helper::format_amount( $expected_amount ), Alipay_SDK_Helper::format_amount( $response_amount ) ) ) {
					return new WP_Error( 'query_context_mismatch', __( 'Alipay query response does not match the order', 'wei-alipay' ) );
				}

				// Query successful
				$trade_status = isset( $response->trade_status ) ? $response->trade_status : '';
				$trade_no = isset( $response->trade_no ) ? (string) $response->trade_no : '';
				$existing_trade_no = (string) $order->get_transaction_id();
				if ( $existing_trade_no && $trade_no && ! hash_equals( $existing_trade_no, $trade_no ) ) {
					return new WP_Error( 'query_trade_no_mismatch', __( 'Alipay query transaction ID does not match the order', 'wei-alipay' ) );
				}

				if ( 'TRADE_SUCCESS' === $trade_status || 'TRADE_FINISHED' === $trade_status ) {
					// Payment successful
					$order->payment_complete( $trade_no );
					$order->add_order_note(
						sprintf(
							/* translators: %s: Alipay trade status */
							__( 'Payment status confirmed via query. Trade Status: %s', 'wei-alipay' ),
							$trade_status
						)
					);

					if ( 'TRADE_FINISHED' === $trade_status ) {
						$order->update_meta_data( 'alipay_transaction_closed', true );
						$order->save_meta_data();
					}

					return true;
				} elseif ( 'TRADE_CLOSED' === $trade_status ) {
					// Trade closed
					$order->update_status( 'cancelled', __( 'Alipay trade closed', 'wei-alipay' ) );
					$order->update_meta_data( 'alipay_transaction_closed', true );
					$order->save_meta_data();
					
					return true;
				} elseif ( 'WAIT_BUYER_PAY' === $trade_status ) {
					// Still waiting for payment
					$order->add_order_note( __( 'Payment status: Still waiting for buyer to pay', 'wei-alipay' ) );
					return false;
				}
			} elseif ( '40004' === $response->code && 'ACQ.TRADE_NOT_EXIST' === $response->sub_code ) {
				// Trade doesn't exist - this is normal for newly created orders
				return false;
			} else {
				// Query failed
				$error_msg = isset( $response->sub_msg ) ? $response->sub_msg : $response->msg;
				$this->log( 'Order #' . $order->get_id() . ' status query failed: ' . $error_msg, 'error' );
				
				return new WP_Error( 'query_failed', $error_msg );
			}
		} catch ( Exception $e ) {
			$this->log( 'Exception when querying order #' . $order->get_id() . ': ' . $e->getMessage(), 'error' );
			return new WP_Error( 'exception', $e->getMessage() );
		}

		return false;
	}

	/**
	 * AJAX handler for querying order status
	 */
	public function ajax_query_order_status() {
		check_ajax_referer( 'woo_alipay_query_order', 'nonce' );

		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		
		if ( ! $order_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid order ID', 'wei-alipay' ) ) );
		}

		$order = wc_get_order( $order_id );

		if ( ! $order || 'alipay' !== $order->get_payment_method() ) {
			wp_send_json_error( array( 'message' => __( 'Order not found', 'wei-alipay' ) ), 404 );
		}

		$order_key = isset( $_POST['order_key'] ) && is_scalar( $_POST['order_key'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['order_key'] ) ) : '';
		$authorized = current_user_can( 'manage_woocommerce' ) || ( $order_key && hash_equals( $order->get_order_key(), $order_key ) );
		if ( ! $authorized ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to query this order.', 'wei-alipay' ) ), 403 );
		}

		// Check if order is already paid
		if ( $order->is_paid() ) {
			wp_send_json_success( array(
				'status' => 'paid',
				'message' => __( 'Order is already paid', 'wei-alipay' ),
				'redirect' => $order->get_checkout_order_received_url(),
			) );
		}

		// Query order status
		$result = $this->query_single_order_status( $order );

		if ( is_wp_error( $result ) ) {
			if ( method_exists( $this, 'log' ) ) {
				$this->log( 'Order query failed for order #' . $order_id . ': ' . $result->get_error_message(), 'error' );
			}
			wp_send_json_error( array( 'message' => __( '暂时无法查询支付宝订单状态，请稍后重试。', 'wei-alipay' ) ) );
		}

		if ( true === $result ) {
			// Reload order
			$order = wc_get_order( $order_id );
			
			wp_send_json_success( array(
				'status' => $order->get_status(),
				'message' => __( 'Payment confirmed', 'wei-alipay' ),
				'redirect' => $order->get_checkout_order_received_url(),
			) );
		}

		wp_send_json_success( array(
			'status' => 'pending',
			'message' => __( 'Payment is still pending', 'wei-alipay' ),
		) );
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
	 * Get Alipay config
	 *
	 * @param int $order_id
	 * @return array
	 */
	private function get_config( $order_id = 0 ) {
		$gateway = $this->get_gateway();
		
		if ( ! $gateway || ! method_exists( $gateway, 'get_option' ) ) {
			return array();
		}

		$order = ( 0 === $order_id ) ? false : wc_get_order( $order_id );
		
		return array(
			'app_id'                 => $gateway->get_option( 'appid' ),
			'merchant_private_key'   => $gateway->get_option( 'private_key' ),
			'notify_url'             => WC()->api_request_url( 'WC_Alipay' ),
			'return_url'             => $order ? $order->get_checkout_order_received_url() : get_home_url(),
			'charset'                => 'utf-8',
			'sign_type'              => 'RSA2',
			'gatewayUrl'             => ( 'yes' === $gateway->get_option( 'sandbox' ) ) ? 'https://openapi.alipaydev.com/gateway.do' : 'https://openapi.alipay.com/gateway.do',
			'alipay_public_key'      => $gateway->get_option( 'public_key' ),
		);
	}

	/**
	 * Log message
	 *
	 * @param string $message
	 * @param string $level
	 */
	private function log( $message, $level = 'info' ) {
		$gateway = $this->get_gateway();
		
		if ( $gateway && method_exists( $gateway, 'get_option' ) ) {
			$log_enabled = ( 'yes' === $gateway->get_option( 'debug', 'no' ) );
			
			if ( $log_enabled ) {
				$logger = wc_get_logger();
				$logger->log( $level, $message, array( 'source' => 'alipay-query' ) );
			}
		}
	}
}

// Initialize the class
new WC_Alipay_Order_Query();
