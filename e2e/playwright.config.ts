import { defineConfig, devices } from '@playwright/test';
import { SITE_URL } from './lib/env';

/**
 * End-to-end tests against a running WordPress + WooCommerce site with this plugin active, and the CoolPay
 * sandbox (local dev stack). Tests run one at a time: they share one store and one sandbox merchant, and the
 * sandbox allows 20 actions per minute per business.
 */
export default defineConfig({
  testDir: './tests',
  globalSetup: './global-setup.ts',
  fullyParallel: false,
  workers: 1,
  retries: 0,
  timeout: 240_000,
  expect: { timeout: 30_000 },
  reporter: [['list']],
  use: {
    ...devices['Desktop Chrome'],
    baseURL: SITE_URL,
    viewport: { width: 1280, height: 800 },
    locale: 'id-ID',
    timezoneId: 'Asia/Jakarta',
    headless: true,
    actionTimeout: 30_000,
    navigationTimeout: 60_000,
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
  },
});
