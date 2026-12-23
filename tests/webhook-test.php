<?php
/**
 * Tests for the webhook's amount check. No WordPress needed: run
 *   php tests/webhook-test.php
 * Each case runs the real process_payment() and then the real webhook handler
 * against small stand-ins for the WordPress / WooCommerce functions they use.
 */

error_reporting(E_ALL);
define('ABSPATH', __DIR__);
define('PAYERNEX_API_URL', 'https://payernex.test');
define('PAYERNEX_WC_URL', '');

// ---- stand-ins -----------------------------------------------------------
class Responded extends Exception {}
class BodyStream { // serves php://input
    public static $body = '';
    public $context;
    private $pos = 0;
    public function stream_open($path) { return $path === 'php://input'; }
    public function stream_read($n) { $s = (string) substr(self::$body, $this->pos, $n); $this->pos += strlen($s); return $s; }
    public function stream_eof() { return $this->pos >= strlen(self::$body); }
    public function stream_stat() { return []; }
}
class WC_Payment_Gateway {
    public $id, $plugin_id = 'woocommerce_', $settings = [], $form_fields, $enabled, $title, $description, $icon, $has_fields, $method_title, $method_description, $supports;
    public function init_settings() { $this->settings = $GLOBALS['settings']; }
    public function get_option($k, $d = '') { return isset($GLOBALS['settings'][$k]) ? $GLOBALS['settings'][$k] : $d; }
}
class WC_Order {
    public $total, $currency, $meta = [], $paid = false, $tx = null, $notes = [];
    public function __construct($total, $currency) { $this->total = $total; $this->currency = $currency; }
    public function get_total() { return $this->total; }
    public function get_currency() { return $this->currency; }
    public function get_billing_email() { return 'buyer@example.com'; }
    public function get_checkout_order_received_url() { return 'https://shop.test/ok'; }
    public function get_cancel_order_url_raw() { return 'https://shop.test/no'; }
    public function get_meta($k) { return isset($this->meta[$k]) ? $this->meta[$k] : ''; }
    public function update_meta_data($k, $v) { $this->meta[$k] = $v; }
    public function update_status() {}
    public function save() {}
    public function is_paid() { return $this->paid; }
    public function payment_complete($tx) { $this->paid = true; $this->tx = $tx; }
    public function add_order_note($n) { $this->notes[] = $n; }
}
function __($s) { return $s; }
function esc_html__($s) { return $s; }
function esc_html($s) { return $s; }
function esc_url($s) { return $s; }
function add_action() {}
function apply_filters($n, $v) { return $v; }
function get_bloginfo() { return 'Shop'; }
function wp_specialchars_decode($s) { return $s; }
function wc_add_notice($m) { $GLOBALS['notice'] = $m; }
function wc_get_order($id) { return isset($GLOBALS['orders'][$id]) ? $GLOBALS['orders'][$id] : false; }
function wp_json_encode($v) { return json_encode($v); }
function is_wp_error() { return false; }
function status_header() {}
function wp_send_json($body, $code) { $GLOBALS['answer'] = [$code, $body['status']]; throw new Responded(); }
function wc_get_logger() { return new class { public function __call($n, $a) {} }; }
function WC() { return new class { public function api_request_url($n) { return 'https://shop.test/?wc-api=' . $n; } }; }
function wp_remote_retrieve_response_code() { return 200; }
function wp_remote_retrieve_body($r) { return $r; }
function wp_remote_post($url, $args) {
    $GLOBALS['sent'] = json_decode($args['body'], true);
    return json_encode(['success' => true, 'data' => ['order_ref' => $GLOBALS['next_ref'], 'checkout_url' => 'https://payernex.test/pay']]);
}
function wp_remote_get() { return json_encode(['success' => true, 'data' => $GLOBALS['api_order']]); }

$inc = dirname(__DIR__) . '/payernex-woocommerce/includes/';
foreach (['class-payernex-logger', 'class-payernex-api', 'class-wc-gateway-payernex', 'class-payernex-webhook'] as $f) {
    require $inc . $f . '.php';
}

// ---- helpers -------------------------------------------------------------
function shop($currency, $total, array $extra = []) {
    $GLOBALS['settings'] = $extra + ['api_key' => 'k', 'webhook_secret' => 's', 'debug' => 'no', 'enabled' => 'yes',
        'currency_mode' => $currency === 'USD' ? 'usd_direct' : 'fixed_rate', 'usd_rate' => '278', 'send_local_amount' => 'yes'];
    $GLOBALS['orders'] = [55 => new WC_Order($total, $currency)];
    return $GLOBALS['orders'][55];
}
function checkout($ref = 'PNX1') {
    $GLOBALS['next_ref'] = $ref;
    $r = (new WC_Gateway_PayerNex())->process_payment(55);
    if ($r['result'] !== 'success') { throw new Exception('process_payment failed: ' . $GLOBALS['notice']); }
}
/** PayerNex reports the order paid; $over changes its order-status answer. */
function paid($amount, $currency, array $over = [], $ref = 'PNX1') {
    $GLOBALS['api_order'] = $over + ['order_ref' => $ref, 'status' => 'paid', 'amount' => $GLOBALS['sent']['amount'],
        'currency' => $GLOBALS['sent']['currency'], 'paid_amount' => $amount, 'paid_currency' => $currency];
    BodyStream::$body = json_encode(['event' => 'payment.completed', 'order_ref' => $ref, 'description' => 'Order #55 at Shop']);
    $_SERVER['HTTP_X_SIGNATURE'] = hash_hmac('sha256', BodyStream::$body, 's');
    stream_wrapper_unregister('php');
    stream_wrapper_register('php', 'BodyStream');
    try { Payernex_Webhook::handle(); } catch (Responded $e) {} finally { stream_wrapper_restore('php'); }
    return $GLOBALS['answer'];
}
$fail = 0; $n = 0;
function check($name, $code, $isPaid, $noteHas = null) {
    global $fail, $n; $n++;
    $o = $GLOBALS['orders'][55]; $a = $GLOBALS['answer'];
    $ok = $a[0] === $code && $o->paid === $isPaid && ($noteHas === null || strpos(implode("\n", $o->notes), $noteHas) !== false);
    if (!$ok) { $fail++; }
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok ? '' : " (got {$a[0]} {$a[1]}, paid=" . var_export($o->paid, true) . ', note: ' . implode(' | ', $o->notes) . ')') . "\n";
}

