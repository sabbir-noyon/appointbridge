import { useEffect, useRef, useState } from '@wordpress/element';
import { t, type Api, type Capabilities } from '../shared/api';
import { Drawer, ReadError } from './bookings/components';
import { CreateBooking } from './bookings/create';
import { BookingDetail } from './bookings/detail';
import { appointmentLabel, statusLabel, statuses, useRead, validRange, zoneLabel, type Booking, type Context, type Page } from './bookings/model';
import './bookings.css';

interface Props {
    api: Api;
    capabilities: Capabilities;
    openBooking?: (id: string) => void;
    bookingId?: string;
}

const emptyFilters = { status: '', service_id: '', staff_id: '', from: '', to: '', reference: '', pending: '' };

export default function Bookings({ api, capabilities, bookingId }: Props) {
    const [draft, setDraft] = useState(emptyFilters);
    const [filters, setFilters] = useState(emptyFilters);
    const [trail, setTrail] = useState<(string | undefined)[]>([undefined]);
    const [validation, setValidation] = useState('');
    const [selected, setSelected] = useState(bookingId);
    const [creating, setCreating] = useState(false);
    const [detailBusy, setDetailBusy] = useState(false);
    const resultsHeading = useRef<HTMLHeadingElement>(null);

    const query = {
        ...Object.fromEntries(Object.entries(filters).filter(([, value]) => value !== '')),
        cursor: trail[trail.length - 1],
    };
    const bookings = useRead<Page<Booking>>(api, capabilities.bookings ? '/admin/bookings' : undefined, query);
    const context = useRead<Context>(api, capabilities.bookings ? '/admin/bookings/context' : undefined);

    useEffect(() => {
        if (bookingId) setSelected(bookingId);
    }, [bookingId]);

    if (!capabilities.bookings) return null;

    const apply = () => {
        if ((draft.from || draft.to) && !validRange(draft.from, draft.to)) {
            setValidation(t('Enter both dates in order and select at most 90 days.'));
            return;
        }
        setValidation('');
        if (trail.length === 1 && JSON.stringify(draft) === JSON.stringify(filters)) bookings.refresh();
        setFilters({ ...draft });
        setTrail([undefined]);
    };

    const clear = () => {
        setDraft(emptyFilters);
        setFilters(emptyFilters);
        setTrail([undefined]);
        setValidation('');
    };

    const view = (id: string) => {
        setSelected(id);
        context.refresh();
    };

    const changePage = (next: (string | undefined)[]) => {
        setTrail(next);
        resultsHeading.current?.focus();
    };

    return <section className="ab-booking-module" aria-labelledby="ab-bookings-title">
        <header className="ab-booking-heading">
            <div>
                <h1 id="ab-bookings-title">{t('Bookings')}</h1>
                <p>{t('Review appointments and manage booking requests.')}</p>
            </div>
            <button type="button" className="ab-button" onClick={() => setCreating(true)}>{t('New booking')}</button>
        </header>

        <form className="ab-card ab-booking-filters" onSubmit={event => { event.preventDefault(); apply(); }}>
            <h2>{t('Filters')}</h2>
            <p>{t('Date filters use UTC. Booked times display in the recorded business time zone.')}</p>
            <div className="ab-booking-filter-row">
                <label className="ab-field">{t('Booking status')}
                    <select value={draft.status} onChange={event => {
                        const status = event.currentTarget.value;
                        setDraft({ ...draft, status, pending: status && status !== 'pending' ? '' : draft.pending });
                    }}>
                        <option value="">{t('All statuses')}</option>
                        {statuses.map(status => <option key={status} value={status}>{statusLabel(status)}</option>)}
                    </select>
                </label>
                <label className="ab-field">{t('Pending requests')}
                    <select value={draft.pending} disabled={Boolean(draft.status && draft.status !== 'pending')}
                        onChange={event => setDraft({ ...draft, pending: event.currentTarget.value })}>
                        <option value="">{t('Any pending age')}</option>
                        <option value="stale">{t('Waiting at least 24 hours')}</option>
                        <option value="overdue">{t('Appointment start has passed')}</option>
                    </select>
                </label>
                <label className="ab-field">{t('Service ID')}
                    <input inputMode="numeric" pattern="[1-9][0-9]{0,19}" value={draft.service_id} onChange={event => setDraft({ ...draft, service_id: event.currentTarget.value })} />
                </label>
                <label className="ab-field">{t('Staff ID')}
                    <input inputMode="numeric" pattern="[1-9][0-9]{0,19}" value={draft.staff_id} onChange={event => setDraft({ ...draft, staff_id: event.currentTarget.value })} />
                </label>
                <label className="ab-field">{t('From (UTC)')}
                    <input type="date" value={draft.from} onChange={event => setDraft({ ...draft, from: event.currentTarget.value })} />
                </label>
                <label className="ab-field">{t('To (UTC)')}
                    <input type="date" value={draft.to} onChange={event => setDraft({ ...draft, to: event.currentTarget.value })} />
                </label>
                <label className="ab-field ab-booking-reference-field">{t('Exact booking reference')}
                    <input maxLength={32} pattern="[a-fA-F0-9]{32}" value={draft.reference} onChange={event => setDraft({ ...draft, reference: event.currentTarget.value })} />
                </label>
            </div>
            {validation && <p className="ab-alert" role="alert">{validation}</p>}
            <div className="ab-actions ab-booking-actions">
                <button type="submit" className="ab-button">{t('Apply filters')}</button>
                <button type="button" className="ab-button ab-secondary" onClick={clear}>{t('Clear filters')}</button>
            </div>
        </form>

        <section className="ab-card ab-booking-results" aria-labelledby="ab-booking-results-heading" aria-busy={bookings.pending}>
            <header className="ab-upcoming-header"><h2 id="ab-booking-results-heading" ref={resultsHeading} tabIndex={-1}>{t('Appointments')}</h2></header>
            {bookings.pending && <p className="ab-booking-empty" role="status">{t('Loading appointments…')}</p>}
            {bookings.error && <div className="ab-booking-empty"><ReadError error={bookings.error} retry={bookings.refresh} /></div>}
            {bookings.data?.items.length === 0 && <p className="ab-booking-empty" role="status">{t('No appointments match these filters.')}</p>}
            {bookings.data && bookings.data.items.length > 0 && <div className="ab-booking-table-scroll" tabIndex={0} role="region" aria-label={t('Appointments table')}>
                <table className="ab-table ab-booking-table">
                    <thead><tr>
                        <th scope="col">{t('Booking reference')}</th>
                        <th scope="col">{t('Service and staff')}</th>
                        <th scope="col">{t('Appointment')}</th>
                        <th scope="col">{t('Status')}</th>
                        <th scope="col">{t('Details')}</th>
                    </tr></thead>
                    <tbody>{bookings.data.items.map(booking => <BookingRow key={booking.id} booking={booking} now={context.data?.now_utc} onOpen={() => view(booking.id)} />)}</tbody>
                </table>
            </div>}
            {bookings.data && (trail.length > 1 || bookings.data.next_cursor) && <nav className="ab-booking-pagination" aria-label={t('Booking pages')}>
                <button type="button" className="ab-button ab-secondary" disabled={trail.length === 1}
                    onClick={() => changePage(trail.slice(0, -1))}>{t('Previous page')}</button>
                <span aria-live="polite">{t('Page %d').replace('%d', String(trail.length))}</span>
                <button type="button" className="ab-button ab-secondary" disabled={!bookings.data.next_cursor}
                    onClick={() => changePage([...trail, bookings.data?.next_cursor ?? undefined])}>{t('Next page')}</button>
            </nav>}
        </section>

        <Drawer open={Boolean(selected)} title={t('Booking details')} onClose={() => { if (!detailBusy) setSelected(undefined); }}>
            {context.error && <ReadError error={context.error} retry={context.refresh} />}
            {selected && <BookingDetail key={selected} api={api} id={selected} context={context.data} showContact={capabilities.customers}
                canEditContact={capabilities.customers && capabilities.editCustomers}
                onChanged={() => { bookings.refresh(); context.refresh(); }} onBusy={setDetailBusy} />}
        </Drawer>
        <CreateBooking api={api} open={creating} onClose={() => setCreating(false)} onCreated={bookings.refresh} />
    </section>;
}

