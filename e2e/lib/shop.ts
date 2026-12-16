import { expect, type Browser, type BrowserContext, type FrameLocator, type Page, type Request } from '@playwright/test';
import { shot, SITE_URL, WP_ADMIN_STATE } from './env';

export const CUSTOMER = {
  email: 'budi.santoso@example.com',
  firstName: 'Budi',
  lastName: 'Santoso',
  address: 'Jl. Kebon Sirih No. 10',
  city: 'Jakarta Pusat',
  postcode: '10340',
  phone: '0812-3456-7890',
};

/** Adds one product to the cart from its product page. */
export async function addToCart(page: Page, slug: string): Promise<void> {
  await page.goto(`/product/${slug}/`);
  await page.getByRole('button', { name: 'Tambah ke keranjang', exact: true }).click();
  await expect(page.getByRole('alert').or(page.locator('.woocommerce-message')).first()).toBeVisible();
}

/** Fills the Checkout block (shipping address also used for billing) and picks CoolPay. */
export async function fillBlockCheckout(page: Page): Promise<void> {
  await page.goto('/checkout/');
  await page.getByLabel('Alamat email').fill(CUSTOMER.email);
  await page.getByLabel('Nama depan').fill(CUSTOMER.firstName);
  await page.getByLabel('Nama belakang').fill(CUSTOMER.lastName);
  await page.getByLabel('Alamat', { exact: true }).fill(CUSTOMER.address);
  await page.getByLabel('Kota').fill(CUSTOMER.city);
  await page.getByLabel('Kode pos').fill(CUSTOMER.postcode);
  await page.getByLabel('Nomor telepon (opsional)').fill(CUSTOMER.phone);
  await page.getByLabel('Bayar dengan CoolPay').check();
  await expect(page.getByText('QRIS dan Virtual Account')).toBeVisible();
}

/**
 * Waits until the Checkout block has pushed the typed address to the cart: no Store API request for `quietMs`.
 * The block sends the address after a short debounce; a "Lakukan Pemesanan" click that lands before that push
 * stays on "processing" without sending the order (WooCommerce behaviour, seen with fast automated typing).
 */
async function waitForStoreApiQuiet(page: Page, quietMs = 2500): Promise<void> {
  let inflight = 0;
  let last = Date.now();
  const isStoreApi = (url: string) => url.includes('/wc/store/v1/');
  const started = (r: Request) => {
    if (isStoreApi(r.url())) {
      inflight++;
      last = Date.now();
    }
  };
  const ended = (r: Request) => {
    if (isStoreApi(r.url())) {
      inflight = Math.max(0, inflight - 1);
      last = Date.now();
    }
  };
  page.on('request', started);
  page.on('requestfinished', ended);
  page.on('requestfailed', ended);
  try {
    await expect.poll(() => inflight === 0 && Date.now() - last >= quietMs, { timeout: 30_000, intervals: [250] }).toBe(true);
  } finally {
    page.off('request', started);
    page.off('requestfinished', ended);
    page.off('requestfailed', ended);
  }
}

/** Places the order in the Checkout block once the address is saved, and returns the order ID. */
export async function placeBlockOrder(page: Page): Promise<number> {
  await waitForStoreApiQuiet(page);
  await page.getByRole('button', { name: 'Lakukan Pemesanan' }).click();
  await page.waitForURL(/order-pay/);
  const match = /order-pay\/(\d+)/.exec(page.url());
  return Number(match![1]);
}

/** Fills the classic (shortcode) checkout billing form. */
export async function fillClassicCheckout(page: Page): Promise<void> {
  await page.locator('#billing_first_name').fill(CUSTOMER.firstName);
  await page.locator('#billing_last_name').fill(CUSTOMER.lastName);
  await page.locator('#billing_address_1').fill(CUSTOMER.address);
  await page.locator('#billing_city').fill(CUSTOMER.city);
  await page.locator('#billing_postcode').fill(CUSTOMER.postcode);
  await page.locator('#billing_phone').fill(CUSTOMER.phone);
  await page.locator('#billing_email').fill(CUSTOMER.email);
}

