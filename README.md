# AppointBridge

## Service Booking & Management System

AppointBridge is a single-site WordPress plugin for service businesses that take appointments. Publish a service catalog, assign staff, and let visitors request available appointments from a WordPress page. Manage those requests, customer records, and booking notifications from one administration workspace.

**WordPress · PHP · React · TypeScript · WordPress REST API · Gutenberg · MySQL / MariaDB**

[See the workspace](#administration-workspace) · [Follow the booking flow](#public-booking) · [Install and configure](#installation-and-configuration) · [Read the documentation](#documentation)

## Product overview

- **Services and schedules** let you set durations and informational prices, assign eligible staff, and open or close specific dates with weekly schedules and dated exceptions. Availability follows the business time zone, booking notice and horizon, and existing reservations.
- **Appointment management** covers visitor requests and administrative bookings, confirmation, cancellation, rescheduling, completion, and no-show tracking. Pending and confirmed bookings reserve capacity.
- **Customer care** brings profiles, booking history, and booking-specific contact correction together with WordPress privacy export, erasure, and configurable retention.
- **Day-to-day operations** include booking counts, upcoming appointments, notification preferences and activity, and bounded server-side pagination for growing records.

## Administration workspace

![AppointBridge administration overview with a date filter, booking counts and upcoming fictional appointments](docs/media/administration-overview.png)

| Module | What you can do |
| --- | --- |
| **Overview** | Review booking counts by status and open upcoming appointments. |
| **Bookings** | Filter the list, open booking details, create an appointment on a customer's behalf, and manage appointment status or time. |
| **Services** | Maintain the service catalog, durations, informational prices, and active status. |
| **Staff & Schedules** | Assign services to staff, set weekly working windows, and add closures or replacement hours. |
| **Customers** | Search customer profiles, review booking history, and manage contact data with the appropriate permissions. |
| **Notifications** | Set event preferences, inspect delivery activity, and reconcile uncertain outcomes with the appropriate permissions. |
| **Business Settings** | Configure the business time zone, booking policy, privacy notice version, retention, and uninstall preferences. |

<details>
<summary>View Staff &amp; Schedules</summary>

![Staff and Schedules workspace showing three fictional staff members and their service assignments](docs/media/staff-and-schedules.png)

</details>

## Public booking

![Desktop booking form with service cards, durations, informational prices, and the six-step progress indicator](docs/media/public-booking.png)

1. **Service** — Choose a service and review its duration and any displayed price.
2. **Staff** — Select an eligible staff member.
3. **Date and time** — Choose an available slot shown in the business time zone.
4. **Contact** — Provide booking contact details and acknowledge the privacy notice.
5. **Review** — Check the appointment details before submitting the request.
6. **Receipt** — Keep the reference for the pending request. The business confirms the appointment separately.

Add the **AppointBridge Booking** block in Gutenberg. The same form is available through the shortcode below.

```text
[appointbridge_booking]
```

Both embeds use the same responsive booking interface. Multiple copies on a page keep their interface state independent. The block supports wide alignment when the theme offers it, and the editor displays a non-booking preview.

<details>
<summary>View the mobile calendar</summary>

![Mobile booking calendar with a selected date and available times](docs/media/mobile-availability.png)

</details>

*Screenshots show AppointBridge with fictional demonstration data.*

## Technical architecture

| Layer | Responsibility |
| --- | --- |
| **WordPress integration** | Bootstraps the plugin, registers capabilities and REST routes, and connects Gutenberg, shortcode rendering, scheduled jobs, personal-data tools, and lifecycle hooks. |
| **Interfaces** | A React and TypeScript administration workspace uses the WordPress React runtime. A shared TypeScript renderer powers the public booking block and shortcode. |
| **REST boundary** | Validates requests, checks authorization, and exposes bounded responses to the public form and administration workspace. |
| **PHP application services** | Manage the catalog, IANA time-zone scheduling, availability, booking policy, reservation transitions, notification eligibility, and privacy operations. |
| **InnoDB persistence** | Holds reservations, versioned bookings, contact snapshots, replay state, audit events, and the durable notification outbox. |

### Booking integrity

The server checks service eligibility, working hours, booking rules, and capacity when it writes a reservation. A unique staff-and-time-slot key protects against overlapping appointments. Rescheduling replaces the original slots and advances the booking version in a single transaction. If the change fails, the original reservation stays intact. Administrative transitions require the expected record version so an older view cannot overwrite a newer change.

Public booking requests use an idempotency key. If the response is interrupted, retrying with the same eligible key and payload can recover the original receipt. A changed payload conflicts with the original request. The application rolls back rejected writes and uses bounded retries for known transient database failures. See the [booking engine](docs/booking-engine.md) and [database design](docs/storage.md).

### Security, privacy, and data lifecycle

Administrative REST routes require a WordPress session, REST nonce, and operation-specific capabilities. Booking lists omit contact details. Access to a booking's contact snapshot is separately controlled. Public booking requests have bounded inputs and admission limits, and large administrative lists use deterministic cursor pagination.

Each booking retains its own contact snapshot. Correcting an eligible booking's contact updates only that snapshot. WordPress's native personal-data exporter and eraser integrate with eligibility checks for active bookings and unresolved notifications. Scheduled retention processes eligible records in bounded batches. Migrations verify their changes and can resume after interruption. Default uninstall retains data. Explicit purge requires the corresponding permission and checks ownership and in-flight delivery state. See [REST contracts](docs/rest-api.md) and [privacy and operations](docs/operations.md#booking-contact-and-privacy).

### Notification processing

Eligible receipt, confirmation, cancellation, and rescheduling jobs are recorded with the booking change. A scheduled worker verifies the latest booking and contact state and fences each delivery attempt before calling WordPress mail. Known failures can receive bounded retries while eligible. Ambiguous outcomes are retained for authorized reconciliation. The activity screen reports acceptance by the configured mail transport. Verify inbox delivery separately. Configure scheduled processing and a WordPress mail transport before relying on notifications. See [notification operations](docs/operations.md#booking-notifications).

## Runtime compatibility

| Component | Target |
| --- | --- |
| **WordPress** | Single-site WordPress. The installation minimum is 6.9. Use a maintained release. |
| **PHP** | 64-bit PHP with `mysqli` and `mysqlnd`. The installation minimum is 8.3. Qualification covers PHP 8.3, 8.4, and 8.5. |
| **Database** | MySQL 8.4 LTS or MariaDB 10.11 LTS, InnoDB, and one writable primary. |
| **TCP transport** | TLS 1.2 or later, a certificate matching the database endpoint, and a readable trusted CA configured through `APPOINTBRIDGE_DB_CA_FILE`. |

The verified database transport is certificate-checked TCP. Live Unix sockets and IPv6 have yet to be qualified. Multisite, routed database drop-ins, and read-only endpoints are outside the supported deployment boundary. Online payments, subscriptions, recurring appointments, multi-location scheduling, and external calendar synchronization are outside the current feature set. See the [compatibility matrix](docs/compatibility.md) for exact combinations and test coverage.

## Installation and configuration

1. **Prepare WordPress.** Back up the site and configure the trusted database CA and endpoint. Confirm the runtime against the [compatibility matrix](docs/compatibility.md).
2. **Install AppointBridge.** In WordPress, open **Plugins → Add New Plugin → Upload Plugin**, select the compiled AppointBridge ZIP, and activate it. The package includes its runtime assets and Composer autoloader.
3. **Set the booking policy.** In **Business Settings**, configure the time zone, booking notice and horizon, and privacy notice version. Publish and select a same-site WordPress privacy policy page.
4. **Create bookable availability.** Add an active service and a staff member, assign the service, and set working windows. Add dated exceptions for closures or temporary hours.
5. **Publish and test.** Insert the block or shortcode, submit a test request as a visitor, and use its reference to confirm or reschedule it in **Bookings**. Verify scheduled processing and the mail transport before taking live requests.

## Development and builds

Use Node.js 22 or later, Composer, and the PHP version in the [development guide](docs/development.md). Run these commands from the checkout to install locked dependencies, check the frontend, and build its assets.

```sh
composer install
npm ci --ignore-scripts
npm run typecheck
npm test
npm run build
```

The [package builder](docs/development.md#build-the-wordpress-interfaces) performs a clean frontend build and generates a curated ZIP, its SHA-256, and a file inventory. WordPress installations use the compiled ZIP directly. Development dependencies, tests, and the screenshots in this README are outside the ZIP.

## Testing and quality assurance

| Area | Verified coverage |
| --- | --- |
| **PHP and frontend** | 65 PHPUnit tests with 123 assertions on PHP 8.3 and 8.5, coding and compatibility checks, TypeScript checking, four frontend tests, and dependency audits. |
| **WordPress and database** | Native ZIP installation and lifecycle checks on MySQL and MariaDB, authenticated REST and public bookings, real concurrent writes, rollback and lost-commit acknowledgment recovery, privacy, and local mail and retention exercises. |
| **Browsers** | Local installed-package verification in Chromium, Firefox, and Playwright WebKit, including booking and both block and classic theme embedding. Apple Safari and physical-device testing remain unverified. |
| **Package** | Matching output from independent clean builds and a Plugin Check run with zero reported errors or warnings for RC 2. |

The [Foundation workflow](.github/workflows/foundation.yml) defines hosted PHP, WordPress, package, and booking checks. The [compatibility matrix](docs/compatibility.md) identifies the hosted baseline and local verification separately.

## Documentation

| Guide | Coverage |
| --- | --- |
| [Compatibility](docs/compatibility.md) | Runtime requirements, database transport, and verified configurations |
| [Development and builds](docs/development.md) | Setup, clean packages, and executable verification |
| [Booking engine](docs/booking-engine.md) | Scheduling, capacity reservation, replay, and fault verification |
| [REST API](docs/rest-api.md) | Routes, permissions, pagination, errors, and request contracts |
| [Database foundation](docs/storage.md) | Table ownership, connections, transactions, schema and lifecycle |
| [Notifications, privacy and operations](docs/operations.md) | Mail, reconciliation, contact snapshots, retention, and uninstall |

## License

AppointBridge declares [GPL-2.0-or-later](LICENSE.txt). See the [third-party notices](THIRD-PARTY-NOTICES.txt) for dependency attribution and the licenses included with the package.
