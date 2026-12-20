import assert from 'node:assert/strict';
import { realpath } from 'node:fs/promises';
import { isAbsolute, join, relative, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const base = new URL(process.env.AB_REST_URL ?? 'about:blank');
const prefix = process.env.AB_RELEASE_FIXTURE_PREFIX ?? '';
const stage = process.env.AB_RELEASE_STAGE;
const lane = process.env.AB_REVIEW_LANE;
const engine = process.env.AB_RELEASE_BROWSER ?? 'chromium';
if (process.env.APPOINTBRIDGE_ALLOW_FIXTURES !== '1' || !process.env.AB_REST_SESSION
    || !['chromium', 'firefox', 'webkit'].includes(engine) || (engine === 'chromium' && !process.env.AB_REVIEW_EDGE)
    || base.protocol !== 'http:' || base.hostname !== '127.0.0.1' || !base.port
    || !/^abrest_[a-f0-9]{12}_$/.test(prefix) || !/^[a-f0-9]{64}$/.test(process.env.AB_RELEASE_SHA256 ?? '')
    || !['fresh', 'block', 'classic'].includes(stage) || !['Floor', 'Current', 'Latest'].includes(lane)) {
    throw new Error('Use the clean production archive WordPress fixture launcher.');
}

const { admin } = JSON.parse(process.env.AB_REST_SESSION);
const root = fileURLToPath(new URL('../../', import.meta.url));
const modulePath = join(root, '.appointbridge-dev/browser-tools/node_modules/playwright-core/index.mjs');
const playwright = await import(pathToFileURL(modulePath).href);
const guard = await fetch(new URL('/__appointbridge_fixture_' + prefix, base), { redirect: 'error' });
assert(guard.ok && (await guard.text()) === prefix, 'The expected disposable WordPress fixture did not respond.');
let gallery;
if (process.env.AB_REVIEW_SCREENSHOTS) {
    const reviews = await realpath(resolve(root, '..', 'appointbridge-internal', 'reviews'));
    gallery = await realpath(process.env.AB_REVIEW_SCREENSHOTS);
    const folder = relative(reviews, gallery);
    assert(folder && !isAbsolute(folder) && !folder.split(/[\\/]/).includes('..'), 'Use an existing private reviews subdirectory.');
}

const browser = await playwright[engine].launch({
    headless: true,
    executablePath: engine === 'chromium' ? process.env.AB_REVIEW_EDGE : undefined,
});
try {
    console.log(`Release browser: ${engine} ${browser.version()}.`);
    const context = await browser.newContext({ viewport: { width: 1440, height: 980 } });
    await context.route('**/*', (route) => new URL(route.request().url()).origin === base.origin ? route.continue() : route.abort());
    const page = await context.newPage();
    page.setDefaultTimeout(18000);
    const mount = page.locator('.appointbridge-booking');
    const publicAssets = '/wp-content/plugins/appointbridge/build/';
    const failedAssets = [];
    const routeName = (value) => {
        const url = new URL(value);
        return url.searchParams.get('rest_route') ?? url.pathname.replace(/^\/wp-json/, '');
    };
    page.on('response', (response) => {
        if (new URL(response.url()).pathname.startsWith(publicAssets) && !response.ok() && response.status() !== 304) failedAssets.push(response.status());
    });

    async function open(target, view = page) {
        const response = await view.goto(new URL(target, base).href);
        assert.equal(response?.status(), 200, 'Expected a successful installed package WordPress page.');
        assert(!new URL(view.url()).pathname.endsWith('/wp-login.php'), 'Disposable admin session did not authenticate.');
    }

    async function shot(locator, label) {
        const suffix = engine === 'chromium' ? '' : `-${engine}`;
        if (gallery) await locator.screenshot({ path: join(gallery, `${lane}-release-${stage}-${label}${suffix}.png`), animations: 'disabled',
            mask: [locator.locator('input:not([type="checkbox"])')], maskColor: '#f1f5f9' });
    }

    async function selectWidth(form, narrow = false) {
        const sizes = await form.evaluate((element, inNarrow) => ({
            view: innerWidth, left: Math.round(element.getBoundingClientRect().left),
            width: element.clientWidth, scroll: element.scrollWidth,
            parent: inNarrow ? Math.round(element.closest('[data-release-narrow]').getBoundingClientRect().width) : null,
            wide: inNarrow ? Math.round(element.closest('.alignwide').getBoundingClientRect().width) : null,
        }), narrow);
        assert(sizes.left >= -1 && sizes.left + sizes.width <= sizes.view + 1 && sizes.scroll <= sizes.width + 1,
            `Booking form escapes its theme layout: ${JSON.stringify(sizes)}.`);
        if (narrow) assert(sizes.width <= 361 && sizes.width <= sizes.parent + 1 && sizes.wide > sizes.parent + 100,
            `The test did not reach a genuinely narrow mount inside a wide container: ${JSON.stringify(sizes)}.`);
        return sizes;
    }

    async function verifyMount(path, count = 1) {
        await open(path);
        assert.equal(await mount.count(), count, 'Wrong number of booking embeds.');
        const ids = await mount.evaluateAll((nodes) => nodes.map((node) => node.id));
        assert.equal(new Set(ids).size, count);
        const forms = await mount.all();
        for (const form of forms) {
            await form.getByRole('heading', { name: 'Choose a service', exact: true }).waitFor();
            await form.locator('.ab-public-card').first().waitFor();
        }
        assert.equal(await page.locator(`script[src*="${publicAssets}public.js"]`).count(), 1);
        assert.equal(await page.locator(`link[href*="${publicAssets}public.css"]`).count(), 1);
        return forms;
    }

    async function verifyNoJavascript() {
        const noJs = await browser.newContext({ javaScriptEnabled: false, viewport: { width: 425, height: 850 } });
        await noJs.route('**/*', (route) => new URL(route.request().url()).origin === base.origin ? route.continue() : route.abort());
        try {
            const view = await noJs.newPage();
            await open('/release-block/', view);
            const form = view.locator('.appointbridge-booking');
            await form.getByText('Online booking requires JavaScript. Enable it or contact the business to book an appointment.', { exact: true }).waitFor();
            assert.equal(await form.getByRole('button').count() + await form.locator('input').count(), 0);
            await shot(form, 'no-javascript-mobile');
        } finally {
            await noJs.close();
        }
    }

    async function acceptAdminSession() {
        for (const raw of [admin.cookie, admin.adminCookie]) {
            const separator = raw.indexOf('=');
            await context.addCookies([{ name: raw.slice(0, separator), value: decodeURIComponent(raw.slice(separator + 1)), url: base.origin }]);
        }
    }

    async function adminGet(route, query = {}) {
        const url = new URL('/index.php', base);
        url.searchParams.set('rest_route', route.startsWith('/wp/v2/') ? route : '/appointbridge/v1' + route);
        for (const [key, value] of Object.entries(query)) url.searchParams.set(key, value);
        const response = await context.request.get(url.href, { headers: { 'X-WP-Nonce': admin.nonce } });
        assert.equal(response.status(), 200);
        return response.json();
    }

    async function verifyEditor() {
        const posts = await adminGet('/wp/v2/pages', { slug: 'release-block', context: 'edit' });
        assert.equal(posts.length, 1);
        let bookingTraffic = 0;
        const countBookingTraffic = (request) => {
            if (routeName(request.url()).startsWith('/appointbridge/v1/')) bookingTraffic++;
        };
        page.on('request', countBookingTraffic);
        await open(`/wp-admin/post.php?post=${posts[0].id}&action=edit`);
        await page.waitForFunction(() => Boolean(window.wp?.blocks?.getBlockType('appointbridge/booking') &&
            window.wp?.data?.select('core/block-editor')?.getBlocks().some((block) => block.name === 'appointbridge/booking')));
        const top = page.getByText('Visitors can request an appointment here.', { exact: false });
        const framed = page.frameLocator('iframe[name="editor-canvas"]').getByText('Visitors can request an appointment here.', { exact: false });
        const preview = await Promise.any([top, framed].map(async (locator) => { await locator.first().waitFor(); return locator.first(); }));
        assert.equal(bookingTraffic, 0, 'Gutenberg’s inert preview called a public booking route.');
        assert.equal(await page.locator(`script[src*="${publicAssets}block.js"]`).count(), 1);
        await shot(preview, 'gutenberg-preview');
        page.off('request', countBookingTraffic);
    }

    async function captureAdministration() {
        await acceptAdminSession();
        await open('/wp-admin/admin.php?page=appointbridge');
        const navigation = page.getByRole('navigation', { name: 'AppointBridge navigation' });
        const screens = [
            ['Overview', 'overview', page.getByRole('region', { name: 'Upcoming appointments' })],
            ['Bookings', 'bookings', page.getByRole('region', { name: 'Appointments table' })],
            ['Services', 'services', page.getByRole('table', { name: 'Services', exact: true })],
            ['Staff & Schedules', 'staff', page.getByRole('table', { name: 'Staff', exact: true })],
            ['Customers', 'customers', page.getByRole('table', { name: 'Customers', exact: true })],
            ['Notifications', 'notifications', page.getByRole('region', { name: 'Notification jobs table' })],
            ['Business Settings', 'settings', page.getByRole('region', { name: 'Booking policy' })],
        ];
        for (const [name, key, ready] of screens) {
            await navigation.getByRole('link', { name, exact: true }).click();
            await ready.waitFor();
            await shot(page.locator('#appointbridge-admin'), `admin-${key}`);
        }
        await context.clearCookies();
    }

    async function requestBooking(form) {
        const step = (title) => form.getByRole('heading', { name: title, exact: true }).waitFor();
        const continueFlow = () => form.getByRole('button', { name: 'Continue', exact: true }).click();
        await form.getByRole('button', { name: /Synthetic Consultation/ }).click();
        await continueFlow();
        await step('Choose a staff member');
        await form.getByRole('button', { name: 'Synthetic Staff', exact: true }).waitFor();
        await shot(form, 'guest-staff');
        await form.getByRole('button', { name: 'Synthetic Staff', exact: true }).click();
        await continueFlow();
        await step('Choose a date and time');
        await page.setViewportSize({ width: 320, height: 760 });
        await selectWidth(form);
        const hitTargets = await form.locator('.ab-public-calendar-date:not([disabled])').evaluateAll((days) => days.map((day) => {
            const rect = day.getBoundingClientRect();
            return [rect.width, rect.height];
        }));
        assert(hitTargets.length > 0 && hitTargets.every(([width, height]) => width >= 24 && height >= 24),
            'The public calendar exposes undersized interactive date targets at 320px.');
        await shot(form, 'calendar-320');
        console.log(`PASS 320px calendar date targets at least ${Math.floor(Math.min(...hitTargets.map(([width]) => width)))} × ${Math.floor(Math.min(...hitTargets.map(([, height]) => height)))} CSS pixels.`);
        const calendar = form.locator('.ab-public-calendar-date[tabindex="0"]');
        await calendar.focus();
        const before = await calendar.getAttribute('data-focus');
        await page.keyboard.press('ArrowRight');
        const after = await calendar.getAttribute('data-focus');
        assert.notEqual(after, before);
        assert(await calendar.evaluate((element) => element === document.activeElement));
        await page.keyboard.press('Enter');
        const times = form.locator('.ab-public-time');
        await times.first().waitFor();
        await times.first().click();
        await page.setViewportSize({ width: 425, height: 850 });
        await continueFlow();
        await step('Your contact details');
        await shot(form, 'guest-contact');
        const recipient = prefix.replace(/_$/, '').replaceAll('_', '-') + '@example.test';
        await form.getByLabel('Full name', { exact: true }).fill('Synthetic Release Visitor');
        await form.getByLabel('Email address', { exact: true }).fill(recipient);
        const review = form.getByRole('button', { name: 'Continue to review', exact: true });
        await form.getByLabel('I have read the privacy notice.').check();
        await review.click();
        await shot(form, 'guest-review');
        let requests = 0;
        const watch = (request) => {
            if (request.method() === 'POST' && routeName(request.url()) === '/appointbridge/v1/bookings') requests++;
        };
        page.on('request', watch);
        const [response] = await Promise.all([
            page.waitForResponse((reply) => reply.request().method() === 'POST' && routeName(reply.url()) === '/appointbridge/v1/bookings'),
            form.getByRole('button', { name: 'Submit booking request', exact: true }).click(),
        ]);
        assert.equal(response.status(), 201);
        assert.equal(requests, 1);
        page.off('request', watch);
        const receipt = await response.json();
        assert.deepEqual(Object.keys(receipt).sort(), ['received_at', 'reference', 'status']);
        assert.equal(receipt.status, 'pending');
        assert.match(receipt.reference, /^[a-fA-F0-9]{32}$/);
        await form.getByText('Pending confirmation', { exact: true }).waitFor();
        assert.equal(await form.locator('.ab-public-reference').innerText(), receipt.reference);
        await shot(form, 'guest-receipt');
        return receipt;
    }

    if (stage === 'fresh') {
        await open('/release-block/');
        const empty = mount.locator('.ab-public-empty');
        await empty.waitFor();
        assert.equal(await empty.innerText(), 'There are no services available to book.');
        assert(await mount.getByRole('button', { name: 'Continue', exact: true }).isDisabled());
        await acceptAdminSession();
        await open('/wp-admin/admin.php?page=appointbridge');
        const navigation = page.getByRole('navigation', { name: 'AppointBridge navigation' });
        for (const label of ['Overview', 'Bookings', 'Services', 'Staff & Schedules', 'Customers', 'Notifications', 'Business Settings']) {
            await navigation.getByRole('link', { name: label, exact: true }).waitFor();
        }
        await shot(page.locator('#appointbridge-admin'), 'clean-admin');
        console.log('PASS installed ZIP clean setup, actual public empty catalog and all seven administration modules.');
    } else {
        await open('/release-unrelated/');
        await page.getByText('Theme boundary control.', { exact: true }).waitFor();
        assert.equal(await mount.count(), 0);
        assert.equal(await page.locator(`[src*="${publicAssets}"], [href*="${publicAssets}"]`).count(), 0);
        const [normal] = await verifyMount('/release-block/');
        const standard = await selectWidth(normal);
        await shot(normal, 'native-block-desktop');
        await verifyMount('/release-shortcode/');
        const [wide] = await verifyMount('/release-wide/');
        const narrow = await selectWidth(wide, true);
        await shot(wide, 'narrow-in-wide');
        await page.setViewportSize({ width: 834, height: 900 });
        const [tabletForm] = await verifyMount('/release-block/');
        const tablet = await selectWidth(tabletForm);
        await shot(tabletForm, 'native-block-tablet');
        await page.setViewportSize({ width: 425, height: 850 });
        const [first, second] = await verifyMount('/release-multiple/', 2);
        const mobile = await selectWidth(first);
        await first.getByRole('button', { name: /Synthetic Consultation/ }).click();
        await first.getByRole('button', { name: 'Continue', exact: true }).click();
        await first.getByRole('heading', { name: 'Choose a staff member', exact: true }).waitFor();
        await second.getByRole('heading', { name: 'Choose a service', exact: true }).waitFor();
        assert(await second.getByRole('button', { name: 'Continue', exact: true }).isDisabled());
        await shot(second, 'second-instance-mobile');
        await verifyNoJavascript();

        if (stage === 'block') {
            const [bookable] = await verifyMount('/release-block/');
            const receipt = await requestBooking(bookable);
            await acceptAdminSession();
            const bookings = await adminGet('/admin/bookings', { reference: receipt.reference });
            assert.deepEqual(bookings.items.map(({ reference, status }) => [reference, status]), [[receipt.reference, 'pending']]);
            await verifyEditor();
            await page.setViewportSize({ width: 1440, height: 980 });
            await captureAdministration();
        }
        console.log(`PASS ${stage} theme package embeds, asset isolation, independent instances and no-JS. Widths ${JSON.stringify({ standard, narrow, tablet, mobile })}.`);
        if (stage === 'block') console.log('PASS packaged guest form wrote one real booking, backend matched receipt, and Gutenberg rendered an inert preview.');
    }
    assert.deepEqual(failedAssets, [], 'An installed AppointBridge asset returned an HTTP error.');
} finally {
    await browser.close();
}
