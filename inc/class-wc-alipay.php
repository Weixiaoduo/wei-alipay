<?php
if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

class WC_Alipay extends WC_Payment_Gateway
{

    const GATEWAY_URL = 'https://openapi.alipay.com/gateway.do';
    const GATEWAY_SANDBOX_URL = 'https://openapi.alipaydev.com/gateway.do';
    const GATEWAY_ID = 'alipay';

    protected static $log_enabled = false;
    protected static $log = false;
    protected static $refund_id;

    protected $current_currency;
    protected $multi_currency_enabled;
    protected $supported_currencies;
    protected $charset;
    protected $pay_notify_result;
    protected $refundable_status;
    protected $is_pay_handler = false;
    
    // 添加缺失的属性声明以修复 PHP 8.2+ 的 deprecated warnings
    protected $exchange_rate;
    protected $order_title_format;
    protected $order_prefix;
    protected $form_submission_method;
    protected $notify_url;

    public function __construct($init_hooks = false)
    {
        $this->id                 = self::GATEWAY_ID;
        $this->method_title       = __('Alipay by Wei Alipay', 'wei-alipay');
        $this->method_description = __('Alipay is a simple, secure and fast online payment method.', 'wei-alipay');
        $this->icon               = WEI_ALIPAY_PLUGIN_URL . 'assets/images/alipay-icon.svg';
        $this->has_fields         = false;
        $this->charset            = strtolower(get_bloginfo('charset'));
        $this->current_currency   = get_option('woocommerce_currency');
        $this->supported_currencies = array('RMB', 'CNY');
        $this->notify_url         = WC()->api_request_url('WC_Alipay');
        $this->supports = array(
            'products',
            'refunds',
        );
        if ( class_exists( 'Wei_Alipay_Features' ) && Wei_Alipay_Features::is_enabled( 'subscriptions' ) ) {
            $this->supports = array_merge(
                $this->supports,
                array(
                    'subscriptions',
                    'subscription_cancellation',
                    'subscription_suspension',
                    'subscription_reactivation',
                    'subscription_amount_changes',
                    'subscription_date_changes',
                    'multiple_subscriptions',
                    'tokenization',
                )
            );
        }

        if (!in_array($this->charset, array('gbk', 'utf-8'), true)) {
            $this->charset = 'utf-8';
        }

        // WooCommerce settings must be initialized before reading gateway options.
        $this->setup_form_fields();
        $this->init_settings();

        $active_plugins = apply_filters('active_plugins', get_option('active_plugins'));
        $is_wpml = in_array('woocommerce-multilingual/wpml-woocommerce.php', $active_plugins, true);
        $multi_currency_options = 'yes' === get_option('icl_enable_multi_currency');

        $this->enabled                = $this->get_option('enabled', 'no');
        $this->title                  = $this->get_option('title', __('Alipay China', 'wei-alipay'));
        $this->description            = $this->get_option('description', '');
        $this->exchange_rate          = $this->get_option('exchange_rate');
        $this->multi_currency_enabled = $is_wpml && $multi_currency_options;
        $this->order_button_text      = __('Pay with Alipay', 'wei-alipay');
        $this->order_title_format     = $this->get_option('order_title_format');
        $this->order_prefix           = $this->get_option('order_prefix');
        $this->form_submission_method = ('yes' === $this->get_option('form_submission_method'));
        self::$log_enabled            = ('yes' === $this->get_option('debug', 'no'));


        // Register legacy subscription scheduled payment hook only when the dedicated subscriptions module is inactive.
        $dedicated_subs_active = class_exists( 'Wei_Alipay_Features' ) && Wei_Alipay_Features::is_enabled( 'subscriptions' );
        if ( ! $dedicated_subs_active && ( class_exists('WC_Subscriptions') || function_exists('wcs_order_contains_subscription') || function_exists('wcs_is_subscription') ) ) {
            add_action('woocommerce_scheduled_subscription_payment_' . $this->id, array($this, 'scheduled_subscription_payment'), 10, 2);
        }

        if ($init_hooks) {
            // Add save gateway options callback
            add_action('woocommerce_update_options_payment_gateways_' . $this->id, array(
                $this,
                'process_admin_options'
            ), 10, 0);
            // Add test connexion ajax callback
            add_action('wp_ajax_woo_alipay_test_connection', array($this, 'test_connection'), 10, 0);

            if ($this->is_wooalipay_enabled()) {
                $this->description = $this->title;

                // Check alipay response to see if payment is complete
                add_action('woocommerce_api_wc_alipay', array($this, 'check_alipay_response'), 10, 0);
                // Remember the refund info at creation for later use
                add_action('woocommerce_create_refund', array($this, 'remember_refund_info'), 10, 2);
                // Put the order on hol and add redirection form on receipt page
                add_action('woocommerce_receipt_alipay', array($this, 'receipt_page'), 10, 1);

            }

            $this->validate_settings();
        }
    }

