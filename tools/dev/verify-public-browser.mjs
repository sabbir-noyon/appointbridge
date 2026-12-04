import assert from 'node:assert/strict';
import { realpath } from 'node:fs/promises';
import { isAbsolute, join, relative, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

if (process.env.APPOINTBRIDGE_ALLOW_FIXTURES !== '1' || !process.env.AB_REVIEW_EDGE) {
    throw new Error('Use the isolated WordPress UI verification fixture.');
}

const root = fileURLToPath(new URL('../../', import.meta.url));
const modulePath = join(root, '.appointbridge-dev', 'browser-tools', 'node_modules', 'playwright-core', 'index.mjs');
const { chromium } = await import(pathToFileURL(modulePath).href);
const base = 'http://127.0.0.1:18432/?page_id=';
let out;
if (process.env.AB_REVIEW_SCREENSHOTS) {
    const reviews = await realpath(resolve(root, '..', 'appointbridge-internal', 'reviews'));
    out = await realpath(process.env.AB_REVIEW_SCREENSHOTS);
    const folder = relative(reviews, out);
    if (!folder || isAbsolute(folder) || folder === '..' || folder.split(/[\\/]/).includes('..')) {
        throw new Error('Screenshots must stay in an existing private reviews subdirectory.');
    }
}
const report = {};
const customer = 'Sample Booking Visitor';
const email = 'phase3b-' + Date.now() + '@example.test';
const bookingURL = (url) => {
    const parsed = new URL(url);
    return (parsed.searchParams.get('rest_route') ?? parsed.pathname).endsWith('/appointbridge/v1/bookings');
};
const heading = (form, name) => form.getByRole('heading', { name, exact: true }).waitFor();
const go = (form) => form.getByRole('button', { name: 'Continue', exact: true }).click();
const shot = async (form, name) => {
    if (out) await form.screenshot({ path: join(out, name + '.png'), animations: 'disabled', caret: 'hide' });
};
async function open(context, id) {
    const page = await context.newPage();
    page.setDefaultTimeout(8500);
    const response = await page.goto(base + id);
    assert.equal(response.status(), 200);
    const form = page.locator('.appointbridge-booking').first();
    await heading(form, 'Choose a service');
    await form.locator('.ab-public-card').first().waitFor();
    return { page, form };
}
async function toCalendar(form) {
    await form.locator('.ab-public-card').first().click();
    await go(form);
    await heading(form, 'Choose a staff member');
    await form.locator('.ab-public-card').first().click();
    await go(form);
    await heading(form, 'Choose a date and time');
}
async function loadedTimes(form) {
    await form.locator('.ab-public-availability .ab-public-time, .ab-public-availability .ab-public-empty').first().waitFor();
    return await form.locator('.ab-public-time').count();
}
async function selectAvailableDate(form) {
    await loadedTimes(form);
    const tabbable = form.locator('.ab-public-calendar-date[tabindex="0"]');
    const before = await tabbable.getAttribute('data-focus');
    await tabbable.focus();
    await tabbable.press('ArrowRight');
    const after = await form.locator('.ab-public-calendar-date[tabindex="0"]').getAttribute('data-focus');
    assert.notEqual(before, after);
    assert.equal(await form.evaluate(el => el.ownerDocument.activeElement?.dataset.focus), after);
    await form.locator('.ab-public-calendar-date[tabindex="0"]').press('Enter');
    for (let tries = 0; tries < 10; tries += 1) {
        if (await loadedTimes(form)) return await form.locator('.ab-public-calendar-date[aria-pressed="true"]').getAttribute('data-focus');
        const current = await form.locator('.ab-public-calendar-date[aria-pressed="true"]').getAttribute('data-focus');
        const dates = await form.locator('.ab-public-calendar-date:not([disabled])').evaluateAll(nodes => nodes.map(node => node.dataset.focus));
        const next = dates.find((date) => date > current);
        if (!next) { await form.getByRole('button', {name:'Next month'}).click(); await form.locator('.ab-public-calendar-date:not([disabled])').first().click(); }
        else await form.locator('[data-focus="' + next + '"]').click();
    }
    throw Error('Fixture had no available times in the tested date range.');
}
async function fillContact(form, label, address) {
    await heading(form, 'Your contact details');
    await form.getByLabel('Full name', {exact:true}).fill(label);
    await form.getByLabel('Email address', {exact:true}).fill(address);
    await form.getByLabel('I have read the privacy notice.').check();
}
(async () => {
    const browser = await chromium.launch({ executablePath: process.env.AB_REVIEW_EDGE, headless: true });
    try {
        const context = await browser.newContext({ viewport:{width:1440,height:1000} });
        const main = await open(context, 7);
        const { page, form } = main;
        assert(await form.locator('.ab-public-sidebar').isVisible());
        await shot(form, 'public-01-service');
        await form.locator('.ab-public-card').first().click();
        await go(form);
        await heading(form, 'Choose a staff member');
        await form.locator('.ab-public-card').first().waitFor();
        await shot(form, 'public-02-staff');
        await form.locator('.ab-public-card').first().click();
        await go(form);
        const chosenDay = await selectAvailableDate(form);
        assert(chosenDay);
        const last = form.locator('.ab-public-time').last();
        const chosenTime = await last.getAttribute('data-focus');
        await last.click();
        await shot(form, 'public-03-date-time');
        await go(form);
        const availabilityURL = (url) => (url.searchParams.get('rest_route') ?? url.pathname).endsWith('/appointbridge/v1/availability');
        await page.route(availabilityURL, (route) => route.fulfill({
            status: 503,
            json: { code: 'appointbridge_maintenance', message: 'Availability is temporarily unavailable.' },
        }), { times: 1 });
        await form.getByRole('button', { name: 'Back', exact: true }).click();
        await form.locator('.ab-public-main').getByText('Booking is temporarily unavailable for maintenance.', { exact: true }).waitFor();
        assert.equal(await form.locator('.ab-public-time').count(), 0);
        assert.equal(await form.getByRole('button', { name: 'Continue', exact: true }).isDisabled(), true);
        await form.getByRole('button', { name: 'Try again', exact: true }).click();
        await form.locator('.ab-public-time[aria-pressed="true"]').waitFor();
        assert.equal(await form.getByRole('button', { name: 'Continue', exact: true }).isEnabled(), true);
        await go(form);
        report.failedRefresh = 'controlled availability failure invalidates the old choice until a successful recheck';
        await form.getByRole('button',{name:'Continue to review'}).click();
        assert.equal(await form.locator('.ab-public-field-error').count(),3);
        assert.equal(await form.evaluate(el => el.ownerDocument.activeElement?.dataset.focus), 'contact-errors');
        await fillContact(form, customer, email);
        await shot(form, 'public-04-contact');
        await form.getByRole('button',{name:'Continue to review'}).click();
        await heading(form, 'Review your request');
        await shot(form, 'public-05-review');

        const competitor = await open(context, 8);
        const other = competitor.form;
        await toCalendar(other);
        await loadedTimes(other);
        if (await other.locator('[data-focus="' + chosenDay + '"]').count() === 0) {
            await other.getByRole('button',{name:'Next month'}).click();
        }
        await other.locator('[data-focus="' + chosenDay + '"]').click();
        await other.locator('[data-focus="' + chosenTime + '"]').click();
        await go(other);
        await fillContact(other, 'Sample Competing Visitor', 'compete-' + email);
        await other.getByRole('button',{name:'Continue to review'}).click();

        const attempts = [];
        await page.route(bookingURL, async (route) => {
            const req = route.request();
            if (req.method() !== 'POST') { await route.continue(); return; }
            const response = await route.fetch();
            attempts.push({ key:req.headers()['idempotency-key'], body:req.postData(), status:response.status() });
            if (attempts.length === 1) await route.abort('failed');
            else await route.fulfill({ response });
        });
        await form.getByRole('button',{name:'Submit booking request'}).click();
        await form.locator('.ab-public-main').getByText('We do not know whether the request was received.',{exact:false}).waitFor();
        assert.equal(await form.getByRole('button',{name:'Back',exact:true}).count(),0);
        await shot(form, 'public-unknown-outcome');
        await form.getByRole('button',{name:'Retry the same request'}).click();
        await heading(form,'Request received');
        assert.deepEqual(attempts.map((attempt) => attempt.status),[201,200]);
        assert.equal(attempts[0].key,attempts[1].key);
        assert.equal(attempts[0].body,attempts[1].body);
        assert.equal(await form.getByText('Pending confirmation',{exact:true}).count(),1);
        assert(!(await form.innerText()).includes(email));
        await form.getByRole('button',{name:'Copy reference'}).click();
        await form.locator('.ab-public-main').getByText(/Reference copied|Select and copy the booking reference/).waitFor();
        await shot(form, 'public-06-receipt');
        await other.getByRole('button',{name:'Submit booking request'}).click();
        await other.locator('.ab-public-main').getByText('This time is no longer available.',{exact:false}).waitFor();
        await shot(other,'public-slot-conflict');
        const alternate = other.locator('.ab-public-time').first();
        if (!(await loadedTimes(other))) await selectAvailableDate(other);
        await alternate.click();
        await go(other);
        assert.equal(await other.getByLabel('Full name',{exact:true}).inputValue(),'Sample Competing Visitor');
        await other.getByRole('button',{name:'Continue to review'}).click();
        await competitor.page.route(bookingURL, async route => {
            await route.fulfill({ status:429, headers:{ 'content-type':'application/json', 'Retry-After':'1' },
                body:JSON.stringify({ code:'appointbridge_rate_limited', message:'Fixture throttle', data:{status:429} }) });
        });
        await other.getByRole('button',{name:'Submit booking request'}).click();
        await other.locator('.ab-public-main').getByText('Too many requests.',{exact:false}).waitFor();
        assert(await other.getByRole('button',{name:'Try again',exact:true}).isDisabled());
        await other.getByRole('button',{name:'Try again',exact:true}).click();
        await other.locator('.ab-public-main').getByText('Too many requests.',{exact:false}).waitFor();
        await shot(other,'public-throttle-simulated');
        report.receipt = 'actual POST 201, intentionally dropped browser response, exact key and body retried, actual replay 200, no contact on receipt';
        report.race = 'real stale slot conflict on shortcode, alternate slot keeps contact draft';
        report.retryAfter = 'simulated HTTP 429, retry disabled until guidance elapsed';
        report.keyboard = 'ArrowRight + Enter changed calendar focus and selection, blocking invalid contact focused linked summary';

        const narrow = await browser.newContext({ viewport:{width:390,height:844} });
        const combined = await open(narrow,9);
        assert.equal(await combined.page.locator('.appointbridge-booking').count(),2);
        const second = combined.page.locator('.appointbridge-booking').nth(1);
        await second.locator('.ab-public-card').first().waitFor();
        await combined.form.locator('.ab-public-card').first().click();
        assert.equal(await second.locator('.ab-public-card[aria-pressed="true"]').count(),0);
        assert(await combined.form.locator('.ab-public-progress').isVisible());
        assert(!(await combined.form.locator('.ab-public-sidebar').isVisible()));
        assert(await combined.page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth));
        await shot(combined.form, 'public-mobile-service');
        const nojs = await browser.newContext({ javaScriptEnabled:false });
        const fallback = await nojs.newPage();
        await fallback.goto(base+7);
        assert(await fallback.locator('.appointbridge-booking').count() === 1);
        assert(await fallback.locator('.appointbridge-booking').getByText(/JavaScript/i).count() >= 1);
        report.embeds = 'actual block, shortcode and both widgets; independent selection, mobile progress and no document overflow';
        report.noJavaScript = 'actual static fallback visible with browser JavaScript disabled';

        const maintenance = await narrow.newPage();
        let failedCatalog = false;
        await maintenance.route((url) => (url.searchParams.get('rest_route') ?? url.pathname).endsWith('/appointbridge/v1/services'), async (route) => {
            if (failedCatalog) {
                await route.continue();
                return;
            }
            failedCatalog = true;
            await route.fulfill({
                status: 503,
                contentType: 'application/json',
                headers: { 'Retry-After': '1' },
                body: JSON.stringify({ code: 'appointbridge_maintenance', message: 'Fixture maintenance', data: { status: 503 } }),
            });
        });
        await maintenance.goto(base + 7);
        const maintenanceForm = maintenance.locator('.appointbridge-booking');
        const message = maintenanceForm.locator('.ab-public-error');
        await message.getByText('Booking is temporarily unavailable for maintenance.').waitFor();
        const retry = message.getByRole('button', { name: 'Try again' });
        assert(await retry.isDisabled());
        await shot(maintenanceForm, 'public-maintenance-simulated');
        await retry.click();
        const cards = maintenanceForm.locator('.ab-public-card');
        await cards.nth(1).waitFor();
        await cards.first().click();
        await go(maintenanceForm);
        await heading(maintenanceForm, 'Choose a staff member');
        await cards.first().click();
        await maintenanceForm.getByRole('button', { name: 'Back', exact: true }).click();
        await cards.nth(1).click();
        await go(maintenanceForm);
        await heading(maintenanceForm, 'Choose a staff member');
        await maintenanceForm.locator('.ab-public-card, .ab-public-empty').first().waitFor();
        assert.equal(await maintenanceForm.locator('.ab-public-card[aria-pressed="true"]').count(), 0);
        report.maintenance = 'simulated HTTP 503 and Retry-After, then real catalog recovered and changed service cleared prior staff';

        const missingPolicy = await narrow.newPage();
        await missingPolicy.route((url) => (url.searchParams.get('rest_route') ?? url.pathname).endsWith('/appointbridge/v1/booking-context'), async (route) => {
            const response = await route.fetch();
            await route.fulfill({ response, json: { ...await response.json(), privacy_url: null } });
        });
        await missingPolicy.goto(base + 8);
        const noPolicy = missingPolicy.locator('.appointbridge-booking .ab-public-main');
        await noPolicy.getByText('Online booking is unavailable until the business publishes its privacy notice.', { exact: false }).waitFor();
        assert.equal(await noPolicy.locator('input').count(), 0);
        await shot(missingPolicy.locator('.appointbridge-booking'), 'public-no-privacy-notice-simulated');
        report.missingPolicy = 'controlled missing notice response blocks contact collection';
        console.log(JSON.stringify(report, null, 2));
    } finally {
        await browser.close();
    }
})().catch((error) => {
    console.error(error.message);
    process.exitCode = 1;
});
