#!/bin/sh
set -eu

# All credentials and archives below are disposable fixtures in the isolated stack.
host="${KILN_MCP_PUBLIC_HOST:-127.0.0.1:8080}"
port="${host##*:}"
base="http://127.0.0.1:$port"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

php -r '
if (!class_exists("ZipArchive")) { fwrite(STDERR, "ZIP support is required.\n"); exit(1); }
$zip = new ZipArchive();
if (true !== $zip->open($argv[1], ZipArchive::CREATE | ZipArchive::OVERWRITE)) { exit(1); }
$zip->addFromString("kiln-upload-fixture/style.css", "/* Theme Name: Kiln Upload Fixture */");
$zip->addFromString("kiln-upload-fixture/index.php", "<?php // fixture");
$zip->addFromString("kiln-upload-fixture/assets/theme.css", "/* nested fixture */");
$zip->addFromString("kiln-upload-fixture/assets/obsolete.css", "/* removed in version 2 */");
$zip->close();
' "$work/theme.zip"

curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -c "$work/cookies" "$base/wp-login.php" -o "$work/login-page"
curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -c "$work/cookies" -b "$work/cookies" \
  -d 'log=kiln-admin&pwd=kiln_test_admin_password&wp-submit=Log+In&testcookie=1' \
  "$base/wp-login.php" -o "$work/login"
curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
  "$base/wp-admin/tools.php?page=kiln-mcp-theme-approvals" -o "$work/page"
curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
  "$base/wp-admin/tools.php?page=kiln-mcp-status" -o "$work/operator-status"
if ! grep -q 'WordPress selected direct file access' "$work/operator-status"; then
  echo "Operator status did not report the direct filesystem check." >&2
  exit 1
fi
nonce="$(php -r '$s=file_get_contents($argv[1]); if (preg_match("/name=\"_wpnonce\" value=\"([^\"]+)\"/", $s, $m)) echo $m[1];' "$work/page")"
if [ -z "$nonce" ]; then
  echo "M13 upload test could not find an authenticated approval form." >&2
  exit 1
fi

# Exercise exact ZIP-update approval storage in disposable WordPress options.
wp eval --allow-root --path=/var/www/html '
$store = new \KilnMcp\Infrastructure\WordPress\ThemeApprovalStore();
$target = "kiln-approval-fixture";
$artifact = str_repeat("a", 32);
$zip = str_repeat("b", 64);
$tree = str_repeat("c", 64);
$active = wp_get_theme()->get_stylesheet();
$token = $store->issue_zip_update($target, $artifact, $zip, $tree, $active);
$input = array("target" => $target, "artifact_id" => $artifact, "identity" => $zip,
    "installed_identity" => $tree, "expected_active_stylesheet" => $active, "approval_token" => $token);
foreach (array("target" => "other-theme", "artifact_id" => str_repeat("d", 32),
    "identity" => str_repeat("e", 64), "installed_identity" => str_repeat("f", 64),
    "expected_active_stylesheet" => "other-active") as $field => $value) {
    $changed = $input;
    $changed[$field] = $value;
    $request = \KilnMcp\Capability\ThemeManagement\ThemeRequest::from_input(
        \KilnMcp\Capability\ThemeManagement\ThemeAction::UPDATE_UPLOADED_ZIP, $changed);
    if ($store->consume_zip_update($request)) {
        throw new RuntimeException("ZIP update approval admitted a changed binding.");
    }
}
$records = get_option("kiln_mcp_theme_approvals", array());
if (str_contains(serialize($records), $token)) {
    throw new RuntimeException("ZIP update approval stored its raw token.");
}
$request = \KilnMcp\Capability\ThemeManagement\ThemeRequest::from_input(
    \KilnMcp\Capability\ThemeManagement\ThemeAction::UPDATE_UPLOADED_ZIP, $input);
if (!$store->consume_zip_update($request) || $store->consume_zip_update($request)) {
    throw new RuntimeException("ZIP update approval consumption or replay failed.");
}
' >/dev/null

# The administrator can obtain a content identity without disclosing file paths.
current_theme="$(wp option get stylesheet --allow-root --path=/var/www/html)"
curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
  --data-urlencode "_wpnonce=$nonce" --data-urlencode 'kiln_mcp_inspect_theme_identity=1' \
  --data-urlencode "kiln_mcp_fingerprint_stylesheet=$current_theme" \
  "$base/wp-admin/tools.php?page=kiln-mcp-theme-approvals" -o "$work/fingerprint"
if ! grep -Eq 'Installed theme content identity: [a-f0-9]{64}' "$work/fingerprint" \
  || grep -q '/var/www/html/' "$work/fingerprint"; then
  echo "Installed theme identity did not produce a redacted digest." >&2
  exit 1
fi
curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
  --data-urlencode '_wpnonce=invalid' --data-urlencode 'kiln_mcp_inspect_theme_identity=1' \
  --data-urlencode "kiln_mcp_fingerprint_stylesheet=$current_theme" \
  "$base/wp-admin/tools.php?page=kiln-mcp-theme-approvals" -o "$work/fingerprint-bad-nonce"
if grep -q 'Installed theme content identity:' "$work/fingerprint-bad-nonce"; then
  echo "Installed theme identity accepted an invalid nonce." >&2
  exit 1
fi

curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
  -F "_wpnonce=$nonce" -F 'kiln_mcp_retain_theme_archive=1' \
  -F "kiln_mcp_theme_archive=@$work/theme.zip;type=application/zip" \
  "$base/wp-admin/tools.php?page=kiln-mcp-theme-approvals" -o "$work/result"

