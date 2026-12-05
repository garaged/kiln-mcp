#!/bin/sh
set -eu

archive=${1:?Usage: check-release-checksum.sh path/to/kiln-mcp.zip}
checksum="$archive.sha256"

if [ ! -f "$archive" ] || [ ! -f "$checksum" ]; then
	echo "Release archive and SHA-256 sidecar are required." >&2
	exit 1
fi

# Compare the supplied archive, not the potentially container-local sidecar path.
expected=$(awk 'NR == 1 { print $1 } END { if (NR != 1) exit 1 }' "$checksum") || {
	echo "Invalid SHA-256 sidecar." >&2
	exit 1
}
case "$expected" in
	''|*[!0123456789abcdef]*) echo "Invalid SHA-256 sidecar." >&2; exit 1 ;;
esac
if [ "${#expected}" -ne 64 ]; then
	echo "Invalid SHA-256 sidecar." >&2
	exit 1
fi

if command -v sha256sum >/dev/null 2>&1; then
	actual=$(sha256sum "$archive" | awk '{print $1}')
else
	actual=$(shasum -a 256 "$archive" | awk '{print $1}')
fi
if [ "$expected" != "$actual" ]; then
	echo "Release archive SHA-256 mismatch." >&2
	exit 1
fi

echo "Release archive SHA-256 verified."
