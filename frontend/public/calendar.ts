import { t } from '../shared/api';

export function element<K extends keyof HTMLElementTagNameMap>(
    tag: K,
    className = '',
    text?: string,
): HTMLElementTagNameMap[K] {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined) node.textContent = text;
    return node;
}

export function button(text: string, action: () => void, className = 'ab-public-button'): HTMLButtonElement {
    const node = element('button', className, text);
    node.type = 'button';
    node.addEventListener('click', action);
    return node;
}

export function formatDate(value: string, options: Intl.DateTimeFormatOptions): string {
    const date = new Date(value.length === 10 ? `${value}T12:00:00Z` : value);
    try {
        return new Intl.DateTimeFormat(document.documentElement.lang || undefined, options).format(date);
    } catch {
        return new Intl.DateTimeFormat(undefined, options).format(date);
    }
}

export function formatNumber(value: number): string {
    try {
        return new Intl.NumberFormat(document.documentElement.lang || undefined).format(value);
    } catch {
        return new Intl.NumberFormat().format(value);
    }
}

function dateValue(day: string): Date {
    return new Date(`${day}T12:00:00Z`);
}

function dayLabel(date: Date): string {
    return date.toISOString().slice(0, 10);
}

function addDays(day: string, days: number): string {
    const date = dateValue(day);
    date.setUTCDate(date.getUTCDate() + days);
    return dayLabel(date);
}

export function changeMonth(month: string, by: number): string {
    const date = dateValue(month);
    date.setUTCMonth(date.getUTCMonth() + by, 1);
    return dayLabel(date);
}

export function monthStart(day: string): string {
    return `${day.slice(0, 7)}-01`;
}

function supportedDay(day: string, earliest: string, latest: string): string {
    return day < earliest ? earliest : (day > latest ? latest : day);
}

interface CalendarOptions {
    month: string;
    focusedDay: string;
    selectedDay: string;
    earliest: string;
    latest: string;
    isRtl: boolean;
    chooseDay: (day: string) => void;
    focusDay: (day: string) => void;
    navigateMonth: (by: number) => void;
}

export function calendar(options: CalendarOptions): HTMLElement {
    const { month, earliest, latest, selectedDay } = options;
    const name = formatDate(month, { month: 'long', year: 'numeric', timeZone: 'UTC' });
    const container = element('div', 'ab-public-calendar');
    const calendarHeader = element('div', 'ab-public-calendar-header');
    const previous = button(options.isRtl ? '›' : '‹', () => options.navigateMonth(-1), 'ab-public-calendar-nav');
    const next = button(options.isRtl ? '‹' : '›', () => options.navigateMonth(1), 'ab-public-calendar-nav');
    previous.setAttribute('aria-label', t('Previous month'));
    next.setAttribute('aria-label', t('Next month'));
    previous.dataset.focus = 'previous-month';
    next.dataset.focus = 'next-month';
    previous.disabled = month <= monthStart(earliest);
    next.disabled = month >= monthStart(latest);
    calendarHeader.append(previous, element('strong', '', name), next);

    const table = element('table', 'ab-public-calendar-days');
    table.setAttribute('aria-label', name);
    const week = table.createTHead().insertRow();
    for (let day = 0; day < 7; day += 1) {
        const weekday = addDays('2024-01-01', day);
        const heading = element('th', '', formatDate(weekday, { weekday: 'narrow', timeZone: 'UTC' }));
        heading.scope = 'col';
        heading.setAttribute('aria-label', formatDate(weekday, { weekday: 'long', timeZone: 'UTC' }));
        week.append(heading);
    }

    const firstColumn = (dateValue(month).getUTCDay() + 6) % 7;
    const lastDate = dateValue(addDays(changeMonth(month, 1), -1)).getUTCDate();
    const body = table.createTBody();
    const cellCount = Math.ceil((firstColumn + lastDate) / 7) * 7;
    for (let index = 0; index < cellCount; index += 1) {
        if (index % 7 === 0) body.insertRow();
        const cell = body.rows[body.rows.length - 1].insertCell();
        const number = index - firstColumn + 1;
        if (number < 1 || number > lastDate) continue;

        const date = addDays(month, number - 1);
        const item = button(formatNumber(number), () => options.chooseDay(date), 'ab-public-calendar-date');
        item.dataset.focus = `day-${date}`;
        item.disabled = date < earliest || date > latest;
        item.tabIndex = !item.disabled && date === options.focusedDay ? 0 : -1;
        item.setAttribute('aria-label', formatDate(date, { dateStyle: 'full', timeZone: 'UTC' }));
        item.setAttribute('aria-pressed', String(date === selectedDay));
        if (date === earliest) item.setAttribute('aria-current', 'date');
        item.addEventListener('keydown', (event) => {
            const movement: Record<string, number> = {
                ArrowRight: options.isRtl ? -1 : 1,
                ArrowLeft: options.isRtl ? 1 : -1,
                ArrowUp: -7,
                ArrowDown: 7,
                Home: -(index % 7),
                End: 6 - index % 7,
            };
            const distance = movement[event.key];
            let target: string;
            if (event.key === 'PageUp' || event.key === 'PageDown') {
                const targetMonth = changeMonth(month, event.key === 'PageUp' ? -1 : 1);
                const length = dateValue(addDays(changeMonth(targetMonth, 1), -1)).getUTCDate();
                target = addDays(targetMonth, Math.min(number, length) - 1);
            } else if (distance !== undefined) {
                target = addDays(date, distance);
            } else {
                return;
            }
            event.preventDefault();
            options.focusDay(supportedDay(target, earliest, latest));
        });
        cell.append(item);
    }
    container.append(calendarHeader, table);
    return container;
}