if ! grep -q 'Scanned ZIP retained' "$work/result"; then
  echo "M13 multipart ZIP intake did not retain the expected fixture." >&2
  exit 1
fi
digest="$(sha256sum "$work/theme.zip" | cut -d ' ' -f 1)"
if ! grep -q "$digest" "$work/result"; then
  echo "M13 multipart ZIP digest did not match the uploaded bytes." >&2
  exit 1
fi

# Issue approval locally, then invoke the real install ability inside WordPress.
artifact="$(php -r '$s=file_get_contents($argv[1]); if (preg_match("/Artifact ID: ([a-f0-9]{32})/", $s, $m)) echo $m[1];' "$work/result")"
if [ -z "$artifact" ]; then
  echo "M13 did not return an artifact identifier." >&2
  exit 1
fi
# The actual container HTTP mapping must not serve the private package.
for candidate in "/opt/kiln-private/$artifact.zip" "/wp-content/uploads/$artifact.zip" "/$artifact.zip"; do
  url="$base$candidate"
  redirects=0
  while :; do
    status="$(curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -D "$work/private-headers" -o "$work/private-http" -w '%{http_code}' "$url")"
    if [ "$(sha256sum "$work/private-http" | cut -d ' ' -f 1)" = "$digest" ]; then
      echo "M13 private archive was served over HTTP." >&2
      exit 1
    fi
    case "$status" in
      403|404) break ;;
      200)
        # WordPress can rewrite unknown paths to its HTML frontend with a 200.
        # Accept only HTML that contains neither the archive nor a ZIP header.
        if ! grep -qi '^content-type:[[:space:]]*text/html' "$work/private-headers" \
          || ! php -r '$s=file_get_contents($argv[1]); exit(is_string($s) && false === strpos($s, "PK\\x03\\x04") ? 0 : 1);' "$work/private-http"; then
          echo "M13 private artifact path returned unexpected non-HTML or ZIP content." >&2
          exit 1
        fi
        break
        ;;
      301|302|303|307|308)
        redirects=$((redirects + 1))
        [ "$redirects" -le 3 ] || { echo "M13 private artifact redirect limit exceeded." >&2; exit 1; }
        location="$(awk 'tolower($1) == "location:" {sub(/^[^:]*:[[:space:]]*/, ""); sub(/\r$/, ""); print}' "$work/private-headers")"
        case "$location" in
          "$base/"*) url="$location" ;;
          //*) echo "M13 unexpected artifact redirect origin." >&2; exit 1 ;;
          /*) url="$base$location" ;;
          *) echo "M13 unexpected artifact redirect origin." >&2; exit 1 ;;
        esac
        ;;
      *) echo "M13 private artifact HTTP path was not refused (status $status)." >&2; exit 1 ;;
    esac
  done
done
# The same local lock must refuse competing readers/writers and release on exceptions.
curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
  --data-urlencode 'action=kiln_test_artifact_lock' --data-urlencode "_wpnonce=$nonce" \
  "$base/wp-admin/admin-post.php" -o "$work/lock"
if ! grep -q 'ARTIFACT_LOCK_PASSED' "$work/lock"; then
  echo "M13 artifact contention or recovery failed." >&2
  exit 1
fi
# A same-digest symlink or broadly readable package must not be eligible.
curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
  --data-urlencode 'action=kiln_test_artifact_privacy' --data-urlencode "_wpnonce=$nonce" \
  --data-urlencode "artifact=$artifact" --data-urlencode "identity=$digest" \
  "$base/wp-admin/admin-post.php" -o "$work/privacy"
if ! grep -q 'ARTIFACT_PRIVACY_PASSED' "$work/privacy"; then
  echo "M13 private artifact mode or symlink refusal failed." >&2
  exit 1
fi
curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
  --data-urlencode "_wpnonce=$nonce" --data-urlencode 'kiln_mcp_issue_theme_install_approval=1' \
  --data-urlencode 'kiln_mcp_install_stylesheet=kiln-upload-fixture' \
  --data-urlencode "kiln_mcp_artifact_id=$artifact" --data-urlencode "kiln_mcp_artifact_digest=$digest" \
  "$base/wp-admin/tools.php?page=kiln-mcp-theme-approvals" -o "$work/approval"
token="$(php -r '$s=file_get_contents($argv[1]); if (preg_match("/One-time approval token \\(copy now\\): ([a-f0-9]{64})/", $s, $m)) echo $m[1];' "$work/approval")"
if [ -z "$token" ]; then
  echo "M13 could not issue an install approval for the uploaded fixture." >&2
  exit 1
fi
# Exercise the real MCP HTTP transport. The admin-post bridge preloads WordPress
# admin files and cannot detect missing dependencies in REST/MCP requests.
http_password="$(wp user application-password create kiln-admin "M13 HTTP ZIP install" --porcelain --allow-root --path=/var/www/html | tr -d ' ')"
active_theme="$(wp option get stylesheet --allow-root --path=/var/www/html)"
if [ -z "$http_password" ] || [ -z "$active_theme" ]; then
  echo "M13 MCP HTTP test could not prepare its administrator." >&2
  exit 1
fi
run_mcp_zip_test() {
if ! KILN_HTTP_PASSWORD="$http_password" KILN_HTTP_ACTIVE="$active_theme" \
  KILN_HTTP_ARTIFACT="$artifact" KILN_HTTP_DIGEST="$digest" KILN_HTTP_TOKEN="$token" \
  KILN_HTTP_MODE="${KILN_HTTP_MODE:-normal}" KILN_HTTP_INSTALLED="${KILN_HTTP_INSTALLED:-}" \
  KILN_HTTP_INJECT_FAILURE="${KILN_HTTP_INJECT_FAILURE:-0}" php <<'PHP'
<?php
declare(strict_types=1);

function m13_http_request(array $payload, string $auth, ?string $session = null, bool $allow_client_error = false): array {
    $host = getenv('KILN_MCP_PUBLIC_HOST') ?: '127.0.0.1:8080';
    $headers = array(
        'Host: ' . $host,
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
        'timeout' => 30,
    )));
    $body = file_get_contents('http://wordpress/?rest_route=/kiln-mcp/mcp', false, $context);
    $response_headers = $http_response_header ?? array();
    $status = $response_headers[0] ?? '';
    if (!is_string($body) || (!str_starts_with($status, 'HTTP/1.1 2')
        && !($allow_client_error && str_starts_with($status, 'HTTP/1.1 4')))) {
        throw new RuntimeException('M13 MCP HTTP request failed.');
    }
    return array($body, $response_headers);
}

try {
    $auth = 'Basic ' . base64_encode('kiln-admin:' . getenv('KILN_HTTP_PASSWORD'));
    list($body, $headers) = m13_http_request(array(
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
        'params' => array(
            'protocolVersion' => '2025-11-25',
            'capabilities' => new stdClass(),
            'clientInfo' => array('name' => 'm13-zip-http', 'version' => '1'),
        ),
    ), $auth);
    $init = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    $session = null;
    foreach ($headers as $header) {
        if (str_starts_with(strtolower($header), 'mcp-session-id:')) {
            $session = trim(substr($header, strlen('mcp-session-id:')));
        }
    }
    if (!is_string($session) || '' === $session || 1 !== ($init['id'] ?? null) || !isset($init['result'])) {
        throw new RuntimeException('M13 MCP initialization failed.');
    }
    m13_http_request(array(
        'jsonrpc' => '2.0', 'method' => 'notifications/initialized', 'params' => new stdClass(),
    ), $auth, $session);
    $arguments = array(
        'artifact_id' => getenv('KILN_HTTP_ARTIFACT'),
        'approval_token' => getenv('KILN_HTTP_TOKEN'),
        'expected_active_stylesheet' => getenv('KILN_HTTP_ACTIVE'),
        'identity' => getenv('KILN_HTTP_DIGEST'),
        'target' => 'kiln-upload-fixture',
    );
    if ('negative' === getenv('KILN_HTTP_MODE')) {
        $changed_digest = str_repeat('f', 64);
        if ($changed_digest === getenv('KILN_HTTP_DIGEST')) {
            $changed_digest = str_repeat('e', 64);
        }
        $cases = array(
            array_replace($arguments, array('identity' => $changed_digest)),
            array_replace($arguments, array('expected_active_stylesheet' => 'kiln-incorrect-state')),
            $arguments + array('source' => 'https://example.invalid/theme.zip'),
            array_diff_key($arguments, array('artifact_id' => true)),
        );
        foreach ($cases as $offset => $case) {
            $id = $offset + 10;
            list($body) = m13_http_request(array(
                'jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call',
                'params' => array('name' => 'kiln-install-uploaded-theme', 'arguments' => $case),
            ), $auth, $session, true);
            $response = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            if ($id !== ($response['id'] ?? null)
                || !(isset($response['error']) || true === ($response['result']['isError'] ?? false))
                || str_contains($body, getenv('KILN_HTTP_TOKEN'))) {
                throw new RuntimeException('M13 invalid MCP request was not safely refused.');
            }
        }
        exit(0);
    }
    $update = 'update' === getenv('KILN_HTTP_MODE');
    if ($update) {
        $arguments['installed_identity'] = getenv('KILN_HTTP_INSTALLED');
    }
    $tool = $update ? 'kiln-update-uploaded-theme' : 'kiln-install-uploaded-theme';
    $injected_failure = '1' === getenv('KILN_HTTP_INJECT_FAILURE');
    foreach ($injected_failure ? array(2) : array(2, 3) as $id) {
        list($body) = m13_http_request(array(
            'jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call',
            'params' => array('name' => $tool, 'arguments' => $arguments),
        ), $auth, $session);
        $response = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $result = $response['result'] ?? array();
        if ($id !== ($response['id'] ?? null) || !is_array($result)) {
            throw new RuntimeException('M13 MCP install returned an invalid response.');
        }
        if ($injected_failure) {
            if (true !== ($result['isError'] ?? false)
                || str_contains(json_encode($result, JSON_THROW_ON_ERROR), 'sensitive-upgrader-fixture')) {
                throw new RuntimeException('M13 upgrader exception was not safely refused.');
            }
            continue;
        }
        if (2 === $id && (
            true === ($result['isError'] ?? false)
            || 'kiln-upload-fixture' !== ($result['structuredContent']['stylesheet'] ?? null)
            || getenv('KILN_HTTP_DIGEST') !== ($result['structuredContent']['identity'] ?? null)
            || ($update && !preg_match('/\A[a-f0-9]{64}\z/D', $result['structuredContent']['installed_identity'] ?? ''))
        )) {
            throw new RuntimeException('M13 MCP HTTP ZIP install failed.');
        }
        if ($update && 2 === $id) {
            echo $result['structuredContent']['installed_identity'];
        }
        if (3 === $id && true !== ($result['isError'] ?? false)) {
            throw new RuntimeException('M13 MCP HTTP install replay was not refused.');
        }
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
PHP
then
  echo "Authenticated MCP HTTP theme ZIP operation failed." >&2
  exit 1
fi
}
# Invalid HTTP requests must be refused without consuming the approval.
KILN_HTTP_MODE=negative run_mcp_zip_test
if wp theme is-installed kiln-upload-fixture --allow-root --path=/var/www/html >/dev/null 2>&1; then
  echo "M13 invalid HTTP requests installed a theme." >&2
  exit 1
fi
# First prove native upgrader exceptions remain redacted and produce an audit.
# Reaching the upgrader also confirms the earlier refusals preserved the approval.
wp option update kiln_m13_fixture_throw_upgrader 1 --allow-root --path=/var/www/html >/dev/null
KILN_HTTP_MODE=normal KILN_HTTP_INJECT_FAILURE=1 run_mcp_zip_test
wp option delete kiln_m13_fixture_throw_upgrader --allow-root --path=/var/www/html >/dev/null
wp eval --allow-root --path=/var/www/html '
$receipts = get_option("kiln_mcp_audit_receipts", array());
$receipt = is_array($receipts) ? end($receipts) : false;
if (!is_array($receipt) || "kiln/install-uploaded-theme" !== ($receipt["ability"] ?? null)
    || "denied" !== ($receipt["outcome"] ?? null) || "upgrader_exception" !== ($receipt["caller_capability_class"] ?? null)) {
    throw new RuntimeException("M13 did not record a redacted upgrader exception.");
}
'
# The failed attempt consumed its approval. Issue a new one for the same scanned ZIP.
curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
  --data-urlencode "_wpnonce=$nonce" --data-urlencode 'kiln_mcp_issue_theme_install_approval=1' \
  --data-urlencode 'kiln_mcp_install_stylesheet=kiln-upload-fixture' \
  --data-urlencode "kiln_mcp_artifact_id=$artifact" --data-urlencode "kiln_mcp_artifact_digest=$digest" \
  "$base/wp-admin/tools.php?page=kiln-mcp-theme-approvals" -o "$work/approval-retry"
token="$(php -r '$s=file_get_contents($argv[1]); if (preg_match("/One-time approval token \\(copy now\\): ([a-f0-9]{64})/", $s, $m)) echo $m[1];' "$work/approval-retry")"
if [ -z "$token" ]; then
  echo "M13 could not reissue approval after the failed effect." >&2
  exit 1
fi
KILN_HTTP_MODE=normal KILN_HTTP_INJECT_FAILURE=0 run_mcp_zip_test
# Also verify the approval itself was consumed; state-based replay refusal alone
# would not distinguish an unconsumed approval from an already installed theme.
KILN_HTTP_TOKEN="$token" KILN_HTTP_DIGEST="$digest" KILN_HTTP_ACTIVE="$active_theme" \
  wp eval --allow-root --path=/var/www/html '
$store = new \KilnMcp\Infrastructure\WordPress\ThemeApprovalStore();
if ($store->consume(
    \KilnMcp\Capability\ThemeManagement\ThemeAction::INSTALL_UPLOADED_ZIP,
    "kiln-upload-fixture",
    getenv("KILN_HTTP_DIGEST"),
    getenv("KILN_HTTP_ACTIVE"),
    getenv("KILN_HTTP_TOKEN")
)) {
    throw new RuntimeException("M13 MCP HTTP install did not consume its approval.");
}
'

# Preview binds the retained ZIP and installed bytes without issuing approval.
approvals_before="$(wp eval --allow-root --path=/var/www/html 'echo hash("sha256", serialize(get_option("kiln_mcp_theme_approvals", array())));')"
curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
  --data-urlencode "_wpnonce=$nonce" --data-urlencode 'kiln_mcp_preview_zip_update=1' \
  --data-urlencode 'kiln_mcp_preview_target=kiln-upload-fixture' \
  --data-urlencode "kiln_mcp_preview_artifact=$artifact" --data-urlencode "kiln_mcp_preview_digest=$digest" \
  "$base/wp-admin/tools.php?page=kiln-mcp-theme-approvals" -o "$work/update-preview"
if ! grep -Eq 'ZIP update preview binding \(not an approval\): [a-f0-9]{64}' "$work/update-preview" \
  || grep -q '/var/www/html/' "$work/update-preview"; then
  echo "ZIP update preview did not return a redacted binding." >&2
  exit 1
fi
approvals_after="$(wp eval --allow-root --path=/var/www/html 'echo hash("sha256", serialize(get_option("kiln_mcp_theme_approvals", array())));')"
if [ "$approvals_before" != "$approvals_after" ]; then
  echo "ZIP update preview changed approvals." >&2
  exit 1
fi
curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
  --data-urlencode "_wpnonce=$nonce" --data-urlencode 'kiln_mcp_preview_zip_update=1' \
  --data-urlencode 'kiln_mcp_preview_target=kiln-upload-fixture' \
  --data-urlencode "kiln_mcp_preview_artifact=$artifact" --data-urlencode "kiln_mcp_preview_digest=$(printf '%064d' 0)" \
  "$base/wp-admin/tools.php?page=kiln-mcp-theme-approvals" -o "$work/update-preview-invalid"
if grep -q 'ZIP update preview binding (not an approval):' "$work/update-preview-invalid" \
  || ! grep -q 'That ZIP update cannot be previewed' "$work/update-preview-invalid"; then
  echo "ZIP update preview accepted an invalid digest." >&2
  exit 1
fi

curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
  --data-urlencode "_wpnonce=$nonce" --data-urlencode 'kiln_mcp_preview_zip_update=1' \
  --data-urlencode "kiln_mcp_preview_target=$current_theme" \
  --data-urlencode "kiln_mcp_preview_artifact=$artifact" --data-urlencode "kiln_mcp_preview_digest=$digest" \
  "$base/wp-admin/tools.php?page=kiln-mcp-theme-approvals" -o "$work/update-preview-wrong-target"
if ! grep -q 'That ZIP update cannot be previewed' "$work/update-preview-wrong-target" \
  || grep -q 'ZIP update preview binding (not an approval):' "$work/update-preview-wrong-target"; then
  echo "ZIP update preview accepted a mismatched theme root." >&2
  exit 1
fi
curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
  --data-urlencode '_wpnonce=invalid' --data-urlencode 'kiln_mcp_preview_zip_update=1' \
  --data-urlencode 'kiln_mcp_preview_target=kiln-upload-fixture' \
  --data-urlencode "kiln_mcp_preview_artifact=$artifact" --data-urlencode "kiln_mcp_preview_digest=$digest" \
  "$base/wp-admin/tools.php?page=kiln-mcp-theme-approvals" -o "$work/update-preview-bad-nonce"
if grep -q 'ZIP update preview binding (not an approval):' "$work/update-preview-bad-nonce"; then
  echo "ZIP update preview accepted an invalid nonce." >&2
  exit 1
fi

# Confirm the preview locally and verify the issued token matches persisted state.
binding="$(sed -nE 's/.*ZIP update preview binding \(not an approval\): ([a-f0-9]{64}).*/\1/p' "$work/update-preview")"
request_update_approval() {
  curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
    --data-urlencode "_wpnonce=$nonce" --data-urlencode 'kiln_mcp_issue_zip_update=1' \
    --data-urlencode 'kiln_mcp_preview_target=kiln-upload-fixture' \
    --data-urlencode "kiln_mcp_preview_artifact=$artifact" --data-urlencode "kiln_mcp_preview_digest=$digest" \
    --data-urlencode "kiln_mcp_confirm_binding=$1" \
    "$base/wp-admin/tools.php?page=kiln-mcp-theme-approvals" -o "$2"
}
request_update_approval "$(printf '%064d' 0)" "$work/update-stale"
grep -q 'ZIP update approval is unavailable' "$work/update-stale"
request_update_approval "$binding" "$work/update-approval"
update_token="$(sed -nE 's/.*ZIP update approval token: ([a-f0-9]{64}).*/\1/p' "$work/update-approval")"
test -n "$update_token"
KILN_ZIP_TOKEN="$update_token" KILN_ZIP_BINDING="$binding" wp eval --allow-root --path=/var/www/html '
$records = get_option("kiln_mcp_theme_approvals", array());
foreach ($records as $record) {
    if (\KilnMcp\Capability\ThemeManagement\ThemeApproval::matches(
        $record, "update_uploaded_zip", "kiln-upload-fixture",
        getenv("KILN_ZIP_BINDING"), wp_get_theme()->get_stylesheet(), getenv("KILN_ZIP_TOKEN"), time()
    )) {
        return;
    }
}
throw new RuntimeException("Missing exact administrator ZIP update approval.");
'
unset update_token

