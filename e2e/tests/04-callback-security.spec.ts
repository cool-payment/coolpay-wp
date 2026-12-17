import { expect, test } from '@playwright/test';
import { createHmac, randomBytes } from 'node:crypto';
import { dashboardContext, resendCallback } from '../lib/coolpay';
import { merchant } from '../lib/env';
import { loadState } from '../lib/state';
import { coolpayLog, order, setGatewayOption, setGatewaySecret, wp, wpEvalWithEnv, wpJson } from '../lib/wp';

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

/**
 * A pending CoolPay order made directly in the store, with one stored session record of the given mode (the session
 * itself is not created at CoolPay: only signed callbacks are sent for this order). CoolPay only changes an order
 * that has a session of the callback's mode and amount.
 */
function pendingFixture(mode: 'sandbox' | 'live' = 'sandbox', expiresIn = 3600): number {
  return wpJson<{ id: number }>(`
    $o = wc_create_order();
    $o->add_product(wc_get_product(12), 1);
    $o->set_billing_first_name('Uji'); $o->set_billing_email('uji@example.com');
    $o->set_payment_method('coolpay'); $o->set_payment_method_title('Bayar dengan CoolPay');
    $o->calculate_totals();
    $o->save();
    $o->update_meta_data('_coolpay_merchant_ref', 'WC-' . $o->get_id());
    $o->update_meta_data('_coolpay_mode', '${mode}');
    $o->update_meta_data('_coolpay_sessions', array(array('id' => 'cs_e2e_fixture_' . $o->get_id(), 'mode' => '${mode}', 'amount' => (int) $o->get_total(), 'expires_at' => time() + ${Math.trunc(expiresIn)}, 'attempt' => 1, 'status' => 'open')));
    $o->save();
    echo wp_json_encode(array('id' => $o->get_id()));
  `).id;
}

const json = { 'content-type': 'application/json' };

/**
 * The fixture orders, deleted after the test even when it fails. The merchant codes the plugin learns from the
 * verified callbacks of these tests (a dummy live secret, another merchant code) are put back as they were.
 */
let fixtureIds: number[] = [];
let codesBefore = '';
test.beforeEach(() => {
  codesBefore = wp('eval', `echo wp_json_encode(get_option('coolpay_wc_merchant_codes', array()));`);
});
test.afterEach(() => {
  for (const id of fixtureIds) {
    wp('eval', `$o = wc_get_order(${id}); if ($o) { $o->delete(true); }`);
  }
  fixtureIds = [];
  wpEvalWithEnv(`update_option('coolpay_wc_merchant_codes', json_decode(getenv('COOLPAY_E2E_VALUE'), true), false);`, { COOLPAY_E2E_VALUE: codesBefore });
});

