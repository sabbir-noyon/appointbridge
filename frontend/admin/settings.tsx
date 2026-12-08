import { useCallback, useState } from '@wordpress/element';
import { t } from '../shared/api';
import type { Api } from '../shared/api';
import { AccessNotice, Feedback, reviewNeeded, useResource, useWrite } from './support';
import type { AdminModuleProps } from './support';
import { NotificationJobs } from './notification-jobs';

type NumericPolicy =
	'horizon_days' | 'notice_minutes' | 'retention_days' | 'privacy_notice_version'
	| 'read_ip_limit' | 'create_ip_limit' | 'create_site_limit' | 'create_email_limit'
	| 'replay_ip_limit' | 'read_site_limit' | 'pending_day_limit' | 'pending_site_limit';

type BusinessPolicy = Record<NumericPolicy, number> & {
	zone: string; business_name: string; purge_on_uninstall: boolean; mail_template_mask: number;
};
type Range = { min: number; max: number };

const ranges: Record<NumericPolicy, Range> = {
	horizon_days: { min: 0, max: 90 },
	notice_minutes: { min: 0, max: 1440 },
	retention_days: { min: 1, max: 3650 },
	privacy_notice_version: { min: 1, max: 4294967295 },
	read_ip_limit: { min: 1, max: 6000 },
	create_ip_limit: { min: 1, max: 1000 },
	create_site_limit: { min: 1, max: 10000 },
	create_email_limit: { min: 1, max: 1000 },
	replay_ip_limit: { min: 1, max: 6000 },
	read_site_limit: { min: 1, max: 60000 },
	pending_day_limit: { min: 1, max: 96 },
	pending_site_limit: { min: 1, max: 10000 },
};

const endpoint = '/admin/settings';

function useSettings(api: Api, allowed: boolean) {
	const load = useCallback((signal: AbortSignal) => api<BusinessPolicy>(endpoint, { signal }), [api]);
	return useResource(load, allowed);
}

function useSettingsWrite(api: Api, refresh: () => void) {
	const write = useWrite();
	const [notice, setNotice] = useState('');
	const needsReview = write.issue !== undefined && reviewNeeded(write.issue);
	function save(body: object, apply: (current: BusinessPolicy) => void) {
		setNotice('');
		void write.run(() => api<BusinessPolicy>(endpoint, { method: 'PATCH', body }), (current) => {
			apply(current);
			setNotice(t('Changes saved.'));
			refresh();
		});
	}
	function review(apply: (current: BusinessPolicy) => void) {
		setNotice('');
		void write.run(() => api<BusinessPolicy>(endpoint), (current) => {
			apply(current);
			setNotice(t('Current settings refreshed. Review them before saving again.'));
			refresh();
		});
	}
	return { saving: write.saving, issue: write.issue, needsReview, notice, save, review };
}

function PreferenceActions({ state, label, changed, valid, review }: {
	state: ReturnType<typeof useSettingsWrite>; label: string; changed: boolean; valid?: boolean; review: () => void;
}) {
	return <>
		<Feedback error={state.issue} notice={state.notice} />
		<div className="ab-actions">
			<button type="submit" className="ab-button" disabled={state.saving || !changed || state.needsReview || valid === false}>
				{state.saving ? t('Saving…') : label}
			</button>
			{state.needsReview && <button type="button" className="ab-button ab-secondary" disabled={state.saving}
				onClick={review}>{t('Refresh current settings')}</button>}
		</div>
	</>;
}

export function Notifications({ api, capabilities }: AdminModuleProps) {
	const resource = useSettings(api, capabilities.settings);
	if (!capabilities.settings && !capabilities.bookings) {
		return <AccessNotice />;
	}
	return <div className="ab-support-stack">
		<Feedback error={resource.error} retry={resource.refresh} />
		{resource.pending && <p role="status">{t('Loading notification preferences…')}</p>}
		{resource.data && <NotificationEditor api={api} initial={Number(resource.data.mail_template_mask)} refresh={resource.refresh} />}
		{capabilities.bookings && <NotificationJobs api={api} canReconcile={capabilities.reconcileNotifications} />}
	</div>;
}

