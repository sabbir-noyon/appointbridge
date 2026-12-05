import { ApiError, createApi, intentKey, t } from '../shared/api';
import { button, calendar, changeMonth, element, formatDate, formatNumber, monthStart } from './calendar';

interface Page<T> { items: T[]; next_cursor: string | null }
interface Staff { id: string; name: string }
interface Service extends Staff { description: string; duration_minutes: number; display_price: string | null }
interface Slot { start_utc: string; end_utc: string; local_label: string; offset_seconds: number }
interface Availability { zone: string; date: string; privacy_notice_version: number; slots: Slot[] }
interface Context {
    zone: string;
    today: string;
    last_date: string;
    notice_minutes: number;
    privacy_notice_version: number;
    privacy_url: string | null;
}
interface Contact { name: string; email: string; phone: string }
interface Intent {
    key: string;
    body: Contact & {
        service_id: string;
        staff_id: string;
        start_utc: string;
        privacy_acknowledged: true;
        privacy_notice_version: number;
        honeypot: string;
    };
}
interface Receipt { reference: string; received_at: string; status: 'pending' }
interface Issue { text: string; retry?: () => void; retryAt?: number }

const steps = [t('Service'), t('Staff'), t('Date and time'), t('Contact'), t('Review'), t('Receipt')];
const titles = [
    t('Choose a service'), t('Choose a staff member'), t('Choose a date and time'),
    t('Your contact details'), t('Review your request'), t('Request received'),
];
let mountCount = 0;

function duration(minutes: number): string {
    return t('%s minutes').replace('%s', formatNumber(minutes));
}

function isService(item: Staff | Service): item is Service {
    return 'duration_minutes' in item;
}

function offsetLabel(seconds: number): string {
    const minutes = Math.abs(seconds) / 60;
    const hours = String(Math.floor(minutes / 60)).padStart(2, '0');
    return `UTC${seconds < 0 ? '−' : '+'}${hours}:${String(minutes % 60).padStart(2, '0')}`;
}

function slotTime(slot: Slot): string {
    return formatDate(`2000-01-01T${slot.local_label}:00Z`, { timeStyle: 'short', timeZone: 'UTC' });
}

function privacyLink(value: string | null): string | null {
    if (value === null) return null;
    try {
        const url = new URL(value, window.location.href);
        return ['http:', 'https:'].includes(url.protocol) && url.origin === window.location.origin ? url.href : null;
    } catch {
        return null;
    }
}

function failureReason(error: unknown): string {
    return error instanceof ApiError ? error.code.replace(/^appointbridge_/, '') : 'connection_error';
}

function errorMessage(error: unknown): string {
    switch (failureReason(error)) {
        case 'rate_limited': return t('Too many requests. Please wait before trying again.');
        case 'maintenance': return t('Booking is temporarily unavailable for maintenance.');
        case 'invalid_input': return t('Check your details and try again.');
        case 'connection_error': return t('The connection was interrupted. Please try again.');
        default: return t('Booking is temporarily unavailable. Please try again.');
    }
}

function verifiedReceipt(receipt: Receipt): boolean {
    return typeof receipt.reference === 'string' && /^[a-f0-9]{32}$/i.test(receipt.reference)
        && typeof receipt.received_at === 'string' && Number.isFinite(Date.parse(receipt.received_at))
        && receipt.status === 'pending';
}

class BookingWizard {
    private readonly api: ReturnType<typeof createApi>;
    private readonly id = `ab-public-${++mountCount}`;
    private readonly live = element('p', 'ab-public-sr-only');
    private readonly shell = element('div', 'ab-public-shell');
    private step = 0;
    private context: Context | null = null;
    private services: Page<Service> = { items: [], next_cursor: null };
    private staffPage: Page<Staff> = { items: [], next_cursor: null };
    private service: Service | null = null;
    private staff: Staff | null = null;
    private day = '';
    private month = '';
    private focusedDay = '';
    private slots: Slot[] = [];
    private slot: Slot | null = null;
    private contact: Contact = { name: '', email: '', phone: '' };
    private fieldErrors: Partial<Record<keyof Contact | 'privacy', string>> = {};
    private acknowledgedVersion: number | null = null;
    private honeypot = '';
    private receipt: Receipt | null = null;
    private intent: Intent | null = null;
    private submitting = false;
    private uncertain = false;
    private replacementBlocked = false;
    private reader: AbortController | null = null;
    private issue: Issue | null = null;
    private notice = '';
    private retryTimer: number | undefined;
    private submitAfter = 0;