        /**
     * Woo Subscriptions: scheduled payment callback
     *
     * @param float      $amount_to_charge
     * @param WC_Order   $renewal_order
     */
    public function scheduled_subscription_payment( $amount_to_charge, $renewal_order )
    {
        try {
            if ( 'yes' !== $this->get_option( 'enable_auto_renew', 'no' ) ) {
                $renewal_order->add_order_note( __( 'Auto-renewal not enabled, skip deduction.', 'wei-alipay' ) );
                $renewal_order->update_status( 'failed', __( 'Auto-renewal not enabled', 'wei-alipay' ) );
                return;
            }

            $user_id = $renewal_order->get_user_id();
            if ( ! $user_id || ! class_exists( 'WC_Alipay_Agreement' ) ) {
                $renewal_order->update_status( 'failed', __( 'User not found or agreement management is unavailable.', 'wei-alipay' ) );
                return;
            }

            $agreement_no = WC_Alipay_Agreement::get_user_agreement_no( $user_id );
            if ( ! $agreement_no ) {
                $renewal_order->update_status( 'failed', __( 'No Alipay deduction agreement found. Please complete the signing first.', 'wei-alipay' ) );
                return;
            }

            require_once WEI_ALIPAY_PLUGIN_PATH . 'inc/class-alipay-sdk-helper.php';
            require_once WEI_ALIPAY_PLUGIN_PATH . 'lib/alipay/aop/AopClient.php';
            require_once WEI_ALIPAY_PLUGIN_PATH . 'lib/alipay/aop/request/AlipayTradeCreateRequest.php';

            $config = Alipay_SDK_Helper::get_alipay_config( array(
                'appid'       => $this->get_option('appid'),
                'private_key' => $this->get_option('private_key'),
                'public_key'           => $this->get_option('public_key'),
                'sign_credential_mode' => $this->get_option('sign_credential_mode', 'public_key'),
                'app_public_cert'      => $this->get_option('app_public_cert'),
                'alipay_public_cert'   => $this->get_option('alipay_public_cert'),
                'alipay_root_cert'     => $this->get_option('alipay_root_cert'),
                'sandbox'     => $this->get_option('sandbox'),
            ) );

            $aop = Alipay_SDK_Helper::create_alipay_service( $config );
            if ( ! $aop ) {
                $renewal_order->update_status( 'failed', __( 'Failed to create Alipay service (Auto-renewal).', 'wei-alipay' ) );
                return;
            }

            $out_trade_no = 'SubR' . $renewal_order->get_id() . '-' . current_time('timestamp');
            // 记录到订单元数据，便于回调查询定位
            $renewal_order->update_meta_data( '_alipay_out_trade_no', $out_trade_no );
            $renewal_order->save();

            $total = $this->maybe_convert_amount( $amount_to_charge );
            $subject = $this->get_option( 'auto_renew_subject_prefix', __( 'Subscription renewal', 'wei-alipay' ) ) . ' - #' . $renewal_order->get_id();

            $product_code = apply_filters( 'woo_alipay_agreement_trade_product_code', $this->get_option( 'agreement_product_code', 'CYCLE_PAY_AUTH' ), $renewal_order );
            $biz = array(
                'out_trade_no'   => $out_trade_no,
                'total_amount'   => $total,
                'subject'        => $subject,
                'product_code'   => $product_code,
                'agreement_params' => array(
                    'agreement_no' => $agreement_no,
                ),
            );

            $biz = apply_filters( 'woo_alipay_agreement_trade_biz_content', $biz, $renewal_order, $agreement_no );

            $request = new AlipayTradeCreateRequest();
            $request->setBizContent( wp_json_encode( $biz ) );
            $request->setNotifyUrl( apply_filters( 'woo_alipay_gateway_notify_url', $this->notify_url, $renewal_order->get_id() ) );

            $response = $aop->execute( $request );
            $node = 'alipay_trade_create_response';
            $result = $response->$node ?? null;

            if ( ! $result || ! isset( $result->code ) || '10000' !== $result->code ) {
                self::log( __METHOD__ . ' TradeCreate error: ' . wc_print_r( $response, true ), 'error' );
                $renewal_order->update_status( 'failed', __( 'Alipay deduction order placement failed.', 'wei-alipay' ) );
                return;
            }

            // 可选：立即查询一次状态
            $query = Alipay_SDK_Helper::query_order( $out_trade_no, '', $config );
            $query_matches = ! is_wp_error( $query )
                && ! empty( $query['trade_no'] )
                && hash_equals( $out_trade_no, (string) $query['out_trade_no'] )
                && Alipay_SDK_Helper::amounts_equal( $total, $query['total_amount'] );
            if ( $query_matches && ! empty( $query['trade_status'] ) && in_array( $query['trade_status'], array( 'TRADE_SUCCESS', 'TRADE_FINISHED' ), true ) ) {
                $renewal_order->payment_complete( $query['trade_no'] );
                /* translators: %s: Alipay transaction number */
                $renewal_order->add_order_note( sprintf( __( 'Auto-renewal successful, transaction ID: %s', 'wei-alipay' ), $query['trade_no'] ) );
            } else {
                // 等待异步通知回调完成订单
                $renewal_order->add_order_note( __( 'Alipay deduction initiated, waiting for asynchronous notification confirmation.', 'wei-alipay' ) );
            }
        } catch ( Exception $e ) {
            self::log( __METHOD__ . ' exception: ' . $e->getMessage(), 'error' );
            $renewal_order->update_status( 'failed', $e->getMessage() );
        }
    }

