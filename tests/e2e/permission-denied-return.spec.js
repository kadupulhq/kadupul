// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later
const { test, expect } = require('@playwright/test');

// The markup templates/platform/permission_denied.html.twig renders without a
// Referer (PermissionDeniedPresentationTest pins it), loading the module that
// npm run build compiles from frontend/permission-denied.ts.
const deniedPage = `<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><title>Permission Denied</title>
<script src="/include/js/app/permission-denied.js" type="module"></script></head>
<body><p class="center">[<a class="returnTo" href="#">Return</a> | <a href="/logout.php">Login Again</a>]</p></body></html>`;

test('the compiled Return link steps back to the page that was denied', async ({ page }) => {
  await page.route('**/monitoring/permission-denied', route => route.fulfill({ contentType: 'text/html', body: deniedPage }));
  const module = page.waitForResponse(response => response.url().endsWith('/include/js/app/permission-denied.js'));
  await page.goto('/tests/e2e/theme-smoke.html');
  await page.goto('/monitoring/permission-denied');
  expect((await module).status()).toBe(200);
  await page.getByRole('link', { name: 'Return' }).click();
  await expect(page).toHaveURL(/\/tests\/e2e\/theme-smoke\.html$/);
});