test('forged, replayed and unknown callbacks change nothing', async ({ request, browser }) => {
  const state = loadState();
  expect(state.paidOrder, 'run 01-block-checkout-va first').toBeTruthy();

  // 1. Forged: a PAID callback with a wrong signature for a pending order: 401, the order stays pending.
  const pendingId = pendingFixture();
  fixtureIds.push(pendingId);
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
  let resendAgainAt = 0;
  try {
    const resent = await resendCallback(dashboard, state.paidTransactionId);
    resendAgainAt = Date.now() + ((resent.cooldownSeconds ?? 60) + 2) * 1000;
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

  // 4. Test and live callbacks share this URL: a verified callback of the other mode is answered 200 "ignored" (so it
  // does not hold the CoolPay delivery queue) and never touches an order. A live callback secret is saved for this
  // part only (a random dummy: live keys are not open yet).
  const liveSecret = 'cp_live_whsec_' + randomBytes(24).toString('hex');
  setGatewaySecret('live_callback_secret', liveSecret);
  try {
    const amount = Number(pendingBefore.total);
    const send = async (raw: string, signature: string) => {
      const r = await request.post(CALLBACK, { data: raw, headers: { ...json, 'x-coolpay-signature': signature } });
      return { status: r.status(), body: await r.json() };
    };
    const paidFor = (fields: Record<string, unknown>) =>
      body({ merchant_ref: `WC-${pendingId}`, amount, total_paid: amount, reference: 'TEST-9003', ...fields });

    // Store in Mode uji. A live callback verified by the live secret: ignored (with a staff note, checked below).
    const live = paidFor({ sandbox: false, reference: 'LIVE-9003' });
    expect(await send(live, sign(live, liveSecret))).toEqual({ status: 200, body: { result: 'ignored', reason: 'inactive_mode' } });
    // The sandbox flag disagrees with the secret that verified it: ignored.
    const liveClaimsTest = paidFor({ sandbox: true, reference: 'LIVE-9004' });
    expect(await send(liveClaimsTest, sign(liveClaimsTest, liveSecret))).toEqual({ status: 200, body: { result: 'ignored', reason: 'mode_mismatch' } });
    const testClaimsLive = paidFor({ sandbox: false });
    expect(await send(testClaimsLive, sign(testClaimsLive))).toEqual({ status: 200, body: { result: 'ignored', reason: 'mode_mismatch' } });
    // Verified, but not a callback object: ignored too (sending it again cannot fix it).
    expect(await send('{"event":"payment.succeeded"}', sign('{"event":"payment.succeeded"}'))).toEqual({ status: 200, body: { result: 'ignored', reason: 'malformed_body' } });

    // Store switched to Live: a correctly signed test PAID callback for the pending order must not pay it.
    setGatewayOption('mode', 'live');
    const testPaid = paidFor({ sandbox: true });
    expect(await send(testPaid, sign(testPaid))).toEqual({ status: 200, body: { result: 'ignored', reason: 'inactive_mode' } });
    // The same holds for a real callback signed by CoolPay: the dashboard resend of the paid test order (one resend
    // per transaction per minute).
    await new Promise((resolve) => setTimeout(resolve, Math.max(0, resendAgainAt - Date.now())));
    const dashboardLive = await dashboardContext(browser);
    try {
      const resent = await resendCallback(dashboardLive, state.paidTransactionId);
      expect(resent.statusCode).toBe(200);
      expect(resent.responseBody).toEqual({ result: 'ignored', reason: 'inactive_mode' });
    } finally {
      await dashboardLive.close();
    }
  } finally {
    setGatewayOption('mode', 'sandbox');
    setGatewaySecret('live_callback_secret', '');
  }
  const pendingEnd = order(pendingId);
  expect(pendingEnd.status).toBe('pending');
  expect(pendingEnd.transaction_id).toBe('');
  // Only the live payment left a note (it may be real money); the other ignored callbacks left nothing.
  const added = pendingEnd.notes.filter((n) => !pendingBefore.notes.includes(n));
  expect(added).toHaveLength(1);
  expect(added[0]).toContain('LIVE-9003');
  const paidEnd = order(state.paidOrder);
  expect(paidEnd.status).toBe('processing');
  expect(paidEnd.notes).toEqual(paidBefore.notes);

  // Back in Mode uji the same test callback is accepted again (proves the mode, not the signature, decided above).
  // At the same time: the gateway is hidden at checkout ("Aktifkan CoolPay" off), which must not stop callbacks or the
  // status endpoint; the callback carries another merchant code than the learned one, which must not drop the
  // payment; and the whole callback (order completed, e-mails queued) must answer well within CoolPay's 10 s limit.
  setGatewayOption('enabled', 'no');
  try {
    expect(wp('eval', `echo WC()->payment_gateways()->payment_gateways()['coolpay']->is_available() ? 'shown' : 'hidden';`)).toBe('hidden');
    const accepted = body({
      merchant_ref: `WC-${pendingId}`,
      amount: Number(pendingBefore.total),
      total_paid: Number(pendingBefore.total),
      reference: 'TEST-9005',
      merchant_code: 'MRC-0000001',
    });
    // All statuses, no page limit (the wp-cli list stops at 5 rows by default).
    const queuedEmails = () =>
      Number(wp('eval', `echo count(as_get_scheduled_actions(array('hook' => 'woocommerce_send_queued_transactional_email', 'per_page' => -1, 'status' => ''), 'ids'));`));
    const queuedBefore = queuedEmails();
    // The CoolPay log keeps earlier runs, so count the warning before and after this callback.
    const codeWarning = `Callback TEST-9005 carries merchant code MRC-0000001`;
    const warningsBefore = coolpayLog(codeWarning).length;
    const started = Date.now();
    const back = await request.post(CALLBACK, { data: accepted, headers: { ...json, 'x-coolpay-signature': sign(accepted) } });
    const elapsed = Date.now() - started;
    console.log(`signed PAID callback answered in ${elapsed} ms`);
    expect(back.status()).toBe(200);
    expect(await back.json()).toEqual({ result: 'complete', reason: 'paid' });
    expect(elapsed).toBeLessThan(3000);
    expect(order(pendingId).status).toBe('processing');
    // The order e-mails were queued (Action Scheduler) instead of sent inside the callback. WooCommerce writes the
    // queue at shutdown, after the answer has gone out, so wait for it briefly.
    await expect.poll(queuedEmails, { timeout: 15_000 }).toBeGreaterThan(queuedBefore);
    expect(coolpayLog(codeWarning).length).toBe(warningsBefore + 1);

    const key = wp('eval', `echo wc_get_order(${pendingId})->get_order_key();`);
    const status = await request.get(`/?rest_route=/coolpay/v1/order-status&order_id=${pendingId}&key=${encodeURIComponent(key)}`);
    expect(status.status()).toBe(200);
    expect(await status.json()).toMatchObject({ status: 'paid' });
  } finally {
    setGatewayOption('enabled', 'yes');
  }
});

test('a verified live payment that is not applied leaves one staff note, and that order is never cancelled', async ({ request }) => {
  const liveSecret = 'cp_live_whsec_' + randomBytes(24).toString('hex');
  // An order with a live session while the store is in Mode uji, and an order whose only (test) session ended five
  // minutes ago (past its end time plus the 2-minute grace).
  const liveOrder = pendingFixture('live');
  const testOrder = pendingFixture('sandbox', -300);
  fixtureIds.push(liveOrder, testOrder);
  const send = async (raw: string, signature: string) => {
    const r = await request.post(CALLBACK, { data: raw, headers: { ...json, 'x-coolpay-signature': signature } });
    return { status: r.status(), body: await r.json() };
  };
  setGatewaySecret('live_callback_secret', liveSecret);
  try {
    // 1. Store in Mode uji: not applied, one note even when CoolPay sends it again.
    const amount = Number(order(liveOrder).total);
    const live = body({ merchant_ref: `WC-${liveOrder}`, amount, total_paid: amount, reference: 'LIVE-9101', sandbox: false });
    for (let i = 0; i < 2; i++) {
      expect(await send(live, sign(live, liveSecret))).toEqual({ status: 200, body: { result: 'ignored', reason: 'inactive_mode' } });
    }

    // 2. Store in Live, but the order has no live session from this store: not applied, one note.
    setGatewayOption('mode', 'live');
    const amount2 = Number(order(testOrder).total);
    const noLiveSession = body({ merchant_ref: `WC-${testOrder}`, amount: amount2, total_paid: amount2, reference: 'LIVE-9102', sandbox: false });
    for (let i = 0; i < 2; i++) {
      const answer = await send(noLiveSession, sign(noLiveSession, liveSecret));
      expect(answer.status).toBe(200);
      expect(answer.body).toMatchObject({ reason: 'mode_mismatch' });
    }

    // 3. Back in Mode uji, the test session of that order has ended and its bill expires: this would cancel the
    // order, but a live payment for it waits for the staff, so it stays pending.
    setGatewayOption('mode', 'sandbox');
    const expired = body({ event: 'payment.expired', status: 'EXPIRED', paid_at: null, merchant_ref: `WC-${testOrder}`, amount: amount2, total_paid: amount2, reference: 'TEST-9103' });
    expect(await send(expired, sign(expired))).toEqual({ status: 200, body: { result: 'note', reason: 'staff_review' } });
  } finally {
    setGatewayOption('mode', 'sandbox');
    setGatewaySecret('live_callback_secret', '');
  }

  const first = order(liveOrder);
  expect(first.status).toBe('pending');
  expect(first.transaction_id).toBe('');
  const firstNotes = first.notes.filter((n) => n.includes('LIVE-9101'));
  expect(firstNotes).toHaveLength(1);
  expect(firstNotes[0]).toContain('tetapi pembayaran itu tidak diproses: toko sedang dalam mode uji');
  expect(firstNotes[0]).toContain('pesanan tidak akan dibatalkan otomatis');

  const second = order(testOrder);
  expect(second.status).toBe('pending');
  expect(second.transaction_id).toBe('');
  const secondNotes = second.notes.filter((n) => n.includes('LIVE-9102'));
  expect(secondNotes).toHaveLength(1);
  expect(secondNotes[0]).toContain('pesanan ini tidak punya sesi pembayaran CoolPay live dari toko ini');
  expect(second.notes.join('\n')).toContain('menunggu pemeriksaan Anda');
});

test('payment link and open payment callbacks, and references that are not exact, never touch an order', async ({ request }) => {
  const id = pendingFixture();
  fixtureIds.push(id);
  const before = order(id);
  const amount = Number(before.total);
  const ignoredNote = 'it is for a payment link or an open payment code, not for a checkout session of this store';
  const logBefore = coolpayLog(ignoredNote).length;
  const cases: Array<[Record<string, unknown>, string]> = [
    // Same account, same merchant_ref, but paid through a payment link or an open payment code.
    [{ payment_link_id: 'pl_e2e_9201', payment_link_code: 'E2E9201' }, 'not_checkout'],
    [{ payment_type: 'open', parent_reference: 'OPEN-E2E-9201' }, 'not_checkout'],
    // merchant_ref must be the prefix (same case) followed by digits only.
    [{ merchant_ref: `wc-${id}` }, 'unknown_order'],
    [{ merchant_ref: `WC-${id}\n` }, 'unknown_order'],
    [{ merchant_ref: ` WC-${id}` }, 'unknown_order'],
    [{ merchant_ref: `WC-${id} ` }, 'unknown_order'],
    [{ merchant_ref: `WC-0${id}` }, 'unknown_order'],
  ];
  for (const [fields, reason] of cases) {
    const raw = body({ merchant_ref: `WC-${id}`, amount, total_paid: amount, reference: 'TEST-9201', ...fields });
    const res = await request.post(CALLBACK, { data: raw, headers: { ...json, 'x-coolpay-signature': sign(raw) } });
    expect(res.status()).toBe(200);
    expect(await res.json()).toEqual({ result: 'ignored', reason });
  }
  expect(coolpayLog(ignoredNote).length).toBe(logBefore + 2);
  const after = order(id);
  expect(after.status).toBe('pending');
  expect(after.transaction_id).toBe('');
  expect(after.notes).toEqual(before.notes);

  // The exact reference still pays it (the same reference was never recorded above).
  const exact = body({ merchant_ref: `WC-${id}`, amount, total_paid: amount, reference: 'TEST-9201' });
  const res = await request.post(CALLBACK, { data: exact, headers: { ...json, 'x-coolpay-signature': sign(exact) } });
  expect(await res.json()).toEqual({ result: 'complete', reason: 'paid' });
  expect(order(id).status).toBe('processing');
});
