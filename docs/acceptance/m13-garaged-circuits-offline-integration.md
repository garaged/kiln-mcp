# Garaged Circuits offline integration acceptance

This is the cross-repository acceptance gate for installing a real, reviewed
Garaged Circuits theme artifact through Kiln M13. It is intentionally local
only and never uses a production backup, production credentials, or a
network-accessible test endpoint.

## Status: synthetic MCP workflow passed; broader gates pending

[Garaged Circuits draft PR #7](https://github.com/garaged/garaged-circuits/pull/7) adds a separate synthetic-only `kiln-smoke` mode, stacked on its draft K3s staging PR #5. It verifies and snapshots three reviewed local ZIP artifacts, installs only the two admitted plugin roots, and starts with Garaged Circuits absent. It keeps the existing restricted Pod, deny-all network policy, canary probes, and localhost-only forwarding. The trusted-backup restore remains unchanged. Check PR #7 CI before manual use. A scoped live Rancher Desktop run is recorded below; it does not establish every acceptance gate.

The disposable real-WordPress smoke suite now exercises approved ZIP installation,
activation, immediate rollback, and failed-frontend recovery. The exact
Garaged Circuits artifact and K3s staging path remain distinct acceptance gates;
synthetic fixture evidence is not a substitute for the reviewed theme artifact.

The Garaged Circuits CI package job also runs Kiln's real archive and
stylesheet-root scanner from pinned Kiln commit
`0e7f59a87739d62fbc9bad0d6a3da719ac8dbbce` against its packaged theme.
[Theme CI run 47357044811](https://github.com/garaged/garaged-circuits/actions/runs/47357044811)
passed that scan. This is compatibility evidence for that packaged CI build
and scanner revision; it does not establish that another downloaded archive
has the same digest or that Kiln installed it.


## Required inputs

- a clean checkout of this Kiln branch;
- a reviewed Garaged Circuits release tag;
- that tag's CI-generated `garaged-circuits.zip` and `SHA256SUMS`; and
- the local Rancher Desktop K3s staging environment described in the
  Garaged Circuits repository.

Do not use a ZIP built from a dirty tree, a copied production theme directory,
or a database/archive from the former compromised server.

## Artifact chain

1. Verify the downloaded Garaged Circuits release artifact against
   `SHA256SUMS`.
2. Record the theme tag, commit SHA, ZIP SHA-256, and Kiln branch/commit in
   the acceptance evidence.
3. Run synthetic fixtures first. For representative content, use only an
   independently classified known-good current backup under Garaged Circuits'
   trusted staging policy, with live containment probes passing before import.
   That is a separate run from the synthetic no-production-data baseline.
4. Check out the reviewed Garaged Circuits integration branch
   `feature/kiln-m13-synthetic-integration`. Run its documented `kiln-smoke
   --reviewed-artifacts` command with the Kiln release ZIP, official MCP
   Adapter ZIP and reviewed theme release ZIP, each with its separately
   verified SHA-256. This mode accepts no backups. Begin with a different
   fixture theme active and `garaged-circuits` absent; do not install the
   theme by WP-CLI.
5. Upload the verified theme ZIP using **Tools → Kiln MCP theme approvals**.
   The upload must scan cleanly, then issue one opaque artifact ID and digest.
6. Issue the exact local ZIP installation approval, invoke only the matching
   Kiln ability, and activate the installed theme with a separate one-time
   approval.
7. Check homepage, archive, post, page, search, comments, media,
   admin/editor appearance, and mobile layout. The localhost HTTP test does
   not validate production HTTPS or Cloudflare behavior.
8. Prove refusal cases: a changed ZIP digest, replayed approval, changed
   active-theme state, a remote URL, a filesystem path, raw archive input,
   and a subscriber caller.
9. Roll back only to the immediately prior theme through Kiln. Repeat the
   route smoke check and confirm the Garaged Circuits release directory
   remains intact.
10. Destroy the staging namespace and remove local artifacts that are not
    retained under the approved release-evidence process.

This validates Kiln's theme-management boundary against the actual custom
theme without widening Kiln to read theme source, backup contents, server
configuration, or production data.

## Reviewed upstream staging dependency (2026-12-04)

The Kubernetes backend is currently on [Garaged Circuits draft PR #5](https://github.com/garaged/garaged-circuits/pull/5), head `252a6bf19cbaeffe57ff6e4b5ad8c5cd2b42ae36`, not on main. Its trusted-restore configuration explicitly sets `DISALLOW_FILE_MODS=true`, denies ingress and egress, installs only the reviewed Git HEAD theme, and clears plugin activation. Do not weaken that mode to exercise Kiln. A separate, synthetic-only integration mode must preserve the restricted Pod, deny-all policy, containment canaries, localhost-only browser forwarding and teardown, while explicitly admitting two independently verified plugin artifacts and enabling narrowly scoped native theme modifications only in the disposable fixture. The configured home URL must be reachable from the Pod for the signed health probe without allowing external egress; a localhost port-forward on the host is not automatically reachable inside the Pod. Record the exact staging branch/commit and tested images. The normal trusted-backup mode must remain unchanged. The separate synthetic mode is implemented in draft PR #7. A later scoped runtime record follows; other production and route gates remain separate.


## Synthetic Rancher finding
At Kiln candidate 214198c and Garaged Circuits staging revision 6da2787, the reviewed archives and containment passed and HTTP MCP authenticated. ZIP installation failed before completion with WordPress reporting missing `request_filesystem_credentials`; the target theme was not present on subsequent inspection. Do not reuse its approval or claim artifact acceptance. A candidate containing the upgrader bootstrap fix must pass CI, be rebuilt and independently reverified, and undergo a fresh synthetic install, activation, rollback, browser review and teardown.


## Synthetic Kiln M13 run — operator-reported, 2026-12-05

On macOS ARM64 with Rancher Desktop, context `rancher-desktop`,
`kubectl v1.37.1` and `Kubernetes v1.36.5+k3s1`, the operator reported:

- Kiln source candidate `43072d27bf3f936aded9cbba7dc4cba0c9fafc27`;
  its container-built ZIP SHA-256 was
  `dc665d600ff54a3ec5c9de2bec4f3e3c94bfebaea2ba6f374524cfb7623004fe`.
  All 75 running plugin files matched that ZIP. The Mac `make container-test`
  passed.
- MCP Adapter v0.7.1 ZIP SHA-256
  `c8bc28f83d3c39beffa2add4f6becc0b1ae54097df433697d1dbe6520a80d769`.
  Garaged Circuits theme ZIP SHA-256
  `e3279e29812be413de31c4814ab4da4e8e63158271ace01d1880f06d84111c0e`
  was obtained from CI run 47364585032. It was a PR artifact, not an
  attested release tag.
- Authenticated MCP installed the scanned ZIP, refused a repeated install
  request, activated the theme with a successful frontend probe, and rolled
  back to `twentytwentyfive`. The operator visually confirmed the theme and
  opened a post. A repeated request can be refused for multiple reasons;
  this observation alone does not establish token replay as the cause.
- A newly retained ZIP was confirmed present, while four candidate HTTP paths
  under the private-directory names, uploads, and site root returned 404.
  This is targeted non-disclosure evidence, not a proof against all aliases.
- A fresh containment run passed Restricted PodSecurity and default-deny
  probes, including positive cross-Pod control. The staging namespace and
  local disposable state were destroyed and their absence was verified.

Runtime image IDs reported before teardown:

| Container | Image ID |
| --- | --- |
| CLI | `wordpress@sha256:df224f633697444bbd1d2ca54b357b4f86834f82a74881b3e1acfbcc761025bb` |
| Database | `mariadb@sha256:d36f18d65a0459510b8b0f643b226a6d299e3206486e2b64ff20754a6d291707` |
| Ingress | `nginxinc/nginx-unprivileged@sha256:7377697a821c131a924a7105fafbe7414db4e9fcc77a6f08f776f33f141ec3f8` |
| Web | `wordpress@sha256:c927ea529e092bbfe84eeef2999d24574ae5731691b0d76ac7f6a567d4e4cafb` |

The Rancher Desktop application version and the corrected run's original
startup log were not supplied. The initial staging checkout was
`6da2787a697436455bd6ade45f6174fedfab6908`; do not infer an unreported
checkout SHA for the corrected run. These reported image IDs are evidence,
not immutable image pins.

The user did not report testing every route, negative condition,
HTTPS/proxy configuration, actual
production database topology, or production deployment. CI fixture and
separate hosted tests provide additional evidence but do not replace those
gates. No production backup or credentials were used.


## Live WordPress.org integration in CI

[Live catalog CI run 47538921934](https://github.com/garaged/kiln-mcp/actions/runs/47538921934)
passed on `4a9f0d0a17c7e49f34ec42f3077346aa47746581`. In a disposable
network-enabled WordPress container, the test obtained admin approvals and
installed the actual inactive WordPress.org Twenty Twenty-Four theme at 1.6
through MCP, then seeded its official 1.0 release and updated it to 1.6
through MCP. It verified result identities, consumed approvals and unchanged
active theme, without catalog/package transport fixtures. This is a snapshot
of upstream availability, not production or host acceptance.


## Disposable hardened HTTPS regression

[Hardened Nginx/PHP-FPM CI run 47540056308](https://github.com/garaged/kiln-mcp/actions/runs/47540056308)
passed on `397cd34843eb4190e29274aeccee6eca73075f0b`. The fixture used
WordPress 7.1.5, PHP-FPM 8.4 and Nginx with an ephemeral test certificate.
It checked certificate and hostname verification, HTTPS MCP authentication
and the read-only allow-list, denied approval pages and selected sensitive
paths, root-owned non-writable code, writable uploads and internal runtime
network egress. A second disposable phase changed only Kiln's read-only flag
to register the signed frontend probe hooks; WordPress file modifications and
code writes remained disabled. The actual FPM worker verified the signed
frontend probe and rejected a TLS hostname mismatch.

This is hosted Linux container evidence, not acceptance of the operator's
actual server, certificate/proxy chain, aliases, MariaDB topology or approved
deployment procedure. No production data was used.


## Synthetic K3s candidate retest — operator-reported, 2026-12-08

The operator built and verified the Kiln ZIP from source candidate
`94d261b7c36cea05ddb0b1261ba17ba8383627d8`, SHA-256
`bbd9fd2f499b386aa2afe3caf64c140ad2f88ff9145d376c3aa6630f92b40da4`,
and verified that all 75 running plugin files matched it. The scanned Garaged
Circuits ZIP matched SHA-256
`e3279e29812be413de31c4814ab4da4e8e63158271ace01d1880f06d84111c0e`.
The user reported successful ZIP installation, refusal of a repeated install,
activation with a passing frontend probe, visual inspection of the homepage
and a post, and rollback to `twentytwentyfive`. A repeated request can be
refused for multiple reasons; this observation alone does not prove replay
was the cause. Approval consumption is independently exercised by CI.

The retained ZIP existed and four tested HTTP paths returned 404. Default-deny
containment passed with its positive cross-Pod control. The operator then
reported destruction of the namespace and disposable local state and verified
both were absent. These are synthetic-only results; the complete startup log
for this run was not supplied. They do not establish coverage of all routes,
aliases, production TLS/proxy behavior or database topology. The theme ZIP was
a reviewed PR artifact, not a tagged release.