# Validate exact request matching and lock contention against real WordPress.
curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
  --data-urlencode 'action=kiln_test_zip_preflight_request' --data-urlencode "_wpnonce=$nonce" \
  --data-urlencode "artifact=$artifact" --data-urlencode "digest=$digest" \
  "$base/wp-admin/admin-post.php" -o "$work/update-preflight-request"
if ! grep -q 'ZIP_PREFLIGHT_REQUEST_PASSED' "$work/update-preflight-request"; then
  echo "ZIP update request did not reject changed state or lock contention." >&2
  exit 1
fi

# Simulate an external active-theme change between preflight observations.
curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
  --data-urlencode 'action=kiln_test_zip_preflight_active_change' --data-urlencode "_wpnonce=$nonce" \
  --data-urlencode "artifact=$artifact" --data-urlencode "digest=$digest" \
  "$base/wp-admin/admin-post.php" -o "$work/update-preview-active-change"
if ! grep -q 'PREFLIGHT_ACTIVE_CHANGE_REJECTED' "$work/update-preview-active-change"; then
  echo "ZIP update preview did not refuse an observed active-theme change." >&2
  exit 1
fi

unset token

# Expire the retained fixture, then prove the next valid upload prunes its bytes.
curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
  --data-urlencode 'action=kiln_test_expire_artifact' --data-urlencode "_wpnonce=$nonce" \
  --data-urlencode "artifact=$artifact" "$base/wp-admin/admin-post.php" -o "$work/expire"
