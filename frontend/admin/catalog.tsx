import { useCallback, useEffect, useState } from '@wordpress/element';
import { t } from '../shared/api';
import type { Api } from '../shared/api';
import {
	AccessNotice, Feedback, Paging, reviewNeeded, usePaging, useResource, useWrite,
} from './support';
import type { AdminModuleProps, Page } from './support';

type NamedRecord = { id: string; name: string; active: boolean };
type ServiceRecord = NamedRecord & { description: string; display_price: string | null; duration_minutes: number };
type StaffRecord = NamedRecord & { service_ids: string[] };
type Entity = 'services' | 'staff';
type TimeWindow = { start_minute: number; end_minute: number };
type Week = Record<number, TimeWindow[]>;
type Override = { date: string; mode: 'closed' | 'replace'; windows: TimeWindow[] };
type Schedule = { weekly: Week; overrides: Override[] };

const durations = Array.from({ length: 16 }, (_, index) => 15 * (index + 1));

function useCatalog<T extends NamedRecord>(api: Api, entity: Entity, enabled: boolean) {
	const paging = usePaging();
	const [filter, setFilter] = useState('');
	const load = useCallback((signal: AbortSignal) => api<Page<T>>('/admin/' + entity, {
		signal, query: { active: filter || undefined, cursor: paging.cursor },
	}), [api, entity, filter, paging.cursor]);
	const resource = useResource(load, enabled);
	return {
		resource, paging, filter,
		changeFilter: (value: string) => { setFilter(value); paging.reset(); },
	};
}

function ActiveFilter({ value, onChange }: { value: string; onChange: (value: string) => void }) {
	return <label className="ab-field">{t('Status')}
		<select value={value} onChange={(event) => onChange(event.currentTarget.value)}>
			<option value="">{t('All statuses')}</option>
			<option value="1">{t('Active')}</option>
			<option value="0">{t('Inactive')}</option>
		</select>
	</label>;
}

function RecordState({ active }: { active: boolean }) {
	return <span className={'ab-record-state ' + (active ? 'ab-record-active' : 'ab-record-inactive')}>
		{active ? t('Active') : t('Inactive')}
	</span>;
}

function EditFeedback({ issue, onReview }: { issue: unknown; onReview: () => void }) {
	return <>
		<Feedback error={issue} />
		{reviewNeeded(issue) && issue !== undefined && <div className="ab-actions">
			<span>{t('Refresh and check the current value before repeating this change.')}</span>
			<button type="button" className="ab-button ab-secondary" onClick={onReview}>{t('Refresh catalog')}</button>
		</div>}
	</>;
}

export function Services({ api, capabilities }: AdminModuleProps) {
	const { resource, paging, filter, changeFilter } = useCatalog<ServiceRecord>(api, 'services', capabilities.catalog);
	const [editor, setEditor] = useState<ServiceRecord | 'new'>();
	const [notice, setNotice] = useState('');
	if (!capabilities.catalog) {
		return <AccessNotice />;
	}
	return <div className="ab-support-stack">
		<section className="ab-card" aria-label={t('Service catalog')} data-pagination-region tabIndex={-1}>
			<div className="ab-support-toolbar">
				<ActiveFilter value={filter} onChange={changeFilter} />
				<button type="button" className="ab-button" onClick={() => { setNotice(''); setEditor('new'); }}>{t('Add service')}</button>
			</div>
			<Feedback error={resource.error} retry={resource.refresh} notice={notice} />
			{resource.pending && <p role="status">{t('Loading services…')}</p>}
			{resource.data && (resource.data.items.length === 0 ? <p>{t('No services match this view.')}</p> :
				<div className="ab-support-table"><table className="ab-table">
					<caption className="screen-reader-text">{t('Services')}</caption>
					<thead><tr><th scope="col">{t('Service')}</th><th scope="col">{t('Duration')}</th>
						<th scope="col">{t('Informational price')}</th><th scope="col">{t('Status')}</th><th scope="col">{t('Action')}</th></tr></thead>
					<tbody>{resource.data.items.map((service) => <tr key={service.id}>
						<th scope="row"><strong>{service.name}</strong>{service.description && <small>{service.description}</small>}</th>
						<td>{service.duration_minutes} {t('minutes')}</td><td>{service.display_price || '—'}</td>
						<td><RecordState active={service.active} /></td>
						<td><button type="button" className="ab-button ab-secondary" aria-label={t('Edit service') + ': ' + service.name}
							onClick={() => { setNotice(''); setEditor(service); }}>{t('Edit')}</button></td>
					</tr>)}</tbody>
				</table></div>)}
			<Paging previous={paging.previous} next={resource.data?.next_cursor ? () => paging.next(resource.data!.next_cursor!) : undefined} pending={resource.pending} />
		</section>
		{editor && <ServiceEditor key={editor === 'new' ? editor : editor.id} api={api} record={editor === 'new' ? undefined : editor}
			close={() => setEditor(undefined)} refresh={resource.refresh} onSaved={() => {
				setEditor(undefined); setNotice(t('Service saved.')); resource.refresh();
			}} />}
	</div>;
}

