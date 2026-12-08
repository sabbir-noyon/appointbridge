import { useEffect, useId, useRef, useState } from '@wordpress/element';
import type { ReactNode } from 'react';
import { t, type Api } from '../../shared/api';
import { offsetLabel, useRead, type Availability, type CatalogItem, type Page, type Query } from './model';

export function ReadError({ error, retry }: { error: Error; retry: () => void }) {
    return <div className="ab-alert" role="alert">
        <p>{error.message}</p>
        <button type="button" className="ab-button ab-secondary" onClick={retry}>{t('Retry')}</button>
    </div>;
}

export function Drawer({ open, title, onClose, children }: {
    open: boolean; title: string; onClose: () => void; children: ReactNode;
}) {
    const dialog = useRef<HTMLDialogElement>(null);
    const heading = useRef<HTMLHeadingElement>(null);
    const titleId = useId();

    useEffect(() => {
        const element = dialog.current;
        if (!open || !element) return;
        const trigger = document.activeElement;
        element.showModal();
        heading.current?.focus();
        return () => {
            element.close();
            if (trigger instanceof HTMLElement && trigger.isConnected) trigger.focus();
            else element.closest('main')?.focus();
        };
    }, [open]);

    return <dialog ref={dialog} className="ab-booking-drawer" aria-labelledby={titleId}
        onCancel={event => { event.preventDefault(); onClose(); }}>
        <header className="ab-drawer-header">
            <h2 id={titleId} ref={heading} tabIndex={-1}>{title}</h2>
            <button className="ab-button ab-secondary" type="button" onClick={onClose}>{t('Close')}</button>
        </header>
        <div className="ab-drawer-body">{children}</div>
    </dialog>;
}

export function CatalogSelect({ api, path, query, label, value, onChange, disabled, current }: {
    api: Api; path: string | undefined; query?: Query; label: string; value: string;
    onChange: (value: string) => void; disabled?: boolean; current?: CatalogItem;
}) {
    const [cursor, setCursor] = useState<string>();
    const [previous, setPrevious] = useState<CatalogItem[]>([]);
    const select = useRef<HTMLSelectElement>(null);
    const page = useRead<Page<CatalogItem>>(api, path, { ...query, cursor, per_page: 50 });
    const rows = [...previous, ...(page.data?.items ?? [])];
    if (current && !rows.some(item => item.id === current.id)) rows.unshift(current);

    return <div className="ab-booking-picker-group">
        <label className="ab-field">{label}
            <select ref={select} required value={value} disabled={disabled || !path || (page.pending && !rows.length)} onChange={event => onChange(event.currentTarget.value)}>
                <option value="">{page.pending && !rows.length ? t('Loading…') : t('Select an option')}</option>
                {rows.map(item => <option key={item.id} value={item.id}>{item.name}</option>)}
            </select>
        </label>
        {page.data?.next_cursor && <button type="button" className="ab-button ab-secondary" disabled={disabled} onClick={event => {
            if (event.detail === 0) select.current?.focus();
            setPrevious([...previous, ...(page.data?.items ?? [])]);
            setCursor(page.data?.next_cursor ?? undefined);
        }}>{t('Load more options')}</button>}
        {page.error && <ReadError error={page.error} retry={page.refresh} />}
        {page.data && rows.length === 0 && <small role="status">{t('No active options are available.')}</small>}
    </div>;
}

export function SlotButtons({ availability, selected, disabled, onSelect }: {
    availability: Availability; selected: string; disabled?: boolean; onSelect: (utc: string) => void;
}) {
    return <fieldset className="ab-booking-slots" disabled={disabled}>
        <legend>{t('Available times')}</legend>
        <p>{availability.zone}</p>
        {availability.slots.length ? <div className="ab-booking-slot-grid">
            {availability.slots.map(slot => <button key={slot.start_utc} type="button" className="ab-button ab-secondary"
                aria-pressed={slot.start_utc === selected} onClick={() => onSelect(slot.start_utc)}>
                <span>{slot.local_label}</span><small>{offsetLabel(slot.offset_seconds)}</small>
            </button>)}
        </div> : <p role="status">{t('No times are available on this date. Select another date.')}</p>}
    </fieldset>;
}