    protected function setup_form_fields()
    {
        $this->form_fields = array(
            'basic_settings_title' => array(
                'title' => __( 'Basic settings', 'wei-alipay'),
                'type' => 'title',
                'description' => __( 'Configure how the gateway appears at checkout.', 'wei-alipay'),
            ),
            'enabled' => array(
                'title' => __( 'Enable/disable', 'wei-alipay'),
                'type' => 'checkbox',
                'label' => __( 'Enable Alipay', 'wei-alipay'),
                'default' => 'no',
                'description' => __( 'Show Alipay as a payment option at checkout.', 'wei-alipay'),
                'desc_tip' => false,
            ),
            'title' => array(
                'title' => __( 'Checkout title', 'wei-alipay'),
                'type' => 'text',
                'default' => __( 'Alipay', 'wei-alipay'),
                'desc_tip' => __( 'Payment method name shown at checkout.', 'wei-alipay'),
            ),
            'description' => array(
                'title' => __( 'Checkout description', 'wei-alipay'),
                'type' => 'textarea',
                'default' => __( 'Pay securely with Alipay.', 'wei-alipay'),
                'desc_tip' => __( 'Description shown below the payment method at checkout.', 'wei-alipay'),
            ),
            
            'alipay_config_title' => array(
                'title' => __( 'Alipay application settings', 'wei-alipay'),
                'type' => 'title',
                'description' => __( 'Configure the application registered in Alipay Open Platform.', 'wei-alipay'),
            ),
            'appid' => array(
                'title' => __( 'App ID', 'wei-alipay'),
                'type' => 'text',
                'description' => sprintf(
                    /* translators: %s: link to the Alipay Open Platform */
                    __( 'App ID from Alipay Open Platform. %s', 'wei-alipay'),
                    '<a href="https://openhome.alipay.com/platform/developerIndex.htm" target="_blank" rel="noopener noreferrer">' . __( 'Open Alipay Open Platform', 'wei-alipay') . '</a>'
                ),
                'placeholder' => '2016043001352080',
                'desc_tip' => false,
            ),
            'seller_id' => array(
                'title' => __( 'Seller ID', 'wei-alipay'),
                'type' => 'text',
                'description' => __( 'Binds notifications to this merchant. Enter the 16-digit seller_id/PID for the Alipay account. If empty, notifications must still include seller_id, but exact configuration-level binding is unavailable.', 'wei-alipay'),
                'placeholder' => '2088xxxxxxxxxxxx',
                'desc_tip' => false,
            ),
            'sign_credential_mode' => array(
                'title' => __( 'Signing credential mode', 'wei-alipay'),
                'type' => 'select',
                'default' => 'public_key',
                'options' => array(
                    'public_key' => __( 'Public key mode (default)', 'wei-alipay'),
                    'cert' => __( 'Public key certificate mode (recommended for advanced fund APIs)', 'wei-alipay'),
                ),
                'description' => __( 'Existing sites stay on public key mode by default. Switch to certificate mode if your Alipay application uses appCert / alipayCert / alipayRootCert PEM certificates.', 'wei-alipay'),
                'desc_tip' => false,
            ),
            'public_key' => array(
                'title' => __( 'Alipay public key', 'wei-alipay'),
                'type' => 'textarea',
                'description' => sprintf(
                    /* translators: %s: link to the configuration tutorial */
                    __( 'Alipay public key from the application details in Alipay Open Platform (used in public key mode). %s', 'wei-alipay'),
                    '<a href="https://www.weixiaoduo.com/document/" target="_blank" rel="noopener noreferrer">' . __( 'View configuration guide', 'wei-alipay') . '</a>'
                ),
                'css' => 'min-height: 120px;',
                'placeholder' => 'MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMI...',
                'desc_tip' => false,
            ),
            'private_key' => array(
                'title' => __( 'Merchant app private key', 'wei-alipay'),
                'type' => 'textarea',
                'description' => sprintf(
                    /* translators: %s: link to the key generation tutorial */
                    __( 'Application private key generated with the Alipay key tool or OpenSSL.<br/><strong>This key is confidential. Do not disclose it.</strong> %s', 'wei-alipay'),
                    '<a href="https://www.weixiaoduo.com/document/" target="_blank" rel="noopener noreferrer">' . __( 'View key generation guide', 'wei-alipay') . '</a>'
                ),
                'css' => 'min-height: 120px;',
                'placeholder' => 'MIIEvQIBADANBgkqhkiG9w0BAQEFAASCBKcwggSjAgEAAoIBAQC...',
                'desc_tip' => false,
                'custom_attributes' => array(
                    'data-wenpai-secret' => '1',
                ),
            ),
            'app_public_cert' => array(
                'title' => __( 'Application public key certificate (PEM)', 'wei-alipay'),
                'type' => 'textarea',
                'description' => __( 'Certificate mode only: paste full PEM content of appCertPublicKey_*.crt.', 'wei-alipay'),
                'css' => 'min-height: 100px;',
                'placeholder' => '-----BEGIN CERTIFICATE-----',
                'desc_tip' => false,
            ),
            'alipay_public_cert' => array(
                'title' => __( 'Alipay public key certificate (PEM)', 'wei-alipay'),
                'type' => 'textarea',
                'description' => __( 'Certificate mode only: paste full PEM content of alipayCertPublicKey_RSA2.crt.', 'wei-alipay'),
                'css' => 'min-height: 100px;',
                'placeholder' => '-----BEGIN CERTIFICATE-----',
                'desc_tip' => false,
            ),
            'alipay_root_cert' => array(
                'title' => __( 'Alipay root certificate (PEM)', 'wei-alipay'),
                'type' => 'textarea',
                'description' => __( 'Certificate mode only: paste full PEM content of alipayRootCert.crt.', 'wei-alipay'),
                'css' => 'min-height: 100px;',
                'placeholder' => '-----BEGIN CERTIFICATE-----',
                'desc_tip' => false,
            ),
            
            'environment_title' => array(
                'title' => __( 'Environment and logging', 'wei-alipay'),
                'type' => 'title',
                'description' => __( 'Choose the provider environment and diagnostic logging.', 'wei-alipay'),
            ),
            'sandbox' => array(
                'title' => __( 'Sandbox mode', 'wei-alipay'),
                'type' => 'checkbox',
                'label' => __( 'Enable sandbox mode', 'wei-alipay'),
                'default' => 'no',
                'description' => sprintf(
                    /* translators: %s: link to the Alipay sandbox environment */
                    __( 'Enable sandbox mode for testing, using the configuration in %s.', 'wei-alipay'),
                    '<a href="https://openhome.alipay.com/platform/appDaily.htm" target="_blank" rel="noopener noreferrer">' . __( 'Alipay sandbox environment', 'wei-alipay' ) . '</a>'
                ),
                'desc_tip' => false,
            ),
            'debug' => array(
                'title' => __( 'Debug logging', 'wei-alipay'),
                'type' => 'checkbox',
                'label' => __( 'Enable logging', 'wei-alipay'),
                'default' => 'no',
                'description' => sprintf(
                    /* translators: %s: log file path */
                    __( 'Record Alipay events in %s<br/><strong>Note: This may record personal information. We recommend using it only for debugging purposes and deleting the logs after completion.</strong>', 'wei-alipay'),
                    '<code>' . WC_Log_Handler_File::get_log_file_path($this->id) . '</code>'
                ),
                'desc_tip' => false,
            ),

        );

        // 将“支付增强功能”分组提前到“环境与调试”之后
        $this->add_payment_enhancement_settings();

        // 后续是“高级设置”和“订阅与自动续费（实验性）”
        $this->form_fields = array_merge(
            $this->form_fields,
            array(
                'advanced_settings_title' => array(
                    'title' => __( 'Advanced settings', 'wei-alipay'),
                    'type' => 'title',
                    'description' => __( 'Configure currency conversion and test the provider connection.', 'wei-alipay'),
                ),
            )
        );

            // Subscriptions & Auto-renew (Experimental)

        // 订阅与自动续费（实验性）分组与字段
        $this->form_fields['subscriptions_title'] = array(
            'title' => __( 'Subscriptions and automatic renewal (experimental)', 'wei-alipay'),
            'type'  => 'title',
            'description' => __( 'Supports automatic renewal for WooCommerce Subscriptions after an Alipay agreement debit product is active.', 'wei-alipay'),
        );
        $this->form_fields['enable_auto_renew'] = array(
            'title' => __( 'Enable automatic renewal', 'wei-alipay'),
            'type'  => 'checkbox',
            'label' => __( 'Renew subscriptions using Alipay agreement debit', 'wei-alipay'),
            'default' => 'no',
        );
        $this->form_fields['agreement_product_code'] = array(
            'title' => __( 'Agreement debit product code', 'wei-alipay'),
            'type'  => 'text',
            'default' => 'CYCLE_PAY_AUTH',
            'description' => __( 'Product code used for signing and agreement debit. Enabled products vary by merchant and may be overridden with a filter.', 'wei-alipay'),
            'desc_tip' => true,
        );
        $this->form_fields['auto_renew_subject_prefix'] = array(
            'title' => __( 'Renewal order title prefix', 'wei-alipay'),
            'type'  => 'text',
            'default' => __( 'Subscription renewal', 'wei-alipay'),
        );
        
        // 仅当安装并启用了 WooCommerce Subscriptions 时，展示自动续费设置
        if ( ! ( class_exists('WC_Subscriptions') || function_exists('wcs_order_contains_subscription') || function_exists('wcs_is_subscription') ) ) {
            unset(
                $this->form_fields['enable_auto_renew'],
                $this->form_fields['agreement_product_code'],
                $this->form_fields['auto_renew_subject_prefix']
            );
            if ( isset( $this->form_fields['subscriptions_title'] ) ) {
                $this->form_fields['subscriptions_title']['description'] = __( 'WooCommerce Subscriptions must be installed and enabled to set up auto-renewal.', 'wei-alipay' );
            }
        }

        if (!in_array($this->current_currency, $this->supported_currencies, true)) {
            $current_rate = $this->get_option('exchange_rate', '7.0');
            $description = sprintf(
                /* translators: %1$s: store currency code (also used for %2$s). %3$s: current exchange rate against Chinese Yuan. */
                __( 'Set the exchange rate to CNY (1 %2$s = %3$s CNY) for store currency %1$s.', 'wei-alipay'),
                $this->current_currency,
                $this->current_currency,
                $current_rate
            );

            $this->form_fields['exchange_rate'] = array(
                'title' => __( 'Exchange rate', 'wei-alipay'),
                'type' => 'number',
                'css' => 'width: 120px;',
                'default' => '7.0',
                'custom_attributes' => array(
                    'step' => '0.01',
                    'min' => '0.01',
                ),
                'desc_tip' => $description,
            );
        }
        
        $this->form_fields['test_connection'] = array(
            'title' => __( 'Test connection', 'wei-alipay'),
            'type' => 'test_connection',
            'description' => __( 'Send a test query to the configured Alipay environment.', 'wei-alipay'),
            'desc_tip' => false,
        );
    }

