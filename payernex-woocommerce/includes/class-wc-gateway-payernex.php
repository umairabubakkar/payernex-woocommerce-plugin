<?php
/**
 * WC_Gateway_PayerNex — WooCommerce payment gateway for PayerNex.
 *
 * @package PayerNex
 */

if (!defined('ABSPATH')) {
    exit;
}

class WC_Gateway_PayerNex extends WC_Payment_Gateway {

    /** @var string */
    public $api_key;
    /** @var string */
    public $webhook_secret;
    /** @var string */
    public $currency_mode;
    /** @var float */
    public $usd_rate;
    /** @var string */
    public $send_local_amount;
    /** @var string */
    public $debug;

    /** @var Payernex_Logger */
    public $logger;

    public function __construct() {
        $this->id                 = 'payernex';
        $this->icon               = PAYERNEX_WC_URL . 'assets/icon.svg';
        $this->has_fields         = false;
        $this->method_title       = __('PayerNex', 'payernex-woocommerce');
        $this->method_description = __('Accept Binance Pay C2C, bank transfers, and TRC20/BEP20 USDT via PayerNex. Non-custodial — funds land in your own wallets.', 'payernex-woocommerce');
        $this->supports           = ['products'];

        $this->init_form_fields();
        $this->init_settings();

        $this->title             = $this->get_option('title');
        $this->description       = $this->get_option('description');
        $this->api_key           = trim((string) $this->get_option('api_key'));
        $this->webhook_secret    = trim((string) $this->get_option('webhook_secret'));
        $this->currency_mode     = $this->get_option('currency_mode', 'fixed_rate');
        $this->usd_rate          = (float) $this->get_option('usd_rate', '278');
        $this->send_local_amount = $this->get_option('send_local_amount', 'yes');
        $this->debug             = $this->get_option('debug', 'no');

        $this->logger = new Payernex_Logger($this->debug === 'yes');

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
        add_action('admin_footer', [$this, 'render_settings_js']);
    }

