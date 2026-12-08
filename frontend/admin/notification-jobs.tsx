import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { t, type Api } from '../shared/api';
import { Feedback, Paging, reviewNeeded, usePaging, useResource, useWrite, type Page } from './support';

const states = ['queued', 'leased', 'armed', 'suppressed', 'accepted', 'failed', 'ambiguous', 'retired'] as const;
type State = typeof states[number];
type Outcome = 'accepted' | 'not_sent' | 'retired';
type Job = {
	id: string;
	booking_id: string;
	revision: number;
	event: string;
	state: State;
	attempts: number;
	next_attempt_utc: string | null;
	updated_utc: string;
	resolved_utc: string | null;
	error: string | null;
};

function stateLabel(state: State) {
	switch (state) {
		case 'queued': return t('Queued');
		case 'leased': return t('Processing');
		case 'armed': return t('Submitting to transport');
		case 'suppressed': return t('Suppressed');
		case 'accepted': return t('Accepted by mail transport');
		case 'failed': return t('Transport failure');
		case 'ambiguous': return t('Outcome unknown');
		case 'retired': return t('Closed without resend');
	}
}

function eventLabel(event: string) {
	switch (event) {
		case 'receipt': return t('Booking request receipt');
		case 'confirmation': return t('Booking confirmation');
		case 'cancellation': return t('Booking cancellation');
		case 'reschedule': return t('Booking rescheduling');
		default: return t('Booking notification');
	}
}

function formatTime(value: string) {
	return value.replace('T', ' ').replace(/Z$/, ' UTC');
}

export function NotificationJobs({ api, canReconcile }: { api: Api; canReconcile: boolean }) {
	const [filter, setFilter] = useState<State | ''>('');
	const [notice, setNotice] = useState('');
	const [selected, setSelected] = useState<Job>();
	const paging = usePaging();
	const { cursor } = paging;
	const load = useCallback((signal: AbortSignal) => api<Page<Job>>('/admin/notifications', {
		query: { cursor, state: filter || undefined }, signal,
	}), [api, cursor, filter]);
	const jobs = useResource(load);
	const write = useWrite();

	function resetAction() {
		setSelected(undefined);
		setNotice('');
		write.clear();
	}

	function change(job: Job, outcome?: Outcome) {
		setNotice('');
		const body = { expected_revision: job.revision, ...(outcome ? { outcome, sender_ended: true } : {}) };
		void write.run(() => api<Job>(`/admin/notifications/${job.id}/${outcome ? 'reconcile' : 'retry'}`, { method: 'POST', body }), (saved) => {
			setSelected(undefined);
			setNotice(t('Notification updated. Current status: %s').replace('%s', stateLabel(saved.state)));
			jobs.refresh();
		});
	}

	return <section className="ab-card ab-support-stack" aria-labelledby="ab-notification-jobs" data-pagination-region tabIndex={-1}>
		<h2 id="ab-notification-jobs">{t('Notification activity')}</h2>
		<p>{t('Mail transport acceptance does not confirm inbox delivery.')}</p>
		<div className="ab-actions">
			<label className="ab-field">{t('Notification status')}
				<select value={filter} disabled={write.saving} onChange={(event) => {
					setFilter(event.currentTarget.value as State | '');
					paging.reset();
					resetAction();
				}}>
					<option value="">{t('All statuses')}</option>
					{states.map(state => <option key={state} value={state}>{stateLabel(state)}</option>)}
				</select>
			</label>
			<button className="ab-button ab-secondary" type="button" disabled={write.saving || jobs.pending}
				onClick={() => { resetAction(); jobs.refresh(); }}>{t('Refresh activity')}</button>
		</div>
		<Feedback error={jobs.error} retry={jobs.refresh} />
		<Feedback error={write.issue} notice={notice} />
		{jobs.pending && <p role="status">{t('Loading notification activity…')}</p>}
		{jobs.data?.items.length === 0 && <p role="status">{t('No notifications match this view.')}</p>}
		{jobs.data && jobs.data.items.length > 0 && <div className="ab-booking-table-scroll" tabIndex={0} role="region" aria-label={t('Notification jobs table')}>
			<table className="ab-table">
				<thead><tr>
					<th scope="col">{t('Event')}</th><th scope="col">{t('Status')}</th>
					<th scope="col">{t('Updated')}</th><th scope="col">{t('Action')}</th>
				</tr></thead>
				<tbody>{jobs.data.items.map(job => <tr key={job.id}>
					<td>{eventLabel(job.event)}<br /><small>{t('Booking %s').replace('%s', job.booking_id)}</small></td>
					<td>{stateLabel(job.state)}{job.next_attempt_utc && <><br /><small>{t('Due %s').replace('%s', formatTime(job.next_attempt_utc))}</small></>}</td>
					<td>{formatTime(job.updated_utc)}<br /><small>{t('Attempts: %d').replace('%d', String(job.attempts))}</small></td>
					<td>{(job.state === 'failed' || (job.state === 'ambiguous' && canReconcile)) && <button className="ab-button ab-secondary"
						aria-label={(job.state === 'failed' ? t('Review retry for notification %s') : t('Reconcile notification %s')).replace('%s', job.id)}
						type="button" disabled={write.saving || jobs.pending} onClick={() => { resetAction(); setSelected(job); }}>
						{job.state === 'failed' ? t('Review retry') : t('Reconcile')}
					</button>}</td>
				</tr>)}</tbody>
			</table>
		</div>}
		{selected && <JobAction key={selected.id} job={selected} busy={write.saving}
			blocked={write.issue !== undefined && reviewNeeded(write.issue)}
			close={resetAction} save={(outcome) => change(selected, outcome)} />}
		<Paging pending={write.saving || jobs.pending} previous={paging.previous && (() => { resetAction(); paging.previous?.(); })}
			next={jobs.data?.next_cursor ? () => { resetAction(); paging.next(jobs.data!.next_cursor!); } : undefined} />
	</section>;
}

