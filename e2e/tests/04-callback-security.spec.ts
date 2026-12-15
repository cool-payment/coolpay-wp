import { expect, test } from '@playwright/test';
import { createHmac } from 'node:crypto';
import { dashboardContext, resendCallback } from '../lib/coolpay';
import { merchant } from '../lib/env';
import { loadState } from '../lib/state';
import { order, wp, wpJson } from '../lib/wp';

const CALLBACK = '/?wc-api=coolpay';

function body(fields: Record<string, unknown>): string {
  return JSON.stringify({
    event: 'payment.succeeded',
    reference: 'TEST-9001',
    merchant_code: merchant().COOLPAY_MERCHANT_CODE,
    merchant_ref: 'WC-0',
    amount: 60000,
    fee: 4000,
    total_paid: 60000,
    method: 'VA_BCA',
    status: 'PAID',
    paid_at: new Date().toISOString(),
    sandbox: true,
    ...fields,
  });
}

/** sha256=<hex HMAC of the raw body>, with the callback secret of the test merchant (never printed). */
function sign(raw: string, secret = merchant().COOLPAY_CALLBACK_SECRET): string {
  return 'sha256=' + createHmac('sha256', secret).update(raw).digest('hex');
}

/** A pending CoolPay order made directly in the store (no CoolPay session needed: the callback is refused first). */
function pendingFixture(): number {
  return wpJson<{ id: number }>(`
    $o = wc_create_order();
    $o->add_product(wc_get_product(12), 1);
    $o->set_billing_first_name('Uji'); $o->set_billing_email('uji@example.com');
    $o->set_payment_method('coolpay'); $o->set_payment_method_title('Bayar dengan CoolPay');
    $o->calculate_totals();
    $o->update_meta_data('_coolpay_merchant_ref', 'WC-' . $o->get_id());
    $o->update_meta_data('_coolpay_mode', 'sandbox');
    $o->save();
    echo wp_json_encode(array('id' => $o->get_id()));
  `).id;
}

test('forged, replayed and unknown callbacks change nothing', async ({ request, browser }) => {
  const state = loadState();
  expect(state.paidOrder, 'run 01-block-checkout-va first').toBeTruthy();

  // 1. Forged: a PAID callback with a wrong signature for a pending order: 401, the order stays pending.
  const pendingId = pendingFixture();
  const pendingBefore = order(pendingId);
  const forged = body({ merchant_ref: `WC-${pendingId}`, amount: Number(pendingBefore.total), total_paid: Number(pendingBefore.total) });
  for (const signature of [sign(forged, 'cp_test_whsec_not_the_real_secret'), 'sha256=' + '0'.repeat(64), '']) {
    const res = await request.post(CALLBACK, { data: forged, headers: { 'content-type': 'application/json', 'x-coolpay-signature': signature } });
    expect(res.status()).toBe(401);
    expect(await res.json()).toEqual({ error: 'invalid_signature' });
  }
  // A body changed after signing is refused too.
  const tampered = await request.post(CALLBACK, {
    data: forged.replace('"sandbox":true', '"sandbox":false'),
    headers: { 'content-type': 'application/json', 'x-coolpay-signature': sign(forged) },
  });
  expect(tampered.status()).toBe(401);
  const pendingAfter = order(pendingId);
  expect(pendingAfter.status).toBe('pending');
  expect(pendingAfter.transaction_id).toBe('');
  expect(pendingAfter.notes).toEqual(pendingBefore.notes);

  // 2. Replayed: CoolPay sends the PAID callback of the paid order again (dashboard "Kirim ulang"): ignored.
  const paidBefore = order(state.paidOrder);
  expect(paidBefore.status).toBe('processing');
  const dashboard = await dashboardContext(browser);
  try {
    const resent = await resendCallback(dashboard, state.paidTransactionId);
    expect(resent.statusCode).toBe(200);
    expect(resent.responseBody).toEqual({ result: 'ignore', reason: 'replay' });
  } finally {
    await dashboard.close();
  }
  // The same signed body sent twice by anyone: the second is a replay as well.
  const replay = body({ merchant_ref: `WC-${state.paidOrder}`, reference: state.paidReference });
  for (let i = 0; i < 2; i++) {
    const res = await request.post(CALLBACK, { data: replay, headers: { 'content-type': 'application/json', 'x-coolpay-signature': sign(replay) } });
    expect(res.status()).toBe(200);
    expect(await res.json()).toEqual({ result: 'ignore', reason: 'replay' });
  }
  const paidAfter = order(state.paidOrder);
  expect(paidAfter.status).toBe('processing');
  expect(paidAfter.transaction_id).toBe(paidBefore.transaction_id);
  expect(paidAfter.notes).toEqual(paidBefore.notes);

  // 3. Unknown merchant_ref with a valid signature: 200 (so CoolPay stops retrying), nothing changes, logged.
  const countBefore = wp('eval', 'echo count(wc_get_orders(array("limit" => -1, "return" => "ids", "date_modified" => ">" . (time() - 600))));');
  const unknown = body({ merchant_ref: 'WC-999999', reference: 'TEST-9002' });
  const res = await request.post(CALLBACK, { data: unknown, headers: { 'content-type': 'application/json', 'x-coolpay-signature': sign(unknown) } });
  expect(res.status()).toBe(200);
  expect(await res.json()).toEqual({ result: 'ignored', reason: 'unknown_order' });
  const countAfter = wp('eval', 'echo count(wc_get_orders(array("limit" => -1, "return" => "ids", "date_modified" => ">" . (time() - 600))));');
  expect(countAfter).toBe(countBefore);
  expect(order(pendingId).status).toBe('pending');

  // A GET is not a callback.
  expect((await request.get(CALLBACK)).status()).toBe(405);

  wp('eval', `wc_get_order(${pendingId})->delete(true);`);
});
