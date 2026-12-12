#!/usr/bin/env bash
# Releases a new tooling version:
#
#   scripts/release.sh 1.2.0
#
# 1. Writes the version into TOOLING_REF in snapshot.yml and into the example
#    caller workflow, commits and tags it.
# 2. Sets TOOLING_REF back to main in a second commit, so projects on @main
#    keep getting main's tooling.
#
# Nothing is pushed; the script prints the push command.
set -euo pipefail

die() { echo "release: $*" >&2; exit 1; }

version=${1:-}
[[ $version =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || die "usage: $0 X.Y.Z"

cd "$(git rev-parse --show-toplevel)"
[ "$(git rev-parse --abbrev-ref HEAD)" = main ] || die "release from main"
if ! git diff --quiet || ! git diff --cached --quiet; then die "commit or stash your changes first"; fi
! git rev-parse -q --verify "refs/tags/$version" >/dev/null || die "tag $version already exists"

workflow=.github/workflows/snapshot.yml
example=examples/.github/workflows/visual.yml

# sed -i.bak works with both GNU and BSD (macOS) sed.
replace() {
  sed -i.bak -E "$1" "$2" && rm "$2.bak"
}

set_tooling_ref() {
  replace "s/^(  TOOLING_REF: ).*/\1$1/" "$workflow"
  grep -q "^  TOOLING_REF: $1\$" "$workflow" || die "couldn't set TOOLING_REF in $workflow"
}

set_tooling_ref "$version"
replace "s#(visual-regression/\.github/workflows/snapshot\.yml@)[^[:space:]]+#\1$version#" "$example"
grep -q "snapshot.yml@$version\$" "$example" || die "couldn't set the version in $example"

git commit --quiet -m "Release $version" -- "$workflow" "$example"
git tag -a "$version" -m "Release $version"

set_tooling_ref main
git commit --quiet -m "Set TOOLING_REF back to main after $version" -- "$workflow"

echo "Tagged $version. Push with:"
echo "  git push origin main $version"
