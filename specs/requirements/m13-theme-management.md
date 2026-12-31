# M13 requirements: approval-gated theme management

## REQ-M13-001 — bounded theme inventory
Kiln shall list at most 20 installed theme metadata records with allow-listed name, stylesheet, version, active state, parent indicator, and update availability. It shall not expose paths, source, screenshots, URLs, credentials, or plugin inventory.

## REQ-M13-002 — approved sources
Kiln shall admit only installed themes, a closed WordPress.org slug, or a locally administrator-uploaded ZIP identified by bounded metadata and an artifact digest. It shall refuse remote URLs, local paths, raw archive content, and MCP-supplied binary data. Before an uploaded ZIP install, Kiln shall reject archives without a single root matching the approved stylesheet and a root style.css, and refuse installation when the target is already installed.

## REQ-M13-003 — one-time local approval
Each installation, update, activation, or rollback shall require a current, unconsumed local `manage_options` approval bound to exact action, stylesheet, artifact/version identity, and pre-action state. Requests shall admit the exact action-specific field set regardless of JSON object field order and reject missing or extra fields. Uploaded ZIP requests shall reject null, non-string and malformed artifact identifiers at the request contract boundary.

## REQ-M13-004 — bounded effects and rollback
Kiln shall execute one exact admitted operation using WordPress-native theme APIs, recheck state and capability immediately before effect, record only redacted local evidence, and provide health-checked rollback only to the immediately previous installed theme.

## REQ-M13-005 — validation
Tests shall prove source rejection, capability denial, approval expiry/replay refusal, exact binding, update/activation behavior, rollback, source redaction, and ARM64 Rancher Desktop acceptance.

## REQ-M13-006 — uploaded archive security scan
Before retaining, approving, or installing a locally administrator-uploaded theme ZIP, Kiln shall fail closed unless a bounded archive scan accepts it. The scan shall reject malformed or unsafe archive structure (including traversal, links, excessive entry/expansion limits, and unexpected executable payloads) and high-risk PHP execution or obfuscation patterns. It shall scan every PHP-bearing file, retain only a binary pass/fail verdict and fixed reason category, and expose neither source nor match detail. This lightweight static scan is a gate, not a malware-certification claim.

## REQ-M13-007 — restricted read-only deployment profile
When `KILN_MCP_READ_ONLY` is strictly `true` before plugin bootstrap, Kiln shall register only explicitly admitted core discovery abilities, disable all Kiln effect and extension ability registration and approval pages, and expose only its fixed discovery list through its MCP server. This profile does not prevent WordPress or other plugins from modifying the site, and read operations may record local audit metadata. Verification shall cover real WordPress ability registration and MCP membership.

## Private artifact storage invariant (REQ-M13-002, REQ-M13-006)
Retained archives shall be regular, non-symbolic-link files with mode 0600 in a directory of mode 0700 outside the WordPress and document roots. Artifact lookup shall refuse an unsafe file even when its digest matches. This invariant does not establish HTTP non-disclosure through server aliases or protect against a compromised PHP worker; those remain separate deployment and concurrency gates.

## Local artifact concurrency (REQ-M13-002, REQ-M13-006)
Cooperating Kiln upload and installation operations shall acquire one non-blocking exclusive advisory lock in the validated local directory. Installation shall retain the lock through revalidation and the native upgrader call; contention shall fail closed without consuming an install approval. A failed prune shall prevent further retention. The lock shall release on exceptions and process exit. This is a single-host local-filesystem contract, not a distributed lock or a guarantee against other software modifying files or theme state.

## Frontend verification and recovery (REQ-M13-004)
Activation and rollback require both `edit_theme_options` and `switch_themes`. A no-op activation shall be refused. After switching, Kiln shall make a bounded unauthenticated request to the site-configured home URL with no redirects, TLS verification, a fresh signed challenge, and a capped response. A 200 response with both a valid challenge-bound header and a completion marker for the expected theme is required before success or rollback-record mutation. The completion marker shall be emitted only after the frontend `wp_footer` action and without a detected fatal error. The response is capped at 2 MiB; missing footer hooks, larger responses, and intermediaries that remove or cache the marker fail closed. Failed verification shall restore and recheck the pre-action theme; inability to verify recovery shall return a distinct redacted recovery failure. The probe does not prove every route works, full rendering correctness, cache/CDN configuration, or process-crash recovery. No client-selected URL or credentials are permitted.

## Native catalog version verification (REQ-M13-002, REQ-M13-004)
A catalog installation shall refuse an already installed target. Installation and update shall not report success unless the resulting installed theme version matches the approved version identity. Native updates shall refuse a package URL that differs from the exact official URL revalidated before approval consumption. CI shall exercise the native WordPress upgrader against deterministic local ZIP fixtures, including changed identity refusal, replay refusal, and installed version checks; that fixture does not validate live WordPress.org availability or package authenticity.