if ! grep -q 'ARTIFACT_EXPIRED' "$work/expire"; then
  echo "M13 could not expire the stored fixture." >&2
  exit 1
fi
# An undeletable expired path must prevent new retention, not lose metadata.
for phase in block restore; do
  curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
    --data-urlencode 'action=kiln_test_artifact_recovery' --data-urlencode "_wpnonce=$nonce" \
    --data-urlencode "artifact=$artifact" --data-urlencode "phase=$phase" \
    "$base/wp-admin/admin-post.php" -o "$work/$phase"
  if [ "$phase" = block ]; then
    grep -q 'CLEANUP_BLOCKED' "$work/$phase"
    curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
      -F "_wpnonce=$nonce" -F 'kiln_mcp_retain_theme_archive=1' \
      -F "kiln_mcp_theme_archive=@$work/theme.zip;type=application/zip" \
      "$base/wp-admin/tools.php?page=kiln-mcp-theme-approvals" -o "$work/blocked-upload"
    if ! grep -q 'refused by Kiln safety checks' "$work/blocked-upload" || grep -q 'Scanned ZIP retained' "$work/blocked-upload"; then
      echo "M13 accepted retention after failed cleanup." >&2
      exit 1
    fi
  else
    grep -q 'CLEANUP_RESTORED' "$work/$phase"
  fi
