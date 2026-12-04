import { useState } from '@wordpress/element';
import { t, type Api, type Capabilities } from '../shared/api';
import {
    appointmentLabel, dayAfter, statusLabel, statuses, useRead, utcDate, validRange, zoneLabel,
    type Booking, type BookingStatus,
} from './bookings/model';
import './bookings.css';

interface Props {
    api: Api;
    capabilities: Capabilities;
    openBooking?: (id: string) => void;
    bookingId?: string;
}

interface DashboardData {
    counts: Record<BookingStatus, number>;
    upcoming: Booking[];
}

export default function Dashboard({ api, capabilities, openBooking }: Props) {
    const [range, setRange] = useState(() => {
        const from = utcDate();
        return { from, to: dayAfter(from, 29) };
    });
    const [draft, setDraft] = useState(range);
    const [validation, setValidation] = useState('');
    const dashboard = useRead<DashboardData>(api, capabilities.bookings ? '/admin/dashboard' : undefined, range);

    if (!capabilities.bookings) return null;

    const applyRange = () => {
        if (!validRange(draft.from, draft.to)) {
            setValidation(t('Choose an end date on or after the start date. Select at most 90 days.'));
            return;
        }
        setValidation('');
        if (draft.from === range.from && draft.to === range.to) dashboard.refresh();
        else setRange({ ...draft });
    };

    return <section className="ab-booking-module" aria-labelledby="ab-overview-title">
        <header className="ab-booking-heading">
            <div>
                <h1 id="ab-overview-title">{t('Overview')}</h1>
                <p>{t('Review booking activity and upcoming appointments.')}</p>
            </div>
        </header>

        <form className="ab-card ab-booking-filters ab-dashboard-range" onSubmit={event => { event.preventDefault(); applyRange(); }}>
            <div>
                <h2>{t('Date range')}</h2>
                <p>{t('Reports use UTC dates. Appointments display in their recorded business time zone.')}</p>
            </div>
            <div className="ab-booking-filter-row">
                <label className="ab-field">{t('From (UTC)')}<input type="date" required value={draft.from} onChange={event => setDraft({ ...draft, from: event.currentTarget.value })} /></label>
                <label className="ab-field">{t('To (UTC)')}<input type="date" required value={draft.to} onChange={event => setDraft({ ...draft, to: event.currentTarget.value })} /></label>
                <button className="ab-button" type="submit">{t('Apply dates')}</button>
            </div>
            {validation && <p role="alert" className="ab-alert">{validation}</p>}
        </form>

        {dashboard.pending && <p className="ab-card ab-booking-message" role="status">{t('Loading booking totals…')}</p>}
        {dashboard.error && <div role="alert" className="ab-card ab-alert ab-booking-message">
            <p>{dashboard.error.message}</p>
            <button className="ab-button ab-secondary" type="button" onClick={dashboard.refresh}>{t('Retry')}</button>
        </div>}

        {dashboard.data && <>
            <section aria-labelledby="ab-status-heading">
                <h2 id="ab-status-heading">{t('Bookings by status')}</h2>
                <dl className="ab-overview-stats" aria-live="polite">
                    {statuses.map(status => <div key={status} className="ab-card ab-overview-stat">
                        <dt><span className={`ab-booking-dot ab-booking-${status}`} aria-hidden="true" />{statusLabel(status)}</dt>
                        <dd>{dashboard.data?.counts[status].toLocaleString()}</dd>
                    </div>)}
                </dl>
            </section>
            <section className="ab-card ab-upcoming" aria-labelledby="ab-upcoming-heading">
                <header className="ab-upcoming-header">
                    <h2 id="ab-upcoming-heading">{t('Upcoming appointments')}</h2>
                </header>
                {dashboard.data.upcoming.length === 0 && <p className="ab-booking-empty">{t('No upcoming appointments in this date range.')}</p>}
                {dashboard.data.upcoming.length > 0 && <ul className="ab-upcoming-list">
                    {dashboard.data.upcoming.map(booking => <li key={booking.id}>
                        <div>
                            <strong>{booking.service_name}</strong>
                            <span>{booking.staff_name}</span>
                        </div>
                        <div>
                            <time dateTime={booking.start_utc}>{appointmentLabel(booking)}</time>
                            <span>{zoneLabel(booking)}</span>
                        </div>
                        <span className={`ab-booking-status ab-booking-${booking.status}`}>{statusLabel(booking.status)}</span>
                        {openBooking && <button className="ab-button ab-secondary" type="button" onClick={() => openBooking(booking.id)}
                            aria-label={`${t('View booking')} · ${booking.service_name} · ${appointmentLabel(booking)}`}>{t('View booking')}</button>}
                    </li>)}
                </ul>}
            </section>
        </>}
    </section>;
}
