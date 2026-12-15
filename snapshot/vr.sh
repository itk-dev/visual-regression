#!/usr/bin/env bash
# Takes a release's screenshots and manages the project's snapshot folders.
# Run from the project root by the project's visual:* tasks, with this repo
# cloned in .vr/:
#
#   .vr/snapshot/vr.sh release [X.Y.Z]   screenshot the running site into
#                                         tests/visual/snapshots/X.Y.Z/ and
#                                         compare it with the previous release
#   .vr/snapshot/vr.sh baseline [X.Y.Z]  point tests/visual/snapshots/baseline
#                                         at a release folder
#
# The version defaults to the current release/X.Y.Z branch (release) or the
# newest release folder (baseline).
#
# Environment (all optional):
#   VR_SERVICE    the compose service the site answers on (default nginx)
#   VR_PORT       its port inside the container (default 8080)
#   BASE_URL      screenshot this address on the host network instead
#   VR_PLATFORM   the Playwright image's platform (default linux/amd64, as
#                 GitHub's runners, so every machine renders the same)
#   VR_SPECS_DIR  the specs to run (default tests/visual)
#
# Runs on macOS too: bash 3.2 and BSD tools, so no arrays or GNU-only flags.
set -euo pipefail

# How many release folders the project keeps.
KEEP=3

VERSION_PATTERN='^[0-9]+\.[0-9]+\.[0-9]+$'

# Where things are: this script's directory (the tooling), the project it's
# run from, the specs to copy in and the project's snapshot folders.
snapshot_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
project_dir=$(pwd)
specs_dir=${VR_SPECS_DIR:-$project_dir/tests/visual}
snapshots=$project_dir/tests/visual/snapshots

# Prints a message and stops.
die() {
  echo "vr.sh: $*" >&2
  exit 1
}

# The release folders, oldest first.
versions() {
  [ -d "$snapshots" ] || return 0
  for dir in "$snapshots"/*; do
    name=$(basename "$dir")
    if [ -d "$dir" ] && [ ! -L "$dir" ] && [[ $name =~ $VERSION_PATTERN ]]; then
      echo "$name"
    fi
  done | sort -V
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

  # The site: by default the Playwright container joins the network of the
  # project's nginx container, which works the same on Linux and macOS.
  service=${VR_SERVICE:-nginx}
  if [ -n "${BASE_URL:-}" ]; then
    network=host
  else
    container=$(docker compose ps -q "$service" 2>/dev/null | head -n 1 || true)
    [ -n "$container" ] || die "no running $service container: start the site first (or set BASE_URL)"
    network="container:$container"
    BASE_URL="http://localhost:${VR_PORT:-8080}"
  fi

  # What manifest.json records: the project, the ref and commit, and the tooling's commit.
  VR_PROJECT=$(git remote get-url origin 2>/dev/null | sed -E 's#^.*github\.com[:/]##; s#\.git$##' || true)
  VR_REF=$(git branch --show-current)
  VR_SHA=$(git rev-parse --short HEAD)
  VR_TOOLING=$(git -C "$snapshot_dir" rev-parse --short HEAD 2>/dev/null || echo dev)
  VR_VERSION=$version
  export BASE_URL VR_PROJECT VR_REF VR_SHA VR_TOOLING VR_VERSION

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

  # The Playwright Docker image must match the @playwright/test version in
  # package.json, so the browser and its rendering are the same on every run.
  playwright=$(sed -nE 's/.*"@playwright\/test": *"([0-9.]+)".*/\1/p' package.json)
  image="mcr.microsoft.com/playwright:v$playwright-noble"
  platform=${VR_PLATFORM:-linux/amd64}

  # Run Playwright and then results.mjs in that image:
  # - as the current user, so the files it writes stay owned by them,
  # - Playwright's exit code is ignored, since a changed screenshot fails its
  #   test; results.mjs decides whether the run really failed.
  echo "Screenshotting $BASE_URL ($service) as $version with Playwright $playwright on $platform"
  if [ -n "$previous" ]; then
    echo "Comparing with $previous"
  else
    echo "No earlier release folder: every screenshot will be new"
  fi
  docker run --rm --init --ipc=host --platform "$platform" --network "$network" \
    --user "$(id -u):$(id -g)" \
    -v "$snapshot_dir:/work" -w /work \
    -e HOME=/tmp -e BASE_URL -e VR_PROJECT -e VR_REF -e VR_SHA -e VR_TOOLING -e VR_VERSION \
    "$image" \
    bash -c 'npm ci --no-audit --no-fund --loglevel=error && { npx playwright test || true; } && node results.mjs'

  # Only a successful run gets here: replace the release folder with it.
  target=$snapshots/$version
  rm -rf "$target"
  mkdir -p "$target"
  cp -R screenshots diffs manifest.json "$target/"

  # Keep the newest release folders, and always the one the baseline points at.
  baseline=$(baseline_target)
  total=$(versions | wc -l)
  versions | awk -v keep="$KEEP" -v total="$total" 'NR <= total - keep' | while read -r old; do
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
    echo "usage: vr.sh release [X.Y.Z] | baseline [X.Y.Z]" >&2
    exit 2
    ;;
esac
