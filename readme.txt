=== CoolPay for WooCommerce ===
Contributors: hobicode
Tags: payment gateway, qris, virtual account, indonesia, rupiah
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept QRIS and Virtual Account payments in WooCommerce with the CoolPay payment popup.

== Description ==

CoolPay for WooCommerce adds CoolPay as a payment method to your store. At checkout the customer chooses "Bayar dengan CoolPay", places the order, and pays in the CoolPay popup with QRIS or a bank Virtual Account (BCA, Mandiri, BNI, BRI, Permata, CIMB Niaga, depending on the methods active in your CoolPay account).

= Ringkasan (Bahasa Indonesia) =

CoolPay for WooCommerce menambahkan CoolPay sebagai metode pembayaran di toko WooCommerce Anda. Pelanggan memilih "Bayar dengan CoolPay", membuat pesanan, lalu membayar lewat jendela pembayaran CoolPay dengan QRIS atau Virtual Account. Status pesanan diperbarui otomatis dari callback CoolPay yang ditandatangani, dengan pengecekan cadangan setiap 10 menit. Anda bisa menyimpan pasangan key uji dan live sekaligus, lalu memilih mode yang aktif; pembayaran uji tidak pernah melunasi pesanan saat toko dalam mode Live. Plugin ini mendukung checkout klasik dan checkout blok, serta penyimpanan pesanan HPOS. Pengembalian dana dilakukan manual dari dashboard CoolPay.

= Features =