## Interrupted artifact retention (REQ-M13-002, REQ-M13-006)
The private staging directory shall be dedicated to Kiln. Under the same local lock, valid retention shall remove untracked exact Kiln-shaped ZIP filenames left by interrupted writes, ignore unrelated filenames, and stop if cleanup cannot complete or more than 64 directory entries are encountered. At most ten tracked archives may remain after successful retention. Test cleanup refusal, recovery, unrelated file preservation and real multipart capacity eviction.

The regression suite shall exercise a PHP fatal error after frontend output has started and verify recovery of the previous theme. The regression suite shall cover a failed rollback to an unhealthy prior theme, restoration of the healthy pre-action theme and preservation of its eligible rollback record, followed by a fresh approved successful rollback. It shall exercise a changed package at the native updater boundary, with no installed version change or replay eligibility.

The disposable container suite shall also verify private ZIP non-disclosure for fixed candidate HTTP paths and then exercise the production-profile approximation: read-only flags at real WordPress bootstrap, non-writable root-owned code and parent directories for the PHP worker, writable uploads, authenticated MCP discovery of exactly the 15 admitted read-only tools, successful health discovery, and refusal of both approval pages. Actual server aliases, Nginx/PHP-FPM and HTTPS remain separate staging gates.


## Cooperating theme-effect concurrency
All five Kiln theme-effect executors shall hold the same nonblocking,
site-specific MySQL/MariaDB advisory lock on the WordPress database connection
through admission rechecks, approval consumption, native effect, health checks,
and recovery. A busy, unavailable, reentrant, or unverified-release lock shall
fail closed. Lock contention shall not consume approval. Closing the database
session releases the server lock; an interrupted or reconnected operation can
still leave its outcome uncertain and requires operator inspection.

Before recovering a failed theme switch, Kiln shall refresh the active-theme
options and refuse to overwrite a different active theme observed after its
switch. Kiln shall also refresh and recheck the active theme after its health
probe. A separate WordPress administrator or plugin does not participate in
the Kiln lock; the external-change check is best effort, not an atomic
compare-and-swap against independently initiated WordPress changes.
A real database integration test shall prove contention between separate
connections, cover all effect adapters, reentrancy and exception cleanup, and
verify refusal to overwrite an independently changed third theme.

## Native upgrader in MCP requests (REQ-M13-002, REQ-M13-004)
ZIP installation, WordPress.org installation, and theme updates shall load the native filesystem and upgrader dependencies in non-admin requests as well as administrator requests. Exceptions during native effects shall produce a redacted failure and local audit receipt; consumed approvals are not restored and the operator must inspect potentially partial effects. Container CI shall exercise scanned ZIP installation and replay through the actual authenticated MCP HTTP endpoint, inject an upgrader exception, verify its audit record and redaction, and require a fresh approval before success. Catalog fixture tests do not by themselves prove catalog effects over HTTP.

## REQ-M13-008 — live official catalog verification
A separate, explicitly network-enabled disposable WordPress container test shall
exercise the actual WordPress.org theme metadata and package services for one
fixed inactive official theme. It shall obtain local administrator approvals,
install and update the theme through authenticated MCP HTTP, verify approved
version identities and approval consumption, refuse repeat requests, and leave
the active theme unchanged. It shall seed an older official release only in the
disposable fixture for update testing. The test must refuse an unexpected site
and fail when the live upstream service or historical fixture is unavailable;
it shall not silently substitute local catalog or package fixtures. Production,
backups and credentials are never test inputs.

## REQ-M13-009 — hardened HTTPS deployment fixture
A disposable Nginx/PHP-FPM environment shall use TLS with explicit CA and
hostname verification, root-owned non-writable application code, writable
uploads, and the Kiln read-only/file-modification-disabled profile. It shall
verify authenticated HTTPS MCP membership and discovery, anonymous refusal,
approval-page refusal, and sensitive-path denial in read-only mode. A separate
probe phase shall temporarily disable only the Kiln read-only profile in the
disposable stack, retain disabled file modifications and non-writable code,
and verify a signed frontend health probe in a PHP-FPM worker. It shall reject a certificate hostname mismatch and
prove runtime public TCP egress is unavailable. Bootstrap-only network access
for official test dependencies shall be separate from the internal runtime
network. No production site or backup is admitted. The fixture is not evidence
that any particular production server, reverse proxy, alias, certificate,
database topology, or deployment procedure is correctly configured.

The hardened fixture shall also build and inspect a disposable Kiln release ZIP,
install its validated contents through a privileged synthetic-only filesystem
step after `DISALLOW_FILE_MODS` and read-only code permissions are in place,
activate the adapter and Kiln, and compare all installed runtime files with
the exact candidate ZIP. It shall not accept production data or assert that
the fixture procedure is approved for any actual server.

## Existing native backups during catalog updates

Before consuming an official catalog update approval on the direct filesystem
transport, Kiln shall refuse a same-theme native temporary backup, a symbolic
link in its backup path, or a non-directory parent entry. Refusal shall preserve
the approval and preexisting backup. This is a point-in-time local check under
the Kiln effect lock; WordPress and other software do not acquire that lock,
and the check does not establish the safety of SSH/FTP transports.
