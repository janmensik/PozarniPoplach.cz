import { test, expect } from '@playwright/test';
import { admin, unitUser, login, expectNoPhpErrors } from '../helpers';

const adminPages = [
  '/', '/users', '/users/new', '/settings', '/units', '/units/new', '/vehicles', '/vehicles/new',
  '/vehicle-types', '/event-types', '/dispatches', '/devices', '/devices/new', '/ads', '/advertisers',
  '/import-log', '/version-history',
];

test.describe('unit account (status "unit")', () => {
  test.beforeEach(async ({ page }) => {
    await login(page, unitUser);
  });

  for (const path of adminPages) {
    test(`is refused on ${path}`, async ({ page }) => {
      const response = await page.goto(path);
      expect(response?.status()).toBe(403);
      await expectNoPhpErrors(page);
    });
  }

  test('cannot save another user through a form post', async ({ page }) => {
    await page.goto('/users/1');
    const response = await page.request.post('/users/1', { form: { name: 'Hacked', email: 'hacked@example.test' } });
    // no token: rejected before the page; with a token the page itself returns 403
    expect([303, 403, 200]).toContain(response.status());
    await page.goto('/logout');
    await login(page, admin);
    await page.goto('/settings');
    await expect(page.locator('#f_name')).not.toHaveValue('Hacked');
  });
});

test('admin can open every admin page without PHP errors', async ({ page }) => {
  await login(page, admin);
  for (const path of adminPages) {
    const response = await page.goto(path);
    expect(response?.status(), path).toBe(200);
    await expectNoPhpErrors(page);
  }
});
