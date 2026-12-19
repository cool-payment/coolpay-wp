import { request } from '@playwright/test';
import fs from 'node:fs';
import { DASHBOARD_API, DASHBOARD_URL } from './lib/coolpay';
import { admin, AUTH_DIR, DASHBOARD_STATE, merchant, SITE_URL, WP_ADMIN_STATE } from './lib/env';

/**
 * Signs in once before the tests, outside any test trace, and saves the two sessions (git-ignored, mode 600):
 * wp-admin with the lab admin, and the CoolPay dashboard with the sandbox merchant. Passwords are read from the lab
 * secrets files and never printed.
 */
async function save(file: string, state: object): Promise<void> {
  fs.writeFileSync(file, JSON.stringify(state), { mode: 0o600 });
  fs.chmodSync(file, 0o600);
}

export default async function globalSetup(): Promise<void> {
  fs.mkdirSync(AUTH_DIR, { recursive: true, mode: 0o700 });
  fs.chmodSync(AUTH_DIR, 0o700);

  const a = admin();
  const wp = await request.newContext({ baseURL: SITE_URL });
  try {
    await wp.get('/wp-login.php'); // sets the test cookie the login form requires
    const response = await wp.post('/wp-login.php', {
      form: { log: a.WP_ADMIN_USER, pwd: a.WP_ADMIN_PASSWORD, 'wp-submit': 'Log In', testcookie: '1', redirect_to: `${SITE_URL}/wp-admin/` },
      maxRedirects: 0,
    });
    const state = await wp.storageState();
    if (!state.cookies.some((cookie) => cookie.name.startsWith('wordpress_logged_in_'))) {
      throw new Error(`WordPress admin sign-in failed: HTTP ${response.status()}`);
    }
    await save(WP_ADMIN_STATE, state);

    // The store owner opens the CoolPay settings once, as after installing: that fills the method list cache
    // (one hour), from which payment notes take the method's name ("BCA Virtual Account"). A callback never calls
    // CoolPay, so without it a note shows the method code.
    const settings = await wp.get('/wp-admin/admin.php?page=wc-settings&tab=checkout&section=coolpay');
    if (!settings.ok() || !(await settings.text()).includes('woocommerce_coolpay_mode')) {
      throw new Error(`CoolPay settings page did not open: HTTP ${settings.status()}`);
    }
  } finally {
    await wp.dispose();
  }

  const m = merchant();
  const dashboard = await request.newContext();
  try {
    const response = await dashboard.post(`${DASHBOARD_API}/api/auth/sign-in/email`, {
      data: { email: m.COOLPAY_DASHBOARD_EMAIL, password: m.COOLPAY_DASHBOARD_PASSWORD },
      headers: { origin: DASHBOARD_URL },
    });
    if (!response.ok()) throw new Error(`CoolPay dashboard sign-in failed: HTTP ${response.status()}`);
    await save(DASHBOARD_STATE, await dashboard.storageState());
  } finally {
    await dashboard.dispose();
  }
}
