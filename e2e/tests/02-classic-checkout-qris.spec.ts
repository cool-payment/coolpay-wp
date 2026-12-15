import { expect, test } from '@playwright/test';
import { dashboardContext, payInSimulator } from '../lib/coolpay';
import { shot } from '../lib/env';
import { addToCart, chooseQris, expectThankYouStatus, popupShot, fillClassicCheckout, popupFrame, waitForMethods } from '../lib/shop';
import { order, orderIdFromUrl } from '../lib/wp';

test('classic checkout with coupon HEMAT10 and shipping, paid with QRIS', async ({ page, browser }) => {
  await addToCart(page, 'paket-kue-basah');
  await page.goto('/checkout-klasik/');

  // HEMAT10 takes 10% off: Rp 125.000 - Rp 12.500 + Rp 10.000 shipping = Rp 122.500.
  await page.locator('.showcoupon').click();
  await page.locator('#coupon_code').fill('HEMAT10');
  await page.locator('button[name="apply_coupon"]').click();
  await expect(page.locator('.woocommerce-message, .wc-block-components-notice-banner.is-success').first()).toContainText('berhasil');
  await expect(page.locator('.order-total')).toContainText('122.500');
  await expect(page.locator('.cart-discount')).toContainText('hemat10');

  await fillClassicCheckout(page);
  await page.locator('#payment_method_coolpay').check({ force: true });
  await expect(page.locator('.payment_box.payment_method_coolpay')).toContainText('QRIS dan Virtual Account');
  await page.screenshot({ path: shot('09-classic-checkout-coupon.png'), fullPage: true });

  await page.locator('#place_order').click();
  await page.waitForURL(/order-pay/);
  const id = orderIdFromUrl(page.url());
  expect(order(id).total).toBe('122500');

  const popup = await waitForMethods(page);
  await expect(popup.getByText('Rp 122.500').first()).toBeVisible();
  // The item lines (before the discount) do not add up to the total, so CoolPay shows one summary line.
  await popup.getByRole('button', { name: /^Total bayar.*Rincian$/ }).click();
  await expect(popup.getByText(`Pesanan #${id}`)).toBeVisible();
  await expect(popup.getByText('Paket Kue Basah')).toHaveCount(0);
  await expect(popup.getByText('Ongkos kirim')).toBeVisible();
  await popup.getByRole('button', { name: /^Total bayar.*Tutup$/ }).click();

  const qr = await chooseQris(page, popup);
  await popupShot(page, '10-popup-qris.png');

  const dashboard = await dashboardContext(browser);
  let reference = '';
  try {
    reference = await payInSimulator(await dashboard.newPage(), qr);
    expect(reference).toMatch(/^[A-Z]+-\d+$/);
  } finally {
    await dashboard.close();
  }

  await page.bringToFront();
  await expect(popupFrame(page).getByText('Terima kasih, pembayaran Anda berhasil.')).toBeVisible({ timeout: 60_000 });
  await page.waitForURL(/order-received/, { timeout: 60_000 });
  await expectThankYouStatus(page, 'paid');

  const o = order(id);
  expect(o.status).toBe('processing');
  expect(o.transaction_id).toBe(reference);
  expect(o.notes.join('\n')).toContain(`Referensi: ${reference}`);
  expect(o.notes.join('\n')).toContain('QRIS');
});
