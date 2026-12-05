import assert from 'node:assert/strict';
import { randomBytes } from 'node:crypto';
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
const api = (page, route, { query = {}, method = 'GET', body, key } = {}) => page.evaluate(async (request) => {
  const mount = document.getElementById('appointbridge-admin');
  const url = new URL(mount.dataset.apiRoot, location.href);
  if (url.origin !== 'http://127.0.0.1:18432') throw new Error('Unexpected fixture REST origin.');
  const plain = url.searchParams.get('rest_route');
  if (plain) url.searchParams.set('rest_route', plain.replace(/\/$/, '') + request.route);
  else url.pathname = url.pathname.replace(/\/$/, '') + request.route;
  for (const [name, value] of Object.entries(request.query)) url.searchParams.set(name, value);
  const headers = { 'X-WP-Nonce': mount.dataset.nonce };
  if (request.body) headers['Content-Type'] = 'application/json';
  if (request.key) headers['Idempotency-Key'] = request.key;
  const response = await fetch(url, { method: request.method, body: JSON.stringify(request.body), headers });
  return { status: response.status, data: await response.json() };
}, { route, query, method, body, key });

async function protectReviewService(page) {
  const settings = await api(page, '/admin/bookings/context');
  const catalog = await api(page, '/services');
  assert.equal(settings.status, 200);
  assert.equal(catalog.status, 200);
  const service = catalog.data.items.find(({ name }) => name === 'Discovery consultation');
  assert.ok(service, 'The review service must be active.');
  const staff = await api(page, '/staff', { query: { service_id: service.id } });
  assert.equal(staff.status, 200);
  const member = staff.data.items[0];
  assert.ok(member, 'The review service must have an assigned staff member.');
  let selected;
  for (let day = 8; day <= 14 && !selected; day++) {
    const date = new Date(Date.parse(settings.data.today) + day * 86400000).toISOString().slice(0, 10);
    const availability = await api(page, '/availability', { query: { service_id: service.id, staff_id: member.id, date } });
    assert.equal(availability.status, 200);
    selected = availability.data.slots[0];
  }
  assert.ok(selected, 'The fixture needs a genuine future slot for service protection.');
  const timestamp = Date.parse(settings.data.now_utc).toString(16).padStart(12, '0');
  const tail = randomBytes(9).toString('hex');
  const key = `${timestamp.slice(0, 8)}-${timestamp.slice(8)}-7${tail.slice(0, 3)}-8${tail.slice(3, 6)}-${tail.slice(6)}`;
  const booking = await api(page, '/admin/bookings', {
    method: 'POST', key,
    body: {
      service_id: service.id, staff_id: member.id, start_utc: selected.start_utc, name: 'Fictional service-protection fixture',
      email: 'browser-service-' + Date.now() + '@example.test', privacy_acknowledged: true,
      privacy_notice_version: settings.data.privacy_notice_version,
    },
  });
  assert.equal(booking.status, 201, 'Could not create the reserved service fixture.');
  const records = await api(page, '/admin/bookings', { query: { reference: booking.data.reference } });
  assert.equal(records.status, 200);
  assert.equal(records.data.items.length, 1);
  return records.data.items[0];
}

