# OWAVI Easy!Appointments LAB — calendar core and reservation experience

Status: experimental branch, based on the verified LAB application commit 8f15446edda4b3548f5fd6b859cd7eac44bf1d85 (YunoHost 1.6.1~ynh5). No production or installed LAB changes. Do not deploy this branch yet.

## 1. Contract: never mix sources

| Record | Source of truth | Outbound |
| --- | --- | --- |
| Customer appointment created by EA | EA, with verified Baikal mirror and revision guard | Baikal only (dedicated calendar) |
| Internal ad-hoc unavailability, working plan or booking restriction | EA | Never by default |
| Existing event originating in Baikal | Baikal | None; consume busy interval |
| Outlook published ICS event | Outlook | None; consume busy interval |

An internal unavailability restricts reservations, not necessarily the owner's personal agenda. The current LAB erroneously queues both appointments and unavailabilities in Caldav_journal::localWrite and Caldav::sync, and Caldav_journal::deliver calls Caldav_sync::save_unavailability (ICS SUMMARY: Unavailability). Fix all three boundaries rather than only hiding the events in the UI.

Retain the existing ownership journal, ETag comparisons, conditional writes and conflict handling for actual appointment mirrors. Never guess ownership from title, description or dates. External occupied intervals must not be stored as new synchronizable appointments.

## 2. First independent core (this branch)

Ics_busy_source is a read-only candidate snapshot reader for Outlook HTTPS publishing URLs (known exact hosts, GET only, verified TLS, no redirect, no proxy, pinned public IPv4, bounded time and response size). The parser uses the existing Sabre VObject dependency and yields only merged half-open UTC busy intervals. It supports ordinary recurrences and exceptions, provider timezone, all-day dates, free/cancelled filtering and conservative tentative-event handling. Unsupported input fails rather than releasing occupied slots. URL and contents are confidential. This component is not connected to settings, workers, booking or DB yet; fixture tests are independent and do not contact an Outlook calendar.

## 3. Next integration milestone (before shipping)

- New separate source and snapshot store scoped to provider, source ID and exact covered time window. Store only busy intervals, refresh status, last-success time and optional conditional request metadata; never store the ICS body or event title. Keep credentials/ICS URL encrypted on server with app-scoped key, not rendered or logged; allow change/revoke. No public endpoint accepts a URL.
- Validate a candidate completely; atomically replace only the same source's last known-good snapshot. Failed/partial/oversized/unsupported responses preserve the last good snapshot. A valid complete empty calendar clears only that source. Record timestamps and errors without secrets. Do not confuse stale with free or disconnect with a successful empty response.
- Periodic polling (proposed five minutes, configurable), bounded timeouts, locking and retry backoff. Outlook publication itself can lag; a successful download cannot guarantee real-time upstream freshness. UI explicitly shows last successful fetch and source health. On stale/missing coverage, fail closed for affected slots and give administrator an actionable status; do not make a booking on unverified coverage.
- Apply union of working-plan / internal blocks / owned appointments / read-only external busy sources to both search and final booking check, including ANY_PROVIDER, manage mode/rescheduling and administrative creation. Update all paths using one availability service. Enforce race-safe local checks; document remote publication latency and the lack of a distributed atomic lock across systems.
- In the CalDAV outbox, default to owned customer appointment exports only. Verify explicit type at enqueue, reconciliation and delivery; a historical delete tombstone without verified type is manual review. Preserve existing imported-event protection. Never turn imports into mirrors.
- Migration of old exported local blocks: read-only audit first, listing local ID + proven remote UID and ETag, source, type, state. Preview only. Separately approve precise removal of verified unchanged generated mirrors using conditional deletion; keep local unavailability. Unknown or remotely modified records stay untouched and need review. No bulk delete, no title-matching. After acknowledged removal preserve tombstone/policy so reimport/re-export cannot resurrect it. No calendar changes merely on upgrade.
- Integrations: Baikal / CalDAV (owned appointment sync + busy import), Outlook / ICS (read-only occupancy; connect, test, refresh, health, disconnect). No premium branding. Only list known sources with meaningful status. No dynamic promises of refresh interval if upstream publishing delays exist.

## 4. Public booking experience — incremental, independent of engine

Retain backend validation, permissions, payment/notification contracts if enabled, translations, timezone, manage links and keyboard navigation. Original visual design, not an imitation of any commercial booking product.

- Compact, premium OWAVI presentation: service and duration, three next verified available time slots, expandable date/time selection; never imply permanent availability. Mobile-first, legible typography, calm whitespace, no unnecessary boxes.
- Progressive reservation: service/slot → essential customer fields → clear review/confirmation. Support back navigation without losing entered information; prevent duplicate submits, handle slot unavailable and refresh with alternative times.
- Accessible themes, responsive 360/768/1440 px, keyboard and touch, contrast, visible focus, localized date/time, errors adjacent to fields. Use real server-calculated availability, not fake static slots in the live application.
- Admin calendar: distinguish customer appointments, internal restrictions and external occupancy using labels plus color; show only availability by default for Outlook. Read-only entries must not expose edit/delete actions.
- Preserve upstream logic and migrations through narrow controllers/services, separate UI theme/assets, tests and documented changes. Rebase upstream updates on an integration branch, not by replacing a running app. Keep upstream license and notices.

## 5. Release gates

1. Offline ICS fixture tests (normal/week-based recurrence, exceptions, DST, all-day, free/opaque, empty vs corrupt, bounds/security).
2. DB integration tests covering atomic snapshots, stale windows, disconnect, overlap on booking/update, refresh concurrency, and no outbound write for internal/external events.
3. Real Baikal acceptance matrix with existing records including pending/legacy mappings, browser session/cache, cancellation, external moves, notification handling and privacy.
4. Isolated Outlook publication test with a dedicated non-production calendar and permission-authorized link; no production credentials in CI.
5. Desktop/tablet/mobile user flow and accessibility tests against fixture data; verify current LAB before/after migration including rollback.
6. Only after gates pass, build versioned release archive with pinned SHA-256, separate YunoHost LAB package and automatic backup. No changes to production, no automatic cleanup of user's current calendar.

Treat current stable LAB as a reference and keep it available for rollback. Do not package this experimental core as a working end-to-end integration before the missing gates are implemented and tested.
