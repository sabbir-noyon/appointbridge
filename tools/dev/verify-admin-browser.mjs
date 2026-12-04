import assert from 'node:assert/strict';
import { readFile, mkdir } from 'node:fs/promises';
import { join, resolve } from 'node:path';
import { pathToFileURL } from 'node:url';

const site = 'http://127.0.0.1:18432';
const adminPath = site + '/wp-admin/admin.php?page=appointbridge';
const runtime = resolve('.appointbridge-dev');
const edge = process.env.AB_REVIEW_EDGE;
const screenshotDir = process.env.AB_REVIEW_SCREENSHOTS;
if (process.env.APPOINTBRIDGE_ALLOW_FIXTURES !== '1' || !edge) {
  throw new Error('Use the isolated WordPress UI verification fixture.');
}
const modulePath = join(runtime, 'browser-tools/node_modules/playwright-core/index.mjs');
const { chromium } = await import(pathToFileURL(modulePath).href);
const cookies = JSON.parse(await readFile(join(runtime, 'browser-review-cookies.json'), 'utf8'));
const roles = JSON.parse(await readFile(join(runtime, 'browser-review-roles.json'), 'utf8'));
if (screenshotDir) await mkdir(screenshotDir, { recursive: true });
const browser = await chromium.launch({ executablePath: edge, headless: true });
const save = async (page, name) => {
  if (screenshotDir) await page.screenshot({ path: join(screenshotDir, name + '.png'), fullPage: true });
};
const moduleNav = (page) => page.getByRole('navigation', { name: 'AppointBridge navigation' });

