# M14 requirements: exact custom-theme ZIP updates

## REQ-M14-001 — closed update request

A ZIP update shall be a separately registered, approval-gated effect for one
already installed stylesheet. Admit only a previously scanned local ZIP by
opaque artifact ID and SHA-256, a bounded expected installed-state identity,
an expected active stylesheet, and a one-time approval. Reject additional
fields, paths, URLs, raw source and archives, missing targets, and packages
whose single stylesheet root does not equal the target. The closed request
contains `target`, `artifact_id`, `identity` (the ZIP digest),
`installed_identity`, `expected_active_stylesheet`, and `approval_token`.
Preserve the M13
new-install and WordPress.org contracts.

## REQ-M14-002 — authorization and exact binding

Require the current WordPress `update_themes` and `edit_theme_options`
capabilities and an unexpired, unconsumed local administrator approval bound
to the update action, exact stylesheet, exact ZIP bytes, installed-state
identity and pre-action active stylesheet. Recheck capability, archive,
target and state immediately before consuming approval and effect. Approval issuance shall require a local nonce and a confirmed preview binding
that still matches under the site and artifact locks. A refused
precondition or lock contention shall not consume approval.

## REQ-M14-003 — bounded native update and recovery

Serialize cooperating Kiln theme effects and artifact access under the
existing locks. Use a narrowly scoped native WordPress theme updater with no
client-selected download, filesystem path, shell, or code execution tool.
Before destructive replacement establish a recoverable, validated snapshot of
the existing installed theme and refuse unsafe or preexisting backup state.
Derive the expected tree identity from the scanned ZIP contents and canonical
member paths, including implicit directories. Refuse ambiguous file layouts.
On an update failure, unexpected resulting state, or failed active frontend
probe, restore and verify the exact pre-update file content; return a distinct
redacted recovery failure if recovery cannot be verified. For an active theme
or its active parent, run an independent bounded frontend probe after the update
and after any recovery. Do not overwrite an independently changed active theme.

WordPress temporary backup cleanup and shutdown semantics shall be accounted
for explicitly. A reported successful recovery requires evidence of restored
files and, where applicable, a healthy frontend. Lost processes, noncooperating
filesystem changes, external aliases, and broken site backups are not covered
by this guarantee. Preserve an unverified private backup for operator inspection.
A recovery slot surviving a request shall block further ZIP updates until an
operator resolves it. Only single-site WordPress installations are admitted so
that every active frontend affected by the update can be verified.

## REQ-M14-004 — redacted compatibility diagnostics

Provide bounded administrator-facing status explaining whether the selected
profile, WordPress policy, and supported filesystem transport admit native
theme file changes. Do not return filesystem paths, credentials, remote hosts,
source, package URLs, stack traces, or secret values. Never force a filesystem
method, request credentials through MCP, or bypass `DISALLOW_FILE_MODS`.
The ZIP update requires WordPress to select direct filesystem access.

## REQ-M14-005 — validation

CI shall exercise real WordPress ZIP updates and recovery with disposable data,
including active and inactive targets, existing-version binding, changed ZIP,
replay, wrong target, denied capability, unsafe archives, backup collisions,
concurrency, native failure, broken frontend, restoration failure, and redacted
responses. Tests shall verify file bytes and approval preservation or consumption
as applicable; no test may rely solely on a stylesheet/version check. A local
Rancher Desktop acceptance shall use a verified custom theme ZIP and no
production data. Unsupported filesystem transports shall fail explicitly
without exposing credentials. No production deployment is authorized.

## REQ-M14-006 — administrator content identity

An administrator with theme options access may request a redacted, deterministic
content identity for one locally installed theme. The request must use a local
nonce and a bounded stylesheet, resolving its directory through WordPress rather
than accepting a filesystem path. The scan shall refuse links, non-regular
files, inaccessible trees, more than 4096 entries, more than 64 MiB of content,
or excessive depth. The identity shall include file paths and file contents
and empty directory names, but expose no names, paths, or source. It is an
observation, not an atomic snapshot or a recovery copy; independently changing
files can invalidate it and it does not itself authorize an update.

## REQ-M14-007 — non-mutating ZIP update preview

A locally authenticated administrator may preview a binding for one installed
theme and one retained, currently rescanned ZIP. The ZIP root shall match the
target. The binding shall include the exact target, opaque artifact ID, archive
SHA-256, installed content identity and active stylesheet, using a deterministic
domain-separated encoding. Preview shall hold the artifact lock, disclose no
paths or source, and change neither theme state nor approval records. It is a
point-in-time observation, not an approval, recovery snapshot, or update.
The preview shall refuse if the active stylesheet changes during inspection.
The eventual effect must revalidate all components under its effect locks.
