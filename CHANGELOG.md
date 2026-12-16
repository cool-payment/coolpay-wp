# Changelog

All notable changes to CoolPay for WooCommerce. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses [Semantic Versioning](https://semver.org/).

## [1.0.0] - 2026-12-16

### Added

- CoolPay payment gateway (`coolpay`) for the classic checkout and the Cart and Checkout blocks, with HPOS support.
- Payment in the CoolPay popup on the order payment page, opened automatically, with a "Pay now" button to reopen it.
- Test and live key pairs (secret key and callback secret) with a mode selector ("Mode uji" / "Live").
- One checkout session per order, reused while at least 20 minutes remain; otherwise a new session with the Idempotency-Key `<merchant_ref>-<amount>-<attempt>` and the attempt counter stored on the order.
- Signed callback endpoint (`/?wc-api=coolpay`) shared by both modes: the signature is checked against every saved callback secret and the verifying secret gives the mode. 401 only when no secret verifies; verified callbacks of the inactive mode, with a disagreeing `sandbox` flag, for another merchant, or for an unknown order are answered 200 "ignored" and never touch an order; 5xx only for transient faults. An order is paid only when the callback mode equals the active mode and the order's session mode. Idempotent per reference and status; database lock against concurrent callbacks.
- `COOLPAY_API_BASE` and `COOLPAY_JS_BASE` overrides must be https (plain http only for loopback hosts); otherwise CoolPay is turned off with an admin notice.
- Payment rules: late payments win over failed or cancelled orders, duplicate payments are recorded without a status change, expired bills cancel the order only after the session ended, amount mismatches put the order on hold.
- Fallback status check every 10 minutes (Action Scheduler) for unpaid CoolPay orders of the last 48 hours.
- Thank-you page payment status that updates by itself.
- Settings with masked keys, read-only callback URL, payment method selection, payment time, merchant reference prefix, debug log with secrets masked, and a "Test connection" button.
- Indonesian translation.
