import { expect, test } from '@playwright/test';
import { wp, wpJson } from '../lib/wp';

let made: number[] = [];
test.afterEach(() => {
  for (const id of made) {
    wp('eval', `$o = wc_get_order(${id}); if ($o) { $o->delete(true); }`);
  }
  made = [];
});

/**
 * The payment page reads the order status every 5 seconds, and after about 15 minutes only once a minute, so a tab
 * left open does not keep reading it. The page clock is faked (Playwright page.clock); the status answers and the
 * CoolPay popup loader are stubbed, so only the timing of pay.js is measured.
 */
test('the payment page checks the status every 5 seconds, and once a minute after 15 minutes', async ({ page }) => {
  test.setTimeout(240_000);
  // A real order with a real sandbox session (one create call), so the payment page renders as for a customer.
  const o = wpJson<{ id: number; receiptUrl: string }>(`
    $o = wc_create_order();
    $o->add_product(wc_get_product(12), 1);
    $o->set_billing_first_name('Uji'); $o->set_billing_email('uji@example.com');
    $o->set_payment_method('coolpay'); $o->set_payment_method_title('Bayar dengan CoolPay');
    $o->calculate_totals();
    $o->save();
    CoolPay_WC_Checkout_Session::ensure($o, CoolPay_WC_Plugin::instance()->logger());
    echo wp_json_encode(array('id' => $o->get_id(), 'receiptUrl' => wc_get_order($o->get_id())->get_checkout_payment_url(true)));
  `);
  made.push(o.id);

  let hits = 0;
  await page.route(/coolpay(\/|%2F)v1(\/|%2F)order-status/, (route) => {
    hits++;
    return route.fulfill({ json: { status: 'pending' } });
  });
  await page.route(/\/v1\/coolpay\.js(\?|$)/, (route) =>
    route.fulfill({ contentType: 'application/javascript', body: 'window.CoolPay = { pay: function () {} };' }),
  );

  await page.clock.install();
  await page.goto(o.receiptUrl);
  await expect(page.locator('#coolpay-wc-pay')).toBeVisible();
  await page.clock.pauseAt((await page.evaluate(() => Date.now())) + 100);
  const startHits = hits;

  // Advances the paused clock in small steps and returns the clock times (ms from the pause) of the status reads.
  const step = 500;
  let elapsed = 0;
  const advance = async (ms: number): Promise<number[]> => {
    const at: number[] = [];
    for (let done = 0; done < ms; done += step) {
      const before = hits;
      await page.clock.runFor(step);
      elapsed += step;
      // Let the stubbed answer reach the page, which then plans the next read.
      await page.waitForTimeout(60);
      if (hits > before) at.push(elapsed);
    }
    return at;
  };
  const gaps = (at: number[]) => at.slice(1).map((t, i) => t - at[i]);

  // First minutes: every 5 seconds.
  const fast = await advance(40_000);
  console.log(`status reads in the first 40 s: ${fast.length}, gaps ${gaps(fast).join(', ')} ms`);
  expect(fast.length).toBeGreaterThanOrEqual(7);
  expect(fast.length).toBeLessThanOrEqual(9);
  for (const gap of gaps(fast)) {
    expect(gap).toBeGreaterThanOrEqual(4_500);
    expect(gap).toBeLessThanOrEqual(5_500);
  }

  // Jump past the 15 minutes: the planned read runs once, then reads slow down to once a minute.
  const beforeJump = hits;
  await page.clock.fastForward(15 * 60_000);
  elapsed += 15 * 60_000;
  await expect.poll(() => hits, { timeout: 10_000 }).toBe(beforeJump + 1);
  const jumpAt = elapsed;
  const slow = await advance(185_000);
  console.log(`status reads in the 185 s after 15 minutes: ${slow.length}, at ${slow.map((t) => t - jumpAt).join(', ')} ms after the jump`);
  expect(slow.length).toBe(3);
  for (const gap of gaps([jumpAt, ...slow])) {
    expect(gap).toBeGreaterThanOrEqual(59_500);
    expect(gap).toBeLessThanOrEqual(60_500);
  }
  expect(hits - startHits).toBe(fast.length + 1 + slow.length);
});