    /**
     * Add payment enhancement settings
     */
    protected function add_payment_enhancement_settings()
    {
        // 支付增强功能标题
        $this->form_fields['payment_enhancement_title'] = array(
            'title' => __( 'Payment reliability', 'wei-alipay'),
            'type' => 'title',
            'description' => __( 'Configure status queries, unpaid-order timeouts, payment polling and webhook retries.', 'wei-alipay'),
        );
        
        // 订单状态自动查询
        $this->form_fields['enable_order_query'] = array(
            'title' => __( 'Automatic order-status queries', 'wei-alipay'),
            'type' => 'checkbox',
            'label' => __( 'Enable automatic queries', 'wei-alipay'),
            'default' => 'yes',
            'description' => __( 'Query pending orders so a completed payment is not left unsynchronized.', 'wei-alipay'),
            'desc_tip' => false,
        );
        
        $this->form_fields['order_query_interval'] = array(
            'title' => __( 'Query interval', 'wei-alipay'),
            'type' => 'select',
            'default' => '5',
            'options' => array(
                '5' => __( '5 minutes', 'wei-alipay'),
                '10' => __( '10 minutes', 'wei-alipay'),
                '15' => __( '15 minutes', 'wei-alipay'),
                '30' => __( '30 minutes', 'wei-alipay'),
            ),
            'description' => __( 'Interval between scheduled status queries for pending orders.', 'wei-alipay'),
            'desc_tip' => true,
        );
        
        $this->form_fields['order_query_time_range'] = array(
            'title' => __( 'Query time window', 'wei-alipay'),
            'type' => 'select',
            'default' => '24',
            'options' => array(
                '6' => __( 'Within 6 hours', 'wei-alipay'),
                '12' => __( 'Within 12 hours', 'wei-alipay'),
                '24' => __( 'Within 24 hours', 'wei-alipay'),
                '48' => __( 'Within 48 hours', 'wei-alipay'),
                '72' => __( 'Within 72 hours', 'wei-alipay'),
            ),
            'description' => __( 'Query only orders created within this time window.', 'wei-alipay'),
            'desc_tip' => true,
        );
        
        // 订单超时自动取消
        $this->form_fields['enable_order_timeout'] = array(
            'title' => __( 'Unpaid-order timeout', 'wei-alipay'),
            'type' => 'checkbox',
            'label' => __( 'Cancel unpaid orders after timeout', 'wei-alipay'),
            'default' => 'yes',
            'description' => __( 'Cancel unpaid orders after the configured timeout and release their inventory.', 'wei-alipay'),
            'desc_tip' => false,
        );
        
        $this->form_fields['order_timeout'] = array(
            'title' => __( 'Order timeout (minutes)', 'wei-alipay'),
            'type' => 'number',
            'default' => '30',
            'description' => __( 'Unpaid orders are cancelled after this many minutes.', 'wei-alipay'),
            'desc_tip' => true,
            'custom_attributes' => array(
                'min' => '5',
                'max' => '1440',
                'step' => '5',
            ),
            'css' => 'width: 100px;',
        );
        
        // 支付状态实时反馈
        $this->form_fields['enable_payment_polling'] = array(
            'title' => __( 'Payment status polling', 'wei-alipay'),
            'type' => 'checkbox',
            'label' => __( 'Enable payment polling', 'wei-alipay'),
            'default' => 'yes',
            'description' => __( 'Poll for payment completion without requiring the customer to refresh the page.', 'wei-alipay'),
            'desc_tip' => false,
        );
        
        $this->form_fields['polling_interval'] = array(
            'title' => __( 'Polling interval (seconds)', 'wei-alipay'),
            'type' => 'number',
            'default' => '3',
            'description' => __( 'Seconds between payment-status queries.', 'wei-alipay'),
            'desc_tip' => true,
            'custom_attributes' => array(
                'min' => '2',
                'max' => '10',
                'step' => '1',
            ),
            'css' => 'width: 100px;',
        );
        
        $this->form_fields['polling_max_attempts'] = array(
            'title' => __( 'Maximum polling attempts', 'wei-alipay'),
            'type' => 'number',
            'default' => '60',
            'description' => __( 'Stop polling after this many attempts.', 'wei-alipay'),
            'desc_tip' => true,
            'custom_attributes' => array(
                'min' => '10',
                'max' => '120',
                'step' => '10',
            ),
            'css' => 'width: 100px;',
        );
        
        // Webhook 重试机制
        $this->form_fields['enable_webhook_retry'] = array(
            'title' => __( 'Webhook retries', 'wei-alipay'),
            'type' => 'checkbox',
            'label' => __( 'Enable webhook retries', 'wei-alipay'),
            'default' => 'yes',
            'description' => __( 'Record failed Alipay notifications and retry them automatically.', 'wei-alipay'),
            'desc_tip' => false,
        );
        
        $this->form_fields['webhook_max_retries'] = array(
            'title' => __( 'Maximum retry attempts', 'wei-alipay'),
            'type' => 'number',
            'default' => '5',
            'description' => __( 'Maximum attempts after a webhook failure.', 'wei-alipay'),
            'desc_tip' => true,
            'custom_attributes' => array(
                'min' => '1',
                'max' => '10',
                'step' => '1',
            ),
            'css' => 'width: 100px;',
        );
        
        $this->form_fields['webhook_retry_interval'] = array(
            'title' => __( 'Retry interval', 'wei-alipay'),
            'type' => 'select',
            'default' => '10',
            'options' => array(
                '5' => __( '5 minutes', 'wei-alipay'),
                '10' => __( '10 minutes', 'wei-alipay'),
                '15' => __( '15 minutes', 'wei-alipay'),
                '30' => __( '30 minutes', 'wei-alipay'),
                '60' => __( '1 hour', 'wei-alipay'),
            ),
            'description' => __( 'Minimum interval between retry attempts.', 'wei-alipay'),
            'desc_tip' => true,
        );
        
        $this->form_fields['webhook_log_retention'] = array(
            'title' => __( 'Log retention', 'wei-alipay'),
            'type' => 'select',
            'default' => '30',
            'options' => array(
                '7' => __( '7 days', 'wei-alipay'),
                '15' => __( '15 days', 'wei-alipay'),
                '30' => __( '30 days', 'wei-alipay'),
                '60' => __( '60 days', 'wei-alipay'),
                '90' => __( '90 days', 'wei-alipay'),
                '0' => __( 'Keep forever', 'wei-alipay'),
            ),
            'description' => __( 'Delete webhook logs after the selected retention period.', 'wei-alipay'),
            'desc_tip' => true,
        );
    }
    
