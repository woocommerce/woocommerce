#!/usr/bin/env bash
# Prints the commit a `Nightly builds` run built, as that run recorded it: the
# given run's, or the latest successful trunk run's. The `nightly` tag can't
# answer this, because a later run moves it before it is known to succeed.
set -euo pipefail

if [[ $# -ne 0 && $# -ne 2 ]]; then
	echo "usage: nightly-commit.sh [<run-id> <run-attempt>]" >&2
	exit 2
fi

run_id=${1:-}
run_attempt=${2:-}
if [[ $# -eq 0 ]]; then
	# By start time: re-running an older run tags and builds trunk again, and keeps its place in the list.
	latest="$(gh api --method GET "repos/$GITHUB_REPOSITORY/actions/workflows/nightly-builds.yml/runs" \
		-f branch=trunk -f status=success -F per_page=100 \
		--jq '.workflow_runs | max_by( .run_started_at ) // empty | "\( .id ) \( .run_attempt )"')"
	if [[ -z "$latest" ]]; then
		echo "::error::Found no successful Nightly builds run on trunk." >&2
		exit 1
	fi
	read -r run_id run_attempt <<< "$latest"
fi

download_dir="$(mktemp -d)"
trap 'rm -rf "$download_dir"' EXIT
if ! gh run download "$run_id" --repo "$GITHUB_REPOSITORY" --name "nightly-commit-$run_attempt" --dir "$download_dir" >&2; then
	echo "::error::Could not read the commit that Nightly builds run $run_id (attempt $run_attempt) recorded." >&2
	exit 1
fi

commit="$(cat "$download_dir/nightly-commit.txt")"
if [[ ! "$commit" =~ ^[0-9a-f]{40}$ ]]; then
	echo "::error::Nightly builds run $run_id (attempt $run_attempt) recorded no valid commit." >&2
	exit 1
fi
echo "$commit"
