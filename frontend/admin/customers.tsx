import { useCallback, useState } from '@wordpress/element';
import { t } from '../shared/api';
import type { Api } from '../shared/api';
import { AccessNotice, Feedback, Paging, reviewNeeded, usePaging, useResource, useWrite } from './support';
import type { AdminModuleProps, Page } from './support';

type Customer = { id: string; name: string; email: string; version: number };
type History = { id: string; reference: string | null; service_name: string; staff_name: string; start_utc: string; zone: string; status: string };
type Profile = Customer & { phone: string | null; history: Page<History> };
type Contact = { name: string; email: string; phone: string };
type Search = { field: 'name' | 'email'; value: string };

export function Customers({ api, capabilities }: AdminModuleProps) {
	const [field, setField] = useState<Search['field']>('name');
	const [term, setTerm] = useState('');
	const [filter, setFilter] = useState<Search>();
	const [selectedId, setSelectedId] = useState<string>();
	const paging = usePaging();
	const load = useCallback((signal: AbortSignal) => filter
		? api<Page<Customer>>('/admin/customers/search', { method: 'POST', signal, body: { [filter.field]: filter.value, cursor: paging.cursor } })
		: api<Page<Customer>>('/admin/customers', { signal, query: { cursor: paging.cursor } }), [api, filter, paging.cursor]);
	const resource = useResource(load, capabilities.customers);
	if (!capabilities.customers) {
		return <AccessNotice />;
	}
	return <div className="ab-support-stack">
		<section className="ab-card" aria-label={t('Customer directory')} data-pagination-region tabIndex={-1}>
			<form className="ab-support-toolbar" onSubmit={(event) => {
				event.preventDefault();
				if (term.trim()) {
					paging.reset();
					setSelectedId(undefined);
					setFilter({ field, value: term.trim() });
				}
			}}>
				<label className="ab-field">{t('Search by')}<select value={field} onChange={(event) => {
					setField(event.currentTarget.value === 'email' ? 'email' : 'name');
				}}><option value="name">{t('Name')}</option><option value="email">{t('Exact email')}</option></select></label>
				<label className="ab-field">{field === 'email' ? t('Customer email') : t('Customer name')}
					<input type={field === 'email' ? 'email' : 'search'} autoComplete="off" required
						maxLength={field === 'email' ? 254 : 120} value={term} onChange={(event) => setTerm(event.currentTarget.value)} />
				</label>
				<button type="submit" className="ab-button">{t('Search customers')}</button>
				{filter && <button type="button" className="ab-button ab-secondary" onClick={() => {
					setTerm(''); setSelectedId(undefined); setFilter(undefined); paging.reset();
				}}>{t('Clear search')}</button>}
			</form>
			<Feedback error={resource.error} retry={resource.refresh} />
			{resource.pending && <p role="status">{t('Loading customers…')}</p>}
			{resource.data && (resource.data.items.length === 0 ? <p>{t('No customers match this view.')}</p> :
				<div className="ab-support-table"><table className="ab-table">
					<caption className="screen-reader-text">{t('Customers')}</caption>
					<thead><tr><th scope="col">{t('Name')}</th><th scope="col">{t('Email')}</th><th scope="col">{t('Action')}</th></tr></thead>
					<tbody>{resource.data.items.map((customer) => <tr key={customer.id}>
						<th scope="row">{customer.name}</th><td>{customer.email}</td>
						<td><button className="ab-button ab-secondary" type="button" aria-label={t('View customer') + ': ' + customer.name}
							onClick={() => setSelectedId(customer.id)}>{t('View profile')}</button></td>
					</tr>)}</tbody>
				</table></div>)}
			<Paging previous={paging.previous} next={resource.data?.next_cursor ? () => paging.next(resource.data!.next_cursor!) : undefined} pending={resource.pending} />
		</section>
		{selectedId && <CustomerProfile key={selectedId} api={api} id={selectedId} canEdit={capabilities.editCustomers}
			close={() => setSelectedId(undefined)} onChanged={resource.refresh} />}
	</div>;
}

function formatTime(instant: string, zone: string) {
	try {
		return new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short', timeZone: zone }).format(new Date(instant));
	} catch {
		return instant;
	}
}

function historyStatus(status: string) {
	switch (status) {
		case 'pending': return t('Pending');
		case 'confirmed': return t('Confirmed');
		case 'cancelled': return t('Cancelled');
		case 'completed': return t('Completed');
		case 'no_show': return t('No-show');
		default: return status;
	}
}

