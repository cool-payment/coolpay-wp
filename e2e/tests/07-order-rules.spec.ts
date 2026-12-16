import { expect, test } from '@playwright/test';
import { coolpayLog, wp, wpJson } from '../lib/wp';

/** A CoolPay order made directly in the store (product #12, Rp 50.000), in the given currency. */
function makeOrder(currency: string): { id: number; payUrl: string } {
  return wpJson<{ id: number; payUrl: string }>(`
    $o = wc_create_order();
    $o->add_product(wc_get_product(12), 1);
    $o->set_billing_first_name('Uji'); $o->set_billing_email('uji@example.com');
    $o->set_payment_method('coolpay'); $o->set_payment_method_title('Bayar dengan CoolPay');
    $o->set_currency('${currency}');
    $o->calculate_totals();
    $o->save();
    echo wp_json_encode(array('id' => $o->get_id(), 'payUrl' => $o->get_checkout_payment_url()));
  `);
}

let made: number[] = [];
test.afterEach(() => {
  for (const id of made) {
    wp('eval', `$o = wc_get_order(${id}); if ($o) { $o->delete(true); }`);
  }
  made = [];
});

test('an order in another currency never gets a CoolPay session', async ({ page }) => {
  const o = makeOrder('USD');
  made.push(o.id);

  // The pay page of the order does not offer CoolPay, although the store currency is rupiah.
  await page.goto(o.payUrl);
  await expect(page.locator('#order_review')).toBeVisible();
  await expect(page.locator('#payment_method_coolpay')).toHaveCount(0);

  // Asked directly, the plugin refuses before calling CoolPay.
  const result = wp('eval', `
    try { CoolPay_WC_Checkout_Session::ensure(wc_get_order(${o.id}), CoolPay_WC_Plugin::instance()->logger()); echo 'created'; }
    catch (CoolPay_WC_Payment_Exception $e) { echo $e->getMessage(); }
  `);
  expect(result).toContain('rupiah (IDR)');
  expect(wp('eval', `echo (string) wc_get_order(${o.id})->get_meta('_coolpay_session_id');`)).toBe('');
  expect(coolpayLog(`Order ${o.id} is in USD`).length).toBe(1);
});

test('a reused Idempotency-Key moves on to the next attempt instead of blocking the order', async () => {
  const o = makeOrder('IDR');
  made.push(o.id);
  const ensure = `CoolPay_WC_Checkout_Session::ensure(wc_get_order(${o.id}), CoolPay_WC_Plugin::instance()->logger());`;
  wp('eval', ensure);
  expect(coolpayLog(`Order ${o.id}: checkout session`)[0]).toContain(`(attempt 1, Idempotency-Key WC-${o.id}-50000-1)`);

  // The order changes (same amount) and the saved session is lost before it was stored: the next request sends
  // attempt 1 again with another body. CoolPay refuses that key for 24 hours; the plugin moves to attempt 2.
  wp('eval', `
    $o = wc_get_order(${o.id});
    $o->set_billing_first_name('Uji Lagi');
    foreach (array('_coolpay_session_id', '_coolpay_session_token', '_coolpay_session_attempt', '_coolpay_sessions') as $k) { $o->delete_meta_data($k); }
    $o->save();
  `);
  wp('eval', ensure);
  expect(coolpayLog(`Order ${o.id}: Idempotency-Key WC-${o.id}-50000-1 was already used with another request; trying attempt 2.`).length).toBe(1);
  const created = coolpayLog(`Order ${o.id}: checkout session`);
  expect(created).toHaveLength(2);
  expect(created[1]).toContain(`(attempt 2, Idempotency-Key WC-${o.id}-50000-2)`);
  expect(wp('eval', `echo (int) wc_get_order(${o.id})->get_meta('_coolpay_session_attempt');`)).toBe('2');
});
