import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { join, resolve } from 'node:path';
import { pathToFileURL } from 'node:url';

if (process.env.APPOINTBRIDGE_ALLOW_FIXTURES !== '1' || !process.env.AB_REVIEW_EDGE) {
  throw new Error('Use the isolated WordPress UI verification fixture.');
}
const runtime = resolve('.appointbridge-dev');
const { chromium } = await import(pathToFileURL(join(runtime, 'browser-tools/node_modules/playwright-core/index.mjs')).href);

const host = 'http://127.0.0.1:18432';
const cookies = JSON.parse(await readFile(join(runtime, 'browser-review-cookies.json'), 'utf8'));
const browser = await chromium.launch({ headless: true, executablePath: process.env.AB_REVIEW_EDGE });
try {
  const context = await browser.newContext({ viewport: { width: 1400, height: 900 } });
  await context.addCookies(cookies);
  const page = await context.newPage();
  let sawCursor = false;
  let sawOverdue = false;
  await page.route('**/*', async (route) => {
    const url = new URL(route.request().url());
    if (route.request().method() === 'GET' && url.searchParams.get('rest_route') === '/appointbridge/v1/admin/bookings') {
      sawCursor ||= !!url.searchParams.get('cursor');
      sawOverdue ||= url.searchParams.get('pending') === 'overdue';
      url.searchParams.set('per_page', '2');
      return route.continue({ url: url.href });
    }
    return route.continue();
  });
  await page.goto(host + '/wp-admin/admin.php?page=appointbridge#bookings');
  const paging = page.getByRole('navigation', { name: 'Booking pages' });
  await paging.getByRole('button', { name: 'Next page' }).click();
  await paging.getByText('Page 2').waitFor();
  await page.getByRole('region', { name: 'Appointments table' }).waitFor();
  assert.ok(sawCursor);
  await page.getByRole('combobox', { name: /Pending requests/ }).selectOption('overdue');
  const overdueResponse = page.waitForResponse((response) => {
    const url = new URL(response.url());
    return url.searchParams.get('rest_route') === '/appointbridge/v1/admin/bookings' && url.searchParams.get('pending') === 'overdue';
  });
  await page.getByRole('button', { name: 'Apply filters' }).click();
  const overdue = await overdueResponse;
  assert.equal(overdue.status(), 200);
  const { items } = await overdue.json();
  assert.ok(items.every((item) => item.status === 'pending'));
  if (items.length) await page.getByRole('region', { name: 'Appointments table' }).getByText('Overdue', { exact: true }).first().waitFor();
  else await page.getByText('No appointments match these filters.').waitFor();
  assert.ok(sawOverdue);
  if (process.env.AB_REVIEW_SCREENSHOTS) {
    await page.screenshot({ path: join(process.env.AB_REVIEW_SCREENSHOTS, items.length ? 'admin-overdue.png' : 'admin-overdue-empty.png'), fullPage: true });
  }
  await page.unrouteAll({ behavior: 'wait' });
  await page.getByRole('navigation', { name: 'AppointBridge navigation' }).getByRole('link', { name: 'Overview' }).click();
  const future = new Date(Date.now() + 45 * 86400000).toISOString().slice(0, 10);
  await page.getByLabel('From (UTC)', { exact: true }).fill(future);
  await page.getByLabel('To (UTC)', { exact: true }).fill(future);
  const dashboard = page.waitForResponse((response) => {
    const url = new URL(response.url());
    return url.searchParams.get('rest_route') === '/appointbridge/v1/admin/dashboard' &&
      url.searchParams.get('from') === future && url.searchParams.get('to') === future;
  });
  await page.getByRole('button', { name: 'Apply dates' }).click();
  assert.equal((await dashboard).status(), 200);
  await page.getByText('No upcoming appointments in this date range.').waitFor();

  let writes = 0;
  page.on('request', (request) => {
    const path = new URL(request.url());
    if (request.method() === 'POST' && (path.searchParams.get('rest_route') === '/appointbridge/v1/bookings' || path.pathname.endsWith('/appointbridge/v1/bookings'))) writes++;
  });
  await page.goto(host + '/wp-admin/post.php?post=7&action=edit');
  await page.waitForFunction(() => window.wp?.data?.select('core/block-editor')?.getBlocks().some((block) => block.name === 'appointbridge/booking'));
  const preview = page.getByText('Visitors can request an appointment here.', { exact: false });
  const iframePreview = page.frameLocator('iframe[name="editor-canvas"]').getByText('Visitors can request an appointment here.', { exact: false });
  await Promise.any([preview.first().waitFor({ timeout: 15000 }), iframePreview.first().waitFor({ timeout: 15000 })]);
  assert.equal(writes, 0);
  console.log('PASS genuine second-page cursor, overdue database filter, changed dashboard range, and native Gutenberg inert editor preview.');
} finally { await browser.close(); }
