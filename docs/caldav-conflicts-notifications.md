# CalDAV phase 1C: scoped conflicts and verified notifications

This phase is deliberately single-source (Baikal/CalDAV). Do not enable another calendar connector as part of this deployment.

## Policy

- EA-owned mirrors (durable creation provenance in the journal) are the only writable CalDAV resources. Imported busy events and recurring projections are read-only; the transport layer checks ownership, including before deletion. New calendars and old mappings without recorded provenance are not automatically promoted to owned.
- When the same appointment changes on both sides, a verified remote time is accepted locally if it does not collide. EA customer data are retained. The remote version is not overwritten by conflict resolution.
- When a confirmed EA appointment collides with an external event, no arbitrary relocation/cancellation happens. Both occupied intervals stay blocked, unrelated times are available, and the calendar's secondary conflict panel links to the existing authorized appointment editor. A subsequent free-slot reschedule or explicit cancellation changes only the EA appointment and its owned mirror.
- A successful disappearance of the conflicting busy event is re-evaluated automatically. An unknown resource state or a broken DAV connection remains fail-closed; a customer appointment is never silently cancelled by disappearance of its mirror.
- Before a customer booking or reschedule is committed, a fresh DAV occupancy check protects against a new external event since the last background sync. This is not a distributed transaction: another calendar client could still change its calendar immediately afterward.

## Email policy

The customer management link continues to use the native booking/reschedule/hash and existing POST cancellation action. New saves, reschedules and cancellations from the booking/calendar controllers persist notification intent with the local appointment and CalDAV journal. The worker verifies the local version, current DAV ETag, remote appointment times, and lack of an actual conflict (or confirmed absence of the deleted mirror). It waits **at least 30 seconds from verification**, verifies again, and sends through the existing notification templates. Multiple pending changes coalesce; obsolete jobs are not sent. Remote-only safe moves also queue an update.

Set a 15-second worker cadence to target 30–45 s after first successful verification, or approximately 30–60 s after synchronization in normal operation. A network outage, real collision or busy worker extends this interval. SMTP transport cannot promise exactly-once delivery: errors during submission or process death during sending become `uncertain`, require review, and are not blindly repeated. The cancellation snapshot is cleared after successful delivery. User-configured notification preferences remain respected. Google-only providers retain the previous notification behavior; combined CalDAV+Google verification is not implemented and must not be enabled for this phase.

## Operations

1. Back up the database and application. Apply the project's migration command on a staging installation (071 and 072). Previous journal rows have no explicit creation provenance: they remain read-only until ownership is established by an audited migration/administrative procedure. Do **not** indiscriminately promote old mapped busy events.
2. Keep the existing scheduler invoking `php index.php console sync` (e.g. every minute for inbound synchronization).
3. Add a dedicated systemd service and timer on YunoHost; substitute the actual application user and working directory. Do not run as root. The application database advisory lock coordinates overlapping worker/sync invocations.

```ini
# ea-notifications.service
[Unit]
Description=EasyAppointments verified notification worker
[Service]
Type=oneshot
User=EASYAPPOINTMENTS_APP_USER
WorkingDirectory=/ACTUAL/EA/INSTALLATION
ExecStart=/usr/bin/php index.php console appointment_notifications
```

```ini
# ea-notifications.timer
[Unit]
Description=Check EasyAppointments notifications every 15 seconds
[Timer]
OnBootSec=15s
OnUnitInactiveSec=15s
AccuracySec=1s
[Install]
WantedBy=timers.target
```

Inspect before activation: `php index.php console appointment_notification_status` (no customer content). For calendar state: `php index.php console caldav_journal PROVIDER_ID`. A genuinely conflicted appointment should be opened and rescheduled to a free slot or cancelled; there is no “overwrite the external event” action.

## Validation

GitHub Actions uses real Baikal + MySQL and an isolated Mailpit SMTP receiver, with disposable customer data. The worker delay is tested with a deterministic clock; actual SMTP submission and customer management link are checked in Mailpit. The public management link, public rescheduling and POST cancellation are tested over actual HTTP in CI. The live YunoHost configuration, real SMTP relay and visual browser interaction are separate staging acceptance gates.
