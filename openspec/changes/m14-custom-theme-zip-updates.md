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

## Implementation

- `kiln/update-uploaded-theme` accepts the exact six-field request and exposes
  only the stylesheet, ZIP digest and resulting installed-tree digest on success.
- The native updater receives an in-memory package offer for the retained local
  ZIP. The operation checks the extracted tree, WordPress theme compatibility,
  and paths before core can replace the installed theme.
- The update reserves a single private recovery directory and verifies its
  contents before claiming approval. Kiln removes core's deferred backup
  callbacks for this updater instance and handles cleanup under both locks.
  Recovery verifies the original tree and probes the frontend when the target
  supplies the active stylesheet or its parent.
- An unresolved directory blocks subsequent ZIP updates and appears on the local
  status page. An administrator can determine the original and candidate content
  identities from the private manifest after an interrupted request.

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
