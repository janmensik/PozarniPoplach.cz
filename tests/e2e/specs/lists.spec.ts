import { test, expect } from '@playwright/test';
import { admin, login, expectNoPhpErrors } from '../helpers';

test.beforeEach(async ({ page }) => {
  await login(page, admin);
});

test('sorting a list by a column changes the order parameter', async ({ page }) => {
  await page.goto('/event-types');
  const sortLinks = page.locator('a[href*="order="]');
  await expect(sortLinks.first()).toBeVisible();

  await sortLinks.first().click();
  await expect(page).toHaveURL(/order=/);
  await expectNoPhpErrors(page);
});

test('a page number beyond the end still renders the list', async ({ page }) => {
  const response = await page.goto('/event-types?p=999');
  expect(response?.status()).toBe(200);
  await expectNoPhpErrors(page);
});

test('an unknown record returns 404', async ({ page }) => {
  for (const path of ['/vehicles/99999', '/units/99999', '/users/99999']) {
    const response = await page.goto(path);
    expect(response?.status(), path).toBe(404);
  }
});
