# Changelog

All notable changes to CoolPay for WooCommerce. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses [Semantic Versioning](https://semver.org/).

## [1.0.0] - 2026-12-16

### Added

- CoolPay payment gateway (`coolpay`) for the classic checkout and the Cart and Checkout blocks, with HPOS support.
- Payment in the CoolPay popup on the order payment page, opened automatically, with a "Pay now" button to reopen it.
- Test and live key pairs (secret key and callback secret) with a mode selector ("Mode uji" / "Live").
- One checkout session per order at a time, reused while at least 20 minutes remain; otherwise a new session with the Idempotency-Key `<merchant_ref>-<amount>-<attempt>` and the attempt counter stored on the order before each create call. A key CoolPay refuses as already used (or that replays a session that has already ended) moves to the next attempt, at most 5 per request. Every session of an order is kept: before a stored session is replaced it is read, and a paid one is applied instead of creating a new session.
- Only rupiah orders: the order's own currency is checked at checkout, on the order payment page and before any session is created; a payment for a non-IDR order puts it on hold.
- Signed callback endpoint (`/?wc-api=coolpay`) shared by both modes: the signature is checked against every saved callback secret and the verifying secret gives the mode; a saved secret that cannot verify anything is skipped and logged as a configuration fault. 401 only when no secret verifies (logged at most a few times a minute); verified callbacks of the inactive mode, with a disagreeing `sandbox` flag, or for an unknown, deleted or session-less order are answered 200 "ignored" and never touch an order; 5xx only for a busy order lock or a database fault. An order is paid only when the callback mode equals the active mode and the order has a session of that mode and amount created by this site. A verified live payment ignored in test mode leaves a staff note on its order. Idempotent per reference and status; database lock (at most 3 s wait, never held across a CoolPay request) against concurrent callbacks.
- Callbacks answer within about 3 seconds: decided from stored data without calling CoolPay, order e-mails deferred during the callback.
- The merchant code is learned from verified callbacks and shown read-only; another code never drops a payment (warning in the log and the admin).
- Warning in the settings and in "Test connection" when the callback secret of the other mode is missing.
- The reference prefix must end with a character that is not a digit. One CoolPay account per store: a second store or a staging copy needs its own prefix or account.
- The release zip bundles the coolpay-php commit pinned in `composer.json` (`extra.coolpay-php.commit`): the library files are taken from that commit with `git archive` and the vendor copy is checked against it; the build fails on any difference or when `../coolpay-php` does not have that commit. An admin notice and an error log line appear when another plugin loaded its own copy of the library first. Giving the bundled library its own namespace is planned before a second CoolPay WordPress plugin exists.
- `LICENSE` with the GPL-2.0 text.
- `COOLPAY_API_BASE` and `COOLPAY_JS_BASE` overrides must be https (plain http only for loopback hosts); otherwise CoolPay is turned off with an admin notice.
- Payment rules: late payments win over failed or cancelled orders, duplicate payments are recorded without a status change, a failed bill marks the order failed (still payable, never cancelled), expired bills cancel the order only after all its sessions ended, amount mismatches put the order on hold.
- Fallback status check every 10 minutes (Action Scheduler) for unpaid CoolPay orders whose sessions are not settled, least recently checked first; it keeps running when CoolPay is hidden at checkout.
- Thank-you page and payment page status that update by themselves and stop or slow down after about 15 minutes; status reads in a customer's request use one short try without retries.
- Settings with masked keys, read-only callback URL, payment method selection, payment time, merchant reference prefix, debug log with secrets masked, and a "Test connection" button.
- Indonesian translation.
