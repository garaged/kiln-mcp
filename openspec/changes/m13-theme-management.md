# M13: approval-gated theme management

## Change
Add a small, explicit theme-management capability bundle: inventory, approval-gated WordPress.org or locally uploaded ZIP installation/update, exact activation, health-checked rollback to the previously active installed theme, and redacted local audit evidence.

## Constraints
- no arbitrary network URL or filesystem source;
- no MCP ZIP upload, raw archive, theme source, PHP/CSS, or paths;
- every locally uploaded ZIP is fail-closed scanned for unsafe archive structure and high-risk PHP execution/obfuscation patterns before it is eligible for approval;
- no bulk operation, delete, automatic update, plugin management, or global-style mutation;
- no effect without one-time local administrator approval; and
- failed activation must preserve/recover the prior active theme where WordPress can do so safely.

## Read-only deployment profile
A site operator may set `KILN_MCP_READ_ONLY` to boolean `true` before bootstrap. Kiln then omits mutation and extension ability registrations and approval pages, and the MCP server uses an explicit discovery-only allow-list. Audit receipts can still update local metadata. This does not constrain WordPress or other plugins. Verify behavior in real WordPress before using the profile for production.

## Private artifact storage hardening
Require 0700 staging directories and 0600 regular packages; refuse symlink substitution and unsafe package permissions before digest reads. Exercise these invariants using the authenticated disposable WordPress multipart upload flow. Server aliases, concurrent lifecycle operations, and recovery remain separate gates.

## Serialized artifact lifecycle
The local ZIP upload and install paths share a non-blocking filesystem advisory lock. Hold it through metadata changes, scan revalidation, approval consumption, and native installation. Abort retention on cleanup failure and test contention and exception release in disposable WordPress. Distributed filesystems and concurrent non-Kiln modifications remain outside this guarantee.

## Independent frontend probe
After an approved switch, verify a separate uncached homepage response using a signed challenge and theme-bound opaque response marker. Refuse redirects, failures, empty responses and mismatched markers. Restore and verify the previous active theme on failure. Require a second challenge-bound completion marker after `wp_footer` and a fatal-error check at shutdown, so a fatal after output cannot pass solely on an earlier 200 and header. Bound the response to 2 MiB; a missing footer, missing completion marker or oversized response fails closed. The real WordPress container fixture remaps only the test-runner URL to the web container and exercises 503 and post-output fatal failures. No production transport override is added.

## Native catalog effect verification
Reject catalog installation over an existing target, verify installed version identity after both native effects, and bind the native update download to the previously admitted exact official package URL. Exercise catalog metadata and download transport through disposable local fixtures only; production code continues to use native WordPress.org integration.

## Interrupted retention recovery
Scavenge exact untracked Kiln ZIP names in the dedicated private directory while holding the artifact lock; never traverse entries or delete unrelated names. Bound scanning, refuse failed cleanup, and verify that real multipart uploads retain at most ten archives. Operator intervention is required if the directory is corrupted or unexpectedly crowded.

## Additional negative effect coverage
Exercise failed rollback and fresh recovery, refusal of catalog install over an existing target, and a changed native update package after approval validation. Keep the existing trusted backup staging restrictions intact; use a separate synthetic integration mode for future K3s artifact admission.

## Production-profile approximation
After the mutable container suite, switch only the disposable stack to the read-only profile and enforce root-owned application code. Exercise the actual HTTP MCP allow-list and admin-page denial. Verify fixed private artifact URL candidates before switching profiles. This does not authorize production deployment or alter the hardened server's existing configuration.


## Coordinated theme effects
Use one nonblocking site-specific MySQL/MariaDB advisory lock for all five
Kiln theme effects, with the existing ZIP artifact lock nested inside it.
Do not consume approval when contention denies the effect. Refuse reentrant
acquisition and unverified release; closing a DB session releases the server
lock. Refresh active-theme options and refuse recovery when a different theme
is already observed. This coordinates Kiln requests only, assumes a single
authoritative database server and session-affine connection, and cannot make
external WordPress changes atomic. A lost connection or independently changed
theme needs operator inspection; do not claim fully automatic crash recovery.

## Native upgrader HTTP bootstrap
Load WordPress filesystem and native theme-upgrader dependencies for ZIP and catalog installation and updates, including requests without admin bootstrap. Record native upgrader exceptions as redacted failures; an exception may occur after approval consumption or a partial filesystem effect. Exercise the ZIP path and exception handling through actual authenticated MCP HTTP, not only admin-post or WP-CLI fixtures. Live catalog access remains a separate gate.


## Live WordPress.org catalog verification
An independently isolated CI job opts in to real WordPress.org metadata and
package downloads, obtains local administrator approvals, and performs install
and update over authenticated MCP HTTP against a fixed inactive official theme.
It seeds an older official release only inside the disposable fixture, verifies
resulting version identities and one-time approval consumption, and cleans up
the Compose project. No production or backup input is admitted. Upstream
unavailability is a visible failure, not a fixture fallback.


## Hardened Nginx/PHP-FPM HTTPS fixture
Exercise the read-only profile, root-owned code and writable uploads in a
separate disposable Nginx/PHP-FPM deployment. A private, ephemeral test CA
supports certificate and hostname verification without disabling TLS checks.
A second phase changes only the disposable Kiln read-only flag so its signed
probe hooks are registered; filesystem write restrictions and WordPress file
modification prohibitions stay enabled. The PHP worker runs the signed probe
through the same HTTPS URL; a wrong hostname must fail verification. Isolate runtime containers from public
egress after the bootstrap-only download step. Actual production host security,
database topology, aliases and operator deployment remain separately validated.

## Order-independent closed request contract
Accept the exact action-specific field set independently of JSON object order.
Reject missing and extra fields without weakening approval bindings. Unit tests
cover every effect action; authenticated MCP HTTP tests exercise reordered ZIP
installation, changed identity and state, missing artifact, and an extra source
field. They verify the denials preserve the approval before the native effect.

## Packaged hardened-install rehearsal
Build a fresh candidate ZIP inside the isolated test, inspect its archive and
checksum, then install its validated runtime contents using a privileged
fixture step after WordPress file modifications and web-worker code writes
are disabled. Activate the adapter and Kiln and compare every installed file
to the candidate before running the existing HTTPS/read-only checks. This
fixture is not a production deployment tool or permission to deploy.