    constructor(private readonly root: HTMLElement, apiRoot: string) {
        this.api = createApi({ root: apiRoot });
        this.live.setAttribute('role', 'status');
        this.live.setAttribute('aria-atomic', 'true');
        this.root.replaceChildren(this.shell, this.live);
        this.root.classList.add('ab-public-mounted');
        this.loadInitial();
    }

    private loadInitial(): void {
        void this.read(
            (signal) => Promise.all([
                this.api<Context>('/booking-context', { signal }),
                this.api<Page<Service>>('/services', { signal }),
            ]),
            ([context, services]) => {
                this.applyContext(context);
                this.services = services;
                this.announce(services.items.length ? t('Services loaded.') : t('There are no services available to book.'));
            },
        );
    }

    private applyContext(context: Context): void {
        const next = { ...context, privacy_url: privacyLink(context.privacy_url) };
        if (this.context?.privacy_notice_version !== next.privacy_notice_version || this.context?.privacy_url !== next.privacy_url) {
            this.acknowledgedVersion = null;
        }
        if (this.context?.zone !== next.zone) this.slot = null;
        this.context = next;
        if (!this.day || this.day < next.today || this.day > next.last_date) {
            this.day = next.today;
            this.focusedDay = next.today;
            this.month = monthStart(next.today);
            this.slot = null;
        }
    }

    private async read<T>(load: (signal: AbortSignal) => Promise<T>, apply: (value: T) => void): Promise<void> {
        this.cancelRead();
        const controller = new AbortController();
        this.reader = controller;
        this.issue = null;
        this.announce(t('Loading.'));
        this.render();
        try {
            const value = await load(controller.signal);
            if (this.reader !== controller) return;
            apply(value);
            this.reader = null;
            this.render();
        } catch (error) {
            if (this.reader !== controller) return;
            controller.abort();
            this.reader = null;
            this.setIssue(errorMessage(error), error, () => void this.read(load, apply));
            this.render();
        }
    }

    private cancelRead(): void {
        this.reader?.abort();
        this.reader = null;
    }

    private announce(text: string): void {
        this.live.textContent = text;
    }

    private setIssue(text: string, error?: unknown, retry?: () => void): void {
        window.clearTimeout(this.retryTimer);
        const seconds = error instanceof ApiError ? (error.retryAfter ?? 0) : 0;
        this.issue = { text, retry, retryAt: seconds > 0 ? Date.now() + seconds * 1000 : undefined };
        if (seconds > 0) this.retryTimer = window.setTimeout(() => this.render(), seconds * 1000 + 30);
        this.announce(text);
    }

    private navigate(step: number, notice = ''): void {
        if (this.submitting || this.uncertain || this.replacementBlocked || step < 0 || step > 5) return;
        this.cancelRead();
        this.issue = null;
        this.notice = notice;
        this.fieldErrors = {};
        this.step = step;
        if (step < 4) this.intent = null;
        this.render('heading');
        if (step === 1 && this.staffPage.items.length === 0) this.loadStaff();
        if (step === 2) this.loadSlots();
    }

    private chooseService(service: Service): void {
        if (this.service?.id !== service.id) {
            this.service = service;
            this.staff = null;
            this.staffPage = { items: [], next_cursor: null };
            this.slots = [];
            this.slot = null;
        }
        this.render(`service-${service.id}`);
    }

    private chooseStaff(staff: Staff): void {
        if (this.staff?.id !== staff.id) {
            this.staff = staff;
            this.slots = [];
            this.slot = null;
        }
        this.render(`staff-${staff.id}`);
    }

    private loadServices(cursor: string): void {
        void this.read(
            (signal) => this.api<Page<Service>>('/services', { query: { cursor }, signal }),
            (page) => {
                this.services = { items: [...this.services.items, ...page.items], next_cursor: page.next_cursor };
                this.announce(t('More services loaded.'));
            },
        );
    }

    private loadStaff(cursor?: string): void {
        const serviceId = this.service?.id;
        if (!serviceId) return;
        void this.read(
            (signal) => this.api<Page<Staff>>('/staff', { query: { service_id: serviceId, cursor }, signal }),
            (page) => {
                this.staffPage = { items: cursor ? [...this.staffPage.items, ...page.items] : page.items, next_cursor: page.next_cursor };
                this.announce(page.items.length ? t('Staff loaded.') : t('There are no staff members available for this service.'));
            },
        );
    }

    private chooseDay(date: string): void {
        if (date !== this.day) {
            this.day = date;
            this.slot = null;
        }
        this.notice = '';
        this.focusedDay = date;
        this.render(`day-${date}`);
        this.loadSlots();
    }

