import { expect, test } from '@playwright/test';
import { addToCart, fillBlockCheckout, placeBlockOrder, waitForMethods } from '../lib/shop';
import { saveState } from '../lib/state';
import { coolpayLog, order, setGatewayOption } from '../lib/wp';

/**
 * Starts the expiry scenario: an order whose payment session lives 10 minutes (the API minimum; the settings page only
 * offers 1 hour or more). The customer opens the popup and leaves without paying. 06-expiry-finish checks it after the
 * session ended.
 *
 * It also shows the reuse rule: a stored session is shown again only with at least 20 minutes left, so with a
 * 10-minute lifetime the order-pay page does not reuse the session made at checkout but creates attempt 2, with the
 * next Idempotency-Key (never the key of attempt 1, which CoolPay would answer with the old session for 24 hours).
 */
test('an order with a 10-minute payment session is left unpaid', async ({ page }) => {
  setGatewayOption('session_lifetime', '600');
  try {
    await addToCart(page, 'kopi-susu-gula-aren');
    await fillBlockCheckout(page);
    const id = await placeBlockOrder(page);
    await waitForMethods(page);

    const o = order(id);
    expect(o.status).toBe('pending');
    expect(o.meta._coolpay_session_id).toBeTruthy();
    const left = Number(o.meta._coolpay_session_expires_at) - Math.floor(Date.now() / 1000);
    expect(left).toBeGreaterThan(400);
    expect(left).toBeLessThanOrEqual(600);
    // Checkout created attempt 1; with less than 20 minutes left the order-pay page created attempt 2.
    expect(Number(o.meta._coolpay_session_attempt)).toBe(2);
    expect(o.notes.filter((n) => n.startsWith('Sesi pembayaran CoolPay dibuat'))).toHaveLength(2);
    const created = coolpayLog(`Order ${id}: checkout session`);
    expect(created).toHaveLength(2);
    expect(created[0]).toContain(`(attempt 1, Idempotency-Key WC-${id}-60000-1)`);
    expect(created[1]).toContain(`(attempt 2, Idempotency-Key WC-${id}-60000-2)`);
    expect(created[1]).toContain(o.meta._coolpay_session_id);
    // Both sessions are kept: the bills of the first stay payable until its own expiry.
    const sessions = o.meta._coolpay_sessions as Array<{ id: string; attempt: number; mode: string; amount: number }>;
    expect(sessions.map((x) => x.attempt)).toEqual([1, 2]);
    expect(sessions[1].id).toBe(o.meta._coolpay_session_id);
    expect(sessions.every((x) => x.mode === 'sandbox' && x.amount === 60000)).toBe(true);
    expect(Number(o.meta._coolpay_last_checked)).toBeGreaterThan(0);
    saveState({ expiryOrder: id, expiryAt: Number(o.meta._coolpay_session_expires_at) });
  } finally {
    setGatewayOption('session_lifetime', '86400');
  }
});
