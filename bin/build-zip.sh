#!/usr/bin/env bash
#
# Builds the zip that gets uploaded to the WordPress.org plugin directory.
#
# The source is `git archive`, not the working tree: the working tree carries a
# ~99 MB vendor/ whose phpstan.phar alone fails Plugin Check's file-type rule,
# and a stray build artifact or an uncommitted experiment shipping to a quarter
# of a million sites is not a mistake worth leaving available. What is not
# committed is not released.
#
# Usage: bin/build-zip.sh [output-dir]   (default: ./build)

set -euo pipefail

slug="tatardev-account-alerts"
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
out="${1:-$root/build}"

cd "$root"

version="$(sed -n 's/^ \* Version: *//p' "$slug.php" | head -1)"
stable="$(sed -n 's/^Stable tag: *//p' readme.txt | head -1)"

if [ -z "$version" ]; then
	echo "Could not read Version from $slug.php" >&2
	exit 1
fi

# A zip whose Stable tag names a version other than the one inside it is the
# one packaging error the directory serves to every existing install.
if [ "$version" != "$stable" ]; then
	echo "Version mismatch: $slug.php says $version, readme.txt Stable tag says $stable" >&2
	exit 1
fi

if [ -n "$(git status --porcelain)" ]; then
	echo "Working tree is dirty; commit or stash before building a release." >&2
	exit 1
fi

staging="$(mktemp -d)"
trap 'rm -rf "$staging"' EXIT

git archive --format=tar HEAD | tar -x -C "$staging"

# Development files that are committed on purpose but have no place in a release.
while read -r path; do
	case "$path" in ''|\#*) continue ;; esac
	rm -rf "${staging:?}/$path"
done < .distignore

mkdir -p "$out"
zip_path="$out/$slug.$version.zip"
rm -f "$zip_path"

# The archive must unpack into a directory named for the slug.
mkdir -p "$staging/$slug"
find "$staging" -mindepth 1 -maxdepth 1 ! -name "$slug" -exec mv {} "$staging/$slug/" \;

( cd "$staging" && zip -rq "$zip_path" "$slug" -x '*.DS_Store' )

echo "Built $zip_path"
unzip -Z1 "$zip_path"
