# OWAVI LAB calendar core — ~ynh6 development candidate

**Do not install this branch on a live server yet.** The current stable LAB package is 1.6.1~ynh5. Work here is on a separate application branch; no YunoHost package release, real Outlook publication link, automated timer, production calendar, or remote cleanup is part of this commit.

## Implemented

- Outlook / ICS settings page limited to users allowed to edit both system settings and providers, with provider scope checks, POST/CSRF mutation, no query-string secrets, no re-display of the link. Verify a download before replacing configuration. One subscription per provider. Link encrypted with an authenticated, provider-bound key derived from the app encryption configuration; preserve that configuration during backup/restore.
- Isolated UTC snapshot storage. Successful complete reads replace only the subscribed provider's snapshot. A failed read preserves the previous intervals. Automatic refreshes use a five-minute minimum interval, with generation and attempt tokens to reject a late result. Dates outside the 91-day fetched window or a last success older than 20 minutes are not bookable. These are conservative defaults; published Outlook feeds can lag behind Outlook itself.
- Both single and multiple-attendant availability calculation and final booking check include the snapshot. Model-level guard also catches direct new/moved customer appointments; existing bookings are not cancelled or moved merely because Outlook occupancy changes. Ambiguous repeated clock hours are conservatively blocked.
- CalDAV writes now limited to known owned customer appointments at enqueue, journal delivery, and transport boundary. New/edited/deleted internal restrictions stay local. Outlook intervals are never inserted as appointments or exported to CalDAV.
- Migration 073 detaches verified owned local restriction mappings and holds their journal records, without contacting Baikal. Copies already present in Baikal remain there and may be imported as separate read-only busy intervals. Unknown old pending deletion types are held for manual review, not sent. Admin status displays held count. Read-only CLI audit: `php index.php console caldav_held_inventory <provider_id>`.
- Explicit CLI polling command: `php index.php console outlook_sync`. Run from the application's directory as its own service account, not as root. No timer is created by the application branch; a future isolated LAB package should offer a scoped worker after real validation. With no worker, a connected source becomes stale and closes unverified reservation slots; manual refresh remains available.

## Release blockers

1. Current commit's CI (PHP and frontend), standalone ICS fixtures, real Baikal Basic/Digest acceptance matrix, including DB/HTTP tests for local restrictions / historical migration / Outlook projection, offline failure, staleness and replacement race.
2. Live read of a deliberately shared, dedicated Outlook test calendar, using a confidentiality-preserving published ICS link. Only exact supported Outlook publishing hosts (HTTPS, no redirects) are accepted initially. Never paste the real subscription URL into GitHub, tickets, logs or chat. The fixture reader exercises the parser and snapshot persistence, not the public Microsoft endpoint.
3. Isolated package build, pinned archive integrity, migration against a disposable copy of the ~ynh5 database, backup/restore smoke test and app-specific scheduling. Leave the stable YunoHost branch unchanged until these are verified.
4. Manual preview of old generated mirror cleanup. No deletion until owner separately approves the exact verified matching remote UID and ETag. If remote content changed, leave it alone.
5. The public booking visual redesign, admin calendar overlay labels and multi-source-per-provider configuration are later stages, not claimed in this candidate.

## Suggested acceptance on the real test server, after package approval

Connect only a dedicated test calendar. Create a local restriction and confirm no remote copy. Create a customer appointment and move its verified Baikal mirror in both directions. Create/move/remove a busy Outlook test event and refresh the published ICS when Microsoft makes the new data available. Confirm it blocks/releases the booking window but produces no event in Baikal. Exercise a failed refresh, private source/expired link, stale state and restart. Do not select or link a production calendar.
