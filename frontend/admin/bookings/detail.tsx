import { useEffect, useState } from '@wordpress/element';
import { ApiError, t, type Api } from '../../shared/api';
import { CatalogSelect, ReadError, SlotButtons } from './components';
import {
    appointmentLabel, businessDate, errorFrom, statusLabel, useRead, zoneLabel,
    type Availability, type BookingStatus, type Context, type Detail,
} from './model';

type Action = Exclude<BookingStatus, 'pending'> | 'reschedule';

function actionLabel(action: Action): string {
    switch (action) {
        case 'confirmed': return t('Confirm booking');
        case 'cancelled': return t('Cancel booking');
        case 'completed': return t('Mark completed');
        case 'no_show': return t('Mark no-show');
        case 'reschedule': return t('Reschedule');
    }
}

function reasonLabel(reason: number): string {
    switch (reason) {
        case 1: return t('Customer requested cancellation');
        case 2: return t('Staff unavailable');
        case 3: return t('Business closure');
        default: return t('Other');
    }
}

function eventLabel(event: string): string {
    switch (event) {
        case 'created': return t('Booking created');
        case 'confirmed': return t('Booking confirmed');
        case 'cancelled': return t('Booking cancelled');
        case 'completed': return t('Booking completed');
        case 'no_show': return t('Marked no-show');
        case 'rescheduled': return t('Booking rescheduled');
        case 'contact_changed': return t('Booking contact corrected');
        default: return t('Booking event');
    }
}

function actorLabel(actor: string): string {
    if (actor === 'admin') return t('Administrator');
    if (actor === 'guest') return t('Guest');
    return t('System');
}

