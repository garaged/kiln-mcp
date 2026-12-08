# M14 intent: native custom-theme ZIP updates

## Outcome

Let an authorized administrator approve an update to an existing WordPress
theme using an already scanned, locally uploaded ZIP. Kiln keeps WordPress's
native theme lifecycle as its primary path and does not require a companion,
relay, shell access, or production permission changes.

## Scope

- A distinct update action for one existing theme; installation of a new ZIP
  and WordPress.org update retain their existing contracts.
- An opaque retained artifact ID and its SHA-256; no MCP-supplied archive,
  URL, path, credentials, PHP, or source.
- A local one-time administrator approval bound to the action, exact target,
  exact ZIP, expected installed state and expected active theme.
- Native WordPress theme update behavior, with separately verified recovery
  of the original theme files when the update or active frontend validation
  fails. Never report a successful recovery merely from a theme name or version.
- Bounded, redacted compatibility diagnostics for administrator use.

The initial validated filesystem transport is WordPress direct filesystem
access. Existing WordPress SSH/FTP transports remain a compatibility
investigation, not an implied guarantee. Do not weaken WordPress capabilities,
`DISALLOW_FILE_MODS`, private artifact rules, or site filesystem policy.
No changes are made to the production server.

## Outcome boundaries

Activation or version recovery is not a backup for the complete WordPress
site. Static scanning is a gate, not malware certification. The database lock
coordinates Kiln operations, not independent WordPress changes. A process
crash, lost lock, external filesystem mutation, unverified backup, or failed
recovery requires an explicit redacted failure and operator inspection.
