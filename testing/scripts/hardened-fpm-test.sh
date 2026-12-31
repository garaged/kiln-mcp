#!/bin/sh
# Synthetic-only hardened Nginx / PHP-FPM / HTTPS integration.
set -eu
root_dir=$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)
cd "$root_dir"
sh ./scripts/container-preflight.sh
command -v openssl >/dev/null 2>&1 || { echo "OpenSSL is required." >&2; exit 1; }
work="$(mktemp -d "${TMPDIR:-/tmp}/kiln-fpm-tls.XXXXXXXX")"
release_work="$(mktemp -d "$root_dir/.kiln-fpm-release.XXXXXXXX")"
project="kiln-fpm-$(date +%s)-$$"
export KILN_FPM_TEST_CERT="$work/test-cert.pem"
export KILN_FPM_TEST_KEY="$work/test-key.pem"
export KILN_FPM_TEST_ZIP="$release_work/unbuilt.zip"
export KILN_FPM_TEST_SHA=unbuilt
compose() {
  docker compose --project-name "$project" --file testing/compose.hardened-fpm.yaml "$@"
}
cleanup() {
  status=$?
  trap - EXIT HUP INT TERM
  if [ "$status" -ne 0 ]; then
    compose logs --no-color >&2 || true
  fi
  compose down --volumes --remove-orphans >/dev/null 2>&1 || status=1
  rm -rf "$work" "$release_work" || status=1
  exit "$status"
}
trap cleanup EXIT HUP INT TERM

# Build and validate the exact disposable release ZIP before booting WordPress.
KILN_RELEASE_DIR="/workspace/${release_work##*/}" make release-container
set -- "$release_work"/kiln-mcp-*.zip
[ "$#" -eq 1 ] && [ -f "$1" ] || { echo "Expected one candidate ZIP." >&2; exit 1; }
export KILN_FPM_TEST_ZIP="$1"
KILN_RELEASE_ARCHIVE="/workspace/${release_work##*/}/${1##*/}" make release-container-verify
sh ./scripts/check-release-checksum.sh "$KILN_FPM_TEST_ZIP"
if command -v sha256sum >/dev/null 2>&1; then
  KILN_FPM_TEST_SHA="$(sha256sum "$KILN_FPM_TEST_ZIP" | awk '{print $1}')"
else
  KILN_FPM_TEST_SHA="$(shasum -a 256 "$KILN_FPM_TEST_ZIP" | awk '{print $1}')"
fi
export KILN_FPM_TEST_SHA

# Disposable certificate and key: directory is private on the host; the test
# container needs to read the key as an unprivileged user.
cat > "$work/openssl.cnf" <<'EOF'
[req]
distinguished_name = dn
x509_extensions = extensions
prompt = no
[dn]
CN = kiln.test
[extensions]
basicConstraints = critical,CA:TRUE
keyUsage = critical,digitalSignature,keyEncipherment,keyCertSign
extendedKeyUsage = serverAuth
subjectAltName = DNS:kiln.test
EOF
openssl req -x509 -newkey rsa:2048 -nodes -sha256 -days 1 \
  -config "$work/openssl.cnf" -keyout "$KILN_FPM_TEST_KEY" \
  -out "$KILN_FPM_TEST_CERT" >/dev/null 2>&1
chmod 0644 "$KILN_FPM_TEST_CERT" "$KILN_FPM_TEST_KEY"
compose up --build --wait wordpress-fpm nginx
verify_permissions() {
compose exec -T --user www-data wordpress-fpm sh -ec '
  test -r /var/www/html/wp-config.php
  test ! -w /var/www/html/wp-config.php
  test ! -w /var/www/html
  test ! -w /var/www/html/wp-content
  test -w /var/www/html/wp-content/uploads
  test -z "$(find /var/www/html/wp-admin /var/www/html/wp-includes /var/www/html/wp-content/plugins /var/www/html/wp-content/themes /var/www/html/wp-content/mu-plugins -writable -print -quit)"
'
}
verify_permissions

# A positive local HTTPS control is exercised by the runner. Refuse public TCP
# from the PHP container on the runtime-only internal network.
compose exec -T --user www-data wordpress-fpm php -r '
$socket = @stream_socket_client("tcp://1.1.1.1:443", $errno, $error, 3);
if (false !== $socket) { fclose($socket); exit(1); }
'
compose run --rm --no-deps test-runner

# Probe hooks are deliberately absent in read-only mode. Switch only Kiln's
# profile for a second test phase; core file modifications remain disabled.
compose exec -T wordpress-fpm wp config set KILN_MCP_READ_ONLY false --raw --type=constant --allow-root --path=/var/www/html
compose restart wordpress-fpm
verify_permissions
compose run --rm --no-deps --entrypoint /bin/sh test-runner /opt/kiln/scripts/hardened-fpm-probe.sh
echo "Disposable hardened Nginx/PHP-FPM HTTPS integration passed."
