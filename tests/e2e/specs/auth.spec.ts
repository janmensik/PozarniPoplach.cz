import { test, expect } from '@playwright/test';
import { admin, login, expectNoPhpErrors } from '../helpers';

test('wrong password stays on the login page', async ({ page }) => {
  await page.goto('/login');
  await page.locator('#f_email').fill(admin.email);
  await page.locator('#f_password').fill('definitely-wrong');
  await page.getByRole('button', { name: /přihlásit/i }).click();

  await expect(page).toHaveURL(/\/login/);
  await expect(page.locator('#f_password')).toBeVisible();
});

test('admin logs in, sees the dashboard and logs out', async ({ page }) => {
  await login(page, admin);
  await expect(page).toHaveTitle(/Přehled/);
  await expectNoPhpErrors(page);

  await page.goto('/logout');
  await page.goto('/');
  await expect(page).toHaveURL(/\/login/);
});

test('"remember me" logs the same user back in after the session ends', async ({ page, context }) => {
  await login(page, admin, true);

  const cookies = await context.cookies();
  const permanent = cookies.find((c) => c.name === 'permanent_login');
  expect(permanent, 'remember-me cookie').toBeTruthy();
  expect(permanent!.httpOnly).toBe(true);

  // drop everything but the remember-me cookie, as if the browser was restarted
  await context.clearCookies();
  await context.addCookies([permanent!]);

  await page.goto('/settings');
  await expect(page.locator('#f_email')).toHaveValue(admin.email);

  // logout revokes the token: it must not log in again
  await page.goto('/logout');
  await context.clearCookies();
  await context.addCookies([permanent!]);
  await page.goto('/');
  await expect(page).toHaveURL(/\/login/);
});