    public function generate_test_connection_html($key, $data)
    {
        $field_key = $this->get_field_key($key);
        $defaults = array(
            'title' => '',
            'description' => '',
        );

        $data = wp_parse_args($data, $defaults);

        ob_start();
        ?>
        <tr valign="top">
            <th scope="row" class="titledesc">
                <label for="<?php echo esc_attr($field_key); ?>"><?php echo wp_kses_post($data['title']); ?></label>
            </th>
            <td class="forminp">
                <fieldset>
                    <legend class="screen-reader-text"><span><?php echo wp_kses_post($data['title']); ?></span></legend>
                    <?php wp_nonce_field('_woo_alipay_test_nonce', 'woo_alipay_nonce'); ?>
                    <button type="button" class="button button-secondary" id="wei-alipay-test-connection">
                        <?php echo esc_html__( 'Test connection', 'wei-alipay' ); ?>
                    </button>
                    <span class="spinner" aria-hidden="true"></span>
                    <div id="wei-alipay-test-result" class="notice inline" role="status" aria-live="polite" hidden></div>
                    <?php echo wp_kses_post( $this->get_description_html( $data ) ); ?>
                </fieldset>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /*******************************************************************
     * Protected methods
     *******************************************************************/

    protected function is_wooalipay_enabled()
    {
        $alipay_options = get_option('woocommerce_alipay_settings', array());

        return isset($alipay_options['enabled']) && ('yes' === $alipay_options['enabled']);
    }

    public function validate_settings()
    {
        $valid = true;

        if ($this->requires_exchange_rate() && !$this->exchange_rate) {
            $valid = false;
        }

        return $valid;
    }

    public function requires_exchange_rate()
    {
        $currency = $this->multi_currency_enabled ? get_woocommerce_currency() : $this->current_currency;

        return !in_array($currency, $this->supported_currencies, true);
    }

    /*******************************************************************
     * Public methods
     *******************************************************************/

    public function is_available()
    {
        $is_available = ('yes' === $this->enabled) ? true : false;

        if (!$is_available) {
            return false;
        }

        if ('yes' === $this->get_option('sandbox')) {
            return true;
        }

        if ($this->multi_currency_enabled) {
            if (
                !in_array(get_woocommerce_currency(), $this->supported_currencies, true) &&
                !$this->exchange_rate
            ) {
                $is_available = false;
            }
        } elseif (
            !in_array($this->current_currency, $this->supported_currencies, true) &&
            !$this->exchange_rate
        ) {
            $is_available = false;
        }

        return $is_available;
    }

    public function process_admin_options()
    {
        $saved = parent::process_admin_options();

        if ('yes' !== $this->get_option('debug', 'no')) {

            if (empty(self::$log)) {
                self::$log = wc_get_logger();
            }

            self::$log->clear(self::GATEWAY_ID);
        }

        return $saved;
    }

    public function remember_refund_info($refund, $args)
    {
        $prefix = '';
        $suffix = '-' . current_time('timestamp');

        if (is_multisite()) {
            $prefix = get_current_blog_id() . '-';
        }

        self::$refund_id = str_pad($prefix . $refund->get_id() . $suffix, 64, '0', STR_PAD_LEFT);
    }

    public function process_refund($order_id, $amount = null, $reason = '')
    {
        $order = new WC_Order($order_id);

        if (!$this->can_refund_order($order)) {
            return new WP_Error('error', __('Refund failed', 'wei-alipay') . ' - ' . $this->refundable_status['reason']);
        }

        Wei_Alipay::require_lib('refund');

        $trade_no = $order->get_transaction_id();
        $total = $this->maybe_convert_amount($order->get_total());
        $amount = $this->maybe_convert_amount($amount);

        $amount_minor = Alipay_SDK_Helper::amount_to_minor_units($amount);
        $total_minor = Alipay_SDK_Helper::amount_to_minor_units($total);
        if (false === $amount_minor || false === $total_minor || $amount_minor <= 0 || $amount_minor > $total_minor) {
            return new WP_Error('error', __('Refund failed - incorrect refund amount (must be more than 0 and less than the total amount of the order).', 'wei-alipay'));
        }

        // Use the exact merchant order number submitted to Alipay.
        $out_trade_no = (string) $order->get_meta('_alipay_out_trade_no');
        if (!$out_trade_no) {
            $out_trade_no = (string) $order->get_meta('alipay_initalRequest');
        }
        if (!$out_trade_no) {
            return new WP_Error('error', __('Refund failed - original Alipay merchant order number is missing.', 'wei-alipay'));
        }
        
        // 生成退款ID（如果self::$refund_id为空）
        if (empty(self::$refund_id)) {
            $prefix = is_multisite() ? get_current_blog_id() . '-' : '';
            $suffix = '-' . current_time('timestamp');
            self::$refund_id = str_pad($prefix . $order_id . $suffix, 64, '0', STR_PAD_LEFT);
        }

        $processed_refunds = array_values(
            array_filter(
                (array) $order->get_meta('_alipay_processed_refund_requests'),
                static function( $request_id ) {
                    return is_string( $request_id ) && '' !== $request_id;
                }
            )
        );
        if (in_array(self::$refund_id, $processed_refunds, true)) {
            self::$refund_id = null;
            return true;
        }

        $refund_lock = Alipay_SDK_Helper::acquire_lock('refund', self::$refund_id, 60);
        if (false === $refund_lock) {
            self::$refund_id = null;
            return new WP_Error('refund_in_progress', __('A refund with this request ID is already being processed.', 'wei-alipay'));
        }

        $refund_request_id = self::$refund_id;
        try {
            $refund_result = $this->do_refund($out_trade_no, $trade_no, $amount, $refund_request_id, $reason, $order_id);
            if (!$refund_result instanceof WP_Error) {
                $result = true;

                // Persist the successful request while still holding the lock. Releasing
                // before save creates a window for the same refund to be submitted again.
                $processed_refunds[] = $refund_request_id;
                $order->update_meta_data('_alipay_processed_refund_requests', array_values(array_unique($processed_refunds)));
                $order->save();

                $order->add_order_note(
                    sprintf(
                    /* translators: %1$s: Refund amount, %2$s: Payment method title, %3$s: Refund ID */
                        __('Refunded %1$s via %2$s - Refund ID: %3$s', 'wei-alipay'),
                        $amount,
                        $this->method_title,
                        '#' . ltrim($refund_request_id, '0')
                    )
                );
            } else {
                $result = $refund_result;
            }
        } finally {
            Alipay_SDK_Helper::release_lock('refund', $refund_request_id, $refund_lock);
        }

        self::$refund_id = null;

        return $result;
    }

    public function can_refund_order($order)
    {
        $this->refundable_status = array(
            'refundable' => (bool)$order,
            'code' => ((bool)$order) ? 'ok' : 'invalid_order',
            'reason' => ((bool)$order) ? '' : __('Invalid order', 'wei-alipay'),
        );

        if ($order) {
            $alipay_transaction_closed = $order->meta_exists('alipay_transaction_closed');

            if ($alipay_transaction_closed) {
                $this->refundable_status['refundable'] = false;
                $this->refundable_status['code'] = 'alipay_transaction_closed';
                $this->refundable_status['reason'] = __('Alipay closed the transaction ; the refund needs to be handled by other means.', 'wei-alipay');
            } elseif (!$order->get_transaction_id()) {
                $this->refundable_status['refundable'] = false;
                $this->refundable_status['code'] = 'transaction_id';
                $this->refundable_status['reason'] = __('transaction not found.', 'wei-alipay');
            }
        }

        return $this->refundable_status['refundable'];
    }

    protected function maybe_convert_amount($amount)
    {
        $exchange_rate = $this->get_option('exchange_rate');
        $current_currency = get_option('woocommerce_currency');

        if (
            !in_array($current_currency, $this->supported_currencies, true) &&
            is_numeric($exchange_rate)
        ) {
            $amount = (int)($amount * 100);
            $amount = round($amount * $exchange_rate, 2);
            $amount = round(($amount / 100), 2);
        }

        return number_format($amount, 2, '.', '');
    }

    protected function do_refund($out_trade_no, $trade_no, $amount, $refund_id, $reason, $order_id = 0)
    {
        $refund_request_builder = new AlipayTradeRefundContentBuilder();

        $refund_request_builder->setOutTradeNo($out_trade_no);
        $refund_request_builder->setTradeNo($trade_no);
        $refund_request_builder->setRefundAmount($amount);
        $refund_request_builder->setOutRequestNo($refund_id);
        $refund_request_builder->setRefundReason(esc_html($reason));

        $config = $this->get_config($order_id);
        $aop = new AlipayTradeService($config);
        $response = $aop->Refund($refund_request_builder);

        $response_code = isset($response->code) ? (string) $response->code : '';
        $response_context = array(
            'code'         => $response_code,
            'sub_code'     => isset($response->sub_code) ? (string) $response->sub_code : '',
            'out_trade_no' => isset($response->out_trade_no) ? (string) $response->out_trade_no : '',
            'trade_no'     => isset($response->trade_no) ? (string) $response->trade_no : '',
            'refund_fee'   => isset($response->refund_fee) ? (string) $response->refund_fee : '',
            'fund_change'  => isset($response->fund_change) ? (string) $response->fund_change : '',
        );

        if ('10000' !== $response_code) {
            self::log(__METHOD__ . ' Refund Error', 'error', false, $response_context);
            $message = isset($response->sub_msg) ? (string) $response->sub_msg : (isset($response->msg) ? (string) $response->msg : __('Unknown Alipay refund error.', 'wei-alipay'));
            $result = new WP_Error('error', $message);
        } elseif (!isset($response->out_trade_no, $response->trade_no, $response->refund_fee)
            || !hash_equals((string) $out_trade_no, (string) $response->out_trade_no)
            || !hash_equals((string) $trade_no, (string) $response->trade_no)
            || !Alipay_SDK_Helper::amounts_equal($amount, $response->refund_fee)) {
            self::log(__METHOD__ . ' Refund response context mismatch', 'error', true, $response_context);
            $result = new WP_Error('refund_context_mismatch', __('Alipay refund response does not match the refund request.', 'wei-alipay'));
        } else {
            self::log(__METHOD__ . ' Refund Result', 'info', false, $response_context);
            $result = $response;
        }

        return $result;
    }

    protected function get_config($order_id = 0)
    {
        $order = (0 === $order_id) ? false : new WC_Order($order_id);
        $config = array(
            'app_id' => $this->get_option('appid'),
            'seller_id' => $this->get_option('seller_id'),
            'merchant_private_key' => $this->get_option('private_key'),
            'notify_url' => apply_filters('woo_alipay_gateway_notify_url', $this->notify_url, $order_id),
            'return_url' => apply_filters('woo_alipay_gateway_return_url', ($order) ? $order->get_checkout_order_received_url() : get_home_url()),
            'charset' => $this->charset,
            'sign_type' => 'RSA2',
            'gatewayUrl' => ('yes' === $this->get_option('sandbox')) ? self::GATEWAY_SANDBOX_URL : self::GATEWAY_URL,
            'alipay_public_key' => Alipay_SDK_Helper::resolve_verify_key($this->settings),
            'sign_credential_mode' => Alipay_SDK_Helper::credential_mode($this->settings),
            'app_public_cert' => $this->get_option('app_public_cert'),
            'alipay_public_cert' => $this->get_option('alipay_public_cert'),
            'alipay_root_cert' => $this->get_option('alipay_root_cert'),
        );

        return $config;
    }

    protected static function log($message, $level = 'info', $force = false, $context = array())
    {
        if (self::$log_enabled || $force) {
            if (empty(self::$log)) {
                self::$log = wc_get_logger();
            }

            $default_context = array(
                'source' => self::GATEWAY_ID,
                'timestamp' => current_time('mysql'),
                'user_id' => get_current_user_id(),
                'ip_address' => WC_Geolocation::get_ip_address(),
            );

            $context = array_merge($default_context, $context);
            
            if (is_array($message) || is_object($message)) {
                $message = wc_print_r($message, true);
            }

            self::$log->log($level, $message, $context);
        }
    }

    public function sanitize_user_strict($username, $raw_username, $strict)
    {

        if (!$strict) {

            return $username;
        }

        return sanitize_user(stripslashes($raw_username), false);
    }

    public function missing_exchange_rate_notice()
    {
        $message = __('Alipay is enabled, but the store currency is not set to Chinese Yuan.', 'wei-alipay');
        // translators: %1$s is the URL of the link and %2$s is the currency name
        $message .= __(' Please <a href="%1$s">set the %2$s against the Chinese Yuan exchange rate</a>.', 'wei-alipay');

        // wenpai-lint-disable-next-line -- WooCommerce/submenu admin.php route
        $page = 'admin.php?page=wc-settings&tab=checkout&section=alipay#woocommerce_alipay_exchange_rate';
        $url = admin_url($page);

        $currency = $this->multi_currency_enabled ? get_woocommerce_currency() : $this->current_currency;
        echo '<div class="notice notice-error inline wei-alipay-settings-notice" role="alert"><p>' . wp_kses_post(sprintf($message, esc_url($url), esc_html($currency))) . '</p></div>';
    }

    public function get_icon()
    {

        return '<span class="alipay"></span>';
    }

    public function receipt_page($order_id)
    {
        $order = new WC_Order($order_id);

        if (!$order || $order->is_paid()) {
            return;
        }

        Wei_Alipay::require_lib($this->is_mobile() ? 'payment_mobile' : 'payment_computer');

        $total = $this->maybe_convert_amount($order->get_total());

        if ($this->is_mobile()) {
            $pay_request_builder = new AlipayTradeWapPayContentBuilder();
        } else {
            $pay_request_builder = new AlipayTradePagePayContentBuilder();
        }

        $pay_request_builder->setBody($this->get_order_title($order, true));
        $pay_request_builder->setSubject($this->get_order_title($order));
        $pay_request_builder->setTotalAmount($total);
        $out_trade_no = (string) $order->get_meta('_alipay_out_trade_no');
        if (!$out_trade_no) {
            $out_trade_no = Alipay_SDK_Helper::generate_out_trade_no($order_id, 'WooA');
            $order->update_meta_data('_alipay_out_trade_no', $out_trade_no);
            // Retain the legacy key for upgrade compatibility.
            $order->update_meta_data('alipay_initalRequest', $out_trade_no);
            $order->save();
        }
        $pay_request_builder->setOutTradeNo($out_trade_no);

        if ($this->is_mobile()) {
            $pay_request_builder->setTimeExpress('15m');
        }

        $config = $this->get_config($order_id);
        $aop = new AlipayTradeService($config);
        $dispatcher_form = false;
        global $wpdb;

        try {
            ob_start();

            if ($this->is_mobile()) {
                $html = $aop->wapPay($pay_request_builder, $config['return_url'], $config['notify_url']);
            } else {
                $html = $aop->pagePay($pay_request_builder, $config['return_url'], $config['notify_url']);
            }

            set_query_var('dispatcher_form', ob_get_clean());

        } catch (Exception $e) {
            $message = ' Caught an exception when trying to generate the Alipay redirection form: ';
            self::log(__METHOD__ . $message . wc_print_r($e, true), 'error');
            $order->update_status('failed', $e->getMessage());
            WC()->cart->empty_cart();
        }

        ob_start();

        Wei_Alipay::locate_template('redirected-pay.php', true, true);

        $html = ob_get_clean();

        echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SDK-generated, locally signed Alipay dispatch form; escaping would invalidate fields and auto-submit.
    }

    protected function is_mobile()
    {
        return wp_is_mobile();
    }

    protected function get_order_title($order, $desc = false)
    {
        $title = get_option('blogname');
        $order_items = $order->get_items();

        if ($order_items && 0 < count($order_items)) {
            $title = '#' . $order->get_id() . ' ';
            $index = 0;
            foreach ($order_items as $item_id => $item) {

                if ($index > 0 && !$desc) {
                    $title .= '...';

                    break;
                } else {

                    if (0 < $index) {
                        $title .= '; ';
                    }

                    $title .= $item['name'];
                }

                $index++;
            }
        }

        $title = str_replace('%', '', $title);

        if ($desc && 128 < mb_strlen($title)) {
            $title = mb_substr($title, 0, 125) . '...';
        } elseif (256 < mb_strlen($title)) {
            $title = mb_substr($title, 0, 253) . '...';
        }

        return $title;
    }

    public function admin_options()
    {
        echo '<h3>' . esc_html(__('Wei Alipay Payment Gateway', 'wei-alipay'));
        if ( function_exists( 'wc_back_link' ) ) {
            wc_back_link( __( 'Return to Wei Alipay', 'wei-alipay' ), Wei_Alipay_Shell::page_url( 'wei-alipay', array( 'view' => 'payments' ) ) );
        }
        echo '</h3>';
        echo '<p>' . esc_html(__('Alipay is a simple, secure and fast online payment method.', 'wei-alipay')) . '</p>';
        
		echo '<nav class="nav-tab-wrapper wei-alipay-settings-tabs" aria-label="' . esc_attr__( 'Gateway settings sections', 'wei-alipay' ) . '">';
		foreach ( array(
			'wei-alipay-section-tools'                     => __( 'Endpoints', 'wei-alipay' ),
			'woocommerce_alipay_basic_settings_title'      => __( 'Basic', 'wei-alipay' ),
			'woocommerce_alipay_alipay_config_title'       => __( 'Credentials', 'wei-alipay' ),
			'woocommerce_alipay_environment_title'         => __( 'Environment', 'wei-alipay' ),
			'woocommerce_alipay_payment_enhancement_title' => __( 'Reliability', 'wei-alipay' ),
			'woocommerce_alipay_advanced_settings_title'   => __( 'Advanced', 'wei-alipay' ),
			'woocommerce_alipay_subscriptions_title'       => __( 'Subscriptions', 'wei-alipay' ),
		) as $section_id => $section_label ) {
			echo '<a class="nav-tab" href="#' . esc_attr( $section_id ) . '">' . esc_html( $section_label ) . '</a>';
		}
		echo '</nav>';

		echo '<section class="wei-alipay-settings-notices" aria-label="' . esc_attr__( 'Gateway notifications', 'wei-alipay' ) . '">';
		echo '<div class="notice notice-info inline wei-alipay-settings-notice" role="status"><p>';
		echo wp_kses_post(
			sprintf(
				/* translators: %1$s: link to the official documentation */
				__( 'Need help configuring the gateway? See the %1$s.', 'wei-alipay' ),
				'<a href="https://www.weixiaoduo.com/document/" target="_blank" rel="noopener noreferrer">' . esc_html__( 'official documentation', 'wei-alipay' ) . '</a>'
			)
		);
		echo '</p></div>';
		Wei_Alipay_Secret_Store::render_health_notice();
		if ( $this->requires_exchange_rate() && ! $this->exchange_rate ) {
			$this->missing_exchange_rate_notice();
		}
		echo '</section>';


        // 实用端点与工具
        $notify_url = apply_filters( 'woo_alipay_gateway_notify_url', $this->notify_url, 0 );
        echo '<div class="card">';
        echo '<h2 id="wei-alipay-section-tools" tabindex="-1">' . esc_html__( 'Tools and endpoints', 'wei-alipay' ) . '</h2>';
        echo '<p>' . esc_html__( 'Payment notification URL (configure as the payment result notification URL in Alipay Open Platform)', 'wei-alipay' ) . '</p>';
        echo '<p><code id="wei-alipay-notify-url">' . esc_html( $notify_url ) . '</code> ';
        echo '<button type="button" class="button" data-wei-copy="#wei-alipay-notify-url">' . esc_html__( 'Copy', 'wei-alipay' ) . '</button></p>';

        // 若支持订阅，展示签约相关端点
        $subs_available = ( class_exists('WC_Subscriptions') || function_exists('wcs_order_contains_subscription') || function_exists('wcs_is_subscription') );
        if ( $subs_available ) {
            $start_url   = WC()->api_request_url( 'WC_Alipay_Agreement_Start' );
            $notify_agre = WC()->api_request_url( 'WC_Alipay_Agreement_Notify' );
            $return_agre = WC()->api_request_url( 'WC_Alipay_Agreement_Return' );
            echo '<hr/>';
            echo '<p>' . esc_html__( 'Agreement endpoints for Alipay authorization and callbacks', 'wei-alipay' ) . '</p>';
            echo '<ul class="ul-disc">';
            echo '<li>' . esc_html__( 'Signing start', 'wei-alipay' ) . ': <code id="wei-alipay-sign-start">' . esc_html( $start_url ) . '</code> <button type="button" class="button" data-wei-copy="#wei-alipay-sign-start">' . esc_html__( 'Copy', 'wei-alipay' ) . '</button></li>';
            echo '<li>' . esc_html__( 'Signing notification', 'wei-alipay' ) . ': <code id="wei-alipay-sign-notify">' . esc_html( $notify_agre ) . '</code> <button type="button" class="button" data-wei-copy="#wei-alipay-sign-notify">' . esc_html__( 'Copy', 'wei-alipay' ) . '</button></li>';
            echo '<li>' . esc_html__( 'Signing return', 'wei-alipay' ) . ': <code id="wei-alipay-sign-return">' . esc_html( $return_agre ) . '</code> <button type="button" class="button" data-wei-copy="#wei-alipay-sign-return">' . esc_html__( 'Copy', 'wei-alipay' ) . '</button></li>';
            echo '</ul>';
        }
        echo '</div>';

        echo '<table class="form-table wei-alipay-settings">';
        $this->generate_settings_html();
        echo '</table>';
    }


    // Provider state methods for WooCommerce Payments list badges
    public function is_account_connected() {
        return Alipay_SDK_Helper::has_valid_credentials( array( 'appid' => $this->get_option('appid'), 'private_key' => $this->get_option('private_key'), 'public_key' => $this->get_option('public_key'), 'sign_credential_mode' => $this->get_option('sign_credential_mode', 'public_key'), 'app_public_cert' => $this->get_option('app_public_cert'), 'alipay_public_cert' => $this->get_option('alipay_public_cert'), 'alipay_root_cert' => $this->get_option('alipay_root_cert') ) );
    }

    public function needs_setup() {
        return ! $this->is_account_connected();
    }

    public function is_test_mode() {
        return 'yes' === $this->get_option('sandbox');
    }

    public function check_alipay_response()
    {
        $response_data = wp_unslash($_POST); // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $out_trade_no  = isset($response_data['out_trade_no']) && is_scalar($response_data['out_trade_no']) ? (string) $response_data['out_trade_no'] : '';
        $trade_status  = isset($response_data['trade_status']) && is_scalar($response_data['trade_status']) ? (string) $response_data['trade_status'] : '';
        $transaction_id = isset($response_data['trade_no']) && is_scalar($response_data['trade_no']) ? (string) $response_data['trade_no'] : '';
        $error = '';

        $request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
        if ('post' !== $request_method || !$out_trade_no) {
            $error = 'invalid_request';
            do_action('woo_alipay_webhook_processed', $out_trade_no, false, $error);
            echo 'fail';
            exit;
        }

        $config = $this->get_config();
        $signature_valid = Alipay_SDK_Helper::verify_notify($response_data, (string) $config['alipay_public_key']);

        // Locate only after signature verification. Invalid callbacks must never mutate an order.
        $order = false;
        $order_id = 0;
        $stored_out_trade_no = '';
        if ($signature_valid) {
            $lookup = Alipay_SDK_Helper::find_order_by_out_trade_no($out_trade_no, array('alipay'));
            if ($lookup instanceof WC_Order) {
                $order = $lookup;
                $order_id = $order->get_id();
            } elseif (is_wp_error($lookup) && 'order_not_found' !== $lookup->get_error_code()) {
                $error = $lookup->get_error_code();
            }
        }
        if ($signature_valid && !$error && !$order && preg_match('/^(?:WooA|SubR)(\d+)(?:-|$)/', $out_trade_no, $matches)) {
            $order_id = absint($matches[1]);
            $order = wc_get_order($order_id);
        }

        if (!$signature_valid) {
            $error = 'invalid_response_signature';
        } elseif (!($order instanceof WC_Order)) {
            $error = 'order_not_found';
        } elseif ('alipay' !== $order->get_payment_method()) {
            $error = 'mismatched_payment_method';
        } else {
            $stored_out_trade_no = (string) $order->get_meta('_alipay_out_trade_no');
            if (!$stored_out_trade_no) {
                $stored_out_trade_no = (string) $order->get_meta('alipay_initalRequest');
            }
            $context_check = Alipay_SDK_Helper::validate_notify_context(
                $response_data,
                $order,
                (string) $config['app_id'],
                $this->maybe_convert_amount($order->get_total()),
                $stored_out_trade_no,
                array('alipay'),
                (string) $this->get_option('seller_id', ''),
                (int) apply_filters('woo_alipay_notify_max_age', 3 * DAY_IN_SECONDS, $order)
            );
            if (is_wp_error($context_check)) {
                $error = $context_check->get_error_code();
            } else {
                $transition = Alipay_SDK_Helper::validate_notify_transition($order, $trade_status);
                if (is_wp_error($transition)) {
                    $error = $transition->get_error_code();
                }
            }
        }

        if ($error) {
            self::log(__METHOD__ . ' rejected callback: ' . $error, 'warning', true, array(
                'order_id'     => $order_id,
                'out_trade_no' => $out_trade_no,
                'trade_status' => $trade_status,
            ));
            do_action('woo_alipay_webhook_processed', $out_trade_no, false, $error);
            echo 'fail';
            exit;
        }

        $lock_token = Alipay_SDK_Helper::acquire_lock('notify', $out_trade_no, 30);
        if (false === $lock_token) {
            do_action('woo_alipay_webhook_processed', $out_trade_no, false, 'concurrent_notify');
            echo 'fail';
            exit;
        }

        // Reload after acquiring the lock so a concurrent callback cannot use stale order state.
        $order = wc_get_order($order_id);
        $locked_context = Alipay_SDK_Helper::validate_notify_context(
            $response_data,
            $order,
            (string) $config['app_id'],
            $this->maybe_convert_amount($order->get_total()),
            $stored_out_trade_no,
            array('alipay'),
            (string) $this->get_option('seller_id', ''),
            (int) apply_filters('woo_alipay_notify_max_age', 3 * DAY_IN_SECONDS, $order)
        );
        $transition = is_wp_error($locked_context) ? $locked_context : Alipay_SDK_Helper::validate_notify_transition($order, $trade_status);
        if (is_wp_error($transition)) {
            Alipay_SDK_Helper::release_lock('notify', $out_trade_no, $lock_token);
            do_action('woo_alipay_webhook_processed', $out_trade_no, false, $transition->get_error_code());
            echo 'fail';
            exit;
        }

        // Keep a bounded, non-sensitive receipt instead of persisting the full signed payload.
        $order->update_meta_data('_alipay_last_notify', array(
            'out_trade_no' => $out_trade_no,
            'trade_no'     => $transaction_id,
            'trade_status' => $trade_status,
            'total_amount' => Alipay_SDK_Helper::normalize_amount($response_data['total_amount']),
            'seller_id'    => (string) $response_data['seller_id'],
            'notify_id'    => isset($response_data['notify_id']) ? (string) $response_data['notify_id'] : '',
            'notify_time'  => (string) $response_data['notify_time'],
            'received_at'  => current_time('mysql', true),
        ));

        $accepted = true;
        if ('process_payment' === $transition) {
            if (!$order->is_paid()) {
                add_filter('woocommerce_valid_order_statuses_for_payment', array($this, 'valid_order_statuses_for_payment'), 10, 1);
                $order->payment_complete($transaction_id);
                remove_filter('woocommerce_valid_order_statuses_for_payment', array($this, 'valid_order_statuses_for_payment'), 10);
                $order->add_order_note(__('Alipay payment completed', 'wei-alipay'));
            }
            if ('TRADE_FINISHED' === $trade_status) {
                $order->update_meta_data('alipay_transaction_closed', true);
            }
        } elseif ('process_close' === $transition) {
            if (!$order->is_paid()) {
                $order->update_status('cancelled', __('Alipay closed the transaction and the order is no longer valid for payment.', 'wei-alipay'));
            }
            $order->update_meta_data('alipay_transaction_closed', true);
        }

        $order->save();
        self::log(__METHOD__ . ' callback processed', 'info', false, array(
            'order_id'     => $order_id,
            'out_trade_no' => $out_trade_no,
            'trade_status' => $trade_status,
        ));
        Alipay_SDK_Helper::release_lock('notify', $out_trade_no, $lock_token);
        do_action('woo_alipay_webhook_processed', $out_trade_no, $accepted, $error);
        echo $accepted ? 'success' : 'fail';
        exit;
    }

    protected function order_cancel($order)
    {

        if ('on-hold' === $order->get_status()) {
            $updated = $order->update_status('cancelled');

            if (!$updated) {

                return new WP_Error(__METHOD__, __('Update status event failed.', 'wei-alipay'));
            }
        }

        return true;
    }

    public function valid_order_statuses_for_payment($statuses)
    {
        $statuses[] = 'on-hold';

        return $statuses;
    }

    public function process_payment($order_id)
    {
        try {
            $order = wc_get_order($order_id);
            
            if (!$order) {
                throw new Exception(__('订单不存在', 'wei-alipay'));
            }

            if (!$this->validate_currency($order)) {
                throw new Exception(__('不支持的货币类型', 'wei-alipay'));
            }

            $order->update_status('pending', __('等待支付宝支付', 'wei-alipay'));

            $redirect = $order->get_checkout_payment_url(true);
            
            return array(
                'result' => 'success',
                'redirect' => $redirect,
            );
            
        } catch (Exception $e) {
            $this->log('Payment processing error: ' . $e->getMessage());
            $safe_message = __('暂时无法发起支付宝付款，请稍后重试或联系商家。', 'wei-alipay');
            wc_add_notice($safe_message, 'error');
            
            return array(
                'result' => 'failure',
                'messages' => $safe_message,
            );
        }
    }

    private function validate_currency($order)
    {
        $currency = $order->get_currency();
        
        if (in_array($currency, $this->supported_currencies, true)) {
            return true;
        }
        
        if ($this->requires_exchange_rate() && $this->exchange_rate > 0) {
            return true;
        }
        
        return false;
    }

    public function test_connection()
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error('权限不足', 403);
        }

