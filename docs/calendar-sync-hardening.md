# Calendar synchronization — phase 1A (review draft)

This first iteration hardens the existing single-calendar CalDAV integration, using Baïkal/SabreDAV as the intended reference server. It is not a replacement of the production sync engine yet.

## Safety and compatibility

- Validate the calendar collection and complete DAV multistatus response before reconciling records. A successful empty collection is different from a missing collection, authorization failure, malformed data or partial report.
- Resolve resources by their exact UID when a guessed URI fails. Do not infer deletion from a failed lookup.
- Use conditional creates, updates and deletes (If-None-Match / If-Match) and preserve an existing resource if the precondition fails. Retrying an identical create can recover a lost acknowledgement.
- Retain real customer appointments when the remote event disappears or is cancelled; signal that manual review is required. Existing calendar error handling surfaces the warning; this phase does not implement a conflict-resolution screen.
- Keep the remote recurring-event import transaction atomic; roll back the recurring projection if a local import fails. Scope lookups and cleanup to the provider.
- Normalize dates using Sabre VObject, respect provider time zones, event duration, all-day dates, recurring instances and overlapping sync windows.

This implementation deliberately rejects incomplete or malformed calendar-query responses instead of silently ignoring those resources. Servers that return href-only reports or omit usable ETags require separate compatibility testing before deployment.

## Before deployment

Run the repository's PHPUnit suite on PHP 8.2, 8.3 and 8.4. Use the existing Docker Baïkal service with a **separate disposable calendar**, never a real customer calendar. Follow [the development CalDAV setup](caldav-calendar-sync.md).

Acceptance checks on Baïkal:

| Scenario | Expected behavior |
| --- | --- |
| New EA appointment | Remote event created once |
| Move remote non-recurring appointment to a locally free slot | Local times updated |
| Remove remote client appointment | Local record retained and review reported |
| External busy event created / moved / deleted | Correct local unavailability |
| Mark remote busy event transparent | Local unavailability released |
| Stop Baïkal; re-run sync | Existing local appointments and previously imported recurring busy periods are preserved |
| Invalid credentials or missing collection | Failure reported, not an empty calendar |
| Recurring event with exception, multi-day and all-day events | Correct busy projection |
| Change event between GET and PUT / DELETE | HTTP precondition failure; no unconditional retry |
| Lost create acknowledgement | Re-running an identical create can recover the same UID |

## Not implemented yet

- Durable mapping of the last common local revision and remote ETag plus an atomic persistent outbox for saves and cancellations. A conditional HTTP write protects only a concurrent change after the GET; it cannot detect every edit since the last successful synchronization.
- Automatic retry/backoff for failed outgoing writes/deletes. A local cancellation whose remote deletion fails can still reappear as an imported unavailability.
- Per-provider synchronization locks and a persistent conflict inbox; a remote time change can currently be checked only against already recorded local conflicts, not all concurrently changing calendars.
- Notification of customers for a remote reschedule, and a complete manual confirmation workflow for remote cancellations.
- Multiple sources per provider, source-scoped event identities, source freshness and fail-closed booking checks. The protocol-independent policy is a starting point, not yet a multi-connector implementation.
- Microsoft Graph OAuth integration (read-only availability by default), optional ICS sources and the custom booking interface.

A later migration should introduce calendar sources, remote resource mappings, outbox records, last-common revision snapshots and conflicts. Keep local customer appointment ownership separate from external busy projections; never grant write permission to an availability-only source.
