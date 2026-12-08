# M14 architecture notes: native ZIP update

## Trust boundaries

A locally authenticated administrator supplies the ZIP and issues an exact
one-time action approval. The MCP caller supplies only the opaque reference
and bounded identities. WordPress policy remains authoritative. PHP runs with
the site's existing permissions; the plugin must not raise privileges, turn
off the site's configuration, or accept filesystem credentials via MCP.

## Recovery design constraints

WordPress's update lifecycle offers temporary backups, but an adapter must
explicitly prove the target's pre-update contents, retention of a recoverable
backup through independent frontend verification, and restoration of those
contents on failure. A version string alone is insufficient. The recovery
implementation must reject symlink traversal, unsafe roots, unbounded trees,
existing same-target backups and non-regular files, and must account for
cleanup callbacks, exceptions, failed cleanup and process interruption.

The implementation must refuse rather than overwrite an unrelated native
backup or silently delete an unverified recovery artifact. It must provide
clear redacted operator guidance after an indeterminate result. A successful
homepage probe does not prove every route or the integrity of the database.

## Transport compatibility

The default direct filesystem path is tested first. An SSH/FTP WordPress
filesystem transport may have different path semantics and credential
requirements; do not mark it supported until a dedicated fixture proves the
exact backup, overwrite and recovery flow without exposing credentials.

## Native backup observations

`Theme_Upgrader::upgrade()` passes a temporary backup descriptor to the core
upgrader. The explicit backup argument of `WP_Upgrader::restore_temp_backup()`
was introduced in WordPress 6.6; Kiln already requires WordPress 6.9. Core's
restore may return success when its backup directory is absent, so callers must
check the backup and verify the resulting files independently. A successful
upgrader call schedules backup deletion at shutdown; retain it until the
frontend and file checks have finished. A failed call can schedule both restore
and deletion, so an adapter must not report recovery before verifying the final
state or allow cleanup of the only unverified recovery copy.

Core places its temporary backups under WordPress content and also schedules
cleanup. Access restrictions and persistence cannot be inferred from the path.
Designing the recovery store must account for web-server mappings, cleanup,
process termination and filesystem changes outside Kiln. A process that dies
before an outcome cannot report one: after reconnecting, operators need a
bounded way to identify an indeterminate operation and inspect recovery state.

A disposable container characterization test exercises a local ZIP upgrade,
confirms the original file bytes are in the native temporary backup, then
restores and checks the original bytes. This test alone does not validate the
M14 ability, frontend checks, process interruption or production safety.
