import { expect, test } from '@playwright/test';
import { addToCart, fillBlockCheckout, placeBlockOrder, waitForMethods } from '../lib/shop';
import { saveState } from '../lib/state';
import { order, setGatewayOption } from '../lib/wp';

/**
 * Starts the expiry scenario: an order whose payment session lives 10 minutes (the API minimum). The customer opens
 * the popup and leaves without paying. 06-expiry-finish checks it after the session ended.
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
    // The receipt page reused the session created at checkout (one session, attempt 1).
    expect(Number(o.meta._coolpay_session_attempt)).toBe(1);
    saveState({ expiryOrder: id, expiryAt: Number(o.meta._coolpay_session_expires_at) });
  } finally {
    setGatewayOption('session_lifetime', '86400');
  }
});
