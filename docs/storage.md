# Database foundation

AppointBridge stores authoritative booking data in plugin-owned InnoDB tables. WordPress authentication, options, roles and other core data use WordPress APIs. The normal WordPress database wrapper may reconnect and retry SQL after a network interruption. An AppointBridge transaction instead stays on one nonpersistent mysqli session operated by the plugin. A lost connection retires the session, and a failed commit response indicates an unknown outcome.

The closed table namespace is the WordPress prefix followed by `stlabab_`. The longest reserved table name admits up to 37 ASCII characters of WordPress prefix. Each table carries an ownership marker. A valid schema gate is required to adopt or purge existing tables. An occupied namespace with a missing gate requires operator repair.

```mermaid
flowchart LR
    WP[WordPress admin and public booking] --> API[AppointBridge REST API]
    API --> Gate[Schema admission and transaction]
    Gate --> Catalog[Services, staff assignments and schedules]
    Gate --> Booking[Bookings and contact snapshots]
    Catalog --> Booking
    Customer[Customer profiles] --- Booking
    Booking --> Capacity[Reserved staff time]
    Booking --> Intent[Replay records and tombstones]
    Booking --> Audit[Booking audit history]
    Booking --> Outbox[Notification outbox]
    Outbox --> Cron[WordPress scheduled worker]
    Cron --> Mail[WordPress mail transport]
```

## Admission and upgrades

Every operation takes a shared lock on the schema gate and checks the owner, exact version and maintenance flag. Readers can then use a consistent snapshot. Writers acquire the separate mutation guard before accessing business state. Migrations acquire a named lock, drain admitted transactions, and persist maintenance before issuing DDL. DDL steps are repeatable and checked against table ownership, column definitions, indexes and engine. After an interruption, rerun the normal activation or upgrade from a healthy connection. Readiness is restored only after all postconditions pass. The WordPress schema version option is an upgrade hint; the SQL gate is authoritative.

Schema version 2 adds the retention index and a table for notification reconciliation audit records. Upgrade suppresses the pre-upgrade queued notifications in committed batches while admission is closed. Their history remains available. A later upgrade attempt resumes remaining rows after an interruption and an ordinary repeat install preserves current work. Purge checks for unresolved or armed notification rows while it holds exclusive admission.

Use a direct TCP connection with TLS 1.2 or later, a matching endpoint certificate, and an absolute trusted CA path set as `APPOINTBRIDGE_DB_CA_FILE` in the WordPress configuration. The adapter also recognizes explicitly configured Unix sockets on capable hosts. See the [compatibility matrix](compatibility.md) for verified transports. The initial support boundary excludes multisite, database drop-ins and routed or read-only endpoints.

Deactivation clears plugin schedules and preserves tables and capabilities. Opt-in uninstall verifies all tables before dropping any, then removes only AppointBridge capabilities and options. Default uninstall keeps project data. Restore a backup or seek administrator review for orphaned or conflicting tables.

## Verification

The [fixture](../tools/dev/verify-foundation.php) exercises separate sessions, rollback, savepoints, guarded projections, migration lock exclusion, repeat/resume and ownership checks against an isolated WordPress database. Database driver and internal error diagnostics contain no contact data or credentials. WPCS exceptions are confined to the authoritative connection adapter for checked native warnings, internal errors and two direct mysqli primitives. Prepared statement values and identifier allowlists are still required.

The [core booking engine](booking-engine.md) describes reservation writes and executable race and commit-acknowledgment proofs.