export function BookingDetail({ api, id, context, showContact, canEditContact, onChanged, onBusy }: {
    api: Api; id: string; context?: Context; showContact: boolean; canEditContact: boolean; onChanged: () => void; onBusy: (busy: boolean) => void;
}) {
    const detail = useRead<Detail>(api, `/admin/bookings/${id}`);
    const [action, setAction] = useState<Action>();
    const [reason, setReason] = useState('');
    const [editingContact, setEditingContact] = useState(false);
    const [busy, setBusy] = useState(false);
    const [feedback, setFeedback] = useState<{ message: string; error: boolean }>();
    const [previous, setPrevious] = useState<Detail>();
    const booking = detail.data;

    const refreshAfterConflict = (failure: unknown) => {
        if (booking) setPrevious(booking);
        setFeedback({ message: errorFrom(failure).message, error: true });
        setAction(undefined);
        detail.refresh();
        onChanged();
    };

    const mutate = async (target: Action, selection?: { staff: string; utc: string }) => {
        if (busy || !booking) return;
        setBusy(true);
        onBusy(true);
        setFeedback(undefined);
        try {
            const expected_version = booking.version;
            if (target === 'reschedule' && selection) {
                await api(`/admin/bookings/${id}/reschedule`, { method: 'POST', body: {
                    expected_version, staff_id: selection.staff, start_utc: selection.utc,
                } });
            } else if (target !== 'reschedule') {
                await api(`/admin/bookings/${id}/transition`, { method: 'POST', body: {
                    expected_version, status: target,
                    ...(target === 'cancelled' && reason ? { reason_code: Number(reason) } : {}),
                } });
            } else {
                return;
            }
            setPrevious(undefined);
            setFeedback({ message: t('Booking updated.'), error: false });
            setAction(undefined);
            detail.refresh();
            onChanged();
        } catch (failure) {
            refreshAfterConflict(failure);
        } finally {
            setBusy(false);
            onBusy(false);
        }
    };

    async function saveContact(fields: FormData) {
        if (busy || !booking) return;
        setBusy(true);
        onBusy(true);
        setFeedback(undefined);
        try {
            await api(`/admin/bookings/${id}/contact`, { method: 'PATCH', body: {
                expected_version: booking.version,
                name: String(fields.get('name') ?? ''),
                email: String(fields.get('email') ?? ''),
                phone: String(fields.get('phone') ?? '') || null,
            } });
            setPrevious(undefined);
            setFeedback({ message: t('Booking contact saved.'), error: false });
            setEditingContact(false);
            detail.refresh();
            onChanged();
        } catch (failure) {
            setEditingContact(false);
            refreshAfterConflict(failure);
        } finally {
            setBusy(false);
            onBusy(false);
        }
    }

    if (!booking) return <>
        {feedback && <p className="ab-alert" role={feedback.error ? 'alert' : 'status'}>{feedback.message}</p>}
        {detail.error ? <ReadError error={detail.error} retry={detail.refresh} /> : <p role="status">{t('Loading booking…')}</p>}
    </>;

    const pending = booking.status === 'pending';
    const active = pending || booking.status === 'confirmed';
    const startAhead = context ? booking.start_utc > context.now_utc : false;
    const pastEnd = context ? booking.end_utc <= context.now_utc : false;
    const actions: Action[] = [];
    if (pending && startAhead) actions.push('confirmed');
    if (active && context) actions.push('cancelled');
    if (active && startAhead) actions.push('reschedule');
    if (booking.status === 'confirmed' && pastEnd) actions.push('completed', 'no_show');

    return <div className="ab-booking-detail">
        {feedback && <p className="ab-alert" role={feedback.error ? 'alert' : 'status'}>{feedback.message}</p>}
        {previous && <aside className="ab-card ab-booking-message" aria-label={t('Compare booking versions')}>
            <h3>{t('Compare before trying again')}</h3>
            <p>{t('Previous view')}: {statusLabel(previous.status)} · {appointmentLabel(previous)} · {zoneLabel(previous)} · {t('Version %d').replace('%d', String(previous.version))}</p>
            <p>{t('Current record')}: {statusLabel(booking.status)} · {appointmentLabel(booking)} · {zoneLabel(booking)} · {t('Version %d').replace('%d', String(booking.version))}</p>
        </aside>}

        <dl className="ab-booking-facts">
            <div><dt>{t('Status')}</dt><dd><span className={`ab-booking-status ab-booking-${booking.status}`}>{statusLabel(booking.status)}</span></dd></div>
            <div><dt>{t('Booking reference')}</dt><dd className="ab-booking-reference">{booking.reference ?? '—'}</dd></div>
            <div><dt>{t('Service')}</dt><dd>{booking.service_name}</dd></div>
            <div><dt>{t('Staff member')}</dt><dd>{booking.staff_name}</dd></div>
            <div><dt>{t('Appointment')}</dt><dd><time dateTime={booking.start_utc}>{appointmentLabel(booking)}</time><small>{zoneLabel(booking)}</small></dd></div>
            <div><dt>{t('Duration (minutes)')}</dt><dd>{booking.duration_minutes}</dd></div>
        </dl>

        {showContact && booking.contact && <section className="ab-booking-detail-section">
            <h3>{t('Booking contact')}</h3>
            <dl className="ab-booking-facts">
                <div><dt>{t('Name')}</dt><dd>{booking.contact.name ?? '—'}</dd></div>
                <div><dt>{t('Email')}</dt><dd>{booking.contact.email ?? '—'}</dd></div>
                <div><dt>{t('Phone')}</dt><dd>{booking.contact.phone ?? '—'}</dd></div>
            </dl>
            {canEditContact && active && startAhead && !action && (editingContact
                ? <form className="ab-booking-action-form" onSubmit={(event) => {
                    event.preventDefault();
                    void saveContact(new FormData(event.currentTarget));
                }}>
                    <p>{t('This corrects the contact for this booking. It does not change the customer profile or send an email.')}</p>
                    <label className="ab-field">{t('Name')}<input name="name" required autoFocus maxLength={120} defaultValue={booking.contact.name ?? ''} /></label>
                    <label className="ab-field">{t('Email')}<input name="email" type="email" required maxLength={254} defaultValue={booking.contact.email ?? ''} /></label>
                    <label className="ab-field">{t('Phone')}<input name="phone" type="tel" maxLength={32} defaultValue={booking.contact.phone ?? ''} /></label>
                    <div className="ab-actions ab-booking-actions">
                        <button className="ab-button" type="submit" disabled={busy} aria-busy={busy || undefined}>{busy ? t('Saving…') : t('Save booking contact')}</button>
                        <button className="ab-button ab-secondary" type="button" disabled={busy} onClick={() => setEditingContact(false)}>{t('Back')}</button>
                    </div>
                </form>
                : <button className="ab-button ab-secondary" type="button" disabled={busy}
                    onClick={() => { setEditingContact(true); setFeedback(undefined); }}>{t('Correct booking contact')}</button>)}
        </section>}

        {actions.length > 0 && !editingContact && <section className="ab-booking-detail-section">
            <h3>{t('Manage booking')}</h3>
            {!action && <div className="ab-actions ab-booking-actions">
                {actions.map(target => <button key={target} className={`ab-button${target === 'confirmed' ? '' : ' ab-secondary'}`} type="button"
                    disabled={busy} onClick={() => { setAction(target); setReason(''); setFeedback(undefined); }}>{actionLabel(target)}</button>)}
            </div>}
            {action && action !== 'reschedule' && <form className="ab-booking-action-form" onSubmit={event => { event.preventDefault(); void mutate(action); }}>
                <p>{t('Review this action and confirm to update the booking.')}</p>
                {action === 'cancelled' && <label className="ab-field">{t('Cancellation reason')}
                    <select value={reason} required={pending && !startAhead} onChange={event => setReason(event.currentTarget.value)}>
                        <option value="">{pending && !startAhead ? t('Select a reason') : t('No reason specified')}</option>
                        {[1, 2, 3, 4].map(code => <option key={code} value={code}>{reasonLabel(code)}</option>)}
                    </select>
                </label>}
                <div className="ab-actions ab-booking-actions">
                    <button type="submit" className={`ab-button${action === 'cancelled' ? ' ab-danger' : action === 'no_show' ? ' ab-warning-action' : ''}`} disabled={busy} aria-busy={busy || undefined}>{busy ? t('Saving…') : actionLabel(action)}</button>
                    <button type="button" className="ab-button ab-secondary" disabled={busy} onClick={() => setAction(undefined)}>{t('Back')}</button>
                </div>
            </form>}
            {action === 'reschedule' && context && <Reschedule api={api} booking={booking} context={context} busy={busy}
                onBack={() => setAction(undefined)} onConflict={refreshAfterConflict} onSave={(staff, utc) => void mutate('reschedule', { staff, utc })} />}
        </section>}

        <section className="ab-booking-detail-section">
            <h3>{t('Activity')}</h3>
            {booking.events.length === 0 && <p>{t('No activity recorded.')}</p>}
            {booking.events.length > 0 && <ol className="ab-booking-events">
                {booking.events.map(event => <li key={`${event.version}-${event.event}`}>
                    <strong>{eventLabel(event.event)}</strong>
                    <small>{actorLabel(event.actor_type)} · <time dateTime={event.created_utc}>{event.created_utc.replace('T', ' ').replace('Z', ' UTC')}</time></small>
                    {event.old_status && event.new_status && event.old_status !== event.new_status &&
                        <small>{statusLabel(event.old_status)} → {statusLabel(event.new_status)}</small>}
                    {event.reason_code !== null && <small>{reasonLabel(event.reason_code)}</small>}
                </li>)}
            </ol>}
            {booking.events_truncated && <p>{t('Showing the most recent activity.')}</p>}
        </section>
    </div>;
}

