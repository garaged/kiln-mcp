# M14: WordPress-native custom-theme ZIP update

## Intent

Close the gap between installing an uploaded theme ZIP and updating an existing
custom theme. Preserve the host-neutral WordPress API path; an optional
privileged server companion is not part of this change.

## Required sequence

1. Scan and retain the administrator-uploaded ZIP using the existing private
   artifact mechanism.
2. Bind a distinct update approval to the exact target, archive digest,
   installed-theme state and active-theme state.
3. Acquire the same site and artifact locks used by M13 and revalidate.
4. Use WordPress's native update lifecycle only after a verifiable recovery
   snapshot is established; keep the original until verification completes.
5. Verify resulting files and active frontend where relevant. Restore and
   verify the original on failure, or report a distinct recovery failure and
   preserve recovery evidence.

The shared uploaded-ZIP request contract also refuses a null or malformed artifact
identifier before the adapter can admit an effect. This is a hardening of the
existing installation contract, not the M14 update implementation.

The local approval page also permits an administrator to inspect a bounded
content fingerprint of an installed local theme. This is an observation and
must be recomputed under the effect locks before approval consumption; it is
not a backup, an approval, or evidence that an update has completed.

The existing official catalog updater now refuses a preexisting same-theme
native backup on the direct filesystem before approval consumption. This
protects that existing path, but does not implement the separate M14 ZIP update,
private recovery, or protection against noncooperating filesystem changes.

The administrator page can also preview a domain-separated binding over a
retained ZIP and the observed installed/active state. The preview rechecks the
archive and target under the artifact lock, rechecks the active stylesheet,
and never issues an approval or
changes theme state. It is not sufficient authorization for an update: approval issuance and execution must revalidate the binding under their locks.

The locked preflight can now compare a closed request against freshly observed
artifact, installed-tree and active-theme identities. The caller must hold the
artifact lock; the future effect must also hold the site lock and check
capabilities and recovery before claiming approval. This check performs no
update or approval consumption.

The pure request contract now defines a distinct ZIP-update action and a closed
request with both archive and installed-tree identities. Its approval binding
uses the same domain-separated digest as the preview. Unit tests check changed
ZIP and installed-tree refusal. The existing approval store now supports exact
ZIP-update issuance and consumption, tested against disposable WordPress
options for changed bindings and replay. Callers remain responsible for
revalidating the artifact and site state under locks. The local administrator form issues approval only after reproducing the exact
confirmed preview under the site and artifact locks. The ZIP update effect
remains pending.

The locked ZIP preflight now derives the expected installed tree fingerprint
from canonical member names and bytes. A disposable WordPress install compares
this fingerprint with the actual tree, including an implicit directory.

## Native API investigation

WordPress's `Theme_Upgrader::install(... overwrite_package=true)` is not
equivalent to `Theme_Upgrader::upgrade()`: the latter supplies a temporary
backup and update lifecycle hooks. Its backup is normally scheduled for
cleanup at shutdown, and core restores a failed installation at shutdown. An
M14 adapter must prove its own recovery and cleanup ordering rather than
assuming that a return value means a backup was restored or will remain.

The native temporary backup lives under WordPress content and may be subject
to host HTTP mappings; do not assume it is private. Existing same-slug backup
state must not be overwritten or silently destroyed. An independently changed
theme or a crash may require operator recovery.

## Validation and deployment

Tests use synthetic content and a disposable WordPress environment. Existing
M13 activation, ZIP installation, official catalog update and hardened
read-only behavior must remain unchanged. Production use, a privileged helper,
and credentials over MCP are out of scope.
