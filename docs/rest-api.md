# AppointBridge REST API

Use the WordPress REST URL for the `appointbridge/v1` namespace. WordPress serves it at `/wp-json/appointbridge/v1` on a pretty-permalink site or via `?rest_route=/appointbridge/v1/...` on a plain-permalink site. Generate the base with `rest_url()` so installations in subdirectories work.

Send mutation bodies as UTF-8 JSON objects of at most 16 KiB. Read parameters belong in the query string, resource identifiers belong in the route, and mutation fields belong in the body. Use only the named fields for the endpoint. Use decimal strings for record IDs so JavaScript can represent the full identifier range without rounding. List routes default to 25 records and accept `per_page` up to 50. Pass the previous `next_cursor` unchanged as `cursor` to continue. A null cursor means there are no more results.

## Public booking

| Method and path | Inputs and response |
| --- | --- |
| GET `/booking-context` | Returns `zone`, `today`, inclusive `last_date`, `notice_minutes`, `now_utc`, `privacy_notice_version` and a nullable `privacy_url`. |
| GET `/services` | Paged active service summaries with ID, name, description, display price and duration. |
| GET `/staff` | Paged active staff summaries for the required `service_id`. |
| GET `/availability` | Required `service_id`, `staff_id` and business-local `date` in YYYY-MM-DD. Returns date, IANA time zone, privacy notice version and slots with UTC starts and ends, local labels and offsets. |
| POST `/bookings` | Requires `Idempotency-Key` with a fresh UUIDv7. The body includes `service_id`, `staff_id`, `start_utc`, `name`, `email`, `privacy_acknowledged`, and `privacy_notice_version`. `phone` is optional. The public form may send an empty string in the optional `honeypot` field. UTC timestamps use YYYY-MM-DDTHH:MM:SSZ. |

The first successful submission returns HTTP 201 and an immutable receipt containing `reference`, `received_at` and the original `status`. Replaying the same key and payload returns HTTP 200 with the identical receipt, even after the booking's state changes. Retain the original key and request until the client receives a definitive result. Availability is advisory. The booking transaction checks live capacity, notice, horizon and admission before reserving time.

New guest intents require a published same-site WordPress privacy policy and acknowledgment of the current AppointBridge version. Publish the actual policy in WordPress Settings → Privacy. When the notice text or selected page changes, advance the version in AppointBridge Business Settings so in-flight clients are prompted to reread and acknowledge it. Committed receipt replay remains available under the existing replay rules even when the notice is temporarily unavailable.

The public routes accept guests and expose no customer identity or history. The throttles use the transport peer. Proxy headers are not trusted. Sites behind a reverse proxy may share a peer budget until trusted proxy configuration is available.

## Administration

Use the WordPress logged-in cookie plus a nonce created with `wp_create_nonce( 'wp_rest' )`, passed as `X-WP-Nonce`. Browser requests with an Origin header must match the REST site's origin. The authenticated user must hold all capabilities required by the operation.

| Paths | Methods and required capabilities |
| --- | --- |
| `/admin/services`, `/admin/services/{id}` | List and create on the collection, PATCH a service. Requires `appointbridge_manage_services`. |
| `/admin/staff`, `/admin/staff/{id}` | List and create on the collection, PATCH staff and the `service_ids` assignment list. Requires `appointbridge_manage_services`. |
| `/admin/staff/{id}/schedule`, `/admin/staff/{id}/schedule/{date}` | GET with a bounded `from` and `to` date range, PATCH weekly windows or a dated override, DELETE a dated override. Requires `appointbridge_manage_services`. |
| `/admin/bookings`, `/admin/bookings/{id}` | GET list or detail. POST the public booking fields and intent header to create on behalf of a customer. Requires `appointbridge_manage_bookings`. Booking detail includes its contact snapshot only with `appointbridge_view_customers`. |
| `/admin/bookings/{id}/transition` | POST `expected_version`, target `status`, and optional `reason_code`. Requires `appointbridge_manage_bookings`. |
| `/admin/bookings/context` | GET the booking policy and privacy link with `appointbridge_manage_bookings`. |
| `/admin/bookings/{id}/availability` | GET with target `staff_id`, business-local `date` and current `expected_version`. Requires `appointbridge_manage_bookings`. Returns authoritative target availability while accounting for the booking's own capacity. Other existing reservations stay protected. |
| `/admin/bookings/{id}/reschedule` | POST `expected_version`, `staff_id` and `start_utc`. Requires `appointbridge_manage_bookings`. |
| `/admin/customers`, `/admin/customers/{id}`, `/admin/customers/search` | GET paged customer summaries or detail, POST name or exact email filters to search. Requires `appointbridge_view_customers`. PATCH a profile with `expected_version` and contact fields also requires `appointbridge_edit_customers`. |
| `/admin/dashboard` | GET database counts over a bounded `from` and `to` UTC date range. Requires `appointbridge_manage_bookings`. |
| `/admin/settings` | GET or PATCH business settings. Requires `appointbridge_manage_settings`. Changing purge-on-uninstall additionally requires WordPress `delete_plugins`. |