try {
  const workspace = await browser.newContext({ viewport: { width: 1440, height: 960 } });
  await workspace.addCookies(cookies);
  const page = await workspace.newPage();
  page.setDefaultTimeout(15000);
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
  const protectedBooking = await protectReviewService(page);
  try {
    await page.getByRole('button', { name: 'Edit service: Discovery consultation' }).click();
    await page.getByRole('checkbox', { name: 'Active service' }).uncheck();
    await page.getByRole('button', { name: 'Save service' }).click();
    await page.getByRole('alert').filter({ hasText: /conflict/i }).waitFor();
    assert.equal(await page.getByRole('checkbox', { name: 'Active service' }).isChecked(), false);
    await save(page, 'admin-protected-service-conflict');
    await page.getByRole('button', { name: 'Cancel', exact: true }).click();
  } finally {
    const result = await api(page, `/admin/bookings/${protectedBooking.id}/transition`, {
      method: 'POST', body: { expected_version: protectedBooking.version, status: 'cancelled', reason_code: 4 },
    });
    assert.equal(result.status, 200, 'Could not cancel the dedicated service fixture.');
  }
  const label = 'Browser review ' + Date.now();
  await page.getByRole('button', { name: 'Add service' }).click();
  await page.getByLabel('Service name').fill(label);
  await page.getByLabel('Description', { exact: true }).fill('A cost & duration example.');
  await page.getByRole('checkbox', { name: 'Active service' }).uncheck();
  await page.getByRole('button', { name: 'Save service' }).click();
  await page.getByRole('row').filter({ hasText: label }).waitFor();
  await page.getByRole('button', { name: 'Edit service: ' + label, exact: true }).click();
  await page.getByRole('combobox', { name: /^Duration/ }).selectOption('45');
  await page.getByLabel('Informational price').fill('BDT 1,250');
  await page.getByRole('button', { name: 'Save service' }).click();
  const savedService = page.getByRole('row').filter({ hasText: label });
  await savedService.getByText('45 minutes', { exact: true }).waitFor();
  await page.reload();
  await savedService.getByText('45 minutes', { exact: true }).waitFor();
  await savedService.getByText('BDT 1,250', { exact: true }).waitFor();

  await moduleNav(page).getByRole('link', { name: 'Staff & Schedules', exact: true }).click();
  const person = label + ' Staff';
  const editedPerson = person + ' edited';
  await page.getByRole('button', { name: 'Add staff member' }).click();
  await page.getByLabel('Staff name').fill(person);
  await page.getByRole('checkbox', { name: 'Active staff member' }).uncheck();
  await page.getByRole('checkbox', { name: 'Strategy session' }).check();
  await page.getByRole('button', { name: 'Save staff member' }).click();
  await page.getByRole('button', { name: 'Edit staff member: ' + person, exact: true }).click();
  await page.getByLabel('Staff name').fill(editedPerson);
  await page.getByRole('button', { name: 'Save staff member' }).click();
  await page.getByRole('button', { name: 'Edit schedule: ' + editedPerson, exact: true }).waitFor();
  await page.reload();
  await page.getByRole('button', { name: 'Edit schedule: ' + editedPerson, exact: true }).click();
  const monday = page.getByRole('group', { name: 'Monday', exact: true });
  await monday.getByRole('button', { name: 'Add working window' }).click();
  await monday.getByLabel('Start time').selectOption('540');
  await monday.getByLabel('End time').selectOption('720');
  await page.getByRole('button', { name: 'Save weekly hours' }).click();
  await page.getByRole('status').filter({ hasText: 'Weekly schedule saved.' }).waitFor();
  const future = new Date(Date.now() + 7 * 86400000).toISOString().slice(0, 10);
  await page.getByLabel('Override date', { exact: true }).fill(future);
  await page.getByRole('button', { name: 'Save dated override' }).click();
  await page.getByRole('status').filter({ hasText: 'Dated override saved.' }).waitFor();
  await save(page, 'admin-dated-closure');
  await page.getByRole('combobox', { name: /Override type/ }).selectOption('replace');
  const replacement = page.getByRole('group', { name: 'Replacement working hours' });
  await replacement.getByRole('button', { name: 'Add working window' }).click();
  await replacement.getByLabel('Start time').selectOption('600');
  await replacement.getByLabel('End time').selectOption('660');
  await page.getByRole('button', { name: 'Save dated override' }).click();
  await page.getByRole('listitem').filter({ hasText: future }).filter({ hasText: '10:00' }).waitFor();
  await page.getByRole('button', { name: 'Restore weekly hours', exact: true }).click();
  await page.getByRole('button', { name: 'Restore hours', exact: true }).click();
  await page.getByRole('status').filter({ hasText: 'Weekly hours restored.' }).waitFor();

  await moduleNav(page).getByRole('link', { name: 'Customers', exact: true }).click();
  await page.getByRole('combobox', { name: /Search by/ }).selectOption('email');
  await page.getByLabel('Customer email', { exact: true }).fill('review-1@example.test');
  await page.getByRole('button', { name: 'Search customers' }).click();
  await page.getByRole('button', { name: 'View customer: Fixture Visitor 1' }).click();
  await page.getByRole('heading', { name: 'Booking history' }).waitFor();
  await page.getByRole('button', { name: 'Edit contact details' }).click();
  const phone = page.getByLabel('Customer phone', { exact: true });
  const priorPhone = await phone.inputValue();
  const changedPhone = priorPhone === '000-0101' ? '000-0102' : '000-0101';
  await phone.fill(changedPhone);
  await page.getByRole('button', { name: 'Save contact details' }).click();
  await page.getByRole('status').filter({ hasText: 'Customer profile saved.' }).waitFor();
  await page.getByText(changedPhone, { exact: true }).waitFor();
  await page.getByRole('button', { name: 'Edit contact details' }).click();
  await phone.fill(priorPhone);
  await page.getByRole('button', { name: 'Save contact details' }).click();
  await page.getByRole('status').filter({ hasText: 'Customer profile saved.' }).waitFor();

  await moduleNav(page).getByRole('link', { name: 'Business Settings', exact: true }).click();
  const name = page.getByLabel('Business name', { exact: true });
  const priorName = await name.inputValue();
  const fixtureName = 'Synthetic Appointment Office QA ' + Date.now();
  await name.fill(fixtureName);
  await page.getByRole('button', { name: 'Save business name' }).click();
  await page.getByRole('status').filter({ hasText: 'Changes saved.' }).waitFor();
  await page.reload();
  assert.equal(await page.getByLabel('Business name', { exact: true }).inputValue(), fixtureName);
  await name.fill(priorName);
  await page.getByRole('button', { name: 'Save business name' }).click();
  await page.getByRole('status').filter({ hasText: 'Changes saved.' }).waitFor();
  await moduleNav(page).getByRole('link', { name: 'Notifications', exact: true }).click();
  const confirmation = page.getByRole('checkbox', { name: 'Booking confirmation' });
  const previous = await confirmation.isChecked();
  await confirmation.setChecked(!previous);
  await page.getByRole('button', { name: 'Save notification preferences' }).click();
  await page.getByRole('status').filter({ hasText: 'Changes saved.' }).waitFor();
  await page.reload();
  await confirmation.waitFor();
  assert.equal(await confirmation.isChecked(), !previous);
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

  for (const [role, expected] of [['catalog', ['Services', 'Staff & Schedules']], ['customers', ['Customers']], ['bookings', ['Overview', 'Bookings']]]) {
    const restricted = await browser.newContext();
    await restricted.addCookies(roles[role]);
    const delegated = await restricted.newPage();
    await delegated.goto(adminPath + '#overview');
    await moduleNav(delegated).waitFor();
    assert.deepEqual(await moduleNav(delegated).getByRole('link').allTextContents(), expected);
    await delegated.getByRole('heading', { name: expected[0], exact: true }).first().waitFor();
    if (role === 'bookings') {
      await delegated.goto(adminPath + '#bookings/' + protectedBooking.id);
      const detail = delegated.getByRole('dialog', { name: 'Booking details', exact: true });
      await detail.getByRole('heading', { name: 'Activity', exact: true }).waitFor();
      assert.equal(await detail.getByRole('heading', { name: 'Booking contact', exact: true }).count(), 0);
      assert.equal((await api(delegated, '/admin/customers')).status, 403);
    }
    await restricted.close();
  }

  const restricted = await browser.newContext();
  await restricted.addCookies(roles.none);
  const denied = await restricted.newPage();
  const response = await denied.goto(adminPath);
  assert.equal(response?.status(), 403);
  assert.equal(await moduleNav(denied).count(), 0);
  await restricted.close();
  console.log('PASS seven modules, dashboard, service protection and edits, staff edits and assignment, weekly and dated schedule changes and restoration, customer search and correction, notification and settings persistence, narrow administration, delegated roles and booking-contact redaction.');
} finally {
  await browser.close();
}
