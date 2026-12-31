# OWAVI LAB – Baikal validation gate (transport V2)

This branch is based on the exact application revision shipped in the existing YunoHost LAB package: `6f85f2b13d00e1091eb1f4537b18b75f75c6c743`. Do not deploy it over `easyappointments` or change the package release checksum until the staging gates pass.

## Scope of this correction

- Negotiate HTTP Basic/Digest through libcurl using the same-origin request guard; preserve DNS pinning.
- Preserve DAV methods on same-origin 301/302 redirects.
- Require a real 207, a single successful readable calendar collection in the PROPFIND response and a valid complete REPORT in the connection test.
- Exercise the existing bidirectional, recovery, conflict and notification acceptance scenarios independently for Basic and Digest. The matrix covers the previous 0.10.1 fixture and the checksum-pinned official 0.13.1 archive. The latter is upstream Baikal on a loopback PHP test server, not the YunoHost LDAP-patched installation.

## Required staging gates

1. Inspect the installed LAB version, worker approvals/timers, PHP cURL, actual Baikal endpoint and configured authentication. Do not copy passwords, authorization headers, event content, or customer data.
2. Run the Basic/Digest × Baikal 0.10.1/0.13.1 matrix; if no workflow appears, select the branch and dispatch the Baikal integration workflow when available. Resolve all failures before release.
3. Validate against an isolated test calendar on the actual Baikal 0.13.1 installation. Use a disposable account/calendar where possible. No real emails.
4. Verify EA-created event, EA rescheduling, EA cancellation, remote rescheduling, remote external busy creation/move/deletion, recurring and all-day busy periods, same-slot collision, repeated sync, temporary outage/retry, and wrong credentials. A missing EA-owned appointment on the remote side must enter review; it must not silently cancel a customer booking.
5. Verify workers under the existing LAB service account, test the scheduler status and ensure the production site/DB and other calendars remain unchanged. Back up the LAB independently before upgrading; do not rely on the current scheduled backup exclusion.
6. Only after these gates, prepare a versioned YunoHost package release using a validated application archive and SHA-256. Maintain independent permissions and SMTP test safeguards.

## Next functional iteration

The existing source is designed for one CalDAV calendar per provider. A usable configuration screen should discover the principal and calendar-home-set, list calendars with labels and privileges, distinguish one writable professional calendar from additional read-only busy sources, and provide test/status/retry information. Do not expose private titles or descriptions on the booking interface. Multiple sources require source-scoped identities and an explicit conflict and migration policy; this branch does not implement that architecture.
