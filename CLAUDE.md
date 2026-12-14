# itk-dev/visual-regression

See README.md for how the tooling and the overview work.

- `snapshot/` runs inside each project's workflow (`run.sh`, called by
  `.github/workflows/snapshot.yml`).
  Projects use it from `main` (there are no tooling versions), so a merge
  reaches every project at its next run. Anything that changes rendering or
  comparison (Playwright, threshold) is flagged on comparisons with older
  baselines; re-snapshot each project's latest tag after such a change.
- `site/` builds the overview (plain PHP + Twig, no framework) and deploys
  from `main`.
- No self-test project in this repo. Testing happens manually in a real
  project using `examples/`.
