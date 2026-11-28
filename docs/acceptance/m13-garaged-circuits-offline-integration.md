# Garaged Circuits offline integration acceptance

This is the cross-repository acceptance gate for installing a real, reviewed
Garaged Circuits theme artifact through Kiln M13. It is intentionally local
only and never uses a production backup, production credentials, or a
network-accessible test endpoint.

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
3. Restore only independently classified known-good representative content
   through Garaged Circuits' trusted K3s staging workflow. Its network
   containment smoke and synthetic restore regression must already pass.
4. Install Kiln and the official MCP Adapter as separately reviewed local
   plugin artifacts. Do not let WordPress fetch or update code from its
   dashboard.
5. Upload the verified theme ZIP using **Tools → Kiln MCP theme approvals**.
   The upload must scan cleanly, then issue one opaque artifact ID and digest.
6. Issue the exact local ZIP installation approval, invoke only the matching
   Kiln ability, and activate the installed theme with a separate one-time
   approval.
7. Check the Garaged Circuits public routes: homepage, archive, post, page,
   search, comments, media, admin/editor appearance, mobile layout, and
   HTTPS-equivalent local browser behavior.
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
