#!/usr/bin/env bash
# Prints the commit a `Nightly builds` run built, as that run recorded it: the
# given run's, or the latest one recorded on trunk. The `nightly` tag can't
# answer this, because a later run moves it before it is known to succeed.
set -euo pipefail

if [[ $# -ne 0 && $# -ne 2 ]]; then
	echo "usage: nightly-commit.sh [<run-id> <run-attempt>]" >&2
	exit 2
fi

run_id=${1:-}
run_attempt=${2:-}
if [[ $# -eq 0 ]]; then
	# By record, not by run status: a failed re-run turns a nightly that succeeded, and was published, into a failed run.
	# A re-run builds trunk again, so an old run can hold the newest record. GitHub allows re-runs for 30 days; the
	# extra day covers a re-run started at the end of them.
	since="$(jq -nr 'now - 31 * 86400 | strftime( "%Y-%m-%d" )')"
	run_ids=""
	# By event, because runs started by pull requests from a fork's own trunk are listed as trunk runs too. Their records
	# would have the fork's code published, and their repository can't tell them apart: for a review, GitHub gives this one.
	for event in schedule workflow_dispatch; do
		run_ids+="$(gh api --method GET --paginate "repos/$GITHUB_REPOSITORY/actions/workflows/nightly-builds.yml/runs" \
			-f branch=trunk -f event="$event" -f "created=>=$since" -F per_page=100 --jq '.workflow_runs[].id')"$'\n'
	done
	records=""
	for id in $run_ids; do
		records+="$(gh api "repos/$GITHUB_REPOSITORY/actions/runs/$id/artifacts" \
			--jq '.artifacts[] | select( .expired | not ) | select( .name | startswith( "nightly-commit-" ) ) | "\( .created_at ) \( .workflow_run.id ) \( .name | ltrimstr( "nightly-commit-" ) )"')"$'\n'
	done
	latest="$(sort <<< "$records" | tail -n 1)"
	if [[ -z "$latest" ]]; then
		echo "::error::Found no Nightly builds run on trunk that recorded its commit." >&2
		exit 1
	fi
	read -r _ run_id run_attempt <<< "$latest"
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
