import './style.css';
import { createRoot, useEffect, useMemo, useRef, useState } from '@wordpress/element';
import { createApi, t, type Capabilities } from '../shared/api';
import Dashboard from './dashboard';
import Bookings from './bookings';
import { Services, Staff } from './catalog';
import { Customers } from './customers';
import { Notifications, Settings } from './settings';

type Section = 'overview' | 'bookings' | 'services' | 'staff' | 'customers' | 'notifications' | 'settings';
type Destination = { section: Section; bookingId?: string };
type Config = { root: string; nonce: string; capabilities: Capabilities; privacySettingsUrl?: string };

const sections = [
  { id: 'overview', label: () => t('Overview'), icon: 'dashboard', capability: 'bookings' },
  { id: 'bookings', label: () => t('Bookings'), icon: 'calendar-alt', capability: 'bookings' },
  { id: 'services', label: () => t('Services'), icon: 'portfolio', capability: 'catalog' },
  { id: 'staff', label: () => t('Staff & Schedules'), icon: 'groups', capability: 'catalog' },
  { id: 'customers', label: () => t('Customers'), icon: 'admin-users', capability: 'customers' },
  { id: 'notifications', label: () => t('Notifications'), icon: 'bell', capability: 'settings' },
  { id: 'settings', label: () => t('Business Settings'), icon: 'admin-settings', capability: 'settings' },
] as const;

function Workspace({ config }: { config: Config }) {
  const { capabilities } = config;
  const permitted = sections.filter((item) => capabilities[item.capability] || (item.id === 'notifications' && capabilities.bookings));
  const readLocation = (): Destination => {
    const [section, bookingId] = location.hash.slice(1).split('/');
    const matched = permitted.find((item) => item.id === section);
    return {
      section: matched?.id ?? permitted[0]?.id ?? 'overview',
      bookingId: matched?.id === 'bookings' && /^[1-9][0-9]{0,19}$/.test(bookingId ?? '') ? bookingId : undefined,
    };
  };
  const [destination, setDestination] = useState(readLocation);
  const [collapsed, setCollapsed] = useState(false);
  const main = useRef<HTMLElement>(null);
  const api = useMemo(() => createApi(config), [config]);

  useEffect(() => {
    function navigate() {
      setDestination(readLocation());
      main.current?.focus();
    }
    window.addEventListener('hashchange', navigate);
    return () => window.removeEventListener('hashchange', navigate);
  }, [capabilities]);

  if (!permitted.length) return <p role="status">{t('You do not have permission to manage appointments.')}</p>;

  const props = {
    api,
    capabilities,
    bookingId: destination.bookingId,
    privacySettingsUrl: config.privacySettingsUrl,
    openBooking: (id: string) => { location.hash = 'bookings/' + id; },
  };
  const screens = {
    overview: Dashboard,
    bookings: Bookings,
    services: Services,
    staff: Staff,
    customers: Customers,
    notifications: Notifications,
    settings: Settings,
  };
  const Current = screens[destination.section];

  return (
    <div className="ab-workspace">
      <a className="ab-skip" href="#appointbridge-workspace" onClick={(event) => { event.preventDefault(); main.current?.focus(); }}>{t('Skip to appointment workspace')}</a>
      <div className="ab-shell" data-collapsed={collapsed || undefined}>
        <aside className="ab-sidebar">
          <div className="ab-brand">
            <span className="ab-mark dashicons dashicons-calendar-alt" aria-hidden="true" />
            <span className="ab-brand-name">AppointBridge</span>
            <button type="button" className="ab-collapse" aria-controls="appointbridge-navigation"
              onClick={() => setCollapsed((value) => !value)} aria-expanded={!collapsed}
              aria-label={collapsed ? t('Expand AppointBridge navigation') : t('Collapse AppointBridge navigation')}>
              <span className="dashicons dashicons-menu" aria-hidden="true" />
            </button>
          </div>
          <nav className="ab-navigation" id="appointbridge-navigation" aria-label={t('AppointBridge navigation')}>
            {permitted.map(({ id, label, icon }) => (
              <a key={id} href={'#' + id} aria-label={label()} title={label()}
                aria-current={destination.section === id ? 'page' : undefined}>
                <span className={'dashicons dashicons-' + icon} aria-hidden="true" />
                <span className="ab-nav-label">{label()}</span>
              </a>
            ))}
          </nav>
        </aside>
        <main id="appointbridge-workspace" className="ab-main" tabIndex={-1} ref={main}>
          {destination.section !== 'overview' && destination.section !== 'bookings' &&
            <header className="ab-page-header">
              <h1>{permitted.find((item) => item.id === destination.section)?.label()}</h1>
            </header>}
          <Current {...props} />
        </main>
      </div>
    </div>
  );
}

const mount = document.getElementById('appointbridge-admin');
if (mount?.dataset.apiRoot && mount.dataset.nonce && mount.dataset.capabilities) {
  const config = {
    root: mount.dataset.apiRoot,
    nonce: mount.dataset.nonce,
    capabilities: JSON.parse(mount.dataset.capabilities) as Capabilities,
    privacySettingsUrl: mount.dataset.privacySettingsUrl,
  };
  createRoot(mount).render(<Workspace config={config} />);
}
