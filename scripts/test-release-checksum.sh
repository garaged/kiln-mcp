#!/bin/sh
set -eu

script_dir=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
work_dir=$(mktemp -d "${TMPDIR:-/tmp}/kiln-checksum-test.XXXXXX")
trap 'rm -rf "$work_dir"' EXIT HUP INT TERM

archive="$work_dir/archive with spaces.zip"
printf '%s\n' 'fixture archive' > "$archive"
if command -v sha256sum >/dev/null 2>&1; then
	digest=$(sha256sum "$archive" | awk '{print $1}')
else
	digest=$(shasum -a 256 "$archive" | awk '{print $1}')
fi

# Old container-created sidecars must verify the requested host archive.
printf '%s  %s\n' "$digest" '/workspace/dist/unavailable.zip' > "$archive.sha256"
(cd / && sh "$script_dir/check-release-checksum.sh" "$archive")

printf '%s\n' 'tampered fixture' > "$archive"
if sh "$script_dir/check-release-checksum.sh" "$archive" >/dev/null 2>&1; then
	echo "Checksum verification accepted modified bytes." >&2
	exit 1
fi

printf '%s\n' 'invalid checksum' > "$archive.sha256"
if sh "$script_dir/check-release-checksum.sh" "$archive" >/dev/null 2>&1; then
	echo "Checksum verification accepted an invalid sidecar." >&2
	exit 1
fi

echo "Portable release checksum tests passed."