function CustomerProfile({ api, id, canEdit, close, onChanged }: {
	api: Api; id: string; canEdit: boolean; close: () => void; onChanged: () => void;
}) {
	const path = '/admin/customers/' + id;
	const paging = usePaging();
	const [editing, setEditing] = useState<Profile>();
	const [notice, setNotice] = useState('');
	const load = useCallback((signal: AbortSignal) => api<Profile>(path, { signal, query: { cursor: paging.cursor } }), [api, path, paging.cursor]);
	const resource = useResource(load);
	const profile = resource.data;
	return <section className="ab-card ab-support-stack" aria-label={t('Customer profile')} data-pagination-region tabIndex={-1}>
		<div className="ab-support-toolbar"><h2>{profile?.name ?? t('Customer profile')}</h2>
			<button type="button" className="ab-button ab-secondary" onClick={close}>{t('Close profile')}</button></div>
		<Feedback error={resource.error} retry={resource.refresh} notice={notice} />
		{resource.pending && <p role="status">{t('Loading customer profile…')}</p>}
		{profile && <>
			<dl className="ab-support-details">
				<div><dt>{t('Name')}</dt><dd>{profile.name}</dd></div>
				<div><dt>{t('Email')}</dt><dd>{profile.email}</dd></div>
				<div><dt>{t('Phone')}</dt><dd>{profile.phone || '—'}</dd></div>
			</dl>
			<p>{t('The profile groups this customer’s bookings. A profile correction leaves the contact details saved on each booking unchanged.')}</p>
			{canEdit && !editing && <div className="ab-actions"><button type="button" className="ab-button" onClick={() => {
				setNotice(''); setEditing(profile);
			}}>{t('Edit contact details')}</button></div>}
			<h3>{t('Booking history')}</h3>
			{profile.history.items.length === 0 ? <p>{t('No bookings in this customer’s history.')}</p> :
				<div className="ab-support-table"><table className="ab-table">
					<caption className="screen-reader-text">{t('Customer booking history')}</caption>
					<thead><tr><th scope="col">{t('Booking')}</th><th scope="col">{t('Appointment')}</th><th scope="col">{t('Status')}</th></tr></thead>
					<tbody>{profile.history.items.map((item) => <tr key={item.id}>
						<th scope="row"><strong>{item.service_name}</strong><small>{item.staff_name}</small>{item.reference && <small>{item.reference}</small>}</th>
						<td><time dateTime={item.start_utc}>{formatTime(item.start_utc, item.zone)}</time><small>{item.zone}</small></td>
						<td>{historyStatus(item.status)}</td>
					</tr>)}</tbody>
				</table></div>}
			<Paging previous={paging.previous} next={profile.history.next_cursor ? () => paging.next(profile.history.next_cursor!) : undefined} pending={resource.pending} />
		</>}
		{canEdit && editing && <CustomerCorrection api={api} original={editing} close={() => setEditing(undefined)}
			onSaved={() => { setEditing(undefined); setNotice(t('Customer profile saved.')); resource.refresh(); onChanged(); }} />}
	</section>;
}

function CustomerCorrection({ api, original, close, onSaved }: { api: Api; original: Profile; close: () => void; onSaved: () => void }) {
	const [base, setBase] = useState(original);
	const [changes, setChanges] = useState<Partial<Contact>>({});
	const [comparison, setComparison] = useState<Profile>();
	const [reviewing, setReviewing] = useState(false);
	const [refreshError, setRefreshError] = useState<unknown>();
	const write = useWrite();
	const path = '/admin/customers/' + original.id;
	const needsReview = write.issue !== undefined && reviewNeeded(write.issue);
	const fields: Contact = { name: base.name, email: base.email, phone: base.phone ?? '' };
	const labels = { name: t('Customer name'), email: t('Customer email'), phone: t('Customer phone') };
	const entries = Object.keys(fields) as (keyof Contact)[];
	const dirty = entries.filter((key) => changes[key] !== undefined && changes[key]?.trim() !== fields[key]);
	const valid = (changes.name ?? fields.name).trim() && (changes.email ?? fields.email).trim();
	async function refreshVersion() {
		setReviewing(true);
		setRefreshError(undefined);
		try { setComparison(await api<Profile>(path)); }
		catch (error) { setRefreshError(error); }
		finally { setReviewing(false); }
	}
	return <form className="ab-support-stack" onSubmit={(event) => {
		event.preventDefault();
		if (needsReview || reviewing || comparison || !valid || dirty.length === 0) { return; }
		const patch: Record<string, string | number | null> = { expected_version: base.version };
		for (const key of dirty) { patch[key] = changes[key]?.trim() || null; }
		void write.run(() => api(path, { method: 'PATCH', body: patch }), onSaved);
	}}>
		<h3>{t('Edit contact details')}</h3>
		<div className="ab-grid">{entries.map((key) => <label className="ab-field" key={key}>{labels[key]}
			<input autoFocus={key === 'name'} type={key === 'name' ? 'text' : key === 'email' ? 'email' : 'tel'}
				autoComplete="off" required={key !== 'phone'} maxLength={key === 'name' ? 120 : key === 'email' ? 254 : 32}
				value={changes[key] ?? fields[key]} onChange={(event) => setChanges({ ...changes, [key]: event.currentTarget.value })} />
		</label>)}</div>
		<Feedback error={write.issue} />
		<Feedback error={refreshError} />
		{comparison && <div className="ab-alert" role="status">
			<p>{t('Compare the current profile with your draft before saving again.')}</p>
			<dl className="ab-support-details">{entries.map((key) =>
				<div key={key}><dt>{labels[key]}</dt><dd>{comparison[key] || '—'}</dd></div>)}</dl>
			<button type="button" className="ab-button ab-secondary" onClick={() => {
				setBase(comparison); setComparison(undefined); write.clear();
			}}>{t('Use current version and keep my edits')}</button>
		</div>}
		<div className="ab-actions">
			{needsReview && !comparison && <button type="button" className="ab-button ab-secondary" disabled={reviewing}
				onClick={() => void refreshVersion()}>{reviewing ? t('Refreshing…') : t('Review current profile')}</button>}
			<button type="submit" className="ab-button" disabled={write.saving || needsReview || reviewing || !valid || dirty.length === 0}>
				{write.saving ? t('Saving…') : t('Save contact details')}</button>
			<button type="button" className="ab-button ab-secondary" disabled={write.saving} onClick={close}>{t('Cancel')}</button>
		</div>
	</form>;
}
