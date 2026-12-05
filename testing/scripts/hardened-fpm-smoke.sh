#!/bin/sh
# Runs inside the isolated HTTPS test network, never on a production site.
set -eu
wp_path=/var/www/html
base=https://kiln.test:18443
ca=/certs/test-cert.pem
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

wp eval --allow-root --path="$wp_path" --user=kiln-admin '
if (!defined("KILN_MCP_READ_ONLY") || true !== KILN_MCP_READ_ONLY || !DISALLOW_FILE_MODS || !DISALLOW_FILE_EDIT) {
    throw new RuntimeException("Hardened configuration was not active.");
}
$actual = array();
foreach (array_keys(wp_get_abilities()) as $name) {
    if (str_starts_with($name, "kiln/") || str_starts_with($name, "kiln-ext/")) {
        $actual[] = $name;
    }
}
sort($actual);
if ($actual !== \KilnMcp\Infrastructure\WordPress\KilnMcpServerRegistrar::read_ability_names()) {
    throw new RuntimeException("Hardened ability registry differs from the read-only allow-list.");
}
if (file_exists(WP_CONTENT_DIR . "/mu-plugins/kiln-mcp-test-http-auth.php")) {
    throw new RuntimeException("Insecure HTTP authentication fixture survived.");
}
'

curl --noproxy '*' --fail --silent --show-error --retry 30 --retry-connrefused \
  --retry-delay 1 --cacert "$ca" "$base/wp-login.php" -o /dev/null
if curl --noproxy '*' --fail --silent --cacert "$ca" --max-time 10 \
  https://nginx:18443/wp-login.php -o /dev/null; then
  echo "TLS accepted a hostname absent from the certificate." >&2
  exit 1
fi

# Native WordPress application passwords must work because FPM sees HTTPS.
password="$(wp user application-password create kiln-admin 'Kiln hardened TLS test' --porcelain --allow-root --path="$wp_path" | tr -d ' ')"
test -n "$password"
request() {
  curl --noproxy '*' --fail --silent --show-error --max-time 30 --cacert "$ca" \
    -u "kiln-admin:$password" -H 'Content-Type: application/json' \
    -H 'Accept: application/json, text/event-stream' "$@" "$base/?rest_route=/kiln-mcp/mcp"
}
unauth="$(curl --noproxy '*' --silent --show-error --cacert "$ca" -o /dev/null -w '%{http_code}' \
  -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"tls-anonymous","version":"1"}}}' \
  "$base/?rest_route=/kiln-mcp/mcp")"
[ "$unauth" = 401 ] || { echo "Unauthenticated HTTPS MCP was not refused." >&2; exit 1; }

request -D "$work/initialize.headers" -o "$work/initialize.json" \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"kiln-fpm-tls","version":"1"}}}'
session="$(awk 'tolower($1) == "mcp-session-id:" { gsub(/\r/, "", $2); print $2 }' "$work/initialize.headers")"
test -n "$session"
request -H "Mcp-Session-Id: $session" -H 'Mcp-Protocol-Version: 2025-11-25' -o /dev/null \
  -d '{"jsonrpc":"2.0","method":"notifications/initialized","params":{}}'
request -H "Mcp-Session-Id: $session" -H 'Mcp-Protocol-Version: 2025-11-25' -o "$work/tools.json" \
  -d '{"jsonrpc":"2.0","id":2,"method":"tools/list","params":{}}'
php -r '
$reply = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
$expected = array(
  "kiln-get-active-theme-context", "kiln-list-active-theme-patterns", "kiln-list-block-template-parts",
  "kiln-list-block-templates", "kiln-list-categories", "kiln-list-installed-themes", "kiln-list-navigation-menus",
  "kiln-list-pages", "kiln-list-posts", "kiln-list-supported-post-types", "kiln-list-supported-taxonomies",
  "kiln-list-tags", "kiln-read-page", "kiln-read-post", "kiln-site-health-summary"
);
if (!is_array($reply["result"]["tools"] ?? null)) { exit(1); }
$actual = array_column($reply["result"]["tools"], "name");
sort($actual);
if ($actual !== $expected) { fwrite(STDERR, "Unexpected hardened HTTPS MCP tool set.\n"); exit(1); }
' "$work/tools.json"
request -H "Mcp-Session-Id: $session" -H 'Mcp-Protocol-Version: 2025-11-25' -o "$work/health.json" \
  -d '{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"kiln-site-health-summary","arguments":{}}}'
php -r '
$reply = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
if (!isset($reply["result"]) || !empty($reply["result"]["isError"])) { exit(1); }
' "$work/health.json"

# A local admin can read status but cannot open either effect approval page.
curl --noproxy '*' -fsS --cacert "$ca" -c "$work/cookies" "$base/wp-login.php" -o /dev/null
curl --noproxy '*' -fsS --cacert "$ca" -c "$work/cookies" -b "$work/cookies" \
  -d 'log=kiln-admin&pwd=kiln_test_admin_password&wp-submit=Log+In&testcookie=1' "$base/wp-login.php" -o /dev/null
status="$(curl --noproxy '*' -sS --cacert "$ca" -b "$work/cookies" -o /dev/null -w '%{http_code}' "$base/wp-admin/tools.php?page=kiln-mcp-status")"
test "$status" = 200
for page in kiln-mcp-approvals kiln-mcp-theme-approvals; do
  status="$(curl --noproxy '*' -sS --cacert "$ca" -b "$work/cookies" -o /dev/null -w '%{http_code}' "$base/wp-admin/tools.php?page=$page")"
  [ "$status" = 403 ] || { echo "Hardened HTTPS approval page was not refused." >&2; exit 1; }
done
for path in /wp-config.php /.env /wp-content/uploads/fixture.php; do
  status="$(curl --noproxy '*' -sS --cacert "$ca" -o /dev/null -w '%{http_code}' "$base$path")"
  [ "$status" = 403 ] || [ "$status" = 404 ] || {
    echo "Hardened Nginx served a forbidden path." >&2
    exit 1
  }
done

# The nonce-protected fixture invokes Kiln's signed probe in the real FPM
# worker, verifies the configured HTTPS site and rejects a TLS hostname mismatch.
curl --noproxy '*' -fsS --cacert "$ca" -b "$work/cookies" \
  "$base/wp-admin/tools.php?page=kiln-hardened-tls-fixture" -o "$work/probe-page"
nonce="$(php -r '$s=file_get_contents($argv[1]); if (preg_match("/name=\"kiln_tls_nonce\" value=\"([^\"]+)\"/", $s, $m)) echo $m[1];' "$work/probe-page")"
test -n "$nonce"
curl --noproxy '*' -fsS --cacert "$ca" -b "$work/cookies" \
  --data-urlencode 'action=kiln_hardened_tls_probe' --data-urlencode "kiln_tls_nonce=$nonce" \
  "$base/wp-admin/admin-post.php" -o "$work/probe"
grep -q 'TLS_FRONTEND_PROBE_PASSED' "$work/probe"
unset password
echo "Hardened read-only MCP, Nginx restrictions and FPM TLS probe passed."