// ---- must be completed ---------------------------------------------------
shop('PKR', 27800); checkout(); paid(100, 'USDT');       check('PKR store, paid 100 USDT', 200, true, '100 USDT');
shop('PKR', 27800); checkout(); paid(100, 'USD');        check('PKR store, paid 100 USD by card', 200, true, '100 USD');
shop('PKR', 27800); checkout(); paid(27800, 'PKR');      check('PKR store, paid in PKR', 200, true, '27800 PKR');
shop('PKR', 27800); checkout(); paid(8400, 'INR');       check('PKR store, paid in INR', 200, true, '8400 INR');
shop('PKR', 100);   checkout(); paid(0.36, 'USDT');      check('PKR store, tiny order rounded to cents', 200, true);
shop('USD', 100);   checkout(); paid(100, 'USDT');       check('USD store, paid USDT', 200, true, '100 USDT');
shop('USD', 100);   checkout(); paid(27800, 'PKR');      check('USD store, paid in PKR, note keeps the real amount', 200, true, '27800 PKR');
shop('USD', 100);   checkout(); paid(78, 'GBP');         check('USD store, paid in a stronger currency', 200, true, '78 GBP');
shop('USD', 100);   checkout(); paid(105, 'USDT');       check('USD store, overpaid, note keeps the real amount', 200, true, '105 USDT');
shop('USD', 5);     checkout(); paid(4.98, 'USDT');      check('USD store, few cents short', 200, true);
shop('USD', 5);     checkout(); paid(4.90, 'USDT');      check('USD store, 10 cents short (PayerNex accepts it)', 200, true);
shop('PKR', 27800); checkout(); paid(98.58, 'USD');      check('PKR store, card charged at PayerNex\'s own rate', 200, true, '98.58 USD');
shop('PKR', 27800); checkout(); paid(98.58, 'USDT');     check('PKR store, provider charged USDT at PayerNex\'s own rate', 200, true, '98.58 USDT');
shop('PKR', 27800, ['send_local_amount' => 'no']); checkout();
                    paid(27400, 'PKR');                  check('PKR store, local amount not sent, PayerNex\'s own PKR rate', 200, true);
shop('PKR', 27800); checkout(); $GLOBALS['settings']['usd_rate'] = '300';
                    paid(100, 'USDT');                   check('rate changed in the settings before payment', 200, true);
shop('PKR', 27800); checkout('PNX1'); checkout('PNX2');
                    paid(100, 'USDT', [], 'PNX1');       check('buyer opened checkout twice, paid the first', 200, true);
$o = shop('PKR', 27800); checkout(); $o->meta = ['_payernex_order_ref' => 'PNX1'];
                    paid(100, 'USDT');                   check('order made by plugin 1.0.0 (nothing saved)', 200, true);
paid(100, 'USDT');                                       check('same webhook again', 200, true);

// ---- must NOT be completed -----------------------------------------------
shop('USD', 100);   checkout(); paid(50, 'USDT');        check('USD store, half paid', 402, false);
shop('PKR', 27800, ['send_local_amount' => 'no']); checkout();
                    paid(50, 'USDT');                    check('PKR store, local amount not sent, half paid in USDT', 402, false);
shop('PKR', 27800); checkout(); paid(50, 'USDT', ['status' => 'manual_review']);
                                                         check('PKR store, half paid in USDT (PayerNex: manual_review)', 401, false);
shop('USD', 5);     checkout(); paid(4.80, 'USDT');      check('USD store, 20 cents short', 402, false);
shop('USD', 100);   checkout(); paid(0, 'USDT');         check('paid amount missing', 402, false);
shop('PKR', 27800); checkout(); paid(20000, 'PKR');      check('PKR store, short in PKR', 402, false);
shop('PKR', 27800); checkout(); paid(1, 'USDT', ['amount' => 1], 'OTHER');
                                                         check('another, cheaper PayerNex order naming #55', 402, false);
shop('USD', 100);   checkout(); paid(100, 'PKR', ['amount' => 100, 'currency' => 'PKR'], 'OTHER');
                                                         check('another PayerNex order: 100 PKR for a 100 USD order', 402, false);
$o = shop('USD', 100); checkout(); $o->total = 500;
                    paid(100, 'USDT');                   check('order total raised after checkout', 402, false);
shop('USD', 100);   checkout(); paid(100, 'USDT', ['status' => 'manual_review']);
                                                         check('PayerNex says manual_review', 401, false);

echo "\n" . ($n - $fail) . "/$n passed\n";
exit($fail ? 1 : 0);
