import { expect, test } from '@playwright/test';
import { shot } from '../lib/env';
import { adminContext } from '../lib/shop';
import { loadState } from '../lib/state';
import { order, setGatewayOption, wp } from '../lib/wp';

/**
 * Ends the expiry scenario of 00-expiry-start: no bill was paid and the session ran out. CoolPay sends no callback for
 * a session nobody chose a method in, so the fallback check (Action Scheduler, every 10 minutes) finds the expired
 * session and cancels the order.
 */
test('the pending order is cancelled by the fallback check after its session expired', async ({ browser }) => {
  const state = loadState();
  expect(state.expiryOrder, 'run 00-expiry-start first').toBeTruthy();
  const id = Number(state.expiryOrder);
  const waitMs = (Number(state.expiryAt) + 10) * 1000 - Date.now();
  test.setTimeout(Math.max(0, waitMs) + 180_000);
  if (waitMs > 0) {
    console.log(`waiting ${Math.ceil(waitMs / 1000)} s for the payment session of order ${id} to end`);
    await new Promise((resolve) => setTimeout(resolve, waitMs));
  }
  expect(order(id).status).toBe('pending');

  // Run the scheduled check now instead of waiting for its next turn. CoolPay is hidden at checkout meanwhile
  // ("Aktifkan CoolPay" off): orders already waiting for payment must still be checked.
  const action = wp('action-scheduler', 'action', 'list', '--hook=coolpay_wc_poll_pending', '--status=pending', '--field=id', '--per_page=1');
  expect(action).toMatch(/^\d+$/);
  setGatewayOption('enabled', 'no');
  try {
    wp('action-scheduler', 'action', 'run', action);
  } finally {
    setGatewayOption('enabled', 'yes');
  }

  const o = order(id);
  expect(o.status).toBe('cancelled');
  expect(o.notes.join('\n')).toContain('Batas waktu pembayaran CoolPay sudah habis');
  expect(o.notes.join('\n')).toContain('dikonfirmasi lewat pengecekan status ke CoolPay');
  // Every session of the order is settled now: it leaves the polling set.
  expect(o.meta._coolpay_last_checked).toBeUndefined();
  // The check is scheduled again.
  expect(wp('action-scheduler', 'action', 'list', '--hook=coolpay_wc_poll_pending', '--status=pending', '--format=count')).toBe('1');

  const context = await adminContext(browser);
  try {
    const page = await context.newPage();
    await page.goto(`/wp-admin/admin.php?page=wc-orders&action=edit&id=${id}`);
    await expect(page.locator('#order_status')).toHaveValue('wc-cancelled');
    await expect(page.locator('.order_notes')).toContainText('Batas waktu pembayaran CoolPay sudah habis');
    await page.screenshot({ path: shot('12-order-cancelled-expired.png'), fullPage: true });
  } finally {
    await context.close();
  }
});