function JobAction({ job, busy, blocked, close, save }: {
	job: Job; busy: boolean; blocked: boolean; close: () => void; save: (outcome?: Outcome) => void;
}) {
	const [outcome, setOutcome] = useState<Outcome | ''>('');
	const [senderEnded, setSenderEnded] = useState(false);
	const ambiguous = job.state === 'ambiguous';
	const heading = useRef<HTMLHeadingElement>(null);
	useEffect(() => { heading.current?.focus(); }, []);
	return <form className="ab-booking-action-form" onSubmit={event => {
		event.preventDefault();
		if (!busy && !blocked && (!ambiguous || (outcome && senderEnded))) save(outcome || undefined);
	}}>
		<h3 ref={heading} tabIndex={-1}>{ambiguous ? t('Reconcile unknown outcome') : t('Retry a rejected notification')}</h3>
		{ambiguous ? <>
			<p>{t('Check the mail transport and confirm the sender has stopped. Requeue only if you can verify the message was not submitted. A duplicate message is possible if that evidence is wrong.')}</p>
			<label className="ab-field">{t('Verified outcome')}
				<select required value={outcome} onChange={event => setOutcome(event.currentTarget.value as Outcome | '')}>
					<option value="">{t('Choose an outcome')}</option>
					<option value="accepted">{t('Mail transport accepted the message')}</option>
					<option value="not_sent">{t('Verified not sent; requeue if still eligible')}</option>
					<option value="retired">{t('Outcome remains unknown; close without resend')}</option>
				</select>
			</label>
			<label className="ab-support-check">
				<input type="checkbox" required checked={senderEnded} onChange={event => setSenderEnded(event.currentTarget.checked)} />
				{t('I verified the sender has stopped and reviewed the available evidence.')}
			</label>
		</> : <p>{t('AppointBridge will requeue this notification only if it is still eligible for the current booking.')}</p>}
		<div className="ab-actions">
			<button className="ab-button" type="submit" disabled={busy || blocked || (ambiguous && (!outcome || !senderEnded))}>
				{busy ? t('Saving…') : ambiguous ? t('Save reconciliation') : t('Queue retry')}
			</button>
			<button className="ab-button ab-secondary" type="button" disabled={busy} onClick={close}>{t('Back')}</button>
		</div>
	</form>;
}
