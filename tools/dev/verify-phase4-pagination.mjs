import assert from 'node:assert/strict';
import { realpath } from 'node:fs/promises';
import { isAbsolute, join, relative, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const base = new URL(process.env.AB_REST_URL ?? 'about:blank');
if (process.env.APPOINTBRIDGE_ALLOW_FIXTURES !== '1' || process.env.AB_PHASE4_PAGINATION !== '1'
    || !process.env.AB_REST_SESSION || !process.env.AB_PAGINATION_SEED
    || base.protocol !== 'http:' || base.hostname !== '127.0.0.1' || !base.port) {
    throw new Error('Use the disposable WordPress pagination fixture launcher.');
}
const { admin, bookings: bookingReader, customers: customerReader, none } = JSON.parse(process.env.AB_REST_SESSION);
const seed = JSON.parse(process.env.AB_PAGINATION_SEED);
assert(seed?.history_count >= 51 && seed?.customers >= 51 && seed?.suppressed_jobs >= 51, 'Expected complete synthetic pagination seed evidence.');
const lane = process.env.AB_REVIEW_LANE;
assert(['Floor', 'Current', 'Latest'].includes(lane), 'Expected a configured fixture lane.');
const root = fileURLToPath(new URL('../../', import.meta.url));
const play = join(root, '.appointbridge-dev', 'browser-tools', 'node_modules', 'playwright-core', 'index.mjs');
const { chromium, request } = await import(pathToFileURL(play).href);
let gallery;
if (process.env.AB_REVIEW_SCREENSHOTS) {
    const reviews = await realpath(resolve(root, '..', 'appointbridge-internal', 'reviews'));
    gallery = await realpath(process.env.AB_REVIEW_SCREENSHOTS);
    const folder = relative(reviews, gallery);
    assert(folder && !isAbsolute(folder) && !folder.split(/[\\/]/).includes('..'), 'Use an existing private reviews subdirectory.');
}

const counts = new Map();
const viewports = [];
const browser = await chromium.launch({ executablePath: process.env.AB_REVIEW_EDGE, headless: true });
try {
    const context = await browser.newContext({ viewport: { width: 1440, height: 980 } });
    for (const raw of [admin.cookie, admin.adminCookie]) {
        const separator = raw.indexOf('=');
        await context.addCookies([{ name: raw.slice(0, separator), value: decodeURIComponent(raw.slice(separator + 1)), url: base.origin }]);
    }
    const page = await context.newPage();
    page.setDefaultTimeout(15000);
    const app = page.locator('#appointbridge-admin');
    const navigate = (label) => () => page.getByRole('navigation', { name: 'AppointBridge navigation' }).getByRole('link', { name: label, exact: true }).click();
    const shot = async (label) => {
        if (gallery) await app.screenshot({ path: join(gallery, `${lane}-pagination-${label}.png`), animations: 'disabled' });
    };

    function routeOf(url) {
        if (url.origin !== base.origin) return '';
        const path = url.searchParams.get('rest_route') ?? url.pathname;
        return path.split('/appointbridge/v1')[1] ?? '';
    }

    async function observe(route, method, action, parameters = {}, expectedStatus = 200) {
        let response;
        try {
            [response] = await Promise.all([
                page.waitForResponse((reply) => routeOf(new URL(reply.url())) === route && reply.request().method() === method, { timeout: 25000 }),
                action(),
            ]);
        } catch (error) {
            throw new Error(`${method} ${route} did not complete in the browser (${Object.keys(parameters).join(', ') || 'initial page'}).`, { cause: error });
        }
        assert.equal(response.status(), expectedStatus, `${method} ${route} returned an unexpected status.`);
        const url = new URL(response.url());
        const query = Object.fromEntries(url.searchParams);
        delete query.rest_route;
        const submitted = method === 'GET' ? query : response.request().postDataJSON();
        assert.deepEqual(submitted, parameters, `${method} ${route} sent an unexpected filter, body or cursor.`);
        if (method !== 'GET') assert.deepEqual(query, {}, `${method} ${route} exposed a request value in the URL.`);
        assert.match(response.headers()['cache-control'] ?? '', /(?:^|[, ])no-store(?:$|[, ])/);
        return response.json();
    }

    async function press(button, keyboard = false) {
        await button.waitFor();
        assert(await button.isEnabled(), 'Expected an enabled pagination control.');
        if (!keyboard) return button.click();
        await button.focus();
        await page.keyboard.press('Shift+Tab');
        await page.keyboard.press('Tab');
        assert(await button.evaluate((element) => element === document.activeElement && element.matches(':focus-visible')),
            'The pagination control was not reachable with visible keyboard focus.');
        await page.keyboard.press('Enter');
    }

    async function responsive(label, width, height) {
        await page.setViewportSize({ width, height });
        const sizes = await app.evaluate((element) => {
            const measure = (node) => ({ right: Math.round(node.getBoundingClientRect().right),
                content: node.scrollWidth, container: node.clientWidth, columns: getComputedStyle(node).gridTemplateColumns,
                overflow: getComputedStyle(node).overflowX });
            const selectors = ['.ab-shell', '.ab-main', '.ab-support-stack', '.ab-card', '.ab-support-toolbar',
                '.ab-support-table', '.ab-booking-table-scroll', '.ab-actions'];
            const parts = Object.fromEntries(selectors.flatMap((selector) => {
                const match = element.querySelector(selector);
                return match ? [[selector, measure(match)]] : [];
            }));
            return { viewport: innerWidth, ...measure(element), parts };
        });
        assert.equal(sizes.viewport, width);
        if (sizes.right > width + 1 || sizes.content > sizes.container + 1) {
            if (gallery) await page.screenshot({ path: join(gallery, `${lane}-overflow-${width}.png`), animations: 'disabled' });
            throw new Error(`${label} overflows the workspace at ${width}px: ${JSON.stringify(sizes)}.`);
        }
        viewports.push({ screen: label, viewport: width, workspace: sizes.container, scroll: sizes.content });
    }

    const eventLabels = { receipt: 'Booking request receipt', confirmation: 'Booking confirmation',
        cancellation: 'Booking cancellation', reschedule: 'Booking rescheduling' };
    const stateLabels = { queued: 'Queued', leased: 'Processing', armed: 'Submitting to transport', suppressed: 'Suppressed',
        accepted: 'Accepted by mail transport', failed: 'Transport failure', ambiguous: 'Outcome unknown', retired: 'Closed without resend' };

    function redacted(items, kind) {
        const privateFields = kind === 'outbox' ? ['recipient', 'recipient_email', 'contact', 'email', 'phone', 'body', 'lease_token']
            : ['contact', 'email', 'phone', 'contact_email', 'contact_phone', 'contact_name', 'email_key'];
        assert(items.every((item) => privateFields.every((field) => !Object.hasOwn(item, field))), `${kind} page exposed private fields.`);
    }

    async function verifyScopedRead(session, route, cursor, status, kind, perPage) {
        const client = await request.newContext({ extraHTTPHeaders: { Cookie: session.cookie, 'X-WP-Nonce': session.nonce } });
        try {
            const url = new URL('/index.php', base);
            url.searchParams.set('rest_route', '/appointbridge/v1' + route);
            url.searchParams.set('cursor', cursor);
            if (perPage !== undefined) url.searchParams.set('per_page', perPage);
            const response = await client.get(url.href);
            assert.equal(response.status(), status, `Scoped ${route} cursor request returned an unexpected status.`);
            if (kind) {
                const data = await response.json();
                assert(data.items.length > 0);
                redacted(data.items, kind);
            }
        } finally {
            await client.dispose();
        }
    }

    function pager({ label, route, region, cells, expected, method = 'GET', parameters = {}, history = false, booking = false, privacy }) {
        const host = page.getByRole('region', { name: region, exact: true });
        const previous = host.getByRole('button', { name: booking ? 'Previous page' : 'Previous', exact: true });
        const next = host.getByRole('button', { name: booking ? 'Next page' : 'Next', exact: true });
        const rows = host.locator('table tbody tr');
        async function load(action, cursor, prior = false) {
            const body = await observe(route, method, action, cursor ? { ...parameters, cursor } : parameters);
            const data = history ? body.history : body;
            assert(Array.isArray(data.items) && data.items.length > 0 && data.items.length <= 25, `${label} returned an invalid page size.`);
            if (privacy) redacted(data.items, privacy);
            if (parameters.status) assert(data.items.every((item) => item.status === parameters.status));
            if (parameters.state) assert(data.items.every((item) => item.state === parameters.state));
            if (parameters.name) assert(data.items.every((item) => item.name.startsWith(parameters.name)));
            if (parameters.active) assert(data.items.every((item) => item.active === (parameters.active === '1')));
            const ids = data.items.map(({ id }) => id);
            assert(ids.every((id) => /^[1-9]\d*$/.test(id)), `${label} returned an invalid cursor key.`);
            assert(ids.every((id, index) => BigInt(id) > BigInt(ids[index - 1] ?? cursor ?? '0')), `${label} is not strictly numerically ordered.`);
            assert.equal(data.next_cursor, data.items.length === 25 && data.next_cursor ? ids.at(-1) : null, `${label} returned an invalid next cursor.`);
            const values = data.items.map(expected);
            await rows.first().waitFor();
            const rowSelector = await host.evaluate((element) => {
                const attribute = element.getAttribute('aria-label') ? 'aria-label' : 'aria-labelledby';
                return `[${attribute}="${CSS.escape(element.getAttribute(attribute))}"] table tbody tr`;
            });
            await page.waitForFunction(({ rowSelector, cells, values }) => {
                const actual = [...document.querySelectorAll(rowSelector)].map((row) => cells.map((cell) => row.querySelector(cell)?.textContent.trim() ?? ''));
                return JSON.stringify(actual) === JSON.stringify(values);
            }, { rowSelector, cells, values });
            if (prior || data.next_cursor) {
                await previous.waitFor();
                assert.equal(await previous.isEnabled(), prior, `${label} Previous state disagrees with cursor history.`);
                assert.equal(await next.isEnabled(), Boolean(data.next_cursor), `${label} Next state disagrees with server cursor.`);
            } else {
                assert.equal(await previous.count() + await next.count(), 0, `${label} exposed a control for an only page.`);
            }
            return { ...data, ids, cursor };
        }

        async function traverse(action, { min = 51, total, capture, keyboard = false } = {}) {
            const checkFocus = async () => assert(await host.evaluate((element, bookingFocus) => {
                const active = document.activeElement;
                return bookingFocus ? element.contains(active) && active.id === 'ab-booking-results-heading'
                    : active === element && element.matches('[data-pagination-region]');
            }, booking), `${label} lost keyboard focus after paging.`);
            const first = await load(action);
            if (capture) await shot(`${capture}-first`);
            const pages = [first];
            while (pages.at(-1).next_cursor) {
                assert(pages.length < 15, `${label} did not terminate its cursor chain.`);
                const following = await load(() => press(next, keyboard), pages.at(-1).next_cursor, true);
                pages.push(following);
                if (keyboard) await checkFocus();
                if (capture && pages.length === 2) await shot(`${capture}-middle`);
            }
            if (capture) await shot(`${capture}-last`);
            const all = pages.flatMap(({ ids }) => ids);
            assert(pages.length >= 3 && all.length >= min && all.length === new Set(all).size, `${label} did not return three disjoint pages.`);
            if (total !== undefined) assert.equal(all.length, total, `${label} returned a different total than the seed.`);
            for (const expected of pages.slice(0, -1).reverse()) {
                const actual = await load(() => press(previous, keyboard), expected.cursor, Boolean(expected.cursor));
                assert.deepEqual(actual.ids, expected.ids, `${label} Previous returned a different page.`);
                if (keyboard) await checkFocus();
            }
            counts.set(label, { total: all.length, page_sizes: pages.map((item) => item.ids.length) });
            return { first, next, load };
        }
        return { traverse, load, next };
    }

    const open = async () => {
        const response = await page.goto(new URL('/wp-admin/admin.php?page=appointbridge#bookings', base).href);
        assert.equal(response?.status(), 200);
        assert(!new URL(page.url()).pathname.endsWith('/wp-login.php'), 'Disposable admin authentication failed.');
    };
    const bookingConfig = { route: '/admin/bookings', region: 'Appointments', booking: true, privacy: 'booking',
        cells: ['td:first-child span'], expected: (booking) => [booking.reference ?? '—'] };
    const bookingPager = pager({ ...bookingConfig, label: 'Bookings' });
    const bookings = await bookingPager.traverse(open, { min: seed.bookings, capture: 'desktop-bookings' });
    await responsive('Bookings', 1440, 980);
    await responsive('Bookings', 834, 1000);
    await bookings.load(() => press(bookings.next, true), bookings.first.next_cursor, true);
    assert(await page.getByRole('heading', { name: 'Appointments', exact: true }).evaluate((heading) => heading === document.activeElement));
    await shot('tablet-bookings-middle');
    await page.getByLabel('Booking status').selectOption('completed');
    const completedBookings = pager({ ...bookingConfig, label: 'Completed bookings', parameters: { status: 'completed' } });
    const completed = await completedBookings.traverse(() => page.getByRole('button', { name: 'Apply filters' }).click(), { min: 70 });
    assert(completed.first.items.every((booking) => booking.status === 'completed'));
    await completed.load(() => press(completed.next), completed.first.next_cursor, true);
    const cleared = await bookingPager.load(() => page.getByRole('button', { name: 'Clear filters' }).click());
    assert.deepEqual(cleared.ids, bookings.first.ids);
    await verifyScopedRead(bookingReader, bookingConfig.route, bookings.first.next_cursor, 200, 'booking');
    await verifyScopedRead(customerReader, bookingConfig.route, bookings.first.next_cursor, 403);
    await verifyScopedRead(none, bookingConfig.route, bookings.first.next_cursor, 403);

    const serviceOptions = await observe('/services', 'GET', () => page.getByRole('button', { name: 'New booking', exact: true }).click(), { per_page: '50' });
    assert.equal(serviceOptions.items.length, 50);
    assert.equal(serviceOptions.next_cursor, serviceOptions.items.at(-1).id);
    const drawer = page.getByRole('dialog', { name: 'New booking' });
    const selection = drawer.getByRole('combobox', { name: 'Service', exact: true });
    async function checkOptions(items) {
        const ids = items.map(({ id }) => id);
        assert(ids.every((id, index) => BigInt(id) > BigInt(ids[index - 1] ?? '0')));
        const options = await selection.locator('option[value]:not([value=""])').evaluateAll((elements) => elements.map((element) => element.value));
        assert.deepEqual(options, ids, 'The booking service picker did not append unique ordered options.');
    }
    await selection.locator('option[value]:not([value=""])').first().waitFor({ state: 'attached' });
    await checkOptions(serviceOptions.items);
    const more = drawer.getByRole('button', { name: 'Load more options' });
    const nextServices = await observe('/services', 'GET', () => press(more, true), { per_page: '50', cursor: serviceOptions.next_cursor });
    assert.equal(nextServices.next_cursor, null);
    await more.waitFor({ state: 'hidden' });
    await selection.locator(`option[value="${nextServices.items.at(-1).id}"]`).waitFor({ state: 'attached' });
    await checkOptions([...serviceOptions.items, ...nextServices.items]);
    assert(await selection.evaluate((element) => element === document.activeElement), 'The booking picker lost keyboard focus after loading more options.');
    await drawer.getByRole('button', { name: 'Close', exact: true }).click();

    for (const [section, key, region, nameSelector, stateSelector] of [
        ['Services', 'services', 'Service catalog', 'th strong', 'td:nth-of-type(3)'],
        ['Staff & Schedules', 'staff', 'Staff directory', 'th', 'td:nth-of-type(2)'],
    ]) {
        const config = { route: `/admin/${key}`, region, cells: [nameSelector, stateSelector],
            expected: (record) => [record.name, record.active ? 'Active' : 'Inactive'] };
        const catalog = pager({ ...config, label: section });
        const initial = await catalog.traverse(navigate(section), { min: seed[key], keyboard: true });
        const middle = await initial.load(() => press(initial.next, true), initial.first.next_cursor, true);
        if (key === 'services') {
            const service = middle.items.find(({ name }) => name.startsWith('Pagination Service'));
            assert(service, 'Expected an editable synthetic service on page two.');
            const newName = `${service.name} Updated`;
            const editor = page.getByRole('region', { name: 'Edit service', exact: true });
            const edit = (name) => page.getByRole('button', { name: `Edit service: ${name}`, exact: true }).click();
            async function rename(name) {
                await editor.getByLabel('Service name').fill(name);
                const saved = await initial.load(() => observe(`/admin/services/${service.id}`, 'PATCH',
                    () => editor.getByRole('button', { name: 'Save service', exact: true }).click(), { name }), middle.cursor, true);
                assert.deepEqual(saved.ids, middle.ids, 'A catalog mutation changed the later page cursor or order.');
                assert.equal(saved.items.find(({ id }) => id === service.id)?.name, name);
                await editor.waitFor({ state: 'hidden' });
            }
            await edit(service.name);
            await rename(newName);
            await shot('tablet-services-edited-middle');
            await edit(newName);
            await rename(service.name);
        } else {
            const assigned = page.getByRole('group', { name: 'Assigned services', exact: true });
            const choices = assigned.getByRole('checkbox');
            const firstPage = await observe('/admin/services', 'GET', () => page.getByRole('button', { name: 'Add staff member' }).click());
            assert.equal(firstPage.items.length, 25);
            const first = choices.first();
            await first.check();
            await assigned.getByText('1 selected across all pages', { exact: true }).waitFor();
            const secondPage = await observe('/admin/services', 'GET', () => press(assigned.getByRole('button', { name: 'Next', exact: true }), true),
                { cursor: firstPage.next_cursor });
            assert(secondPage.items.every(({ id }) => BigInt(id) > BigInt(firstPage.next_cursor)));
            assert(await assigned.evaluate((element) => element === document.activeElement), 'Staff assignments lost keyboard focus after paging.');
            const second = assigned.getByRole('checkbox', { name: secondPage.items[0].name, exact: true });
            await second.check();
            await assigned.getByText('2 selected across all pages', { exact: true }).waitFor();
            await observe('/admin/services', 'GET', () => press(assigned.getByRole('button', { name: 'Previous', exact: true }), true));
            assert(await assigned.getByRole('checkbox', { name: firstPage.items[0].name, exact: true }).isChecked());
            await assigned.getByText('2 selected across all pages', { exact: true }).waitFor();
            await page.getByRole('region', { name: 'New staff member' }).getByRole('button', { name: 'Cancel', exact: true }).click();
        }
        const status = page.getByRole('region', { name: region, exact: true }).getByRole('combobox', { name: /Status/ });
        const active = await pager({ ...config, label: `${section} active`, parameters: { active: '1' } })
            .traverse(() => status.selectOption('1'), { min: seed[`active_${key}`] });
        await active.load(() => press(active.next), active.first.next_cursor, true);
        const all = await catalog.load(() => status.selectOption(''));
        assert.deepEqual(all.ids, initial.first.ids);
    }

    const customerConfig = { region: 'Customer directory', cells: ['th', 'td:first-of-type'], expected: ({ name, email }) => [name, email] };
    const customerPager = pager({ ...customerConfig, route: '/admin/customers', label: 'Customers' });
    const customers = await customerPager.traverse(navigate('Customers'), { min: seed.customers });
    await verifyScopedRead(bookingReader, '/admin/customers', customers.first.next_cursor, 403);
    await verifyScopedRead(none, '/admin/customers', customers.first.next_cursor, 403);
    await responsive('Customers', 425, 850);
    await customers.load(() => press(customers.next, true), customers.first.next_cursor, true);
    await shot('mobile-customers-middle');
    const prefix = page.getByLabel('Customer name');
    await prefix.fill('Pagination');
    const searchConfig = { ...customerConfig, route: '/admin/customers/search', method: 'POST' };
    const byName = await pager({ ...searchConfig, label: 'Customer name search', parameters: { name: 'Pagination' } })
        .traverse(() => page.getByRole('button', { name: 'Search customers' }).click(), { total: seed.customers, keyboard: true });
    assert(byName.first.items.every(({ name }) => name.startsWith('Pagination')));
    await byName.load(() => press(byName.next, true), byName.first.next_cursor, true);
    await page.getByLabel('Search by').selectOption('email');
    const email = seed.history_customer_email;
    await page.getByLabel('Customer email').fill(email);
    const found = await pager({ ...searchConfig, label: 'Exact email search', parameters: { email } })
        .load(() => page.getByRole('button', { name: 'Search customers' }).click());
    assert.equal(found.items.length, 1);
    assert.equal(found.items[0].email, email);
    assert.equal(found.ids[0], seed.history_customer_id);

    const profileRoute = `/admin/customers/${found.ids[0]}`;
    const history = pager({ label: 'Customer history', route: profileRoute, region: 'Customer profile',
        history: true, privacy: 'history', cells: ['th small:last-child'], expected: (booking) => [booking.reference ?? booking.staff_name] });
    const profile = page.getByRole('button', { name: `View customer: ${seed.history_customer_name}`, exact: true });
    const historyPages = await history.traverse(() => profile.click(), { total: seed.history_count, keyboard: true, capture: 'mobile-history' });
    await responsive('Customer history', 425, 850);
    await verifyScopedRead(bookingReader, profileRoute, historyPages.first.next_cursor, 403);
    await page.getByRole('button', { name: 'Close profile' }).click();
    const reset = await customerPager.load(() => page.getByRole('button', { name: 'Clear search' }).click());
    assert.deepEqual(reset.ids, customers.first.ids);
    const absentEmail = 'pagination-no-match@example.test';
    await page.getByLabel('Customer email').fill(absentEmail);
    const empty = await observe('/admin/customers/search', 'POST', () => page.getByRole('button', { name: 'Search customers' }).click(), { email: absentEmail });
    assert.deepEqual(empty, { items: [], next_cursor: null });
    const directory = page.getByRole('region', { name: 'Customer directory' });
    await directory.getByText('No customers match this view.', { exact: true }).waitFor();
    assert.equal(await directory.getByRole('button', { name: /^(Previous|Next)$/ }).count(), 0);

    const notificationConfig = { route: '/admin/notifications', region: 'Notification activity', privacy: 'outbox',
        cells: ['td:first-child', 'td:nth-child(2)'], expected: (job) => [
            eventLabels[job.event] + `Booking ${job.booking_id}`,
            stateLabels[job.state] + (job.next_attempt_utc ? `Due ${job.next_attempt_utc.replace('T', ' ').replace(/Z$/, ' UTC')}` : ''),
        ] };
    const notificationPager = pager({ ...notificationConfig, label: 'Notifications' });
    const notifications = await notificationPager.traverse(navigate('Notifications'), { min: seed.notification_jobs, keyboard: true });
    await responsive('Notifications', 425, 850);
    await verifyScopedRead(bookingReader, notificationConfig.route, notifications.first.next_cursor, 200, 'outbox');
    await verifyScopedRead(customerReader, notificationConfig.route, notifications.first.next_cursor, 403);
    for (const [route, cursor] of [[bookingConfig.route, bookings.first.next_cursor],
        [profileRoute, historyPages.first.next_cursor], [notificationConfig.route, notifications.first.next_cursor]]) {
        for (const invalid of ['0', '51']) await verifyScopedRead(admin, route, cursor, 400, undefined, invalid);
    }
    await notifications.load(() => press(notifications.next, true), notifications.first.next_cursor, true);
    await shot('mobile-notifications-middle');
    const state = page.getByLabel('Notification status');
    const suppressed = pager({ ...notificationConfig, label: 'Suppressed notifications', parameters: { state: 'suppressed' } });
    const filtered = await suppressed.traverse(() => state.selectOption('suppressed'), { min: seed.suppressed_jobs });
    assert(filtered.first.items.every((job) => job.state === 'suppressed'));
    await filtered.load(() => press(filtered.next), filtered.first.next_cursor, true);
    const allJobs = await notificationPager.load(() => state.selectOption(''));
    assert.deepEqual(allJobs.ids, notifications.first.ids);

    console.log(`PASS ${lane} real pagination and controls at 1440/834/425px: ${JSON.stringify(Object.fromEntries(counts))}.`);
    console.log('PASS customer no-match result and invalid admin page-size bounds for bookings, history, and notifications.');
    console.log('PASS booking service picker appends disjoint options, staff draft assignments survive paging, and later-page catalog save preserves cursor and order.');

    async function readSettings() {
        const url = new URL('/index.php', base);
        url.searchParams.set('rest_route', '/appointbridge/v1/admin/settings');
        const response = await context.request.get(url.href, { headers: { 'X-WP-Nonce': admin.nonce } });
        assert.equal(response.status(), 200);
        return response.json();
    }

    await responsive('Notification preferences', 834, 1000);
    const preferences = page.getByRole('region', { name: 'Notification preferences' });
    const receipt = preferences.getByLabel('Booking request receipt');
    const wasEnabled = await receipt.isChecked();
    const originalMask = (await readSettings()).mail_template_mask;
    assert.equal(wasEnabled, Boolean(originalMask & 1));
    const desired = Number(originalMask) ^ 1;
    await receipt.setChecked(!wasEnabled);
    const save = preferences.getByRole('button', { name: 'Save notification preferences' });
    const changed = await observe('/admin/settings', 'PATCH', () => save.click(), { mail_template_mask: desired });
    assert.equal(changed.mail_template_mask, desired);
    await preferences.getByText('Changes saved.', { exact: true }).waitFor();
    await page.reload();
    await receipt.waitFor();
    const persisted = await readSettings();
    assert.equal(persisted.mail_template_mask, desired);
    assert.equal(await receipt.isChecked(), !wasEnabled);
    await receipt.setChecked(wasEnabled);
    await observe('/admin/settings', 'PATCH', () => save.click(), { mail_template_mask: originalMask });
    assert.equal((await readSettings()).mail_template_mask, originalMask);

    const policy = page.getByRole('region', { name: 'Booking policy' });
    await navigate('Business Settings')();
    const retention = policy.getByLabel('Retention period (days)');
    await retention.waitFor();
    const original = await readSettings();
    await responsive('Business settings', 834, 1000);
    const savePolicy = policy.getByRole('button', { name: 'Save booking policy' });
    const alternative = original.retention_days === 365 ? 366 : 365;
    await retention.fill('0');
    assert(await savePolicy.isDisabled(), 'Retention form allowed a below-minimum value.');
    await retention.fill('3651');
    assert(await savePolicy.isDisabled(), 'Retention form allowed an above-maximum value.');
    await retention.fill(String(alternative));
    const policySaved = await observe('/admin/settings', 'PATCH', () => savePolicy.click(), { retention_days: alternative });
    assert.equal(policySaved.retention_days, alternative);
    await policy.getByText('Changes saved.', { exact: true }).waitFor();
    await page.reload();
    await retention.waitFor();
    const readBack = await readSettings();
    assert.equal(readBack.retention_days, alternative);
    assert.equal(await retention.inputValue(), String(alternative));
    await retention.fill(String(original.retention_days));
    await observe('/admin/settings', 'PATCH', () => savePolicy.click(), { retention_days: original.retention_days });
    assert.equal((await readSettings()).retention_days, original.retention_days);
    await shot('tablet-retention');
    console.log(`PASS responsive workspace widths: ${JSON.stringify(viewports)}.`);
    console.log('PASS admin UI notification preferences and retention bounds persisted through reload and were restored.');
} finally {
    await browser.close();
}