    private loadSlots(refreshContext = false): void {
        const current = this.context;
        const service = this.service?.id;
        const staff = this.staff?.id;
        if (!current || !service || !staff) return;
        const previousStart = this.slot?.start_utc;
        this.slot = null;
        this.slots = [];
        const selectedDate = this.day;
        const getSlots = (date: string, signal: AbortSignal) =>
            this.api<Availability>('/availability', { query: { service_id: service, staff_id: staff, date }, signal });
        void this.read(
            async (signal) => {
                let context = refreshContext ? await this.api<Context>('/booking-context', { signal }) : current;
                const date = selectedDate < context.today || selectedDate > context.last_date ? context.today : selectedDate;
                const available = await getSlots(date, signal);
                if (available.privacy_notice_version !== context.privacy_notice_version || available.zone !== context.zone) {
                    context = await this.api<Context>('/booking-context', { signal });
                }
                return { context, available, date };
            },
            ({ context, available, date }) => {
                const noticeChanged = this.context?.privacy_notice_version !== context.privacy_notice_version;
                this.applyContext(context);
                if (date !== this.day || available.zone !== context.zone || available.privacy_notice_version !== context.privacy_notice_version) {
                    this.slot = null;
                    this.setIssue(t('Booking rules changed. Refresh the available times.'), undefined, () => this.loadSlots(true));
                    return;
                }
                if (noticeChanged) this.notice = t('The privacy notice changed. Review and acknowledge the current notice before submitting.');
                this.slots = available.slots;
                if (current.zone === context.zone) {
                    this.slot = this.slots.find((candidate) => candidate.start_utc === previousStart) ?? null;
                }
                this.announce(this.slots.length ? t('Available times loaded.') : t('There are no available times on this date.'));
            },
        );
    }

    private render(focus?: string): void {
        const active = document.activeElement;
        const previous = active instanceof HTMLElement && this.root.contains(active) ? active.dataset.focus : undefined;
        this.shell.setAttribute('aria-busy', String(this.reader !== null || this.submitting));
        const main = element('section', 'ab-public-main');
        const heading = element('h2', 'ab-public-heading', titles[this.step]);
        heading.id = `${this.id}-heading`;
        heading.tabIndex = -1;
        heading.dataset.focus = 'heading';
        main.setAttribute('aria-labelledby', heading.id);
        main.append(this.mobileProgress());
        if (this.step === 5 && this.receipt) {
            const receiptHeading = element('div', 'ab-public-receipt-heading');
            const mark = element('span', 'ab-public-receipt-mark', '✓');
            mark.setAttribute('aria-hidden', 'true');
            receiptHeading.append(mark, heading);
            main.append(receiptHeading);
        } else {
            main.append(heading);
        }
        if (this.notice) main.append(element('p', 'ab-public-feedback ab-public-info', this.notice));
        if (this.issue) main.append(this.renderIssue(this.issue));
        if (!this.context) {
            if (this.reader) main.append(element('p', 'ab-public-loading', t('Loading booking options…')));
        } else if (!this.context.privacy_url && this.step !== 5 && !this.uncertain) {
            const unavailable = element('div', 'ab-public-empty');
            unavailable.append(
                element('p', '', t('Online booking is unavailable until the business publishes its privacy notice. Please contact the business for help.')),
                button(t('Refresh booking options'), () => this.loadInitial()),
            );
            main.append(unavailable);
        } else {
            main.append(this.renderStep());
        }
        this.shell.replaceChildren(this.renderSidebar(), main);
        this.focus(focus ?? previous);
    }

    private focus(target?: string): void {
        if (!target) return;
        const nodes = this.shell.querySelectorAll<HTMLElement>('[data-focus]');
        for (const node of nodes) {
            if (node.dataset.focus === target && !(node instanceof HTMLButtonElement && node.disabled)) {
                node.focus({ preventScroll: true });
                return;
            }
        }
        for (const node of nodes) {
            if (node.dataset.focus === 'heading') { node.focus({ preventScroll: true }); break; }
        }
    }

    private mobileProgress(): HTMLElement {
        const progress = element('div', 'ab-public-progress');
        const message = t('Step %1$s of %2$s').replace('%1$s', formatNumber(this.step + 1)).replace('%2$s', formatNumber(steps.length));
        const label = element('span', 'ab-public-progress-meta', `${message} · ${steps[this.step]}`);
        const bar = element('div', 'ab-public-progress-bar');
        bar.setAttribute('aria-hidden', 'true');
        steps.forEach((_, index) => bar.append(element('span', index <= this.step ? 'is-current' : '')));
        progress.append(label, bar);
        return progress;
    }

