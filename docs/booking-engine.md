# Core booking engine

The booking engine and catalog are internal PHP application services backed by AppointBridge schema version 2. A transport adapter authorizes administrator operations before passing the actor ID and supplies the actual transport peer for public admission. The WordPress REST integration exposes the endpoints, and the notification worker handles email.

## Scheduling and writes

- Catalog writes provide service and staff creation and updates, assignments, ISO-weekday windows, dated replacements and closures, and booking policy updates. On any change that could invalidate an active or ongoing booking, the write is rejected inside the same guard used by bookings. An ongoing booking is protected until its end.
- Availability derives from IANA business-local dates, exact quarter-hour windows, and actual UTC capacity rows. It omits nonexistent times, exposes repeated times separately, and excludes intervals that cross or end at a discontinuity. An interval may end at local midnight. Notice uses elapsed time and the horizon includes its final local day.
- `BookingEngine::create` requires a UUIDv7, acknowledgment of the stored privacy notice version, valid service and staff IDs, and a canonical UTC quarter-hour start. It returns an opaque reference, original UTC receipt time, and pending state. The receipt is immutable. The replay indicator lets a delivery adapter distinguish a new write from a prior successful request.
- Pending and confirmed hold one row per UTC quarter hour. InnoDB uniqueness on staff and slot is independent of the business guard. A reschedule changes slots and increments the version in one transaction, or preserves the original interval. Trusted diagnostics report aggregate orphaned, invalid and incomplete capacity. Transition and reschedule require the administrator’s expected version. Cancellation reason codes 1 through 4 are reserved for the transport's preset choices. A past pending cancellation needs one. Completion and no-show require confirmation and an elapsed end.
- A customer group matches by trimmed, case-folded ASCII email. Each booking stores the exact submitted delivery spelling and its own contact snapshot. Replay fingerprints include that spelling along with the rest of the normalized submission. No public result returns a group ID or contact details.

## Admission, replay and delivery events

The persisted global, peer and email counters use separate fixed UTC windows. Public admission uses the packed peer supplied by the transport and normalizes IPv4-mapped IPv6. Applications must account for malformed transport-level traffic before invoking typed use cases. Ordinary booking denials keep admitted quota charges while discarding business writes. Pending caps also apply to administrative creation. Bounded expiry cleanup runs on public admission and administrative creation.

Replay and creation have independent budgets. The key's UUIDv7 issuance and expiry are checked to whole-second precision, allowing five minutes of future skew and expiring at the issuance second plus 48 hours. A tombstone denies reuse inside that window. A stale UUID is denied even when its row is gone. Guarded writes retry a known lock timeout or deadlock at most twice after rollback. On an unknown commit result, creation callers reconnect and submit the same key and payload. Administrative mutations refetch state and version before retry.

Booking audit entries and eligible notification jobs are written in the same transaction. Confirmation supersedes the unsent receipt when enabled. When confirmation email is disabled, an unsent receipt can still acknowledge the original request using the current version. An already armed job is never rewritten. Completion and no-show do not queue new mail. See [Operations](operations.md) for delivery, reconciliation, and data lifecycle behavior.

## Real-database verification

The [booking fixture](../tools/dev/verify-booking.php) runs independent PHP workers and observes them queued on the actual database mutation guard. It covers concurrent replay, overlapping appointments, unaffected staff, catalog and policy races, state/version conflicts, DST, quotas, and absence of incomplete or orphaned capacity. The [fault fixture](../tests/integration/Fault/run.php) covers a real commit with the acknowledgment dropped, connection loss before commit, write-by-write rejections, and real lock waits and deadlocks against disposable schemas. Its listener is limited to loopback project test services and is excluded from plugin installations.

Use the existing MariaDB and MySQL fixtures in .appointbridge-dev. Run these commands from the product root in PowerShell.

```powershell
./tools/dev/verify-booking.ps1 -PhpVersion 8.5
./tools/dev/verify-booking.ps1 -PhpVersion 8.3
./tools/dev/phase2-fault.ps1
```

The launchers load fixture credentials in memory and restore environment variables. They leave the project-owned listeners in place and remove their temporary table namespaces.
