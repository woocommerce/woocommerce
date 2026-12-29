#!/usr/bin/env bash
# Prints the commit of the final release tag x.y.z, for a run on release/x.y to
# build and publish. Fails unless the run is on exactly that branch and the
# tag's commit is in the history of the run's commit, so a tag on a commit the
# branch never had can't publish.
set -euo pipefail

if [[ $# -ne 3 ]]; then
	echo "usage: release-commit.sh <ref> <run-commit> <tag>" >&2
	exit 2
fi

ref=$1
run_commit=$2
tag=$3

if [[ ! "$tag" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
	echo "::error::\"$tag\" is not a final release tag (x.y.z)." >&2
	exit 1
fi
branch="refs/heads/release/${tag%.*}"
if [[ "$ref" != "$branch" ]]; then
	echo "::error::A run for release tag $tag runs only on $branch, not on $ref." >&2
	exit 1
fi

if ! commit="$(gh api "repos/$GITHUB_REPOSITORY/commits/refs/tags/$tag" --jq .sha)" || [[ ! "$commit" =~ ^[0-9a-f]{40}$ ]]; then
	echo "::error::Could not read the commit of tag $tag." >&2
	exit 1
fi

if ! status="$(gh api "repos/$GITHUB_REPOSITORY/compare/$commit...$run_commit?per_page=1" --jq .status)"; then
	echo "::error::Could not check whether $tag ($commit) is in the history of $run_commit, the head of $branch for this run." >&2
	exit 1
fi
case "$status" in
	ahead | identical) ;;
	diverged | behind)
		echo "::error::$tag ($commit) is not in the history of $run_commit, the head of $branch for this run." >&2
		exit 1
		;;
	*)
		echo "::error::Could not check whether $tag ($commit) is in the history of $run_commit: GitHub answered \"$status\"." >&2
		exit 1
		;;
esac
echo "$commit"
