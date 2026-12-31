# Disposable Baikal acceptance test

The **Baikal integration** GitHub Actions workflow runs separate Basic and Digest scenarios on PHP 8.5. It tests both the development container (0.10.1) and the official checksum-pinned 0.13.1 archive on a loopback PHP test server, creates a fresh SQLite CalDAV calendar, migrates/seeds a new MySQL EA database, and invokes the real Caldav controller, synchronization hooks and models. The fixture is bound to the runner's loopback interface and uses fake credentials and fake appointments. No repository secrets or production services are used. The Baikal fixture is stopped or removed even on failure; the GitHub-hosted runner and MySQL service are discarded.

The test controller lives under tests and is copied into the EA controller directory only on the runner. It checks the CLI, fixture flag, database name, host and user before booting EA. Do not copy it into a live application. The Baikal seed refuses to overwrite an existing fixture.

The job must print each PASS scenario and the final BAIKAL ACCEPTANCE PASSED marker, and exit zero. The test verifies persisted DB records, UID stability, remote event data, availability conflicts, remote moves/cancellation/deletion, transparency, recurrence exclusions, all-day/multi-day events, transport errors, and Baikal's real conditional PUT/DELETE semantics. This is not a browser/UI acceptance test, a simulated simultaneous-edit race across completed sync cycles, or proof of recovery from arbitrary outages. Durable outbox and last-common-revision state remain separate work.

The 0.13.1 fixture uses the unmodified upstream release, not YunoHost's LDAP patch, MariaDB or Nginx routing. Validate the actual YunoHost installation with an isolated calendar before any package release or deployment.
