import { expect, test } from '@playwright/test';
import { dashboardContext, payInSimulator, sandboxTransactions } from '../lib/coolpay';
import { shot } from '../lib/env';
import { adminContext, addToCart, chooseBcaVa, expectThankYouStatus, popupShot, fillBlockCheckout, placeBlockOrder, popupFrame, waitForMethods } from '../lib/shop';
import { saveState } from '../lib/state';
import { coolpayLog, order } from '../lib/wp';

test('block checkout, BCA virtual account paid in the sandbox simulator', async ({ page, browser }) => {
  await page.goto('/shop/');
  await expect(page.getByText('Kopi Susu Gula Aren').first()).toBeVisible();
  await page.screenshot({ path: shot('01-shop.png'), fullPage: true });

  await addToCart(page, 'kopi-susu-gula-aren');
  await fillBlockCheckout(page);
  await expect(page.getByText('Rp 60.000').last()).toBeVisible();
  await page.screenshot({ path: shot('02-block-checkout.png'), fullPage: true });

  const id = await placeBlockOrder(page);
  await expect(page.locator('#coolpay-wc-pay-button')).toHaveText('Bayar sekarang');

  const popup = await waitForMethods(page);
  await expect(popup.getByText(`WC-${id}`)).toBeVisible();
  await expect(popup.getByText('Rp 60.000').first()).toBeVisible();
  await popupShot(page, '03-popup-methods.png');

  // One session for checkout and the order-pay page: with 24 hours left it is reused, not created again.
  const created = coolpayLog(`Order ${id}: checkout session`);
  expect(created).toHaveLength(1);
  expect(created[0]).toContain(`(attempt 1, Idempotency-Key WC-${id}-60000-1)`);
  expect(Number(order(id).meta._coolpay_session_attempt)).toBe(1);

  const va = await chooseBcaVa(popup);
  await popupShot(page, '04-popup-va.png');
  expect(order(id).status).toBe('pending');

  // The merchant pays the VA in the CoolPay dashboard, Sandbox, "Simulator pembayaran".
  const dashboard = await dashboardContext(browser);
  let reference = '';
  try {
    const bill = (await sandboxTransactions(dashboard, 20)).find((t) => t.vaNumber && t.vaNumber.replace(/\s+/g, '') === va);
    expect(bill, 'the VA bill is in the sandbox transaction list').toBeTruthy();
    expect(bill!.amount).toBe(60000);
    reference = bill!.ref;
    const admin = await dashboard.newPage();
    const paid = await payInSimulator(admin, va, '05-dashboard-simulator.png');
    expect(paid).toBe(reference);
    saveState({ paidOrder: id, paidReference: reference, paidTransactionId: bill!.id });
  } finally {
    await dashboard.close();
  }

  // The popup shows the payment; it closes by itself after a few seconds and the shop takes over.
  await page.bringToFront();
  await expect(popupFrame(page).getByText('Terima kasih, pembayaran Anda berhasil.')).toBeVisible({ timeout: 60_000 });
  await popupShot(page, '06-popup-paid.png');

  await page.waitForURL(/order-received/, { timeout: 60_000 });
  await expectThankYouStatus(page, 'paid');
  await expect(page.locator('#coolpay-wc-status')).toContainText('Pembayaran diterima');
  await page.screenshot({ path: shot('07-thankyou-paid.png'), fullPage: true });

  const o = order(id);
  expect(o.status).toBe('processing');
  expect(o.transaction_id).toBe(reference);
  // The claim of the payment is bound to this order (ID and merchant_ref) and recorded once the order was marked paid.
  expect(o.meta._coolpay_claim).toMatchObject({ reference, order_id: Number(id), merchant_ref: `WC-${id}`, recorded: true });
  expect(Number(o.meta._coolpay_order_id)).toBe(Number(id));
  expect(o.notes.join('\n')).toContain(`Referensi: ${reference}`);
  expect(o.notes.join('\n')).toContain('BCA Virtual Account');

  const adminCtx = await adminContext(browser);
  try {
    const adminPage = await adminCtx.newPage();
    await adminPage.goto(`/wp-admin/admin.php?page=wc-orders&action=edit&id=${id}`);
    await expect(adminPage.locator('#order_status')).toHaveValue('wc-processing');
    await expect(adminPage.locator('.order_notes')).toContainText(reference);
    await adminPage.screenshot({ path: shot('08-admin-order-processing.png'), fullPage: true });
  } finally {
    await adminCtx.close();
  }
});
