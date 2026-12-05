# Garaged Circuits offline integration acceptance

This is the cross-repository acceptance gate for installing a real, reviewed
Garaged Circuits theme artifact through Kiln M13. It is intentionally local
only and never uses a production backup, production credentials, or a
network-accessible test endpoint.

## Status: synthetic integration implemented in draft; runtime acceptance pending

[Garaged Circuits draft PR #7](https://github.com/garaged/garaged-circuits/pull/7) adds a separate synthetic-only `kiln-smoke` mode, stacked on its draft K3s staging PR #5. It verifies and snapshots three reviewed local ZIP artifacts, installs only the two admitted plugin roots, and starts with Garaged Circuits absent. It keeps the existing restricted Pod, deny-all network policy, canary probes, and localhost-only forwarding. The trusted-backup restore remains unchanged. Check PR #7 CI before manual use; no live Rancher Desktop acceptance is claimed.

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

The Kubernetes backend is currently on [Garaged Circuits draft PR #5](https://github.com/garaged/garaged-circuits/pull/5), head `252a6bf19cbaeffe57ff6e4b5ad8c5cd2b42ae36`, not on main. Its trusted-restore configuration explicitly sets `DISALLOW_FILE_MODS=true`, denies ingress and egress, installs only the reviewed Git HEAD theme, and clears plugin activation. Do not weaken that mode to exercise Kiln. A separate, synthetic-only integration mode must preserve the restricted Pod, deny-all policy, containment canaries, localhost-only browser forwarding and teardown, while explicitly admitting two independently verified plugin artifacts and enabling narrowly scoped native theme modifications only in the disposable fixture. The configured home URL must be reachable from the Pod for the signed health probe without allowing external egress; a localhost port-forward on the host is not automatically reachable inside the Pod. Record the exact staging branch/commit and tested images. The normal trusted-backup mode must remain unchanged. The separate synthetic mode is implemented in draft PR #7; runtime containment, exact-artifact acceptance, and teardown are still unverified. These are acceptance gates, not evidence of passing integration.


## Synthetic Rancher finding
At Kiln candidate 214198c and Garaged Circuits staging revision 6da2787, the reviewed archives and containment passed and HTTP MCP authenticated. ZIP installation failed before completion with WordPress reporting missing `request_filesystem_credentials`; the target theme was not present on subsequent inspection. Do not reuse its approval or claim artifact acceptance. A candidate containing the upgrader bootstrap fix must pass CI, be rebuilt and independently reverified, and undergo a fresh synthetic install, activation, rollback, browser review and teardown.