    private renderSidebar(): HTMLElement {
        const aside = element('aside', 'ab-public-sidebar');
        aside.append(element('p', 'ab-public-sidebar-title', t('Book an appointment')));
        const nav = element('nav', 'ab-public-step-nav');
        nav.setAttribute('aria-label', t('Booking progress'));
        const list = element('ol');
        steps.forEach((step, index) => {
            const item = element('li');
            const completed = index < this.step;
            const content = completed && this.step < 5 && !this.uncertain && !this.submitting && !this.replacementBlocked
                ? button('', () => this.navigate(index), 'ab-public-step ab-public-step-link')
                : element('span', 'ab-public-step');
            const marker = element('span', 'ab-public-step-number', completed ? '✓' : formatNumber(index + 1));
            marker.setAttribute('aria-hidden', 'true');
            if (index === this.step) content.setAttribute('aria-current', 'step');
            if (completed) {
                content.classList.add('is-complete');
                content.append(element('span', 'ab-public-sr-only', t('Completed')));
            }
            content.append(marker, element('span', '', step));
            item.append(content);
            list.append(item);
        });
        nav.append(list);
        aside.append(nav);
        if (this.service && this.step > 0 && this.step < 5) {
            const summary = element('div', 'ab-public-aside-summary');
            summary.append(element('strong', '', t('Your appointment')), element('p', '', this.service.name));
            if (this.staff) summary.append(element('p', '', this.staff.name));
            if (this.slot) summary.append(element('p', '', this.appointmentTime()));
            aside.append(summary);
        }
        return aside;
    }

    private renderIssue(issue: Issue): HTMLElement {
        const panel = element('div', 'ab-public-feedback ab-public-error');
        panel.append(element('p', '', issue.text));
        if (issue.retry) {
            const action = button(this.uncertain ? t('Retry the same request') : t('Try again'), issue.retry);
            action.dataset.focus = 'retry';
            action.disabled = this.submitting || Date.now() < (issue.retryAt ?? 0);
            panel.append(action);
        }
        return panel;
    }

    private renderStep(): HTMLElement {
        switch (this.step) {
            case 0: return this.renderChoices(this.services, this.service, 'service');
            case 1: return this.renderChoices(this.staffPage, this.staff, 'staff');
            case 2: return this.renderDates();
            case 3: return this.renderContact();
            case 4: return this.renderReview();
            default: return this.renderReceipt();
        }
    }

    private renderChoices(page: Page<Service> | Page<Staff>, selected: Staff | null, kind: 'service' | 'staff'): HTMLElement {
        const content = element('div', 'ab-public-content');
        const list = element('div', 'ab-public-cards');
        if (this.reader) content.append(element('p', 'ab-public-loading', t('Loading booking options…')));
        if (!page.items.length && !this.reader && !this.issue) {
            content.append(element('p', 'ab-public-empty', kind === 'service'
                ? t('There are no services available to book.')
                : t('No staff members are available for this service. Choose another service.')));
        }
        page.items.forEach((item) => {
            const showService = isService(item);
            const card = button('', () => showService ? this.chooseService(item) : this.chooseStaff(item), 'ab-public-card');
            const chosen = selected?.id === item.id;
            card.dataset.focus = `${kind}-${item.id}`;
            card.setAttribute('aria-pressed', String(chosen));
            const label = element('span', 'ab-public-card-heading');
            const icon = element('span', `ab-public-card-icon is-${kind}`);
            icon.setAttribute('aria-hidden', 'true');
            const affordance = element('span', 'ab-public-card-affordance');
            affordance.setAttribute('aria-hidden', 'true');
            if (chosen) {
                affordance.append(element('span', 'ab-public-check', '✓'), element('span', 'ab-public-card-status', t('Selected')));
            } else {
                affordance.append(element('span', 'ab-public-card-ring'));
            }
            label.append(icon, element('strong', '', item.name), affordance);
            card.append(label);
            if (showService) {
                const service = item;
                if (service.description) card.append(element('span', 'ab-public-description', service.description));
                const details = element('span', 'ab-public-card-meta');
                details.append(element('span', 'ab-public-meta-chip', duration(service.duration_minutes)));
                if (service.display_price) details.append(element('span', 'ab-public-price', service.display_price));
                card.append(details);
            }
            list.append(card);
        });
        content.append(list);
        if (page.next_cursor && !this.reader) {
            const cursor = page.next_cursor;
            const more = button(t('Load more'), () => kind === 'service' ? this.loadServices(cursor) : this.loadStaff(cursor), 'ab-public-secondary');
            more.dataset.focus = 'more';
            content.append(more);
        }
        content.append(this.actions(() => this.navigate(this.step + 1), !selected || this.reader !== null));
        if (kind === 'service') {
            const note = element('div', 'ab-public-recovery-note');
            const mark = element('span', 'ab-public-recovery-mark', 'i');
            mark.setAttribute('aria-hidden', 'true');
            note.append(mark, element('p', '', t('If a previous request was interrupted and you did not receive a reference, contact the business before submitting another request.')));
            content.append(note);
        }
        return content;
    }

