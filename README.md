# PayerNex — WooCommerce Payment Gateway

Accept **Binance Pay C2C**, **bank transfers**, and **TRC20 / BEP20 USDT** in your WooCommerce store through [PayerNex](https://payernex.com). Funds land directly in your own wallets — PayerNex only verifies and confirms the payment, then tells WooCommerce to mark the order paid.

---

## Installation

### Step 1 — Download the plugin

Grab the latest zip from the [**Releases** page](https://github.com/umairabubakkar/payernex-woocommerce-plugin/releases/latest):

```
payernex-woocommerce.zip
```

### Step 2 — Install in WordPress

1. In WP admin: **Plugins → Add New → Upload Plugin**.
2. Choose `payernex-woocommerce.zip` → **Install Now** → **Activate**.

### Step 3 — Get your PayerNex credentials

1. Sign in to your PayerNex account at **https://payernex.com**.
2. Go to **Dashboard → Developer → API Keys**.
3. Copy:
   - **Merchant Token** (long hex string)
   - **Webhook Secret**

### Step 4 — Configure the gateway

1. In WP admin: **WooCommerce → Settings → Payments**.
2. Click **Manage** next to **PayerNex**.
3. Enable the gateway and fill in:

   | Field | Value |
   |---|---|
   | **Merchant Token (API Key)** | The API key from Step 3 |
   | **Webhook Secret** | The webhook secret from Step 3 |
   | **Currency Handling** | `My store is in USD` OR `Convert via fixed rate` |
   | **USD Conversion Rate** | If using fixed rate, e.g. `278` for PKR |

4. Copy the **Webhook URL** shown in the orange info box at the top of the settings page. It looks like:
   ```
   https://your-store.com/?wc-api=payernex_webhook
   ```

5. **Save changes.**

### Step 5 — Paste the Webhook URL into PayerNex

PayerNex delivers payment confirmations per-gateway, so you paste the URL into each gateway you want to receive WooCommerce payments on.

1. Back in your **PayerNex Dashboard**, open **Gateway Settings**.
2. Click **Edit** on the gateway you want (Binance / Bank / TRC20 / BEP20).
3. Paste the URL into **Callback / Webhook URL**.
4. **Update Gateway.**

> If you have multiple gateways enabled, paste the same URL into each — PayerNex will notify WooCommerce regardless of the payment method the customer picked.

### Step 6 — Place a test order

1. Add a product, check out, choose **PayerNex** → **Place Order**.
2. You'll be redirected to the PayerNex checkout page.
3. Pay via Binance Pay / bank / USDT.
4. Within seconds WooCommerce will mark the order as **Processing** (physical) or **Completed** (virtual).

Done — PayerNex is live on your WooCommerce store.

---

## Currency handling

| Store currency | Set "Currency Handling" to | Why |
|---|---|---|
| USD | `My store is in USD` | 1 USD → 1 USDT, no conversion needed |
| PKR, INR, BDT, anything else | `Convert via fixed rate` | Plugin divides the order total by your rate to get the USDT amount. The native total is also sent to PayerNex so bank-transfer customers see e.g. `PKR 1,000` on the checkout page |

---

## Troubleshooting

| Symptom | Check |
|---|---|
| "PayerNex" doesn't appear at checkout | **WooCommerce → Settings → Payments** — confirm it's enabled. Clear site cache. |
| Customer redirected but sees "Invalid credentials" | Merchant Token in the plugin doesn't match the API Key in PayerNex. Copy fresh and save. |
| Payment completed on PayerNex but WooCommerce order still "Pending" | The Webhook URL (Step 4) isn't pasted into your PayerNex gateway's **Callback / Webhook URL** field (Step 5). |
| Webhook returns 401 | Webhook Secret doesn't match. Re-copy from PayerNex. |
| WooCommerce log shows `under-payment` | The payment does not cover this order. The log entry says what was expected. If your store is not in USD and the plugin is older than 1.0.1, update it: older versions report this for good USDT and card payments. |
| Host uses aggressive page cache | Whitelist `/?wc-api=payernex_webhook` in your cache plugin. WooCommerce excludes `wc-api` URLs by default, but some full-page-cache stacks need it done manually. |

Enable **Debug Log** in the gateway settings to see detailed entries under **WooCommerce → Status → Logs** (source: `payernex`).

---

## How it works (technical)

1. Customer places an order → `process_payment()` POSTs to `https://payernex.com/api/v1/create-order` with the amount in USDT, order ID, webhook URL, and return URLs.
2. PayerNex responds with a `checkout_url` → customer is redirected.
3. Customer pays via their chosen method on the PayerNex-hosted checkout.
4. PayerNex POSTs a signed webhook (`X-Signature: <HMAC-SHA256 of body with your webhook secret>`) to `/?wc-api=payernex_webhook`.
5. Plugin verifies the signature, then re-fetches the order status from `/api/v1/order/<ref>` to get the trusted paid amount.
6. The plugin checks that the PayerNex order was for this order's price, and compares the paid amount only when it is in a currency whose price it knows.
7. If status is `paid`, `$order->payment_complete($transaction_id)` is called. Idempotent — safe against webhook retries.

The plugin **never trusts the webhook's `paid_amount`** — it always re-verifies via the API to prevent amount-inflation attacks.

---

## Requirements

- WooCommerce 7.0+
- PHP 7.4+
- A PayerNex merchant account ([sign up free](https://payernex.com))

---

## License

MIT — see [LICENSE](LICENSE).

---

© 2026 PayerNex. Developed by [Umair Abubakkar](https://github.com/umairabubakkar).