function ServiceEditor({ api, record, close, refresh, onSaved }: {
	api: Api; record?: ServiceRecord; close: () => void; refresh: () => void; onSaved: () => void;
}) {
	const [draft, setDraft] = useState({
		name: record?.name ?? '', description: record?.description ?? '',
		display_price: record?.display_price ?? '', duration_minutes: record?.duration_minutes ?? 30,
		active: record?.active ?? true,
	});
	const write = useWrite();
	const needsReview = write.issue !== undefined && reviewNeeded(write.issue);
	const values = { ...draft, name: draft.name.trim(), display_price: draft.display_price.trim() || null };
	const changes = record ? Object.fromEntries(
		(Object.keys(values) as (keyof typeof values)[])
			.filter((key) => values[key] !== record[key])
			.map((key) => [key, values[key]]),
	) : values;
	const dirty = Object.keys(changes).length > 0;
	return <section className="ab-card" aria-label={record ? t('Edit service') : t('New service')}>
		<h2>{record ? t('Edit service') : t('New service')}</h2>
		<form onSubmit={(event) => {
			event.preventDefault();
			if (!values.name || !dirty || needsReview) { return; }
			void write.run(() => api(record ? '/admin/services/' + record.id : '/admin/services', {
				method: record ? 'PATCH' : 'POST',
				body: changes,
			}), onSaved);
		}}>
			<div className="ab-grid">
				<label className="ab-field">{t('Service name')}<input autoFocus required maxLength={120} value={draft.name}
					onChange={(event) => setDraft({ ...draft, name: event.currentTarget.value })} /></label>
				<label className="ab-field">{t('Duration')}<select value={draft.duration_minutes}
					onChange={(event) => setDraft({ ...draft, duration_minutes: Number(event.currentTarget.value) })}>
					{durations.map((minutes) => <option key={minutes} value={minutes}>{minutes} {t('minutes')}</option>)}
				</select></label>
				<label className="ab-field">{t('Informational price')}<input maxLength={32} value={draft.display_price}
					onChange={(event) => setDraft({ ...draft, display_price: event.currentTarget.value })} /></label>
				<label className="ab-field">{t('Description')}<textarea maxLength={2000} rows={3} value={draft.description}
					onChange={(event) => setDraft({ ...draft, description: event.currentTarget.value })} /></label>
			</div>
			<label className="ab-support-check"><input type="checkbox" checked={draft.active}
				onChange={(event) => setDraft({ ...draft, active: event.currentTarget.checked })} />{t('Active service')}</label>
			{record && <p>{t('Existing bookings keep the service details recorded when they were made.')}</p>}
			<EditFeedback issue={write.issue} onReview={() => { refresh(); close(); }} />
			<div className="ab-actions">
				<button type="submit" className="ab-button" disabled={write.saving || !dirty || needsReview}>{write.saving ? t('Saving…') : t('Save service')}</button>
				<button type="button" className="ab-button ab-secondary" onClick={close} disabled={write.saving}>{t('Cancel')}</button>
			</div>
		</form>
	</section>;
}

