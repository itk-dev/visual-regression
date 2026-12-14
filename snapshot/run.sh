#!/usr/bin/env bash
# Takes the screenshots and compares them with a baseline, the same way in CI
# and locally. Run it from the project root against a site that is already
# running:
#
#   BASE_URL=http://localhost:8080 .vr/snapshot/run.sh
#
# Environment:
#   BASE_URL       where the site answers (default http://localhost:8080)
#   BASELINE       a tag version (e.g. 1.2.2) whose snapshot is downloaded
#                  from the project's visual-snapshots pre-release to compare with
#   BASELINE_ZIP   a snapshot zip on disk to compare with (used by CI)
#   VR_SPECS_DIR   the specs to run (default tests/visual)
#   VR_PROJECT, VR_REF, VR_SHA, VR_TOOLING, VR_SPECS_FROM
#                  recorded in manifest.json (defaults come from git; the
#                  tooling is recorded as this repo's commit)
#
# Output lands in .vr/snapshot/: screenshots/, diffs/ and manifest.json.
set -euo pipefail

snapshot_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
project_dir=$(pwd)

base_url=${BASE_URL:-http://localhost:8080}
specs_dir=${VR_SPECS_DIR:-$project_dir/tests/visual}

#######################################
# Runs a git command in a directory, falling back to a value when it fails
# (e.g. the directory isn't a git repo).
# Arguments:
#   $1    the directory to run git in
#   $2    the value to print if git fails
#   $3... the git command and its arguments
# Outputs:
#   git's output, or the fallback
#######################################
git_or() {
  local dir=$1 fallback=$2 out
  shift 2
  if out=$(git -C "$dir" "$@" 2>/dev/null); then echo "$out"; else echo "$fallback"; fi
}
remote=$(git_or "$project_dir" '' remote get-url origin)
project=${VR_PROJECT:-$(sed -E 's#^(https://github\.com/|git@github\.com:)##; s#\.git$##' <<<"$remote")}
ref=${VR_REF:-$(git_or "$project_dir" local rev-parse --abbrev-ref HEAD)}
sha=${VR_SHA:-$(git_or "$project_dir" '' rev-parse --short HEAD)}
tooling=${VR_TOOLING:-$(git_or "$snapshot_dir" dev rev-parse --short HEAD)}

if [ ! -d "$specs_dir" ]; then
  echo "run.sh: no specs in $specs_dir (expected tests/visual/ with pages.json and/or *.spec.ts)" >&2
  exit 1
fi

cd "$snapshot_dir"
rm -rf project baseline baseline-manifest.json screenshots diffs test-results .auth report.json manifest.json
cp -R "$specs_dir" project
mkdir -p baseline

# Baseline: a zip from CI, or a tag snapshot downloaded from the project.
if [ -z "${BASELINE_ZIP:-}" ] && [ -n "${BASELINE:-}" ]; then
  if ! [[ $BASELINE =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
    echo "run.sh: BASELINE must be a version like 1.2.2, got '$BASELINE'" >&2
    exit 1
  fi
  BASELINE_ZIP=$(mktemp)
  trap 'rm -f "$BASELINE_ZIP"' EXIT
  url="https://github.com/$project/releases/download/visual-snapshots/vr--tag--$BASELINE.zip"
  echo "Downloading baseline $url"
  if ! curl -fsSL -o "$BASELINE_ZIP" "$url"; then
    echo "run.sh: no snapshot for tag $BASELINE in $project" >&2
    exit 1
  fi
fi
if [ -n "${BASELINE_ZIP:-}" ]; then
  unpacked=$(mktemp -d)
  unzip -q "$BASELINE_ZIP" -d "$unpacked"
  if [ -d "$unpacked/screenshots" ]; then
    cp -R "$unpacked/screenshots/." baseline/
  fi
  cp "$unpacked/manifest.json" baseline-manifest.json
  rm -rf "$unpacked"
fi

playwright=$(sed -nE 's/.*"@playwright\/test": *"([0-9.]+)".*/\1/p' package.json)
image="mcr.microsoft.com/playwright:v$playwright-noble"

# Linux reaches the host's network directly. Docker Desktop (macOS/Windows)
# can't, so localhost becomes host.docker.internal and other host names
# (e.g. *.local.itkdev.dk behind Traefik) are pointed at the host.
network=(--network host)
if [ "$(uname -s)" != Linux ]; then
  network=()
  host=$(sed -E 's#^[a-z]+://([^/:]+).*#\1#' <<<"$base_url")
  case "$host" in
    localhost | 127.0.0.1) base_url=${base_url/$host/host.docker.internal} ;;
    *) network=(--add-host "$host:host-gateway") ;;
  esac
fi

echo "Screenshotting $base_url with Playwright $playwright"
docker run --rm --init --ipc=host "${network[@]}" \
  --user "$(id -u):$(id -g)" \
  -v "$snapshot_dir:/work" -w /work \
  -e HOME=/tmp -e CI \
  -e BASE_URL="$base_url" \
  -e VR_PROJECT="$project" -e VR_REF="$ref" -e VR_SHA="$sha" -e VR_TOOLING="$tooling" \
  -e VR_SPECS_FROM="${VR_SPECS_FROM:-}" \
  "$image" \
  bash -c 'npm ci --no-audit --no-fund --loglevel=error && { npx playwright test || true; } && node results.mjs'

echo "Screenshots: $snapshot_dir/screenshots/"