done
curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
  -F "_wpnonce=$nonce" -F 'kiln_mcp_retain_theme_archive=1' \
  -F "kiln_mcp_theme_archive=@$work/theme.zip;type=application/zip" \
  "$base/wp-admin/tools.php?page=kiln-mcp-theme-approvals" -o "$work/reupload"
if ! grep -q 'Scanned ZIP retained' "$work/reupload"; then
  echo "M13 could not retain a new ZIP during cleanup." >&2
  exit 1
fi
curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
  --data-urlencode 'action=kiln_test_expire_artifact' --data-urlencode "_wpnonce=$nonce" \
  --data-urlencode "artifact=$artifact" --data-urlencode 'check_removed=1' \
  "$base/wp-admin/admin-post.php" -o "$work/removed"
if ! grep -q 'ARTIFACT_REMOVED' "$work/removed"; then
  echo "M13 did not remove the expired artifact bytes." >&2
  exit 1
fi

# An interrupted write is removed, without removing unrelated files.
curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
  --data-urlencode 'action=kiln_test_artifact_recovery' --data-urlencode "_wpnonce=$nonce" \
  --data-urlencode "artifact=$artifact" --data-urlencode 'phase=check' \
  "$base/wp-admin/admin-post.php" -o "$work/recovery"