export function Staff({ api, capabilities, businessZone }: AdminModuleProps) {
	const { resource, paging, filter, changeFilter } = useCatalog<StaffRecord>(api, 'staff', capabilities.catalog);
	const [editing, setEditing] = useState<StaffRecord | 'new'>();
	const [schedule, setSchedule] = useState<StaffRecord>();
	const [notice, setNotice] = useState('');
	if (!capabilities.catalog) {
		return <AccessNotice />;
	}
	return <div className="ab-support-stack">
		<section className="ab-card" aria-label={t('Staff directory')} data-pagination-region tabIndex={-1}>
			<div className="ab-support-toolbar">
				<ActiveFilter value={filter} onChange={changeFilter} />
				<button type="button" className="ab-button" onClick={() => { setNotice(''); setSchedule(undefined); setEditing('new'); }}>{t('Add staff member')}</button>
			</div>
			<Feedback error={resource.error} retry={resource.refresh} notice={notice} />
			{resource.pending && <p role="status">{t('Loading staff…')}</p>}
			{resource.data && (resource.data.items.length === 0 ? <p>{t('No staff match this view.')}</p> :
				<div className="ab-support-table"><table className="ab-table">
					<caption className="screen-reader-text">{t('Staff')}</caption>
					<thead><tr><th scope="col">{t('Staff member')}</th><th scope="col">{t('Assigned services')}</th>
						<th scope="col">{t('Status')}</th><th scope="col">{t('Actions')}</th></tr></thead>
					<tbody>{resource.data.items.map((person) => <tr key={person.id}>
						<th scope="row">{person.name}</th><td>{person.service_ids.length}</td><td><RecordState active={person.active} /></td>
						<td><div className="ab-actions">
							<button type="button" className="ab-button ab-secondary" aria-label={t('Edit staff member') + ': ' + person.name}
								onClick={() => { setNotice(''); setSchedule(undefined); setEditing(person); }}>{t('Edit')}</button>
							<button type="button" className="ab-button ab-secondary" aria-label={t('Edit schedule') + ': ' + person.name}
								onClick={() => { setNotice(''); setEditing(undefined); setSchedule(person); }}>{t('Schedule')}</button>
						</div></td>
					</tr>)}</tbody>
				</table></div>)}
			<Paging previous={paging.previous} next={resource.data?.next_cursor ? () => paging.next(resource.data!.next_cursor!) : undefined} pending={resource.pending} />
		</section>
		{editing && <StaffEditor key={editing === 'new' ? editing : editing.id} api={api} record={editing === 'new' ? undefined : editing}
			close={() => setEditing(undefined)} refresh={resource.refresh} onSaved={() => {
				setEditing(undefined); setNotice(t('Staff member saved.')); resource.refresh();
			}} />}
		{schedule && <ScheduleEditor key={schedule.id} api={api} person={schedule} zone={businessZone} close={() => setSchedule(undefined)} />}
	</div>;
}

function StaffEditor({ api, record, close, refresh, onSaved }: {
	api: Api; record?: StaffRecord; close: () => void; refresh: () => void; onSaved: () => void;
}) {
	const [name, setName] = useState(record?.name ?? '');
	const [active, setActive] = useState(record?.active ?? true);
	const [assigned, setAssigned] = useState(record?.service_ids ?? []);
	const paging = usePaging();
	const load = useCallback((signal: AbortSignal) => api<Page<ServiceRecord>>('/admin/services', {
		query: { cursor: paging.cursor }, signal,
	}), [api, paging.cursor]);
	const resource = useResource(load);
	const write = useWrite();
	const needsReview = write.issue !== undefined && reviewNeeded(write.issue);
	const tooMany = assigned.length > 100;
	const changes: { name?: string; active?: boolean; service_ids?: string[] } = {};
	if (!record || name.trim() !== record.name) { changes.name = name.trim(); }
	if (!record || active !== record.active) { changes.active = active; }
	if (!record || assigned.length !== record.service_ids.length || assigned.some((id) => !record.service_ids.includes(id))) {
		changes.service_ids = assigned;
	}
	const dirty = Object.keys(changes).length > 0;
	return <section className="ab-card" aria-label={record ? t('Edit staff member') : t('New staff member')}>
		<h2>{record ? t('Edit staff member') : t('New staff member')}</h2>
		<form onSubmit={(event) => {
			event.preventDefault();
			if (tooMany || !name.trim() || !dirty || needsReview) { return; }
			void write.run(() => api(record ? '/admin/staff/' + record.id : '/admin/staff', {
				method: record ? 'PATCH' : 'POST', body: changes,
			}), onSaved);
		}}>
			<label className="ab-field">{t('Staff name')}<input autoFocus required maxLength={120} value={name}
				onChange={(event) => setName(event.currentTarget.value)} /></label>
			<label className="ab-support-check"><input type="checkbox" checked={active} onChange={(event) => setActive(event.currentTarget.checked)} />{t('Active staff member')}</label>
			<fieldset className="ab-support-fieldset" data-pagination-region tabIndex={-1}>
				<legend>{t('Assigned services')}</legend>
				<Feedback error={resource.error} retry={resource.refresh} />
				{resource.pending && <p role="status">{t('Loading services…')}</p>}
				{resource.data?.items.length === 0 && <p>{t('Add a service to the catalog before assigning it.')}</p>}
				{resource.data?.items.map((service) => <label className="ab-support-check" key={service.id}>
					<input type="checkbox" checked={assigned.includes(service.id)} onChange={(event) => {
						const checked = event.currentTarget.checked;
						setAssigned((prior) => checked ? [...prior, service.id] : prior.filter((id) => id !== service.id));
					}} />
					<span>{service.name}{!service.active && <small> {t('(Inactive)')}</small>}</span>
				</label>)}
				<p role="status">{assigned.length} {t('selected across all pages')}</p>
				{tooMany && <p role="alert">{t('Select at most 100 services.')}</p>}
				<Paging previous={paging.previous} next={resource.data?.next_cursor ? () => paging.next(resource.data!.next_cursor!) : undefined} pending={resource.pending} />
			</fieldset>
			<EditFeedback issue={write.issue} onReview={() => { refresh(); close(); }} />
			<div className="ab-actions"><button type="submit" className="ab-button" disabled={write.saving || tooMany || !dirty || needsReview}>{write.saving ? t('Saving…') : t('Save staff member')}</button>
				<button type="button" className="ab-button ab-secondary" onClick={close} disabled={write.saving}>{t('Cancel')}</button></div>
		</form>
	</section>;
}

