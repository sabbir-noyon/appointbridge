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
const restPath = (url) => url.searchParams.get('rest_route') ?? url.pathname;
const bookingURL = (url) => {
    return restPath(new URL(url)).endsWith('/appointbridge/v1/bookings');
};
const heading = (form, name) => form.getByRole('heading', { name, exact: true }).waitFor();
const go = (form) => form.getByRole('button', { name: 'Continue', exact: true }).click();
const shot = async (form, name) => {
    if (out) await form.screenshot({
        path: join(out, name + '.png'),
        animations: 'disabled',
        caret: 'hide',
        mask: [form.locator('input:not([type="checkbox"]):not([type="radio"])')],
        maskColor: '#f1f5f9',
    });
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
async function selectAvailableDate(form, daysAhead = 0) {
    await loadedTimes(form);
    const tabbable = form.locator('.ab-public-calendar-date[tabindex="0"]');
    const before = await tabbable.getAttribute('data-focus');
    await tabbable.focus();
    await tabbable.press('ArrowRight');
    const after = await form.locator('.ab-public-calendar-date[tabindex="0"]').getAttribute('data-focus');
    assert.notEqual(before, after);
    assert.equal(await form.evaluate(el => el.ownerDocument.activeElement?.dataset.focus), after);
    await form.locator('.ab-public-calendar-date[tabindex="0"]').press('Enter');
    const earliest = new Date(after.slice('day-'.length) + 'T00:00:00Z');
    earliest.setUTCDate(earliest.getUTCDate() + daysAhead);
    const minimum = 'day-' + earliest.toISOString().slice(0, 10);
    for (let tries = 0; tries < 10; tries += 1) {
        const current = await form.locator('.ab-public-calendar-date[aria-pressed="true"]').getAttribute('data-focus');
        if (current >= minimum && await loadedTimes(form)) return current;
        const dates = await form.locator('.ab-public-calendar-date:not([disabled])').evaluateAll(nodes => nodes.map(node => node.dataset.focus));
        const next = dates.find((date) => date > current && date >= minimum);
        if (!next) { await form.getByRole('button', {name:'Next month'}).click(); await form.locator('.ab-public-calendar-date:not([disabled])').first().click(); }
        else await form.locator('[data-focus="' + next + '"]').click();
    }
    throw Error('Fixture had no available times in the tested date range.');
}
async function fillContact(form, label, address) {
    await heading(form, 'Your contact details');
    await form.getByLabel('Full name', { exact: true }).fill(label);
    await form.getByLabel('Email address', { exact: true }).fill(address);
    await form.getByLabel('I have read the privacy notice.').check();
}
async function checkLayout(form, label) {
    const layout = await form.evaluate((root) => {
        const shell = root.querySelector('.ab-public-shell');
        const { documentElement } = root.ownerDocument;
        return {
            embedded: shell.scrollWidth - shell.clientWidth,
            document: documentElement.scrollWidth - window.innerWidth,
        };
    });
    assert(layout.embedded <= 1 && layout.document <= 1, label + ' overflow: ' + JSON.stringify(layout));
}
async function mobileJourney(browser) {
    const context = await browser.newContext({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });
    try {
        const { page, form } = await open(context, 7);
        assert(await page.evaluate(() => window.innerWidth === 390 && navigator.maxTouchPoints > 0));
        const advance = () => form.getByRole('button', { name: 'Continue', exact: true }).tap();
        const capture = async (name) => {
            await checkLayout(form, 'mobile ' + name);
            await shot(form, 'public-mobile-' + name);
        };
        assert(await form.locator('.ab-public-progress').isVisible());
        await capture('01-service');
        await form.locator('.ab-public-card').first().tap();
        await advance();
        await heading(form, 'Choose a staff member');
        await form.locator('.ab-public-card').first().waitFor();
        await capture('02-staff');
        await form.locator('.ab-public-card').first().tap();
        await advance();
        await selectAvailableDate(form);
        await form.locator('.ab-public-time').last().tap();
        await capture('03-date-time');
        await advance();
        await fillContact(form, customer, 'mobile-' + email);
        await capture('04-contact');
        await form.getByRole('button', { name: 'Continue to review' }).tap();
        await heading(form, 'Review your request');
        await capture('05-review');
        const submitted = page.waitForResponse((res) => bookingURL(res.url()) && res.request().method() === 'POST');
        await form.getByRole('button', { name: 'Submit booking request' }).tap();
        const response = await submitted;
        assert.equal(response.status(), 201, 'Mobile synthetic booking must create a real receipt (HTTP ' + response.status() + ')');
        await heading(form, 'Request received');
        const receipt = await form.innerText();
        assert(!receipt.includes(email) && !receipt.includes(customer));
        await capture('06-receipt');
    } finally {
        await context.close();
    }
}
async function responsiveLayouts(browser) {
    const layouts = [
        { label: 'wide-block-1440', width: 1440, id: 11, wide: true },
        { label: 'wide-shortcode-1920', width: 1920, id: 12, wide: true },
        { label: 'desktop-1440', width: 1440 },
        { label: 'desktop-1920', width: 1920 },
        { label: 'tablet-834', width: 834 },
        { label: 'tablet-768', width: 768 },
        { label: 'mobile-425', width: 425 },
        { label: 'mobile-390', width: 390 },
        { label: 'mobile-320', width: 320 },
        { label: 'narrow-embed-420', width: 1440, embeddedWidth: 420 },
        { label: 'rtl-long-390', width: 390, rtl: true },
        { label: 'zoom-200-percent', width: 1280, zoom: 2 },
    ];
    for (const { label, width, id = 7, wide, embeddedWidth, rtl, zoom } of layouts) {
        const context = await browser.newContext({ viewport: { width, height: 900 } });
        try {
            if (rtl) {
                await context.addInitScript(() => {
                    document.addEventListener('DOMContentLoaded', () => { document.documentElement.dir = 'rtl'; });
                });
                await context.route((url) => /\/appointbridge\/v1\/(services|staff)$/.test(restPath(url)), async (route) => {
                    const response = await route.fetch();
                    const result = await response.json();
                    const title = 'جلسة استشارية متخصصة لمراجعة الخيارات المتاحة ومناقشة تفاصيل الموعد';
                    const items = result.items.map((item) => ({
                        ...item,
                        name: title,
                        ...(item.description && { description: `${title}. ${title}. ${title}.` }),
                    }));
                    await route.fulfill({ response, json: { ...result, items } });
                });
            }
            const { page, form } = await open(context, id);
            if (embeddedWidth) {
                await form.evaluate((root, size) => { root.style.maxInlineSize = size + 'px'; }, embeddedWidth);
                assert(Math.abs((await form.boundingBox()).width - embeddedWidth) <= 1);
            }
            if (zoom) {
                await page.evaluate((factor) => { document.body.style.zoom = String(factor); }, zoom);
            }
            if (rtl) assert.equal(await form.evaluate((root) => getComputedStyle(root).direction), 'rtl');
            const sidebar = await form.locator('.ab-public-sidebar').isVisible();
            const progress = await form.locator('.ab-public-progress').isVisible();
            const shellWidth = await form.locator('.ab-public-shell').evaluate((shell) => shell.clientWidth);
            assert.notEqual(sidebar, progress, label + ' must display one step navigation');
            if (width <= 425 || embeddedWidth) assert(progress, label + ' must use compact progress');
            if (wide) {
                assert(shellWidth >= 1000, label + ' did not exercise a wide embed');
                assert(sidebar, label + ' must use the desktop steps');
                const columns = await form.locator('.ab-public-cards').evaluate((cards) => getComputedStyle(cards).gridTemplateColumns);
                assert.equal(columns.trim().split(/\s+/).length, 2, label + ' service card columns');
            }

            const capture = async (step) => {
                await checkLayout(form, label + ' ' + step);
                await shot(form, label + '-' + step);
            };
            await capture('service');
            await toCalendar(form);
            if (wide) {
                await selectAvailableDate(form);
                await form.locator('.ab-public-time').first().click();
            } else {
                await loadedTimes(form);
            }
            assert.equal(await form.locator('.ab-public-calendar-days th').count(), 7, label + ' weekday columns');
            await capture('calendar');
            console.log('PASS ' + label + ' service and calendar layout, shell ' + shellWidth + 'px');
        } finally {
            await context.close();
        }
    }
}
(async () => {
    const browser = await chromium.launch({ executablePath: process.env.AB_REVIEW_EDGE, headless: true });
    try {
        if (process.argv.includes('--mobile-only')) {
            await mobileJourney(browser);
            console.log('PASS six mobile booking steps and actual HTTP 201 receipt');
            return;
        }
        if (process.argv.includes('--layout-only')) {
            await responsiveLayouts(browser);
            return;
        }
        const context = await browser.newContext({ viewport:{width:1440,height:1000} });
        const main = await open(context, 11);
        const { page, form } = main;
        assert(await form.locator('.ab-public-sidebar').isVisible());
        await shot(form, 'public-01-service');
        await form.locator('.ab-public-card').first().click();
        assert.equal(await form.locator('.ab-public-card').first().getAttribute('aria-pressed'), 'true');
        await shot(form, 'public-01-service-selected');
        await go(form);
        await heading(form, 'Choose a staff member');
        await form.locator('.ab-public-card').first().waitFor();
        await shot(form, 'public-02-staff');
        await form.locator('.ab-public-card').first().click();
        await go(form);
        const chosenDay = await selectAvailableDate(form, 7);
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

        const competitor = await open(context, 12);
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
        const competingSubmission = competitor.page.waitForResponse((response) =>
            bookingURL(response.url()) && response.request().method() === 'POST');
        await other.getByRole('button',{name:'Submit booking request'}).click();
        const rejected = await competingSubmission;
        assert.equal(rejected.status(), 409, 'Competing booking must return HTTP 409');
        assert.equal((await rejected.json()).code, 'appointbridge_slot_unavailable');
        await other.locator('.ab-public-main').getByText('This time is no longer available.',{exact:false}).waitFor();
        await shot(other,'public-slot-conflict');
        const alternate = other.locator('.ab-public-time').first();
        if (!(await loadedTimes(other))) await selectAvailableDate(other);
        await alternate.click();
        await go(other);
        assert.equal(await other.getByLabel('Full name', { exact: true }).inputValue(), 'Sample Competing Visitor');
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