grep -q 'ORPHAN_REMOVED' "$work/recovery"

# One retained artifact plus ten uploads must evict the original and keep ten files.
oldest="$(php -r '$s=file_get_contents($argv[1]); if (preg_match("/Artifact ID: ([a-f0-9]{32})/", $s, $m)) echo $m[1];' "$work/reupload")"
test -n "$oldest"
i=0
while [ "$i" -lt 10 ]; do
  curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
    -F "_wpnonce=$nonce" -F 'kiln_mcp_retain_theme_archive=1' \
    -F "kiln_mcp_theme_archive=@$work/theme.zip;type=application/zip" \
    "$base/wp-admin/tools.php?page=kiln-mcp-theme-approvals" -o "$work/capacity-upload"
  grep -q 'Scanned ZIP retained' "$work/capacity-upload"
  i=$((i + 1))
done
curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
  --data-urlencode 'action=kiln_test_artifact_recovery' --data-urlencode "_wpnonce=$nonce" \
  --data-urlencode "artifact=$oldest" --data-urlencode 'phase=capacity' \
  "$base/wp-admin/admin-post.php" -o "$work/capacity"
grep -q 'CAPACITY_PASSED' "$work/capacity"

# Refused uploads must not create, replace, or evict retained artifact records.
artifact_state_before="$(wp eval --allow-root --path=/var/www/html 'echo hash("sha256", serialize(get_option("kiln_mcp_theme_artifacts", array())));')"
test -n "$artifact_state_before"

# The same authenticated endpoint must reject executable patterns and invalid nonces.
php -r '
$zip = new ZipArchive();
if (true !== $zip->open($argv[1], ZipArchive::CREATE | ZipArchive::OVERWRITE)) { exit(1); }
$zip->addFromString("kiln-bad/style.css", "/* Theme Name: Rejected Fixture */");
$zip->addFromString("kiln-bad/functions.php", "<?php eval( " . chr(36) . "payload );");
$zip->close();
' "$work/rejected.zip"
curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
  -F "_wpnonce=$nonce" -F 'kiln_mcp_retain_theme_archive=1' \
  -F "kiln_mcp_theme_archive=@$work/rejected.zip;type=application/zip" \
  "$base/wp-admin/tools.php?page=kiln-mcp-theme-approvals" -o "$work/rejected"
if ! grep -q 'refused by Kiln safety checks' "$work/rejected" || grep -q 'Scanned ZIP retained' "$work/rejected"; then
  echo "M13 accepted the rejected PHP fixture." >&2
  exit 1
fi

# Exercise structural and obfuscated-PHP refusals through the actual form.
# Fixtures are generated locally and never extracted by this test.
for scenario in traversal symlink oversized expansion executable obfuscated; do
  php -r '
