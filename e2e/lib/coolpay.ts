import { expect, type Browser, type BrowserContext, type Page } from '@playwright/test';
import { randomUUID } from 'node:crypto';
import { merchant, shot } from './env';

/** The CoolPay dev dashboard and its API (sign-in only works through the public dev domains). */
export const DASHBOARD_URL = process.env.COOLPAY_DASHBOARD_URL || 'https://local.coolpay.id';
export const DASHBOARD_API = process.env.COOLPAY_DASHBOARD_API || 'https://api-local.coolpay.id';

const headers = () => ({ origin: DASHBOARD_URL });

/** A browser context signed in to the CoolPay dashboard as the test merchant. */
export async function dashboardContext(browser: Browser): Promise<BrowserContext> {
  const m = merchant();
  const context = await browser.newContext({ viewport: { width: 1280, height: 800 }, locale: 'id-ID', timezoneId: 'Asia/Jakarta' });
  const response = await context.request.post(`${DASHBOARD_API}/api/auth/sign-in/email`, {
    data: { email: m.COOLPAY_DASHBOARD_EMAIL, password: m.COOLPAY_DASHBOARD_PASSWORD },
    headers: headers(),
  });
  if (!response.ok()) throw new Error(`Dashboard sign-in failed: HTTP ${response.status()}`);
  return context;
}

export interface SandboxTransaction {
  id: string;
  ref: string;
  channelCode: string;
  amount: number;
  status: string;
  vaNumber: string | null;
}

/** The newest sandbox transactions of the merchant. */
export async function sandboxTransactions(context: BrowserContext, limit = 20): Promise<SandboxTransaction[]> {
  const response = await context.request.get(`${DASHBOARD_API}/dashboard/sandbox/transactions?limit=${limit}`, { headers: headers() });
  expect(response.ok(), `list sandbox transactions: HTTP ${response.status()}`).toBeTruthy();
  return (await response.json()).items as SandboxTransaction[];
}

/** Changes a pending test transaction to failed or expired, the way "Ubah status" in the dashboard does. */
export async function setSandboxStatus(context: BrowserContext, ref: string, status: 'failed' | 'expired'): Promise<void> {
  const transaction = (await sandboxTransactions(context, 50)).find((t) => t.ref === ref);
  if (!transaction) throw new Error(`Sandbox transaction ${ref} not found`);
  const response = await context.request.post(`${DASHBOARD_API}/dashboard/sandbox/transactions/${transaction.id}/status`, {
    data: { status },
    headers: { ...headers(), 'Idempotency-Key': randomUUID() },
  });
  expect(response.ok(), `set ${ref} ${status}: HTTP ${response.status()} ${await response.text()}`).toBeTruthy();
}

/** Pays a VA number or QR content in Sandbox > Simulator pembayaran of the dashboard (the UI, as a merchant does). */
export async function payInSimulator(page: Page, code: string, screenshot?: string): Promise<string> {
  await page.goto(`${DASHBOARD_URL}/dashboard/integration/sandbox?tab=simulation`);
  const card = page.getByRole('region', { name: 'Simulator pembayaran' });
  await expect(card).toBeVisible();
  await card.getByPlaceholder('Nomor VA, isi QR, atau kode e-wallet').fill(code);
  await card.getByRole('button', { name: 'Cari', exact: true }).click();
  const pay = card.getByRole('button', { name: 'Bayar', exact: true });
  await expect(pay).toBeVisible();
  if (screenshot) await page.screenshot({ path: shot(screenshot), fullPage: false });
  await pay.click();
  const done = page.getByText(/^[A-Z]+-\d+ berhasil dibayar$/).first();
  await expect(done).toBeVisible();
  const text = (await done.textContent()) || '';
  const ref = /^([A-Z]+-\d+)/.exec(text.trim());
  return ref ? ref[1] : '';
}

/** Changes a pending test transaction with the "Ubah status" buttons of Sandbox, Simulasi pembayaran. */
export async function changeStatusInDashboard(page: Page, ref: string, label: 'Gagal' | 'Kedaluwarsa'): Promise<void> {
  await page.goto(`${DASHBOARD_URL}/dashboard/integration/sandbox?tab=simulation`);
  const group = page.getByRole('group', { name: `Ubah status ${ref}` });
  await expect(group).toBeVisible();
  await group.getByRole('button', { name: `Tandai ${ref} ${label.toLowerCase()}`, exact: true }).click();
  await expect(page.getByRole('group', { name: `Ubah status ${ref}` })).toHaveCount(0);
}

/** The sandbox transaction of a VA number (the newest one). */
export async function transactionByVa(context: BrowserContext, va: string): Promise<SandboxTransaction> {
  const bill = (await sandboxTransactions(context, 30)).find((t) => t.vaNumber && t.vaNumber.replace(/\s+/g, '') === va);
  if (!bill) throw new Error('No sandbox transaction for this VA number');
  return bill;
}

export interface ResendResult {
  statusCode: number | null;
  ok: boolean;
  responseBody: unknown;
  event: string;
  /** Seconds before the same transaction can be resent again (60). */
  cooldownSeconds?: number;
}

/**
 * Sends the callback of a transaction again from the dashboard (Callback history, "Kirim ulang"). CoolPay allows one
 * resend per transaction per 60 seconds (and 20 per merchant per hour): a 429 with a short Retry-After is waited out.
 */
export async function resendCallback(context: BrowserContext, transactionId: string): Promise<ResendResult> {
  for (let attempt = 0; ; attempt++) {
    const response = await context.request.post(`${DASHBOARD_API}/dashboard/callbacks/resend`, {
      data: { transactionId },
      headers: { ...headers(), 'Idempotency-Key': randomUUID() },
    });
    if (response.status() === 429 && attempt < 2) {
      const retryAfter = Number(response.headers()['retry-after'] ?? '0');
      if (retryAfter > 0 && retryAfter <= 90) {
        await new Promise((resolve) => setTimeout(resolve, (retryAfter + 1) * 1000));
        continue;
      }
    }
    expect(response.ok(), `resend callback: HTTP ${response.status()} ${response.status() === 429 ? 'Retry-After ' + response.headers()['retry-after'] : ''}`).toBeTruthy();
    return (await response.json()) as ResendResult;
  }
}
