=== PayerNex — Binance Pay C2C & USDT for WooCommerce ===
Contributors: umairabubakkar
Tags: woocommerce, payment gateway, binance pay, usdt, trc20, bep20, crypto, pakistan
Requires at least: 6.2
Tested up to: 6.6
Requires PHP: 7.4
WC requires at least: 7.0
WC tested up to: 9.5
Stable tag: 1.0.1
License: MIT
License URI: https://opensource.org/licenses/MIT

Accept Binance Pay C2C, bank transfers, and TRC20/BEP20 USDT in WooCommerce via PayerNex. Non-custodial — funds land in your own wallets.

== Description ==

**PayerNex** is a non-custodial payment gateway built for merchants who want to accept crypto and local bank payments without giving up control of their funds. This plugin connects your WooCommerce store to PayerNex.

= What it does =

* Adds "PayerNex" as a payment method at checkout.
* On checkout, the customer is redirected to the PayerNex-hosted payment page where they can pay via Binance Pay C2C, USDT TRC20/BEP20, or local bank transfer.
* PayerNex auto-detects the payment and sends a signed webhook back to your store. The order is marked paid automatically.

= Features =

* Non-custodial — payments land directly in **your** Binance account or bank / wallet, not PayerNex's.
* Supports non-USD stores — configurable fixed-rate USD conversion (PKR, INR, BDT, etc.).
* Signed webhooks (HMAC-SHA256) with double-verification against the PayerNex API — immune to amount-inflation attacks.
* HPOS compatible (High-Performance Order Storage).
* WooCommerce-native payment flow — no redirect to third-party checkout, no iframes.

= Requirements =

* WooCommerce 7.0+
* A PayerNex merchant account — sign up free at [payernex.com](https://payernex.com).
* PHP 7.4+

== Installation ==

1. Download `payernex-woocommerce.zip` from the [latest GitHub release](https://github.com/umairabubakkar/payernex-woocommerce-plugin/releases/latest).
2. In WordPress admin: **Plugins → Add New → Upload Plugin** → select the zip → **Install Now** → **Activate**.
3. Go to **WooCommerce → Settings → Payments → PayerNex** and click **Manage**.
4. Sign in to [payernex.com](https://payernex.com) → **Dashboard → Developer → API Keys** and copy your **Merchant Token** and **Webhook Secret**. Paste both into the plugin settings.
5. Copy the **Webhook URL** shown on the settings page.
6. Back in PayerNex, go to **Gateway Settings**, edit each gateway you want to receive WooCommerce payments on (Binance / Bank / TRC20 / BEP20), and paste the Webhook URL into its **Callback / Webhook URL** field. Save.
7. If your store currency is **not** USD, set **Currency Handling** to "Convert via fixed rate" and enter your rate (e.g. `278` for PKR).
8. **Save Changes** and place a test order.

== Frequently Asked Questions ==

= My store is in PKR. Will this work? =
Yes. Set **Currency Handling** to "Convert via fixed rate" and enter your USD rate. PayerNex will charge the customer the equivalent in USDT; the native-currency amount is also shown so bank-transfer customers see the PKR total.

= Does it work with HPOS? =
Yes, the plugin declares full compatibility with WooCommerce's High-Performance Order Storage.

= Does it support refunds? =
Not in v1. PayerNex does not expose a refund API yet — merchants refund manually.

= What if my host caches everything? =
The webhook endpoint is `/?wc-api=payernex_webhook`. WooCommerce excludes `wc-api` URLs from page cache by default, but aggressive full-page-cache plugins (WP Engine FPC, Kinsta, Cloudways FPC) sometimes cache query-string requests — whitelist this URL in your cache settings.

== Screenshots ==

1. Settings page with API key, webhook secret, and fixed-rate currency conversion.
2. PayerNex appearing as a payment method at the WooCommerce checkout.

== Changelog ==

= 1.0.1 — 2026-12-24 =
* Fixed: orders in a non-USD store stayed unpaid when the customer paid in USDT or by card, because the paid amount was compared with the order total without looking at the currency.
* Fixed: a payment in a low-value currency could complete a USD order it was not made for.
* The order note now shows the exact amount and currency the customer paid.
* Changing the conversion rate no longer affects customers who are already at the payment page.

= 1.0.0 — 2026-04-19 =
* Initial release.
* Create-order, webhook (signed HMAC-SHA256), double-verify via order-status API.
* Fixed-rate USD conversion for non-USD stores.
* HPOS compatible.
