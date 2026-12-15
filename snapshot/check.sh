#!/usr/bin/env bash
# Checks a release's committed snapshots and writes a Markdown report of
# what changed since the previous release. Run by
# .github/workflows/check.yml from the project root on a release PR:
#
#   .vr/snapshot/check.sh X.Y.Z REPORT_FILE
#
# Fails when tests/visual/snapshots/X.Y.Z/ is missing or the baseline doesn't
# point at it. Only reads committed files: nothing is rendered here.
#
# Environment:
#   VR_PROJECT       owner/repo, for the overview link
#   VR_OVERVIEW_URL  the overview's address (optional)
set -euo pipefail

version=${1:?version}
report=${2:?report file}
snapshots=tests/visual/snapshots
manifest=$snapshots/$version/manifest.json

# Collected while checking, written at the end.
problems=()
warnings=()

# Writes the report: problems and warnings first, then what changed.
write_report() {
  {
    # Marks the PR comment, so the next run updates it instead of adding one.
    echo '<!-- visual-regression -->'
    echo "## Visual regression: $version"
    echo
    for problem in "${problems[@]}"; do
      echo "- :x: $problem"
    done
    for warning in "${warnings[@]}"; do
      echo "- :warning: $warning"
    done
    if [ $((${#problems[@]} + ${#warnings[@]})) -gt 0 ]; then
      echo
    fi
    if [ -f "$manifest" ]; then
      changes
    fi
  } > "$report"
}

# The summary and the table of shots that aren't unchanged.
changes() {
  previous=$(jq -r '.previous.version // empty' "$manifest")
  jq -r --arg previous "$previous" '
    .summary as $s
    | "\($s.total) screenshots: **\($s.changed) changed**, \($s.added) new, \($s.removed) removed, \($s.unchanged) unchanged"
      + (if $previous != "" then " (compared with \($previous))." else " (no previous release)." end)
  ' "$manifest"

  if [ -n "${VR_OVERVIEW_URL:-}" ] && [ -n "${VR_PROJECT:-}" ]; then
    # The overview's directory for a project is its lowercase repo name.
    slug=$(echo "${VR_PROJECT#*/}" | tr '[:upper:]' '[:lower:]')
    page="$VR_OVERVIEW_URL/$slug/$version${previous:+...$previous}/"
    echo
    echo "Old, new and diff images: [the overview]($page) (updated within 30 minutes, if the project is listed)."
  fi

  if [ "$(jq '[.shots[] | select(.status != "unchanged")] | length' "$manifest")" -gt 0 ]; then
    echo
    echo '| Screenshot | User | Viewport | Status | Pixels changed |'
    echo '|---|---|---|---|---|'
    jq -r '
      .shots[]
      | select(.status != "unchanged")
      | "| \(.name) | \(.user) | \(.viewport) | \(if .status == "added" then "new" else .status end) | \(if .diffPercent then "\(.diffPercent)%" elif .status == "changed" then "size changed" else "" end) |"
    ' "$manifest"
  fi
}

# 1. This release's screenshots are committed.
if [ ! -f "$manifest" ]; then
  problems+=("No screenshots for $version. Run \`task visual:release\` on the release branch and commit \`$snapshots/\`.")
  write_report
  exit 1
fi
if [ "$(jq -r '.head.version' "$manifest")" != "$version" ]; then
  problems+=("\`$manifest\` was written for version $(jq -r '.head.version' "$manifest"). Run \`task visual:release\` again.")
fi

# 2. The baseline points at them.
baseline=$(readlink "$snapshots/baseline" 2>/dev/null || true)
if [ "$baseline" != "$version" ]; then
  problems+=("You need to update baseline vr images! The baseline is ${baseline:-missing}. When the changes are expected, run \`task visual:baseline\` and commit \`$snapshots/baseline\`.")
fi

# 3. They were compared with the release that is now the previous one.
expected=$(find "$snapshots" -mindepth 1 -maxdepth 1 -type d -printf '%f\n' \
  | grep -E '^[0-9]+\.[0-9]+\.[0-9]+$' | { cat; echo "$version"; } | sort -V -u \
  | awk -v v="$version" '$0 == v { print prev; exit } { prev = $0 }')
compared=$(jq -r '.previous.version // empty' "$manifest")
if [ "$compared" != "$expected" ]; then
  warnings+=("The screenshots were compared with ${compared:-nothing}, but the previous release is now ${expected:-none}. Run \`task visual:release\` again.")
fi

# 4. Nothing outside the snapshots changed after they were taken.
sha=$(jq -r '.head.sha' "$manifest")
if ! git cat-file -e "$sha^{commit}" 2>/dev/null; then
  warnings+=("The screenshots were taken at commit $sha, which isn't in this branch's history.")
else
  changed=$(git diff --name-only "$sha" HEAD -- . ":(exclude)$snapshots" | wc -l | tr -d ' ')
  if [ "$changed" -gt 0 ]; then
    warnings+=("$changed file(s) changed after the screenshots were taken (at $sha). If they can change how the site looks, run \`task visual:release\` again.")
  fi
fi

# 5. The comparison wasn't made across a tooling change.
if jq -e '.previous and (.previous.playwright != .playwright or .previous.threshold != .threshold or (.previous.arch // "x64") != .arch)' "$manifest" >/dev/null; then
  warnings+=("$(jq -r '"\(.previous.version) was taken with other tooling (Playwright \(.previous.playwright), \(.previous.arch // "x64"); now \(.playwright), \(.arch)). Changes may come from the tooling rather than the site."' "$manifest")")
fi

write_report
[ ${#problems[@]} -eq 0 ]
