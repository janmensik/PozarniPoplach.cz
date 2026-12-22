import { defineConfig, devices } from '@playwright/test';
import fs from 'node:fs';

// credentials and URL live in tests/e2e/.env (see .env.example)
if (fs.existsSync(`${__dirname}/.env`)) {
  process.loadEnvFile(`${__dirname}/.env`);
}

export default defineConfig({
  testDir: './specs',
  globalSetup: './global-setup.ts',
  // tests share one database: keep them in order and on one worker
  fullyParallel: false,
  workers: 1,
  forbidOnly: !!process.env.CI,
  retries: 0,
  reporter: [['list'], ['html', { open: 'never' }]],
  use: {
    baseURL: process.env.E2E_BASE_URL ?? 'http://adminpp.localhost',
    locale: 'cs-CZ',
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
  },
  projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
});