    private renderDates(): HTMLElement {
        const content = element('div', 'ab-public-content');
        const context = this.context;
        if (!context) return content;
        const guidance = element('p', 'ab-public-help ab-public-zone-note', t('Times are shown in %s.').replace('%s', context.zone));
        if (context.notice_minutes > 0) {
            guidance.append(document.createTextNode(` ${t('Book at least %s minutes in advance.').replace('%s', formatNumber(context.notice_minutes))}`));
        }
        guidance.append(document.createTextNode(` ${t('Book through %s.').replace('%s', formatDate(context.last_date, { dateStyle: 'medium', timeZone: 'UTC' }))}`));
        content.append(guidance);
        const layout = element('div', 'ab-public-date-layout');
        layout.append(calendar({
            month: this.month,
            focusedDay: this.focusedDay,
            selectedDay: this.day,
            earliest: context.today,
            latest: context.last_date,
            isRtl: window.getComputedStyle(this.root).direction === 'rtl',
            chooseDay: (day) => this.chooseDay(day),
            focusDay: (day) => {
                this.focusedDay = day;
                this.month = monthStart(day);
                this.render(`day-${day}`);
            },
            navigateMonth: (by) => {
                this.month = changeMonth(this.month, by);
                this.focusedDay = this.month < context.today ? context.today : this.month;
                this.announce(formatDate(this.month, { month: 'long', year: 'numeric', timeZone: 'UTC' }));
                this.render(by < 0 ? 'previous-month' : 'next-month');
                if (!this.root.contains(document.activeElement) || (document.activeElement as HTMLElement | null)?.dataset.focus === 'heading') {
                    this.focus(`day-${this.focusedDay}`);
                }
            },
        }));
        const availability = element('div', 'ab-public-availability');
        availability.append(
            element('h3', 'ab-public-subheading', t('Available times')),
            element('p', 'ab-public-availability-date', formatDate(this.day, { dateStyle: 'full', timeZone: 'UTC' })),
        );
        if (this.reader) availability.append(element('p', 'ab-public-loading', t('Checking available times…')));
        if (!this.reader && !this.issue && !this.slots.length) {
            availability.append(element('p', 'ab-public-empty', t('No times are available on this date. Choose another date or staff member.')));
        }
        if (this.slots.length) {
            const buttons = element('div', 'ab-public-times');
            buttons.setAttribute('role', 'group');
            buttons.setAttribute('aria-label', t('Available times'));
            this.slots.forEach((slot) => {
                const focus = `slot-${slot.start_utc}`;
                const time = button('', () => { this.slot = slot; this.render(focus); }, 'ab-public-time');
                const timeText = slotTime(slot);
                time.dataset.focus = focus;
                time.setAttribute('aria-pressed', String(this.slot?.start_utc === slot.start_utc));
                const offset = element('span', 'ab-public-time-offset', offsetLabel(slot.offset_seconds));
                offset.dir = 'ltr';
                time.append(element('strong', '', timeText), offset);
                if (this.slot?.start_utc === slot.start_utc) {
                    const mark = element('span', 'ab-public-time-mark', '✓');
                    mark.setAttribute('aria-hidden', 'true');
                    time.append(mark);
                }
                buttons.append(time);
            });
            availability.append(buttons);
        }
        layout.append(availability);
        content.append(layout, this.actions(() => this.navigate(3), !this.slot || this.reader !== null));
        return content;
    }

