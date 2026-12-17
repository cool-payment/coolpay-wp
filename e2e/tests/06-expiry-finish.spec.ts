import { expect, test } from '@playwright/test';
import { shot } from '../lib/env';
import { adminContext } from '../lib/shop';
import { loadState } from '../lib/state';
import { coolpayLog, order, setGatewayOption, wp } from '../lib/wp';

/** Seconds after its end time before a session counts as ended (CoolPay_WC_Sessions::GRACE). */
const GRACE = 120;

/** Waits until a Unix time (seconds). */
async function waitUntil(unix: number, why: string): Promise<void> {
  const ms = unix * 1000 - Date.now();
  if (ms > 0) {
    console.log(`waiting ${Math.ceil(ms / 1000)} s ${why}`);
    await new Promise((resolve) => setTimeout(resolve, ms));
  }
}

/** Runs the scheduled fallback check now, with CoolPay hidden at checkout ("Aktifkan CoolPay" off). */
function runFallbackCheck(): void {
  const action = wp('action-scheduler', 'action', 'list', '--hook=coolpay_wc_poll_pending', '--status=pending', '--field=id', '--per_page=1');
  expect(action).toMatch(/^\d+$/);
  setGatewayOption('enabled', 'no');
  try {
    wp('action-scheduler', 'action', 'run', action);
  } finally {
    setGatewayOption('enabled', 'yes');
  }
}

/**
 * Ends the expiry scenario of 00-expiry-start: no bill was paid and the session ran out. CoolPay sends no callback for
 * a session nobody chose a method in, so the fallback check (Action Scheduler, every 10 minutes) finds the expired
 * session and cancels the order, but only once the session's end time plus the 2-minute grace has passed (a late
 * payment can still complete it until then).
 */
test('the pending order is cancelled by the fallback check after its session expired', async ({ browser }) => {
  const state = loadState();
  expect(state.expiryOrder, 'run 00-expiry-start first').toBeTruthy();
  const id = Number(state.expiryOrder);
  const expiryAt = Number(state.expiryAt);
  test.setTimeout(Math.max(0, (expiryAt + GRACE + 10) * 1000 - Date.now()) + 240_000);
  await waitUntil(expiryAt + 10, `for the payment session of order ${id} to end`);
  expect(order(id).status).toBe('pending');

  // Just after its end time a late payment can still complete the session: an "expired" read is not acted on yet.
  // Run the scheduled check now instead of waiting for its next turn. CoolPay is hidden at checkout meanwhile:
  // orders already waiting for payment must still be checked.
  runFallbackCheck();
  const early = order(id);
  expect(early.status).toBe('pending');
  const sessions = early.meta._coolpay_sessions as Array<{ status: string }>;
  expect(sessions.map((x) => x.status)).toEqual(['open', 'open']);
  expect(Number(early.meta._coolpay_last_checked)).toBeGreaterThan(0);
  console.log(coolpayLog(`Order ${id}: session`).filter((line) => line.includes('reads expired')).join('\n'));

  // After its end time plus the grace, the expired reads are final: the order is cancelled.
  await waitUntil(expiryAt + GRACE + 10, `for the grace after the end of the session of order ${id}`);
  runFallbackCheck();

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
