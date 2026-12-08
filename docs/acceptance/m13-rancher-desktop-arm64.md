# M13 Rancher Desktop ARM64 acceptance

## Status

The operator-reported ARM64 container and synthetic K3s workflows passed for candidate `94d261b7c36cea05ddb0b1261ba17ba8383627d8`; see the recorded evidence below and the separate [integration record](m13-garaged-circuits-offline-integration.md). The complete manual checklist and target-specific production gates below remain separate; passing the synthetic workflow does not imply every item was manually exercised.

## Automated baseline

From the reviewed branch, run:

    make container-preflight
    make container-test
    make container-down

Expected result: preflight identifies the intended local Docker context and architecture; the isolated real-WordPress suite passes; teardown removes the disposable stack.

Use a clean checkout at the exact reviewed PR head. Record `git rev-parse HEAD`,
`docker context show` and `docker info --format '{{.OSType}}/{{.Architecture}}'`;
the local test must use the intended Rancher Desktop context and Linux ARM64.
To avoid reusing another test stack, choose a dedicated Compose project name:

```sh
COMPOSE_PROJECT=kiln-m13-acceptance make container-preflight
COMPOSE_PROJECT=kiln-m13-acceptance make container-test
COMPOSE_PROJECT=kiln-m13-acceptance make container-down
```

The final command removes that project's disposable containers and volumes.
Record failures before teardown; do not report acceptance for a different SHA
or architecture.


## Read-only profile acceptance

In a separate disposable WordPress process, define `KILN_MCP_READ_ONLY` as boolean `true` before Kiln loads. Confirm that read abilities are registered, effect and extension abilities are absent from the WordPress registry and MCP discovery, and approval pages are absent. Record the exact commit and result. Audit receipts can still update local metadata; other plugins are outside this profile.

## Garaged Circuits integration

Before considering M13 accepted, complete the separate [offline Garaged Circuits integration gate](m13-garaged-circuits-offline-integration.md). It uses a reviewed, checksummed theme artifact in the separate synthetic-only K3s staging workflow; the trusted-backup workflow remains unchanged.

## Private ZIP staging prerequisites

The draft upload path requires `KILN_MCP_PRIVATE_ARTIFACT_DIR` to name an existing directory outside both the WordPress root and the web server's document root. The PHP worker must own it, with mode 0700. Configure it before WordPress boots; do not place it under uploads. An unset or inadmissible directory causes ZIP intake to fail closed.

Real multipart upload, failure cleanup, storage limits and permission regression coverage passed in the disposable container suite. HTTP non-disclosure checks for fixed candidate paths are now included; verify their CI result at the acceptance head. A path outside the document root alone does not prove it is unreachable through a server alias or another service. Verify server mappings and temporary upload storage in the target environment. Do not use this draft workflow on production.

## Reordered request regression

The disposable container suite must accept the complete ZIP installation
request when its JSON fields are reordered. It must reject changed digest,
changed active theme, missing artifact and an extra source field before the
native effect, and demonstrate that those denials do not consume the valid
approval. Unit cases cover all five theme effects. Run these checks at the
exact release-candidate source revision; the earlier Rancher Desktop and K3s
acceptance of `43072d2` predates this runtime change.

## Local administrator flow

Use only a disposable local WordPress site and an administrator account.

1. Open **Tools → Kiln MCP theme approvals**. Confirm installed-theme inventory contains no paths, URLs, screenshots, source, credentials, or plugin data.
2. Activate one installed fixture theme: issue an activation approval, execute the matching MCP action once, and confirm its prior active theme is recorded. Confirm reused, expired, altered-target, and altered-state tokens are refused.
3. Issue a rollback approval and restore only that recorded immediate prior theme. Confirm no unrelated theme can be selected as a rollback target.
4. For a WordPress.org slug, issue an install approval and execute it with the exact returned identity. Confirm a version change invalidates the approval. No remote URL may be entered or returned.
5. Upload a small known-safe local theme ZIP. Retain it only after the scan accepts it, issue installation approval with its opaque ID and digest, and execute the matching action once.
6. Confirm the ZIP workflow refuses traversal, links, oversized or expansive archives, unexpected executable files, and representative high-risk or obfuscated PHP. A refused archive cannot receive approval.
7. For one installed theme with an available official update, issue update approval and run the matching action once. Confirm no-update themes and changed identities are refused.
8. Repeat selected effect actions as a subscriber. Confirm every attempt is denied.
9. Confirm MCP responses, receipts, and operator pages reveal no archive content, source, path, URL, credential, PHP finding, or stack detail.

Do not use production credentials, a publicly exposed Docker listener, an arbitrary remote package URL, or an unreviewed PHP archive.

## Private artifact regression
The automated multipart suite must verify that a retained ZIP has mode 0600, that a same-digest package changed to mode 0644 is refused, that a same-digest symlink is refused, that a staging directory changed to mode 0755 is refused, and that the original restored private file remains eligible. The test adapter is disposable-only. Confirm the suite passes at the acceptance commit; HTTP alias exposure and concurrent lifecycle behavior remain separate release gates.