$zip = new ZipArchive();
if (true !== $zip->open($argv[1], ZipArchive::CREATE | ZipArchive::OVERWRITE)) { exit(1); }
if (!$zip->addFromString("kiln-rejected/style.css", "/* Theme Name: Rejected */")) { exit(1); }
switch ($argv[2]) {
    case "traversal":
        $ok = $zip->addFromString("../escape.php", "<?php echo 1;");
        break;
    case "symlink":
        $ok = $zip->addFromString("kiln-rejected/link.php", "target.php")
            && $zip->setExternalAttributesName("kiln-rejected/link.php", ZipArchive::OPSYS_UNIX, 0120777 << 16);
        break;
    case "oversized":
        $ok = $zip->addFromString("kiln-rejected/large.txt", str_repeat("x", 2097153));
        break;
    case "expansion":
        $ok = $zip->addFromString("kiln-rejected/repeated.txt", str_repeat("x", 65536));
        break;
    case "executable":
        $ok = $zip->addFromString("kiln-rejected/run.sh", "#!/bin/sh");
        break;
    case "obfuscated":
        $ok = $zip->addFromString("kiln-rejected/functions.php", "<?php base64_decode( " . chr(36) . "payload );");
        break;
    default:
        exit(1);
}
if (!$ok || !$zip->close()) { exit(1); }
' "$work/rejected-$scenario.zip" "$scenario"
  curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
    -F "_wpnonce=$nonce" -F 'kiln_mcp_retain_theme_archive=1' \
    -F "kiln_mcp_theme_archive=@$work/rejected-$scenario.zip;type=application/zip" \
    "$base/wp-admin/tools.php?page=kiln-mcp-theme-approvals" -o "$work/rejected-$scenario"
  if ! grep -q 'refused by Kiln safety checks' "$work/rejected-$scenario" \
    || grep -q 'Scanned ZIP retained' "$work/rejected-$scenario" \
    || grep -Fq 'kiln-rejected/' "$work/rejected-$scenario" \
    || grep -Fq 'base64_decode' "$work/rejected-$scenario"; then
    echo "M13 did not safely refuse the $scenario ZIP fixture." >&2
    exit 1
  fi
done
echo "M13 structural and obfuscated ZIP upload refusals passed."
artifact_state_after="$(wp eval --allow-root --path=/var/www/html 'echo hash("sha256", serialize(get_option("kiln_mcp_theme_artifacts", array())));')"
if [ "$artifact_state_before" != "$artifact_state_after" ]; then
  echo "M13 rejected ZIP uploads changed retained artifact records." >&2
  exit 1
fi
echo "M13 refused ZIP uploads preserved retained artifact records."


curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
  -F '_wpnonce=invalid' -F 'kiln_mcp_retain_theme_archive=1' \
  -F "kiln_mcp_theme_archive=@$work/theme.zip;type=application/zip" \
  "$base/wp-admin/tools.php?page=kiln-mcp-theme-approvals" -o "$work/bad-nonce"
if grep -q 'Scanned ZIP retained' "$work/bad-nonce"; then
  echo "M13 accepted a ZIP with an invalid nonce." >&2
  exit 1
fi

# Native WordPress.org install and update with local deterministic catalog fixtures.
curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
  --data-urlencode 'action=kiln_test_catalog' --data-urlencode "_wpnonce=$nonce" \
  "$base/wp-admin/admin-post.php" -o "$work/catalog"
if ! grep -q 'CATALOG_EFFECTS_PASSED' "$work/catalog"; then
  echo "M13 native catalog installation or update failed." >&2
  grep -o 'CATALOG_[A-Z_]*' "$work/catalog" | head -n 1 >&2 || true
  exit 1
fi

echo "M13 multipart upload and catalog checks passed."

# Characterize core's local ZIP update and byte-for-byte temporary restoration
# before Kiln relies on that lifecycle for the planned custom update ability.
curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
  --data-urlencode 'action=kiln_test_native_zip_recovery' --data-urlencode "_wpnonce=$nonce" \
  "$base/wp-admin/admin-post.php" -o "$work/native-zip-recovery"
if ! grep -q 'NATIVE_ZIP_RECOVERY_PASSED' "$work/native-zip-recovery"; then
  echo "WordPress native ZIP update or temporary backup recovery failed." >&2
  grep -o 'NATIVE_ZIP_[A-Z_]*' "$work/native-zip-recovery" | head -n 1 >&2 || true
  exit 1
fi
echo "Native local ZIP update and temporary backup restoration passed."


# Retain distinct scanned ZIPs for a real MCP update and active-theme recovery.
m14_retain() {
  version="$1"
  php -r '
  $zip = new ZipArchive();
  $root = "kiln-upload-fixture/";
  $version = $argv[2];
  if (true !== $zip->open($argv[1], ZipArchive::CREATE | ZipArchive::OVERWRITE)
      || !$zip->addFromString($root . "style.css", "/*\nTheme Name: Kiln Upload Fixture\nVersion: $version.0\n*/\n")
      || !$zip->addFromString($root . "index.php", "4" === $version ? "<?php echo \"Incomplete fixture\";" : "<?php wp_footer();")
      || !$zip->addFromString($root . "assets/theme.css", "/* fixture version $version */")
      || !$zip->close()) {
      exit(1);
  }
  ' "$work/m14-$version.zip" "$version"
  curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
    -F "_wpnonce=$nonce" -F 'kiln_mcp_retain_theme_archive=1' \
    -F "kiln_mcp_theme_archive=@$work/m14-$version.zip;type=application/zip" \
    "$base/wp-admin/tools.php?page=kiln-mcp-theme-approvals" -o "$work/m14-retain-$version"
  checksum="$(sha256sum "$work/m14-$version.zip" | cut -d ' ' -f 1)"
  if ! grep -Fq "Digest: $checksum" "$work/m14-retain-$version"; then
    echo "M14 retained ZIP digest did not match the local fixture." >&2
    return 1
  fi
  sed -nE 's/.*Artifact ID: ([a-f0-9]{32}).*/\1/p' "$work/m14-retain-$version"
}

