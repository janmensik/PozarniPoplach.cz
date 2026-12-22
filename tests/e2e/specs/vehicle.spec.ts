import { test, expect } from '@playwright/test';
import { admin, login, expectNoPhpErrors } from '../helpers';

const callsign = `E2E-${Date.now().toString().slice(-6)}`;

test.beforeEach(async ({ page }) => {
  await login(page, admin);
});

test('create, edit and delete a vehicle', async ({ page }) => {
  // create
  await page.goto('/vehicles/new');
  await page.locator('#f_name').fill('E2E testovací vozidlo');
  await page.locator('#f_callsign').fill(callsign);
  await page.locator('#f_unit_id').selectOption({ index: 1 });
  await page.locator('#f_vehicle_type_id').selectOption({ index: 1 });
  await page.getByRole('button', { name: 'Uložit' }).or(page.locator('input[type=submit][value="Uložit"]')).first().click();

  await expect(page).toHaveURL(/\/vehicles$/);
  await expectNoPhpErrors(page);
  const link = page.getByRole('link', { name: callsign });
  await expect(link).toBeVisible();

  // edit
  await link.click();
  await expect(page.locator('#f_callsign')).toHaveValue(callsign);
  await page.locator('#f_name').fill('E2E přejmenované vozidlo');
  await page.locator('input[type=submit][value="Uložit"]').click();
  await expect(page).toHaveURL(/\/vehicles$/);
  await expect(page.getByRole('cell', { name: 'E2E přejmenované vozidlo' })).toBeVisible();

  // delete (confirmation dialog)
  await page.getByRole('link', { name: callsign }).click();
  await page.getByRole('button', { name: 'Smazat vozidlo' }).click();
  await page.getByRole('dialog').getByRole('button', { name: 'Smazat', exact: true }).click();
  await expect(page).toHaveURL(/\/vehicles$/);
  await expect(page.getByRole('link', { name: callsign })).toHaveCount(0);
});

test('a form posted without the CSRF token is rejected and saves nothing', async ({ page }) => {
  await page.goto('/vehicles/new');
  const response = await page.request.post('/vehicles/new', {
    form: { name: 'E2E bez tokenu', callsign: `${callsign}-X`, unit_id: '1', vehicle_type_id: '1' },
    maxRedirects: 0,
  });
  expect(response.status()).toBe(303);

  await page.goto('/vehicles/new');
  await expect(page.getByText('bezpečnostní token')).toBeVisible();
  await page.goto('/vehicles');
  await expect(page.getByRole('link', { name: `${callsign}-X` })).toHaveCount(0);
});
