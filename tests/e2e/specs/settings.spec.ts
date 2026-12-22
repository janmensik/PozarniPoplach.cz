import { test, expect } from '@playwright/test';
import { admin, login, expectNoPhpErrors } from '../helpers';

test.beforeEach(async ({ page }) => {
  await login(page, admin);
});

test('mismatched new passwords are refused', async ({ page }) => {
  await page.goto('/settings');
  await page.getByRole('tab', { name: 'Heslo' }).click();
  await page.locator('#f_password').fill(admin.password);
  await page.locator('#f_new_password').fill('Nove-heslo-1');
  await page.locator('#f_new_password2').fill('Nove-heslo-2');
  await page.locator('input[type=submit][value="Uložit"]').click();

  await expectNoPhpErrors(page);
  await expect(page.locator('.alert-danger')).toContainText('new_password');

  // the old password still works
  await page.goto('/logout');
  await login(page, admin);
});

test('the new-user form is empty and posts to /users/new', async ({ page }) => {
  await page.goto('/users/new');
  await expect(page.locator('#f_email')).toHaveValue('');
  await expect(page.locator('#f_name')).toHaveValue('');
  await expect(page.locator('form.form-horizontal')).toHaveAttribute('action', /\/users\/new$/);
});
