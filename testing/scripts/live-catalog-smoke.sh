#!/bin/sh
set -eu

# Explicitly opt in to network access only in the disposable Compose fixture.
[ "${KILN_LIVE_CATALOG_TEST:-}" = 1 ] || {
  echo "Live catalog test requires the disposable fixture opt-in." >&2
  exit 1
}
wp_path=/var/www/html
slug=twentytwentyfour
host="${KILN_MCP_PUBLIC_HOST:-127.0.0.1:8080}"
port="${host##*:}"
base="http://127.0.0.1:$port"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

wp_local() {
  wp --path="$wp_path" "$@"
}
if [ "$(wp_local option get blogname)" != "Kiln MCP Test Site" ] ||
   [ "$(wp_local option get stylesheet)" != "kiln-mcp-theme-context-fixture" ]; then
  echo "Live catalog test refused an unexpected WordPress site." >&2
  exit 1
fi
active="$(wp_local option get stylesheet)"
# The target is never activated. Only this exact theme is removed in the disposable site.
if wp_local theme is-installed "$slug" >/dev/null 2>&1; then
  wp_local theme delete "$slug" >/dev/null
fi

curl -fsS --connect-to "127.0.0.1:$port:wordpress:80" -c "$work/cookies" \
  "$base/wp-login.php" -o "$work/login-page"
curl -fsS --connect-to "127.0.0.1:$port:wordpress:80" -c "$work/cookies" -b "$work/cookies" \
  -d 'log=kiln-admin&pwd=kiln_test_admin_password&wp-submit=Log+In&testcookie=1' \
  "$base/wp-login.php" -o "$work/login"
curl -fsS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
  "$base/wp-admin/tools.php?page=kiln-mcp-theme-approvals" -o "$work/page"
nonce="$(php -r '$s=file_get_contents($argv[1]); if (preg_match("/name=\"_wpnonce\" value=\"([^\"]+)\"/", $s, $m)) echo $m[1];' "$work/page")"
[ -n "$nonce" ] || { echo "Live catalog test could not open the approval page." >&2; exit 1; }

# Resolve the current actual catalog release through Kiln; no catalog filters are used.
identity="$(wp_local eval --user=kiln-admin '
$theme = \KilnMcp\Infrastructure\WordPress\ThemeWordPressOrgRegistrar::wordpress_org_theme("twentytwentyfour");
if (!is_array($theme) || !isset($theme["identity"])) {
    WP_CLI::error("Official catalog metadata unavailable or not admitted");
}
echo $theme["identity"];
')"
printf '%s' "$identity" | grep -Eq '^[a-f0-9]{64}$' || {
  echo "Live catalog returned an invalid installation identity." >&2
  exit 1
}
curl -fsS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
  --data-urlencode "_wpnonce=$nonce" \
  --data-urlencode 'kiln_mcp_issue_wordpress_org_install_approval=1' \
  --data-urlencode "kiln_mcp_wordpress_org_slug=$slug" \
  "$base/wp-admin/tools.php?page=kiln-mcp-theme-approvals" -o "$work/install-approval"
token="$(php -r '$s=file_get_contents($argv[1]); if (preg_match("/One-time approval token \\(copy now\\): ([a-f0-9]{64})/", $s, $m)) echo $m[1];' "$work/install-approval")"
[ -n "$token" ] || { echo "Live catalog installation approval was not issued." >&2; exit 1; }
password="$(wp_local user application-password create kiln-admin "M13 live catalog" --porcelain | tr -d ' ')"
[ -n "$password" ] || { echo "Live catalog application password unavailable." >&2; exit 1; }

