import { expect, test } from '@playwright/test';
import { changeStatusInDashboard, dashboardContext, payInSimulator, transactionByVa } from '../lib/coolpay';
import { shot } from '../lib/env';
import { addToCart, chooseBcaVa, chooseQris, expectThankYouStatus, fillBlockCheckout, placeBlockOrder, popupFrame, waitForMethods, waitForMethodsOrRetry } from '../lib/shop';
import { order } from '../lib/wp';

/**
 * Bills that end without payment, set through the CoolPay sandbox:
 * - an expired bill while the payment session is still open keeps the order pending (the customer can pick another method);
 * - a failed bill is only a note: the order stays pending (no "failed" status, no failed-order e-mail);
 * - a later payment in the same session pays the order.
 */
test('expired and failed bills, then a later payment in the same session', async ({ page, browser }) => {
  test.setTimeout(360_000);
  await addToCart(page, 'kopi-susu-gula-aren');
  await fillBlockCheckout(page);
  const id = await placeBlockOrder(page);
  const payUrl = page.url();

  const dashboard = await dashboardContext(browser);
  const admin = await dashboard.newPage();
  try {
    // 1. BCA VA bill expires while the session is open: the order stays pending.
    let popup = await waitForMethods(page);
    const firstVa = await chooseBcaVa(popup);
    const first = await transactionByVa(dashboard, firstVa);
    await changeStatusInDashboard(admin, first.ref, 'Kedaluwarsa');
    await expect.poll(() => order(id).notes.join('\n'), { timeout: 60_000 }).toContain(`Tagihan CoolPay ${first.ref} kedaluwarsa`);
    expect(order(id).status).toBe('pending');

    // 2. The customer comes back and chooses BCA VA again; this bill fails: only a note, the order stays pending.
    await page.goto(payUrl);
    popup = await waitForMethods(page);
    const secondVa = await chooseBcaVa(popup);
    const second = await transactionByVa(dashboard, secondVa);
    expect(second.ref).not.toBe(first.ref);
    await changeStatusInDashboard(admin, second.ref, 'Gagal');
    await expect.poll(() => order(id).notes.join('\n'), { timeout: 60_000 }).toContain(
      `Tagihan CoolPay ${second.ref} gagal. Pesanan tetap menunggu pembayaran: pelanggan dapat memilih metode lain sampai sesi pembayaran berakhir.`,
    );
    const afterFail = order(id);
    expect(afterFail.status).toBe('pending');
    // It never passed through "failed" either (that is what sends the failed-order e-mail).
    expect(afterFail.notes.join('\n')).not.toMatch(/Gagal|failed/);

    // The thank-you page of the order still waits for the payment.
    await page.goto(payUrl.replace(/order-pay\/(\d+)\/?\?/, 'order-received/$1/?'));
    await expectThankYouStatus(page, 'pending');

    // 3. Pay in the same session, QRIS this time: the order is paid.
    await page.goto(payUrl);
    popup = await waitForMethodsOrRetry(page);
    const qr = await chooseQris(page, popup);
    const paidRef = await payInSimulator(admin, qr);
    await page.bringToFront();
    await expect(popupFrame(page).getByText('Terima kasih, pembayaran Anda berhasil.')).toBeVisible({ timeout: 60_000 });
    await page.waitForURL(/order-received/, { timeout: 60_000 });
    await expectThankYouStatus(page, 'paid');

    const o = order(id);
    expect(o.status).toBe('processing');
    expect(o.transaction_id).toBe(paidRef);
    expect(Number(o.meta._coolpay_session_attempt)).toBe(1);
  } finally {
    await dashboard.close();
  }
});