function NotificationEditor({ api, initial, refresh }: { api: Api; initial: number; refresh: () => void }) {
	const [mask, setMask] = useState(initial);
	const [saved, setSaved] = useState(initial);
	const state = useSettingsWrite(api, refresh);
	const fields = [
		{ value: 1, label: t('Booking request receipt') },
		{ value: 2, label: t('Booking confirmation') },
		{ value: 4, label: t('Booking cancellation') },
		{ value: 8, label: t('Booking rescheduling') },
	];
	function apply(current: BusinessPolicy) {
		const currentMask = Number(current.mail_template_mask);
		setMask(currentMask);
		setSaved(currentMask);
	}
	return <section className="ab-card" aria-label={t('Notification preferences')}>
		<h2>{t('Booking notification preferences')}</h2>
		<p>{t('Choose which booking events can queue a message. WordPress processes the queue in the background; low site traffic can delay notifications.')}</p>
		<form className="ab-support-stack" onSubmit={(event) => {
			event.preventDefault();
			if (mask !== saved && !state.needsReview) {
				state.save({ mail_template_mask: mask }, apply);
			}
		}}>
			<fieldset className="ab-support-fieldset">
				<legend>{t('Booking events')}</legend>
				{fields.map(({ value, label }) => <label key={value} className="ab-support-check">
					<input type="checkbox" checked={Boolean(mask & value)} onChange={(event) => {
						setMask(event.currentTarget.checked ? mask | value : mask & ~value);
					}} />{label}
				</label>)}
			</fieldset>
			<PreferenceActions state={state} label={t('Save notification preferences')} changed={mask !== saved}
				review={() => state.review(apply)} />
		</form>
	</section>;
}

export function Settings({ api, capabilities, privacySettingsUrl }: AdminModuleProps) {
	const resource = useSettings(api, capabilities.settings);
	if (!capabilities.settings) {
		return <AccessNotice />;
	}
	return <div className="ab-support-stack">
		<Feedback error={resource.error} retry={resource.refresh} />
		{resource.pending && <p role="status">{t('Loading business settings…')}</p>}
		{resource.data && <>
			<BusinessIdentity api={api} initial={resource.data.business_name} refresh={resource.refresh} />
			<BookingPolicy api={api} initial={resource.data} refresh={resource.refresh} privacySettingsUrl={privacySettingsUrl} />
			<UninstallPreference api={api} canChange={capabilities.purge} initial={resource.data.purge_on_uninstall} refresh={resource.refresh} />
		</>}
	</div>;
}

function BusinessIdentity({ api, initial, refresh }: { api: Api; initial: string; refresh: () => void }) {
	const [name, setName] = useState(initial);
	const [saved, setSaved] = useState(initial);
	const state = useSettingsWrite(api, refresh);
	const value = name.trim();
	function apply(current: BusinessPolicy) {
		setSaved(current.business_name);
		setName(current.business_name);
	}
	return <section className="ab-card" aria-label={t('Business identity')}>
		<h2>{t('Business identity')}</h2>
		<form className="ab-support-stack" onSubmit={(event) => {
			event.preventDefault();
			if (value && value !== saved && !state.needsReview) {
				state.save({ business_name: value }, apply);
			}
		}}>
			<label className="ab-field">{t('Business name')}<input required maxLength={120} value={name} onChange={(event) =>
				setName(event.currentTarget.value)} /></label>
			<PreferenceActions state={state} label={t('Save business name')} changed={value !== saved} valid={value.length > 0}
				review={() => state.review(apply)} />
		</form>
	</section>;
}

