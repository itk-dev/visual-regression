#!/usr/bin/env bash
# The image's entry point (see Dockerfile): takes a release's screenshots and
# manages the project's snapshot folders. The project is mounted at /project
# (the working directory), the tooling is in /tooling.
#
#   release [X.Y.Z]   screenshot the site into tests/visual/snapshots/X.Y.Z/
#                     and compare it with the previous release folder
#   baseline [X.Y.Z]  point tests/visual/snapshots/baseline at a release folder
#
# The version defaults to the current release/X.Y.Z branch (release) or the
# newest release folder (baseline).
#
# Environment:
#   BASE_URL  where the site answers (default http://localhost:8080: the
#             tasks run the image in the network of the nginx container)
set -euo pipefail

# How many release folders the project keeps.
KEEP=3

VERSION_PATTERN='^[0-9]+\.[0-9]+\.[0-9]+$'

# Where things are: this script's directory (the tooling), the project, its
# specs and its snapshot folders.
snapshot_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
project_dir=$(pwd)
specs_dir=$project_dir/tests/visual
snapshots=$specs_dir/snapshots

# Prints a message and stops.
die() {
  echo "vr.sh: $*" >&2
  exit 1
}

# The release folders, oldest first.
versions() {
  [ -d "$snapshots" ] || return 0
  find "$snapshots" -mindepth 1 -maxdepth 1 -type d -printf '%f\n' | grep -E "$VERSION_PATTERN" | sort -V || true
}

# The folder the baseline link points at, if any.
baseline_target() {
  if [ -L "$snapshots/baseline" ]; then
    readlink "$snapshots/baseline"
  fi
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
  [[ $version =~ $VERSION_PATTERN ]] || die "invalid version '$version' (expected X.Y.Z)"
  [ -d "$specs_dir" ] || die "no specs in $specs_dir (expected pages.json and/or *.spec.ts)"

  # The release just before this one is what it's compared with.
  previous=$({ versions; echo "$version"; } | sort -V -u \
    | awk -v v="$version" '$0 == v { print prev; exit } { prev = $0 }')

  # Stop early with a clear message if the site isn't there.
  export BASE_URL=${BASE_URL:-http://localhost:8080}
  curl --silent --output /dev/null --max-time 30 "$BASE_URL" \
    || die "the site doesn't answer at $BASE_URL: start it first"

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
  if [ -n "$previous" ]; then
    if [ -d "$snapshots/$previous/screenshots" ]; then
      cp -R "$snapshots/$previous/screenshots/." previous/
    fi
    cp "$snapshots/$previous/manifest.json" previous-manifest.json
  fi

  echo "Screenshotting $BASE_URL as $version"
  if [ -n "$previous" ]; then
    echo "Comparing with $previous"
  else
    echo "No earlier release folder: every screenshot will be new"
  fi

  # Playwright's exit code is ignored, since a changed screenshot fails its
  # test; results.mjs decides whether the run really failed.
  npx playwright test || true
  node results.mjs

  # Only a successful run gets here: replace the release folder with it.
  target=$snapshots/$version
  rm -rf "$target"
  mkdir -p "$target"
  cp -R screenshots diffs manifest.json "$target/"

  # Keep the newest release folders, and always the one the baseline points at.
  baseline=$(baseline_target)
  versions | head -n "-$KEEP" | while read -r old; do
    if [ "$old" = "$baseline" ]; then
      echo "Keeping $old: it's the baseline"
    else
      echo "Removing the oldest release folder, $old"
      rm -rf "${snapshots:?}/$old"
    fi
  done

  echo
  echo "Saved in tests/visual/snapshots/$version/."
  if [ "$baseline" != "$version" ]; then
    echo "If the changes are expected, run: task visual:baseline"
  fi
  echo "Then commit tests/visual/snapshots/."
}

baseline() {
  version=${1:-$(versions | tail -n 1)}
  [ -n "$version" ] || die "no release folders in tests/visual/snapshots: run task visual:release first"
  [ -f "$snapshots/$version/manifest.json" ] || die "no release folder tests/visual/snapshots/$version"
  if [ -d "$snapshots/baseline" ] && [ ! -L "$snapshots/baseline" ]; then
    die "tests/visual/snapshots/baseline is a folder, not a link: remove it first"
  fi

  # A relative link, so it works in every checkout.
  ln -sfn "$version" "$snapshots/baseline"
  echo "The baseline is now $version. Commit tests/visual/snapshots/baseline."
}

case "${1:-}" in
  release)
    shift
    release "$@"
    ;;
  baseline)
    shift
    baseline "$@"
    ;;
  *)
    echo "usage: release [X.Y.Z] | baseline [X.Y.Z]" >&2
    exit 2
    ;;
esac
