#!/usr/bin/env bash
# Takes the screenshots and compares them with a baseline. Run by
# .github/workflows/snapshot.yml from the project root, with this repo
# checked out in .vr/ and the site already running.
#
# Environment:
#   BASE_URL       where the site answers
#   VR_PROJECT     the project repo, owner/repo
#   VR_REF         the branch or tag being snapshotted
#   BASELINE_ZIP   the baseline snapshot zip (optional: without it every shot is "added")
#   VR_SPECS_DIR   the specs to run (default tests/visual)
#   VR_SPECS_FROM  recorded in manifest.json when the specs came from another branch
#
# Output lands in .vr/snapshot/: screenshots/, diffs/ and manifest.json.
set -euo pipefail

: "${BASE_URL:?}" "${VR_PROJECT:?}" "${VR_REF:?}"

snapshot_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
project_dir=$(pwd)
specs_dir=${VR_SPECS_DIR:-$project_dir/tests/visual}
sha=$(git -C "$project_dir" rev-parse --short HEAD)
tooling=$(git -C "$snapshot_dir" rev-parse --short HEAD)

if [ ! -d "$specs_dir" ]; then
  echo "run.sh: no specs in $specs_dir (expected tests/visual/ with pages.json and/or *.spec.ts)" >&2
  exit 1
fi

cd "$snapshot_dir"
rm -rf project baseline baseline-manifest.json screenshots diffs test-results .auth report.json manifest.json
cp -R "$specs_dir" project
mkdir -p baseline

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

echo "Screenshotting $BASE_URL with Playwright $playwright"
docker run --rm --init --ipc=host --network host \
  --user "$(id -u):$(id -g)" \
  -v "$snapshot_dir:/work" -w /work \
  -e HOME=/tmp -e CI -e BASE_URL \
  -e VR_PROJECT -e VR_REF -e VR_SHA="$sha" -e VR_TOOLING="$tooling" \
  -e VR_SPECS_FROM="${VR_SPECS_FROM:-}" \
  "$image" \
  bash -c 'npm ci --no-audit --no-fund --loglevel=error && { npx playwright test || true; } && node results.mjs'