/**
 * Screenshot of the page with the popup open. The popup animates between screens (fade and slide), so let the
 * transition end first; finite CSS animations are also fast-forwarded.
 */
export async function popupShot(page: Page, name: string): Promise<void> {
  await page.waitForTimeout(1000);
  await page.screenshot({ path: shot(name), animations: 'disabled' });
}

/** The CoolPay popup iframe on the order-pay page. */
export function popupFrame(page: Page): FrameLocator {
  return page.frameLocator('iframe[title="Pembayaran CoolPay"]');
}

/** Waits for the method list of the popup. */
export async function waitForMethods(page: Page): Promise<FrameLocator> {
  const popup = popupFrame(page);
  await expect(popup.getByText('Bayar pakai apa?')).toBeVisible({ timeout: 90_000 });
  return popup;
}

/** Waits for the method list; after a failed bill the popup first offers "Coba metode lain". */
export async function waitForMethodsOrRetry(page: Page): Promise<FrameLocator> {
  const popup = popupFrame(page);
  const retry = popup.getByRole('button', { name: 'Coba metode lain' });
  await expect(popup.getByText('Bayar pakai apa?').or(retry)).toBeVisible({ timeout: 90_000 });
  if (await retry.isVisible()) {
    await retry.click();
  }
  return waitForMethods(page);
}

/** Chooses BCA Virtual Account in the popup and returns the VA number (digits only). */
export async function chooseBcaVa(popup: FrameLocator): Promise<string> {
  await popup.getByRole('button', { name: /BCA Virtual Account/ }).click();
  await expect(popup.getByText('Nomor virtual account BCA')).toBeVisible();
  const text = (await popup.getByText(/^\d{4}( \d{1,4})+$/).first().textContent())!.trim();
  const va = text.replace(/\s+/g, '');
  expect(va).toMatch(/^\d{10,20}$/);
  return va;
}

/** Chooses QRIS in the popup and returns the QR content, copied with "Salin isi QR" (test payments only). */
export async function chooseQris(page: Page, popup: FrameLocator): Promise<string> {
  await page.context().grantPermissions(['clipboard-read', 'clipboard-write'], { origin: SITE_URL });
  await popup.getByRole('button', { name: /QRIS/ }).first().click();
  const copy = popup.getByRole('button', { name: 'Salin isi QR' });
  await expect(copy).toBeVisible();
  await page.evaluate(() => navigator.clipboard.writeText(''));
  await copy.click();
  let content = '';
  await expect
    .poll(async () => {
      content = (await page.evaluate(() => navigator.clipboard.readText())).trim();
      return content.length;
    })
    .toBeGreaterThan(20);
  return content;
}

/**
 * A browser context signed in to wp-admin, from the session global-setup.ts saved. No test types the password: the
 * WordPress login page moves the focus to the username field 200 ms after it loads, which once sent a typed password
 * into the username field (and into the failure screenshot).
 */
export async function adminContext(browser: Browser): Promise<BrowserContext> {
  return browser.newContext({ storageState: WP_ADMIN_STATE, baseURL: SITE_URL, viewport: { width: 1280, height: 800 }, locale: 'id-ID', timezoneId: 'Asia/Jakarta' });
}

/**
 * After a payment: the popup shows "Lunas" and closes itself 5 seconds later, then the shop opens the thank-you page.
 * Waits until either is seen (a slow dashboard step can miss the 5 seconds) and then for the thank-you page.
 */
export async function waitForPaidPopupThenThankYou(page: Page): Promise<void> {
  await page.bringToFront();
  const success = popupFrame(page).getByText('Terima kasih, pembayaran Anda berhasil.');
  await expect
    .poll(async () => /order-received/.test(page.url()) || (await success.isVisible().catch(() => false)), { timeout: 60_000 })
    .toBe(true);
  await page.waitForURL(/order-received/, { timeout: 60_000 });
}

/** The thank-you status box: waits until it shows the given status. */
export async function expectThankYouStatus(page: Page, status: string, timeout = 90_000): Promise<void> {
  await expect(page.locator('#coolpay-wc-status')).toHaveAttribute('data-status', status, { timeout });
}
