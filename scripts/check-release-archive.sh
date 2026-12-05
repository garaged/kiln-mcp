#!/bin/sh
set -eu

archive=${1:?Usage: check-release-archive.sh path/to/kiln-mcp.zip}
script_dir=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
sh "$script_dir/check-release-checksum.sh" "$archive"

entries=$(unzip -Z1 "$archive")
for required in kiln-mcp/kiln-mcp.php kiln-mcp/LICENSE kiln-mcp/readme.txt kiln-mcp/vendor/autoload.php; do
	if ! printf '%s\n' "$entries" | grep -Fx "$required" >/dev/null; then
		echo "Release archive is missing $required." >&2
		exit 1
	fi
done

if ! printf '%s\n' "$entries" | grep -Eq '^kiln-mcp/src/.+\.php$'; then
	echo "Release archive has no production source." >&2
	exit 1
fi

if printf '%s\n' "$entries" | grep -Eq '(^|/)(tests|testing|docs|scripts|\.github|\.git|vendor/bin)(/|$)|(^|/)(composer\.json|composer\.lock|phpunit\.xml|phpstan\.neon\.dist)$'; then
	echo "Release archive contains development-only material." >&2
	exit 1
fi

archive_test_dir=$(mktemp -d "${TMPDIR:-/tmp}/kiln-mcp-release-check.XXXXXX")
trap 'rm -rf "$archive_test_dir"' EXIT HUP INT TERM
unzip -q "$archive" -d "$archive_test_dir"
if ! php -r 'require $argv[1]; exit( class_exists( "KilnMcp\\Application\\Plugin" ) ? 0 : 1 );' "$archive_test_dir/kiln-mcp/vendor/autoload.php"; then
	echo "Release archive cannot autoload the Kiln plugin composition root." >&2
	exit 1
fi

echo "Release archive checks passed."
