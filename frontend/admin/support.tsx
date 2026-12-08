import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { ApiError, t } from '../shared/api';
import type { Api, Capabilities } from '../shared/api';
import './support.css';

export interface AdminModuleProps {
	api: Api;
	capabilities: Capabilities;
	privacySettingsUrl?: string;
	businessZone?: string;
}

export interface Page<T> {
	items: T[];
	next_cursor: string | null;
}

type Load<T> = (signal: AbortSignal) => Promise<T>;

interface LoadState<T> {
	source?: Load<T>;
	data?: T;
	error?: unknown;
	pending: boolean;
}

export function useResource<T>(load: Load<T>, enabled = true) {
	const [state, setState] = useState<LoadState<T>>({ pending: enabled });
	const [revision, setRevision] = useState(0);
	const refresh = useCallback(() => setRevision((value) => value + 1), []);
	useEffect(() => {
		if (!enabled) {
			return;
		}
		const controller = new AbortController();
		setState((prior) => ({ source: load, data: prior.source === load ? prior.data : undefined, pending: true }));
		void load(controller.signal).then((data) => {
			if (!controller.signal.aborted) {
				setState({ source: load, data, pending: false });
			}
		}, (error: unknown) => {
			if (!controller.signal.aborted) {
				setState((prior) => ({ source: load, data: prior.data, error, pending: false }));
			}
		});
		return () => controller.abort();
	}, [load, enabled, revision]);
	return {
		...(enabled && state.source === load ? state : { pending: enabled }),
		refresh,
	} as LoadState<T> & { refresh: () => void };
}

export function errorText(error: unknown) {
	if (!(error instanceof ApiError)) {
		return t('Something went wrong. Please try again.');
	}
	switch (error.code) {
		case 'appointbridge_policy_conflict':
			return t('This change conflicts with existing appointments or booking rules. Review the affected appointments before trying again.');
		case 'appointbridge_stale_version':
			return t('This record changed. Review the current values and your draft before saving again.');
		case 'appointbridge_outcome_unknown':
			return t('The result is unknown. Check the current record before trying another change.');
		default:
			return error.message;
	}
}

export function reviewNeeded(error: unknown) {
	return !(error instanceof ApiError) || error.status === 0 || error.status >= 500
		|| error.code === 'appointbridge_stale_version';
}

export function Feedback({ error, notice, retry }: { error?: unknown; notice?: string; retry?: () => void }) {
	return <>
		{error !== undefined && <div className="ab-alert" role="alert">
			<p>{errorText(error)}</p>
			{retry && <button type="button" className="ab-button ab-secondary" onClick={retry}>{t('Try again')}</button>}
		</div>}
		{notice && <p className="ab-alert" role="status">{notice}</p>}
	</>;
}

export function Paging({ previous, next, pending = false }: { previous?: () => void; next?: () => void; pending?: boolean }) {
	if (!previous && !next) {
		return null;
	}
	function changePage(button: HTMLButtonElement, step: (() => void) | undefined, keyboard: boolean) {
		if (keyboard) {
			button.closest<HTMLElement>('[data-pagination-region]')?.focus();
		}
		step?.();
	}
	return <div className="ab-actions" aria-label={t('Pagination')}>
		<button type="button" className="ab-button ab-secondary" disabled={!previous || pending}
			onClick={event => changePage(event.currentTarget, previous, event.detail === 0)}>{t('Previous')}</button>
		<button type="button" className="ab-button ab-secondary" disabled={!next || pending}
			onClick={event => changePage(event.currentTarget, next, event.detail === 0)}>{t('Next')}</button>
	</div>;
}

export function usePaging() {
	const [trail, setTrail] = useState<(string | undefined)[]>([undefined]);
	return {
		cursor: trail[trail.length - 1],
		previous: trail.length > 1 ? () => setTrail((values) => values.slice(0, -1)) : undefined,
		next: (cursor: string) => setTrail((values) => [...values, cursor]),
		reset: () => setTrail([undefined]),
	};
}

export function useWrite() {
	const inProgress = useRef(false);
	const mounted = useRef(true);
	const [saving, setSaving] = useState(false);
	const [issue, setIssue] = useState<unknown>();
	useEffect(() => {
		mounted.current = true;
		return () => { mounted.current = false; };
	}, []);
	async function run<T>(write: () => Promise<T>, saved: (value: T) => void) {
		if (inProgress.current) {
			return;
		}
		inProgress.current = true;
		setIssue(undefined);
		setSaving(true);
		try {
			const value = await write();
			if (mounted.current) {
				saved(value);
			}
		} catch (error) {
			if (mounted.current) {
				setIssue(error);
			}
		} finally {
			inProgress.current = false;
			if (mounted.current) {
				setSaving(false);
			}
		}
	}
	return { run, saving, issue, clear: () => setIssue(undefined) };
}

export function AccessNotice() {
	return <p className="ab-alert" role="alert">{t('You do not have permission to view this section.')}</p>;
}
