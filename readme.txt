=== CoolPay for WooCommerce ===
Contributors: hobicode
Tags: payment gateway, qris, virtual account, indonesia, rupiah
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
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
* Callbacks the store does not act on (the other mode, an unknown order, another merchant) are answered 200 and logged, so they never hold the CoolPay delivery queue.
* One payment session per order, reused while at least 20 minutes remain; after that a new session is created with a new attempt number.
* Safe against repeated and concurrent callbacks: each payment status is applied once, under a database lock.
* A late payment still wins: an order that failed or was cancelled becomes paid when CoolPay confirms a payment for it.
* A second payment for an already paid order is recorded in an order note ("Pembayaran ganda") and in the `coolpay_duplicate_payment` action, without changing the order status.
* Fallback check every 10 minutes (Action Scheduler) for unpaid CoolPay orders of the last 48 hours, in case a callback cannot reach your server.
* The thank-you page shows the payment status and updates by itself until the payment is confirmed.
* "Test connection" button in the settings, with clear messages in Indonesian.
* Optional debug log (WooCommerce, Status, Logs, source "coolpay") with secrets masked.
* Indonesian translation included.

= Requirements =

* A CoolPay merchant account. Copy the secret key and the callback secret of each mode you use (test, live) from the CoolPay dashboard, menu Integration.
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

== Frequently Asked Questions ==

= CoolPay does not appear at checkout =

Check that CoolPay is enabled, the secret key and the callback secret of the selected mode are saved, the store currency is IDR, and the order total is between Rp 10.000 and Rp 100.000.000.

= Orders stay pending after the customer paid =

CoolPay could not reach your callback URL. Check that the URL in the CoolPay dashboard is the one shown in the plugin settings, and that your firewall or security plugin does not block POST requests to `/?wc-api=coolpay`. The fallback check still updates these orders within about 10 minutes.

= Can I test without real money? =

Yes. Choose "Mode uji" and save the test keys (`cp_test_`). Pay the test bills in the CoolPay dashboard, Integration, Sandbox, "Simulator pembayaran". Test payments can never pay an order while the store is in Live mode.

= Can I point the plugin at another CoolPay address? =

Only for development, with the `COOLPAY_API_BASE` and `COOLPAY_JS_BASE` constants in `wp-config.php`. Both must be https addresses; plain http is accepted only for localhost, 127.0.0.1 and ::1. Otherwise CoolPay is turned off and the settings page says why.

= Does the plugin make refunds? =

No. Refund the customer yourself and record a manual refund in the order.

== Screenshots ==

1. CoolPay at the block checkout.
2. The CoolPay payment popup on the order payment page.
3. The thank-you page after the payment is confirmed.
4. The settings page with "Test connection".

== Changelog ==

= 1.0.0 =
* First release: CoolPay payment popup for classic and block checkout, test and live key pairs with a mode selector, signed callbacks checked against every saved callback secret, fallback status check, HPOS support, Indonesian translation.

== Upgrade Notice ==

= 1.0.0 =
First release.
