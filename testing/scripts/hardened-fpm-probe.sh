#!/bin/sh
# Probe-only second phase; never run on production.
set -eu
wp_path=/var/www/html
base=https://kiln.test:18443
ca=/certs/test-cert.pem
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

wp eval --allow-root --path="$wp_path" --user=kiln-admin '
if (!defined("KILN_MCP_READ_ONLY") || false !== KILN_MCP_READ_ONLY || !DISALLOW_FILE_MODS || !DISALLOW_FILE_EDIT) {
    throw new RuntimeException("Probe fixture did not preserve the file-modification restrictions.");
}
'
curl --noproxy '*' -fsS --retry 30 --retry-connrefused --retry-delay 1 --cacert "$ca" -c "$work/cookies" "$base/wp-login.php" -o /dev/null
curl --noproxy '*' -fsS --cacert "$ca" -c "$work/cookies" -b "$work/cookies" \
  -d 'log=kiln-admin&pwd=kiln_test_admin_password&wp-submit=Log+In&testcookie=1' "$base/wp-login.php" -o /dev/null
curl --noproxy '*' -fsS --cacert "$ca" -b "$work/cookies" \
  "$base/wp-admin/tools.php?page=kiln-hardened-tls-fixture" -o "$work/probe-page"
nonce="$(php -r '$s=file_get_contents($argv[1]); if (preg_match("/name=\"kiln_tls_nonce\" value=\"([^\"]+)\"/", $s, $m)) echo $m[1];' "$work/probe-page")"
test -n "$nonce"
status="$(curl --noproxy '*' -sS --cacert "$ca" -b "$work/cookies" -o "$work/probe" -w '%{http_code}' \
  --data-urlencode 'action=kiln_hardened_tls_probe' --data-urlencode "kiln_tls_nonce=$nonce" \
  "$base/wp-admin/admin-post.php")"
if [ "$status" != 200 ] || ! grep -q 'TLS_FRONTEND_PROBE_PASSED' "$work/probe"; then
  for marker in TLS_FIXTURE_FAILED TLS_HOSTNAME_REFUSAL_FAILED TLS_FRONTEND_PROBE_FAILED; do
    if grep -q "$marker" "$work/probe"; then echo "$marker" >&2; fi
  done
  echo "Hardened HTTPS worker probe failed (HTTP $status)." >&2
  exit 1
fi
echo "Hardened HTTPS FPM signed probe and hostname rejection passed."