run_mcp_effect() {
  KILN_HTTP_HOST="$host" KILN_HTTP_PASSWORD="$password" KILN_HTTP_TOOL="$1" \
  KILN_HTTP_IDENTITY="$identity" KILN_HTTP_ACTIVE="$active" KILN_HTTP_TOKEN="$token" php <<'PHP'
<?php
declare(strict_types=1);

function request_mcp(array $payload, string $auth, ?string $session = null): array {
    $headers = array(
        'Host: ' . getenv('KILN_HTTP_HOST'),
        'Content-Type: application/json',
        'Accept: application/json, text/event-stream',
        'Authorization: ' . $auth,
    );
    if (null !== $session) {
        $headers[] = 'Mcp-Session-Id: ' . $session;
        $headers[] = 'Mcp-Protocol-Version: 2025-11-25';
    }
    $context = stream_context_create(array('http' => array(
        'method' => 'POST',
        'header' => implode("\r\n", $headers),
        'content' => json_encode($payload, JSON_THROW_ON_ERROR),
        'ignore_errors' => true,
        'timeout' => 90,
    )));
    $body = file_get_contents('http://wordpress/?rest_route=/kiln-mcp/mcp', false, $context);
    $headers = $http_response_header ?? array();
    if (!is_string($body) || !str_starts_with($headers[0] ?? '', 'HTTP/1.1 2')) {
        throw new RuntimeException('Live catalog MCP HTTP request failed.');
    }
    return array($body, $headers);
}

try {
    $auth = 'Basic ' . base64_encode('kiln-admin:' . getenv('KILN_HTTP_PASSWORD'));
    list($body, $headers) = request_mcp(array(
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
        'params' => array(
            'protocolVersion' => '2025-11-25', 'capabilities' => new stdClass(),
            'clientInfo' => array('name' => 'm13-live-catalog', 'version' => '1'),
        ),
    ), $auth);
    $response = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    $session = null;
    foreach ($headers as $header) {
        if (str_starts_with(strtolower($header), 'mcp-session-id:')) {
            $session = trim(substr($header, strlen('mcp-session-id:')));
        }
    }
    if (!is_string($session) || '' === $session || 1 !== ($response['id'] ?? null) || !isset($response['result'])) {
        throw new RuntimeException('Live catalog MCP initialization failed.');
    }
    request_mcp(array(
        'jsonrpc' => '2.0', 'method' => 'notifications/initialized', 'params' => new stdClass(),
    ), $auth, $session);
    $arguments = array(
        'target' => 'twentytwentyfour',
        'identity' => getenv('KILN_HTTP_IDENTITY'),
        'expected_active_stylesheet' => getenv('KILN_HTTP_ACTIVE'),
        'approval_token' => getenv('KILN_HTTP_TOKEN'),
    );
    foreach (array(2, 3) as $id) {
        list($body) = request_mcp(array(
            'jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call',
            'params' => array('name' => getenv('KILN_HTTP_TOOL'), 'arguments' => $arguments),
        ), $auth, $session);
        $response = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $result = $response['result'] ?? null;
        if ($id !== ($response['id'] ?? null) || !is_array($result)) {
            throw new RuntimeException('Live catalog MCP returned an invalid result.');
        }
        if (2 === $id && (
            true === ($result['isError'] ?? false)
            || 'twentytwentyfour' !== ($result['structuredContent']['stylesheet'] ?? null)
            || getenv('KILN_HTTP_IDENTITY') !== ($result['structuredContent']['identity'] ?? null)
        )) {
            throw new RuntimeException('Live catalog MCP effect was refused.');
        }
        if (3 === $id && true !== ($result['isError'] ?? false)) {
            throw new RuntimeException('Live catalog MCP repeated request was accepted.');
        }
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
PHP
}

verify_consumed() {
  KILN_HTTP_IDENTITY="$identity" KILN_HTTP_ACTIVE="$active" KILN_HTTP_TOKEN="$token" \
  KILN_HTTP_ACTION="$1" wp_local eval --user=kiln-admin '
$store = new \KilnMcp\Infrastructure\WordPress\ThemeApprovalStore();
if ($store->consume(getenv("KILN_HTTP_ACTION"), "twentytwentyfour", getenv("KILN_HTTP_IDENTITY"), getenv("KILN_HTTP_ACTIVE"), getenv("KILN_HTTP_TOKEN"))) {
    WP_CLI::error("Live catalog effect did not consume its approval");
}
'
}

run_mcp_effect kiln-install-wordpress-org-theme
verify_consumed install_wordpress_org
installed="$(wp_local theme get "$slug" --field=version)"
[ "$(printf '%s' "$installed" | sha256sum | cut -d ' ' -f 1)" = "$identity" ] || {
  echo "Live catalog installed version did not match the approved identity." >&2
  exit 1
}

# Seed an older official release solely as a disposable update precondition.
wp_local theme install "$slug" --version=1.0 --force >/dev/null
old="$(wp_local theme get "$slug" --field=version)"
[ "$old" = 1.0 ] || { echo "The official historical theme fixture was not installed." >&2; exit 1; }
wp_local transient delete --network update_themes >/dev/null 2>&1 || true
identity="$(wp_local eval --user=kiln-admin '
$update = \KilnMcp\Infrastructure\WordPress\ThemeUpdateRegistrar::available_update("twentytwentyfour");
if (!is_array($update) || !isset($update["identity"])) {
    WP_CLI::error("Official update metadata unavailable or not admitted");
}
echo $update["identity"];
')"
printf '%s' "$identity" | grep -Eq '^[a-f0-9]{64}$' || {
  echo "Live catalog returned an invalid update identity." >&2
  exit 1
}
curl -fsS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
  --data-urlencode "_wpnonce=$nonce" \
  --data-urlencode 'kiln_mcp_issue_theme_update_approval=1' \
  --data-urlencode "kiln_mcp_theme_update_stylesheet=$slug" \
  "$base/wp-admin/tools.php?page=kiln-mcp-theme-approvals" -o "$work/update-approval"
token="$(php -r '$s=file_get_contents($argv[1]); if (preg_match("/One-time approval token \\(copy now\\): ([a-f0-9]{64})/", $s, $m)) echo $m[1];' "$work/update-approval")"
[ -n "$token" ] || { echo "Live catalog update approval was not issued." >&2; exit 1; }
run_mcp_effect kiln-update-theme
verify_consumed update
updated="$(wp_local theme get "$slug" --field=version)"
[ "$(printf '%s' "$updated" | sha256sum | cut -d ' ' -f 1)" = "$identity" ] || {
  echo "Live catalog updated version did not match the approved identity." >&2
  exit 1
}
[ "$(wp_local option get stylesheet)" = "$active" ] || {
  echo "Live catalog test changed the active theme." >&2
  exit 1
}
unset password token
printf 'Official WordPress.org inactive theme install and update passed (installed %s; updated %s to %s).\n' "$installed" "$old" "$updated"
