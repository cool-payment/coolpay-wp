import { expect, test } from '@playwright/test';
import { merchant, shot } from '../lib/env';
import { adminContext } from '../lib/shop';
import { wp, wpEvalWithEnv } from '../lib/wp';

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
    // The success line is green; the warning is on its own line, in the warning style.
    await expect(result).toHaveClass(/is-ok/);
    await expect(result).toHaveCSS('color', 'rgb(30, 122, 52)');
    await expect(result).not.toContainText('Callback secret mode live belum disimpan');
    const warning = page.locator('#coolpay-wc-test-warnings .coolpay-wc-test-warning');
    await expect(warning).toHaveCount(1);
    await expect(warning).toContainText('Callback secret mode live belum disimpan');
    await expect(warning).toHaveCSS('border-left-color', 'rgb(219, 166, 23)');
    const [resultBox, warningBox] = [await result.boundingBox(), await warning.boundingBox()];
    expect(warningBox!.y).toBeGreaterThanOrEqual(resultBox!.y + resultBox!.height);
    await page.evaluate(() => window.scrollTo(0, 0));
    await page.screenshot({ path: shot('11-admin-settings-test-connection.png'), fullPage: true });

    // A wrong key typed in the field is reported in plain words, and nothing is saved.
    await secretInput.fill('cp_test_sk_thisKeyIsNotValid_0000');
    await page.locator('#coolpay-wc-test-connection').click();
    await expect(result).toContainText('CoolPay tidak mengenali secret key ini');
    await expect(result).toHaveClass(/is-error/);
    await expect(warning).toHaveCount(0);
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

test('a copy of the store at another address shows a warning until it is marked as checked', async ({ browser }) => {
  // The address recorded when the first payment session was created (by the earlier tests).
  const recorded = wp('eval', `echo (string) get_option('coolpay_wc_site_url', '');`);
  expect(recorded).toBe('http://localhost:8081');
  const notice = (page: import('@playwright/test').Page) =>
    page.locator('.notice-warning').filter({ hasText: 'Toko ini sekarang berjalan di http://localhost:8081' });
  const context = await adminContext(browser);
  try {
    // Pretend the first session was created by the original store, so this site is a copy of it.
    wpEvalWithEnv(`update_option('coolpay_wc_site_url', getenv('COOLPAY_E2E_VALUE'), false);`, { COOLPAY_E2E_VALUE: 'https://toko-asli.example' });
    const page = await context.newPage();
    await page.goto('/wp-admin/admin.php?page=wc-settings&tab=checkout&section=coolpay');
    await expect(notice(page)).toBeVisible();
    await expect(notice(page)).toContainText('sesi pembayaran CoolPay pertamanya dibuat di https://toko-asli.example');
    await expect(notice(page)).toContainText('beri salinan ini awalan referensi pesanan sendiri atau akun CoolPay sendiri');
    await expect(notice(page)).toContainText('Tekan setelah salinan ini memakai awalan atau akun CoolPay sendiri, atau bila toko memang pindah ke alamat ini.');
    // Saving the settings does not clear it: only the explicit confirmation does. (WooCommerce enables the save
    // button only after a field changed: the title is typed again with the same value.)
    await page.locator('#woocommerce_coolpay_title').fill('Bayar dengan CoolPay');
    await page.locator('#woocommerce_coolpay_title').press('Tab');
    await page.locator('button[name="save"]').click();
    await page.waitForLoadState('domcontentloaded');
    await expect(notice(page)).toBeVisible();
    expect(wp('eval', `echo (string) get_option('coolpay_wc_site_url', '');`)).toBe('https://toko-asli.example');
    // Shown on the plugins page too, and CoolPay stays enabled: it is a warning only.
    await page.goto('/wp-admin/plugins.php');
    await expect(notice(page)).toBeVisible();
    expect(wp('eval', `echo WC()->payment_gateways()->payment_gateways()['coolpay']->is_available() ? 'shown' : 'hidden';`)).toBe('shown');

    // Checked (own prefix or account, or the store really moved): the new address is recorded and the warning goes away.
    await notice(page).getByRole('link', { name: 'Tandai sudah diperiksa' }).click();
    await page.waitForURL(/section=coolpay/);
    await expect(notice(page)).toHaveCount(0);
    expect(wp('eval', `echo (string) get_option('coolpay_wc_site_url', '');`)).toBe('http://localhost:8081');
  } finally {
    wpEvalWithEnv(`update_option('coolpay_wc_site_url', getenv('COOLPAY_E2E_VALUE'), false);`, { COOLPAY_E2E_VALUE: recorded });
    await context.close();
  }
});