    public function init_form_fields() {
        $webhook_url = WC()->api_request_url('payernex_webhook', 'https');

        $info_html = sprintf(
            '<div style="background:#fff7ed;border:1px solid #fed7aa;border-radius:8px;padding:14px 16px;margin:10px 0;">'
            . '<p style="margin:0 0 8px;font-weight:600;color:#9a3412;">%1$s</p>'
            . '<p style="margin:0 0 6px;color:#7c2d12;">%2$s</p>'
            . '<code style="display:inline-block;background:#ecfdf5;border:1px solid #bbf7d0;color:#166534;padding:6px 12px;border-radius:6px;font-size:13px;word-break:break-all;">%3$s</code>'
            . '<p style="margin:10px 0 0;color:#7c2d12;font-size:12px;">%4$s</p>'
            . '</div>',
            esc_html__('⚡ PayerNex — Webhook / Callback URL', 'payernex-woocommerce'),
            esc_html__('Paste this URL into the "Callback / Webhook URL" field of every PayerNex gateway you want to receive WooCommerce payments on (Dashboard → Gateway Settings → Edit).', 'payernex-woocommerce'),
            esc_html($webhook_url),
            esc_html__('PayerNex will POST signed payment notifications here. Your webhook secret (below) verifies the signature.', 'payernex-woocommerce')
        );

        $this->form_fields = [
            'enabled' => [
                'title'   => __('Enable/Disable', 'payernex-woocommerce'),
                'type'    => 'checkbox',
                'label'   => __('Enable PayerNex at checkout', 'payernex-woocommerce'),
                'default' => 'no',
            ],
            'title' => [
                'title'       => __('Title', 'payernex-woocommerce'),
                'type'        => 'text',
                'description' => __('Payment method title shown to the customer at checkout.', 'payernex-woocommerce'),
                'default'     => __('PayerNex — Binance Pay & USDT', 'payernex-woocommerce'),
                'desc_tip'    => true,
            ],
            'description' => [
                'title'       => __('Customer Description', 'payernex-woocommerce'),
                'type'        => 'textarea',
                'description' => __('Blurb shown to the customer under the payment method at checkout.', 'payernex-woocommerce'),
                'default'     => __('Pay with Binance Pay C2C, TRC20/BEP20 USDT, or bank transfer — you\'ll be redirected to PayerNex to complete your payment.', 'payernex-woocommerce'),
            ],
            'info_panel' => [
                'title'       => __('Webhook URL', 'payernex-woocommerce'),
                'type'        => 'title',
                'description' => $info_html,
            ],
            'api_key' => [
                'title'       => __('Merchant Token (API Key)', 'payernex-woocommerce'),
                'type'        => 'password',
                'description' => __('Find it at payernex.com → Dashboard → Developer → API Keys.', 'payernex-woocommerce'),
                'default'     => '',
            ],
            'webhook_secret' => [
                'title'       => __('Webhook Secret', 'payernex-woocommerce'),
                'type'        => 'password',
                'description' => __('Used to verify incoming webhook signatures. Find it next to the API Key in the PayerNex dashboard.', 'payernex-woocommerce'),
                'default'     => '',
            ],
            'currency_mode' => [
                'title'       => __('Currency Handling', 'payernex-woocommerce'),
                'type'        => 'select',
                'default'     => 'fixed_rate',
                'options'     => [
                    'usd_direct' => __('My store is in USD', 'payernex-woocommerce'),
                    'fixed_rate' => __('Convert via fixed rate (PKR / INR / etc.)', 'payernex-woocommerce'),
                ],
                'description' => __('PayerNex settles in USDT (1 USDT ≈ 1 USD). If your store is in another currency, pick the fixed-rate option and enter your conversion rate below.', 'payernex-woocommerce'),
                'desc_tip'    => false,
            ],
            'usd_rate' => [
                'title'       => __('USD Conversion Rate', 'payernex-woocommerce'),
                'type'        => 'number',
                'default'     => '278',
                'custom_attributes' => ['step' => '0.000001', 'min' => '0'],
                'description' => __('1 USD = X <em>store currency</em>. Example: for a PKR store, enter 278. Ignored when "My store is in USD" is selected.', 'payernex-woocommerce'),
            ],
            'send_local_amount' => [
                'title'       => __('Send Local Amount', 'payernex-woocommerce'),
                'type'        => 'checkbox',
                'label'       => __('Forward the native store-currency amount to PayerNex (used for bank-transfer totals)', 'payernex-woocommerce'),
                'default'     => 'yes',
                'description' => __('Lets the PayerNex checkout show the customer the PKR/INR amount for their bank payment.', 'payernex-woocommerce'),
                'desc_tip'    => true,
            ],
            'debug' => [
                'title'       => __('Debug Log', 'payernex-woocommerce'),
                'type'        => 'checkbox',
                'label'       => __('Log API requests and webhook events to WooCommerce → Status → Logs (source: payernex)', 'payernex-woocommerce'),
                'default'     => 'no',
            ],
        ];
    }

    /**
     * Trim credentials before saving — copy-paste trailing newlines are a constant support issue.
     */
    public function process_admin_options() {
        if (isset($_POST[$this->plugin_id . $this->id . '_api_key'])) {
            $_POST[$this->plugin_id . $this->id . '_api_key'] = trim((string) $_POST[$this->plugin_id . $this->id . '_api_key']);
        }
        if (isset($_POST[$this->plugin_id . $this->id . '_webhook_secret'])) {
            $_POST[$this->plugin_id . $this->id . '_webhook_secret'] = trim((string) $_POST[$this->plugin_id . $this->id . '_webhook_secret']);
        }
        return parent::process_admin_options();
    }