m14_artifact_2="$(m14_retain 2)"
m14_artifact_3="$(m14_retain 3)"
m14_artifact_4="$(m14_retain 4)"
m14_digest_2="$(sha256sum "$work/m14-2.zip" | cut -d ' ' -f 1)"
m14_digest_3="$(sha256sum "$work/m14-3.zip" | cut -d ' ' -f 1)"
m14_digest_4="$(sha256sum "$work/m14-4.zip" | cut -d ' ' -f 1)"

artifact="$m14_artifact_2"
digest="$m14_digest_2"
curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
  --data-urlencode "_wpnonce=$nonce" --data-urlencode 'kiln_mcp_preview_zip_update=1' \
  --data-urlencode 'kiln_mcp_preview_target=kiln-upload-fixture' \
  --data-urlencode "kiln_mcp_preview_artifact=$artifact" --data-urlencode "kiln_mcp_preview_digest=$digest" \
  "$base/wp-admin/tools.php?page=kiln-mcp-theme-approvals" -o "$work/m14-preview"
binding="$(sed -nE 's/.*ZIP update preview binding \(not an approval\): ([a-f0-9]{64}).*/\1/p' "$work/m14-preview")"
test -n "$binding"
request_update_approval "$binding" "$work/m14-approval"
token="$(sed -nE 's/.*ZIP update approval token: ([a-f0-9]{64}).*/\1/p' "$work/m14-approval")"
test -n "$token"
m14_installed="$(wp eval --allow-root --path=/var/www/html 'echo \KilnMcp\Infrastructure\WordPress\InstalledThemeFingerprint::for_stylesheet("kiln-upload-fixture");')"
test -n "$m14_installed"
updated_theme_dir=/var/www/html/wp-content/themes/kiln-upload-fixture
test "$(cat "$updated_theme_dir/assets/obsolete.css")" = '/* removed in version 2 */'
reported_identity="$(KILN_HTTP_MODE=update KILN_HTTP_INSTALLED="$m14_installed" run_mcp_zip_test)"
actual_identity="$(wp eval --allow-root --path=/var/www/html 'echo \KilnMcp\Infrastructure\WordPress\InstalledThemeFingerprint::for_stylesheet("kiln-upload-fixture");')"
test -n "$reported_identity"
if [ "$reported_identity" != "$actual_identity" ] || [ "$m14_installed" = "$actual_identity" ]; then
  echo "M14 reported ZIP update identity did not match the new installed tree." >&2
  exit 1
fi
test "$(cat "$updated_theme_dir/assets/theme.css")" = '/* fixture version 2 */'
if [ -e "$updated_theme_dir/assets/obsolete.css" ]; then
  echo "M14 update left an obsolete file in the installed theme." >&2
  exit 1
fi
test "$(wp option get stylesheet --allow-root --path=/var/www/html)" = "$active_theme"
unset http_password token

m14_case() {
  curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
    --data-urlencode 'action=kiln_test_zip_update' --data-urlencode "_wpnonce=$nonce" \
    --data-urlencode "mode=$1" --data-urlencode "artifact=$2" --data-urlencode "digest=$3" \
    "$base/wp-admin/admin-post.php" -o "$work/m14-case"
  if ! grep -q 'M14_UPDATE_FIXTURE_PASSED' "$work/m14-case"; then
    echo "M14 $1 failed." >&2
    grep -o 'M14_UPDATE_FIXTURE_FAILED[^<]*' "$work/m14-case" | head -n 1 >&2 || true
    exit 1
  fi
  echo "M14 $1 passed."
}

m14_clear_recovery() {
  curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
    --data-urlencode 'action=kiln_test_zip_recovery_cleanup' --data-urlencode "_wpnonce=$nonce" \
    "$base/wp-admin/admin-post.php" -o "$work/m14-cleanup"
  grep -q 'M14_RECOVERY_EVIDENCE_CLEARED' "$work/m14-cleanup"
}

for scenario in refusals native-failure byte-mismatch active; do
  m14_case "$scenario" "$m14_artifact_3" "$m14_digest_3"
done
m14_case active-parent "$m14_artifact_2" "$m14_digest_2"
m14_case broken-frontend "$m14_artifact_4" "$m14_digest_4"
m14_case recovery-unverified "$m14_artifact_3" "$m14_digest_3"
m14_case interrupted "$m14_artifact_3" "$m14_digest_3"
curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
  "$base/wp-admin/tools.php?page=kiln-mcp-status" -o "$work/m14-pending-status"
grep -q 'A private theme update recovery record needs operator attention.' "$work/m14-pending-status"
for path in /opt/kiln-private/theme-update-recovery /theme-update-recovery; do
  curl -sS --connect-to "127.0.0.1:$port:wordpress:80" "$base$path/update.json" -o "$work/m14-private-http"
  if grep -q 'original_identity' "$work/m14-private-http"; then
    echo "M14 recovery manifest was served over HTTP." >&2
    exit 1
  fi
done
m14_clear_recovery
m14_case external-active-change "$m14_artifact_3" "$m14_digest_3"
m14_clear_recovery
m14_case restore-refused "$m14_artifact_2" "$m14_digest_2"
m14_clear_recovery

echo "M14 custom-theme ZIP update and recovery checks passed."
