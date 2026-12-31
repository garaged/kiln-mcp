#!/bin/sh
# Actual hardened-profile transport and admin UI checks against disposable WordPress.
set -eu
wp_path=/var/www/html
host="${KILN_MCP_PUBLIC_HOST:-127.0.0.1:8080}"
port="${host##*:}"
base="http://127.0.0.1:$port"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

wp eval --allow-root --path="$wp_path" --user=kiln-admin '
if (!defined("KILN_MCP_READ_ONLY") || true !== KILN_MCP_READ_ONLY || !DISALLOW_FILE_MODS || !DISALLOW_FILE_EDIT) {
    throw new RuntimeException("Hardened configuration was not active at bootstrap.");
}
$actual = array();
foreach (array_keys(wp_get_abilities()) as $name) {
    if (str_starts_with($name, "kiln/") || str_starts_with($name, "kiln-ext/")) {
        $actual[] = $name;
    }
}
sort($actual);
if ($actual !== \KilnMcp\Infrastructure\WordPress\KilnMcpServerRegistrar::read_ability_names()) {
    throw new RuntimeException("Hardened WordPress registry differs from the read-only allow-list.");
}
'

password="$(wp user application-password create kiln-admin 'Kiln hardened disposable HTTP test' --porcelain --allow-root --path="$wp_path" | tr -d ' ')"
test -n "$password"
request() {
  curl --fail --silent --show-error --max-time 20 --connect-to "127.0.0.1:$port:wordpress:80" \
    -u "kiln-admin:$password" -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' \
    "$@" "$base/?rest_route=/kiln-mcp/mcp"
}
request -D "$work/initialize.headers" -o "$work/initialize.json" \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"kiln-hardened-test","version":"1.0"}}}'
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
if ($actual !== $expected) {
    fwrite(STDERR, "Hardened HTTP server did not expose exactly the fixed read-only allow-list.\n");
    fwrite(STDERR, "Missing: " . json_encode(array_values(array_diff($expected, $actual))) . "\n");
    fwrite(STDERR, "Unexpected: " . json_encode(array_values(array_diff($actual, $expected))) . "\n");
    exit(1);
}
' "$work/tools.json"
request -H "Mcp-Session-Id: $session" -H 'Mcp-Protocol-Version: 2025-11-25' -o "$work/health.json" \
  -d '{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"kiln-site-health-summary","arguments":{}}}'
php -r '
$reply = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
if (!isset($reply["result"]) || !empty($reply["result"]["isError"])) { exit(1); }
' "$work/health.json"

# A logged-in administrator can read status but cannot open either approval page.
curl -fsS --connect-to "127.0.0.1:$port:wordpress:80" -c "$work/cookies" "$base/wp-login.php" -o /dev/null
curl -fsS --connect-to "127.0.0.1:$port:wordpress:80" -c "$work/cookies" -b "$work/cookies" \
  -d 'log=kiln-admin&pwd=kiln_test_admin_password&wp-submit=Log+In&testcookie=1' "$base/wp-login.php" -o /dev/null
status="$(curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" -o "$work/status" -w '%{http_code}' "$base/wp-admin/tools.php?page=kiln-mcp-status")"
test "$status" = 200
grep -q "Kiln is in read-only mode; theme file changes are disabled." "$work/status"
for page in kiln-mcp-approvals kiln-mcp-theme-approvals; do
  status="$(curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" -o "$work/denied" -w '%{http_code}' "$base/wp-admin/tools.php?page=$page")"
  if [ "$status" != 403 ]; then
    echo "Hardened approval page was not refused." >&2
    exit 1
  fi
done
echo "Hardened read-only WordPress HTTP and approval UI checks passed."
