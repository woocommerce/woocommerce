#!/usr/bin/env bash
# Prints the commit a `Nightly builds` run built, as that run recorded it: the
# given run's, or the latest one recorded on trunk. The `nightly` tag can't
# answer this, because a later run moves it before it is known to succeed.
# Fails when the commit isn't in the history of trunk.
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
	# By event: a fork's pull request can add its own trigger to nightly-builds.yml, and from a branch called trunk its
	# runs are listed here too. The head repository can't rule them out: for a review's run, GitHub reports this one.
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

# The full ref, because a tag called trunk would answer for the short name.
if ! trunk_status="$(gh api "repos/$GITHUB_REPOSITORY/compare/$commit...refs/heads/trunk?per_page=1" --jq .status)"; then
	echo "::error::Could not check whether $commit is in the history of trunk." >&2
	exit 1
fi
case "$trunk_status" in
	ahead | identical) ;;
	diverged | behind)
		echo "::error::$commit, recorded by Nightly builds run $run_id (attempt $run_attempt), is not in the history of trunk." >&2
		exit 1
		;;
	*)
		echo "::error::Could not check whether $commit is in the history of trunk: GitHub answered \"$trunk_status\"." >&2
		exit 1
		;;
esac
echo "$commit"
