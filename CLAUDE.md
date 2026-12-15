# itk-dev/visual-regression

See README.md for how the tooling and the overview work.

- `snapshot/` is cloned into each project's `.vr/` by its `visual:*` tasks
  (`vr.sh`, run locally, also on macOS: bash 3.2 and BSD tools) and by
  `.github/workflows/check.yml` on release PRs (`check.sh`, CI only).
  Projects use it from `main` (there are no tooling versions), so a merge
  reaches every project at its next run. Anything that changes rendering or
  comparison (Playwright, threshold, platform) is flagged on comparisons with
  earlier releases.
- Screenshots live in each project's `tests/visual/snapshots/X.Y.Z/`, with a
  `baseline` link to the newest release; `manifest.json` (schema 2) is written
  by `results.mjs` and read by `check.sh` and the overview.
- `site/` builds the overview (plain PHP + Twig, no framework) by reading the
  projects' folders with git, and deploys from `main`.
- No self-test project in this repo. Testing happens manually in a real
  project using `examples/`.
