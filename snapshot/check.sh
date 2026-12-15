#!/usr/bin/env bash
# Checks a release's committed screenshots and writes a Markdown report of
# what changed since the previous release. Run by
# .github/workflows/check.yml from the project root on a release PR:
#
#   .vr/snapshot/check.sh X.Y.Z REPORT_FILE
#
# Fails when tests/visual/snapshots/ wasn't taken for X.Y.Z. Only reads
# committed files: nothing is rendered here.
#
# Environment:
#   VR_PROJECT       owner/repo, for the overview link
#   VR_OVERVIEW_URL  the overview's address (optional)
set -euo pipefail

version=${1:?version}
report=${2:?report file}
snapshots=tests/visual/snapshots
manifest=$snapshots/manifest.json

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
    if [ ${#problems[@]} -eq 0 ]; then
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

# 1. The screenshots were taken for this release.
taken=$(jq -r '.head.version // empty' "$manifest" 2>/dev/null || true)
if [ "$taken" != "$version" ]; then
  if [ -n "$taken" ]; then
    found="the committed screenshots are of $taken"
  else
    found="there are no committed screenshots"
  fi
  problems+=("You need to update vr images! For $version, $found. Run \`task visual:release\` on the release branch and commit \`$snapshots/\`.")
  write_report
  exit 1
fi

# 2. They were compared with the release that is now the previous one: the
# highest X.Y.Z (or vX.Y.Z) tag below this version.
expected=$({ echo "$version CURRENT"; git tag --list | { grep -E '^v?[0-9]+\.[0-9]+\.[0-9]+$' || true; } | while read -r tag; do echo "${tag#v} $tag"; done; } \
  | sort -s -V -k1,1 | awk '$2 == "CURRENT" { print prev; exit } { prev = $1 }')
compared=$(jq -r '.previous.version // empty' "$manifest")
if [ -n "$expected" ] && [ "$compared" != "$expected" ]; then
  warnings+=("The screenshots were compared with ${compared:-nothing}, but the previous release is $expected. Run \`task visual:release\` again.")
fi

# 3. Nothing outside the screenshots changed after they were taken.
sha=$(jq -r '.head.sha' "$manifest")
if ! git cat-file -e "$sha^{commit}" 2>/dev/null; then
  warnings+=("The screenshots were taken at commit $sha, which isn't in this branch's history.")
else
  changed=$(git diff --name-only "$sha" HEAD -- . ":(exclude)$snapshots" | wc -l | tr -d ' ')
  if [ "$changed" -gt 0 ]; then
    warnings+=("$changed file(s) changed after the screenshots were taken (at $sha). If they can change how the site looks, run \`task visual:release\` again.")
  fi
fi

# 4. The comparison wasn't made across a tooling change.
if jq -e '.previous and (.previous.playwright != .playwright or .previous.threshold != .threshold or (.previous.arch // "x64") != .arch)' "$manifest" >/dev/null; then
  warnings+=("$(jq -r '"\(.previous.version) was taken with other tooling (Playwright \(.previous.playwright), \(.previous.arch // "x64"); now \(.playwright), \(.arch)). Changes may come from the tooling rather than the site."' "$manifest")")
fi

write_report
