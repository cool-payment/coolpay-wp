import { expect, test } from '@playwright/test';
import { merchant, shot } from '../lib/env';
import { adminContext } from '../lib/shop';

test('settings page: mode, both key pairs masked, callback URL shown, "Tes koneksi" succeeds', async ({ browser }) => {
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
    const secretInput = page.locator('#woocommerce_coolpay_test_secret_key');
    await expect(secretInput).toHaveAttribute('type', 'password');
    await expect(secretInput).toHaveValue('');
    expect(await secretInput.getAttribute('placeholder')).toMatch(/^cp_test_sk_•+.{4}$/);
    expect(await page.locator('#woocommerce_coolpay_test_callback_secret').getAttribute('placeholder')).toMatch(/^cp_test_whsec_•+.{4}$/);

    // Mode selector and a live pair next to the test pair; the live pair is empty here.
    const mode = page.locator('#woocommerce_coolpay_mode');
    await expect(mode).toHaveValue('sandbox');
    await expect(mode.locator('option:checked')).toHaveText('Mode uji');
    await expect(mode.locator('option[value="live"]')).toHaveText('Live');
    for (const id of ['live_secret_key', 'live_callback_secret']) {
      const input = page.locator(`#woocommerce_coolpay_${id}`);
      await expect(input).toHaveAttribute('type', 'password');
      expect(await input.getAttribute('placeholder')).toMatch(/^cp_live_(sk|whsec)_\.\.\.$/);
    }

    await expect(page.locator('#woocommerce_coolpay_callback_url')).toHaveValue('http://localhost:8081/?wc-api=coolpay');
    // The merchant code is not typed: it is learned from the verified callbacks of the earlier tests.
    await expect(page.locator('.coolpay-wc-merchant-code')).toHaveText(`${m.COOLPAY_MERCHANT_CODE} (mode uji)`);
    // The live callback secret is missing: callbacks of that mode would be refused and hold the queue.
    await expect(page.locator('.notice-warning').filter({ hasText: 'Callback secret mode live belum disimpan' })).toBeVisible();

    await page.locator('#coolpay-wc-test-connection').click();
    const result = page.locator('#coolpay-wc-test-result');
    await expect(result).toContainText('Terhubung ke CoolPay dalam mode uji');
    await expect(result).toContainText('metode pembayaran aktif');
    await expect(result).toContainText('QRIS');
    await expect(result).toContainText('Callback secret mode live belum disimpan');
    await page.evaluate(() => window.scrollTo(0, 0));
    await page.screenshot({ path: shot('11-admin-settings-test-connection.png'), fullPage: true });

    // A wrong key typed in the field is reported in plain words, and nothing is saved.
    await secretInput.fill('cp_test_sk_thisKeyIsNotValid_0000');
    await page.locator('#coolpay-wc-test-connection').click();
    await expect(result).toContainText('CoolPay tidak mengenali secret key ini');
    // A live key typed while Mode uji is selected is refused before calling CoolPay.
    await secretInput.fill('cp_live_sk_thisKeyIsNotValid_0000');
    await page.locator('#coolpay-wc-test-connection').click();
    await expect(result).toContainText('Secret key ini untuk mode yang lain');
    await secretInput.fill('');

    // A reference prefix that ends with a digit is refused (WC-1 + 23 would equal WC- + 123).
    const prefix = page.locator('#woocommerce_coolpay_merchant_ref_prefix');
    await prefix.fill('WC-1');
    await page.locator('button[name="save"]').click();
    await expect(page.locator('#message.error, .notice-error').filter({ hasText: 'Awalan referensi pesanan tidak disimpan' })).toBeVisible();
    await expect(page.locator('#woocommerce_coolpay_merchant_ref_prefix')).toHaveValue('WC-');
  } finally {
    await context.close();
  }
});
