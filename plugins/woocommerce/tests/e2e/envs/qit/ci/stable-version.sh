#!/usr/bin/env bash
# Prints WooCommerce's stable version, read from the `Stable tag:` line of the readme.txt on WordPress.org's SVN
# trunk: the line Release: Update stable tag commits. The WordPress.org API can lag behind that commit, and a release
# published minutes after it would leave `latest` on the old line.
set -euo pipefail

readme_url="https://plugins.svn.wordpress.org/woocommerce/trunk/readme.txt"

# To a file: curl empties it before a retry, but can't take back what a cut-short attempt sent to stdout.
readme_file="$(mktemp)"
trap 'rm -f "$readme_file"' EXIT
if ! curl --fail --silent --show-error --retry 3 --connect-timeout 10 --max-time 30 --output "$readme_file" "$readme_url"; then
	echo "::error::Could not download $readme_url." >&2
	exit 1
fi

# Only the first line counts. [[:space:]] also covers the CR of a CRLF readme.
line="$(grep -m 1 '^Stable tag:' "$readme_file" || true)"
if [[ ! $line =~ ^Stable\ tag:[[:space:]]*([0-9]+\.[0-9]+(\.[0-9]+)?)[[:space:]]*$ ]]; then
	echo "::error::The readme.txt at $readme_url has no stable tag of the form X.Y or X.Y.Z: ${line//$'\r'/}" >&2
	exit 1
fi
echo "${BASH_REMATCH[1]}"
