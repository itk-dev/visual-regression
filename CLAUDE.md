# itk-dev/visual-regression

See README.md for how the tooling and the overview work.

- `snapshot/` is built into a Docker image (`Dockerfile`; `vr.sh` is its entry
  point) that each project runs as a compose service
  (`examples/docker-compose.visual.yml`) with the project mounted at
  `/project`. `.github/workflows/check.yml` runs `check.sh` on release PRs.
  Projects use the newest image and `check.yml@main` (there are no tooling
  versions), so a merge reaches every project at its next run. Anything that changes rendering or
  comparison (Playwright, threshold, platform) is flagged on comparisons with
  earlier releases.
- Screenshots live in each project's `tests/visual/snapshots/` (the newest
  release); older releases' are in their git tags, which `vr.sh` compares
  with. `manifest.json` (schema 2) is written by `results.mjs` and read by
  `check.sh` and the overview.
- `site/` builds the overview (plain PHP + Twig, no framework) by reading the
  projects' folders with git, and deploys from `main`.
- No self-test project in this repo. Testing happens manually in a real
  project using `examples/`.