    private renderContact(): HTMLElement {
        const form = element('form', 'ab-public-content');
        form.noValidate = true;
        const errors = Object.entries(this.fieldErrors);
        if (errors.length) {
            const summary = element('div', 'ab-public-feedback ab-public-error');
            summary.tabIndex = -1;
            summary.dataset.focus = 'contact-errors';
            const messages = element('ul');
            for (const [field, message] of errors) {
                const item = element('li');
                const link = element('a', '', message);
                link.href = `#${this.id}-${field}`;
                link.addEventListener('click', (event) => { event.preventDefault(); this.focus(field); });
                item.append(link);
                messages.append(item);
            }
            summary.append(element('strong', '', t('Check your contact details before continuing.')), messages);
            form.append(summary);
        }
        const fields = element('div', 'ab-public-fields');
        const name = this.contactField('name', t('Full name'), 'text', true, 480);
        const email = this.contactField('email', t('Email address'), 'email', true, 254);
        const phone = this.contactField('phone', t('Phone number (optional)'), 'tel', false, 128);
        fields.append(name, email, phone);
        form.append(fields);

        const notice = element('div', 'ab-public-privacy');
        const link = element('a', '', t('Read the privacy notice (opens in a new tab)'));
        link.href = this.context?.privacy_url ?? '';
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        const privacy = element('input');
        privacy.type = 'checkbox';
        privacy.id = `${this.id}-privacy`;
        privacy.dataset.focus = 'privacy';
        privacy.required = true;
        privacy.checked = this.acknowledgedVersion === this.context?.privacy_notice_version;
        privacy.addEventListener('change', () => { this.acknowledgedVersion = privacy.checked ? (this.context?.privacy_notice_version ?? null) : null; });
        const acknowledgment = element('label', 'ab-public-checkbox');
        acknowledgment.append(privacy, element('span', '', t('I have read the privacy notice.')));
        notice.append(element('strong', '', t('Privacy and consent')), link, acknowledgment);
        this.addFieldError(notice, privacy, 'privacy');
        form.append(notice);
        const trap = element('input');
        trap.type = 'text';
        trap.name = 'website';
        trap.autocomplete = 'off';
        trap.tabIndex = -1;
        trap.hidden = true;
        trap.setAttribute('aria-hidden', 'true');
        trap.value = this.honeypot;
        form.append(trap);

        const actions = element('div', 'ab-public-actions');
        actions.append(this.back());
        const next = element('button', 'ab-public-button', t('Continue to review'));
        next.type = 'submit';
        next.dataset.focus = 'continue';
        actions.append(next);
        form.append(actions);
        form.addEventListener('submit', (event) => {
            event.preventDefault();
            this.contact.name = name.querySelector('input')?.value ?? '';
            this.contact.email = email.querySelector('input')?.value ?? '';
            this.contact.phone = phone.querySelector('input')?.value ?? '';
            this.honeypot = trap.value;
            const emailInput = email.querySelector('input');
            this.validateContact(emailInput?.validity.typeMismatch ?? true);
        });
        return form;
    }

    private contactField(key: keyof Contact, label: string, type: string, required: boolean, limit: number): HTMLElement {
        const field = element('div', 'ab-public-field');
        const input = element('input');
        input.id = `${this.id}-${key}`;
        input.dataset.focus = key;
        input.type = type;
        input.name = key;
        input.setAttribute('autocomplete', type === 'tel' ? 'tel' : key);
        input.required = required;
        input.maxLength = limit;
        input.value = this.contact[key];
        input.addEventListener('input', () => { this.contact[key] = input.value; });
        const title = element('label', '', label);
        title.htmlFor = input.id;
        const caption = element('div', 'ab-public-field-caption');
        caption.append(title);
        if (required) {
            const mark = element('span', 'ab-public-required', '*');
            mark.setAttribute('aria-hidden', 'true');
            caption.append(mark);
        }
        field.append(caption, input);
        this.addFieldError(field, input, key);
        return field;
    }

    private addFieldError(parent: HTMLElement, input: HTMLInputElement, key: keyof Contact | 'privacy'): void {
        const message = this.fieldErrors[key];
        if (!message) return;
        const text = element('p', 'ab-public-field-error', message);
        text.id = `${input.id}-error`;
        input.setAttribute('aria-invalid', 'true');
        input.setAttribute('aria-describedby', text.id);
        parent.append(text);
    }

    private validateContact(emailMismatch: boolean): void {
        this.fieldErrors = {};
        const { name, email, phone } = this.contact;
        if (!name.trim() || [...name.trim()].length > 120) this.fieldErrors.name = t('Enter a name of 120 characters or fewer.');
        if (!email.trim() || emailMismatch || !/^[\x21-\x7e]+$/.test(email.trim())) this.fieldErrors.email = t('Enter a valid email address.');
        if ([...phone.trim()].length > 32) this.fieldErrors.phone = t('Enter a phone number of 32 characters or fewer.');
        if (!this.context?.privacy_url || this.acknowledgedVersion !== this.context.privacy_notice_version) {
            this.fieldErrors.privacy = t('Read and acknowledge the current privacy notice.');
        }
        if (Object.keys(this.fieldErrors).length) {
            this.announce(t('Contact form needs attention.'));
            this.render('contact-errors');
        } else {
            this.navigate(4);
        }
    }