The booking list accepts `status`, `service_id`, `staff_id`, UTC `from` and `to`, an exact `reference`, and `pending=stale|overdue` before pagination. Stale means a pending request has been waiting at least 24 hours. Overdue means its scheduled start has passed. The filters do not alter booking state.

Service creation requires `name` and `duration_minutes`. Staff creation requires `name`. Supply a dated closure as `date` and an empty `windows` array, or supply the replacement working windows. Weekly changes supply a `weekly` object keyed by ISO weekday. Customer profile corrections leave the independent contact snapshot of each booking intact. Booking changes use the version returned by a fresh read. A stale version requires refreshing the record before asking the operator to confirm the change again.

Business timezone, horizon, notice, retention, privacy notice version and admission limits use the guarded policy service. WordPress-managed business name and uninstall policy are updated one at a time.

### Contact and notification operations

| Method and route | Scope and request |
| --- | --- |
| `PATCH /admin/bookings/{id}/contact` | Bookings, customer view and customer edit capabilities. JSON requires `expected_version`, `name`, `email` and `phone`. Use JSON null to clear the phone number. Returns only ID and version. Updates an upcoming active booking snapshot only and queues no mail. Armed or unresolved sends return a conflict. |
| `GET /admin/notifications` | Bookings capability. Standard bounded `cursor` and `per_page`, optional `state`. Projects job and booking IDs, event, state, revision, attempt count, timestamps and a fixed error code. |
| `POST /admin/notifications/{id}/retry` | Bookings capability. JSON requires `expected_revision`. Requeues only a definite failed job that is still eligible. |
| `POST /admin/notifications/{id}/reconcile` | Bookings and notification reconciliation capabilities. JSON requires `expected_revision`, `outcome` and `sender_ended: true`. Choose `accepted`, `not_sent` or `retired` following the evidence rules in [Operations](operations.md). |

All routes require ordinary WordPress authentication, a valid REST nonce and the specified capabilities. Responses use no-store and exclude recipients, message content, transport diagnostics and lease tokens. Personal data export and erasure use WordPress privacy tools without a dedicated plugin REST endpoint.

## Response projections

- Paged records use `{ items, next_cursor }`. An admin booking list item has the record and reference IDs, service and staff snapshots, duration, UTC start and end, zone, offset, state, version and nullable pending age. It excludes customer contact information.
- Booking detail adds a bounded event list and `events_truncated`. Each event gives the record version, event name, actor type, old and new states, optional reason code and UTC creation time. Authorized contact includes customer ID plus the booking's name, email and phone snapshot.
- A customer summary has ID, name, email and version. Detail adds phone and a separately paged booking history. A correction returns ID and new version.
- Catalog creation and updates return an ID. Schedule reads include `staff_id`, `weekly` and `overrides`. Window entries use integer `start_minute` and `end_minute` from local midnight. Schedule writes return the staff ID and, for a dated change, its date.
- Booking transitions return ID, version and status. Reschedule returns ID and version. Dashboard responses contain status `counts` and at most 20 `upcoming` booking summaries.

## Errors and retries

Responses in this namespace use `Cache-Control: private, no-store, max-age=0`. AppointBridge errors include a stable `code`, a translatable `message` and `data.status`. WordPress can reject invalid authentication before the application permission callback runs.

- HTTP 400, 413 and 415 indicate an invalid request, excessive body size or incorrect media type.
- HTTP 401 and 403 require a current session, valid REST nonce or additional permissions.
- HTTP 409 includes slot conflicts, stale versions, changed payloads on existing keys and unavailable expired or erased intents.
- HTTP 429 indicates an exhausted abuse or reservation quota.
- HTTP 503 covers maintenance, backend unavailability and an uncertain commit. On an uncertain booking submission retry **the original key and original request**. For an uncertain administrative update, refresh the record first.

Honor the `Retry-After` value when present. Display the localized message and use error codes for recovery decisions. Keep contact details out of URLs, browser analytics and logs.
