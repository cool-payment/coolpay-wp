import { execFileSync } from 'node:child_process';
import { WP_CLI } from './env';

/** Runs wp-cli against the test site and returns stdout. */
export function wp(...args: string[]): string {
  return execFileSync(WP_CLI, args, { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim();
}

/** Runs wp eval with extra environment variables (for values that must not appear in the process arguments). */
export function wpEvalWithEnv(php: string, env: Record<string, string>): string {
  return execFileSync(WP_CLI, ['eval', php], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'], env: { ...process.env, ...env } }).trim();
}

/** Runs PHP inside WordPress (wp eval) and parses the JSON it echoes. */
export function wpJson<T = any>(php: string): T {
  const out = wp('eval', php);
  const start = out.indexOf('{') >= 0 && (out.indexOf('[') < 0 || out.indexOf('{') < out.indexOf('[')) ? out.indexOf('{') : out.indexOf('[');
  return JSON.parse(out.slice(start)) as T;
}

export interface OrderInfo {
  id: number;
  status: string;
  total: string;
  payment_method: string;
  transaction_id: string;
  meta: Record<string, any>;
  notes: string[];
}

/** The order as the store sees it: status, CoolPay meta, and notes (newest first). */
export function order(id: number): OrderInfo {
  return wpJson<OrderInfo>(`
    $o = wc_get_order(${Number(id)});
    $meta = array();
    foreach ($o->get_meta_data() as $m) { $d = $m->get_data(); if (0 === strpos($d['key'], '_coolpay_') && '_coolpay_session_token' !== $d['key']) { $meta[$d['key']] = $d['value']; } }
    $notes = array_map(function ($n) { return wp_strip_all_tags($n->content); }, wc_get_order_notes(array('order_id' => $o->get_id())));
    echo wp_json_encode(array('id' => $o->get_id(), 'status' => $o->get_status(), 'total' => $o->get_total(), 'payment_method' => $o->get_payment_method(), 'transaction_id' => $o->get_transaction_id(), 'meta' => $meta, 'notes' => $notes));
  `);
}

/** Order ID from an order-pay or order-received URL. */
export function orderIdFromUrl(url: string): number {
  const match = /order-(?:pay|received)\/(\d+)/.exec(url) || /[?&](?:order-pay|order-received|order_id)=(\d+)/.exec(url);
  if (!match) throw new Error('No order ID in ' + url);
  return Number(match[1]);
}

/** Updates one CoolPay gateway setting. */
/** Sets one gateway setting from an environment variable, so a secret never appears in the process arguments. */
export function setGatewaySecret(key: string, value: string): void {
  wpEvalWithEnv(
    `$s = get_option('woocommerce_coolpay_settings', array()); $s[${JSON.stringify(key)}] = (string) getenv('COOLPAY_E2E_VALUE'); update_option('woocommerce_coolpay_settings', $s);`,
    { COOLPAY_E2E_VALUE: value },
  );
}

export function setGatewayOption(key: string, value: string): void {
  wp('eval', `$s = get_option('woocommerce_coolpay_settings', array()); $s[${JSON.stringify(key)}] = ${JSON.stringify(value)}; update_option('woocommerce_coolpay_settings', $s);`);
}

/** Lines of the CoolPay log (WooCommerce, Status, Logs, source "coolpay") that contain a text. */
export function coolpayLog(contains: string): string[] {
  return wpJson<string[]>(`
    $lines = array();
    foreach (glob(trailingslashit(WC_LOG_DIR) . 'coolpay-*.log') as $file) {
      foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
        if (false !== strpos($line, ${JSON.stringify(contains)})) { $lines[] = $line; }
      }
    }
    echo wp_json_encode($lines);
  `);
}