* Works with the classic checkout (shortcode) and the Cart and Checkout blocks.
* Compatible with High-Performance Order Storage (HPOS).
* The order is marked paid only by the server: a signed CoolPay callback (HMAC-SHA256, checked on the raw body) or a status check with your secret key. Nothing the browser says can mark an order paid.
* Test mode and Live side by side: save a test key pair and a live key pair, and choose the active mode. Test and live callbacks share one callback URL; each callback is checked against every saved callback secret, and only a callback of the active mode can change an order. A test payment never pays an order while the store is live.
* Callbacks the store does not act on (the other mode, an unknown or deleted order, a payment link or an open payment code of the same CoolPay account) are answered 200 and logged, so they never hold the CoolPay delivery queue. A live payment for an order of this store that is not applied, for any reason (the store is in test mode, the order has no live session from this store, the session is unknown), is also written once as a note on its order, the order status stays as it is, and that order is never cancelled automatically: real money is never only a log line, and staff decide.
* Every callback is answered within about 3 seconds (CoolPay stops waiting after 10): it is decided from the data stored with the order, without calling CoolPay. Order e-mails are never sent while an order is locked, in any path (callback, status page, fallback check): they go out right after the lock is released, also when another plugin ends the request early (a fatal error or `exit`) after the payment was saved.
* The merchant code is learned from the verified callbacks and shown read-only in the settings. A callback with another merchant code is still applied (its signature proves it is yours), with a warning in the log and in the admin.
* CoolPay only takes rupiah: the plugin checks the currency of each order. An order in another currency never gets a payment session, and a payment for such an order puts it on hold.
* One payment session per order at a time, reused while at least 20 minutes remain; after that a new session is created with a new attempt number. Older sessions of the order stay payable until their own end, so the plugin keeps all of them: a payment on any of them pays the order, and the order is cancelled only when all of them have ended. A late payment can still land, so a session counts as ended only 2 minutes after its own end time, also when CoolPay already reads it as expired. A live session cannot be read while the store is in test mode: such an order is never cancelled automatically and is checked again once the store is back in live mode. WooCommerce's unpaid-order cleanup (hold stock) follows the same rule. A refused, already used Idempotency-Key moves on to the next attempt number, so an order never gets stuck.
* Safe against repeated and concurrent callbacks: each payment status is applied once, under a database lock. A new payment session is stored under the same lock, on the freshly loaded order, so a status check running at the same time can never drop it. A payment counts as recorded only when the order itself holds the outcome: WooCommerce has marked the order paid with that payment (read back from the database), and then the plugin records the payment as finished; only then is its session marked settled. A marker that a callback was received is never taken as proof. If this step is cut short (the order is locked, a single database write fails, another plugin's error while the order is marked paid), the callback is answered with an error so CoolPay sends it again, and the next callback, fallback check, or payment page finishes the payment. Until then the order stays in the check set, the customer is never asked to pay again, and the order is never cancelled, neither by the plugin nor by WooCommerce's unpaid-order cleanup. This is tested for every single database write made while a payment is recorded, one at a time, and also for duplicate payments and held orders: the end result is always the order paid once, one "payment received" note, each order e-mail once, and no new payment session. Outside the plugin's control: when WooCommerce's own save of the status fails, its "Payment via ..." note can appear twice; when a stock write or a note of WooCommerce's own fails, WooCommerce does not repeat it.
* A failed bill is only a note: the order stays pending (no "Failed" status, no failed-order e-mail), and the customer can choose another method while the payment session runs.
* A late payment still wins: an order that was cancelled, or marked failed by hand, becomes paid when CoolPay confirms a payment for it.
* A second payment for an already paid order is recorded in an order note ("Pembayaran ganda") and in the `coolpay_duplicate_payment` action (once per payment, when it is recorded on the order), without changing the order status.
* CoolPay data belongs to exactly one order: the claim of a payment and every session are bound to the order they were made on (order ID and merchant_ref). CoolPay data copied to another order (an order duplication plugin, an import, a subscription renewal) is ignored there: it never pays, holds, or resumes anything on the copy, on any path (callback, fallback check, status page, payment page), and the copy gets its own payment session. WooCommerce Subscriptions renewal and resubscribe orders do not copy CoolPay data.
* Fallback check every 10 minutes (Action Scheduler) for unpaid CoolPay orders whose sessions can still change, least recently checked first, in case a callback cannot reach your server. An order is checked until 30 days after the end of its latest session (not its creation date: an old order with a new session is checked again); an order with a payment received but not fully recorded is checked until it is finished. On-hold orders are not read but stay at the back of the queue, and an order that staff move back to pending is checked first.
* The thank-you page and the payment page show the payment status and update by themselves; after about 15 minutes they stop or slow down.
* "Test connection" button in the settings, with clear messages in Indonesian.
* Optional debug log (WooCommerce, Status, Logs, source "coolpay") with secrets masked.
* Indonesian translation included.

= Requirements =

* A CoolPay merchant account, used by this store only. Copy the secret key and the callback secret of each mode you use (test, live) from the CoolPay dashboard, menu Integration.
* Store currency Indonesian rupiah (IDR).
* Order totals from Rp 10.000 to Rp 100.000.000. CoolPay is hidden at checkout for other totals.

= Refunds =

Refunds are not made from WooCommerce. Return the money to the customer yourself, then record the refund in the order as a manual refund.

== External services ==

This plugin connects to CoolPay, the payment service of PT Hobicode Teknologi Indonesia, to take payments. It cannot work without it.

* **CoolPay API** (`https://api.coolpay.id`). When a customer places an order with CoolPay, the plugin creates a payment session with the order reference, the total, the shipping fee, the order lines (name, quantity, price, and the product image URL when it is an https URL), and the customer's name, email address, and phone number. When the payment status needs checking (thank-you page, fallback check every 10 minutes), the plugin reads the session status. When you open the settings page or press "Test connection", the plugin reads the list of payment methods of your account. Requests are authenticated with your secret key.
* **CoolPay payment popup** (`https://coolpay.id/v1/coolpay.js`). On the order payment page the plugin loads this script from CoolPay. It opens the CoolPay payment window, where the customer chooses a method and pays. The script and the window are served by CoolPay and receive the customer's browser data (IP address, user agent) as any web page does.
* **Callbacks from CoolPay.** CoolPay sends payment statuses to your store's callback URL (`/?wc-api=coolpay`). The plugin only accepts callbacks signed with one of your saved callback secrets.

CoolPay terms of service: https://coolpay.id/terms
CoolPay privacy policy: https://coolpay.id/privacy

== Installation ==

1. Install and activate WooCommerce, and set the store currency to Indonesian rupiah (IDR).
2. Upload the plugin zip in Plugins, Add New, Upload Plugin, and activate it.
3. Open WooCommerce, Settings, Payments, CoolPay.
4. Choose the mode ("Mode uji" for test payments, "Live" for real money).
5. Paste the secret key and the callback secret of that mode from the CoolPay dashboard, menu Integration: test keys (`cp_test_sk_`, `cp_test_whsec_`) in the test pair, live keys (`cp_live_sk_`, `cp_live_whsec_`) in the live pair. When you move from test to live, keep the test callback secret saved: late test callbacks still arrive at the same URL.
6. Copy the callback URL shown in the settings and set it as the callback URL in the CoolPay dashboard, menu Integration.
7. Press "Test connection", then enable CoolPay and save.

Use one CoolPay account per store. A second store, or a staging copy of this store, must use its own order reference prefix (for example `STAGING-`) or its own CoolPay account, so the orders of the two sites are never mixed up. The plugin records the store address when the first payment session is created; when the store later runs at another address (a staging clone, a moved site), the admin shows a warning. Only the "Tandai sudah diperiksa" (Mark as checked) button clears it; saving the settings does not. Press it after the copy uses its own prefix or CoolPay account, or when the store really moved to this address. The prefix must end with a character that is not a digit.

== Frequently Asked Questions ==

= CoolPay does not appear at checkout =

Check that CoolPay is enabled, the secret key and the callback secret of the selected mode are saved, the store currency is IDR, and the order total is between Rp 10.000 and Rp 100.000.000.

= Orders stay pending after the customer paid =

CoolPay could not reach your callback URL. Check that the URL in the CoolPay dashboard is the one shown in the plugin settings, and that your firewall or security plugin does not block POST requests to `/?wc-api=coolpay`. The fallback check still updates these orders within about 10 minutes.

= How do I hide CoolPay at checkout for a while? =

Untick "Aktifkan CoolPay" in the CoolPay settings. Callbacks, the status check on the thank-you page and the fallback check keep working for orders that are already waiting for payment. Do not deactivate the whole plugin while orders are waiting for payment: then nothing receives the CoolPay callbacks, CoolPay keeps resending them, and those orders are not updated until the plugin is active again.

= The settings say the callback secret of the other mode is not saved =

Test and live callbacks arrive at the same callback URL. A callback that no saved callback secret can check is refused, and CoolPay holds the next callbacks of your account while it retries (up to about an hour). Save the callback secret of both modes, even if you only use one.

= Can I test without real money? =

Yes. Choose "Mode uji" and save the test keys (`cp_test_`). Pay the test bills in the CoolPay dashboard, Integration, Sandbox, "Simulator pembayaran". Test payments can never pay an order while the store is in Live mode.

= Can I point the plugin at another CoolPay address? =

Only for development, with the `COOLPAY_API_BASE` and `COOLPAY_JS_BASE` constants in `wp-config.php`. Both must be https addresses; plain http is accepted only for localhost, 127.0.0.1 and ::1. Otherwise CoolPay is turned off and the settings page says why.

= Does the plugin make refunds? =

No. Refund the customer yourself and record a manual refund in the order.

= Another plugin also bundles the CoolPay PHP library =

The plugin bundles the CoolPay PHP library (the exact commit is recorded in `composer.json`). If another plugin loads its own copy first, CoolPay for WooCommerce runs on that copy, shows a warning in the admin and writes the path of the other copy to the log (at most once an hour). Every library class the plugin uses is checked. Keep both plugins up to date, or deactivate the other one. Giving the bundled library its own namespace is planned before a second CoolPay plugin for WordPress is released.

== Screenshots ==

1. CoolPay at the block checkout.
2. The CoolPay payment popup on the order payment page.
3. The thank-you page after the payment is confirmed.
4. The settings page with "Test connection".

== Changelog ==

= 1.0.2 =
* Plugin URI now points to the plugin's own page, and composer.json ships with the vendor/ folder. No change in how the plugin works.

= 1.0.1 =
* The bundled CoolPay PHP library moves to 1.0.1 (now named cool-payment/coolpay-php). No change in how the plugin works.

= 1.0.0 =
* First release: CoolPay payment popup for classic and block checkout, test and live key pairs with a mode selector, signed callbacks checked against every saved callback secret, all payment sessions of an order tracked, fallback status check, HPOS support, Indonesian translation.

== Upgrade Notice ==

= 1.0.2 =
Packaging and header changes only. No change in behaviour.

= 1.0.1 =
Bundles CoolPay PHP library 1.0.1. No change in behaviour.

= 1.0.0 =
First release.
