import { expect, test } from '@playwright/test';
import { merchant, shot } from '../lib/env';
import { adminContext } from '../lib/shop';

test('settings page: keys masked, callback URL shown, "Tes koneksi" succeeds', async ({ browser }) => {
  const context = await adminContext(browser);
  try {
    const page = await context.newPage();
    await page.goto('/wp-admin/admin.php?page=wc-settings&tab=checkout&section=coolpay');
    await expect(page.getByRole('heading', { name: 'CoolPay' }).first()).toBeVisible();

    // The secret values never reach the page: only a masked hint.
    const m = merchant();
    const html = await page.content();
    expect(html.includes(m.COOLPAY_SECRET_KEY), 'secret key in the page').toBe(false);
    expect(html.includes(m.COOLPAY_CALLBACK_SECRET), 'callback secret in the page').toBe(false);
    const secretInput = page.locator('#woocommerce_coolpay_secret_key');
    await expect(secretInput).toHaveAttribute('type', 'password');
    await expect(secretInput).toHaveValue('');
    expect(await secretInput.getAttribute('placeholder')).toMatch(/^cp_test_sk_•+.{4}$/);

    await expect(page.locator('#woocommerce_coolpay_callback_url')).toHaveValue('http://localhost:8081/?wc-api=coolpay');

    await page.locator('#coolpay-wc-test-connection').click();
    const result = page.locator('#coolpay-wc-test-result');
    await expect(result).toContainText('Terhubung ke CoolPay dalam mode uji');
    await expect(result).toContainText('metode pembayaran aktif');
    await expect(result).toContainText('QRIS');
    await page.evaluate(() => window.scrollTo(0, 0));
    await page.screenshot({ path: shot('11-admin-settings-test-connection.png'), fullPage: true });

    // A wrong key typed in the field is reported in plain words, and nothing is saved.
    await secretInput.fill('cp_test_sk_thisKeyIsNotValid_0000');
    await page.locator('#coolpay-wc-test-connection').click();
    await expect(result).toContainText('CoolPay tidak mengenali secret key ini');
    await secretInput.fill('');
  } finally {
    await context.close();
  }
});
