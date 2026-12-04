import { useEffect, useState } from '@wordpress/element';
import { t, type Api } from '../../shared/api';

export type BookingStatus = 'pending' | 'confirmed' | 'cancelled' | 'completed' | 'no_show';

export interface Booking {
    id: string;
    reference: string | null;
    service_id: string;
    service_name: string;
    staff_id: string;
    staff_name: string;
    duration_minutes: number;
    start_utc: string;
    end_utc: string;
    zone: string;
    offset_seconds: number;
    status: BookingStatus;
    version: number;
    pending_age_minutes: number | null;
}

export interface Detail extends Booking {
    contact?: { customer_id: string | null; name: string | null; email: string | null; phone: string | null };
    events: {
        version: number;
        event: string;
        actor_type: string;
        old_status: BookingStatus | null;
        new_status: BookingStatus | null;
        reason_code: number | null;
        created_utc: string;
    }[];
    events_truncated: boolean;
}

export interface Page<T> {
    items: T[];
    next_cursor: string | null;
}

export interface CatalogItem {
    id: string;
    name: string;
}

export interface Context {
    today: string;
    last_date: string;
    zone: string;
    now_utc: string;
    notice_minutes: number;
    privacy_notice_version: number;
    privacy_url: string | null;
}

export interface Slot {
    start_utc: string;
    end_utc: string;
    local_label: string;
    offset_seconds: number;
}

export interface Availability {
    date: string;
    zone: string;
    slots: Slot[];
    privacy_notice_version?: number;
}

export type Query = Record<string, string | number | undefined>;

type ReadState<T> = { data?: T; error?: Error; pending: boolean };

/** Ignore responses from a superseded query or an unmounted view. */
export function useRead<T>(api: Api, path: string | undefined, query?: Query) {
    const [revision, setRevision] = useState(0);
    const [state, setState] = useState<ReadState<T> & { request: string }>({ pending: false, request: '' });
    const encoded = JSON.stringify(query ?? {});
    const request = JSON.stringify([path, encoded, revision]);

    useEffect(() => {
        if (!path) return;
        const controller = new AbortController();
        setState({ pending: true, request });
        void api<T>(path, { query: JSON.parse(encoded) as Query, signal: controller.signal }).then(data => {
            if (!controller.signal.aborted) setState({ data, pending: false, request });
        }).catch((failure: unknown) => {
            if (!controller.signal.aborted) setState({ error: errorFrom(failure), pending: false, request });
        });
        return () => controller.abort();
    }, [api, path, encoded, request]);

    const current: ReadState<T> = state.request === request ? state : { pending: Boolean(path) };
    return { ...current, refresh: () => setRevision(previous => previous + 1) };
}

export function errorFrom(failure: unknown): Error {
    return failure instanceof Error ? failure : new Error(t('The request could not be completed.'));
}

export const statuses: BookingStatus[] = ['pending', 'confirmed', 'cancelled', 'completed', 'no_show'];

export function statusLabel(status: BookingStatus): string {
    switch (status) {
        case 'pending': return t('Pending');
        case 'confirmed': return t('Confirmed');
        case 'cancelled': return t('Cancelled');
        case 'completed': return t('Completed');
        case 'no_show': return t('No-show');
    }
}

export function offsetLabel(seconds: number): string {
    const minutes = Math.abs(seconds) / 60;
    return `UTC${seconds < 0 ? '−' : '+'}${String(Math.floor(minutes / 60)).padStart(2, '0')}:${String(minutes % 60).padStart(2, '0')}`;
}

const localFormat = new Intl.DateTimeFormat(undefined, {
    dateStyle: 'medium', timeStyle: 'short', timeZone: 'UTC',
});

export function appointmentLabel(booking: Booking): string {
    // Display the recorded wall time from the booking's original offset.
    return localFormat.format(new Date(Date.parse(booking.start_utc) + booking.offset_seconds * 1000));
}

export function zoneLabel(booking: Booking): string {
    return `${booking.zone} · ${offsetLabel(booking.offset_seconds)}`;
}

export function businessDate(booking: Booking): string {
    return new Date(Date.parse(booking.start_utc) + booking.offset_seconds * 1000).toISOString().slice(0, 10);
}

export function utcDate(date = new Date()): string {
    return date.toISOString().slice(0, 10);
}

export function dayAfter(day: string, count: number): string {
    return utcDate(new Date(Date.parse(`${day}T00:00:00Z`) + count * 86_400_000));
}

export function validRange(from: string, to: string): boolean {
    if (!from || !to || from > to) return false;
    return (Date.parse(to) - Date.parse(from)) / 86_400_000 < 90;
}