    /**
     * Hide the USD-rate field when the merchant's store is already in USD.
     */
    public function render_settings_js() {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || $screen->id !== 'woocommerce_page_wc-settings') {
            return;
        }
        if (!isset($_GET['section']) || $_GET['section'] !== 'payernex') {
            return;
        }
        ?>
        <script>
        (function() {
            var modeSel = document.getElementById('woocommerce_payernex_currency_mode');
            if (!modeSel) return;
            function sync() {
                var row = document.getElementById('woocommerce_payernex_usd_rate');
                if (!row) return;
                var tr = row.closest('tr');
                if (!tr) return;
                tr.style.display = (modeSel.value === 'usd_direct') ? 'none' : '';
            }
            modeSel.addEventListener('change', sync);
            sync();
        })();
        </script>
        <?php
    }

    /**
     * @param int $order_id
     * @return array
     */
    public function process_payment($order_id) {
        $order = wc_get_order($order_id);
        if (!$order) {
            wc_add_notice(__('PayerNex error: order not found.', 'payernex-woocommerce'), 'error');
            return ['result' => 'failure'];
        }

        if (empty($this->api_key)) {
            wc_add_notice(__('PayerNex is not fully configured — the Merchant Token is missing.', 'payernex-woocommerce'), 'error');
            return ['result' => 'failure'];
        }

        try {
            $amount = $this->compute_usdt_amount($order);
        } catch (Exception $e) {
            wc_add_notice($e->getMessage(), 'error');
            return ['result' => 'failure'];
        }

        $body = [
            'amount'         => (float) number_format($amount, 2, '.', ''),
            'currency'       => 'USDT',
            'customer_id'    => 'WC-' . $order_id,
            'customer_email' => (string) $order->get_billing_email(),
            'description'    => sprintf('Order #%d at %s', $order_id, get_bloginfo('name')),
            'ipn_url'        => WC()->api_request_url('payernex_webhook', 'https'),
            'success_url'    => $order->get_checkout_order_received_url(),
            'cancel_url'     => wp_specialchars_decode($order->get_cancel_order_url_raw(), ENT_QUOTES),
        ];

        if ($this->send_local_amount === 'yes' && $order->get_currency() !== 'USD') {
            $body['local_amount']   = (float) number_format((float) $order->get_total(), 2, '.', '');
            $body['local_currency'] = (string) $order->get_currency();
        }

        try {
            $resp = (new Payernex_API($this->api_key, $this->logger))->create_order($body);
        } catch (Exception $e) {
            $this->logger->error('create_order failed for order ' . $order_id, ['err' => $e->getMessage()]);
            wc_add_notice(__('Payment error: ', 'payernex-woocommerce') . $e->getMessage(), 'error');
            return ['result' => 'failure'];
        }

        if (empty($resp['checkout_url']) || empty($resp['order_ref'])) {
            wc_add_notice(__('PayerNex error: invalid response from API (missing checkout_url).', 'payernex-woocommerce'), 'error');
            return ['result' => 'failure'];
        }

        $order->update_meta_data('_payernex_order_ref', (string) $resp['order_ref']);
        // What was asked for, so the webhook can check the payment against it.
        $order->update_meta_data('_payernex_request', [
            'ref'    => (string) $resp['order_ref'],
            'amount' => $body['amount'],
            'total'  => (float) $order->get_total(),
            'local'  => isset($body['local_amount']),
        ]);
        $order->update_status('pending', __('Awaiting PayerNex payment.', 'payernex-woocommerce'));
        $order->save();

        $this->logger->info('create_order ok', ['order_id' => $order_id, 'ref' => $resp['order_ref']]);

        return [
            'result'   => 'success',
            'redirect' => (string) $resp['checkout_url'],
        ];
    }

    /**
     * Compute the USDT amount for PayerNex from a WC order total.
     *
     * @throws Exception
     */
    public function compute_usdt_amount(WC_Order $order) {
        $store_cur = $order->get_currency();
        $total     = (float) $order->get_total();

        if ($this->currency_mode === 'usd_direct' || $store_cur === 'USD') {
            return $total;
        }

        $rate = (float) $this->usd_rate;
        if ($rate <= 0) {
            throw new Exception(__('PayerNex: invalid USD conversion rate — set it in the gateway settings.', 'payernex-woocommerce'));
        }
        return $total / $rate;
    }
}