function localDate(zone?: string) {
	try {
		const parts = new Intl.DateTimeFormat('en-CA', { timeZone: zone, year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(new Date());
		return ['year', 'month', 'day'].map((unit) => parts.find((part) => part.type === unit)?.value).join('-');
	} catch {
		return new Date().toISOString().slice(0, 10);
	}
}

function datePlus(date: string, days: number) {
	const timestamp = Date.parse(date + 'T00:00:00Z');
	return Number.isFinite(timestamp) ? new Date(timestamp + days * 86_400_000).toISOString().slice(0, 10) : date;
}

function timeText(minutes: number) {
	return String(Math.floor(minutes / 60)).padStart(2, '0') + ':' + String(minutes % 60).padStart(2, '0');
}

function windowsOverlap(windows: TimeWindow[]) {
	const sorted = [...windows].sort((left, right) => left.start_minute - right.start_minute);
	return sorted.some((window, index) => window.start_minute >= window.end_minute ||
		(index > 0 && window.start_minute < sorted[index - 1].end_minute));
}

function WindowEditor({ title, value, change }: { title: string; value: TimeWindow[]; change: (value: TimeWindow[]) => void }) {
	const nextStart = Array.from({ length: 96 }, (_, index) => index * 15).find((minute) =>
		!value.some((window) => window.start_minute < minute + 15 && window.end_minute > minute));
	return <fieldset className="ab-support-fieldset">
		<legend>{title}</legend>
		{value.length === 0 && <p>{t('Closed')}</p>}
		{value.map((window, index) => <div className="ab-support-window" key={index}>
			{(['start_minute', 'end_minute'] as const).map((key) => {
				const end = key === 'end_minute';
				return <label className="ab-field" key={key}>{end ? t('End time') : t('Start time')}
					<select value={window[key]} onChange={(event) => {
						const minute = Number(event.currentTarget.value);
						change(value.map((row, position) => position === index ? { ...row, [key]: minute } : row));
					}}>
						{Array.from({ length: 96 }, (_, step) => 15 * (step + (end ? 1 : 0)))
							.map((minute) => <option value={minute} key={minute}>{timeText(minute)}</option>)}
					</select></label>;
			})}
			<button type="button" className="ab-button ab-secondary"
				onClick={() => change(value.filter((_, position) => position !== index))}
				aria-label={t('Remove working window') + ' ' + String(index + 1)}>{t('Remove')}</button>
		</div>)}
		<button type="button" className="ab-button ab-secondary" disabled={nextStart === undefined || value.length >= 96}
			onClick={() => {
				if (nextStart !== undefined) {
					change([...value, { start_minute: nextStart, end_minute: nextStart + 15 }]);
				}
			}}>{t('Add working window')}</button>
	</fieldset>;
}

function ScheduleEditor({ api, person, zone, close }: { api: Api; person: StaffRecord; zone?: string; close: () => void }) {
	const today = localDate(zone);
	const [range, setRange] = useState({ from: today, to: datePlus(today, 30) });
	const path = '/admin/staff/' + person.id + '/schedule';
	const validRange = Boolean(range.from && range.to && range.to >= range.from && range.to <= datePlus(range.from, 90));
	const load = useCallback((signal: AbortSignal) => api<Schedule>(path, { signal, query: range }), [api, path, range]);
	const resource = useResource(load, validRange);
	const [weekly, setWeekly] = useState<Week>();
	// Preserve the loaded weekly editor while changing the dated range.
	useEffect(() => {
		if (resource.data) { setWeekly(resource.data.weekly); }
	}, [resource.data]);
	const schedule = resource.data;
	return <section className="ab-card ab-support-stack" aria-label={t('Staff schedule')}>
		<div className="ab-support-toolbar">
			<div><h2>{person.name}</h2><p>{zone ? t('Business time zone') + ': ' + zone : t('All schedules use the business time zone.')}</p></div>
			<button type="button" className="ab-button ab-secondary" onClick={close}>{t('Close schedule')}</button>
		</div>
		{resource.pending && <p role="status">{t('Loading schedule…')}</p>}
		<Feedback error={resource.error} retry={resource.refresh} />
		{(schedule || weekly) && <WeeklyEditor api={api} path={path} original={schedule?.weekly ?? weekly!}
			refresh={resource.refresh} loadCurrent={() => api<Schedule>(path, { query: { from: today, to: today } })} />}
		<section aria-label={t('Dated overrides')} className="ab-support-stack">
			<h3>{t('Dated overrides')}</h3>
			<p>{t('A dated override replaces the weekly hours for that date. Removing it restores the weekly hours.')}</p>
			<div className="ab-grid">
				<label className="ab-field">{t('Show overrides from')}<input type="date" min="2000-01-01" max="2099-12-31" value={range.from}
					onChange={(event) => setRange({ ...range, from: event.currentTarget.value })} /></label>
				<label className="ab-field">{t('Show overrides to')}<input type="date" min="2000-01-01" max="2099-12-31" value={range.to}
					onChange={(event) => setRange({ ...range, to: event.currentTarget.value })} /></label>
			</div>
			{!validRange && <p className="ab-alert" role="alert">{t('Choose a date range of up to 90 days.')}</p>}
			{(schedule || weekly) && <DatedEditor api={api} path={path} existing={schedule?.overrides} initialDate={today} refresh={resource.refresh} />}
		</section>
	</section>;
}

function WeeklyEditor({ api, path, original, refresh, loadCurrent }: { api: Api; path: string; original: Week; refresh: () => void; loadCurrent: () => Promise<Schedule> }) {
	const [weekly, setWeekly] = useState(original);
	const write = useWrite();
	const [notice, setNotice] = useState('');
	const invalid = Object.values(weekly).some(windowsOverlap);
	const needsReview = write.issue !== undefined && reviewNeeded(write.issue);
	const weekdays = [t('Monday'), t('Tuesday'), t('Wednesday'), t('Thursday'), t('Friday'), t('Saturday'), t('Sunday')];
	return <form className="ab-support-stack" onSubmit={(event) => {
		event.preventDefault();
		if (invalid || needsReview) { return; }
		setNotice('');
		void write.run(() => api(path, { method: 'PATCH', body: { weekly } }), () => { setNotice(t('Weekly schedule saved.')); refresh(); });
	}}>
		<h3>{t('Weekly working hours')}</h3>
		<div className="ab-support-window-grid">{weekdays.map((label, index) => <WindowEditor key={label} title={label}
			value={weekly[index + 1] ?? []} change={(windows) => setWeekly({ ...weekly, [index + 1]: windows })} />)}</div>
		{invalid && <p className="ab-alert" role="alert">{t('Each working window must end after it starts and cannot overlap another window.')}</p>}
		<Feedback error={write.issue} notice={notice} />
		<div className="ab-actions">
			<button type="submit" className="ab-button" disabled={write.saving || invalid || needsReview}>{write.saving ? t('Saving…') : t('Save weekly hours')}</button>
			{needsReview && <button type="button" className="ab-button ab-secondary" disabled={write.saving}
				onClick={() => { void write.run(loadCurrent, (current) => { setWeekly(current.weekly); refresh(); }); }}>{t('Reload current hours')}</button>}
		</div>
	</form>;
}

function DatedEditor({ api, path, existing, initialDate, refresh }: { api: Api; path: string; existing?: Override[]; initialDate: string; refresh: () => void }) {
	const [date, setDate] = useState(initialDate);
	const [mode, setMode] = useState<Override['mode']>('closed');
	const [windows, setWindows] = useState<TimeWindow[]>([]);
	const [removing, setRemoving] = useState<string>();
	const [notice, setNotice] = useState('');
	const write = useWrite();
	const needsReview = write.issue !== undefined && reviewNeeded(write.issue);
	const invalid = mode === 'replace' && (windows.length === 0 || windowsOverlap(windows));
	const announce = (message: string) => { setNotice(message); setRemoving(undefined); refresh(); };
	return <div className="ab-support-stack">
		{existing && (existing.length === 0 ? <p>{t('No overrides in this range.')}</p> : <ul className="ab-support-overrides">
			{existing.map((item) => <li key={item.date}>
				<div><strong>{item.date}</strong> <span>{item.mode === 'closed' ? t('Closed') : item.windows.map((window) =>
					timeText(window.start_minute) + '–' + timeText(window.end_minute)).join(', ')}</span></div>
				<div className="ab-actions">
					<button type="button" className="ab-button ab-secondary" onClick={() => {
						setDate(item.date); setMode(item.mode); setWindows(item.windows); setRemoving(undefined); setNotice(''); write.clear();
					}}>{t('Edit override')}</button>
					<button type="button" className="ab-button ab-secondary" disabled={write.saving || needsReview}
						onClick={() => setRemoving(item.date)}>{t('Restore weekly hours')}</button>
				</div>
				{removing === item.date && <div className="ab-alert" role="group" aria-label={t('Confirm schedule restoration')}>
					<p>{t('Restore the normal weekly hours for this date?')}</p>
					<div className="ab-actions">
						<button type="button" className="ab-button" disabled={write.saving} onClick={() => {
							void write.run(() => api(path + '/' + item.date, { method: 'DELETE' }), () => announce(t('Weekly hours restored.')));
						}}>{t('Restore hours')}</button>
						<button type="button" className="ab-button ab-secondary" disabled={write.saving} onClick={() => setRemoving(undefined)}>{t('Cancel')}</button>
					</div>
				</div>}
			</li>)}
		</ul>)}
		<form className="ab-support-stack" onSubmit={(event) => {
			event.preventDefault();
			if (!date || invalid || needsReview) { return; }
			setNotice('');
			void write.run(() => api(path, { method: 'PATCH', body: { date, windows: mode === 'closed' ? [] : windows } }),
				() => announce(t('Dated override saved.')));
		}}>
			<div className="ab-grid">
				<label className="ab-field">{t('Override date')}<input type="date" required min="2000-01-01" max="2099-12-31" value={date}
					onChange={(event) => setDate(event.currentTarget.value)} /></label>
				<label className="ab-field">{t('Override type')}<select value={mode} onChange={(event) =>
					setMode(event.currentTarget.value === 'closed' ? 'closed' : 'replace')}>
					<option value="closed">{t('Close for the day')}</option><option value="replace">{t('Replace working hours')}</option>
				</select></label>
			</div>
			{mode === 'replace' && <WindowEditor title={t('Replacement working hours')} value={windows} change={setWindows} />}
			{invalid && <p className="ab-alert" role="alert">{t('Add working windows with valid times and no overlaps.')}</p>}
			<Feedback error={write.issue} notice={notice} />
			<div className="ab-actions">
				<button type="submit" className="ab-button" disabled={write.saving || invalid || needsReview}>{write.saving ? t('Saving…') : t('Save dated override')}</button>
				{needsReview && <button type="button" className="ab-button ab-secondary" disabled={write.saving} onClick={() => {
					const currentDate = removing ?? date;
					void write.run(() => api<Schedule>(path, { query: { from: currentDate, to: currentDate } }), (current) => {
						const item = current.overrides.find((override) => override.date === currentDate);
						setDate(currentDate); setMode(item?.mode ?? 'closed'); setWindows(item?.windows ?? []);
						setRemoving(undefined); setNotice(t('Current override refreshed.')); refresh();
					});
				}}>{t('Refresh overrides')}</button>}
			</div>
		</form>
	</div>;
}
