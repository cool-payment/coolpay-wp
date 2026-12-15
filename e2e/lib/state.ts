import fs from 'node:fs';
import path from 'node:path';

/** Values handed from one spec to a later one (order IDs, references). Not secret. */
const FILE = path.join(__dirname, '..', '.state', 'state.json');

export function loadState(): Record<string, any> {
  try {
    return JSON.parse(fs.readFileSync(FILE, 'utf8'));
  } catch {
    return {};
  }
}

export function saveState(values: Record<string, any>): void {
  fs.mkdirSync(path.dirname(FILE), { recursive: true });
  fs.writeFileSync(FILE, JSON.stringify({ ...loadState(), ...values }, null, 2));
}