function Reschedule({ api, booking, context, busy, onBack, onConflict, onSave }: {
    api: Api; booking: Detail; context: Context; busy: boolean; onBack: () => void;
    onConflict: (failure: unknown) => void; onSave: (staff: string, utc: string) => void;
}) {
    const [staff, setStaff] = useState(booking.staff_id);
    const [date, setDate] = useState(() => businessDate(booking));
    const [utc, setUtc] = useState('');
    const availability = useRead<Availability>(api, staff && date ? `/admin/bookings/${booking.id}/availability` : undefined,
        { staff_id: staff, date, expected_version: booking.version });
    const stale = availability.error instanceof ApiError && availability.error.code.endsWith('stale_version');

    useEffect(() => {
        if (stale) onConflict(availability.error);
    }, [stale, availability.error, onConflict]);

    const next = availability.data?.slots.find(slot => slot.start_utc === utc);
    const confirmable = next && (staff !== booking.staff_id || utc !== booking.start_utc);
    return <form className="ab-booking-action-form" onSubmit={event => {
        event.preventDefault();
        if (confirmable && !busy) onSave(staff, utc);
    }}>
        <p>{t('Choose a new time in the business time zone. The existing appointment stays reserved until the change is confirmed.')}</p>
        <div className="ab-booking-filter-row">
            <CatalogSelect api={api} path="/staff" query={{ service_id: booking.service_id }} label={t('Staff member')}
                current={{ id: booking.staff_id, name: booking.staff_name }} value={staff} disabled={busy}
                onChange={value => { setStaff(value); setUtc(''); }} />
            <label className="ab-field">{t('Appointment date')}<input type="date" min={context.today} max={context.last_date} required disabled={busy}
                value={date} onChange={event => { setDate(event.currentTarget.value); setUtc(''); }} /></label>
        </div>
        <p>{context.zone}</p>
        {availability.pending && <p role="status">{t('Checking available times…')}</p>}
        {availability.error && !stale && <ReadError error={availability.error} retry={availability.refresh} />}
        {availability.data && <SlotButtons availability={availability.data} selected={utc} disabled={busy} onSelect={setUtc} />}
        <div className="ab-actions ab-booking-actions">
            <button type="submit" className="ab-button" disabled={!confirmable || busy}>{busy ? t('Saving…') : t('Confirm new appointment')}</button>
            <button type="button" className="ab-button ab-secondary" disabled={busy} onClick={onBack}>{t('Back')}</button>
        </div>
    </form>;
}
