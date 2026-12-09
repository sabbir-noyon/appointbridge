# Notifications, privacy and operations

## Booking notifications

AppointBridge stores receipt, confirmation, cancellation and rescheduling jobs with the booking change. The worker verifies the booking version, contact revision, event eligibility and current preferences before it prepares the message. It releases the transaction before calling WordPress mail. A mail problem leaves the booking intact.

WordPress schedules a notification batch every five minutes. Each run processes a bounded number of jobs. Sites with little traffic or disabled WP-Cron can accumulate due jobs. Configure the site’s supported WordPress cron and mail transport and monitor the Notifications screen. AppointBridge does not know when a message arrives in an inbox.

On low-traffic sites, configure the host's scheduler to run WordPress due events regularly, for example `wp cron event run --due-now` under the site's service account. Verify that the host-run job works before disabling WordPress's traffic-triggered spawning. Use Notifications to check the age and state of queued items, and review failures in the site's mail transport before retrying.

- **Queued / Processing** show jobs waiting or claimed. A timed-out claim that never reached transport can be reclaimed.
- **Accepted by mail transport** records a successful transport response. It does not establish inbox delivery.
- **Transport failure** records known rejection after bounded retry. Known rejection retries after 5, 15 and 60 minutes while eligible. An operator can review a failed job for retry.
- **Suppressed** includes obsolete jobs, disabled event policies and historical work queued before delivery was enabled. The upgrade keeps this queue history and suppresses pre-upgrade pending jobs.
- **Outcome unknown** means a send was armed and lacks a reliable outcome. An opaque WordPress failure, lost acknowledgment or interrupted sender can leave this state. An expired armed lease does not authorize an automatic resend.

An operator with the reconciliation capability must establish that the sender has stopped before resolving an unknown job. Positive acceptance evidence can be recorded as transport acceptance. Positive non-submission evidence permits requeue only if the current booking still permits the event. If the sender has stopped but the outcome remains uncertain, close the job without another send. Incorrect evidence can lead to duplicates. If it is unclear whether the sender has stopped, retain the unresolved record. An already-started transport call can finish after a later booking transition. AppointBridge cannot recall it.

## Booking contact and privacy

Correct an upcoming active booking’s delivery snapshot from its detail screen. This operation requires booking management plus independent customer view and edit permissions, and a current booking version. It leaves the customer profile and other snapshots intact. It does not queue a replacement. An armed or unresolved send blocks correction until disposition is safe.

Use WordPress **Tools → Export Personal Data** and **Tools → Erase Personal Data** with the native verification process. Export matches the requested email independently against customer profiles and booking contact snapshots. It never derives another contact’s snapshot from a shared grouping. Exports run in ordered pages. Changes to the same identity during a multi-page export may warrant rerunning the request.

Erasure clears eligible terminal contacts and their public references, removes obsolete notification records, and converts affected replay entries into minimal tombstones through their original expiry. Pending and confirmed bookings remain protected, including unresolved appointments whose start has passed. An armed or unknown notification can also retain a record. WordPress reports retention separately from completed erasure. A retained shared profile can be revisited after its protected bookings or sends are resolved. Previously transmitted messages, downloaded exports and backups are managed outside the plugin.

## Retention and lifecycle

Periodic hourly batches use the configured retention interval, initially 365 days from terminal status. The worker never expires or cancels a pending appointment. Retention anonymizes eligible snapshots and preserves booking statistics and capacity history. A normal uninstall retains data. Explicit purge is separate, checks the owned table namespace and refuses while an armed or unresolved send could still be using personal data.

During schema upgrade AppointBridge temporarily stops admitting database work. Large historical queues are migrated in checked batches. If an administrator sees the upgrade notice after an interrupted batch, revisit the administration screen to resume. Keep a backup before database upgrades. A disabled or low-traffic scheduler may delay retention.

After restoring a database out of band, keep public booking and scheduled jobs paused. Restore the matching plugin and configuration, perform guarded schema verification before reopening the site, and confirm the AppointBridge tables have the expected InnoDB engine, ownership, columns and indexes. Validate a representative read and a synthetic booking on an isolated copy before resuming traffic. Routine requests use the ready schema gate established by the installer and migrations.

## Public booking admission

The plugin uses the connection peer and ignores forwarding headers. Deployments behind a shared proxy or NAT can share a budget. Public requests use fixed windows and keyed, expiring subject digests. The generic Retry-After is a minimum retry hint. Separate replay allowance protects a known booking intent after new-request throttling. Booking attempts admitted before a business conflict still count against quota. Distributed abuse, targeted email throttling, pending capacity holds and contention on the shared write guard remain deployment considerations.
