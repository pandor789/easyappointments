# LAB ~ynh9 — Calendar supervision

Independent LAB branch. No migration or audit apply endpoint. Production is not contacted.

* Settings → Integrations → Baïkal / CalDAV → Calendar supervision.
* Explicit read-only diagnostic for one provider over 7, 30 or 90 upcoming days: live DAV REPORT, local appointment rows and journal, already cached Outlook busy intervals.
* The dedicated held mapping audit remains available independently for all historical rows, including those outside the date window.
* Expected mirrors require clean local provenance, known baseline, unchanged local hash, same UID and interval (not a fresh ETag verification). Repeated remote identifiers and independent same-time events are review candidates, not instructions to delete. Outlook only retains merged occupancy, never event identities. Counts are pairs, not events. Different-time duplicates cannot be established from time alone.
* Sources that are stale, incomplete or unavailable are explicitly labeled. Safe bounds: 3000 local rows/journal rows/remote occurrences per source, 100000 pair comparisons, 100 displayed findings. No source URL, UID, event title, email address or calendar details in downloadable summary.
* Internal availability restrictions: no export or notifications, including direct transport calls. Existing Baïkal and Outlook busy times constrain booking. A new Outlook conflict prevents pending confirmation delivery.
* Customer email retains its ICS attachment; when Baïkal is configured, internal recipient emails do not attach another invitation. Existing outbox delayed verification remains in place. SMTP uncertainty is not automatically replayed.
* Booking date selection shows the first three slots on the **selected date**, with an expand control; explicit selection for new booking, preserved current time in rescheduling, stale response prevention and accessible zoom. The admin appointment modal can scroll independently.
* Tests use disposable calendar, database and SMTP; no user data or server.