    private renderReview(): HTMLElement {
        const content = element('div', 'ab-public-content');
        const appointment = element('dl', 'ab-public-review');
        this.detail(appointment, t('Service'), this.service?.name ?? '');
        this.detail(appointment, t('Staff'), this.staff?.name ?? '');
        if (this.slot) {
            this.detail(appointment, t('Date'), formatDate(this.day, { dateStyle: 'long', timeZone: 'UTC' }));
            this.detail(appointment, t('Time'), `${slotTime(this.slot)} · ${offsetLabel(this.slot.offset_seconds)}`);
        }
        if (this.context) this.detail(appointment, t('Time zone'), this.context.zone);
        if (this.service) this.detail(appointment, t('Duration'), duration(this.service.duration_minutes));
        if (this.service?.display_price) this.detail(appointment, t('Informational price'), this.service.display_price);
        this.reviewGroup(content, t('Appointment details'), appointment);
        if (!this.replacementBlocked) {
            const contact = element('dl', 'ab-public-review');
            this.detail(contact, t('Name'), this.contact.name.trim());
            this.detail(contact, t('Email'), this.contact.email.trim());
            if (this.contact.phone.trim()) this.detail(contact, t('Phone'), this.contact.phone.trim());
            this.detail(contact, t('Privacy notice'), t('Acknowledged'));
            this.reviewGroup(content, t('Contact details'), contact);
        }
        if (this.submitting) content.append(element('p', 'ab-public-loading', t('Submitting your request…')));
        if (this.uncertain || this.replacementBlocked) return content;
        const actions = element('div', 'ab-public-actions');
        const back = this.back();
        back.disabled = this.submitting;
        const submit = button(t('Submit booking request'), () => void this.submit());
        submit.dataset.focus = 'submit';
        submit.disabled = this.submitting || Date.now() < this.submitAfter;
        actions.append(back, submit);
        content.append(actions);
        return content;
    }

    private async submit(): Promise<void> {
        if (this.submitting || this.replacementBlocked || Date.now() < this.submitAfter) return;
        if (!this.intent) {
            const { service, staff, slot, context } = this;
            if (!service || !staff || !slot || !context?.privacy_url || this.acknowledgedVersion !== context.privacy_notice_version) return;
            try {
                this.intent = {
                    key: intentKey(),
                    body: {
                        service_id: service.id,
                        staff_id: staff.id,
                        start_utc: slot.start_utc,
                        name: this.contact.name.trim(),
                        email: this.contact.email.trim(),
                        phone: this.contact.phone.trim(),
                        privacy_acknowledged: true,
                        privacy_notice_version: context.privacy_notice_version,
                        honeypot: this.honeypot,
                    },
                };
            } catch {
                this.setIssue(t('Your browser could not prepare a secure booking request. Contact the business for help.'));
                this.render();
                return;
            }
        }
        const attempt = this.intent;
        this.submitting = true;
        this.issue = null;
        this.announce(t('Submitting your request.'));
        this.render();
        try {
            const receipt = await this.api<Receipt>('/bookings', { method: 'POST', body: attempt.body, key: attempt.key });
            if (!verifiedReceipt(receipt)) throw new ApiError('invalid_response', 200, t('The booking receipt could not be verified.'));
            this.receipt = receipt;
            this.intent = null;
            this.uncertain = false;
            this.submitting = false;
            this.contact = { name: '', email: '', phone: '' };
            this.acknowledgedVersion = null;
            this.honeypot = '';
            this.step = 5;
            this.announce(t('Request received. Your appointment awaits confirmation.'));
            this.render('heading');
        } catch (error) {
            this.submitting = false;
            this.submissionFailed(error);
        }
    }

