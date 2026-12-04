import { useEffect, useState } from '@wordpress/element';
import { ApiError, intentKey, t, type Api } from '../../shared/api';
import { CatalogSelect, Drawer, ReadError, SlotButtons } from './components';
import { errorFrom, useRead, type Availability, type Context } from './model';

type Payload = {
    service_id: string; staff_id: string; start_utc: string; name: string; email: string; phone?: string;
    privacy_acknowledged: true; privacy_notice_version: number;
};

type Intent = { key: string; body: Payload };
type Receipt = { reference: string; received_at: string; status: 'pending' };

const blank = { service: '', staff: '', date: '', utc: '', name: '', email: '', phone: '' };

function noticeLink(url: string | null | undefined): string | null {
    if (!url) return null;
    try {
        const result = new URL(url, location.href);
        return ['http:', 'https:'].includes(result.protocol) && result.origin === location.origin && !result.username && !result.password ? result.href : null;
    } catch {
        return null;
    }
}

export function CreateBooking({ api, open, onClose, onCreated }: {
    api: Api; open: boolean; onClose: () => void; onCreated: () => void;
}) {
    const [draft, setDraft] = useState(blank);
    const [acknowledged, setAcknowledged] = useState('');
    const [intent, setIntent] = useState<Intent>();
    const [receipt, setReceipt] = useState<Receipt>();
    const [failure, setFailure] = useState<Error>();
    const [busy, setBusy] = useState(false);
    const [waitUntil, setWaitUntil] = useState(0);
    const context = useRead<Context>(api, open && !receipt ? '/admin/bookings/context' : undefined);
    const policy = context.data;
    const privacy = noticeLink(policy?.privacy_url);
    const noticeVersion = privacy && policy ? `${policy.privacy_notice_version}:${privacy}` : '';
    const available = useRead<Availability>(api, open && privacy && draft.service && draft.staff && draft.date && !intent && !receipt ? '/availability' : undefined,
        { service_id: draft.service, staff_id: draft.staff, date: draft.date });

    useEffect(() => {
        if (!waitUntil) return;
        const timer = window.setTimeout(() => setWaitUntil(0), Math.max(0, waitUntil - Date.now()));
        return () => window.clearTimeout(timer);
    }, [waitUntil]);

    const refreshNotice = () => {
        setAcknowledged('');
        setDraft(previous => ({ ...previous, utc: '' }));
        context.refresh();
        available.refresh();
    };

    const reset = () => {
        setDraft(blank);
        setAcknowledged('');
        setIntent(undefined);
        setReceipt(undefined);
        setFailure(undefined);
        setWaitUntil(0);
    };

    const slot = available.data?.slots.find(value => value.start_utc === draft.utc);
    const currentNotice = !available.data?.privacy_notice_version || available.data.privacy_notice_version === policy?.privacy_notice_version;
    const send = async () => {
        if (busy || waitUntil) return;
        let request = intent;
        if (!request) {
            if (!slot || !noticeVersion || acknowledged !== noticeVersion || !policy || !currentNotice) return;
            request = {
                key: intentKey(Date.parse(policy.now_utc)),
                body: {
                    service_id: draft.service, staff_id: draft.staff, start_utc: draft.utc,
                    name: draft.name, email: draft.email, ...(draft.phone ? { phone: draft.phone } : {}),
                    privacy_acknowledged: true, privacy_notice_version: policy.privacy_notice_version,
                },
            };
        }
        setBusy(true);
        setFailure(undefined);
        try {
            const result = await api<Receipt>('/admin/bookings', { method: 'POST', key: request.key, body: request.body });
            if (typeof result.reference !== 'string' || !/^[a-f0-9]{32}$/i.test(result.reference) || result.status !== 'pending') {
                throw new ApiError('invalid_response', 0, t('The booking receipt could not be confirmed.'));
            }
            reset();
            setReceipt(result);
            onCreated();
        } catch (error) {
            setFailure(errorFrom(error));
            if (!intent && error instanceof ApiError && error.code.endsWith('notice_unavailable')) {
                refreshNotice();
            } else if (!(error instanceof ApiError) || error.status === 0 || error.status >= 500 || intent) {
                // Keep the original key and payload private in memory until a receipt can be recovered.
                setIntent(request);
            } else if (error.code.endsWith('slot_unavailable')) {
                setDraft(previous => ({ ...previous, utc: '' }));
                available.refresh();
            } else if (error.code.endsWith('policy_conflict')) {
                refreshNotice();
            }
            if (error instanceof ApiError && error.retryAfter) setWaitUntil(Date.now() + error.retryAfter * 1000);
        } finally {
            setBusy(false);
        }
    };

    return <Drawer open={open} title={t('New booking')} onClose={() => {
        if (busy) return;
        if (receipt) reset();
        onClose();
    }}>
        {receipt && <div className="ab-booking-message" role="status">
            <h3>{t('Booking request recorded')}</h3>
            <p>{t('The booking is pending.')}</p>
            <p className="ab-booking-reference"><strong>{receipt.reference}</strong></p>
            <button className="ab-button ab-secondary" type="button" onClick={reset}>{t('Create another booking')}</button>
        </div>}
        {!receipt && intent && <div className="ab-booking-message">
            <h3>{t('Booking result not confirmed')}</h3>
            <p>{t('Retry the original request to recover its result. Closing this drawer keeps the request available while you remain on the Bookings page.')}</p>
            {failure && <p className="ab-alert" role="alert">{failure.message}</p>}
            {waitUntil !== 0 && <p role="status">{t('The service asked you to wait before trying again.')}</p>}
            <button className="ab-button" type="button" onClick={() => void send()} disabled={busy || waitUntil !== 0}>
                {busy ? t('Checking request…') : t('Retry the same request')}
            </button>
        </div>}
        {!receipt && !intent && <>
            {context.pending && <p role="status">{t('Loading booking settings…')}</p>}
            {context.error && <ReadError error={context.error} retry={context.refresh} />}
            {policy && !privacy && <p className="ab-alert" role="alert">{t('Set a published privacy policy before collecting contact information for a new booking.')}</p>}
            {policy && privacy && <form className="ab-booking-create" onSubmit={event => { event.preventDefault(); void send(); }}>
                {failure && <p className="ab-alert" role="alert">{failure.message}</p>}
                <fieldset className="ab-booking-action-form" disabled={busy}>
                    <legend>{t('Appointment')}</legend>
                    <p>{t('Business time zone')}: <strong>{policy.zone}</strong></p>
                    <p>{t('Minimum notice (minutes)')}: {policy.notice_minutes}</p>
                    <div className="ab-booking-filter-row">
                        <CatalogSelect api={api} path={open ? '/services' : undefined} label={t('Service')} value={draft.service}
                            onChange={value => setDraft({ ...draft, service: value, staff: '', utc: '' })} />
                        <CatalogSelect key={draft.service} api={api} path={open && draft.service ? '/staff' : undefined}
                            query={{ service_id: draft.service }} label={t('Staff member')} value={draft.staff}
                            onChange={value => setDraft({ ...draft, staff: value, utc: '' })} />
                        <label className="ab-field">{t('Appointment date')}
                            <input type="date" min={policy.today} max={policy.last_date} required value={draft.date}
                                onChange={event => setDraft({ ...draft, date: event.currentTarget.value, utc: '' })} />
                        </label>
                    </div>
                    {available.pending && <p role="status">{t('Checking available times…')}</p>}
                    {available.error && <ReadError error={available.error} retry={available.refresh} />}
                    {available.data && <SlotButtons availability={available.data} selected={draft.utc} onSelect={utc => setDraft({ ...draft, utc })} />}
                </fieldset>
                <fieldset className="ab-booking-action-form" disabled={busy}>
                    <legend>{t('Booking contact')}</legend>
                    <div className="ab-booking-filter-row">
                        <label className="ab-field">{t('Name')}<input required maxLength={120} value={draft.name} autoComplete="off"
                            onChange={event => setDraft({ ...draft, name: event.currentTarget.value })} /></label>
                        <label className="ab-field">{t('Email')}<input type="email" required maxLength={254} value={draft.email} autoComplete="off"
                            onChange={event => setDraft({ ...draft, email: event.currentTarget.value })} /></label>
                        <label className="ab-field">{t('Phone (optional)')}<input type="tel" maxLength={32} value={draft.phone} autoComplete="off"
                            onChange={event => setDraft({ ...draft, phone: event.currentTarget.value })} /></label>
                    </div>
                    <p><a href={privacy} target="_blank" rel="noopener noreferrer">{t('Read the current privacy notice (opens in a new tab)')}</a></p>
                    <label className="ab-booking-check"><input required type="checkbox" checked={acknowledged === noticeVersion}
                        onChange={event => setAcknowledged(event.currentTarget.checked ? noticeVersion : '')} />{t('The customer has acknowledged this privacy notice.')}</label>
                </fieldset>
                {!currentNotice && <div role="alert" className="ab-alert">
                    <p>{t('The privacy notice changed. Refresh the booking information and review the current notice.')}</p>
                    <button type="button" className="ab-button ab-secondary" onClick={refreshNotice}>{t('Refresh booking information')}</button>
                </div>}
                {waitUntil !== 0 && <p role="status">{t('The service asked you to wait before trying again.')}</p>}
                <div className="ab-actions ab-booking-actions">
                    <button type="submit" className="ab-button" disabled={busy || waitUntil !== 0 || !slot || !currentNotice || acknowledged !== noticeVersion}>
                        {busy ? t('Creating booking…') : t('Create booking')}
                    </button>
                    <button type="button" className="ab-button ab-secondary" disabled={busy} onClick={onClose}>{t('Back')}</button>
                </div>
            </form>}
        </>}
    </Drawer>;
}
