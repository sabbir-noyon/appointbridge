import assert from 'node:assert/strict';
import { realpath } from 'node:fs/promises';
import { isAbsolute, join, relative, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const base = new URL(process.env.AB_REST_URL ?? 'about:blank');
if (process.env.APPOINTBRIDGE_ALLOW_FIXTURES !== '1' || !process.env.AB_REST_SESSION
    || base.protocol !== 'http:' || base.hostname !== '127.0.0.1' || !base.port) {
    throw new Error('Use the disposable WordPress browser fixture launcher.');
}
const { admin } = JSON.parse(process.env.AB_REST_SESSION);
const root = fileURLToPath(new URL('../../', import.meta.url));
const play = join(root, '.appointbridge-dev', 'browser-tools', 'node_modules', 'playwright-core', 'index.mjs');
const { chromium } = await import(pathToFileURL(play).href);
let gallery;
if (process.env.AB_REVIEW_SCREENSHOTS) {
    const reviews = await realpath(resolve(root, '..', 'appointbridge-internal', 'reviews'));
    gallery = await realpath(process.env.AB_REVIEW_SCREENSHOTS);
    const folder = relative(reviews, gallery);
    if (!folder || isAbsolute(folder) || folder.split(/[\\/]/).includes('..')) {
        throw new Error('Use an existing private reviews subdirectory for evidence.');
    }
}

const browser = await chromium.launch({ executablePath: process.env.AB_REVIEW_EDGE, headless: true });
try {
    const context = await browser.newContext({ viewport: { width: 1440, height: 980 } });
    for (const raw of [admin.cookie, admin.adminCookie]) {
        const separator = raw.indexOf('=');
        await context.addCookies([{ name: raw.slice(0, separator), value: decodeURIComponent(raw.slice(separator + 1)), url: base.origin }]);
    }
    const page = await context.newPage();
    page.setDefaultTimeout(15000);
    const adminPage = (path) => new URL('/wp-admin/' + path, base).href;
    const bookingPage = 'admin.php?page=appointbridge';
    const open = async (path) => {
        const target = adminPage(path);
        const sameDocument = page.url().split('#')[0] === target.split('#')[0];
        const response = await page.goto(target);
        if (response) assert.equal(response.status(), 200);
        else assert(sameDocument, 'Expected a navigation response for a different admin page.');
        assert(!new URL(page.url()).pathname.endsWith('/wp-login.php'), 'The fixture admin session did not authenticate.');
    };
    const shot = async (locator, name) => {
        if (gallery) await locator.screenshot({ path: join(gallery, (process.env.AB_REVIEW_LANE ?? 'fixture') + '-' + name + '.png'), animations: 'disabled' });
    };
    const api = async (route, query = {}) => {
        const url = new URL('/index.php', base);
        url.searchParams.set('rest_route', '/appointbridge/v1' + route);
        for (const [name, value] of Object.entries(query)) url.searchParams.set(name, value);
        const response = await context.request.get(url.href, { headers: { 'X-WP-Nonce': admin.nonce } });
        assert.equal(response.status(), 200);
        return response.json();
    };

    await open(bookingPage + '#notifications');
    const jobs = page.getByRole('region', { name: 'Notification jobs table' });
    await jobs.getByText('Outcome unknown', { exact: true }).waitFor();
    await jobs.getByRole('button', { name: 'Reconcile' }).click();
    await page.getByLabel('Verified outcome').selectOption('retired');
    const reconcile = page.getByRole('button', { name: 'Save reconciliation' });
    assert(await reconcile.isDisabled(), 'Reconciliation must require explicit sender verification.');
    await page.getByRole('checkbox', { name: /verified the sender has stopped/ }).check();
    await shot(page.locator('#appointbridge-admin'), 'notifications-reconciliation-desktop');
    await reconcile.click();
    await jobs.getByText('Closed without resend', { exact: true }).waitFor();

    const beforePolicy = await api('/admin/settings');
    const preference = page.getByRole('checkbox', { name: 'Booking confirmation', exact: true });
    const oldConfirmation = await preference.isChecked();
    await preference.setChecked(!oldConfirmation);
    await page.getByRole('button', { name: 'Save notification preferences' }).click();
    await page.getByText('Changes saved.', { exact: true }).waitFor();
    await page.reload();
    await preference.waitFor();
    assert.equal(await preference.isChecked(), !oldConfirmation);
    assert.equal((await api('/admin/settings')).mail_template_mask, beforePolicy.mail_template_mask ^ 2);
    await preference.setChecked(oldConfirmation);
    await page.getByRole('button', { name: 'Save notification preferences' }).click();
    await page.getByText('Changes saved.', { exact: true }).waitFor();

    await open(bookingPage + '#settings');
    const retention = page.getByRole('spinbutton', { name: 'Retention period (days)' });
    const savePolicy = page.getByRole('button', { name: 'Save booking policy' });
    await retention.fill('0');
    assert(await savePolicy.isDisabled(), 'Out-of-range retention must not be saved.');
    assert.equal((await api('/admin/settings')).retention_days, beforePolicy.retention_days);
    const retentionDays = beforePolicy.retention_days === 3650 ? 3649 : beforePolicy.retention_days + 1;
    await retention.fill(String(retentionDays));
    await savePolicy.click();
    await page.getByText('Changes saved.', { exact: true }).waitFor();
    await page.reload();
    await retention.waitFor();
    assert.equal(await retention.inputValue(), String(retentionDays));
    assert.equal((await api('/admin/settings')).retention_days, retentionDays);
    console.log('PASS notification preferences persist; retention range and persistence verified.');

    const pending = (await api('/admin/bookings', { status: 'pending' })).items[0];
    assert(pending, 'Expected a synthetic active booking.');
    await open(bookingPage + '#bookings/' + pending.id);
    const panel = page.getByRole('dialog');
    await panel.getByRole('button', { name: 'Correct booking contact' }).click();
    await panel.getByRole('textbox', { name: 'Email', exact: true }).fill('browser-contact@example.test');
    await page.setViewportSize({ width: 425, height: 850 });
    await shot(panel, 'booking-contact-mobile');
    await panel.getByRole('button', { name: 'Save booking contact' }).click();
    await panel.getByText('Booking contact saved.', { exact: true }).waitFor();
    assert.equal((await api('/admin/bookings/' + pending.id)).contact.email, 'browser-contact@example.test');

    await page.setViewportSize({ width: 1440, height: 980 });
    const snapshot = (await api('/admin/bookings/' + pending.id)).contact;
    const profile = await api('/admin/customers/' + snapshot.customer_id);
    await open(bookingPage + '#customers');
    await page.getByLabel('Search by').selectOption('email');
    await page.getByLabel('Customer email', { exact: true }).fill(profile.email);
    await page.getByRole('button', { name: 'Search customers' }).click();
    await page.getByRole('button', { name: 'View customer: ' + profile.name, exact: true }).click();
    const customer = page.getByRole('region', { name: 'Customer profile' });
    await customer.getByRole('button', { name: 'Edit contact details' }).click();
    await customer.getByLabel('Customer name', { exact: true }).fill('QA independent profile');
    await customer.getByRole('button', { name: 'Save contact details' }).click();
    await customer.getByText('Customer profile saved.', { exact: true }).waitFor();
    assert.equal((await api('/admin/customers/' + snapshot.customer_id)).name, 'QA independent profile');
    assert.deepEqual((await api('/admin/bookings/' + pending.id)).contact, snapshot);
    console.log('PASS customer profile correction preserves the separate booking snapshot.');

    const erasedEmail = 'corrected-booking@example.test';
    const cancelled = (await api('/admin/bookings', { status: 'cancelled' })).items[0];
    assert(cancelled, 'Expected a synthetic terminal booking.');
    assert.equal((await api('/admin/bookings/' + cancelled.id)).contact.email, erasedEmail);
    async function privacyRequest(view) {
        await open(view);
        await page.getByLabel('Username or email address').fill(erasedEmail);
        // The fictional person is already verified in this disposable fixture; no email leaves it.
        await page.locator('#send_confirmation_email').uncheck();
        await Promise.all([
            page.waitForNavigation({ waitUntil: 'load' }),
            page.getByRole('button', { name: 'Send Request' }).click(),
        ]);
        const row = page.getByRole('row').filter({ hasText: erasedEmail });
        await row.getByText('Confirmed', { exact: true }).waitFor();
        return row;
    }
    async function readyNativeAction(button, selector) {
        // WordPress attaches these controls directly in its asynchronous jQuery ready callback.
        await button.waitFor();
        await page.waitForFunction((buttonSelector) => {
            const control = document.querySelector(buttonSelector);
            return Boolean(control && window.jQuery?._data(control, 'events')?.click?.length);
        }, selector);
    }
    const exportRow = await privacyRequest('export-personal-data.php');
    await exportRow.hover();
    const exportAction = exportRow.getByRole('button', { name: 'Download personal data', exact: true });
    await readyNativeAction(exportAction, 'tr.status-request-confirmed .export-personal-data-idle button');
    const [exported] = await Promise.all([page.waitForEvent('download'), exportAction.click()]);
    assert(exported.suggestedFilename().endsWith('.zip'));
    assert.equal(await exported.failure(), null);
    await shot(page.locator('#wpbody-content .wrap').first(), 'native-export-desktop');

    const eraseRow = await privacyRequest('erase-personal-data.php');
    const eraserResponses = [];
    const eraserRequests = [];
    const pageErrors = [];
    page.on('pageerror', (error) => pageErrors.push(error.name));
    page.on('request', (request) => {
        if (new URL(request.url()).pathname !== '/wp-admin/admin-ajax.php') return;
        const form = new URLSearchParams(request.postData() ?? '');
        eraserRequests.push({ method: request.method(), erasure: form.get('action') === 'wp-privacy-erase-personal-data' });
    });
    page.on('response', async (response) => {
        const form = new URLSearchParams(response.request().postData() ?? '');
        if (form.get('action') !== 'wp-privacy-erase-personal-data') return;
        try {
            const { success, data } = await response.json();
            eraserResponses.push({
                http: response.status(), success, step: form.get('eraser'),
                removed: data?.items_removed, retained: data?.items_retained,
                error: Array.isArray(data) ? data[0]?.code : undefined,
            });
        } catch {
            eraserResponses.push({ http: response.status(), step: form.get('eraser') });
        }
    });
    const erasure = eraseRow.getByRole('button', { name: 'Erase personal data', exact: true });
    await readyNativeAction(erasure, 'tr.status-request-confirmed .remove-personal-data-idle button');
    try {
        await erasure.click();
        const notice = page.locator('tr.request-results .notice');
        await notice.waitFor({ timeout: 15000 });
        assert(await notice.getByText('All of the personal data found for this user was erased.', { exact: true }).isVisible());
    } catch {
        throw new Error('WordPress erasure did not report completion: ' + JSON.stringify({ eraserRequests, eraserResponses, pageErrors }));
    }
    const erased = await api('/admin/bookings/' + cancelled.id);
    assert.equal(erased.reference, null);
    assert.equal(erased.contact.email, null);
    assert.equal((await api('/admin/bookings/' + pending.id)).contact.email, 'browser-contact@example.test');
    await shot(page.locator('#wpbody-content .wrap').first(), 'native-erasure-desktop');
    console.log('PASS real browser notification reconciliation, guarded booking contact correction, native verified export ZIP and erasure.');
} finally {
    await browser.close();
}