        $nonce = isset($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : '';
        if (
            !$nonce ||
            !wp_verify_nonce($nonce, '_woo_alipay_test_nonce')
        ) {
            wp_send_json_error('安全验证失败', 403);
        } else {
            $result = $this->execute_dummy_query();

            if ($result === true) {
                wp_send_json_success('连接测试成功');
            } else {
                wp_send_json_error($result ?: '配置错误或网络问题');
            }
        }

        wp_die();
    }

    protected function execute_dummy_query()
    {
        Wei_Alipay::require_lib('dummy_query');

        $config = $this->get_config();
        $aop = new AlipayTradeService($config);
        $biz_content = '{"out_trade_no":"00000000000000000"}';
        $request = new AlipayTradeQueryRequest();

        $request->setBizContent($biz_content);

        $response = $aop->aopclientRequestExecute($request);
        $response = $response->alipay_trade_query_response;

        if (
            is_object($response) &&
            isset($response->code, $response->sub_code) &&
            '40004' === $response->code &&
            'ACQ.TRADE_NOT_EXIST' === $response->sub_code
        ) {
            self::log(__METHOD__ . ': ' . 'Dummy query to Alipay successful');
            return true;
        } else {
            $error_msg = '支付宝响应异常';
            if (isset($response->code)) {
                $error_msg .= '（错误代码：' . $response->code . '）';
            }
            if (isset($response->msg)) {
                $error_msg .= ' - ' . $response->msg;
            }
            self::log(__METHOD__ . ': ' . wc_print_r($response, true));
            return $error_msg;
        }
    }

    protected function order_hold($order)
    {

        if ('pending' === $order->get_status()) {
            $updated = $order->update_status('on-hold');

            if (!$updated) {

                return new WP_Error(__METHOD__, __('Update status event failed.', 'wei-alipay'));
            }
        }

        return true;
    }

}