## Artifact concurrency acceptance
The disposable multipart suite must prove that a second lock acquisition is refused without entering its callback and that the lock is reusable after an exception. Run the complete upload/install/expiry flow with serialization enabled. Verify the target is a single-host local filesystem supporting advisory locks; do not assume support on a shared or network filesystem.

## Frontend health acceptance
The disposable real-WordPress suite shall exercise successful activation and rollback through an actual independent frontend request and fixture 503 and post-output PHP fatal failures during activation, verifying restoration, one-time approval consumption, and absence of a success record. Separately verify that the production-style staging site can reach its own configured home URL without redirection, with TLS validation, and that cache/proxy layers pass the fresh signed probe. The homepage must execute `wp_footer` and its complete response, including Kiln's signed completion marker, must fit within 2 MiB; otherwise activation fails closed. A failed or unverifiable recovery is a release blocker; the homepage probe alone is not a complete site smoke test.

## Catalog fixture acceptance
The disposable real WordPress suite shall exercise actual native theme installation and update using deterministic catalog metadata and locally generated versioned ZIPs. Confirm wrong version refusal, replay refusal, resulting installed versions, and preservation of the active theme. The fixture intercepts download transport only in the disposable test adapter; live WordPress.org catalog and package availability remain a separate operator integration gate.

## Storage recovery and capacity
Use a directory dedicated exclusively to Kiln; do not store other application data there. The disposable multipart suite shall inject an expired path that cannot be deleted, prove retention refuses, restore the path, prove expired and interrupted-write ZIP cleanup while preserving unrelated names, and exceed the ten-record capacity through actual uploads to verify eviction of metadata and bytes. Do not treat this as proof of safe behavior on a distributed filesystem.

The catalog suite shall also refuse an already installed target with a new approval and refuse a package substituted by the native upgrader after validation, consuming the attempted approval without changing the installed version. The frontend suite shall prove failed rollback restores the pre-action active theme, preserves the rollback record, and permits a fresh successful rollback after the fixture is repaired.

## Production-profile container acceptance
After mutable container smoke, the disposable stack is switched to `KILN_MCP_READ_ONLY=true`, `DISALLOW_FILE_MODS=true`, and `DISALLOW_FILE_EDIT=true`, with root-owned non-writable code and a readable non-writable configuration. The actual PHP worker must be unable to write code or parent directories while uploads remain writable. Verify actual authenticated HTTP MCP discovery contains exactly the fixed 15 read tools, health discovery executes, and both administrator approval pages return 403. This is a production-profile approximation using the existing disposable Apache container, not hardened Nginx/PHP-FPM deployment acceptance. The stack is no longer suitable for mutation tests afterward; destroy it before a new manual mutation session.


## Theme-effect concurrency acceptance
The WordPress container suite must exercise the five effect adapters while a
second database connection owns the site's advisory lock, refusal of nested
acquisition, lock release after an exception, and recovery when another theme
becomes active during a probe. Record the actual database topology: this lock
coordinates Kiln requests only when they use one authoritative MySQL/MariaDB
server with session-affine connections. It cannot prevent a WordPress admin or
another plugin changing the theme between checks. If a database connection is
lost or Kiln reports unverified recovery, inspect the actual active theme and
site before any retry.

## ARM64 candidate acceptance — operator-reported, 2026-12-08

On Rancher Desktop with Docker context `rancher-desktop`, Linux ARM64 and
Compose 5.3.1, the operator ran `make container-test` at source commit
`94d261b7c36cea05ddb0b1261ba17ba8383627d8`. The multipart/catalog,
container smoke and hardened read-only HTTP checks passed; the disposable
Compose containers, network and volumes were removed. The container-built
release ZIP passed archive inspection and checksum verification; its SHA-256
is `bbd9fd2f499b386aa2afe3caf64c140ad2f88ff9145d376c3aa6630f92b40da4`.
The separate K3s test compared all 75 running plugin files against that ZIP.
This does not certify other builds, production, or every manual case below.

## Additional automated negative coverage

[Quality CI run 48127509644](https://github.com/garaged/kiln-mcp/actions/runs/48127509644)
passed on `9ce683f9ce28d34f4cee956ad738adace7462ac4`. In disposable
WordPress, the subscriber and author roles were denied all five registered
theme-effect abilities with structurally valid requests and matching local
approvals. The suite confirmed the approvals remained unused and that the
installed and active themes did not change. Subscriber MCP initialization
was independently refused; the author role could initialize MCP. The role
tests invoke the WordPress ability layer and do not claim individual HTTP
execution of each effect.

The same container suite submitted ZIPs containing traversal, a Unix symlink,
an oversized member, high compression, an executable script, and obfuscated
PHP to the actual admin upload form. Every fixture was refused without
reporting retention or revealing its member names or PHP match. Unit tests also cover
the ZIP entry-count limit. These are automated fixture checks, not a claim
that every item in the local administrator checklist was manually performed.
[Live catalog CI run 48127509197](https://github.com/garaged/kiln-mcp/actions/runs/48127509197)
passed real inactive WordPress.org installation and update over authenticated
MCP with separate local approvals in its network-enabled disposable fixture.
