# Changelog

All notable changes to CoolPay for WooCommerce. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses [Semantic Versioning](https://semver.org/).

## [1.0.0] - 2026-12-16

### Added

- CoolPay payment gateway (`coolpay`) for the classic checkout and the Cart and Checkout blocks, with HPOS support.
- Payment in the CoolPay popup on the order payment page, opened automatically, with a "Pay now" button to reopen it.
- One checkout session per order and amount, reused while it has time left, created with a stable idempotency key.
- Signed callback endpoint (`/?wc-api=coolpay`): signature, merchant code, mode, and amount checks; idempotent per reference and status; database lock against concurrent callbacks.
- Payment rules: late payments win over failed or cancelled orders, duplicate payments are recorded without a status change, expired bills cancel the order only after the session ended, amount mismatches put the order on hold.
- Fallback status check every 10 minutes (Action Scheduler) for unpaid CoolPay orders of the last 48 hours.
- Thank-you page payment status that updates by itself.
- Settings with masked keys, read-only callback URL, payment method selection, payment time, merchant reference prefix, debug log with secrets masked, and a "Test connection" button.
- Indonesian translation.
