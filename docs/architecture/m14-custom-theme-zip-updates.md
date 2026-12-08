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