function BookingPolicy({ api, initial, refresh, privacySettingsUrl }: {
	api: Api; initial: BusinessPolicy; refresh: () => void; privacySettingsUrl?: string;
}) {
	const state = useSettingsWrite(api, refresh);
	const [saved, setSaved] = useState(initial);
	const [changes, setChanges] = useState<Partial<Record<NumericPolicy | 'zone', string>>>({});
	const labelGroups: { title: string; fields: [NumericPolicy, string][] }[] = [
		{ title: t('Booking window'), fields: [
			['notice_minutes', t('Minimum notice (minutes)')],
			['horizon_days', t('Booking horizon (days)')],
		] },
		{ title: t('Privacy and retention'), fields: [
			['privacy_notice_version', t('Privacy notice version')],
			['retention_days', t('Retention period (days)')],
		] },
		{ title: t('Public booking limits'), fields: [
			['read_ip_limit', t('Availability checks per address per minute')],
			['read_site_limit', t('Public requests per site per minute')],
			['create_ip_limit', t('New requests per address per 15 minutes')],
			['create_email_limit', t('New requests per email per hour')],
			['create_site_limit', t('New requests per site per hour')],
			['replay_ip_limit', t('Retries per address per 15 minutes')],
		] },
		{ title: t('Pending booking caps'), fields: [
			['pending_day_limit', t('Pending bookings per staff member per day')],
			['pending_site_limit', t('Pending bookings across the site')],
		] },
	];
	const limitsFor = (field: NumericPolicy): Range => field === 'privacy_notice_version'
		? { min: Number(saved[field]), max: ranges[field].max } : ranges[field];
	const patch: Partial<Record<NumericPolicy | 'zone', string | number>> = {};
	let valid = true;
	for (const [key, raw] of Object.entries(changes) as [NumericPolicy | 'zone', string][]) {
		if (key === 'zone') {
			const zone = raw.trim();
			if (!zone) { valid = false; }
			if (zone !== saved.zone) { patch.zone = zone; }
			continue;
		}
		const number = Number(raw);
		const { min, max } = limitsFor(key);
		if (!raw || !Number.isSafeInteger(number) || number < min || number > max) { valid = false; }
		if (number !== Number(saved[key])) { patch[key] = number; }
	}
	const invalidCap = Number(changes.pending_day_limit ?? saved.pending_day_limit) >
		Number(changes.pending_site_limit ?? saved.pending_site_limit);
	const changed = Object.keys(patch).length > 0;
	function apply(current: BusinessPolicy) {
		setSaved(current);
		setChanges({});
	}
	return <section className="ab-card" aria-label={t('Booking policy')}>
		<h2>{t('Booking policy')}</h2>
		<form className="ab-support-stack" onSubmit={(event) => {
			event.preventDefault();
			if (changed && valid && !invalidCap && !state.needsReview) { state.save(patch, apply); }
		}}>
			<label className="ab-field">{t('Business time zone')}
				<input required maxLength={64} value={changes.zone ?? saved.zone}
					onChange={(event) => setChanges({ ...changes, zone: event.currentTarget.value })} />
				<small>{t('Use an IANA time zone such as Europe/London. Existing appointments may prevent a change.')}</small>
			</label>
			{labelGroups.map((group) => <fieldset className="ab-support-fieldset" key={group.title}>
				<legend>{group.title}</legend>
				<div className="ab-grid">{group.fields.map(([key, label]) => {
					const { min, max } = limitsFor(key);
					return <label className="ab-field" key={key}>{label}
						<input type="number" step="1" min={min} max={max} required value={changes[key] ?? saved[key]}
							onChange={(event) => setChanges({ ...changes, [key]: event.currentTarget.value })} />
					</label>;
				})}</div>
				{group.fields.some(([key]) => key === 'privacy_notice_version') && <p>
					{privacySettingsUrl
						? <a href={privacySettingsUrl}>{t('Manage the privacy notice in WordPress')}</a>
						: t('Manage the privacy notice in WordPress Settings → Privacy.')}
				</p>}
			</fieldset>)}
			{invalidCap && <p className="ab-alert" role="alert">{t('The per-staff daily cap cannot exceed the site-wide cap.')}</p>}
			<PreferenceActions state={state} label={t('Save booking policy')} changed={changed} valid={valid && !invalidCap}
				review={() => state.review(apply)} />
		</form>
	</section>;
}

function UninstallPreference({ api, canChange, initial, refresh }: {
	api: Api; canChange: boolean; initial: boolean; refresh: () => void;
}) {
	const [saved, setSaved] = useState(initial);
	const [purge, setPurge] = useState(initial);
	const [acknowledged, acknowledge] = useState(false);
	const state = useSettingsWrite(api, refresh);
	function apply(current: BusinessPolicy) {
		setSaved(current.purge_on_uninstall);
		setPurge(current.purge_on_uninstall);
		acknowledge(false);
	}
	return <section className="ab-card" aria-label={t('Uninstall data')}>
		<h2>{t('Uninstall data')}</h2>
		<p>{t('Keeping data preserves AppointBridge records if the plugin is uninstalled. Choosing removal permanently deletes AppointBridge records during uninstall.')}</p>
		{!canChange ? <p><strong>{t('Current preference')}</strong> {saved ? t('Remove AppointBridge data') : t('Keep AppointBridge data')}</p> :
			<form className="ab-support-stack" onSubmit={(event) => {
				event.preventDefault();
				if (purge !== saved && (!purge || acknowledged) && !state.needsReview) {
					state.save({ purge_on_uninstall: purge }, apply);
				}
			}}>
				<label className="ab-field">{t('When AppointBridge is uninstalled')}
					<select value={purge ? 'remove' : 'keep'} onChange={(event) => {
						setPurge(event.currentTarget.value === 'remove'); acknowledge(false);
					}}>
						<option value="keep">{t('Keep AppointBridge data')}</option>
						<option value="remove">{t('Remove AppointBridge data')}</option>
					</select>
				</label>
				{purge && !saved && <label className="ab-support-check ab-alert">
					<input type="checkbox" required checked={acknowledged} onChange={(event) => acknowledge(event.currentTarget.checked)} />
					{t('I understand uninstall will permanently remove AppointBridge data.')}
				</label>}
				<PreferenceActions state={state} label={t('Save uninstall preference')} changed={purge !== saved}
					valid={!purge || acknowledged} review={() => state.review(apply)} />
			</form>}
	</section>;
}