    private submissionFailed(error: unknown): void {
        const reason = failureReason(error);
        const seconds = error instanceof ApiError ? (error.retryAfter ?? 0) : 0;
        this.submitAfter = seconds > 0 ? Date.now() + seconds * 1000 : 0;
        if (reason === 'slot_unavailable' || reason === 'policy_conflict') {
            this.intent = null;
            this.uncertain = false;
            this.slot = null;
            this.step = 2;
            this.notice = reason === 'slot_unavailable'
                ? t('This time is no longer available. Select a different time. Your contact details are still here.')
                : t('The booking rules changed. Review the current options before submitting again.');
            this.announce(this.notice);
            this.render('heading');
            this.loadSlots(reason === 'policy_conflict');
            return;
        }
        if (reason === 'replay_unavailable' || reason === 'idempotency_mismatch') {
            this.intent = null;
            this.contact = { name: '', email: '', phone: '' };
            this.replacementBlocked = true;
            this.setIssue(t('We could not recover this request. Contact the business to check it before submitting a replacement booking.'));
        } else {
            const unknown = reason === 'outcome_unknown' || reason === 'connection_error'
                || (reason === 'invalid_response' && error instanceof ApiError && error.status >= 200 && error.status < 300)
                || (error instanceof ApiError && error.status >= 500 && reason !== 'maintenance' && reason !== 'temporarily_unavailable');
            this.uncertain ||= unknown;
            const text = this.uncertain
                ? t('We do not know whether the request was received. Retry the same request or contact the business before booking again.')
                : errorMessage(error);
            const canRetry = this.uncertain || reason === 'rate_limited' || reason === 'maintenance' || reason === 'temporarily_unavailable';
            this.setIssue(text, error, canRetry ? () => void this.submit() : undefined);
        }
        this.render('retry');
    }

    private reviewGroup(content: HTMLElement, title: string, details: HTMLElement): void {
        const group = element('section', 'ab-public-review-group');
        group.append(element('h3', 'ab-public-review-group-title', title), details);
        content.append(group);
    }

    private detail(summary: HTMLElement, label: string, value: string): void {
        const row = element('div', 'ab-public-detail');
        row.append(element('dt', '', label), element('dd', '', value));
        summary.append(row);
    }

    private appointmentTime(): string {
        if (!this.slot || !this.context) return '';
        const date = formatDate(this.day, { dateStyle: 'medium', timeZone: 'UTC' });
        return `${date} · ${slotTime(this.slot)} · ${offsetLabel(this.slot.offset_seconds)}`;
    }

    private renderReceipt(): HTMLElement {
        const content = element('div', 'ab-public-content');
        if (!this.receipt) return content;
        const badge = element('p', 'ab-public-pending', t('Pending confirmation'));
        const details = element('dl', 'ab-public-review');
        const reference = element('div', 'ab-public-detail');
        const identifier = element('dd', 'ab-public-reference', this.receipt.reference);
        identifier.dir = 'ltr';
        reference.append(element('dt', '', t('Booking reference')), identifier);
        details.append(reference);
        this.detail(details, t('Received'), formatDate(this.receipt.received_at, { dateStyle: 'medium', timeStyle: 'short', timeZone: this.context?.zone ?? 'UTC' }));
        content.append(
            badge,
            element('p', '', t('Keep your reference. The business still needs to confirm your appointment.')),
        );
        this.reviewGroup(content, t('Receipt details'), details);
        const copy = button(t('Copy reference'), () => void this.copyReference());
        copy.dataset.focus = 'copy-reference';
        const actions = element('div', 'ab-public-actions');
        actions.append(copy);
        content.append(actions);
        return content;
    }

    private async copyReference(): Promise<void> {
        if (!this.receipt) return;
        try {
            await navigator.clipboard.writeText(this.receipt.reference);
            this.notice = t('Reference copied.');
            this.announce(this.notice);
            this.render();
        } catch {
            this.notice = t('Select and copy the booking reference.');
            this.announce(this.notice);
            this.render();
            const reference = this.shell.querySelector('.ab-public-reference');
            const selection = document.getSelection();
            if (reference && selection) {
                const range = document.createRange();
                range.selectNodeContents(reference);
                selection.removeAllRanges();
                selection.addRange(range);
            }
        }
    }

    private back(): HTMLButtonElement {
        const back = button(t('Back'), () => this.navigate(this.step - 1), 'ab-public-secondary');
        back.dataset.focus = 'back';
        return back;
    }

    private actions(nextStep: () => void, disabled: boolean): HTMLElement {
        const actions = element('div', 'ab-public-actions');
        if (this.step > 0) actions.append(this.back());
        const next = button(t('Continue'), nextStep);
        next.dataset.focus = 'continue';
        next.disabled = disabled;
        actions.append(next);
        return actions;
    }
}

export function mountPublicBookings(): void {
    document.querySelectorAll<HTMLElement>('.appointbridge-booking[data-api-root]').forEach((root) => {
        const endpoint = root.dataset.apiRoot;
        if (endpoint && !root.classList.contains('ab-public-mounted')) new BookingWizard(root, endpoint);
    });
}

if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', mountPublicBookings, { once: true });
else mountPublicBookings();
