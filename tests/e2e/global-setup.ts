import { execFileSync } from 'node:child_process';
import path from 'node:path';

/** Creates/resets the test account and removes leftovers from earlier runs. */
export default function globalSetup() {
  const out = execFileSync('php', [path.join(__dirname, 'setup-db.php')], {
    env: { ...process.env },
    encoding: 'utf8',
  });
  process.stdout.write(out);
}
