# Planned production installation

This document defines the promotion plan for Kiln after its current
milestones and offline Garaged Circuits integration acceptance are complete.
It does not authorize installation on production.

## Fixed production constraints

The Garaged.org server is a clean, hardened WordPress installation:

- the active custom theme is `garaged-circuits` under
  `/var/www/html/wp-content/themes/garaged-circuits`;
- application code is read-only to the web process; `www-data` serves it,
  while an administrator-controlled deployment path manages code;
- `DISALLOW_FILE_MODS=true` remains enabled;
- MariaDB is local-only with `local_infile=0`;
- sensitive uploads and logs are denied by Nginx; and
- existing backup monitoring and restore evidence remain mandatory gates.

Kiln must fit this model. Dashboard code uploads, automatic deployment,
and permission relaxation are excluded from this plan.

With `KILN_MCP_READ_ONLY=true`, Kiln does not register its theme install,
update, activation, or rollback abilities, and its approval pages are absent.
The proposed initial profile therefore supports theme discovery but cannot
perform the M13 theme-management workflow. In addition, disabled WordPress
file modifications and non-writable code prevent native file installation or
updates by the web worker. Enabling M13 effects on this host requires a later,
explicitly approved design and separate staging evidence; no production
write path is implied by this initial read-only plan.

**Production deployment remains blocked** until all M13 offline and security
acceptance gates pass. The merged implementation supports `KILN_MCP_READ_ONLY` set to boolean
`true` before Kiln loads: Kiln omits its write and extension abilities and
uses a fixed MCP read list. CI checks the read-only profile in disposable
WordPress and a hardened Nginx/PHP-FPM HTTPS fixture, but the actual server and
operator deployment procedure still need independent acceptance. This does
not restrict WordPress or other plugins; read operations may write audit
metadata. Validate any installation method with file modifications disallowed;
WP-CLI must not be assumed to bypass that setting.

## Future production theme-management decision

The synthetic writable M13 workflow and this server's initial read-only
profile have different trust boundaries. A future design must choose how a
specific approved theme change crosses that boundary; the following options
are candidates for review, not implemented or authorized procedures.

| Approach | Value | Main tradeoff |
| --- | --- | --- |
| Administrator deploys a separately reviewed theme package | Retains root-controlled code and existing WordPress restrictions | Does not provide unattended MCP installation or updates |
| Time-limited operator-controlled maintenance window | Could use WordPress-native theme operations during a bounded window | Temporarily weakens file-modification restrictions; other code and concurrent requests may share the window |
| Narrow privileged deployment companion | Could retain read-only web-worker ownership while admitting selected reviewed effects | Requires a new authenticated, allow-listed interface, package provenance, isolation, audit and recovery design |

Any proposed write-capable design must preserve the one-time approval and
exact-identity binding, address who can start and stop a change, prevent
arbitrary code/filesystem/shell execution, handle partial failures and
concurrent changes, and demonstrate recovery in disposable staging. It must
also determine how frontend health and rollback work with the chosen
permissions. Existing M13 tests do not establish any of those new boundaries
on this server. Rehearsal or selection of an option does not authorize a
production change.

## Preconditions

1. Kiln's release candidate is tagged, CI-green, checksummed, and accepted
   on the local offline Garaged Circuits integration gate.
2. The exact current production theme release, WordPress version, PHP
   version, MCP Adapter version, and Kiln artifact checksums are recorded.
3. A current verified backup covers WordPress files, database, uploads,
   `wp-config.php`, Nginx/PHP-FPM configuration, and recovery configuration.
   A recent restore rehearsal must be documented.
4. SSH hardening, HTTPS/Cloudflare Full (strict), local-only MariaDB,
   code integrity, filesystem ownership, and monitoring are rechecked.
5. A maintenance window, named operator, rollback owner, and decision log
   exist. The change starts only with explicit human approval.

## Controlled installation

1. Download only the approved Kiln release ZIP and SHA-256 sidecar through
   the administrator-controlled path; verify the checksum before extraction.
2. Inspect the ZIP before deployment. It must contain only the Kiln runtime
   root and no credentials, development tools, backups, or server files.
3. If Kiln is already installed, preserve the existing installed Kiln directory
   outside the web root as the rollback copy. For a first installation,
   document the clean removal procedure instead. Never retain rollback ZIPs or directories under
   `/var/www/html`.
4. After validating an exact deployment procedure in an equivalent hardened
   staging environment, install the approved MCP Adapter and Kiln artifacts
   through that administrator-controlled filesystem procedure. Preserve
   `root:www-data` ownership and read-only code permissions. Do not
   modify the production database except for WordPress' normal plugin
   activation options.
5. Activate the MCP Adapter first, then Kiln. Keep the MCP HTTP endpoint
   behind HTTPS and a dedicated least-privileged WordPress account with an
   application password; do not expose it broadly or add CORS exceptions.
6. Confirm **Tools → Kiln MCP status** is ready, then run only read-only
   discovery abilities. Do not use M13 installation, update, activation, or
   rollback abilities on production during the initial deployment.
7. Check homepage, archive, post, page, search, admin, media, HTTPS,
   PHP-FPM/Nginx logs, WordPress health, and backup monitoring.

## Rollback

If activation, status, logging, or any smoke check fails:

1. disable Kiln with the same administrator-controlled path;
2. if upgrading, restore the preserved prior Kiln directory and its exact
   permissions; for a first install, remove only the installed Kiln artifact;
3. restore only Kiln-related WordPress options if needed from the recorded
   pre-change state; do not restore the whole production database for a
   plugin-only failure;
4. repeat site and monitoring smoke checks; and
5. retain redacted diagnostics and open a corrective change rather than
   retrying in place.

A later, separately approved change may enable selected M13 theme effects in
production. It must first define its own backup checkpoint, reviewed theme
artifact, one-time local approval, operator, rollback path, and post-change
verification. The initial production Kiln deployment requires the read-only profile and
independent verification of the active configuration and available abilities.

## M13 synthetic and production-profile separation

The cross-repository synthetic K3s mode is developed in Garaged Circuits draft PR #7. Native file modifications are enabled only in that disposable, no-backup mode; its ordinary trusted-backup staging and production settings are unchanged. Kiln's CI also exercises an approximation of the production-profile filesystem boundary and actual authenticated HTTP read-only membership after the mutable suite. Neither proves the real hardened Nginx/PHP-FPM server configuration, alias behavior, HTTPS/proxy controls, or administrator-controlled installation procedure. Validate those separately with reviewed artifacts in hardened staging. Do not relax production ownership or `DISALLOW_FILE_MODS` to enable M13 effects.


## Automated hardened HTTPS fixture

A separate disposable Nginx/PHP-FPM fixture exercises the read-only Kiln
profile over certificate-verified HTTPS, with an internal runtime network and
root-owned application code. The fixture builds and verifies its own Kiln ZIP,
installs it as the container administrator after file-modification restrictions
are active, activates the adapter and Kiln, and checks the installed bytes
against that ZIP. This is a synthetic rehearsal, not an approved server script. Its separate signed-probe phase changes only the
disposable Kiln read-only flag, keeping file modifications disabled. It is a
regression tool, not a reproduction or
acceptance of the actual host. Record its CI result separately from the exact
artifact and operator-controlled deployment rehearsal.
