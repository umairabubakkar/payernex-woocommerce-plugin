<?php
/**
 * PayerNex webhook handler.
 *
 * Verifies the HMAC-SHA256 signature over the raw body, double-verifies
 * via the PayerNex order-status API, then marks the WooCommerce order paid.
 *
 * @package PayerNex
 */

if (!defined('ABSPATH')) {
    exit;
}

class Payernex_Webhook {

    /**
     * WC fires this on /?wc-api=payernex_webhook.
     */
    public static function handle() {
        $gw     = new WC_Gateway_PayerNex();
        $secret = trim((string) $gw->get_option('webhook_secret'));
        $apiKey = trim((string) $gw->get_option('api_key'));
        $logger = $gw->logger;

        // 1. Raw body — hash exactly what we received.
        $raw = file_get_contents('php://input');
        $sig = isset($_SERVER['HTTP_X_SIGNATURE']) ? $_SERVER['HTTP_X_SIGNATURE'] : '';

        if ($raw === false || $raw === '') {
            $logger->warning('webhook: empty body');
            self::respond(400, ['status' => 'empty_body']);
            return;
        }

        if ($secret === '' || $sig === '') {
            $logger->warning('webhook: missing secret or signature');
            self::respond(401, ['status' => 'unauthorized']);
            return;
        }

        $expected = hash_hmac('sha256', $raw, $secret);
        if (!hash_equals($expected, $sig)) {
            $logger->warning('webhook: bad signature');
            self::respond(401, ['status' => 'invalid_signature']);
            return;
        }

        $payload = json_decode($raw, true);
        if (!is_array($payload)) {
            $logger->warning('webhook: invalid JSON');
            self::respond(400, ['status' => 'invalid_json']);
            return;
        }

        // 2. Only process completion events.
        $event = isset($payload['event']) ? (string) $payload['event'] : '';
        if ($event !== 'payment.completed') {
            $logger->info('webhook: ignoring event=' . $event);
            self::respond(200, ['status' => 'ignored', 'event' => $event]);
            return;
        }

        $ref = isset($payload['order_ref']) ? (string) $payload['order_ref'] : '';
        if ($ref === '') {
            $logger->warning('webhook: missing order_ref');
            self::respond(400, ['status' => 'missing_order_ref']);
            return;
        }

        // 3. Double-verify via API (never trust webhook paid_amount).
        if ($apiKey === '') {
            $logger->error('webhook: api_key not configured — cannot verify');
            self::respond(500, ['status' => 'api_key_missing']);
            return;
        }
        try {
            $verify = (new Payernex_API($apiKey, $logger))->get_order($ref);
        } catch (Exception $e) {
            $logger->error('webhook: verification call failed', ['err' => $e->getMessage()]);
            self::respond(502, ['status' => 'verify_failed']);
            return;
        }

        $verifyStatus = isset($verify['status']) ? (string) $verify['status'] : '';
        if ($verifyStatus !== 'paid') {
            $logger->warning('webhook: verified status != paid', ['status' => $verifyStatus]);
            self::respond(401, ['status' => 'not_paid']);
            return;
        }

        $verifiedPaidAmount   = isset($verify['paid_amount']) ? (float) $verify['paid_amount'] : 0.0;
        $verifiedPaidCurrency = isset($verify['paid_currency']) ? (string) $verify['paid_currency'] : '';
        $txId                 = isset($verify['transaction_id']) ? (string) $verify['transaction_id'] : $ref;

        // 4. Resolve the WC order id.
        $order_id = self::extract_order_id($payload);
        if (!$order_id) {
            $logger->warning('webhook: could not extract order id', ['payload' => $payload]);
            self::respond(400, ['status' => 'no_order_id']);
            return;
        }

        $order = wc_get_order($order_id);
        if (!$order) {
            $logger->warning('webhook: order not found', ['id' => $order_id]);
            self::respond(404, ['status' => 'order_not_found']);
            return;
        }

        // 5. Idempotent replay guard.
        if ($order->is_paid()) {
            $logger->info('webhook: order already paid, ignoring replay', ['id' => $order_id]);
            self::respond(200, ['status' => 'already_paid']);
            return;
        }

        // 6. Is this payment enough for this order? Amounts are only compared in the same currency.
        $problem = self::amount_problem($gw, $order, $ref, $verify);
        if ($problem !== null) {
            $logger->warning('webhook: under-payment', $problem + ['id' => $order_id, 'ref' => $ref]);
            self::respond(402, ['status' => 'underpaid']);
            return;
        }

        // 7. Complete the payment. `payment_complete` is idempotent + handles virtual-vs-physical routing.
        $order->payment_complete($txId);
        $order->add_order_note(sprintf(
            /* translators: 1: paid amount, 2: currency, 3: transaction id, 4: order ref */
            __('PayerNex captured — %1$s %2$s (tx %3$s, ref %4$s)', 'payernex-woocommerce'),
            $verifiedPaidAmount,
            $verifiedPaidCurrency,
            $txId,
            $ref
        ));
        $order->update_meta_data('_payernex_txid', $txId);
        $order->update_meta_data('_payernex_paid_currency', $verifiedPaidCurrency);
        $order->update_meta_data('_payernex_paid_amount', (string) $verifiedPaidAmount);
        $order->save();

        $logger->info('webhook: order paid', ['id' => $order_id, 'tx' => $txId]);
        self::respond(200, ['status' => 'ok']);
    }

