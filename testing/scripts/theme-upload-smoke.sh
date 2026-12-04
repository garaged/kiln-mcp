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
$zip->close();
' "$work/theme.zip"

curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -c "$work/cookies" "$base/wp-login.php" -o "$work/login-page"
curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -c "$work/cookies" -b "$work/cookies" \
  -d 'log=kiln-admin&pwd=kiln_test_admin_password&wp-submit=Log+In&testcookie=1' \
  "$base/wp-login.php" -o "$work/login"
curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
  "$base/wp-admin/tools.php?page=kiln-mcp-theme-approvals" -o "$work/page"
nonce="$(php -r '$s=file_get_contents($argv[1]); if (preg_match("/name=\"_wpnonce\" value=\"([^\"]+)\"/", $s, $m)) echo $m[1];' "$work/page")"
if [ -z "$nonce" ]; then
  echo "M13 upload test could not find an authenticated approval form." >&2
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
for attempt in first replay; do
  curl -sS --connect-to "127.0.0.1:$port:wordpress:80" -b "$work/cookies" \
    --data-urlencode 'action=kiln_test_install' --data-urlencode "_wpnonce=$nonce" \
    --data-urlencode "identity=$digest" --data-urlencode "artifact=$artifact" --data-urlencode "token=$token" \
    "$base/wp-admin/admin-post.php" -o "$work/$attempt"
done
if ! grep -q 'INSTALL_SUCCEEDED' "$work/first" || ! grep -q 'INSTALL_REFUSED' "$work/replay"; then
  echo "M13 ZIP installation or replay refusal failed." >&2
  exit 1
fi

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
