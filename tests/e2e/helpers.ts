import { expect, type Page } from '@playwright/test';

export const admin = {
  email: process.env.E2E_ADMIN_EMAIL ?? '',
  password: process.env.E2E_ADMIN_PASSWORD ?? '',
};
export const unitUser = {
  email: process.env.E2E_UNIT_EMAIL ?? 'e2e-unit@example.test',
  password: process.env.E2E_UNIT_PASSWORD ?? '',
};

export async function login(page: Page, who: { email: string; password: string }, remember = false) {
  await page.goto('/login');
  await page.locator('#f_email').fill(who.email);
  await page.locator('#f_password').fill(who.password);
  if (remember) {
    await page.locator('#permanent').check({ force: true });
  }
  await page.getByRole('button', { name: /přihlásit/i }).click();
  await expect(page).not.toHaveURL(/\/login/);
}

/** Fails on PHP warnings, notices, deprecations or fatal errors printed into the page. */
export async function expectNoPhpErrors(page: Page) {
  const html = await page.content();
  expect(html).not.toMatch(/(Warning|Notice|Deprecated|Fatal error|Parse error|Uncaught)\s*(<\/b>)?:/);
}