    /**
     * The buyer can pay in a currency that is neither the store's nor USDT, so
     * the paid amount says nothing until its currency is looked at.
     *
     *  1. The PayerNex order must have asked for what this WooCommerce order
     *     costs. This stops a cheaper PayerNex order that names this order.
     *  2. PayerNex reports `paid` only when the amount it asked for arrived, in
     *     whichever currency the buyer used. Where the paid currency is one we
     *     know the price in, that is checked here as well.
     *
     * @return array|null Details for the log, or null when the payment is enough.
     */
    private static function amount_problem(WC_Gateway_PayerNex $gw, WC_Order $order, $ref, array $verify) {
        $total    = (float) $order->get_total();
        $storeCur = strtoupper((string) $order->get_currency());
        $asked    = isset($verify['amount']) ? (float) $verify['amount'] : 0.0;
        $askedCur = isset($verify['currency']) ? strtoupper((string) $verify['currency']) : '';
        $paid     = isset($verify['paid_amount']) ? (float) $verify['paid_amount'] : 0.0;
        $paidCur  = isset($verify['paid_currency']) ? strtoupper((string) $verify['paid_currency']) : '';

        // What we asked PayerNex for at checkout. The saved figure survives a
        // later change of the conversion rate; it is of no use once the order
        // total has changed, or for orders made before 1.0.1.
        $saved     = $order->get_meta('_payernex_request');
        $sameOrder = is_array($saved) && isset($saved['ref'], $saved['amount'], $saved['total'])
            && $saved['ref'] === $ref && abs((float) $saved['total'] - $total) < 0.005;
        if ($sameOrder) {
            $price = (float) $saved['amount'];
        } else {
            try {
                $price = round($gw->compute_usdt_amount($order), 2);
            } catch (Exception $e) {
                return ['reason' => $e->getMessage()];
            }
        }

        if (!self::is_usd($askedCur) || $asked < $price * 0.99) {
            return ['reason' => 'PayerNex order is for less than this order', 'asked' => $asked . ' ' . $askedCur, 'expected' => $price . ' USDT'];
        }

        // With a local amount, PayerNex prices some providers from it at its own
        // rate, so their USD or USDT figure need not equal the one we sent.
        $local = $sameOrder ? !empty($saved['local']) : $storeCur !== 'USD';
        if (self::is_usd($paidCur) && !$local) {
            // PayerNex accepts up to 10 cents less, for wallet withdrawal fees.
            $due     = $asked;
            $minimum = min($asked * 0.99, $asked - 0.10);
        } elseif ($paidCur === $storeCur && $local) {
            $due     = $total;
            $minimum = $total * 0.99;
        } else {
            return null; // Only PayerNex knows the price it showed, and it has checked it.
        }
        if ($paid <= 0 || $paid + 0.000001 < $minimum) {
            return ['reason' => 'paid less than asked', 'paid' => $paid . ' ' . $paidCur, 'expected' => $due . ' ' . $paidCur];
        }
        return null;
    }

    /** PayerNex treats USD, USDT and USDC as 1:1. */
    private static function is_usd($currency) {
        return in_array($currency, ['USD', 'USDT', 'USDC'], true);
    }

    /**
     * Prefer the `#<id>` token embedded in `description` (matches Dhru's pattern).
     * Fallback to `WC-<id>` prefix in `customer_id`.
     */
    private static function extract_order_id(array $payload) {
        $desc = isset($payload['description']) ? (string) $payload['description'] : '';
        if (preg_match('/#(\d+)/', $desc, $m)) {
            return (int) $m[1];
        }
        $cid = isset($payload['customer_id']) ? (string) $payload['customer_id'] : '';
        if (strpos($cid, 'WC-') === 0) {
            $n = (int) substr($cid, 3);
            return $n > 0 ? $n : 0;
        }
        return 0;
    }

    private static function respond($code, array $body) {
        status_header($code);
        wp_send_json($body, $code);
        exit;
    }
}
