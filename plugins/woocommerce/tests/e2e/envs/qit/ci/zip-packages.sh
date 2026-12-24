#!/usr/bin/env bash
# Zips each built QIT test package in <packages-dir> into <packages-dir>/<name>.zip.
#
# The QIT CLI uploads a .zip as is, so this leaves out what its own directory
# zip leaves out (QIT CLI 1.3.4, PackagePublishCommand). Keep the list in step
# with the CLI version the publish workflow pins.
set -euo pipefail

if [[ $# -ne 1 ]]; then
	echo "usage: zip-packages.sh <packages-dir>" >&2
	exit 2
fi

packages_dir="$(cd "$1" && pwd)"
names=( core-e2e-tests core-api-tests )

for name in "${names[@]}"; do
	if [[ ! -d "$packages_dir/$name" ]]; then
		echo "zip-packages: no package $name in $packages_dir" >&2
		exit 1
	fi
	if [[ ! -f "$packages_dir/$name/qit-test.json" ]]; then
		echo "zip-packages: $name has no qit-test.json at its root" >&2
		exit 1
	fi
done

excludes=(
	'.*' '*/.*' 'qit.json' '.git/*' '.gitignore' '.svn/*' '.DS_Store' 'Thumbs.db'
	'*.swp' '*~' 'node_modules/*' '*/node_modules/*' 'vendor/*' '*/vendor/*'
	'results/*' 'results-*/*' 'test-results/*' 'allure-results/*'
	'playwright-report/*' 'coverage/*' 'dist/*' 'build/*' '.cache/*' '*.log'
	'*.tmp' 'logs/*' '.idea/*' '.vscode/*' '*.sublime-*'
)

for name in "${names[@]}"; do
	zip_path="$packages_dir/$name.zip"
	rm -f "$zip_path"
	( cd "$packages_dir/$name" && zip -r -q -X "$zip_path" . -x "${excludes[@]}" )
	echo "zip-packages: $zip_path"
done
