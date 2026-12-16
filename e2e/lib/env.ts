import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

/** The plugin lab folder: secrets, the wp-cli wrapper, screenshots. */
export const LAB_DIR = process.env.COOLPAY_LAB_DIR || path.join(os.homedir(), '.local/share/coolpay-plugin-lab');
export const SITE_URL = process.env.WP_SITE_URL || 'http://localhost:8081';
export const SCREENSHOT_DIR = process.env.SCREENSHOT_DIR || path.join(LAB_DIR, 'screenshots/wp');
export const WP_CLI = process.env.WP_CLI || path.join(LAB_DIR, 'bin/wp');

/** Reads a KEY=VALUE file from the lab secrets folder. Values are never printed. */
export function readSecrets(name: string): Record<string, string> {
  const file = path.join(LAB_DIR, 'secrets', name);
  const out: Record<string, string> = {};
  for (const line of fs.readFileSync(file, 'utf8').split('\n')) {
    const match = /^([A-Z0-9_]+)=(.*)$/.exec(line.trim());
    if (match) out[match[1]] = match[2].replace(/^['"]|['"]$/g, '');
  }
  return out;
}

/** Saved sign-ins made by global-setup.ts (git-ignored, mode 600), so no test types a password. */
export const AUTH_DIR = path.join(__dirname, '..', '.auth');
export const WP_ADMIN_STATE = path.join(AUTH_DIR, 'wp-admin.json');
export const DASHBOARD_STATE = path.join(AUTH_DIR, 'coolpay-dashboard.json');

export const merchant = () => readSecrets('wp.env');
export const admin = () => readSecrets('wp-admin.env');

export function shot(name: string): string {
  fs.mkdirSync(SCREENSHOT_DIR, { recursive: true });
  return path.join(SCREENSHOT_DIR, name);
}