try {
  const workspace = await browser.newContext({ viewport: { width: 1440, height: 960 } });
  await workspace.addCookies(cookies);
  const page = await workspace.newPage();
  const pageErrors = [];
  page.on('pageerror', () => pageErrors.push('Unexpected JavaScript error'));
  await page.goto(adminPath);
  await page.getByRole('heading', { name: 'Bookings by status' }).waitFor();
  assert.equal(await moduleNav(page).getByRole('link').count(), 7);
  await page.getByRole('button', { name: 'Collapse AppointBridge navigation' }).click();
  assert.equal(await page.getByRole('button', { name: 'Expand AppointBridge navigation' }).getAttribute('aria-expanded'), 'false');
  await page.getByRole('button', { name: 'Expand AppointBridge navigation' }).click();
  await page.getByRole('button', { name: 'Apply dates' }).click();
  await page.getByRole('heading', { name: 'Upcoming appointments' }).waitFor();
  await save(page, 'admin-overview');

  const screens = [
    ['Bookings', 'Appointments', 'admin-bookings'],
    ['Services', 'Services', 'admin-services'],
    ['Staff & Schedules', 'Staff & Schedules', 'admin-staff'],
    ['Customers', 'Customers', 'admin-customers'],
    ['Notifications', 'Booking notification preferences', 'admin-notifications'],
    ['Business Settings', 'Business Settings', 'admin-settings'],
  ];
  for (const [nav, heading, image] of screens) {
    await moduleNav(page).getByRole('link', { name: nav, exact: true }).click();
    await page.getByRole('heading', { name: heading, exact: true }).first().waitFor();
    await page.locator('#appointbridge-admin [role="status"]').filter({ hasText: /loading/i }).first().waitFor({ state: 'hidden' });
    await save(page, image);
  }

  await moduleNav(page).getByRole('link', { name: 'Services', exact: true }).click();
  await page.getByRole('button', { name: 'Edit service: Discovery consultation' }).click();
  await page.getByRole('checkbox', { name: 'Active service' }).uncheck();
  await page.getByRole('button', { name: 'Save service' }).click();
  await page.getByRole('alert').filter({ hasText: /conflict/i }).waitFor();
  assert.equal(await page.getByRole('checkbox', { name: 'Active service' }).isChecked(), false);
  await save(page, 'admin-protected-service-conflict');
  await page.getByRole('button', { name: 'Cancel', exact: true }).click();
  const label = 'Browser review ' + Date.now();
  await page.getByRole('button', { name: 'Add service' }).click();
  await page.getByLabel('Service name').fill(label);
  await page.getByLabel('Description', { exact: true }).fill('A cost & duration example.');
  await page.getByRole('checkbox', { name: 'Active service' }).uncheck();
  await page.getByRole('button', { name: 'Save service' }).click();
  await page.getByRole('row').filter({ hasText: label }).waitFor();

  await moduleNav(page).getByRole('link', { name: 'Staff & Schedules', exact: true }).click();
  const person = label + ' Staff';
  await page.getByRole('button', { name: 'Add staff member' }).click();
  await page.getByLabel('Staff name').fill(person);
  await page.getByRole('checkbox', { name: 'Active staff member' }).uncheck();
  await page.getByRole('checkbox', { name: 'Strategy session' }).check();
  await page.getByRole('button', { name: 'Save staff member' }).click();
  await page.getByRole('button', { name: 'Edit schedule: ' + person }).click();
  const future = new Date(Date.now() + 7 * 86400000).toISOString().slice(0, 10);
  await page.getByLabel('Override date', { exact: true }).fill(future);
  await page.getByRole('button', { name: 'Save dated override' }).click();
  await page.getByRole('status').filter({ hasText: 'Dated override saved.' }).waitFor();
  await save(page, 'admin-dated-closure');

  await moduleNav(page).getByRole('link', { name: 'Customers', exact: true }).click();
  await page.getByRole('combobox', { name: /Search by/ }).selectOption('email');
  await page.getByLabel('Customer email', { exact: true }).fill('review-1@example.test');
  await page.getByRole('button', { name: 'Search customers' }).click();
  await page.getByRole('button', { name: 'View customer: Fixture Visitor 1' }).click();
  await page.getByRole('heading', { name: 'Booking history' }).waitFor();
  await page.getByRole('button', { name: 'Edit contact details' }).click();
  const phone = page.getByLabel('Customer phone', { exact: true });
  await phone.fill((await phone.inputValue()) === '000-0101' ? '000-0102' : '000-0101');
  await page.getByRole('button', { name: 'Save contact details' }).click();
  await page.getByRole('status').filter({ hasText: 'Customer profile saved.' }).waitFor();

  await moduleNav(page).getByRole('link', { name: 'Business Settings', exact: true }).click();
  const name = page.getByLabel('Business name', { exact: true });
  const priorName = await name.inputValue();
  const fixtureName = 'Synthetic Appointment Office';
  if (priorName !== fixtureName) {
    await name.fill(fixtureName);
    await page.getByRole('button', { name: 'Save business name' }).click();
    await page.getByRole('status').filter({ hasText: 'Changes saved.' }).waitFor();
    await page.reload();
    assert.equal(await page.getByLabel('Business name', { exact: true }).inputValue(), fixtureName);
  }
  await moduleNav(page).getByRole('link', { name: 'Notifications', exact: true }).click();
  const confirmation = page.getByRole('checkbox', { name: 'Booking confirmation' });
  const previous = await confirmation.isChecked();
  await confirmation.setChecked(!previous);
  await page.getByRole('button', { name: 'Save notification preferences' }).click();
  await page.getByRole('status').filter({ hasText: 'Changes saved.' }).waitFor();
  await confirmation.setChecked(previous);
  await page.getByRole('button', { name: 'Save notification preferences' }).click();
  await page.getByRole('status').filter({ hasText: 'Changes saved.' }).waitFor();
  await page.setViewportSize({ width: 390, height: 840 });
  await moduleNav(page).getByRole('link', { name: 'Bookings', exact: true }).click();
  await page.getByRole('heading', { name: 'Appointments' }).waitFor();
  await page.getByRole('region', { name: 'Appointments table' }).waitFor();
  await save(page, 'admin-narrow-bookings');
  assert.deepEqual(pageErrors, []);
  await workspace.close();

  for (const [role, expected] of [['catalog', ['Services', 'Staff & Schedules']], ['customers', ['Customers']]]) {
    const restricted = await browser.newContext();
    await restricted.addCookies(roles[role]);
    const delegated = await restricted.newPage();
    await delegated.goto(adminPath + '#overview');
    await moduleNav(delegated).waitFor();
    assert.deepEqual(await moduleNav(delegated).getByRole('link').allTextContents(), expected);
    await delegated.getByRole('heading', { name: expected[0], exact: true }).first().waitFor();
    await restricted.close();
  }

  const restricted = await browser.newContext();
  await restricted.addCookies(roles.none);
  const denied = await restricted.newPage();
  const response = await denied.goto(adminPath);
  assert.equal(response?.status(), 403);
  assert.equal(await moduleNav(denied).count(), 0);
  await restricted.close();
  console.log('PASS seven real WordPress modules, dashboard, service protection and creation, staff assignment and dated closure, customer search and correction, notification and settings changes, narrow administration and independent delegated roles.');
} finally {
  await browser.close();
}