function BookingRow({ booking, now, onOpen }: { booking: Booking; now?: string; onOpen: () => void }) {
    const pendingAge = booking.pending_age_minutes;
    const overdue = booking.status === 'pending' && Boolean(now && booking.start_utc <= now);
    return <tr>
        <td><span className="ab-booking-reference">{booking.reference ?? '—'}</span></td>
        <td><strong>{booking.service_name}</strong><small>{booking.staff_name}</small></td>
        <td><time dateTime={booking.start_utc}>{appointmentLabel(booking)}</time><small>{zoneLabel(booking)}</small></td>
        <td>
            <span className={`ab-booking-status ab-booking-${booking.status}`}>{statusLabel(booking.status)}</span>
            {pendingAge !== null && <small>{ageLabel(pendingAge)}</small>}
            {overdue && <small className="ab-booking-overdue">{t('Overdue')}</small>}
        </td>
        <td><button type="button" className="ab-button ab-secondary" onClick={onOpen}
            aria-label={`${t('View booking')} ${booking.reference ?? booking.id}`}>{t('View')}</button></td>
    </tr>;
}

function ageLabel(minutes: number): string {
    if (minutes < 60) return minutes === 1 ? t('1 minute pending') : t('%d minutes pending').replace('%d', String(minutes));
    const hours = Math.floor(minutes / 60);
    return hours === 1 ? t('1 hour pending') : t('%d hours pending').replace('%d', String(hours));
}
