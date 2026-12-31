#!/usr/bin/env bash
set -euo pipefail

if [[ $# -ne 1 ]]; then
	echo 'Usage: woo-extension-tooling check-wp-env-plugins <wp-env-config>' >&2
	exit 1
fi

main_file=$(bash "$(dirname "$0")/woo-config.sh" '.mainFile | split("/") | last')
output=$(wp-env --config "$1" run cli wp option get active_plugins -- --format=json --skip-plugins --skip-themes)

# Match filenames since wp-env may name mounts after a ZIP or worktree directory.
if ! active_plugins=$(jq -ces 'if length == 1 then .[0] | [.[] | split("/") | last] else error("Expected one JSON value") end' <<< "$output"); then
	printf 'Could not read the active plugins from %s.\n' "$1" >&2
	exit 1
fi

status=0

for plugin in woocommerce.php woocommerce-gateway-dummy.php "$main_file"; do
	if ! jq -e --arg plugin "$plugin" 'index($plugin) != null' >/dev/null <<< "$active_plugins"; then
		printf 'Plugin not active: %s\n' "$plugin" >&2
		status=1
	fi
done

exit "$status"
