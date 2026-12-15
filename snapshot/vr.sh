#!/usr/bin/env bash
# The image's entry point (see Dockerfile): screenshots the site as a release,
# compares it with the previous release and writes the result to the
# project's tests/visual/snapshots/. The project is mounted at /project (the
# working directory), the tooling is in /tooling.
#
#   release [X.Y.Z]   the version defaults to the current release/X.Y.Z branch
#
# The previous release's screenshots are read from git: the folder in the
# highest X.Y.Z (or vX.Y.Z) tag below the version. Without one, the folder as
# committed in HEAD is used if it holds an earlier version (e.g. screenshots
# taken of an old tag); otherwise every screenshot is new.
#
# Environment:
#   BASE_URL  where the site answers (default http://nginx:8080: the nginx
#             service on the project's app network)
set -euo pipefail

# An unexpected failure would otherwise stop the script without a word.
trap 'echo "vr.sh: failed at line $LINENO" >&2' ERR

SNAPSHOTS_PATH=tests/visual/snapshots
VERSION_PATTERN='^v?[0-9]+\.[0-9]+\.[0-9]+$'

# Where things are: this script's directory (the tooling), the project, its
# specs and its snapshot folder.
snapshot_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
project_dir=$(pwd)
specs_dir=$project_dir/tests/visual
snapshots=$project_dir/$SNAPSHOTS_PATH

# Prints a message and stops.
die() {
  echo "vr.sh: $*" >&2
  exit 1
}

# The release version (head.version) of a manifest.json read from stdin, or nothing.
manifest_version() {
  node -e 'let s = ""; process.stdin.on("data", (d) => (s += d)).on("end", () => {
    try { console.log(JSON.parse(s).head?.version ?? ""); } catch { console.log(""); }
  });'
}

# The highest version tag below a version, as the tag is named (1.2.3 or v1.2.3).
# The version itself is listed first and sorted stably, so a tag of the same
# version (a re-run after tagging) counts as after it, not before.
previous_tag() {
  { echo "$1 CURRENT"; git tag --list | { grep -E "$VERSION_PATTERN" || true; } | while read -r tag; do echo "${tag#v} $tag"; done; } \
    | sort -s -V -k1,1 \
    | awk '$2 == "CURRENT" { print prev; exit } { prev = $2 }'
}

release() {
  # The version: given, or from the release/X.Y.Z branch.
  version=${1:-}
  if [ -z "$version" ]; then
    branch=$(git branch --show-current)
    version=${branch#release/}
    if [ "$version" = "$branch" ]; then
      die "not on a release/X.Y.Z branch: pass the version, e.g. task visual:release -- 1.2.3"
    fi
  fi
  [[ $version =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || die "invalid version '$version' (expected X.Y.Z)"
  [ -d "$specs_dir" ] || die "no specs in $specs_dir (expected pages.json and/or *.spec.ts)"

  # Stop early with a clear message if the site isn't there.
  export BASE_URL=${BASE_URL:-http://nginx:8080}
  curl --silent --output /dev/null --max-time 30 "$BASE_URL" \
    || die "the site doesn't answer at $BASE_URL: start it first"

  # The previous release: its tag's folder, or else HEAD's if that holds an
  # earlier version. A second run on the same release branch still compares
  # with the tag, not with its own first result.
  previous_ref=
  tag=$(previous_tag "$version")
  if [ -n "$tag" ] && git cat-file -e "$tag:$SNAPSHOTS_PATH/manifest.json" 2>/dev/null; then
    previous_ref=$tag
  elif committed=$(git show "HEAD:$SNAPSHOTS_PATH/manifest.json" 2>/dev/null | manifest_version) \
    && [ -n "$committed" ] && [ "$committed" != "$version" ] \
    && [ "$(printf '%s\n%s\n' "$committed" "$version" | sort -V | head -n 1)" = "$committed" ]; then
    previous_ref=HEAD
  fi

  # What manifest.json records: the project, the ref and commit. VR_TOOLING,
  # the tooling's commit, is set when the image is built.
  VR_PROJECT=$(git remote get-url origin 2>/dev/null | sed -E 's#^.*github\.com[:/]##; s#\.git$##' || true)
  VR_REF=$(git branch --show-current)
  VR_SHA=$(git rev-parse --short HEAD)
  VR_VERSION=$version
  export VR_PROJECT VR_REF VR_SHA VR_VERSION

  # Start from a clean slate, then copy the project's specs in next to the
  # tooling (without the snapshots), so they run with its Playwright and its
  # import alias.
  cd "$snapshot_dir"
  rm -rf project previous previous-manifest.json screenshots diffs test-results .auth report.json manifest.json
  cp -R "$specs_dir" project
  rm -rf project/snapshots
  mkdir -p previous

  # The previous release's screenshots are what snap() compares against, and
  # its manifest tells results.mjs which release and tooling that was.
  if [ -n "$previous_ref" ]; then
    unpacked=$(mktemp -d)
    git -C "$project_dir" archive "$previous_ref" "$SNAPSHOTS_PATH" | tar -x -C "$unpacked"
    cp "$unpacked/$SNAPSHOTS_PATH/manifest.json" previous-manifest.json
    if [ -d "$unpacked/$SNAPSHOTS_PATH/screenshots" ]; then
      cp -R "$unpacked/$SNAPSHOTS_PATH/screenshots/." previous/
    fi
    rm -rf "$unpacked"
  fi

  echo "Screenshotting $BASE_URL as $version"
  if [ "$previous_ref" = HEAD ]; then
    echo "Comparing with $(manifest_version < previous-manifest.json), the committed screenshots"
  elif [ -n "$previous_ref" ]; then
    echo "Comparing with $(manifest_version < previous-manifest.json), from tag $previous_ref"
  else
    echo "No earlier release with screenshots: every screenshot will be new"
  fi

  # Playwright's exit code is ignored, since a changed screenshot fails its
  # test; results.mjs decides whether the run really failed.
  npx playwright test || true
  node results.mjs

  # Only a successful run gets here: replace the folder with it.
  rm -rf "$snapshots"
  mkdir -p "$snapshots"
  cp -R screenshots diffs manifest.json "$snapshots/"

  echo
  echo "Saved in $SNAPSHOTS_PATH/. Commit it in the release PR."
}

case "${1:-}" in
  release)
    shift
    release "$@"
    ;;
  *)
    echo "usage: release [X.Y.Z]" >&2
    exit 2
    ;;
esac
